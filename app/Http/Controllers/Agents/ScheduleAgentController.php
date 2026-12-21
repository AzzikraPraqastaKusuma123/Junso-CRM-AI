<?php

namespace App\Http\Controllers\Agents;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\AiSchedulePlan;
use App\Models\AiScheduleSlot;
use App\Models\ContentBrief;
use App\Models\ContentPlannerItem;
use App\Models\ContentPlannerVideo;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\Agents\AiScheduleService;
use App\Services\Social\PostingTimeAdvisor;
use App\Services\Social\SocialPublishService;
use App\Services\Social\ThreadsConnectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Jadwal AI: unggah video sekali, AI membuat caption dan jam tayang per platform,
 * tim menyetujui, mesin posting Content Planner yang memposting.
 * Melihat: semua staf. Mengubah: Owner atau Karyawan berizin "Buat jadwal konten".
 */
class ScheduleAgentController extends Controller
{
    private const STATE_KEY = 'threads_oauth_state';

    public function __construct(private readonly AiScheduleService $service) {}

    public function index(Request $request, ThreadsConnectionService $threads): Response
    {
        $this->service->syncOpen();
        $user = $request->user();

        return Inertia::render('agents/schedule', [
            'canEdit' => $this->canEdit($user),
            'isAdmin' => $user?->userRole() === UserRole::Administrator,
            'today' => now(AiScheduleService::TZ)->toDateString(),
            'platforms' => collect(AiScheduleService::ORDER)->map(fn (string $p): array => [
                'key' => $p,
                'label' => SocialPost::PLATFORM_LABELS[$p],
                'caption_max' => AiScheduleService::CAPTION_MAX[$p],
            ])->values(),
            'connections' => fn () => $this->service->connections(),
            'threads' => fn () => $threads->status(),
            'publishHere' => SocialPublishService::enabledHere(),
            'items' => fn () => ContentPlannerItem::query()
                ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'POSTED'))
                ->latest('id')
                ->limit(60)
                ->get(['id', 'title', 'approval_status', 'post_date', 'platforms', 'status'])
                ->map(fn (ContentPlannerItem $i): array => [
                    'id' => $i->id,
                    'title' => $i->title,
                    'approved' => $i->approval_status === 'APPROVED',
                    'post_date' => $i->post_date?->format('Y-m-d'),
                    'status' => $i->status,
                    'video' => ContentPlannerVideo::query()->where('content_planner_item_id', $i->id)->value('original_name'),
                ]),
            'briefs' => fn () => ContentBrief::query()
                ->whereIn('status', ['disetujui', 'terjadwal'])
                ->latest()
                ->limit(40)
                ->get(['id', 'title', 'status'])
                ->map(fn (ContentBrief $b): array => ['id' => $b->id, 'title' => $b->title, 'status' => $b->status]),
            'plans' => fn () => AiSchedulePlan::query()
                ->with(['item:id,title,approval_status', 'brief:id,title,status', 'creator:id,name', 'slots.post'])
                ->where('status', '!=', AiSchedulePlan::CANCELLED)
                ->latest('id')
                ->limit(30)
                ->get()
                ->map(fn (AiSchedulePlan $p): array => $this->presentPlan($p)),
        ]);
    }

    public function draft(Request $request): RedirectResponse
    {
        $this->authorizeEdit($request->user());
        $data = $request->validate([
            'item_id' => ['required', 'integer', 'exists:content_planner_items,id'],
            'platforms' => ['required', 'array', 'min:1'],
            'platforms.*' => [Rule::in(SocialPost::PLATFORMS)],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'brief_id' => ['nullable', 'integer', 'exists:content_briefs,id'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $plan = $this->service->draft(
                ContentPlannerItem::query()->findOrFail($data['item_id']),
                $data['platforms'],
                $data['start_date'],
                $request->user(),
                $data['brief_id'] ?? null,
                (string) ($data['notes'] ?? ''),
            );
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Draf Jadwal AI siap untuk '.$plan->slots->count().' platform'.($plan->ai_engine === 'template' ? ' memakai templat karena AI belum aktif.' : '.').' Periksa lalu setujui per platform.');
    }

    public function updateSlot(Request $request, AiScheduleSlot $slot): RedirectResponse
    {
        $this->authorizeEdit($request->user());
        $data = $request->validate([
            'caption' => ['nullable', 'string', 'max:5000'],
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
        ]);

        try {
            $this->service->updateSlot($slot, trim((string) ($data['caption'] ?? '')), $data['date'], $data['time']);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Draf '.SocialPost::PLATFORM_LABELS[$slot->platform].' disimpan.');
    }

    public function approve(Request $request, AiScheduleSlot $slot): RedirectResponse
    {
        $this->authorizeEdit($request->user());
        $tiktok = [];
        if ($slot->platform === SocialPost::TIKTOK) {
            $tiktok = (array) $request->validate([
                'tiktok.privacy_level' => ['required', 'string', 'max:40'],
                'tiktok.allow_comment' => ['boolean'],
                'tiktok.allow_duet' => ['boolean'],
                'tiktok.allow_stitch' => ['boolean'],
                'tiktok.brand_organic' => ['boolean'],
                'tiktok.brand_content' => ['boolean'],
                'tiktok.consent' => ['accepted'],
            ], [
                'tiktok.privacy_level.required' => 'Pilih siapa yang boleh menonton video di TikTok.',
                'tiktok.consent.accepted' => 'Centang persetujuan Music Usage Confirmation TikTok.',
            ])['tiktok'];
        }

        try {
            $post = $this->service->approve($slot, $request->user(), $tiktok);
        } catch (ValidationException $e) {
            return back()->with('error', SocialPost::PLATFORM_LABELS[$slot->platform].': '.AiScheduleService::firstError($e));
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $post->label().' dijadwalkan '.$post->scheduled_at->timezone(AiScheduleService::TZ)->translatedFormat('l, d F Y H:i').' WIB.');
    }

    public function reject(Request $request, AiScheduleSlot $slot): RedirectResponse
    {
        $this->authorizeEdit($request->user());
        try {
            $this->service->reject($slot);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Draf '.SocialPost::PLATFORM_LABELS[$slot->platform].' ditolak.');
    }

    public function stats(Request $request, AiSchedulePlan $plan): RedirectResponse
    {
        $this->service->sync($plan);
        $count = $this->service->refreshStats($plan);

        return back()->with('success', $count > 0 ? "Views {$count} posting diperbarui." : 'Belum ada posting tayang yang bisa dibaca views-nya.');
    }

    /** Saran jam dari data views, dipakai saat tim mengganti tanggal. */
    public function suggest(Request $request, PostingTimeAdvisor $advisor): JsonResponse
    {
        $data = $request->validate([
            'item_id' => ['required', 'integer', 'exists:content_planner_items,id'],
            'platform' => ['required', Rule::in(SocialPost::PLATFORMS)],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);

        return response()->json($advisor->suggest($data['date'], [$data['platform']], (int) $data['item_id'])[$data['platform']] ?? null);
    }

    public function connectThreads(Request $request, ThreadsConnectionService $threads): RedirectResponse
    {
        if (! $threads->isConfigured()) {
            return redirect()->route('agents.schedule')->with('error', 'Isi THREADS_APP_ID dan THREADS_APP_SECRET di file .env server terlebih dahulu.');
        }

        $state = Str::random(40);
        $request->session()->put(self::STATE_KEY, $state);

        return redirect()->away($threads->authorizeUrl($state));
    }

    public function threadsCallback(Request $request, ThreadsConnectionService $threads): RedirectResponse
    {
        $expected = (string) $request->session()->pull(self::STATE_KEY, '');
        if ($expected === '' || ! hash_equals($expected, (string) $request->query('state', ''))) {
            return redirect()->route('agents.schedule')->with('error', 'Sesi login Threads tidak valid atau kedaluwarsa. Klik Sambungkan Threads lagi.');
        }
        if ($request->query('error')) {
            return redirect()->route('agents.schedule')->with('error', 'Threads membatalkan login: '.mb_substr((string) ($request->query('error_description') ?: $request->query('error')), 0, 200));
        }

        try {
            $threads->exchangeCode(trim((string) $request->query('code', '')));
        } catch (Throwable $e) {
            return redirect()->route('agents.schedule')->with('error', 'Gagal menyambungkan Threads: '.$e->getMessage());
        }

        $name = $threads->status()['username'];

        return redirect()->route('agents.schedule')->with('success', 'Threads tersambung'.($name ? ' ke @'.$name : '').'.');
    }

    public function disconnectThreads(ThreadsConnectionService $threads): RedirectResponse
    {
        $threads->disconnect();

        return back()->with('success', 'Sambungan Threads diputus. Jadwal Threads akan gagal sampai disambungkan lagi.');
    }

    /** Video untuk server Threads lewat tautan bertanda tangan, tanpa login. */
    public function threadsVideo(SocialPost $socialPost): BinaryFileResponse
    {
        abort_unless($socialPost->platform === SocialPost::THREADS, 404);
        $video = $this->service->videoFor($socialPost);

        return response()->file($video->fullPath(), ['Content-Type' => $video->mime]);
    }

    /** @return array<string, mixed> */
    private function presentPlan(AiSchedulePlan $plan): array
    {
        $order = array_flip(AiScheduleService::ORDER);

        return [
            'id' => $plan->id,
            'status' => $plan->status,
            'item' => ['id' => $plan->item?->id, 'title' => $plan->item?->title, 'approved' => $plan->item?->approval_status === 'APPROVED'],
            'brief' => $plan->brief ? ['id' => $plan->brief->id, 'title' => $plan->brief->title, 'status' => $plan->brief->status] : null,
            'has_video' => ContentPlannerVideo::query()->where('content_planner_item_id', $plan->content_planner_item_id)->exists(),
            'ai_engine' => $plan->ai_engine,
            'notes' => $plan->notes,
            'creator' => $plan->creator?->name,
            'created_at' => $plan->created_at?->toIso8601String(),
            'slots' => $plan->slots
                ->sortBy(fn (AiScheduleSlot $s): int => $order[$s->platform] ?? 9)
                ->map(function (AiScheduleSlot $s): array {
                    $local = $s->scheduled_at?->copy()->timezone(AiScheduleService::TZ);

                    return [
                        'id' => $s->id,
                        'platform' => $s->platform,
                        'label' => SocialPost::PLATFORM_LABELS[$s->platform] ?? $s->platform,
                        'caption' => $s->caption,
                        'date' => $local?->format('Y-m-d'),
                        'time' => $local?->format('H:i'),
                        'when' => $local?->translatedFormat('l, d F Y H:i'),
                        'reason' => $s->reason,
                        'status' => $s->status,
                        'post' => $s->post ? [
                            'status' => $s->post->status,
                            'url' => $s->post->post_url,
                            'error' => $s->post->last_error,
                        ] : null,
                        'views' => $s->views,
                        'likes' => $s->likes,
                        'comments' => $s->comments,
                        'stats_checked_at' => $s->stats_checked_at?->toIso8601String(),
                        'stats_error' => $s->stats_error,
                    ];
                })->values()->all(),
        ];
    }

    private function canEdit(?User $user): bool
    {
        return $user !== null && ($user->userRole() === UserRole::Owner || $user->hasPermission(Permission::ContentPlannerManage));
    }

    private function authorizeEdit(?User $user): void
    {
        abort_unless($this->canEdit($user), 403, 'Hanya Owner atau Karyawan berizin Buat jadwal konten yang bisa mengubah Jadwal AI.');
    }
}
