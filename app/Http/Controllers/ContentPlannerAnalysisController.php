<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\ContentLinkAnalysis;
use App\Models\ContentPlannerItem;
use App\Models\User;
use App\Services\AiMarketing\ContentLinkAnalyzer;
use App\Services\AiMarketing\LinkInspector;
use App\Services\ContentPlannerLinkService;
use App\Services\ContentPlannerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Analisis AI untuk konten yang tayang dari Jadwal Konten NOT.
 * Semua staf NOT bisa membaca hasilnya; menjalankan analisis dan membuat jadwal baru hanya Owner atau pemegang izin Buat jadwal konten.
 */
class ContentPlannerAnalysisController extends Controller
{
    public function __construct(private readonly ContentLinkAnalyzer $analyzer) {}

    public function show(Request $request, ContentPlannerItem $contentPlannerItem): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $ready = ContentPlannerLinkService::ready();
        $latest = $ready ? ContentLinkAnalysis::query()->with('user:id,name')
            ->where('content_planner_item_id', $contentPlannerItem->id)->latest('id')->first() : null;

        return response()->json([
            'analysis' => $latest !== null ? $this->present($latest, $user) : null,
            'post_link' => $contentPlannerItem->post_link,
            'link_source' => $ready ? $contentPlannerItem->link_source : null,
            'can_run' => $ready && self::canRun($user),
            'quota_left' => max(0, ContentLinkAnalyzer::DAILY_LIMIT - $this->analyzer->usedToday($user)),
        ]);
    }

    public function store(Request $request, ContentPlannerItem $contentPlannerItem): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(self::canRun($user), 403);
        try {
            $row = $this->analyzer->createFromPlanner($user, $contentPlannerItem);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Konten masuk antrean analisis.', 'analysis' => $this->present($row->load('user:id,name'), $user)]);
    }

    /** Jalankan analisis yang masih antre langsung dari layar, supaya hasil tidak menunggu jadwal tiap menit. */
    public function process(Request $request, ContentPlannerItem $contentPlannerItem): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(self::canRun($user), 403);
        $row = ContentLinkAnalysis::query()->where('content_planner_item_id', $contentPlannerItem->id)->latest('id')->first();
        if ($row !== null && $row->isPending()) {
            ignore_user_abort(true);
            @set_time_limit(170);
            $this->analyzer->process($row);
        }

        return response()->json(['status' => $row?->fresh()?->status]);
    }

    /** Ide versi baru dari analisis dijadikan draf jadwal berikutnya, tetap menunggu persetujuan. */
    public function newPlan(Request $request, ContentPlannerItem $contentPlannerItem, ContentPlannerService $planner): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(self::canRun($user), 403);
        $row = ContentLinkAnalysis::query()->where('content_planner_item_id', $contentPlannerItem->id)
            ->where('status', ContentLinkAnalysis::DONE)->latest('id')->first();
        $idea = (array) (($row?->result ?? [])['ide_versi_baru'] ?? []);
        if ($row === null || trim((string) ($idea['judul'] ?? $idea['hook'] ?? '')) === '') {
            return response()->json(['message' => 'Belum ada ide dari analisis. Jalankan analisis dulu.'], 422);
        }

        $result = (array) $row->result;
        $item = $planner->createItem([
            'title' => Str::limit(trim((string) ($idea['judul'] ?? '')) ?: 'Versi baru: '.$contentPlannerItem->title, 197),
            'hook' => Str::limit((string) ($idea['hook'] ?? ''), 1997) ?: null,
            'script_text' => Str::limit((string) ($idea['alur'] ?? ''), 14997) ?: null,
            'key_message' => $contentPlannerItem->key_message,
            'cta' => $contentPlannerItem->cta,
            'products' => array_values((array) $contentPlannerItem->products),
            'platforms' => array_values((array) $contentPlannerItem->platforms),
            'content_pillars' => array_values((array) $contentPlannerItem->content_pillars),
            'content_type' => $contentPlannerItem->content_type,
            'creator_name' => $contentPlannerItem->creator_name,
            'status' => 'SCHEDULED',
            'note' => Str::limit(trim('Dibuat dari analisis AI jadwal "'.Str::limit((string) $contentPlannerItem->title, 80).'". '.($result['saran_jadwal'] ?? '')), 1997),
            'source_sheet' => 'analisis-ai',
        ], $user);

        return response()->json(['message' => 'Draf jadwal baru dibuat dan menunggu persetujuan. Isi tanggal tayangnya di Jadwal Konten.', 'id' => $item->id]);
    }

    public static function canRun(User $user): bool
    {
        return $user->is_active && ($user->userRole() === UserRole::Owner || $user->hasPermission(Permission::ContentPlannerManage));
    }

    /** @return array<string, mixed> */
    private function present(ContentLinkAnalysis $r, User $user): array
    {
        $metrics = is_array($r->metrics) ? $r->metrics : [];
        if (! $user->canViewFinancialReports()) {
            unset($metrics['gmv']);
        }
        $metrics['comments_read'] = count((array) ($metrics['comment_texts'] ?? []));
        unset($metrics['comment_texts']);

        return [
            'id' => $r->id,
            'status' => $r->status,
            'mode' => $r->mode,
            'auto' => (bool) $r->auto,
            'platform_label' => LinkInspector::label((string) $r->platform),
            'url' => $r->url,
            'metrics' => $metrics,
            'result' => $r->result,
            'claims' => $r->claims ?? [],
            'error' => $r->error,
            'by' => $r->auto ? 'Analisis otomatis' : $r->user?->name,
            'finished_at' => $r->finished_at?->timezone('Asia/Jakarta')->format('d M Y H.i'),
        ];
    }
}
