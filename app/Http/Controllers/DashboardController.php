<?php

namespace App\Http\Controllers;

use App\Enums\ChannelCode;
use App\Enums\RfmSegment;
use App\Enums\TaskStatus;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\CrmCustomer;
use App\Models\DailyTask;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\OmnichannelOrderItem;
use App\Models\SyncLog;
use App\Models\User;
use App\Services\AiInsightService;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\ErpReportService;
use App\Services\LiveMonitorService;
use App\Services\OmnichannelSyncService;
use App\Services\RestockForecastService;
use App\Services\SalesAnalyticsService;
use App\Support\CsvSafe;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DashboardController extends Controller
{
    private const REPORT_TZ = 'Asia/Jakarta';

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

    /**
     * Bulan ringkas berbahasa Indonesia agar label diagram konsisten di semua OS/locale PHP.
     *
     * @var array<int, string>
     */
    private const ID_MONTHS_SHORT = [
        1 => 'Jan',
        2 => 'Feb',
        3 => 'Mar',
        4 => 'Apr',
        5 => 'Mei',
        6 => 'Jun',
        7 => 'Jul',
        8 => 'Agu',
        9 => 'Sep',
        10 => 'Okt',
        11 => 'Nov',
        12 => 'Des',
    ];

    public function index(
        Request $request,
        OmnichannelSyncService $sync,
        AiInsightService $ai,
        ShopeeAdapter $shopee,
        TikTokShopAdapter $tiktok,
        ErpReportService $erp,
    ): Response {
        $sync->ensureDefaultChannels();

        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;
        $period = $this->normalizePeriod((string) $request->query('period', 'all'));
        $rangeStart = $this->resolvePeriodStart($period);
        $metrics = $this->collectMetrics($period, $rangeStart, $shopee, $tiktok);
        $erpSummary = $erp->buildSummary($rangeStart);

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
                'gross_amount' => $canViewFinancials ? $order->gross_amount : null,
                'net_payout' => $canViewFinancials ? $order->net_payout : null,
                'ordered_at' => $order->ordered_at->toIso8601String(),
            ]);

        $allCatalogSkus = MasterSku::query()
            ->with('bundleItems.component')
            ->where('is_active', true)
            ->get();

        $lowStockItems = $allCatalogSkus
            ->filter(fn (MasterSku $sku): bool => $sku->safety_buffer > 0 && $sku->effectiveStock() <= $sku->safety_buffer)
            ->map(fn (MasterSku $sku): array => [
                'id' => $sku->id,
                'sku' => $sku->sku,
                'accurate_code' => $sku->resolvedAccurateCode(),
                'name' => $sku->name,
                'category_name' => $sku->category_name,
                'unit' => $sku->unit ?: ($sku->is_bundle ? 'Paket' : 'PCS'),
                'is_sellable' => $sku->is_sellable,
                'is_bundle' => $sku->is_bundle,
                'effective_stock' => $sku->effectiveStock(),
                'safety_buffer' => $sku->safety_buffer,
            ])
            ->sortBy('effective_stock')
            ->values()
            ->take(8)
            ->all();

        $catalogSummary = [
            'total_items' => $allCatalogSkus->count(),
            'sellable_items' => $allCatalogSkus->where('is_sellable', true)->count(),
            'material_items' => $allCatalogSkus->where('is_sellable', false)->count(),
            'low_stock_items' => $allCatalogSkus->filter(fn (MasterSku $sku): bool => $sku->safety_buffer > 0 && $sku->effectiveStock() <= $sku->safety_buffer)->count(),
        ];

        $recentLogs = $canViewFinancials
            ? SyncLog::query()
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
                ])
                ->all()
            : [];

        $dailyTaskOverview = $this->collectDailyTasksPreview($request->user(), $canViewFinancials);

        $summary = $ai->generateExecutiveSummary($metrics['summary_input']);

        return Inertia::render('owner/dashboard', [
            'salesSnapshot' => app(SalesAnalyticsService::class)->snapshot(7),
            'liveMonitor' => app(LiveMonitorService::class)->dashboard($request->user()->canViewFinancialReports()),
            'period' => $period,
            'financialsRestricted' => false,
            'kpis' => $metrics['kpis'],
            'periodComparison' => $metrics['period_comparison'],
            'channelBreakdown' => $metrics['channel_breakdown'],
            'bestSellers' => $metrics['best_sellers'],
            'salesTrend' => $metrics['sales_trend'],
            'reports' => $metrics['reports'],
            'rfmBreakdown' => $metrics['rfm_breakdown'],
            'recentOrders' => $recentOrders,
            'lowStockItems' => $lowStockItems,
            'catalogSummary' => $catalogSummary,
            'webOverview' => $sync->getWebBridgeOverview(),
            'erpOverview' => [
                'kpis' => $erpSummary['kpis'],
                'expenseBreakdown' => array_slice($erpSummary['expenseBreakdown'], 0, 5),
            ],
            'recentLogs' => $recentLogs,
            'dailyTasks' => $dailyTaskOverview['tasks'],
            'taskSummary' => $dailyTaskOverview['summary'],
            'executiveSummary' => $summary,
        ]);
    }

    /**
     * @return array{tasks: list<array<string, mixed>>, summary: array<string, int>}
     */
    private function collectDailyTasksPreview(?User $user, bool $canAssign): array
    {
        $query = DailyTask::query()
            ->with(['creator:id,name', 'assignee:id,name'])
            ->withCount([
                'messages',
                'messages as attachments_count' => fn ($q) => $q->whereNotNull('attachment_path'),
                'messages as proof_count' => fn ($q) => $q->where('is_proof', true),
            ])
            ->when(! $canAssign && $user !== null, function (Builder $q) use ($user): void {
                $q->where(function (Builder $sub) use ($user): void {
                    $sub->where('assigned_to', $user->id)
                        ->orWhereNull('assigned_to');
                });
            });

        $all = (clone $query)->get(['id', 'status']);
        $tasks = (clone $query)
            ->orderByLatestActivity()
            ->limit(5)
            ->get()
            ->map(fn (DailyTask $t): array => [
                'id' => $t->id,
                'title' => $t->title,
                'priority' => $t->priority->value,
                'priority_label' => $t->priority->label(),
                'status' => $t->status->value,
                'status_label' => $t->status->label(),
                'task_date' => $t->task_date->toDateString(),
                'due_time' => $t->due_time,
                'assignee_name' => $t->assignee?->name ?? 'Semua Karyawan',
                'creator_name' => $t->creator?->name ?? 'Owner',
                'messages_count' => (int) ($t->getAttribute('messages_count') ?? 0),
                'attachments_count' => (int) ($t->getAttribute('attachments_count') ?? 0),
                'proof_count' => (int) ($t->getAttribute('proof_count') ?? 0),
            ])
            ->all();

        return [
            'tasks' => $tasks,
            'summary' => [
                'total' => $all->count(),
                'pending' => $all->where('status', TaskStatus::Pending)->count(),
                'in_progress' => $all->where('status', TaskStatus::InProgress)->count(),
                'submitted' => $all->where('status', TaskStatus::Submitted)->count(),
                'completed' => $all->where('status', TaskStatus::Completed)->count(),
                'revision' => $all->where('status', TaskStatus::Revision)->count(),
            ],
        ];
    }

    public function aiSummary(
        Request $request,
        AiInsightService $ai,
        ShopeeAdapter $shopee,
        TikTokShopAdapter $tiktok,
    ): JsonResponse {
        $period = $this->normalizePeriod((string) $request->input('period', 'all'));
        $metrics = $this->collectMetrics($period, $this->resolvePeriodStart($period), $shopee, $tiktok);

        return response()->json($ai->generateExecutiveSummary($metrics['summary_input'], fresh: true));
    }

    /**
     * Halaman Laporan Eksekutif Siap Cetak / Simpan PDF (khusus Owner).
     */
    public function executivePrint(
        Request $request,
        ShopeeAdapter $shopee,
        TikTokShopAdapter $tiktok,
        ErpReportService $erp,
        SalesAnalyticsService $sales,
        RestockForecastService $forecast,
    ): Response {
        $period = $this->normalizePeriod((string) $request->query('period', '30d'));
        $rangeStart = $this->resolvePeriodStart($period);
        $metrics = $this->collectMetrics($period, $rangeStart, $shopee, $tiktok);
        $erpSummary = $erp->buildSummary($rangeStart);

        $periodLabels = [
            'today' => 'Hari Ini',
            '30d' => '30 Hari Terakhir',
            'this_month' => 'Bulan Ini',
            'this_year' => 'Tahun Ini',
            'all' => 'Sepanjang Waktu',
        ];

        return Inertia::render('reports/executive-print', [
            'period' => $period,
            'periodLabel' => $periodLabels[$period] ?? '30 Hari Terakhir',
            'generatedAt' => now(self::REPORT_TZ)->format('d M Y, H.i').' WIB',
            'kpis' => $metrics['kpis'],
            'erpKpis' => $erpSummary['kpis'],
            'channelProfitability' => $erpSummary['channelProfitability'],
            'bestSellers' => $metrics['best_sellers'],
            'salesSnapshot' => $sales->snapshot(30),
            'restockAlerts' => $forecast->restockRecommendations(true, 10),
        ]);
    }

    /**
     * Ekspor CSV pesanan terbayar atau rekap laporan Harian/Bulanan/Tahunan lintas kanal.
     */
    public function exportCsv(Request $request): StreamedResponse
    {
        $period = $this->normalizePeriod((string) $request->query('period', 'all'));
        $mode = (string) $request->query('mode', 'orders');
        if (! in_array($mode, ['orders', 'daily', 'monthly', 'yearly'], true)) {
            $mode = 'orders';
        }

        $rangeStart = $this->resolvePeriodStart($period);
        $stamp = now(self::REPORT_TZ)->format('Ymd-His');

        if ($mode !== 'orders') {
            $orders = $this->queryPaidOrders($rangeStart)->get();
            $rows = $this->buildPeriodReport($orders, $mode, $period);
            $filename = "laporan-penjualan-{$mode}-{$stamp}.csv";

            return response()->streamDownload(function () use ($rows): void {
                $out = fopen('php://output', 'w');
                if ($out === false) {
                    return;
                }

                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, [
                    'Periode',
                    'Order Lunas',
                    'Unit Terjual',
                    'Website junso.id (Gross)',
                    'Shopee (Gross)',
                    'TikTok Shop (Gross)',
                    'Total Gross Pembeli',
                    'Fee Platform',
                    'Net Payout',
                    'Rata-rata Order',
                    'Pertumbuhan (%)',
                ]);

                foreach ($rows as $row) {
                    fputcsv($out, [
                        $row['label'],
                        $row['orders_count'],
                        $row['units_sold'],
                        $row['channels']['web_junso']['gross'],
                        $row['channels']['shopee']['gross'],
                        $row['channels']['tiktok']['gross'],
                        $row['gross_amount'],
                        $row['platform_fee'],
                        $row['net_payout'],
                        $row['avg_order_value'],
                        $row['growth_pct'] === null ? '-' : $row['growth_pct'].'%',
                    ]);
                }

                fclose($out);
            }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        $filename = 'laporan-penjualan-omnichannel-'.$stamp.'.csv';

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
                            $order->ordered_at->timezone(self::REPORT_TZ)->format('Y-m-d H:i'),
                            CsvSafe::cell($order->buyer_name),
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

    private function normalizePeriod(string $period): string
    {
        return in_array($period, ['all', 'this_year', 'this_month', '30d', 'today'], true)
            ? $period
            : 'all';
    }

    private function resolvePeriodStart(string $period): ?Carbon
    {
        $nowWib = now(self::REPORT_TZ);

        return match ($period) {
            'today' => $nowWib->copy()->startOfDay()->utc(),
            '30d' => $nowWib->copy()->subDays(29)->startOfDay()->utc(),
            'this_month' => $nowWib->copy()->startOfMonth()->utc(),
            'this_year' => $nowWib->copy()->startOfYear()->utc(),
            default => null,
        };
    }

    /**
     * @return Builder<OmnichannelOrder>
     */
    private function queryPaidOrders(?Carbon $rangeStart): Builder
    {
        return OmnichannelOrder::query()
            ->with(['channel:id,code', 'items:id,omnichannel_order_id,qty'])
            ->whereIn('status_unified', self::PAID_STATUSES)
            ->where('is_sample', false) // sampel gratis bukan penjualan
            ->when($rangeStart !== null, fn (Builder $q) => $q->where('ordered_at', '>=', $rangeStart))
            ->orderBy('ordered_at');
    }

    /**
     * @return array{
     *   kpis: array<string, int>,
     *   period_comparison: array<string, mixed>,
     *   channel_breakdown: list<array<string, mixed>>,
     *   best_sellers: list<array<string, mixed>>,
     *   sales_trend: list<array<string, mixed>>,
     *   reports: array{daily: list<array<string, mixed>>, monthly: list<array<string, mixed>>, yearly: list<array<string, mixed>>},
     *   rfm_breakdown: list<array<string, mixed>>,
     *   summary_input: array<string, mixed>
     * }
     */
    private function collectMetrics(
        string $period,
        ?Carbon $rangeStart,
        ShopeeAdapter $shopee,
        TikTokShopAdapter $tiktok,
    ): array {
        $paidOrders = $this->queryPaidOrders($rangeStart)->get();

        $grossRevenue = (int) $paidOrders->sum('gross_amount');
        $netPayout = (int) $paidOrders->sum('net_payout');
        $platformFees = (int) $paidOrders->sum('platform_fee');
        $totalOrders = $paidOrders->count();
        $totalUnits = (int) $paidOrders->sum(fn (OmnichannelOrder $order): int => (int) $order->items->sum('qty'));

        $nowWib = now(self::REPORT_TZ);
        $todayStartUtc = $nowWib->copy()->startOfDay()->utc();
        $yesterdayStartUtc = $nowWib->copy()->subDay()->startOfDay()->utc();
        $monthStartUtc = $nowWib->copy()->startOfMonth()->utc();
        $lastMonthStartUtc = $nowWib->copy()->subMonthNoOverflow()->startOfMonth()->utc();
        $yearStartUtc = $nowWib->copy()->startOfYear()->utc();
        $lastYearStartUtc = $nowWib->copy()->subYear()->startOfYear()->utc();

        $newOrdersToday = OmnichannelOrder::query()->where('ordered_at', '>=', $todayStartUtc)->count();
        $unpaidCount = OmnichannelOrder::query()->where('status_unified', UnifiedOrderStatus::Unpaid->value)->count();
        $readyToShip = OmnichannelOrder::query()->where('status_unified', UnifiedOrderStatus::ReadyToShip->value)->count();
        $cancelledCount = OmnichannelOrder::query()
            ->where('status_unified', UnifiedOrderStatus::Cancelled->value)
            ->when($rangeStart !== null, fn (Builder $q) => $q->where('ordered_at', '>=', $rangeStart))
            ->count();

        $todayPaid = $this->sumWindowStats($todayStartUtc, null);
        $yesterdayPaid = $this->sumWindowStats($yesterdayStartUtc, $todayStartUtc);
        $thisMonthPaid = $this->sumWindowStats($monthStartUtc, null);
        $lastMonthPaid = $this->sumWindowStats($lastMonthStartUtc, $monthStartUtc);
        $thisYearPaid = $this->sumWindowStats($yearStartUtc, null);
        $lastYearPaid = $this->sumWindowStats($lastYearStartUtc, $yearStartUtc);

        $totalCustomers = CrmCustomer::query()->count();
        $activeVips = CrmCustomer::query()->where('membership_status', 'active')->count();
        $pendingVips = CrmCustomer::query()->where('membership_status', 'pending')->count();
        $atRiskCount = CrmCustomer::query()->where('rfm_segment', RfmSegment::AtRisk->value)->count();

        $allSkus = MasterSku::query()->with('bundleItems.component')->where('is_active', true)->get();
        $lowStockCount = $allSkus->filter(fn (MasterSku $sku): bool => $sku->isLowStock())->count();

        $channels = Channel::query()->withCount('listings')->orderBy('id')->get();
        $channelBreakdown = $channels->map(function (Channel $ch) use ($paidOrders, $rangeStart, $shopee, $tiktok): array {
            $chOrders = $paidOrders->where('channel_id', $ch->id);

            $allChannelOrders = $ch->orders()
                ->when($rangeStart !== null, fn (Builder $q) => $q->where('ordered_at', '>=', $rangeStart))
                ->count();

            $readyCount = $ch->orders()
                ->where('status_unified', UnifiedOrderStatus::ReadyToShip->value)
                ->when($rangeStart !== null, fn (Builder $q) => $q->where('ordered_at', '>=', $rangeStart))
                ->count();

            $unitsSold = (int) $chOrders->sum(fn (OmnichannelOrder $o): int => (int) $o->items->sum('qty'));

            $isLiveConnected = match ($ch->code) {
                ChannelCode::WebJunso => $ch->is_active && $ch->last_synced_at !== null,
                ChannelCode::Shopee => $shopee->isConfigured($ch),
                ChannelCode::TikTok => $tiktok->isConfigured($ch),
                ChannelCode::OfflineEvent => $ch->is_active,
            };

            return [
                'id' => $ch->id,
                'code' => $ch->code->value,
                'name' => $ch->name,
                'mode' => $isLiveConnected ? 'live' : $ch->mode,
                'is_api_configured' => $isLiveConnected,
                'is_active' => $ch->is_active,
                'listings_count' => $ch->listings_count,
                'orders_count' => $chOrders->count(),
                'all_orders_count' => $allChannelOrders,
                'ready_count' => $readyCount,
                'units_sold' => $unitsSold,
                'gross_amount' => (int) $chOrders->sum('gross_amount'),
                'platform_fee' => (int) $chOrders->sum('platform_fee'),
                'net_payout' => (int) $chOrders->sum('net_payout'),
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
                ->where('is_sample', false)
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

        $dailyReport = $this->buildPeriodReport($paidOrders, 'daily', $period);
        $monthlyReport = $this->buildPeriodReport($paidOrders, 'monthly', $period);
        $yearlyReport = $this->buildPeriodReport($paidOrders, 'yearly', $period);

        $salesTrend = array_map(fn (array $row): array => [
            'period' => $row['label'],
            'orders_count' => $row['orders_count'],
            'gross_amount' => $row['gross_amount'],
            'net_payout' => $row['net_payout'],
        ], $monthlyReport);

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
                'total_units' => $totalUnits,
                'avg_order_value' => $totalOrders > 0 ? (int) round($grossRevenue / $totalOrders) : 0,
                'new_orders_today' => $newOrdersToday,
                'unpaid_count' => $unpaidCount,
                'ready_to_ship' => $readyToShip,
                'cancelled_count' => $cancelledCount,
                'revenue_this_month' => $thisMonthPaid['gross'],
                'orders_this_month' => $thisMonthPaid['orders'],
                'total_customers' => $totalCustomers,
                'active_vips' => $activeVips,
                'pending_vips' => $pendingVips,
                'low_stock_count' => $lowStockCount,
                'total_skus' => $allSkus->count(),
            ],
            'period_comparison' => [
                'daily' => [
                    'label' => 'Hari Ini ('.$nowWib->format('d').' '.self::ID_MONTHS_SHORT[(int) $nowWib->format('n')].')',
                    'gross' => $todayPaid['gross'],
                    'net' => $todayPaid['net'],
                    'orders' => $todayPaid['orders'],
                    'prev_gross' => $yesterdayPaid['gross'],
                    'growth_pct' => $this->calcGrowth($todayPaid['gross'], $yesterdayPaid['gross']),
                ],
                'monthly' => [
                    'label' => 'Bulan Ini ('.self::ID_MONTHS_SHORT[(int) $nowWib->format('n')].' '.$nowWib->format('Y').')',
                    'gross' => $thisMonthPaid['gross'],
                    'net' => $thisMonthPaid['net'],
                    'orders' => $thisMonthPaid['orders'],
                    'prev_gross' => $lastMonthPaid['gross'],
                    'growth_pct' => $this->calcGrowth($thisMonthPaid['gross'], $lastMonthPaid['gross']),
                ],
                'yearly' => [
                    'label' => 'Tahun Ini ('.$nowWib->format('Y').')',
                    'gross' => $thisYearPaid['gross'],
                    'net' => $thisYearPaid['net'],
                    'orders' => $thisYearPaid['orders'],
                    'prev_gross' => $lastYearPaid['gross'],
                    'growth_pct' => $this->calcGrowth($thisYearPaid['gross'], $lastYearPaid['gross']),
                ],
            ],
            'channel_breakdown' => $channelBreakdown,
            'best_sellers' => $bestSellers,
            'sales_trend' => $salesTrend,
            'reports' => [
                'daily' => $dailyReport,
                'monthly' => $monthlyReport,
                'yearly' => $yearlyReport,
            ],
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

    /**
     * @return array{gross: int, net: int, orders: int}
     */
    private function sumWindowStats(Carbon $startUtc, ?Carbon $endUtc): array
    {
        $query = OmnichannelOrder::query()
            ->whereIn('status_unified', self::PAID_STATUSES)
            ->where('ordered_at', '>=', $startUtc)
            ->when($endUtc !== null, fn (Builder $q) => $q->where('ordered_at', '<', $endUtc));

        return [
            'gross' => (int) (clone $query)->sum('gross_amount'),
            'net' => (int) (clone $query)->sum('net_payout'),
            'orders' => (int) (clone $query)->where('is_sample', false)->count(),
        ];
    }

    /**
     * @param  Collection<int, OmnichannelOrder>  $orders
     * @return list<array<string, mixed>>
     */
    private function buildPeriodReport(Collection $orders, string $granularity, string $periodFilter): array
    {
        $buckets = [];

        foreach ($orders as $order) {
            $local = $order->ordered_at->timezone(self::REPORT_TZ);
            $key = match ($granularity) {
                'daily' => $local->format('Y-m-d'),
                'yearly' => $local->format('Y'),
                default => $local->format('Y-m'),
            };

            if (! isset($buckets[$key])) {
                $buckets[$key] = $this->emptyPeriodBucket($key, $granularity);
            }

            $units = (int) $order->items->sum('qty');
            $channelKey = $order->channel?->code->value ?? ChannelCode::WebJunso->value;
            if (! isset($buckets[$key]['channels'][$channelKey])) {
                $channelKey = ChannelCode::WebJunso->value;
            }

            $buckets[$key]['orders_count']++;
            $buckets[$key]['units_sold'] += $units;
            $buckets[$key]['gross_amount'] += $order->gross_amount;
            $buckets[$key]['platform_fee'] += $order->platform_fee;
            $buckets[$key]['net_payout'] += $order->net_payout;

            $buckets[$key]['channels'][$channelKey]['orders']++;
            $buckets[$key]['channels'][$channelKey]['gross'] += $order->gross_amount;
            $buckets[$key]['channels'][$channelKey]['net'] += $order->net_payout;
        }

        // Pada filter rentang harian pendek (Hari Ini / Bulan Ini / 30 Hari), isi tanggal kalender agar grafik kontinyu.
        if ($granularity === 'daily' && in_array($periodFilter, ['today', 'this_month', '30d'], true)) {
            $nowWib = now(self::REPORT_TZ);
            $cursor = match ($periodFilter) {
                'today' => $nowWib->copy()->startOfDay(),
                'this_month' => $nowWib->copy()->startOfMonth(),
                default => $nowWib->copy()->subDays(29)->startOfDay(),
            };
            $end = $nowWib->copy()->startOfDay();

            while ($cursor->lte($end)) {
                $key = $cursor->format('Y-m-d');
                if (! isset($buckets[$key])) {
                    $buckets[$key] = $this->emptyPeriodBucket($key, 'daily');
                }
                $cursor->addDay();
            }
        }

        ksort($buckets);

        $rows = [];
        $previousGross = null;

        foreach ($buckets as $bucket) {
            $bucket['avg_order_value'] = $bucket['orders_count'] > 0
                ? (int) round($bucket['gross_amount'] / $bucket['orders_count'])
                : 0;
            $bucket['growth_pct'] = $this->calcGrowth($bucket['gross_amount'], $previousGross);
            $previousGross = $bucket['gross_amount'];
            $rows[] = $bucket;
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyPeriodBucket(string $key, string $granularity): array
    {
        [$label, $shortLabel] = $this->formatBucketLabel($key, $granularity);

        return [
            'key' => $key,
            'label' => $label,
            'short_label' => $shortLabel,
            'orders_count' => 0,
            'units_sold' => 0,
            'gross_amount' => 0,
            'platform_fee' => 0,
            'net_payout' => 0,
            'avg_order_value' => 0,
            'growth_pct' => null,
            'channels' => [
                ChannelCode::WebJunso->value => ['orders' => 0, 'gross' => 0, 'net' => 0],
                ChannelCode::Shopee->value => ['orders' => 0, 'gross' => 0, 'net' => 0],
                ChannelCode::TikTok->value => ['orders' => 0, 'gross' => 0, 'net' => 0],
                ChannelCode::OfflineEvent->value => ['orders' => 0, 'gross' => 0, 'net' => 0],
            ],
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function formatBucketLabel(string $key, string $granularity): array
    {
        if ($granularity === 'yearly') {
            return [$key, $key];
        }

        if ($granularity === 'daily') {
            $dt = Carbon::createFromFormat('Y-m-d', $key, self::REPORT_TZ);
            if ($dt === false) {
                return [$key, $key];
            }
            $mon = self::ID_MONTHS_SHORT[(int) $dt->format('n')];

            return [
                $dt->format('d').' '.$mon.' '.$dt->format('Y'),
                $dt->format('d').' '.$mon,
            ];
        }

        $dt = Carbon::createFromFormat('Y-m', $key, self::REPORT_TZ);
        if ($dt === false) {
            return [$key, $key];
        }
        $mon = self::ID_MONTHS_SHORT[(int) $dt->format('n')];

        return [
            $mon.' '.$dt->format('Y'),
            $mon.' '.$dt->format('y'),
        ];
    }

    private function calcGrowth(int $current, ?int $previous): ?float
    {
        if ($previous === null || $previous <= 0) {
            return null;
        }

        return round((($current - $previous) / $previous) * 100, 1);
    }
}
