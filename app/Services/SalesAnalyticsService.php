<?php

namespace App\Services;

use App\Models\ContentPost;
use App\Models\LiveSession;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\SkuBundleItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Analisis penjualan per produk (pcs per kanal, tren, perbandingan periode,
 * proyeksi stok habis) + performa sesi Live & konten video yang ditautkan ke
 * SKU master. Semua angka rupiah hanya disertakan bila $financial = true
 * (Owner); Karyawan menerima null untuk setiap nilai rupiah.
 */
class SalesAnalyticsService
{
    public const TZ = 'Asia/Jakarta';

    /** Tarif potongan nyata (fee resmi / omzet) dari pesanan TikTok yang sudah cair; dihitung sekali per request. */
    private ?float $tiktokFeeRateCache = null;

    private bool $tiktokFeeRateLoaded = false;

    /**
     * Tarif potongan TikTok yang NYATA: total potongan resmi ÷ omzet dari pesanan yang
     * sudah cair (Finance API) 90 hari terakhir. Null bila belum ada data resmi,
     * sehingga laba tidak pernah dihitung dari persentase tebakan.
     */
    public function tiktokFeeRate(): ?float
    {
        if ($this->tiktokFeeRateLoaded) {
            return $this->tiktokFeeRateCache;
        }
        $this->tiktokFeeRateLoaded = true;

        $row = OmnichannelOrder::query()
            ->where('fee_source', 'tiktok_settled')
            ->where('gross_amount', '>', 0)
            ->where('ordered_at', '>=', now()->subDays(90))
            ->selectRaw('SUM(platform_fee) as fee, SUM(gross_amount) as gross')
            ->first();

        $gross = (int) ($row?->gross ?? 0);

        return $this->tiktokFeeRateCache = $gross > 0
            ? round(((int) $row->fee) / $gross, 4)
            : null;
    }

    private const CHANNEL_CODES = ['web_junso', 'shopee', 'tiktok', 'offline_event'];

    /**
     * @return array<string, mixed>
     */
    public function build(Carbon $start, Carbon $end, bool $financial, ?int $userId = null, bool $isOwner = false): array
    {
        $days = max(1, (int) round($start->diffInDays($end)) ?: 1);
        $prevEnd = $start->copy();
        $prevStart = $start->copy()->subDays($days);

        $skus = MasterSku::query()->with('bundleItems.component')->orderBy('id')->get();

        $current = $this->aggregateOrders($start, $end, $skus);
        $previous = $this->aggregateOrders($prevStart, $prevEnd, $skus);

        $live = $this->liveSummary($start, $end, $financial, $userId, $isOwner, $skus);
        $content = $this->contentSummary($start, $end, $financial, $userId, $isOwner);

        $products = $this->productRows($skus, $current, $previous, $days, $financial, $live['units_by_sku'], $content['units_by_sku']);
        unset($live['units_by_sku'], $content['units_by_sku']);

        $totalUnits = $current['total_units'];
        $prevUnits = $previous['total_units'];

        $summary = [
            'total_units' => $totalUnits,
            'prev_units' => $prevUnits,
            'units_growth' => $this->growth($totalUnits, $prevUnits),
            'orders_count' => $current['orders_count'],
            'prev_orders_count' => $previous['orders_count'],
            'orders_growth' => $this->growth($current['orders_count'], $previous['orders_count']),
            'products_sold' => collect($products)->where('units', '>', 0)->count(),
            'avg_units_per_day' => round($totalUnits / $days, 1),
            'channel_units' => $current['channel_units'],
            'revenue' => $financial ? $current['revenue'] : null,
            'prev_revenue' => $financial ? $previous['revenue'] : null,
            'revenue_growth' => $financial ? $this->growth($current['revenue'], $previous['revenue']) : null,
            'gross_profit' => $financial ? $current['item_revenue'] - $current['cogs'] : null,
            'item_revenue' => $financial ? $current['item_revenue'] : null,
            'cost_missing_count' => $financial ? collect($products)->where('units', '>', 0)->where('cost_missing', true)->count() : null,
            'unmapped_units' => collect($current['unmapped'])->sum('units'),
        ];

        $slowMovers = collect($products)
            ->filter(fn (array $p): bool => ! $p['is_bundle'] && $p['total_out'] === 0 && $p['stock'] > 0)
            ->sortByDesc('stock')
            ->take(8)
            ->values()
            ->all();

        return [
            'range' => [
                'start' => $start->copy()->timezone(self::TZ)->toDateString(),
                'end' => $end->copy()->timezone(self::TZ)->subSecond()->toDateString(),
                'days' => $days,
                'prev_start' => $prevStart->copy()->timezone(self::TZ)->toDateString(),
                'prev_end' => $prevEnd->copy()->timezone(self::TZ)->subSecond()->toDateString(),
            ],
            'summary' => $summary,
            'products' => $products,
            'trend' => $this->trendRows($start, $days, $current['daily']),
            'unmapped' => array_values($current['unmapped']),
            'slowMovers' => $slowMovers,
            'live' => $live,
            'content' => $content,
            'insights' => $this->insights($summary, $products, $slowMovers, $live, $content, $financial),
        ];
    }

    /**
     * Ringkasan ringan untuk Beranda (Owner/Karyawan): N hari terakhir, tanpa rupiah.
     *
     * @return array{days: int, total_units: int, units_growth: float|null, top: list<array<string, mixed>>, stock_risks: list<array<string, mixed>>, live_units: int, content_units: int}
     */
    public function snapshot(int $days = 7): array
    {
        $today = now(self::TZ)->startOfDay();
        $endTomorrow = $today->copy()->addDay()->utc();
        $data = $this->build($today->copy()->subDays($days - 1)->utc(), $endTomorrow, false);
        $isAllTime = false;

        if ((int) $data['summary']['total_units'] === 0) {
            $earliest = OmnichannelOrder::query()
                ->whereIn('status_unified', ErpReportService::PAID_STATUSES)
                ->min('ordered_at');
            if ($earliest !== null) {
                $from = Carbon::parse((string) $earliest)->timezone(self::TZ)->startOfDay();
                $data = $this->build($from->utc(), $endTomorrow, false);
                $isAllTime = true;
            }
        }

        $pick = fn (array $p): array => [
            'id' => $p['id'],
            'sku' => $p['sku'],
            'name' => $p['name'],
            'total_out' => $p['total_out'],
            'growth' => $p['growth'],
            'channels' => $p['channels'],
            'stock' => $p['stock'],
            'days_left' => $p['days_left'],
        ];

        return [
            'days' => $days,
            'is_all_time' => $isAllTime,
            'total_units' => $data['summary']['total_units'],
            'units_growth' => $isAllTime ? null : $data['summary']['units_growth'],
            'top' => collect($data['products'])->where('total_out', '>', 0)->take(5)->map($pick)->values()->all(),
            'stock_risks' => collect($data['products'])
                ->filter(fn (array $p): bool => $p['is_active'] && $p['days_left'] !== null && $p['days_left'] <= 14)
                ->sortBy('days_left')
                ->take(4)
                ->map($pick)
                ->values()
                ->all(),
            'live_units' => (int) $data['live']['summary']['units'],
            'content_units' => (int) $data['content']['summary']['units'],
        ];
    }

    /**
     * @param  Collection<int, MasterSku>  $skus
     * @return array{total_units: int, orders_count: int, revenue: int, cogs: int, channel_units: array<string, int>, by_sku: array<int, array<string, int>>, daily: array<string, array<string, int>>, unmapped: array<string, array<string, mixed>>}
     */
    private function aggregateOrders(Carbon $start, Carbon $end, Collection $skus): array
    {
        $bySkuCode = $skus->keyBy(fn (MasterSku $s): string => mb_strtolower($s->sku));
        $byId = $skus->keyBy('id');

        $orders = OmnichannelOrder::query()
            ->with(['channel:id,code', 'items'])
            ->whereIn('status_unified', ErpReportService::PAID_STATUSES)
            ->where('is_sample', false) // sampel gratis bukan penjualan
            ->where('ordered_at', '>=', $start)
            ->where('ordered_at', '<', $end)
            ->get();

        $result = [
            'total_units' => 0,
            'orders_count' => $orders->count(),
            'revenue' => 0,
            'item_revenue' => 0,
            'cogs' => 0,
            'channel_units' => array_fill_keys(self::CHANNEL_CODES, 0),
            'by_sku' => [],
            'daily' => [],
            'unmapped' => [],
        ];

        foreach ($orders as $order) {
            $code = $order->channel?->code->value ?? 'web_junso';
            $day = $order->ordered_at->copy()->timezone(self::TZ)->toDateString();
            $result['revenue'] += (int) $order->gross_amount;

            foreach ($order->items as $item) {
                $qty = max(0, (int) $item->qty);
                $result['total_units'] += $qty;
                $result['channel_units'][$code] = ($result['channel_units'][$code] ?? 0) + $qty;
                $result['daily'][$day][$code] = ($result['daily'][$day][$code] ?? 0) + $qty;

                /** @var MasterSku|null $sku */
                $sku = ($item->master_sku_id !== null ? $byId->get($item->master_sku_id) : null)
                    ?? $bySkuCode->get(mb_strtolower((string) $item->sku));

                if ($sku === null) {
                    $key = $code.'|'.$item->sku;
                    $result['unmapped'][$key] ??= [
                        'sku' => (string) $item->sku,
                        'product_name' => (string) $item->product_name,
                        'channel_code' => $code,
                        'units' => 0,
                    ];
                    $result['unmapped'][$key]['units'] += $qty;

                    continue;
                }

                $row = &$result['by_sku'][$sku->id];
                $row ??= ['units' => 0, 'via_bundle' => 0, 'revenue' => 0, 'cogs' => 0, 'orders' => 0] + array_fill_keys(self::CHANNEL_CODES, 0);
                $row['units'] += $qty;
                $row[$code] = ($row[$code] ?? 0) + $qty;
                $row['revenue'] += (int) $item->line_total;
                $result['item_revenue'] += (int) $item->line_total;
                $row['orders']++;
                $lineCogs = ($sku->effectiveCostPrice() + $sku->effectivePackagingCost()) * $qty;
                $row['cogs'] += $lineCogs;
                $result['cogs'] += $lineCogs;
                unset($row);

                // Paket: hitung juga pcs produk isinya yang ikut keluar dari gudang.
                if ($sku->is_bundle) {
                    foreach ($sku->bundleItems as $bundleItem) {
                        /** @var SkuBundleItem $bundleItem */
                        $componentId = $bundleItem->component_sku_id;
                        $comp = &$result['by_sku'][$componentId];
                        $comp ??= ['units' => 0, 'via_bundle' => 0, 'revenue' => 0, 'cogs' => 0, 'orders' => 0] + array_fill_keys(self::CHANNEL_CODES, 0);
                        $comp['via_bundle'] += $qty * max(1, (int) $bundleItem->qty);
                        unset($comp);
                    }
                }
            }
        }

        return $result;
    }

    /**
     * @param  Collection<int, MasterSku>  $skus
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $previous
     * @param  array<int, int>  $liveUnits
     * @param  array<int, int>  $contentUnits
     * @return list<array<string, mixed>>
     */
    private function productRows(Collection $skus, array $current, array $previous, int $days, bool $financial, array $liveUnits, array $contentUnits): array
    {
        $rows = [];

        foreach ($skus as $sku) {
            $cur = $current['by_sku'][$sku->id] ?? null;
            $prev = $previous['by_sku'][$sku->id] ?? null;

            if (! $sku->is_sellable && $cur === null) {
                continue; // bahan baku / kemasan yang tidak terjual tidak perlu tampil
            }

            $units = (int) ($cur['units'] ?? 0);
            $viaBundle = (int) ($cur['via_bundle'] ?? 0);
            $totalOut = $units + $viaBundle;
            $prevOut = (int) (($prev['units'] ?? 0) + ($prev['via_bundle'] ?? 0));
            $stock = $sku->effectiveStock();
            $dailyRate = $totalOut / $days;
            $revenue = (int) ($cur['revenue'] ?? 0);
            $cogs = (int) ($cur['cogs'] ?? 0);
            $costMissing = $sku->effectiveCostPrice() <= 0;

            $rows[] = [
                'id' => $sku->id,
                'sku' => $sku->sku,
                'name' => $sku->name,
                'is_bundle' => (bool) $sku->is_bundle,
                'is_active' => (bool) $sku->is_active,
                'units' => $units,
                'via_bundle' => $viaBundle,
                'total_out' => $totalOut,
                'prev_total_out' => $prevOut,
                'growth' => $this->growth($totalOut, $prevOut),
                'channels' => [
                    'web_junso' => (int) ($cur['web_junso'] ?? 0),
                    'shopee' => (int) ($cur['shopee'] ?? 0),
                    'tiktok' => (int) ($cur['tiktok'] ?? 0),
                    'offline_event' => (int) ($cur['offline_event'] ?? 0),
                ],
                'orders' => (int) ($cur['orders'] ?? 0),
                'units_live' => (int) ($liveUnits[$sku->id] ?? 0),
                'units_content' => (int) ($contentUnits[$sku->id] ?? 0),
                'stock' => $stock,
                'safety_buffer' => (int) $sku->safety_buffer,
                'daily_rate' => round($dailyRate, 2),
                'days_left' => $dailyRate > 0 ? (int) floor($stock / $dailyRate) : null,
                'revenue' => $financial ? $revenue : null,
                'cost_missing' => $financial && $costMissing,
                'gross_profit' => $financial && ! $costMissing ? $revenue - $cogs : null,
                'margin_pct' => $financial && ! $costMissing && $revenue > 0 ? round((($revenue - $cogs) / $revenue) * 100, 1) : null,
            ];
        }

        usort($rows, fn (array $a, array $b): int => [$b['total_out'], $b['units']] <=> [$a['total_out'], $a['units']]);

        return $rows;
    }

    /**
     * @param  array<string, array<string, int>>  $daily
     * @return list<array<string, mixed>>
     */
    private function trendRows(Carbon $start, int $days, array $daily): array
    {
        $rows = [];
        $cursor = $start->copy()->timezone(self::TZ)->startOfDay();

        for ($i = 0; $i < $days; $i++) {
            $key = $cursor->toDateString();
            $day = $daily[$key] ?? [];
            $rows[] = [
                'date' => $key,
                'label' => $cursor->translatedFormat('d M'),
                'web_junso' => (int) ($day['web_junso'] ?? 0),
                'shopee' => (int) ($day['shopee'] ?? 0),
                'tiktok' => (int) ($day['tiktok'] ?? 0),
                'offline_event' => (int) ($day['offline_event'] ?? 0),
                'total' => (int) array_sum($day),
            ];
            $cursor->addDay();
        }

        return $rows;
    }

    /**
     * @param  Collection<int, MasterSku>  $skus
     * @return array<string, mixed>
     */
    private function liveSummary(Carbon $start, Carbon $end, bool $financial, ?int $userId, bool $isOwner, Collection $skus): array
    {
        $sessions = LiveSession::query()
            ->official()
            ->with(['products', 'creator:id,name'])
            ->where('started_at', '>=', $start)
            ->where('started_at', '<', $end)
            ->orderByDesc('started_at')
            ->get();

        $skuById = $skus->keyBy('id');
        $unitsBySku = [];
        $rows = [];
        $slots = [];
        $hosts = [];

        foreach ($sessions as $s) {
            $minutes = $s->durationMinutes();
            $hours = $minutes / 60;
            $productUnits = 0;
            $cogs = 0;

            $products = $s->products->map(function (MasterSku $p) use (&$unitsBySku, &$productUnits, &$cogs, $skuById): array {
                $u = (int) $p->pivot->units_sold;
                $unitsBySku[$p->id] = ($unitsBySku[$p->id] ?? 0) + $u;
                $productUnits += $u;
                $full = $skuById->get($p->id) ?? $p;
                $cogs += ($full->effectiveCostPrice() + $full->effectivePackagingCost()) * $u;

                return ['id' => $p->id, 'sku' => $p->sku, 'name' => $p->name, 'units' => $u];
            })->values()->all();

            $feeRate = $this->tiktokFeeRate();
            $estProfit = $productUnits > 0 && $feeRate !== null
                ? (int) round($s->gmv * (1 - $feeRate)) - $cogs - $s->ad_spend
                : null;
            $viewsTotal = $s->views_total > 0 ? $s->views_total : $s->viewers_total;
            $uniqueViewers = $s->unique_viewers > 0 ? $s->unique_viewers : $s->viewers_total;
            $ctrBase = $viewsTotal > 0 ? $viewsTotal : $uniqueViewers;

            $rows[] = [
                'id' => $s->id,
                'platform' => $s->platform,
                'host_name' => $s->host_name,
                'title' => $s->title,
                'started_at' => $s->started_at->toIso8601String(),
                'ended_at' => $s->ended_at?->toIso8601String(),
                'is_live' => (bool) $s->is_live,
                'duration_minutes' => $minutes,
                'views_total' => $viewsTotal,
                'unique_viewers' => $uniqueViewers,
                'viewers_total' => $s->viewers_total,
                'peak_viewers' => $s->peak_viewers,
                'avg_watch_seconds' => $s->avg_watch_seconds,
                'new_followers' => $s->new_followers,
                'likes_count' => $s->likes_count,
                'comments_count' => $s->comments_count,
                'shares_count' => $s->shares_count,
                'product_clicks' => $s->product_clicks,
                'orders_count' => $s->orders_count,
                'buyers_count' => $s->buyers_count,
                'units_sold' => $s->units_sold,
                'units_per_hour' => $hours > 0 ? round($s->units_sold / $hours, 1) : 0.0,
                'ctr' => $this->pct($s->product_clicks, $ctrBase),
                'conversion' => $this->pct($s->orders_count, $s->product_clicks),
                'products' => $products,
                'notes' => $s->notes,
                'source' => $s->source,
                'creator_name' => $s->creator?->name,
                'can_edit' => $isOwner || ($userId !== null && $s->created_by === $userId),
                'gmv' => $financial ? $s->gmv : null,
                'gpm' => $financial && $viewsTotal > 0 ? (int) round($s->gmv / ($viewsTotal / 1000)) : null,
                'ad_spend' => $financial ? $s->ad_spend : null,
                'roas' => $financial && $s->ad_spend > 0 ? round($s->gmv / $s->ad_spend, 2) : null,
                'est_profit' => $financial ? $estProfit : null,
            ];

            $hour = (int) $s->started_at->copy()->timezone(self::TZ)->format('G');
            $slotStart = intdiv($hour, 2) * 2;
            $slotKey = sprintf('%02d:00–%02d:00', $slotStart, ($slotStart + 2) % 24);
            $slots[$slotKey] ??= ['slot' => $slotKey, 'sort' => $slotStart, 'sessions' => 0, 'minutes' => 0, 'units' => 0, 'orders' => 0, 'viewers' => 0, 'gmv' => 0];
            $slots[$slotKey]['sessions']++;
            $slots[$slotKey]['minutes'] += $minutes;
            $slots[$slotKey]['units'] += $s->units_sold;
            $slots[$slotKey]['orders'] += $s->orders_count;
            $slots[$slotKey]['viewers'] += $s->viewers_total;
            $slots[$slotKey]['gmv'] += $s->gmv;

            $hostKey = mb_strtolower(trim($s->host_name));
            $hosts[$hostKey] ??= ['host_name' => trim($s->host_name), 'sessions' => 0, 'minutes' => 0, 'units' => 0, 'orders' => 0, 'clicks' => 0, 'viewers' => 0, 'gmv' => 0, 'ad_spend' => 0];
            $hosts[$hostKey]['sessions']++;
            $hosts[$hostKey]['minutes'] += $minutes;
            $hosts[$hostKey]['units'] += $s->units_sold;
            $hosts[$hostKey]['orders'] += $s->orders_count;
            $hosts[$hostKey]['clicks'] += $s->product_clicks;
            $hosts[$hostKey]['viewers'] += $s->viewers_total;
            $hosts[$hostKey]['gmv'] += $s->gmv;
            $hosts[$hostKey]['ad_spend'] += $s->ad_spend;
        }

        $perHour = fn (int $units, int $minutes): float => $minutes > 0 ? round($units / ($minutes / 60), 1) : 0.0;

        $slotRows = collect($slots)
            ->map(fn (array $r): array => [
                'slot' => $r['slot'],
                'sort' => $r['sort'],
                'sessions' => $r['sessions'],
                'minutes' => $r['minutes'],
                'units' => $r['units'],
                'orders' => $r['orders'],
                'avg_viewers' => $r['sessions'] > 0 ? (int) round($r['viewers'] / $r['sessions']) : 0,
                'units_per_hour' => $perHour($r['units'], $r['minutes']),
                'gmv_per_hour' => $financial && $r['minutes'] > 0 ? (int) round($r['gmv'] / ($r['minutes'] / 60)) : null,
            ])
            ->sortByDesc('units_per_hour')
            ->values()
            ->all();

        $hostRows = collect($hosts)
            ->map(fn (array $r): array => [
                'host_name' => $r['host_name'],
                'sessions' => $r['sessions'],
                'minutes' => $r['minutes'],
                'units' => $r['units'],
                'orders' => $r['orders'],
                'units_per_hour' => $perHour($r['units'], $r['minutes']),
                'conversion' => $this->pct($r['orders'], $r['clicks']),
                'avg_viewers' => $r['sessions'] > 0 ? (int) round($r['viewers'] / $r['sessions']) : 0,
                'gmv' => $financial ? $r['gmv'] : null,
                'roas' => $financial && $r['ad_spend'] > 0 ? round($r['gmv'] / $r['ad_spend'], 2) : null,
            ])
            ->sortByDesc('units_per_hour')
            ->values()
            ->all();

        $totalMinutes = (int) $sessions->sum(fn (LiveSession $s): int => $s->durationMinutes());
        $totalUnits = (int) $sessions->sum('units_sold');
        $totalViews = (int) $sessions->sum(fn (LiveSession $s): int => $s->views_total > 0 ? $s->views_total : $s->viewers_total);
        $totalUniqueViewers = (int) $sessions->sum(fn (LiveSession $s): int => $s->unique_viewers > 0 ? $s->unique_viewers : $s->viewers_total);
        $maxPeakViewers = (int) ($sessions->max('peak_viewers') ?? 0);
        $gmv = (int) $sessions->sum('gmv');
        $ad = (int) $sessions->sum('ad_spend');

        return [
            'summary' => [
                'sessions' => $sessions->count(),
                'minutes' => $totalMinutes,
                'units' => $totalUnits,
                'orders' => (int) $sessions->sum('orders_count'),
                'buyers' => (int) $sessions->sum('buyers_count'),
                'views_total' => $totalViews,
                'unique_viewers' => $totalUniqueViewers,
                'viewers' => (int) $sessions->sum('viewers_total'),
                'peak_viewers' => $maxPeakViewers,
                'new_followers' => (int) $sessions->sum('new_followers'),
                'likes' => (int) $sessions->sum('likes_count'),
                'comments' => (int) $sessions->sum('comments_count'),
                'shares' => (int) $sessions->sum('shares_count'),
                'clicks' => (int) $sessions->sum('product_clicks'),
                'units_per_hour' => $perHour($totalUnits, $totalMinutes),
                'conversion' => $this->pct((int) $sessions->sum('orders_count'), (int) $sessions->sum('product_clicks')),
                'gmv' => $financial ? $gmv : null,
                'gpm' => $financial && $totalViews > 0 ? (int) round($gmv / ($totalViews / 1000)) : null,
                'ad_spend' => $financial ? $ad : null,
                'roas' => $financial && $ad > 0 ? round($gmv / $ad, 2) : null,
            ],
            'sessions' => $rows,
            'slots' => $slotRows,
            'hosts' => $hostRows,
            'units_by_sku' => $unitsBySku,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function contentSummary(Carbon $start, Carbon $end, bool $financial, ?int $userId, bool $isOwner): array
    {
        $posts = ContentPost::query()
            ->official()
            ->with(['products', 'creator:id,name'])
            ->where('posted_at', '>=', $start)
            ->where('posted_at', '<', $end)
            ->orderByDesc('posted_at')
            ->get();

        $unitsBySku = [];

        // Median views & rasio order per 1.000 views sebagai ambang klasifikasi.
        $medianViews = $this->median($posts->pluck('views')->map(fn ($v): float => (float) $v)->all());
        $medianRate = $this->median($posts->map(fn (ContentPost $p): float => $p->views > 0 ? $p->orders_count / $p->views * 1000 : 0.0)->all());
        $canClassify = $posts->count() >= 3;

        $rows = $posts->map(function (ContentPost $p) use (&$unitsBySku, $financial, $userId, $isOwner, $medianViews, $medianRate, $canClassify): array {
            $rate = $p->views > 0 ? $p->orders_count / $p->views * 1000 : 0.0;
            $label = null;
            if ($canClassify) {
                $label = match (true) {
                    $p->views >= $medianViews && $rate >= $medianRate && $p->orders_count > 0 => 'bintang',
                    $p->views >= $medianViews && $rate < $medianRate => 'ramai_sepi',
                    $p->views < $medianViews && $rate >= $medianRate && $p->orders_count > 0 => 'konversi_tinggi',
                    default => 'biasa',
                };
            }

            $products = $p->products->map(function (MasterSku $m) use (&$unitsBySku): array {
                $u = (int) $m->pivot->units_sold;
                $unitsBySku[$m->id] = ($unitsBySku[$m->id] ?? 0) + $u;

                return ['id' => $m->id, 'sku' => $m->sku, 'name' => $m->name, 'units' => $u];
            })->values()->all();

            return [
                'id' => $p->id,
                'platform' => $p->platform,
                'title' => $p->title,
                'url' => $p->url,
                'cover_url' => $p->cover_url,
                'from_tiktok_content' => (bool) $p->from_tiktok_content,
                'pillar' => $p->pillar,
                'pillar_label' => ContentPost::pillarLabel($p->pillar),
                'posted_at' => $p->posted_at->toIso8601String(),
                'views' => $p->views,
                'likes' => $p->likes,
                'comments' => $p->comments,
                'shares' => $p->shares,
                'product_clicks' => $p->product_clicks,
                'orders_count' => $p->orders_count,
                'units_sold' => $p->units_sold,
                'engagement_rate' => $this->pct($p->likes + $p->comments + $p->shares, (int) $p->views),
                'ctr' => $this->pct($p->product_clicks, (int) $p->views),
                'conversion' => $this->pct($p->orders_count, $p->product_clicks),
                'orders_per_1k_views' => round($rate, 2),
                'classification' => $label,
                'products' => $products,
                'notes' => $p->notes,
                'source' => $p->source,
                'creator_name' => $p->creator?->name,
                'can_edit' => $isOwner || ($userId !== null && $p->created_by === $userId),
                'gmv' => $financial ? $p->gmv : null,
                'ad_spend' => $financial ? $p->ad_spend : null,
                'roas' => $financial && $p->ad_spend > 0 ? round($p->gmv / $p->ad_spend, 2) : null,
            ];
        })->values()->all();

        $pillars = $posts->groupBy('pillar')->map(fn (Collection $group, string $pillar): array => [
            'pillar' => $pillar,
            'label' => ContentPost::pillarLabel($pillar),
            'posts' => $group->count(),
            'views' => (int) $group->sum('views'),
            'orders' => (int) $group->sum('orders_count'),
            'units' => (int) $group->sum('units_sold'),
            'ctr' => $this->pct((int) $group->sum('product_clicks'), (int) $group->sum('views')),
            'orders_per_1k_views' => (int) $group->sum('views') > 0 ? round($group->sum('orders_count') / $group->sum('views') * 1000, 2) : 0.0,
        ])->sortByDesc('orders_per_1k_views')->values()->all();

        $gmv = (int) $posts->sum('gmv');
        $ad = (int) $posts->sum('ad_spend');

        return [
            'summary' => [
                'posts' => $posts->count(),
                'views' => (int) $posts->sum('views'),
                'clicks' => (int) $posts->sum('product_clicks'),
                'orders' => (int) $posts->sum('orders_count'),
                'units' => (int) $posts->sum('units_sold'),
                'ctr' => $this->pct((int) $posts->sum('product_clicks'), (int) $posts->sum('views')),
                'conversion' => $this->pct((int) $posts->sum('orders_count'), (int) $posts->sum('product_clicks')),
                'gmv' => $financial ? $gmv : null,
                'ad_spend' => $financial ? $ad : null,
                'roas' => $financial && $ad > 0 ? round($gmv / $ad, 2) : null,
                'shop_posts' => $posts->where('source', 'api')->count(),
                'organic_posts' => $posts->filter(fn (ContentPost $p): bool => (bool) $p->from_tiktok_content)->count(),
                'organic_only_posts' => $posts->filter(fn (ContentPost $p): bool => $p->from_tiktok_content && $p->source !== 'api')->count(),
            ],
            'posts' => $rows,
            'pillars' => $pillars,
            'units_by_sku' => $unitsBySku,
        ];
    }

    /**
     * Evaluasi otomatis berbasis aturan (tanpa API key, tanpa biaya). Teks untuk
     * Karyawan tidak pernah memuat nominal rupiah.
     *
     * @param  array<string, mixed>  $summary
     * @param  list<array<string, mixed>>  $products
     * @param  list<array<string, mixed>>  $slowMovers
     * @param  array<string, mixed>  $live
     * @param  array<string, mixed>  $content
     * @return list<array{tone: string, area: string, title: string, detail: string}>
     */
    private function insights(array $summary, array $products, array $slowMovers, array $live, array $content, bool $financial): array
    {
        $out = [];
        $add = function (string $tone, string $area, string $title, string $detail) use (&$out): void {
            $out[] = compact('tone', 'area', 'title', 'detail');
        };

        if ($summary['units_growth'] !== null) {
            $g = $summary['units_growth'];
            $add($g >= 0 ? 'positive' : 'warning', 'produk',
                'Total penjualan '.($g >= 0 ? 'naik' : 'turun').' '.abs($g).'%',
                "{$summary['total_units']} pcs periode ini vs {$summary['prev_units']} pcs periode sebelumnya.");
        }

        $top = collect($products)->firstWhere('total_out', '>', 0);
        if ($top !== null) {
            $channels = collect($top['channels'])->filter()->sortDesc();
            $mainChannel = $channels->keys()->first();
            $add('positive', 'produk', "Produk terlaris: {$top['name']}",
                "{$top['total_out']} pcs keluar".($mainChannel ? ', paling banyak dari '.$this->channelLabel((string) $mainChannel) : '').'.');
        }

        $declines = collect($products)
            ->filter(fn (array $p): bool => $p['prev_total_out'] >= 3 && $p['growth'] !== null && $p['growth'] <= -30)
            ->sortBy('growth')
            ->take(2);
        foreach ($declines as $p) {
            $add('warning', 'produk', "{$p['name']} turun ".abs($p['growth']).'%',
                "Dari {$p['prev_total_out']} pcs menjadi {$p['total_out']} pcs. Cek harga, stok listing, atau dorong lewat Live/konten.");
        }

        $stockRisk = collect($products)
            ->filter(fn (array $p): bool => $p['days_left'] !== null && $p['days_left'] <= 14 && $p['is_active'])
            ->sortBy('days_left')
            ->take(3);
        foreach ($stockRisk as $p) {
            $add($p['days_left'] <= 7 ? 'danger' : 'warning', 'stok', "Stok {$p['name']} cukup ±{$p['days_left']} hari",
                "Sisa {$p['stock']} pcs dengan laju {$p['daily_rate']} pcs/hari. Siapkan restock sebelum habis.");
        }

        if (count($slowMovers) > 0) {
            $names = collect($slowMovers)->take(3)->pluck('name')->implode(', ');
            $add('info', 'produk', count($slowMovers).' produk belum terjual sama sekali',
                "Contoh: {$names}. Pertimbangkan bundling atau jadikan produk pin di Live.");
        }

        if ($summary['unmapped_units'] > 0) {
            $add('warning', 'produk', "{$summary['unmapped_units']} pcs belum tertaut ke SKU gudang",
                'Item pesanan marketplace ini belum dikenali stok pusat. Tautkan SKU kanal di menu Pesanan agar angka produk akurat.');
        }

        $slots = $live['slots'];
        if (count($slots) >= 2 && $slots[0]['units_per_hour'] > 0) {
            $best = $slots[0];
            $worst = end($slots);
            $ratio = $worst['units_per_hour'] > 0 ? round($best['units_per_hour'] / $worst['units_per_hour'], 1) : null;
            $add('positive', 'live', "Jam Live terbaik: {$best['slot']}",
                "{$best['units_per_hour']} pcs/jam".($ratio !== null ? ", {$ratio}x dibanding slot {$worst['slot']}" : '').'. Prioritaskan jadwal host di jam ini.');
        }

        $hosts = $live['hosts'];
        if (count($hosts) >= 2 && $hosts[0]['units_per_hour'] > 0) {
            $add('info', 'live', "Host paling produktif: {$hosts[0]['host_name']}",
                "{$hosts[0]['units_per_hour']} pcs/jam dengan konversi klik→order {$hosts[0]['conversion']}%.");
        }

        if ($financial && ($summary['cost_missing_count'] ?? 0) > 0) {
            $add('warning', 'produk', "HPP {$summary['cost_missing_count']} produk terjual belum diisi",
                'Laba dan margin produk tersebut belum bisa dihitung. Isi HPP di menu Keuangan agar profit akurat.');
        }

        if ($financial && $live['summary']['roas'] !== null && $live['summary']['roas'] < 1.5) {
            $add('danger', 'live', 'ROAS iklan Live rendah ('.$live['summary']['roas'].'x)',
                'Omzet Live belum menutup biaya iklan dengan aman setelah potongan platform dan HPP. Evaluasi target iklan.');
        }

        $ramaiSepi = collect($content['posts'])->where('classification', 'ramai_sepi');
        if ($ramaiSepi->isNotEmpty()) {
            $add('warning', 'konten', $ramaiSepi->count().' konten ramai ditonton tapi sepi beli',
                'Contoh: "'.$ramaiSepi->first()['title'].'". Tambahkan CTA keranjang kuning dan tautkan produk yang relevan.');
        }

        $pillars = $content['pillars'];
        if (count($pillars) >= 2 && $pillars[0]['orders'] > 0) {
            $add('positive', 'konten', "Pilar konten paling menjual: {$pillars[0]['label']}",
                "{$pillars[0]['orders_per_1k_views']} order per 1.000 views. Perbanyak format ini.");
        }

        return $out;
    }

    private function channelLabel(string $code): string
    {
        return match ($code) {
            'web_junso' => 'Web junso.id',
            'shopee' => 'Shopee',
            'tiktok' => 'TikTok Shop',
            'offline_event' => 'Event Offline',
            default => $code,
        };
    }

    private function growth(int|float $current, int|float $previous): ?float
    {
        if ($previous <= 0) {
            return null;
        }

        return round((($current - $previous) / $previous) * 100, 1);
    }

    private function pct(int $part, int $whole): float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : 0.0;
    }

    /**
     * @param  array<int, float>  $values
     */
    private function median(array $values): float
    {
        if ($values === []) {
            return 0.0;
        }

        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);

        return $n % 2 === 0 ? ($values[$mid - 1] + $values[$mid]) / 2 : $values[$mid];
    }
}
