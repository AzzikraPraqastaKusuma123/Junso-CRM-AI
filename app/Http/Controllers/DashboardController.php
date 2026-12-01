<?php

namespace App\Http\Controllers;

use App\Enums\ChannelCode;
use App\Enums\RfmSegment;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\CrmCustomer;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\OmnichannelOrderItem;
use App\Models\SyncLog;
use App\Services\AiInsightService;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\OmnichannelSyncService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DashboardController extends Controller
{
    /**
     * Status pesanan terbayar ke atas — selaras dengan ReportService::paidStatuses()
     * di website utama junso.id (Unpaid dan Cancelled tidak dihitung sebagai omzet).
     *
     * @var list<string>
     */
    private const PAID_STATUSES = [
        UnifiedOrderStatus::ReadyToShip->value,
        UnifiedOrderStatus::Processing->value,
        UnifiedOrderStatus::Shipped->value,
        UnifiedOrderStatus::Completed->value,
    ];

    public function index(
        Request $request,
        OmnichannelSyncService $sync,
        AiInsightService $ai,
        ShopeeAdapter $shopee,
        TikTokShopAdapter $tiktok,
    ): Response {
        $sync->ensureDefaultChannels();

        $period = (string) $request->query('period', 'all');
        if (! in_array($period, ['all', 'this_month', '30d', 'today'], true)) {
            $period = 'all';
        }

        $rangeStart = $this->resolvePeriodStart($period);
        $metrics = $this->collectMetrics($rangeStart, $shopee, $tiktok);

        $recentOrders = OmnichannelOrder::query()
            ->with('channel:id,code,name')
            ->when($rangeStart !== null, fn (Builder $q) => $q->where('ordered_at', '>=', $rangeStart))
            ->latest('ordered_at')
            ->limit(6)
            ->get()
            ->map(fn (OmnichannelOrder $order): array => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'channel_code' => $order->channel?->code->value,
                'channel_name' => $order->channel?->name,
                'buyer_name' => $order->buyer_name,
                'status_unified' => $order->status_unified->value,
                'status_label' => $order->status_unified->label(),
                'gross_amount' => $order->gross_amount,
                'net_payout' => $order->net_payout,
                'ordered_at' => $order->ordered_at->toIso8601String(),
            ]);

        $lowStockItems = MasterSku::query()
            ->with('bundleItems.component')
            ->where('is_active', true)
            ->get()
            ->map(fn (MasterSku $sku): array => [
                'id' => $sku->id,
                'sku' => $sku->sku,
                'name' => $sku->name,
                'is_bundle' => $sku->is_bundle,
                'effective_stock' => $sku->effectiveStock(),
                'safety_buffer' => $sku->safety_buffer,
            ])
            ->filter(fn (array $row): bool => $row['effective_stock'] <= ($row['safety_buffer'] + 5))
            ->sortBy('effective_stock')
            ->values()
            ->take(6)
            ->all();

        $recentLogs = SyncLog::query()
            ->with('channel:id,code,name')
            ->latest('id')
            ->limit(6)
            ->get()
            ->map(fn (SyncLog $log): array => [
                'id' => $log->id,
                'channel_name' => $log->channel?->name ?? 'System',
                'direction' => $log->direction,
                'topic' => $log->topic,
                'status' => $log->status,
                'message' => $log->message,
                'created_at' => $log->created_at?->toIso8601String(),
            ]);

        $summary = $ai->generateExecutiveSummary($metrics['summary_input']);

        return Inertia::render('dashboard', [
            'period' => $period,
            'kpis' => $metrics['kpis'],
            'channelBreakdown' => $metrics['channel_breakdown'],
            'bestSellers' => $metrics['best_sellers'],
            'salesTrend' => $metrics['sales_trend'],
            'rfmBreakdown' => $metrics['rfm_breakdown'],
            'recentOrders' => $recentOrders,
            'lowStockItems' => $lowStockItems,
            'recentLogs' => $recentLogs,
            'executiveSummary' => $summary,
        ]);
    }

    public function aiSummary(
        Request $request,
        AiInsightService $ai,
        ShopeeAdapter $shopee,
        TikTokShopAdapter $tiktok,
    ): JsonResponse {
        $period = (string) $request->input('period', 'all');
        $metrics = $this->collectMetrics($this->resolvePeriodStart($period), $shopee, $tiktok);

        return response()->json($ai->generateExecutiveSummary($metrics['summary_input']));
    }

    /**
     * Ekspor CSV pesanan terbayar lintas kanal (selaras dengan laporan admin public_html).
     */
    public function exportCsv(Request $request): StreamedResponse
    {
        $period = (string) $request->query('period', 'all');
        $rangeStart = $this->resolvePeriodStart($period);
        $filename = 'laporan-penjualan-omnichannel-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($rangeStart): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'No. Pesanan',
                'Kanal',
                'Tanggal',
                'Pembeli',
                'Status',
                'Subtotal',
                'Diskon',
                'Fee Platform',
                'Ongkir',
                'Gross Pembeli',
                'Net Payout',
                'Resi',
            ]);

            OmnichannelOrder::query()
                ->with('channel:id,name')
                ->whereIn('status_unified', self::PAID_STATUSES)
                ->when($rangeStart !== null, fn (Builder $q) => $q->where('ordered_at', '>=', $rangeStart))
                ->orderByDesc('ordered_at')
                ->chunk(200, function ($orders) use ($out): void {
                    foreach ($orders as $order) {
                        fputcsv($out, [
                            $order->order_number,
                            $order->channel?->name ?? '-',
                            $order->ordered_at->format('Y-m-d H:i'),
                            $order->buyer_name,
                            $order->status_unified->label(),
                            $order->subtotal,
                            $order->discount_amount,
                            $order->platform_fee,
                            $order->shipping_cost,
                            $order->gross_amount,
                            $order->net_payout,
                            $order->airwaybill_number ?? '',
                        ]);
                    }
                });

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function resolvePeriodStart(string $period): ?Carbon
    {
        return match ($period) {
            'today' => today(),
            'this_month' => now()->startOfMonth(),
            '30d' => now()->subDays(30)->startOfDay(),
            default => null,
        };
    }

    /**
     * @return array{
     *   kpis: array<string, int>,
     *   channel_breakdown: list<array<string, mixed>>,
     *   best_sellers: list<array<string, mixed>>,
     *   sales_trend: list<array<string, mixed>>,
     *   rfm_breakdown: list<array<string, mixed>>,
     *   summary_input: array<string, mixed>
     * }
     */
    private function collectMetrics(
        ?Carbon $rangeStart,
        ShopeeAdapter $shopee,
        TikTokShopAdapter $tiktok,
    ): array {
        $paidQuery = OmnichannelOrder::query()
            ->whereIn('status_unified', self::PAID_STATUSES)
            ->when($rangeStart !== null, fn (Builder $q) => $q->where('ordered_at', '>=', $rangeStart));

        $grossRevenue = (int) (clone $paidQuery)->sum('gross_amount');
        $netPayout = (int) (clone $paidQuery)->sum('net_payout');
        $platformFees = (int) (clone $paidQuery)->sum('platform_fee');
        $totalOrders = (int) (clone $paidQuery)->count();

        $newOrdersToday = OmnichannelOrder::query()->whereDate('ordered_at', today())->count();
        $unpaidCount = OmnichannelOrder::query()->where('status_unified', UnifiedOrderStatus::Unpaid->value)->count();
        $readyToShip = OmnichannelOrder::query()->where('status_unified', UnifiedOrderStatus::ReadyToShip->value)->count();
        $cancelledCount = OmnichannelOrder::query()
            ->where('status_unified', UnifiedOrderStatus::Cancelled->value)
            ->when($rangeStart !== null, fn (Builder $q) => $q->where('ordered_at', '>=', $rangeStart))
            ->count();

        $monthStart = now()->startOfMonth();
        $revenueThisMonth = (int) OmnichannelOrder::query()
            ->whereIn('status_unified', self::PAID_STATUSES)
            ->where('ordered_at', '>=', $monthStart)
            ->sum('gross_amount');
        $ordersThisMonth = OmnichannelOrder::query()
            ->whereIn('status_unified', self::PAID_STATUSES)
            ->where('ordered_at', '>=', $monthStart)
            ->count();

        $totalCustomers = CrmCustomer::query()->count();
        $activeVips = CrmCustomer::query()->where('membership_status', 'active')->count();
        $pendingVips = CrmCustomer::query()->where('membership_status', 'pending')->count();
        $atRiskCount = CrmCustomer::query()->where('rfm_segment', RfmSegment::AtRisk->value)->count();

        $allSkus = MasterSku::query()->with('bundleItems.component')->where('is_active', true)->get();
        $lowStockCount = $allSkus->filter(fn (MasterSku $sku): bool => $sku->effectiveStock() <= $sku->safety_buffer)->count();

        $channels = Channel::query()->withCount('listings')->orderBy('id')->get();
        $channelBreakdown = $channels->map(function (Channel $ch) use ($rangeStart, $shopee, $tiktok): array {
            $orders = $ch->orders()
                ->whereIn('status_unified', self::PAID_STATUSES)
                ->when($rangeStart !== null, fn (Builder $q) => $q->where('ordered_at', '>=', $rangeStart));

            $allChannelOrders = $ch->orders()
                ->when($rangeStart !== null, fn (Builder $q) => $q->where('ordered_at', '>=', $rangeStart))
                ->count();

            $unitsSold = (int) OmnichannelOrderItem::query()
                ->whereHas('order', fn (Builder $q) => $q
                    ->where('channel_id', $ch->id)
                    ->whereIn('status_unified', self::PAID_STATUSES)
                    ->when($rangeStart !== null, fn (Builder $sub) => $sub->where('ordered_at', '>=', $rangeStart)))
                ->sum('qty');

            $isLiveConnected = match ($ch->code) {
                ChannelCode::WebJunso => $ch->is_active && $ch->last_synced_at !== null,
                ChannelCode::Shopee => $shopee->isConfigured($ch),
                ChannelCode::TikTok => $tiktok->isConfigured($ch),
            };

            return [
                'id' => $ch->id,
                'code' => $ch->code->value,
                'name' => $ch->name,
                'mode' => $isLiveConnected ? 'live' : $ch->mode,
                'is_api_configured' => $isLiveConnected,
                'is_active' => $ch->is_active,
                'listings_count' => $ch->listings_count,
                'orders_count' => (clone $orders)->count(),
                'all_orders_count' => $allChannelOrders,
                'units_sold' => $unitsSold,
                'gross_amount' => (int) (clone $orders)->sum('gross_amount'),
                'platform_fee' => (int) (clone $orders)->sum('platform_fee'),
                'net_payout' => (int) (clone $orders)->sum('net_payout'),
                'last_synced_at' => $ch->last_synced_at?->toIso8601String(),
            ];
        })->values()->all();

        $bestSellers = OmnichannelOrderItem::query()
            ->select(
                'sku',
                DB::raw('MAX(product_name) as product_name'),
                DB::raw('SUM(qty) as qty'),
                DB::raw('SUM(line_total) as revenue')
            )
            ->whereHas('order', fn (Builder $q) => $q
                ->whereIn('status_unified', self::PAID_STATUSES)
                ->when($rangeStart !== null, fn (Builder $sub) => $sub->where('ordered_at', '>=', $rangeStart)))
            ->groupBy('sku')
            ->orderByDesc('qty')
            ->limit(6)
            ->get()
            ->map(fn (OmnichannelOrderItem $item): array => [
                'sku' => $item->sku,
                'product_name' => $item->product_name,
                'qty' => (int) $item->getAttribute('qty'),
                'revenue' => (int) $item->getAttribute('revenue'),
            ])
            ->values()
            ->all();

        $salesTrend = OmnichannelOrder::query()
            ->whereIn('status_unified', self::PAID_STATUSES)
            ->when($rangeStart !== null, fn (Builder $q) => $q->where('ordered_at', '>=', $rangeStart))
            ->orderBy('ordered_at')
            ->get(['ordered_at', 'gross_amount', 'net_payout'])
            ->groupBy(fn (OmnichannelOrder $order): string => $order->ordered_at->format('Y-m'))
            ->map(fn ($group, string $month): array => [
                'period' => Carbon::createFromFormat('Y-m', $month)?->translatedFormat('M Y') ?? $month,
                'orders_count' => $group->count(),
                'gross_amount' => (int) $group->sum('gross_amount'),
                'net_payout' => (int) $group->sum('net_payout'),
            ])
            ->values()
            ->all();

        $rfmCounts = CrmCustomer::query()
            ->selectRaw('rfm_segment, count(*) as total')
            ->groupBy('rfm_segment')
            ->pluck('total', 'rfm_segment')
            ->all();

        $rfmBreakdown = array_map(fn (RfmSegment $seg): array => [
            'value' => $seg->value,
            'label' => $seg->label(),
            'count' => (int) ($rfmCounts[$seg->value] ?? 0),
        ], RfmSegment::cases());

        $sortedChannels = collect($channelBreakdown)->sortByDesc('gross_amount')->values();
        $topChannel = $sortedChannels->first()['name'] ?? 'Website junso.id';

        return [
            'kpis' => [
                'gross_revenue' => $grossRevenue,
                'net_payout' => $netPayout,
                'platform_fees' => $platformFees,
                'total_orders' => $totalOrders,
                'new_orders_today' => $newOrdersToday,
                'unpaid_count' => $unpaidCount,
                'ready_to_ship' => $readyToShip,
                'cancelled_count' => $cancelledCount,
                'revenue_this_month' => $revenueThisMonth,
                'orders_this_month' => $ordersThisMonth,
                'total_customers' => $totalCustomers,
                'active_vips' => $activeVips,
                'pending_vips' => $pendingVips,
                'low_stock_count' => $lowStockCount,
                'total_skus' => $allSkus->count(),
            ],
            'channel_breakdown' => $channelBreakdown,
            'best_sellers' => $bestSellers,
            'sales_trend' => $salesTrend,
            'rfm_breakdown' => $rfmBreakdown,
            'summary_input' => [
                'net_payout_total' => $netPayout,
                'gross_revenue' => $grossRevenue,
                'total_orders' => $totalOrders,
                'ready_to_ship' => $readyToShip,
                'low_stock_count' => $lowStockCount,
                'at_risk_count' => $atRiskCount,
                'top_channel' => $topChannel,
            ],
        ];
    }
}
