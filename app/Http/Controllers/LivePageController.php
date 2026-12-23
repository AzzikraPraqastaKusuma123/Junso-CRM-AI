<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\ContentPost;
use App\Models\LiveSession;
use App\Models\LiveSessionSnapshot;
use App\Models\User;
use App\Services\LiveContentHealthService;
use App\Services\LiveHostRecapService;
use App\Services\LiveInsightService;
use App\Services\LiveMonitorService;
use App\Services\ShopeeContentLiveService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Halaman LIVE & Konten untuk semua peran: LIVE yang sedang berjalan & jadwal
 * (kontrol hanya untuk yang punya izin), riwayat LIVE beserta "story" angka
 * per menit, riwayat konten, dan analisis AI. Rupiah hanya untuk Owner.
 */
class LivePageController extends Controller
{
    private const TZ = 'Asia/Jakarta';

    private const TABS = ['now', 'history', 'content', 'host', 'ai'];

    public function index(
        Request $request,
        LiveMonitorService $monitor,
        LiveContentHealthService $health,
        ShopeeContentLiveService $shopeeMedia,
        LiveHostRecapService $hostRecap,
    ): Response {
        $user = $this->user($request);
        $role = $user->userRole();
        $financial = $user->canViewFinancialReports();
        $tab = in_array($request->query('tab'), self::TABS, true) ? (string) $request->query('tab') : 'now';

        $filters = [
            'q' => mb_substr(trim((string) $request->query('q', '')), 0, 80),
            'from' => $this->dateOrNull($request->query('from')),
            'to' => $this->dateOrNull($request->query('to')),
        ];

        $shopeeLive = $shopeeMedia->liveStatus();

        return Inertia::render('live/index', [
            'tab' => $tab,
            'filters' => $filters,
            'monitor' => $monitor->dashboard($financial),
            'connections' => $health->snapshot($role === UserRole::Administrator),
            'canCheckConnections' => in_array($role, [UserRole::Administrator, UserRole::Owner], true),
            'shopeeLiveStatus' => [
                'connected' => (bool) $shopeeLive['connected'],
                'active_session_id' => $shopeeLive['active_session_id'],
            ],
            'history' => $this->history($filters, $financial),
            'historySummary' => $this->historySummary($filters, $financial),
            'contents' => $this->contents($filters, $financial),
            'contentSummary' => $this->contentSummary($filters, $financial),
            // Rekap per host: dicocokkan dengan Jadwal Host LIVE, sisanya per akun TikTok.
            'hostRecap' => fn () => $hostRecap->recap($filters['from'], $filters['to'], $financial),
            'financial' => $financial,
        ]);
    }

    /**
     * Uji koneksi langsung semua API Konten & LIVE (TikTok & Shopee) secara real-time.
     * Hanya untuk Owner & Administrator (route middleware role:owner,administrator).
     */
    public function checkConnections(Request $request, LiveContentHealthService $health): JsonResponse
    {
        $isAdmin = $this->user($request)->userRole() === UserRole::Administrator;

        return response()->json($health->probeAll($isAdmin));
    }

    /** Detail satu LIVE: angka akhir + "story" (potret angka dari menit ke menit). */
    public function show(Request $request, LiveSession $liveSession): JsonResponse
    {
        $financial = $this->user($request)->canViewFinancialReports();
        $liveSession->loadMissing(['products:id,sku,name', 'creator:id,name']);

        return response()->json([
            ...$this->sessionRow($liveSession, $financial),
            'notes' => $liveSession->notes,
            'created_by' => $liveSession->creator?->name,
            'products' => $liveSession->products->map(fn ($p): array => [
                'sku' => $p->sku,
                'name' => $p->name,
                'units' => (int) $p->pivot->units_sold,
            ])->values()->all(),
            'story' => $liveSession->snapshots()->orderBy('captured_at')->limit(720)->get()
                ->map(fn (LiveSessionSnapshot $p): array => [
                    't' => $p->captured_at->toIso8601String(),
                    'viewers' => $p->current_viewers,
                    'views' => $p->views_total,
                    'likes' => $p->likes_count,
                    'orders' => $p->orders_count,
                    'gmv' => $financial ? $p->gmv : null,
                ])->values()->all(),
        ]);
    }

    public function insight(Request $request, LiveInsightService $insight): JsonResponse
    {
        $financial = $this->user($request)->canViewFinancialReports();

        return response()->json($insight->analyze($financial, $request->boolean('refresh')));
    }

    /**
     * @param  array{q: string, from: ?string, to: ?string}  $f
     */
    private function sessionQuery(array $f): Builder
    {
        return LiveSession::query()
            ->official()
            ->where('is_live', false)
            ->when($f['q'] !== '', function (Builder $q) use ($f): void {
                $like = '%'.addcslashes($f['q'], '%_\\').'%';
                $q->where(fn (Builder $w) => $w->where('host_name', 'like', $like)->orWhere('title', 'like', $like));
            })
            ->when($f['from'], fn (Builder $q, string $d) => $q->where('started_at', '>=', Carbon::parse($d, self::TZ)->startOfDay()->utc()))
            ->when($f['to'], fn (Builder $q, string $d) => $q->where('started_at', '<=', Carbon::parse($d, self::TZ)->endOfDay()->utc()));
    }

    /**
     * @param  array{q: string, from: ?string, to: ?string}  $f
     * @return array<string, mixed>
     */
    private function history(array $f, bool $financial): array
    {
        $page = $this->sessionQuery($f)
            ->withCount('snapshots')
            ->orderByDesc('started_at')
            ->paginate(15, ['*'], 'page')
            ->withQueryString()
            ->appends(['tab' => 'history']);

        return [
            'data' => collect($page->items())->map(fn (LiveSession $s): array => $this->sessionRow($s, $financial))->all(),
            'links' => $page->linkCollection()->all(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
        ];
    }

    /**
     * @param  array{q: string, from: ?string, to: ?string}  $f
     * @return array<string, int|null>
     */
    private function historySummary(array $f, bool $financial): array
    {
        $rows = $this->sessionQuery($f)->get(['started_at', 'ended_at', 'is_live', 'views_total', 'viewers_total', 'peak_viewers', 'likes_count', 'comments_count', 'shares_count', 'product_clicks', 'product_impressions', 'orders_count', 'units_sold', 'gmv']);
        $views = (int) $rows->sum(fn (LiveSession $s): int => (int) ($s->views_total > 0 ? $s->views_total : $s->viewers_total));
        $impressions = (int) $rows->sum('product_impressions');
        $clicks = (int) $rows->sum('product_clicks');

        return [
            'sessions' => $rows->count(),
            'minutes' => (int) $rows->sum(fn (LiveSession $s): int => $s->durationMinutes()),
            'views' => $views,
            'avg_views' => $rows->count() > 0 ? (int) round($views / $rows->count()) : 0,
            'peak' => (int) $rows->max('peak_viewers'),
            'likes' => (int) $rows->sum('likes_count'),
            'comments' => (int) $rows->sum('comments_count'),
            'shares' => (int) $rows->sum('shares_count'),
            'product_impressions' => $impressions,
            'product_clicks' => $clicks,
            'avg_ctr_pct' => $impressions > 0 ? round(($clicks / $impressions) * 100, 2) : null,
            'orders' => (int) $rows->sum('orders_count'),
            'units' => (int) $rows->sum('units_sold'),
            'gmv' => $financial ? (int) $rows->sum('gmv') : null,
        ];
    }

    /**
     * @param  array{q: string, from: ?string, to: ?string}  $f
     */
    private function contentQuery(array $f): Builder
    {
        return ContentPost::query()
            ->official()
            ->when($f['q'] !== '', fn (Builder $q) => $q->where('title', 'like', '%'.addcslashes($f['q'], '%_\\').'%'))
            ->when($f['from'], fn (Builder $q, string $d) => $q->where('posted_at', '>=', Carbon::parse($d, self::TZ)->startOfDay()->utc()))
            ->when($f['to'], fn (Builder $q, string $d) => $q->where('posted_at', '<=', Carbon::parse($d, self::TZ)->endOfDay()->utc()));
    }

    /**
     * @param  array{q: string, from: ?string, to: ?string}  $f
     * @return array<string, int|null>
     */
    private function contentSummary(array $f, bool $financial): array
    {
        $rows = $this->contentQuery($f)->get(['views', 'likes', 'comments', 'shares', 'product_clicks', 'ctr_pct', 'orders_count', 'units_sold', 'gmv', 'gpm']);
        $ctrRows = $rows->filter(fn (ContentPost $p): bool => (float) $p->ctr_pct > 0);

        return [
            'posts' => $rows->count(),
            'views' => (int) $rows->sum('views'),
            'likes' => (int) $rows->sum('likes'),
            'comments' => (int) $rows->sum('comments'),
            'shares' => (int) $rows->sum('shares'),
            'product_clicks' => (int) $rows->sum('product_clicks'),
            'avg_ctr_pct' => $ctrRows->isNotEmpty() ? round((float) $ctrRows->avg('ctr_pct'), 2) : null,
            'orders' => (int) $rows->sum('orders_count'),
            'units' => (int) $rows->sum('units_sold'),
            'gmv' => $financial ? (int) $rows->sum('gmv') : null,
            'avg_gpm' => $financial && $rows->sum('views') > 0
                ? (int) round(($rows->sum('gmv') / $rows->sum('views')) * 1000)
                : ($financial ? 0 : null),
        ];
    }

    /**
     * @param  array{q: string, from: ?string, to: ?string}  $f
     * @return array<string, mixed>
     */
    private function contents(array $f, bool $financial): array
    {
        $page = $this->contentQuery($f)
            ->with([
                'dailyStats' => fn ($q) => $q->whereDate('stat_date', '>=', now(self::TZ)->subDays(14)->toDateString())->orderBy('stat_date'),
                'products:id,sku,name',
            ])
            ->orderByDesc('posted_at')
            ->paginate(15, ['*'], 'cpage')
            ->withQueryString()
            ->appends(['tab' => 'content']);

        return [
            'data' => collect($page->items())->map(function (ContentPost $p) use ($financial): array {
                $stats = $p->dailyStats;
                $first = $stats->first();

                return [
                    'id' => $p->id,
                    'external_id' => $p->external_id,
                    'title' => $p->title,
                    'url' => $p->url,
                    'platform' => $p->platform,
                    'pillar' => ContentPost::pillarLabel((string) $p->pillar),
                    'posted_at' => $p->posted_at?->toIso8601String(),
                    'duration_seconds' => (int) $p->duration_seconds,
                    'views' => (int) $p->views,
                    'likes' => (int) $p->likes,
                    'comments' => (int) $p->comments,
                    'shares' => (int) $p->shares,
                    'product_clicks' => (int) $p->product_clicks,
                    'ctr_pct' => round((float) $p->ctr_pct, 2),
                    'orders' => (int) $p->orders_count,
                    'units' => (int) $p->units_sold,
                    'avg_customers' => (int) $p->avg_customers,
                    'gmv' => $financial ? (int) $p->gmv : null,
                    'gpm' => $financial ? (int) $p->gpm : null,
                    'gained_14d' => $first !== null ? max(0, (int) $p->views - (int) $first->views) : null,
                    'trend' => $stats->map(fn ($s): array => ['d' => $s->stat_date->toDateString(), 'v' => (int) $s->views])->values()->all(),
                    'products' => $p->products->map(fn ($sku): array => [
                        'sku' => $sku->sku,
                        'name' => $sku->name,
                        'units' => (int) $sku->pivot->units_sold,
                    ])->values()->all(),
                    'source' => $p->source,
                ];
            })->all(),
            'links' => $page->linkCollection()->all(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionRow(LiveSession $s, bool $financial): array
    {
        $views = (int) ($s->views_total > 0 ? $s->views_total : $s->viewers_total);

        return [
            'id' => $s->id,
            'host_name' => $s->host_name,
            'title' => $s->title,
            'platform' => $s->platform,
            'source' => $s->source,
            'live_url' => $s->live_url,
            'started_at' => $s->started_at->toIso8601String(),
            'ended_at' => $s->ended_at?->toIso8601String(),
            'minutes' => $s->durationMinutes(),
            'views' => $views,
            'unique_viewers' => (int) $s->unique_viewers,
            'peak' => (int) $s->peak_viewers,
            'avg_watch_seconds' => (int) $s->avg_watch_seconds,
            'likes' => (int) $s->likes_count,
            'comments' => (int) $s->comments_count,
            'shares' => (int) $s->shares_count,
            'new_followers' => (int) $s->new_followers,
            'product_clicks' => (int) $s->product_clicks,
            'product_impressions' => (int) $s->product_impressions,
            'products_pinned' => (int) $s->products_pinned,
            'ctr_pct' => round((float) $s->ctr_pct, 2),
            'click_to_order_pct' => round((float) $s->click_to_order_pct, 2),
            'orders' => (int) $s->orders_count,
            'units' => (int) $s->units_sold,
            'gmv' => $financial ? (int) $s->gmv : null,
            'avg_price' => $financial ? (int) $s->avg_price : null,
            'orders_per_1000' => $views > 0 ? round($s->orders_count / $views * 1000, 1) : null,
            'snapshots' => (int) ($s->snapshots_count ?? 0),
        ];
    }

    private function dateOrNull(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 ? $v : null;
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
