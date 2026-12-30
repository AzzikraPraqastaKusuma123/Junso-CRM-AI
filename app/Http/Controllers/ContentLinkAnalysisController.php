<?php

namespace App\Http\Controllers;

use App\Models\ContentLinkAnalysis;
use App\Models\ContentPost;
use App\Models\User;
use App\Services\AiMarketing\AiMarketingAccess;
use App\Services\AiMarketing\ContentLinkAnalyzer;
use App\Services\AiMarketing\LinkInspector;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Analisis Link di AI Marketing: tempel link video, AI membedah hook, alur, CTA, dan alasan performanya.
 */
class ContentLinkAnalysisController extends Controller
{
    public function __construct(private readonly ContentLinkAnalyzer $analyzer) {}

    public function store(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! self::installed()) {
            return back()->with('error', self::NOT_INSTALLED);
        }

        // Analisis dari kartu konten terbaik dan terlemah memakai ID konten yang sudah tersinkron.
        if ($request->filled('post_id')) {
            $post = ContentPost::query()->find((int) $request->input('post_id'));
            abort_if($post === null, 404);
            try {
                $this->analyzer->createFromPost($user, $post);
            } catch (RuntimeException $e) {
                return back()->with('error', $e->getMessage());
            }

            return back()->with('success', 'Konten masuk antrean analisis.');
        }

        $validated = $request->validate([
            'urls' => ['required', 'string', 'max:3000'],
            'recording_token' => ['nullable', 'string', 'regex:/^[A-Za-z0-9._-]{10,80}$/'],
            'recording_name' => ['nullable', 'string', 'max:191'],
        ], [
            'urls.required' => 'Tempel minimal satu link video.',
        ]);

        $urls = preg_split('/[\s,]+/', (string) $validated['urls']) ?: [];
        $token = (string) ($validated['recording_token'] ?? '');

        try {
            $rows = $this->analyzer->create($user, $urls, $token !== '' ? ['token' => $token, 'name' => (string) ($validated['recording_name'] ?? '')] : null);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', count($rows) === 1
            ? 'Link masuk antrean analisis.'
            : count($rows).' link masuk antrean analisis.');
    }

    public function process(Request $request, ContentLinkAnalysis $analysis): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($this->canView($user, $analysis), 403);

        if ($analysis->isPending()) {
            ignore_user_abort(true);
            @set_time_limit(170);
            $this->analyzer->process($analysis);
        }

        return response()->json(['status' => $analysis->fresh()?->status]);
    }

    public function retry(Request $request, ContentLinkAnalysis $analysis): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($this->canControl($user, $analysis), 403);

        $validated = $request->validate([
            'recording_token' => ['nullable', 'string', 'regex:/^[A-Za-z0-9._-]{10,80}$/'],
        ]);
        $token = (string) ($validated['recording_token'] ?? '');

        if (! $analysis->isPending() && $this->analyzer->usedToday($user) >= ContentLinkAnalyzer::DAILY_LIMIT) {
            return back()->with('error', 'Jatah analisis link hari ini sudah habis. Coba lagi besok.');
        }

        try {
            $this->analyzer->retry($analysis, $user, $token !== '' ? ['token' => $token, 'name' => ''] : null);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Analisis diulang.');
    }

    public function destroy(Request $request, ContentLinkAnalysis $analysis): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($this->canControl($user, $analysis), 403);

        $this->analyzer->delete($analysis);

        return back()->with('success', 'Analisis dihapus.');
    }

    /**
     * Data untuk tab Analisis Link di halaman AI Marketing.
     *
     * @return array<string, mixed>
     */
    public static function pageProps(User $user, ContentLinkAnalyzer $analyzer): array
    {
        if (! self::installed()) {
            return [
                'items' => [],
                'weekly' => ['days' => 7, 'best' => [], 'worst' => []],
                'usedToday' => 0,
                'dailyLimit' => ContentLinkAnalyzer::DAILY_LIMIT,
                'maxLinks' => ContentLinkAnalyzer::MAX_LINKS,
                'canRun' => true,
                'installed' => false,
            ];
        }

        $rows = ContentLinkAnalysis::query()
            ->with('user:id,name')
            ->when(! AiMarketingAccess::seesAll($user), fn ($q) => $q->where('user_id', $user->id))
            ->latest('id')
            ->limit(20)
            ->get();

        $finance = $user->canViewFinancialReports();
        $weekly = $analyzer->weekly();
        $postView = fn (ContentPost $p): array => [
            'id' => $p->id,
            'platform' => $p->platform,
            'platform_label' => LinkInspector::label((string) $p->platform),
            'title' => mb_substr((string) ($p->title ?: 'Tanpa judul'), 0, 140),
            'url' => (string) $p->url,
            'cover_url' => $p->cover_url,
            'posted_at' => $p->posted_at?->toIso8601String(),
            'account_type' => $p->account_type === 'affiliate' ? 'affiliate' : 'official',
            'views' => (int) $p->views,
            'likes' => (int) $p->likes,
            'comments' => (int) $p->comments,
            'shares' => (int) $p->shares,
        ];

        return [
            'items' => $rows->map(fn (ContentLinkAnalysis $r): array => self::present($r, $user, $finance))->all(),
            'weekly' => [
                'days' => $weekly['days'],
                'best' => array_map($postView, $weekly['best']),
                'worst' => array_map($postView, $weekly['worst']),
            ],
            'usedToday' => $analyzer->usedToday($user),
            'dailyLimit' => ContentLinkAnalyzer::DAILY_LIMIT,
            'maxLinks' => ContentLinkAnalyzer::MAX_LINKS,
            'canRun' => true,
            'installed' => true,
        ];
    }

    private const NOT_INSTALLED = 'Analisis Link belum siap. Minta Administrator menjalankan migrasi database terbaru.';

    /** Tabel dibuat oleh migrasi 000091. Sebelum migrasi dijalankan, halaman tetap terbuka. */
    public static function installed(): bool
    {
        return Schema::hasTable('content_link_analyses');
    }

    /** @return array<string, mixed> */
    private static function present(ContentLinkAnalysis $r, User $user, bool $finance): array
    {
        $metrics = $r->metrics;
        if (is_array($metrics) && ! $finance) {
            unset($metrics['gmv']);
        }
        // Isi komentar hanya dikirim ke AI; layar cukup menampilkan jumlah yang terbaca.
        if (is_array($metrics) && isset($metrics['comment_texts'])) {
            $metrics['comments_read'] = count((array) $metrics['comment_texts']);
            unset($metrics['comment_texts']);
        }

        return [
            'id' => $r->id,
            'url' => $r->url,
            'platform' => $r->platform,
            'platform_label' => LinkInspector::label((string) $r->platform),
            'ownership' => $r->ownership,
            'mode' => $r->mode,
            'status' => $r->status,
            'title' => $r->title,
            'author' => $r->author,
            'cover_url' => $r->cover_url,
            'metrics' => $metrics,
            'result' => $r->result,
            'claims' => $r->claims ?? [],
            'error' => $r->error,
            'tokens' => (int) $r->tokens,
            'created_at' => $r->created_at?->toIso8601String(),
            'finished_at' => $r->finished_at?->toIso8601String(),
            'by' => $r->user?->name,
            'can_control' => AiMarketingAccess::seesAll($user) || $r->user_id === $user->id,
        ];
    }

    private function canView(User $user, ContentLinkAnalysis $analysis): bool
    {
        return AiMarketingAccess::seesAll($user) || $analysis->user_id === $user->id;
    }

    private function canControl(User $user, ContentLinkAnalysis $analysis): bool
    {
        return AiMarketingAccess::seesAll($user) || $analysis->user_id === $user->id;
    }
}
