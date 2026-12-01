<?php

namespace App\Http\Controllers;

use App\Enums\RfmSegment;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\CrmCustomer;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\SyncLog;
use App\Services\AiInsightService;
use App\Services\OmnichannelSyncService;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(OmnichannelSyncService $sync, AiInsightService $ai): Response
    {
        $sync->ensureDefaultChannels();
        $metrics = $this->collectMetrics();

        $recentOrders = OmnichannelOrder::query()
            ->with('channel:id,code,name')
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
            ->filter(fn (array $row): bool => $row['effective_stock'] <= ($row['safety_buffer'] + 3))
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
            'kpis' => $metrics['kpis'],
            'channelBreakdown' => $metrics['channel_breakdown'],
            'rfmBreakdown' => $metrics['rfm_breakdown'],
            'recentOrders' => $recentOrders,
            'lowStockItems' => $lowStockItems,
            'recentLogs' => $recentLogs,
            'executiveSummary' => $summary,
        ]);
    }

    public function aiSummary(AiInsightService $ai): JsonResponse
    {
        $metrics = $this->collectMetrics();

        return response()->json($ai->generateExecutiveSummary($metrics['summary_input']));
    }

    /**
     * @return array{
     *   kpis: array<string, int>,
     *   channel_breakdown: list<array<string, mixed>>,
     *   rfm_breakdown: list<array<string, mixed>>,
     *   summary_input: array<string, mixed>
     * }
     */
    private function collectMetrics(): array
    {
        $validOrders = OmnichannelOrder::query()
            ->where('status_unified', '!=', UnifiedOrderStatus::Cancelled->value);

        $grossRevenue = (int) (clone $validOrders)->sum('gross_amount');
        $netPayout = (int) (clone $validOrders)->sum('net_payout');
        $platformFees = (int) (clone $validOrders)->sum('platform_fee');
        $totalOrders = (int) (clone $validOrders)->count();
        $readyToShip = OmnichannelOrder::query()
            ->where('status_unified', UnifiedOrderStatus::ReadyToShip->value)
            ->count();

        $totalCustomers = CrmCustomer::query()->count();
        $activeVips = CrmCustomer::query()->where('membership_status', 'active')->count();
        $atRiskCount = CrmCustomer::query()->where('rfm_segment', RfmSegment::AtRisk->value)->count();

        $allSkus = MasterSku::query()->with('bundleItems.component')->where('is_active', true)->get();
        $lowStockCount = $allSkus->filter(fn (MasterSku $sku): bool => $sku->effectiveStock() <= $sku->safety_buffer)->count();

        $channels = Channel::query()->get();
        $channelBreakdown = $channels->map(function (Channel $ch): array {
            $orders = $ch->orders()->where('status_unified', '!=', UnifiedOrderStatus::Cancelled->value);

            return [
                'id' => $ch->id,
                'code' => $ch->code->value,
                'name' => $ch->name,
                'mode' => $ch->mode,
                'is_active' => $ch->is_active,
                'orders_count' => (clone $orders)->count(),
                'gross_amount' => (int) (clone $orders)->sum('gross_amount'),
                'net_payout' => (int) (clone $orders)->sum('net_payout'),
                'last_synced_at' => $ch->last_synced_at?->toIso8601String(),
            ];
        })->sortByDesc('gross_amount')->values()->all();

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

        $topChannel = $channelBreakdown[0]['name'] ?? 'Website junso.id';

        return [
            'kpis' => [
                'gross_revenue' => $grossRevenue,
                'net_payout' => $netPayout,
                'platform_fees' => $platformFees,
                'total_orders' => $totalOrders,
                'ready_to_ship' => $readyToShip,
                'total_customers' => $totalCustomers,
                'active_vips' => $activeVips,
                'low_stock_count' => $lowStockCount,
            ],
            'channel_breakdown' => $channelBreakdown,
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
