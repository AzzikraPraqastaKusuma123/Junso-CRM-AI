<?php

namespace App\Services;

use App\Models\ContentDailyStat;
use App\Models\ContentPost;
use App\Models\LiveSession;
use App\Services\Assistant\GeminiAssistant;
use App\Services\Assistant\JunsoMarketingBrain;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Analisis AI LIVE Commerce (TikTok LIVE dan Shopee LIVE) serta Konten Video.
 * Seluruh angka funnel dihitung 100% di PHP/database (nol halusinasi aritmetika);
 * Gemini dengan otak JunsoMarketingBrain menulis narasi evaluasi layaknya manusia
 * senior marketing / Live Commerce Lead. Rupiah hanya tampil bila $financial = true (Owner).
 */
class LiveInsightService
{
    public const TZ = 'Asia/Jakarta';

    private const DAYS = 30;

    private const CACHE_MINUTES = 60;

    private const DAY_NAMES = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];

    public function __construct(private readonly GeminiAssistant $ai) {}

    /**
     * Analisis menyeluruh LIVE (TikTok dan Shopee) serta Konten 30 hari terakhir.
     *
     * @return array<string, mixed>
     */
    public function analyze(bool $financial, bool $refresh = false): array
    {
        $fingerprint = md5(implode('|', [
            LiveSession::query()->official()->where('is_live', false)->count(),
            ContentPost::query()->official()->count(),
        ]));
        $key = 'live-insight:v2:'.($financial ? 'fin' : 'ops').':'.now(self::TZ)->toDateString().':'.$fingerprint;
        if ($refresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, now()->addMinutes(self::CACHE_MINUTES), function () use ($financial): array {
            $facts = $this->facts($financial);
            $narrative = $facts['live']['sessions'] + $facts['content']['posts'] > 0
                ? $this->ai->write($this->prompt($facts, $financial), 'live.insight')
                : null;
            if ($narrative !== null && ! $financial) {
                $narrative = $this->stripMoney($narrative);
            }

            return [
                'summary' => $narrative ?? $this->fallback($facts, $financial),
                'engine' => $narrative !== null ? 'gemini' : 'rules',
                'highlights' => $this->highlights($facts),
                'facts' => $facts,
                'generated_at' => now()->toIso8601String(),
            ];
        });
    }

    /**
     * Analisis AI mendalam untuk SATU sesi LIVE (TikTok LIVE atau Shopee LIVE)
     * bergaya debriefing manusia tim marketing: Verdict, Bedah Funnel, Evaluasi Trafik
     * dan Produk Pin, serta 3 Aksi Konkret + Contoh Kalimat CTA untuk LIVE berikutnya.
     *
     * @return array<string, mixed>
     */
    public function analyzeSession(LiveSession $session, bool $financial, bool $refresh = false): array
    {
        $fingerprint = md5(implode('|', [
            $session->id,
            $session->updated_at?->timestamp ?? 0,
            $session->views_total,
            $session->orders_count,
            $financial ? $session->gmv : 0,
            count((array) ($session->traffic_sources_json ?? [])),
            count((array) ($session->pinned_products_json ?? [])),
        ]));
        $key = "live-session-ai:v1:{$session->id}:".($financial ? 'fin' : 'ops').':'.$fingerprint;
        if ($refresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, now()->addMinutes(self::CACHE_MINUTES), function () use ($session, $financial): array {
            $facts = $this->sessionFacts($session, $financial);
            $stages = $this->sessionFunnelStages($facts, $financial);
            $narrative = $this->ai->write($this->sessionPrompt($facts, $stages, $financial), 'live.session_insight');
            if ($narrative !== null && ! $financial) {
                $narrative = $this->stripMoney($narrative);
            }

            return [
                'session_id' => $session->id,
                'platform' => $session->platform,
                'verdict' => $this->sessionVerdict($facts, $stages),
                'summary' => $narrative ?? $this->sessionFallback($facts, $stages, $financial),
                'engine' => $narrative !== null ? 'gemini' : 'rules',
                'funnel_stages' => $stages,
                'actions' => $this->sessionActionPlan($facts, $stages, $financial),
                'generated_at' => now()->toIso8601String(),
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function facts(bool $financial): array
    {
        $today = now(self::TZ)->startOfDay();
        $from = $today->copy()->subDays(self::DAYS - 1);

        $sessions = LiveSession::query()
            ->official()
            ->where('started_at', '>=', $from->copy()->utc())
            ->where('is_live', false)
            ->orderBy('started_at')
            ->get();

        $views = fn (LiveSession $s): int => (int) ($s->views_total > 0 ? $s->views_total : $s->viewers_total);
        $wib = fn (LiveSession $s): Carbon => $s->started_at->copy()->timezone(self::TZ);

        $last7 = $sessions->filter(fn (LiveSession $s): bool => $wib($s)->gte($today->copy()->subDays(6)));
        $prev7 = $sessions->filter(fn (LiveSession $s): bool => $wib($s)->lt($today->copy()->subDays(6)) && $wib($s)->gte($today->copy()->subDays(13)));

        $byHour = $sessions->groupBy(fn (LiveSession $s): int => (int) $wib($s)->format('G'))
            ->map(fn (Collection $g, int $h): array => ['slot' => sprintf('%02d.00–%02d.00', $h, ($h + 1) % 24), 'sessions' => $g->count(), 'avg_views' => (int) round($g->avg($views)), 'orders' => (int) $g->sum('orders_count')])
            ->sortByDesc('avg_views')->values();
        $byDay = $sessions->groupBy(fn (LiveSession $s): int => (int) $wib($s)->dayOfWeek)
            ->map(fn (Collection $g, int $d): array => ['day' => self::DAY_NAMES[$d], 'sessions' => $g->count(), 'avg_views' => (int) round($g->avg($views))])
            ->sortByDesc('avg_views')->values();
        $byHost = $sessions->groupBy('host_name')
            ->map(fn (Collection $g, string $host): array => [
                'host' => $host,
                'sessions' => $g->count(),
                'avg_views' => (int) round($g->avg($views)),
                'orders' => (int) $g->sum('orders_count'),
                'avg_minutes' => (int) round($g->avg(fn (LiveSession $s): int => $s->durationMinutes())),
            ])->sortByDesc('avg_views')->values();

        $byPlatform = $sessions->groupBy(fn (LiveSession $s): string => $s->platform === 'shopee' ? 'shopee' : 'tiktok')
            ->map(function (Collection $g, string $plat) use ($views, $financial): array {
                $v = (int) $g->sum($views);
                $imp = (int) $g->sum('live_impressions');
                $clk = (int) $g->sum('product_clicks');
                $ord = (int) $g->sum('orders_count');
                $atc = (int) $g->sum('add_to_cart_count');
                $watchRows = $g->filter(fn (LiveSession $s): bool => (int) $s->avg_watch_seconds > 0);
                $enterRows = $g->filter(fn (LiveSession $s): bool => (float) $s->enter_room_rate_pct > 0);
                $ctrRows = $g->filter(fn (LiveSession $s): bool => (float) $s->ctr_pct > 0);
                $ctorRows = $g->filter(fn (LiveSession $s): bool => (float) $s->click_to_order_pct > 0 || (float) $s->ctor_sku_pct > 0);

                $row = [
                    'platform' => $plat === 'shopee' ? 'Shopee LIVE' : 'TikTok LIVE',
                    'sessions' => $g->count(),
                    'total_views' => $v,
                    'total_impressions' => $imp,
                    'avg_enter_room_rate_pct' => $enterRows->isNotEmpty() ? round((float) $enterRows->avg('enter_room_rate_pct'), 2) : null,
                    'avg_watch_seconds' => $watchRows->isNotEmpty() ? (int) round((float) $watchRows->avg('avg_watch_seconds')) : null,
                    'product_clicks' => $clk,
                    'atc' => $atc,
                    'avg_ctr_pct' => $ctrRows->isNotEmpty() ? round((float) $ctrRows->avg('ctr_pct'), 2) : null,
                    'avg_ctor_pct' => $ctorRows->isNotEmpty() ? round((float) $ctorRows->avg(fn (LiveSession $s): float => max((float) $s->click_to_order_pct, (float) $s->ctor_sku_pct)), 2) : null,
                    'orders' => $ord,
                    'units' => (int) $g->sum('units_sold'),
                ];
                if ($financial) {
                    $gmv = (int) $g->sum('gmv');
                    $row['gmv'] = $gmv;
                    $row['watch_gpm'] = $v > 0 && $gmv > 0 ? (int) round($gmv / ($v / 1000)) : 0;
                }

                return $row;
            })->values()->all();

        // Agregasi sumber trafik & produk pin teratas across sesi 30 hari.
        $trafficAgg = [];
        $pinnedAgg = [];
        foreach ($sessions as $s) {
            foreach ((array) ($s->traffic_sources_json ?? []) as $ts) {
                if (! is_array($ts) || ! empty($ts['parent'])) {
                    continue;
                }
                $name = (string) ($ts['name'] ?? $ts['code'] ?? '');
                if ($name === '') {
                    continue;
                }
                $trafficAgg[$name] ??= ['channel' => $name, 'impressions' => 0, 'views' => 0, 'gmv' => 0];
                $trafficAgg[$name]['impressions'] += (int) ($ts['impressions'] ?? 0);
                $trafficAgg[$name]['views'] += (int) ($ts['views'] ?? 0);
                $trafficAgg[$name]['gmv'] += (int) ($ts['gmv_idr'] ?? 0);
            }
            foreach ((array) ($s->pinned_products_json ?? []) as $pp) {
                if (! is_array($pp)) {
                    continue;
                }
                $name = Str::limit((string) ($pp['name'] ?? ''), 55);
                if ($name === '') {
                    continue;
                }
                $pinnedAgg[$name] ??= ['name' => $name, 'impressions' => 0, 'clicks' => 0, 'atc' => 0, 'orders' => 0, 'items_sold' => 0, 'gmv' => 0];
                $pinnedAgg[$name]['impressions'] += (int) ($pp['impressions'] ?? 0);
                $pinnedAgg[$name]['clicks'] += (int) ($pp['clicks'] ?? 0);
                $pinnedAgg[$name]['atc'] += (int) ($pp['atc'] ?? 0);
                $pinnedAgg[$name]['orders'] += (int) ($pp['sku_orders'] ?? $pp['main_orders'] ?? 0);
                $pinnedAgg[$name]['items_sold'] += (int) ($pp['items_sold'] ?? 0);
                $pinnedAgg[$name]['gmv'] += (int) ($pp['direct_gmv'] ?? 0);
            }
        }

        $topTraffic = collect($trafficAgg)
            ->sortByDesc(fn (array $t): array => [$t['gmv'], $t['views'], $t['impressions']])
            ->take(5)
            ->map(function (array $t) use ($financial): array {
                if (! $financial) {
                    unset($t['gmv']);
                }

                return $t;
            })->values()->all();

        $topPinned = collect($pinnedAgg)
            ->sortByDesc(fn (array $p): array => [$p['items_sold'], $p['clicks'], $p['impressions']])
            ->take(5)
            ->map(function (array $p) use ($financial): array {
                if (! $financial) {
                    unset($p['gmv']);
                }

                return $p;
            })->values()->all();

        $totalViews = (int) $sessions->sum($views);
        $totalImpressions = (int) $sessions->sum('live_impressions');
        $totalClicks = (int) $sessions->sum('product_clicks');
        $totalAtc = (int) $sessions->sum('add_to_cart_count');
        $orders = (int) $sessions->sum('orders_count');
        $watchNonZero = $sessions->filter(fn (LiveSession $s): bool => (int) $s->avg_watch_seconds > 0);
        $enterNonZero = $sessions->filter(fn (LiveSession $s): bool => (float) $s->enter_room_rate_pct > 0);
        $ctrNonZero = $sessions->filter(fn (LiveSession $s): bool => (float) $s->ctr_pct > 0);

        $posts = ContentPost::query()->official()->where('posted_at', '>=', $from->copy()->utc())->get();
        $gain7 = $this->contentGain7($today);

        $live = [
            'sessions' => $sessions->count(),
            'total_minutes' => (int) $sessions->sum(fn (LiveSession $s): int => $s->durationMinutes()),
            'total_impressions' => $totalImpressions,
            'total_views' => $totalViews,
            'avg_views' => $sessions->count() > 0 ? (int) round($totalViews / $sessions->count()) : 0,
            'avg_enter_room_rate_pct' => $enterNonZero->isNotEmpty() ? round((float) $enterNonZero->avg('enter_room_rate_pct'), 2) : null,
            'avg_watch_seconds' => $watchNonZero->isNotEmpty() ? (int) round((float) $watchNonZero->avg('avg_watch_seconds')) : null,
            'avg_peak' => (int) round((float) $sessions->avg('peak_viewers')),
            'engaged_viewers' => (int) $sessions->sum('engaged_viewers'),
            'product_clicks' => $totalClicks,
            'add_to_cart' => $totalAtc,
            'avg_ctr_pct' => $ctrNonZero->isNotEmpty() ? round((float) $ctrNonZero->avg('ctr_pct'), 2) : null,
            'orders' => $orders,
            'units' => (int) $sessions->sum('units_sold'),
            'orders_per_1000_views' => $totalViews > 0 ? round($orders / $totalViews * 1000, 1) : null,
            'new_followers' => (int) $sessions->sum('new_followers'),
            'last7' => ['sessions' => $last7->count(), 'views' => (int) $last7->sum($views), 'orders' => (int) $last7->sum('orders_count')],
            'prev7' => ['sessions' => $prev7->count(), 'views' => (int) $prev7->sum($views), 'orders' => (int) $prev7->sum('orders_count')],
            'by_platform' => $byPlatform,
            'best_hours' => $byHour->take(3)->all(),
            'best_days' => $byDay->take(3)->all(),
            'hosts' => $byHost->take(5)->all(),
            'top_traffic_sources' => $topTraffic,
            'top_pinned_products' => $topPinned,
            'top_sessions' => $sessions->sortByDesc($views)->take(3)->map(fn (LiveSession $s): array => [
                'platform' => $s->platform,
                'host' => $s->host_name,
                'title' => Str::limit((string) $s->title, 60),
                'date' => $wib($s)->locale('id')->translatedFormat('D j M, H.i'),
                'views' => $views($s),
                'orders' => (int) $s->orders_count,
            ])->values()->all(),
        ];
        if ($financial) {
            $gmvTotal = (int) $sessions->sum('gmv');
            $live['gmv'] = $gmvTotal;
            $live['ad_spend'] = (int) $sessions->sum('ad_spend');
            $live['watch_gpm'] = $totalViews > 0 && $gmvTotal > 0 ? (int) round($gmvTotal / ($totalViews / 1000)) : 0;
            $live['gmv_per_hour'] = $live['total_minutes'] > 0 && $gmvTotal > 0 ? (int) round($gmvTotal / ($live['total_minutes'] / 60)) : 0;
        }

        $byPillar = $posts->groupBy('pillar')->map(fn (Collection $g, string $p): array => [
            'pillar' => ContentPost::pillarLabel($p),
            'posts' => $g->count(),
            'avg_views' => (int) round((float) $g->avg('views')),
        ])->sortByDesc('avg_views')->values();

        $content = [
            'posts' => $posts->count(),
            'total_views' => (int) $posts->sum('views'),
            'avg_views' => (int) round((float) $posts->avg('views')),
            'views_gained_7d' => $gain7,
            'orders' => (int) $posts->sum('orders_count'),
            'pillars' => $byPillar->take(4)->all(),
            'top_posts' => $posts->sortByDesc('views')->take(3)->map(fn (ContentPost $p): array => [
                'platform' => $p->platform,
                'title' => Str::limit((string) $p->title, 60),
                'views' => (int) $p->views,
                'orders' => (int) $p->orders_count,
            ])->values()->all(),
        ];
        if ($financial) {
            $content['gmv'] = (int) $posts->sum('gmv');
        }

        return [
            'period' => ['from' => $from->toDateString(), 'to' => $today->toDateString(), 'days' => self::DAYS],
            'live' => $live,
            'content' => $content,
        ];
    }

    /**
     * Kumpulkan seluruh fakta funnel terukur untuk SATU sesi LIVE (TikTok atau Shopee)
     * plus baseline 30 hari akun yang sama agar evaluasi AI kontekstual dan jujur.
     *
     * @return array<string, mixed>
     */
    public function sessionFacts(LiveSession $s, bool $financial): array
    {
        $views = (int) ($s->views_total > 0 ? $s->views_total : $s->viewers_total);
        $minutes = max(1, $s->durationMinutes());
        $hours = $minutes / 60;
        $wib = $s->started_at->copy()->timezone(self::TZ);

        $peers = LiveSession::query()
            ->official()
            ->where('platform', $s->platform)
            ->where('is_live', false)
            ->where('id', '!=', $s->id)
            ->where('started_at', '>=', now()->subDays(30))
            ->get();

        $peerAvgViews = $peers->isNotEmpty()
            ? (int) round($peers->avg(fn (LiveSession $p): int => (int) ($p->views_total > 0 ? $p->views_total : $p->viewers_total)))
            : null;
        $peerAvgWatch = $peers->filter(fn (LiveSession $p): bool => (int) $p->avg_watch_seconds > 0)->isNotEmpty()
            ? (int) round((float) $peers->filter(fn (LiveSession $p): bool => (int) $p->avg_watch_seconds > 0)->avg('avg_watch_seconds'))
            : null;
        $peerAvgCtr = $peers->filter(fn (LiveSession $p): bool => (float) $p->ctr_pct > 0)->isNotEmpty()
            ? round((float) $peers->filter(fn (LiveSession $p): bool => (float) $p->ctr_pct > 0)->avg('ctr_pct'), 2)
            : null;

        $trafficAll = (array) ($s->traffic_sources_json ?? []);
        $topLevelTraffic = array_values(array_filter($trafficAll, static fn ($t): bool => is_array($t) && empty($t['parent'])));
        $trafficClean = array_map(function (array $t) use ($financial): array {
            $row = [
                'channel' => (string) ($t['name'] ?? $t['code'] ?? ''),
                'impressions' => (int) ($t['impressions'] ?? 0),
                'impressions_share_pct' => (float) ($t['impressions_share_pct'] ?? 0),
                'views' => (int) ($t['views'] ?? 0),
                'views_share_pct' => (float) ($t['views_share_pct'] ?? 0),
                'enter_room_rate_pct' => (float) ($t['enter_room_rate_pct'] ?? 0),
                'product_click_rate_pct' => (float) ($t['product_click_rate_pct'] ?? 0),
                'ctor_sku_pct' => (float) ($t['ctor_sku_pct'] ?? 0),
                'gmv_share_pct' => (float) ($t['gmv_share_pct'] ?? 0),
            ];
            if ($financial) {
                $row['gmv_idr'] = (int) ($t['gmv_idr'] ?? 0);
            }

            return $row;
        }, array_slice($topLevelTraffic, 0, 8));

        $pinnedAll = (array) ($s->pinned_products_json ?? []);
        $pinnedClean = array_map(function (array $p) use ($financial): array {
            $row = [
                'name' => Str::limit((string) ($p['name'] ?? ''), 65),
                'impressions' => (int) ($p['impressions'] ?? 0),
                'clicks' => (int) ($p['clicks'] ?? 0),
                'atc' => (int) ($p['atc'] ?? 0),
                'ctr_pct' => (float) ($p['ctr_pct'] ?? 0),
                'ctor_sku_pct' => (float) ($p['ctor_sku_pct'] ?? $p['ctor_main_pct'] ?? 0),
                'orders' => (int) ($p['sku_orders'] ?? $p['main_orders'] ?? 0),
                'items_sold' => (int) ($p['items_sold'] ?? 0),
            ];
            if ($financial) {
                $row['direct_gmv'] = (int) ($p['direct_gmv'] ?? 0);
            }

            return $row;
        }, array_slice($pinnedAll, 0, 12));

        $winningProducts = array_values(array_filter($pinnedClean, static fn (array $p): bool => $p['items_sold'] > 0 || $p['orders'] > 0));
        $clickedNoOrder = array_values(array_filter($pinnedClean, static fn (array $p): bool => ($p['clicks'] >= 2 || $p['atc'] >= 1) && $p['orders'] === 0 && $p['items_sold'] === 0));
        $seenNoClick = array_values(array_filter($pinnedClean, static fn (array $p): bool => $p['impressions'] >= 30 && $p['clicks'] === 0));

        $facts = [
            'platform' => $s->platform === 'shopee' ? 'Shopee LIVE' : 'TikTok LIVE',
            'platform_code' => $s->platform,
            'host' => $s->host_name,
            'title' => $s->title ?: 'Tanpa judul',
            'waktu_wib' => $wib->locale('id')->translatedFormat('l, j M Y · H.i').' WIB',
            'durasi_menit' => $minutes,
            'discovery' => [
                'impressions' => (int) $s->live_impressions,
                'enter_room_rate_pct' => round((float) $s->enter_room_rate_pct, 2),
                'views' => $views,
                'unique_viewers' => (int) $s->unique_viewers,
                'traffic_sources' => $trafficClean,
            ],
            'retention_engagement' => [
                'avg_watch_seconds' => (int) $s->avg_watch_seconds,
                'pcu' => (int) $s->peak_viewers,
                'acu' => (int) $s->acu,
                'engaged_viewers' => (int) $s->engaged_viewers,
                'over_1m_view_rate_pct' => round((float) $s->over_1m_view_rate_pct, 2),
                'likes' => (int) $s->likes_count,
                'comments' => (int) $s->comments_count,
                'comment_rate_pct' => round((float) $s->comment_rate_pct, 2),
                'shares' => (int) $s->shares_count,
                'new_followers' => (int) $s->new_followers,
            ],
            'conversion' => [
                'product_impressions' => (int) $s->product_impressions,
                'product_clicks' => (int) $s->product_clicks,
                'atc' => (int) $s->add_to_cart_count,
                'products_pinned' => (int) $s->products_pinned,
                'ctr_pct' => round((float) $s->ctr_pct, 2),
                'ctor_main_pct' => round((float) $s->click_to_order_pct, 2),
                'ctor_sku_pct' => round((float) $s->ctor_sku_pct, 2),
                'order_rate_sku_pct' => round((float) $s->order_rate_sku_pct, 2),
                'payment_rate_pct' => round((float) $s->payment_rate_pct, 2),
                'orders' => (int) $s->orders_count,
                'main_orders' => (int) $s->main_orders_count,
                'created_sku_orders' => (int) $s->created_sku_orders_count,
                'buyers' => (int) $s->buyers_count,
                'units_sold' => (int) $s->units_sold,
                'orders_per_hour' => round($s->orders_count / $hours, 2),
                'orders_per_1000_views' => $views > 0 ? round($s->orders_count / $views * 1000, 1) : 0.0,
            ],
            'pinned_products' => [
                'total' => count($pinnedAll),
                'winning' => array_slice($winningProducts, 0, 4),
                'clicked_no_order' => array_slice($clickedNoOrder, 0, 4),
                'seen_no_click' => array_slice($seenNoClick, 0, 3),
            ],
            'baseline_30d' => [
                'peer_sessions' => $peers->count(),
                'avg_views' => $peerAvgViews,
                'avg_watch_seconds' => $peerAvgWatch,
                'avg_ctr_pct' => $peerAvgCtr,
            ],
        ];

        if ($financial) {
            $gmv = (int) $s->gmv;
            $watchGpm = (int) $s->watch_gpm ?: ($views > 0 && $gmv > 0 ? (int) round($gmv / ($views / 1000)) : 0);
            $showGpm = (int) $s->show_gpm ?: ((int) $s->live_impressions > 0 && $gmv > 0 ? (int) round($gmv / ((int) $s->live_impressions / 1000)) : 0);
            $gmvPerHour = (int) $s->gmv_per_hour ?: ($gmv > 0 ? (int) round($gmv / $hours) : 0);
            $aov = (int) $s->aov ?: ($s->orders_count > 0 && $gmv > 0 ? (int) round($gmv / $s->orders_count) : 0);

            $facts['financials'] = [
                'direct_gmv_rp' => $gmv,
                'attributed_gmv_rp' => max($gmv, (int) $s->attributed_gmv),
                'watch_gpm_rp' => $watchGpm,
                'show_gpm_rp' => $showGpm,
                'gmv_per_hour_rp' => $gmvPerHour,
                'aov_abs_rp' => $aov,
                'avg_price_rp' => (int) $s->avg_price,
                'ad_spend_rp' => (int) $s->ad_spend,
                'roas' => $s->ad_spend > 0 ? round($gmv / $s->ad_spend, 2) : null,
            ];
        }

        return $facts;
    }

    /**
     * Diagnosa status 4 tahap funnel (Discovery -> Retention -> Product Interest -> Checkout)
     * secara deterministik agar tampilan visual & AI konsisten.
     *
     * @param  array<string, mixed>  $f
     * @return list<array{key: string, label: string, metric: string, status: string, note: string}>
     */
    private function sessionFunnelStages(array $f, bool $financial): array
    {
        $disc = $f['discovery'];
        $ret = $f['retention_engagement'];
        $conv = $f['conversion'];
        $isShopee = $f['platform_code'] === 'shopee';

        // 1. Discovery & Traffic
        $views = (int) $disc['views'];
        $enter = (float) $disc['enter_room_rate_pct'];
        $imp = (int) $disc['impressions'];
        if ($isShopee) {
            $discStatus = $views >= 1000 ? 'strong' : ($views >= 300 ? 'ok' : 'leak');
            $discMetric = $this->n($views).' views · PCU '.$this->n((int) $ret['pcu']);
            $discNote = $views >= 1000
                ? 'Arus penonton masuk kuat; pertahankan cover, judul promo, dan jam tayang ini.'
                : ($views >= 300
                    ? 'Trafik cukup masuk, tetapi masih bisa didorong lewat pengingat follower dan banner voucher sebelum mulai.'
                    : 'Jangkauan ruang LIVE masih tipis; perbaiki judul promo, thumbnail, dan tebar teaser video 30 menit sebelum LIVE.');
        } elseif ($imp > 0) {
            $discStatus = $enter >= 10.0 ? 'strong' : ($enter >= 4.0 ? 'ok' : 'leak');
            $discMetric = $this->pctStr($enter).' enter rate ('.$this->n($views).' / '.$this->n($imp).' imp)';
            $discNote = $enter >= 10.0
                ? 'Daya tarik frame pertama bagus — banyak penonton yang melihat preview langsung masuk ruang LIVE.'
                : ($enter >= 4.0
                    ? 'Rasio masuk room cukup wajar, tapi frame pembuka dan tulisan promo di layar masih bisa dibuat lebih jelas.'
                    : 'Banyak orang cuma lewat di feed tanpa masuk room. Cek pencahayaan, visual produk di kamera, dan papan promo 3 detik pertama.');
        } else {
            $discStatus = $views >= 500 ? 'strong' : ($views >= 150 ? 'ok' : 'leak');
            $discMetric = $this->n($views).' views · '.$this->n((int) $disc['unique_viewers']).' penonton unik';
            $discNote = $views >= 150
                ? 'Penonton sudah mulai terkumpul di ruang LIVE.'
                : 'Volume penonton masih rendah; uji jam tayang lain atau dorong video pendek pemicu trafik sebelum LIVE.';
        }

        // 2. Retention & Engagement
        $watch = (int) $ret['avg_watch_seconds'];
        $engaged = (int) $ret['engaged_viewers'];
        $comments = (int) $ret['comments'];
        $retStatus = $watch >= 75 ? 'strong' : ($watch >= 40 ? 'ok' : ($watch > 0 ? 'leak' : 'no_data'));
        $retMetric = $watch > 0
            ? ($watch.' dtk rata-rata'.($engaged > 0 ? ' · '.$this->n($engaged).' betah >1 mnt' : ''))
            : ($this->n($comments).' komen · '.$this->n((int) $ret['likes']).' like');
        $retNote = match ($retStatus) {
            'strong' => 'Penonton betah menonton ('.$watch.' detik) — gaya bawakan host dan ritme demo sudah cukup menahan perhatian.',
            'ok' => 'Durasi tonton sedang ('.$watch.' detik). Selipkan pertanyaan ringan setiap 3 menit agar komentar naik dan penonton tidak cepat keluar.',
            'leak' => 'Penonton cepat keluar ('.$watch.' detik). Hindari jeda diam terlalu lama; ulangi manfaat produk dan promo secara ringkas tiap 2 menit.',
            default => 'Data durasi tonton belum tercatat dari platform; pantau rasio komentar ('.$this->n($comments).' komen) untuk membaca keterlibatan penonton.',
        };

        // 3. Product Interest (CTR / ATC)
        $ctr = (float) $conv['ctr_pct'];
        $clicks = (int) $conv['product_clicks'];
        $atc = (int) $conv['atc'];
        $ctrTarget = $isShopee ? 15.0 : 5.0;
        $ctrOk = $isShopee ? 8.0 : 2.5;
        $intStatus = $ctr >= $ctrTarget || ($isShopee && $atc >= 50)
            ? 'strong'
            : ($ctr >= $ctrOk || $clicks >= 10 || $atc >= 10 ? 'ok' : 'leak');
        $intMetric = $isShopee
            ? ('CTR '.$this->pctStr($ctr).' · '.$this->n($atc).' ATC')
            : ('CTR '.$this->pctStr($ctr).' · '.$this->n($clicks).' klik'.($atc > 0 ? ' · '.$this->n($atc).' ATC' : ''));
        $intNote = match ($intStatus) {
            'strong' => 'Penonton tertarik mengecek keranjang dan produk yang ditawarkan.',
            'ok' => 'Minat klik keranjang sudah ada, tapi belum merata. Sebutkan nomor etalase secara eksplisit saat demo tekstur produk.',
            default => 'Kebocoran ada di ajakan buka keranjang — penonton menonton tapi tidak terdorong mengklik produk pin. Pin 1 produk hero tiap 10 menit dan arahkan langsung ke etalase.',
        };

        // 4. Checkout & Sales (CTOR)
        $orders = (int) $conv['orders'];
        $ctor = max((float) $conv['ctor_sku_pct'], (float) $conv['ctor_main_pct']);
        $convStatus = ($orders > 0 && $ctor >= 8.0) ? 'strong' : ($orders > 0 ? 'ok' : 'leak');
        $convMetric = $orders > 0
            ? ($this->n($orders).' pesanan · CTOR '.$this->pctStr($ctor).($financial && ($f['financials']['direct_gmv_rp'] ?? 0) > 0 ? ' · Rp '.$this->n((int) $f['financials']['direct_gmv_rp']) : ''))
            : ('0 pesanan ('.$this->n($clicks).' klik'.($atc > 0 ? ', '.$this->n($atc).' ATC' : '').')');
        $convNote = match ($convStatus) {
            'strong' => 'Konversi klik ke beli kuat (CTOR '.$this->pctStr($ctor).'). Produk dan penawaran saat ini cocok dengan kebutuhan penonton.',
            'ok' => 'Sudah terjadi transaksi, namun sebagian peminat masih ragu di halaman produk. Perjelas bonus/voucher, ongkir, dan cara pakai sesuai jenis kulit.',
            default => ($clicks > 0 || $atc > 0)
                ? 'Ada minat klik/keranjang tapi batal checkout. Cek harga akhir setelah ongkir, kejelasan varian produk, dan tawarkan bundling ukuran uji/entry price lebih terjangkau.'
                : 'Belum ada transaksi karena funnel klik produk masih sepi. Fokus dulu menaikkan klik keranjang pada produk paling ringan harganya.',
        };

        return [
            ['key' => 'discovery', 'label' => '1. Tarik Penonton', 'metric' => $discMetric, 'status' => $discStatus, 'note' => $discNote],
            ['key' => 'retention', 'label' => '2. Tahan Penonton', 'metric' => $retMetric, 'status' => $retStatus, 'note' => $retNote],
            ['key' => 'interest', 'label' => '3. Klik Keranjang', 'metric' => $intMetric, 'status' => $intStatus, 'note' => $intNote],
            ['key' => 'conversion', 'label' => '4. Checkout Beli', 'metric' => $convMetric, 'status' => $convStatus, 'note' => $convNote],
        ];
    }

    /**
     * @param  array<string, mixed>  $f
     * @param  list<array{key: string, label: string, metric: string, status: string, note: string}>  $stages
     * @return array{tone: string, title: string, subtitle: string}
     */
    private function sessionVerdict(array $f, array $stages): array
    {
        $leaks = array_values(array_filter($stages, static fn (array $st): bool => $st['status'] === 'leak'));
        $strongs = array_values(array_filter($stages, static fn (array $st): bool => $st['status'] === 'strong'));
        $orders = (int) $f['conversion']['orders'];

        if ($orders > 0 && count($strongs) >= 2 && $leaks === []) {
            return [
                'tone' => 'positive',
                'title' => 'Sesi Sehat dan Layak Direplikasi',
                'subtitle' => 'Trafik, retensi, dan konversi bekerja sejalan — jadikan susunan pin dan gaya demo sesi ini acuan tim.',
            ];
        }
        if ($orders > 0 && count($leaks) >= 1) {
            $firstLeak = $leaks[0]['label'];

            return [
                'tone' => 'info',
                'title' => 'Sudah Menghasilkan Penjualan, Ada Celah di '.$firstLeak,
                'subtitle' => 'Penjualan sudah masuk, tetapi omzet bisa naik cepat begitu hambatan di tahap '.$firstLeak.' dibenahi.',
            ];
        }
        if ($orders === 0 && ((int) $f['retention_engagement']['avg_watch_seconds'] >= 60 || (int) $f['conversion']['product_clicks'] > 0)) {
            return [
                'tone' => 'warning',
                'title' => 'Penonton Betah, tetapi Konversi Keranjang Bocor',
                'subtitle' => 'Host berhasil menahan perhatian penonton, namun penawaran produk/CTA belum cukup mendorong checkout.',
            ];
        }

        return [
            'tone' => 'warning',
            'title' => 'Perlu Pembenahan Funnel dari Pembukaan hingga Penawaran',
            'subtitle' => 'Trafik dan konversi masih di bawah target; perbaiki hook visual 3 detik pertama, urutan demo, dan produk pembuka.',
        ];
    }

    /**
     * Maksimal 3 langkah konkret untuk LIVE berikutnya (ditampilkan juga di UI sebagai checklist host/operator).
     *
     * @param  array<string, mixed>  $f
     * @param  list<array{key: string, label: string, metric: string, status: string, note: string}>  $stages
     * @return list<array{owner: string, title: string, detail: string}>
     */
    private function sessionActionPlan(array $f, array $stages, bool $financial): array
    {
        $actions = [];
        $pinned = $f['pinned_products'];
        $traffic = (array) ($f['discovery']['traffic_sources'] ?? []);

        // 1. Evaluasi produk pin yang diklik tapi tidak jadi beli
        if (! empty($pinned['clicked_no_order'])) {
            $p = $pinned['clicked_no_order'][0];
            $actions[] = [
                'owner' => 'Host dan Merchandiser',
                'title' => 'Bongkar hambatan checkout pada '.$p['name'],
                'detail' => "Produk ini menarik perhatian ({$p['clicks']} klik, {$p['atc']} ATC) tetapi 0 transaksi. Saat LIVE berikutnya, jelaskan langsung cara pakai, isi bersih, estimasi habis berapa bulan, dan sebutkan promo/voucher pengiriman di layar.",
            ];
        } elseif (! empty($pinned['winning'])) {
            $p = $pinned['winning'][0];
            $actions[] = [
                'owner' => 'Host LIVE',
                'title' => 'Jadikan '.$p['name'].' sebagai produk pembuka (Hero Pin)',
                'detail' => "Produk ini terbukti paling cepat menghasilkan transaksi ({$p['items_sold']} terjual, CTOR {$this->pctStr((float) $p['ctor_sku_pct'])}). Pin di 15 menit pertama untuk memancing checkout awal agar algoritma mendorong distribusi ruang LIVE.",
            ];
        }

        // 2. Evaluasi produk banyak impresi tapi 0 klik (biasanya terlalu mahal / paket terlalu besar)
        if (! empty($pinned['seen_no_click'])) {
            $p = $pinned['seen_no_click'][0];
            $actions[] = [
                'owner' => 'Operator LIVE',
                'title' => 'Kurangi durasi pin '.$p['name'].' dan ganti dengan produk entry-level',
                'detail' => "Sudah tampil {$p['impressions']} kali di layar tetapi 0 klik. Pembeli baru biasanya ragu langsung ambil paket besar; pancing dulu dengan 1 produk tunggal harian lalu upsell ke paket setelah mereka bertanya di komentar.",
            ];
        }

        // 3. Evaluasi sumber trafik mismatch (mis. FYP impresi tinggi tapi 0 transaksi)
        $fyp = collect($traffic)->first(fn (array $t): bool => str_contains(strtolower($t['channel']), 'for you'));
        $liveFeed = collect($traffic)->first(fn (array $t): bool => str_contains(strtolower($t['channel']), 'live feed'));
        if ($fyp !== null && (float) $fyp['impressions_share_pct'] >= 50.0 && (float) $fyp['gmv_share_pct'] === 0.0) {
            $extra = $liveFeed !== null && (float) $liveFeed['gmv_share_pct'] > 0
                ? " Sementara LIVE Feed yang cuma {$this->pctStr((float) $liveFeed['impressions_share_pct'])} impresi justru menyumbang {$this->pctStr((float) $liveFeed['gmv_share_pct'])} transaksi."
                : '';
            $actions[] = [
                'owner' => 'Tim Kreatif dan Host',
                'title' => 'Perkuat hook visual untuk penonton For You Feed',
                'detail' => "Sebesar {$this->pctStr((float) $fyp['impressions_share_pct'])} impresi datang dari For You Feed namun belum menghasilkan pembelian.{$extra} Pasang tulisan masalah kulit pria yang jelas di layar (misal kulit berminyak/kusam) dan langsung tunjukkan demo tekstur di 5 detik pertama.",
            ];
        }

        // 4. Lengkapi dari tahap funnel yang bocor bila masih < 3 aksi
        foreach ($stages as $st) {
            if (count($actions) >= 3) {
                break;
            }
            if ($st['status'] === 'leak') {
                $actions[] = [
                    'owner' => $st['key'] === 'discovery' ? 'Tim Konten dan Operator' : 'Host LIVE',
                    'title' => 'Benahi tahap '.$st['label'],
                    'detail' => $st['note'],
                ];
            }
        }

        // 5. Khusus Owner bila ROAS iklan rendah
        if ($financial && isset($f['financials']['roas']) && $f['financials']['roas'] !== null && $f['financials']['roas'] < 2.0 && count($actions) < 3) {
            $actions[] = [
                'owner' => 'Owner / Ads Manager',
                'title' => 'Evaluasi belanja iklan LIVE (ROAS '.$f['financials']['roas'].'x)',
                'detail' => 'Belanja iklan belum memberi ruang margin yang nyaman. Pastikan CTR produk organik di atas 5% dulu sebelum menaikkan anggaran boost LIVE.',
            ];
        }

        if ($actions === []) {
            $actions[] = [
                'owner' => 'Host dan Operator LIVE',
                'title' => 'Pertahankan pola menang dan uji 1 variasi promo',
                'detail' => 'Ulangi jam tayang, urutan produk pin, dan gaya demo sesi ini di LIVE berikutnya, lalu uji 1 variasi penawaran (misal bonus atau voucher terbatas 10 menit) untuk mendorong repeat checkout.',
            ];
        }

        return array_slice($actions, 0, 3);
    }

    private function contentGain7(CarbonInterface $today): int
    {
        $since = $today->copy()->subDays(7)->toDateString();
        $total = 0;
        $rows = ContentDailyStat::query()
            ->whereHas('post', fn ($q) => $q->official())
            ->whereDate('stat_date', '>=', $since)
            ->orderBy('content_post_id')
            ->orderBy('stat_date')
            ->get(['content_post_id', 'stat_date', 'views']);
        foreach ($rows->groupBy('content_post_id') as $g) {
            $total += max(0, (int) $g->last()->views - (int) $g->first()->views);
        }

        return $total;
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return list<array{tone: string, title: string, text: string}>
     */
    private function highlights(array $facts): array
    {
        $l = $facts['live'];
        $c = $facts['content'];
        $out = [];

        if (($l['best_hours'][0] ?? null) !== null && $l['sessions'] >= 2) {
            $h = $l['best_hours'][0];
            $out[] = ['tone' => 'positive', 'title' => "Jam LIVE terbaik {$h['slot']} WIB", 'text' => "Rata-rata {$this->n($h['avg_views'])} view per sesi dari {$h['sessions']} sesi ({$h['orders']} pesanan)."];
        }
        if (($l['avg_watch_seconds'] ?? null) !== null && $l['sessions'] >= 1) {
            $w = (int) $l['avg_watch_seconds'];
            $out[] = $w >= 60
                ? ['tone' => 'positive', 'title' => "Retensi tonton kuat ({$w} detik)", 'text' => 'Penonton cukup betah di room — fokus sekarang mengarahkan perhatian ke klik keranjang.']
                : ['tone' => 'warning', 'title' => "Durasi tonton masih singkat ({$w} detik)", 'text' => 'Percepat ritme demo produk dan pancing interaksi komentar setiap 2–3 menit.'];
        }
        if ($l['prev7']['views'] > 0) {
            $pct = (int) round(($l['last7']['views'] - $l['prev7']['views']) / $l['prev7']['views'] * 100);
            $out[] = $pct >= 0
                ? ['tone' => 'positive', 'title' => "View LIVE naik {$pct}%", 'text' => '7 hari terakhir dibanding 7 hari sebelumnya.']
                : ['tone' => 'warning', 'title' => 'View LIVE turun '.abs($pct).'%', 'text' => 'Coba jam tayang terbaik dan teaser video 30 menit sebelum LIVE minggu ini.'];
        }
        if ($l['orders_per_1000_views'] !== null && $l['total_views'] >= 500 && $l['orders_per_1000_views'] < 3) {
            $out[] = ['tone' => 'warning', 'title' => 'Konversi keranjang masih tipis', 'text' => "Baru {$l['orders_per_1000_views']} pesanan per 1.000 view. Uji produk pembuka entry-level dan perjelas CTA checkout."];
        }
        if (($l['hosts'][0] ?? null) !== null && count($l['hosts']) >= 2) {
            $h = $l['hosts'][0];
            $out[] = ['tone' => 'info', 'title' => "Host terkuat: {$h['host']}", 'text' => "Rata-rata {$this->n($h['avg_views'])} view dan {$h['orders']} pesanan dari {$h['sessions']} sesi."];
        }
        if (($c['pillars'][0] ?? null) !== null && $c['posts'] >= 3) {
            $p = $c['pillars'][0];
            $out[] = ['tone' => 'info', 'title' => "Konten {$p['pillar']} paling ditonton", 'text' => "Rata-rata {$this->n($p['avg_views'])} view per konten."];
        }

        return array_slice($out, 0, 4);
    }

    /** @param  array<string, mixed>  $facts */
    private function prompt(array $facts, bool $financial): string
    {
        $brain = JunsoMarketingBrain::platformCore('live_analytics', $financial);

        return $brain."\n\n"
            .'Berdasarkan data JSON performa LIVE (TikTok LIVE dan Shopee LIVE) serta Konten Video JUNSO 30 hari berikut, '
            .'tulis evaluasi seperti Head of Marketing / Live Commerce Lead manusia yang sedang briefing tim di ruang rapat (ringkas, hangat, lugas, langsung pada inti masalah, tanpa basa-basi bot). '
            .'Gunakan struktur persis 4 bagian singkat dengan judul **tebal**:'
            ."\n1. **Kesimpulan Utama** (2 kalimat tegas: kondisi LIVE & konten sekarang dan letak hambatan terbesar)."
            ."\n2. **Bedah Funnel LIVE dan Konten** (baca runtut dari Impresi, Enter Room Rate, Durasi Tonton, CTR/ATC, sampai Checkout/CTOR; sebutkan perbedaan TikTok vs Shopee bila keduanya ada, serta sumber trafik dan produk pin paling menonjol)."
            ."\n3. **3 Aksi Prioritas Minggu Ini** (konkret: apa yang diubah di jam tayang, urutan produk pin, dan gaya demo host)."
            ."\n4. **1 Eksperimen Cepat** (ubah satu variabel saja beserta ukuran berhasilnya)."
            ."\nGunakan **tebal** untuk angka kunci. Jangan mengarang data atau memakai kata '&' (tulis 'dan'). "
            .($financial ? '' : 'DILARANG KERAS menyebut Rupiah, omzet, GMV, harga, atau angka uang apa pun. ')
            ."\n\nDATA AKTUAL 30 HARI:\n".json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    /**
     * @param  array<string, mixed>  $facts
     * @param  list<array{key: string, label: string, metric: string, status: string, note: string}>  $stages
     */
    private function sessionPrompt(array $facts, array $stages, bool $financial): string
    {
        $brain = JunsoMarketingBrain::platformCore('live_analytics', $financial);

        return $brain."\n\n"
            .'Kamu sedang melakukan debriefing pasca-LIVE langsung bersama Host dan tim marketing JUNSO untuk SATU sesi LIVE berikut. '
            .'Tulis dengan bahasa Indonesia sehari-hari yang natural, dewasa, tajam, dan suportif seperti seorang Head of Marketing manusia berpengalaman (hindari klise AI seperti "secara keseluruhan", "penting untuk", atau jargon kosong). '
            .'Susun persis dalam 4 bagian singkat dengan judul **tebal**:'
            ."\n1. **Bacaan Cepat Sesi Ini** (2 kalimat: apa yang sudah bagus dan di tahap mana funnel paling bocor dibanding rata-rata 30 hari)."
            ."\n2. **Bedah Funnel dan Sumber Trafik** (hubungkan angka Impresi -> Enter Room Rate -> Durasi Tonton/Engaged Viewer -> Klik/ATC -> Checkout/CTOR; jelaskan arti pola sumber trafik bila datanya ada)."
            ."\n3. **Evaluasi Produk di Keranjang** (sebutkan produk yang berhasil jadi penarik, produk yang banyak diklik tapi batal beli, atau produk yang terlalu banyak dipin tapi sepi klik beserta alasan marketingnya)."
            ."\n4. **3 Perbaikan untuk LIVE Berikutnya + 1 Kalimat CTA Host** (aksi spesifik untuk Host/Operator dan 1 contoh kalimat hook atau ajakan beli natural yang patuh BPOM — tanpa klaim penyembuhan/instan)."
            ."\nGunakan **tebal** untuk angka penting. Tulis 'dan', jangan simbol '&'. "
            .($financial ? '' : 'DILARANG KERAS menyebut Rupiah, GMV, harga, GPM, ABS, atau biaya iklan dalam bentuk apa pun. ')
            ."\n\nDATA SESI LIVE:\n".json_encode(['session' => $facts, 'funnel_diagnosis' => $stages], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    /** @param  array<string, mixed>  $facts */
    private function fallback(array $facts, bool $financial): string
    {
        $l = $facts['live'];
        $c = $facts['content'];
        if ($l['sessions'] === 0 && $c['posts'] === 0) {
            return 'Belum ada data LIVE maupun konten dalam 30 hari terakhir. Catat LIVE di halaman LIVE dan Konten (atau sambungkan TikTok Shop dan Shopee Live) agar analisis marketing bisa disusun.';
        }

        $lines = [];
        if ($l['sessions'] > 0) {
            $hours = intdiv($l['total_minutes'], 60);
            $gmvPart = $financial && ($l['gmv'] ?? 0) > 0 ? ' dengan omzet **Rp '.$this->n((int) $l['gmv']).'**' : '';
            $lines[] = "**Kesimpulan Utama:** Dalam 30 hari terakhir tercatat **{$l['sessions']} LIVE** ({$hours} jam) yang menghasilkan **{$this->n($l['total_views'])} view** dan **{$this->n($l['orders'])} pesanan**{$gmvPart} (rata-rata {$this->n($l['avg_views'])} view per sesi).";

            $funnelParts = [];
            if ($l['avg_enter_room_rate_pct'] !== null) {
                $funnelParts[] = 'Enter Room Rate rata-rata **'.$this->pctStr((float) $l['avg_enter_room_rate_pct']).'**';
            }
            if ($l['avg_watch_seconds'] !== null) {
                $funnelParts[] = 'durasi tonton **'.$l['avg_watch_seconds'].' detik**';
            }
            if ($l['avg_ctr_pct'] !== null) {
                $funnelParts[] = 'CTR produk **'.$this->pctStr((float) $l['avg_ctr_pct']).'**';
            }
            if ($l['orders_per_1000_views'] !== null) {
                $funnelParts[] = 'konversi **'.$l['orders_per_1000_views'].' pesanan per 1.000 view**';
            }
            if ($funnelParts !== []) {
                $lines[] = '**Bedah Funnel LIVE:** '.implode(', ', $funnelParts).'.'.(($l['best_hours'][0] ?? null) !== null ? " Jam tayang paling ramai berada di slot **{$l['best_hours'][0]['slot']} WIB**." : '');
            }
        }

        if ($c['posts'] > 0) {
            $lines[] = "**Konten Video:** Ada **{$c['posts']} konten** baru dengan total **{$this->n($c['total_views'])} view** (+{$this->n($c['views_gained_7d'])} view dalam 7 hari terakhir).";
        }

        $lines[] = '**Fokus Minggu Ini:** Jadwalkan LIVE di jam ramai, buka 15 menit pertama dengan produk satuan paling ringan harganya untuk memancing klik keranjang lebih cepat, dan dorong video pendek dari pilar terkuat 30 menit sebelum LIVE dimulai.';

        return implode("\n\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $f
     * @param  list<array{key: string, label: string, metric: string, status: string, note: string}>  $stages
     */
    private function sessionFallback(array $f, array $stages, bool $financial): string
    {
        $disc = $f['discovery'];
        $ret = $f['retention_engagement'];
        $conv = $f['conversion'];
        $pinned = $f['pinned_products'];

        $parts = [];
        $gmvLine = $financial && ($f['financials']['direct_gmv_rp'] ?? 0) > 0
            ? ' dengan omzet **Rp '.$this->n((int) $f['financials']['direct_gmv_rp']).'** (Watch GPM **Rp '.$this->n((int) $f['financials']['watch_gpm_rp']).'**)'
            : '';

        $parts[] = "**Bacaan Cepat Sesi Ini:** Sesi {$f['platform']} oleh **{$f['host']}** berdurasi **{$f['durasi_menit']} menit** ini membawa **{$this->n((int) $disc['views'])} view** ({$this->n((int) $disc['unique_viewers'])} penonton unik) dan menghasilkan **{$this->n((int) $conv['orders'])} pesanan** ({$this->n((int) $conv['units_sold'])} unit){$gmvLine}.";

        $stageNotes = array_map(static fn (array $st): string => "- **{$st['label']} ({$st['metric']}):** {$st['note']}", $stages);
        $parts[] = "**Bedah Funnel:**\n".implode("\n", $stageNotes);

        if (! empty($pinned['winning']) || ! empty($pinned['clicked_no_order']) || ! empty($pinned['seen_no_click'])) {
            $prodNotes = [];
            if (! empty($pinned['winning'])) {
                $w = $pinned['winning'][0];
                $prodNotes[] = "Produk penarik utama: **{$w['name']}** ({$w['items_sold']} terjual, CTOR {$this->pctStr((float) $w['ctor_sku_pct'])}).";
            }
            if (! empty($pinned['clicked_no_order'])) {
                $c = $pinned['clicked_no_order'][0];
                $prodNotes[] = "Produk ramai klik tapi belum checkout: **{$c['name']}** ({$c['clicks']} klik, {$c['atc']} ATC, 0 order) — cek harga akhir, ongkir, atau kejelasan varian.";
            }
            if (! empty($pinned['seen_no_click'])) {
                $s = $pinned['seen_no_click'][0];
                $prodNotes[] = "Produk sering tayang tapi sepi klik: **{$s['name']}** ({$s['impressions']} impresi, 0 klik) — sebaiknya tidak dijadikan pin pembuka.";
            }
            $parts[] = '**Evaluasi Produk di Keranjang:** '.implode(' ', $prodNotes);
        }

        $parts[] = '**Contoh Kalimat CTA Host (Patuh BPOM):** "Buat yang baru masuk dan kulitnya gampang berminyak setelah aktivitas di luar, cek etalase nomor 1 dulu — kita bantu pilih produk harian yang ringan dipakai tanpa ribet, mumpung voucher LIVE masih aktif."';

        return implode("\n\n", $parts);
    }

    private function stripMoney(string $text): string
    {
        return (string) preg_replace('/Rp\.?\s?-?[\d.,]+(\s?(jt|juta|rb|ribu|miliar|m)\b)?/iu', '(disembunyikan)', $text);
    }

    private function pctStr(float $v): string
    {
        return number_format($v, 2, ',', '.').'%';
    }

    private function n(int $v): string
    {
        return number_format($v, 0, ',', '.');
    }
}
