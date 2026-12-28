<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\ContentPlannerItem;
use App\Models\ContentPlannerLog;
use App\Models\ContentPost;
use App\Models\LiveHostSlot;
use App\Models\LiveScheduleLog;
use App\Models\LiveSession;
use App\Models\LiveSessionSnapshot;
use App\Models\User;
use App\Services\HostLiveScheduleService;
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

    private const TABS = ['now', 'schedule', 'history', 'content', 'host', 'ai'];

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

        $platformFilter = in_array($request->query('platform'), ['tiktok', 'shopee'], true)
            ? (string) $request->query('platform')
            : null;

        $filters = [
            'q' => mb_substr(trim((string) $request->query('q', '')), 0, 80),
            'from' => $this->dateOrNull($request->query('from')),
            'to' => $this->dateOrNull($request->query('to')),
            'platform' => $platformFilter,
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
            'scheduleAudit' => fn () => $this->scheduleAudit(),
            'canOpenNot' => in_array($role, [UserRole::Owner, UserRole::Karyawan], true),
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

    /** Detail satu LIVE: angka akhir resmi TikTok/Shopee + sumber trafik + produk pin + "story" per menit. */
    public function show(Request $request, LiveSession $liveSession): JsonResponse
    {
        $financial = $this->user($request)->canViewFinancialReports();
        $liveSession->loadMissing(['products:id,sku,name', 'creator:id,name']);

        $trafficSources = array_map(function (array $t) use ($financial): array {
            return [
                'code' => (string) ($t['code'] ?? ''),
                'name' => (string) ($t['name'] ?? ''),
                'parent' => $t['parent'] ?? null,
                'impressions' => (int) ($t['impressions'] ?? 0),
                'views' => (int) ($t['views'] ?? 0),
                'enter_room_rate_pct' => round((float) ($t['enter_room_rate_pct'] ?? 0), 2),
                'product_click_rate_pct' => round((float) ($t['product_click_rate_pct'] ?? 0), 2),
                'ctor_sku_pct' => round((float) ($t['ctor_sku_pct'] ?? 0), 2),
                'impressions_share_pct' => round((float) ($t['impressions_share_pct'] ?? 0), 2),
                'views_share_pct' => round((float) ($t['views_share_pct'] ?? 0), 2),
                'gmv_share_pct' => round((float) ($t['gmv_share_pct'] ?? 0), 2),
                'gmv_idr' => $financial ? (int) ($t['gmv_idr'] ?? 0) : null,
            ];
        }, array_values(array_filter((array) ($liveSession->traffic_sources_json ?? []), 'is_array')));

        $pinnedProducts = array_map(function (array $p) use ($financial): array {
            return [
                'product_id' => (string) ($p['product_id'] ?? ''),
                'sku' => (string) ($p['sku'] ?? ''),
                'name' => (string) ($p['name'] ?? ''),
                'impressions' => (int) ($p['impressions'] ?? 0),
                'clicks' => (int) ($p['clicks'] ?? 0),
                'atc' => (int) ($p['atc'] ?? 0),
                'ctr_pct' => round((float) ($p['ctr_pct'] ?? 0), 2),
                'ctor_main_pct' => round((float) ($p['ctor_main_pct'] ?? 0), 2),
                'ctor_sku_pct' => round((float) ($p['ctor_sku_pct'] ?? 0), 2),
                'main_orders' => (int) ($p['main_orders'] ?? 0),
                'sku_orders' => (int) ($p['sku_orders'] ?? 0),
                'created_sku_orders' => (int) ($p['created_sku_orders'] ?? 0),
                'items_sold' => (int) ($p['items_sold'] ?? 0),
                'customers' => (int) ($p['customers'] ?? 0),
                'payment_rate_pct' => round((float) ($p['payment_rate_pct'] ?? 0), 2),
                'pinned' => (bool) ($p['pinned'] ?? true),
                'direct_gmv' => $financial ? (int) ($p['direct_gmv'] ?? 0) : null,
                'avg_price' => $financial ? (int) ($p['avg_price'] ?? 0) : null,
                'watch_gpm' => $financial ? (int) ($p['watch_gpm'] ?? 0) : null,
            ];
        }, array_values(array_filter((array) ($liveSession->pinned_products_json ?? []), 'is_array')));

        $extra = is_array($liveSession->extra_metrics_json) ? $liveSession->extra_metrics_json : [];
        if (! $financial) {
            unset($extra['raw_usd_gmv'], $extra['gmv_with_coupons'], $extra['live_indirect_gmv']);
        }

        return response()->json([
            ...$this->sessionRow($liveSession, $financial),
            'notes' => $liveSession->notes,
            'created_by' => $liveSession->creator?->name,
            'traffic_sources' => $trafficSources,
            'pinned_products' => $pinnedProducts,
            'audience_profile' => is_array($liveSession->audience_profile_json) ? $liveSession->audience_profile_json : null,
            'extra_metrics' => $extra,
            'products' => $liveSession->products->map(fn ($p): array => [
                'sku' => $p->sku,
                'name' => $p->name,
                'units' => (int) $p->pivot->units_sold,
            ])->values()->all(),
            'story' => $liveSession->snapshots()->orderBy('captured_at')->limit(720)->get()
                ->map(fn (LiveSessionSnapshot $p): array => [
                    't' => $p->captured_at->toIso8601String(),
                    'viewers' => $p->current_viewers,
                    'engaged' => (int) $p->engaged_viewers,
                    'entering' => (int) $p->entering_viewers,
                    'views' => $p->views_total,
                    'impressions' => (int) $p->impressions,
                    'likes' => $p->likes_count,
                    'comments' => (int) $p->comments_count,
                    'shares' => (int) $p->shares_count,
                    'clicks' => (int) $p->product_clicks,
                    'atc' => (int) $p->add_to_cart_count,
                    'orders' => $p->orders_count,
                    'units' => (int) $p->units_sold,
                    'gmv' => $financial ? $p->gmv : null,
                ])->values()->all(),
        ]);
    }

    /** Analisis AI gaya manusia marketing untuk satu sesi LIVE (TikTok atau Shopee). */
    public function sessionAnalysis(Request $request, LiveSession $liveSession, LiveInsightService $insight): JsonResponse
    {
        $financial = $this->user($request)->canViewFinancialReports();

        return response()->json($insight->analyzeSession($liveSession, $financial, $request->boolean('refresh')));
    }

    public function insight(Request $request, LiveInsightService $insight): JsonResponse
    {
        $financial = $this->user($request)->canViewFinancialReports();

        return response()->json($insight->analyze($financial, $request->boolean('refresh')));
    }

    /**
     * @param  array{q: string, from: ?string, to: ?string, platform?: ?string}  $f
     */
    private function sessionQuery(array $f): Builder
    {
        return LiveSession::query()
            ->official()
            ->where('is_live', false)
            ->when(($f['platform'] ?? null) !== null, fn (Builder $q) => $q->where('platform', $f['platform']))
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
        $minutes = $s->durationMinutes();
        $hours = $minutes > 0 ? $minutes / 60 : 0.0;
        $gmv = (int) $s->gmv;
        $watchGpm = (int) $s->watch_gpm ?: ($views > 0 && $gmv > 0 ? (int) round($gmv / ($views / 1000)) : 0);
        $showGpm = (int) $s->show_gpm ?: ((int) $s->live_impressions > 0 && $gmv > 0 ? (int) round($gmv / ((int) $s->live_impressions / 1000)) : 0);
        $gmvPerHour = (int) $s->gmv_per_hour ?: ($hours > 0 && $gmv > 0 ? (int) round($gmv / $hours) : 0);
        $aovDenom = (int) $s->main_orders_count > 0 ? (int) $s->main_orders_count : (int) $s->orders_count;
        $aov = (int) $s->aov ?: ($aovDenom > 0 && $gmv > 0 ? (int) round($gmv / $aovDenom) : 0);

        return [
            'id' => $s->id,
            'external_id' => $s->external_id,
            'host_name' => $s->host_name,
            'title' => $s->title,
            'platform' => $s->platform,
            'source' => $s->source,
            'live_url' => $s->live_url,
            'started_at' => $s->started_at->toIso8601String(),
            'ended_at' => $s->ended_at?->toIso8601String(),
            'minutes' => $minutes,
            'views' => $views,
            'live_impressions' => (int) $s->live_impressions,
            'enter_room_rate_pct' => round((float) $s->enter_room_rate_pct, 2),
            'unique_viewers' => (int) $s->unique_viewers,
            'peak' => (int) $s->peak_viewers,
            'acu' => (int) $s->acu,
            'engaged_viewers' => (int) $s->engaged_viewers,
            'over_1m_view_rate_pct' => round((float) $s->over_1m_view_rate_pct, 2),
            'avg_watch_seconds' => (int) $s->avg_watch_seconds,
            'likes' => (int) $s->likes_count,
            'comments' => (int) $s->comments_count,
            'comment_rate_pct' => round((float) $s->comment_rate_pct, 2),
            'shares' => (int) $s->shares_count,
            'new_followers' => (int) $s->new_followers,
            'product_clicks' => (int) $s->product_clicks,
            'add_to_cart_count' => (int) $s->add_to_cart_count,
            'product_impressions' => (int) $s->product_impressions,
            'products_pinned' => (int) $s->products_pinned,
            'ctr_pct' => round((float) $s->ctr_pct, 2),
            'click_to_order_pct' => round((float) $s->click_to_order_pct, 2),
            'ctor_sku_pct' => round((float) $s->ctor_sku_pct, 2),
            'order_rate_sku_pct' => round((float) $s->order_rate_sku_pct, 2),
            'payment_rate_pct' => round((float) $s->payment_rate_pct, 2),
            'orders' => (int) $s->orders_count,
            'main_orders' => (int) $s->main_orders_count,
            'created_sku_orders' => (int) $s->created_sku_orders_count,
            'buyers' => (int) $s->buyers_count,
            'units' => (int) $s->units_sold,
            'gmv' => $financial ? $gmv : null,
            'attributed_gmv' => $financial ? max($gmv, (int) $s->attributed_gmv) : null,
            'watch_gpm' => $financial ? $watchGpm : null,
            'show_gpm' => $financial ? $showGpm : null,
            'gmv_per_hour' => $financial ? $gmvPerHour : null,
            'avg_price' => $financial ? (int) $s->avg_price : null,
            'aov' => $financial ? $aov : null,
            'ad_spend' => $financial ? (int) $s->ad_spend : null,
            'roas' => $financial && (int) $s->ad_spend > 0 ? round($gmv / (int) $s->ad_spend, 2) : null,
            'orders_per_1000' => $views > 0 ? round($s->orders_count / $views * 1000, 1) : null,
            'snapshots' => (int) ($s->snapshots_count ?? 0),
        ];
    }

    /**
     * Daftar Jadwal LIVE, Jadwal Konten, dan log perubahan beserta siapa yang menginput/mengubah.
     * Dapat dipantau oleh Administrator, Owner, dan Karyawan.
     *
     * @return array<string, mixed>
     */
    private function scheduleAudit(): array
    {
        $fromDate = Carbon::now(self::TZ)->subDays(14)->toDateString();

        $liveSlots = LiveHostSlot::query()
            ->with(['crew:id,name,role,is_freelance', 'creator:id,name', 'updater:id,name'])
            ->whereDate('slot_date', '>=', $fromDate)
            ->orderByDesc('slot_date')
            ->orderBy('start_hour')
            ->limit(120)
            ->get()
            ->map(fn (LiveHostSlot $s): array => [
                'id' => $s->id,
                'slot_date' => $s->slot_date?->toDateString(),
                'start_hour' => (int) $s->start_hour,
                'end_hour' => (int) $s->end_hour,
                'lane' => $s->lane,
                'lane_label' => HostLiveScheduleService::LANES[$s->lane] ?? $s->lane,
                'crew_name' => $s->crew?->name,
                'location' => $s->location,
                'note' => $s->note,
                'created_by_name' => $s->creator?->name,
                'created_at' => $s->created_at?->timezone(self::TZ)->format('d M Y H.i'),
                'updated_by_name' => $s->updater?->name,
                'updated_at' => $s->updated_at?->timezone(self::TZ)->format('d M Y H.i'),
            ])
            ->values()
            ->all();

        $contentItems = ContentPlannerItem::query()
            ->with(['creator:id,name', 'updater:id,name', 'approver:id,name'])
            ->orderByDesc('updated_at')
            ->limit(120)
            ->get()
            ->map(fn (ContentPlannerItem $item): array => [
                'id' => $item->id,
                'post_date' => $item->post_date?->toDateString(),
                'post_time' => $item->post_time,
                'creator_name' => $item->creator_name,
                'title' => $item->title,
                'platforms' => array_values((array) $item->platforms),
                'status' => $item->status ?: 'SCHEDULED',
                'approval_status' => $item->approval_status,
                'created_by_name' => $item->creator?->name,
                'created_at' => $item->created_at?->timezone(self::TZ)->format('d M Y H.i'),
                'updated_by_name' => $item->updater?->name,
                'updated_at' => $item->updated_at?->timezone(self::TZ)->format('d M Y H.i'),
                'approved_by_name' => $item->approver?->name,
            ])
            ->values()
            ->all();

        $liveLogs = LiveScheduleLog::query()
            ->with('user:id,name')
            ->latest('id')
            ->limit(60)
            ->get()
            ->map(fn (LiveScheduleLog $l): array => [
                'key' => 'live-'.$l->id,
                'kind' => 'live',
                'action' => $l->action,
                'summary' => $l->summary,
                'affected_date' => $l->affected_date?->toDateString(),
                'actor' => $l->user?->name ?? 'Sistem',
                'at' => $l->created_at?->timezone(self::TZ)->format('d M Y H.i'),
                'sort_ts' => $l->created_at?->timestamp ?? 0,
            ]);

        $contentLogs = ContentPlannerLog::query()
            ->with('user:id,name')
            ->latest('id')
            ->limit(60)
            ->get()
            ->map(fn (ContentPlannerLog $l): array => [
                'key' => 'content-'.$l->id,
                'kind' => 'content',
                'action' => $l->action,
                'summary' => $l->summary,
                'affected_date' => $l->affected_date?->toDateString(),
                'actor' => $l->user?->name ?? 'Sistem',
                'at' => $l->created_at?->timezone(self::TZ)->format('d M Y H.i'),
                'sort_ts' => $l->created_at?->timestamp ?? 0,
            ]);

        $logs = $liveLogs
            ->concat($contentLogs)
            ->sortByDesc('sort_ts')
            ->take(100)
            ->values()
            ->map(function (array $row): array {
                unset($row['sort_ts']);

                return $row;
            })
            ->all();

        return [
            'live_slots' => $liveSlots,
            'content_items' => $contentItems,
            'logs' => $logs,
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
