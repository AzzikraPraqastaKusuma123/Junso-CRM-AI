<?php

namespace App\Http\Controllers;

use App\Enums\ChannelCode;
use App\Enums\TaskStatus;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\CrmCustomer;
use App\Models\DailyTask;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\OmnichannelOrderItem;
use App\Models\User;
use App\Services\CrmSettingsService;
use App\Services\InventoryService;
use App\Services\LiveMonitorService;
use App\Services\OmnichannelSyncService;
use App\Services\SalesAnalyticsService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class KaryawanDashboardController extends Controller
{
    public function index(
        Request $request,
        InventoryService $inventory,
        CrmSettingsService $settings,
        OmnichannelSyncService $sync,
    ): Response {
        /** @var User $user */
        $user = $request->user();
        $webBaseUrl = rtrim((string) $settings->get('junso_web_base_url'), '/');

        $readyQueue = OmnichannelOrder::query()
            ->with(['channel:id,code,name', 'items'])
            ->whereIn('status_unified', [
                UnifiedOrderStatus::ReadyToShip->value,
                UnifiedOrderStatus::Processing->value,
            ])
            ->latest('ordered_at')
            ->limit(8)
            ->get()
            ->map(fn (OmnichannelOrder $order): array => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'channel_code' => $order->channel?->code->value,
                'channel_name' => $order->channel?->name,
                'web_order_url' => $order->channel?->code === ChannelCode::WebJunso && $webBaseUrl !== ''
                    ? $webBaseUrl.'/admin/orders/'.$order->external_order_id
                    : null,
                'buyer_name' => $order->buyer_name,
                'shipping_city' => $order->shipping_city,
                'items_count' => $order->items->sum('qty'),
                'status_unified' => $order->status_unified->value,
                'status_label' => $order->status_unified->label(),
                'ordered_at' => $order->ordered_at->toIso8601String(),
            ])
            ->all();

        $lowStockItems = MasterSku::query()
            ->with('bundleItems.component')
            ->where('is_active', true)
            ->get()
            ->filter(fn (MasterSku $sku): bool => $sku->isLowStock())
            ->map(fn (MasterSku $sku): array => [
                'id' => $sku->id,
                'sku' => $sku->sku,
                'name' => $sku->name,
                'is_bundle' => $sku->is_bundle,
                'effective_stock' => $sku->effectiveStock(),
                'safety_buffer' => $sku->safety_buffer,
            ])
            ->sortBy('effective_stock')
            ->values()
            ->take(6)
            ->all();

        $taskQuery = DailyTask::query()
            ->regular()
            ->with([
                'creator:id,name,role,avatar_path,avatar_preset,updated_at',
                'assignee:id,name,role,avatar_path,avatar_preset,updated_at',
            ])
            ->withCount([
                'messages',
                'messages as attachments_count' => fn ($q) => $q->whereNotNull('attachment_path'),
                'messages as proof_count' => fn ($q) => $q->where('is_proof', true),
            ])
            ->visibleTo($user)
            ->where(function (Builder $q) use ($user): void {
                $q->where('assigned_to', $user->id)
                    ->orWhere('created_by', $user->id)
                    ->orWhereNull('assigned_to');
            });

        $allMyTasks = (clone $taskQuery)->get(['id', 'status']);
        $myTasks = (clone $taskQuery)
            ->orderByLatestActivity()
            ->limit(6)
            ->get()
            ->map(fn (DailyTask $t): array => [
                'id' => $t->id,
                'title' => $t->title,
                'description' => $t->description,
                'priority' => $t->priority->value,
                'priority_label' => $t->priority->label(),
                'status' => $t->status->value,
                'status_label' => $t->status->label(),
                'task_date' => $t->task_date->toDateString(),
                'due_time' => $t->due_time,
                'is_pinned_note' => (bool) $t->is_pinned_note,
                'source_path' => $t->source_path,
                'source_label' => $t->source_label,
                'assignee_name' => $t->assignee?->name ?? 'Semua Karyawan',
                'creator_name' => $t->creator?->name ?? 'Owner',
                'creator_avatar_url' => $t->creator?->avatarUrl(),
                'creator_avatar_preset' => $t->creator?->resolvedAvatarPreset() ?? 'owner_female',
                'messages_count' => (int) ($t->getAttribute('messages_count') ?? 0),
                'attachments_count' => (int) ($t->getAttribute('attachments_count') ?? 0),
                'proof_count' => (int) ($t->getAttribute('proof_count') ?? 0),
            ])
            ->all();

        $topUnitMovers = OmnichannelOrderItem::query()
            ->select('sku', DB::raw('MAX(product_name) as product_name'), DB::raw('SUM(qty) as qty'))
            ->whereHas('order', fn (Builder $q) => $q->whereIn('status_unified', [
                UnifiedOrderStatus::ReadyToShip->value,
                UnifiedOrderStatus::Processing->value,
                UnifiedOrderStatus::Shipped->value,
                UnifiedOrderStatus::Completed->value,
            ]))
            ->groupBy('sku')
            ->orderByDesc('qty')
            ->limit(5)
            ->get()
            ->map(fn (OmnichannelOrderItem $item): array => [
                'sku' => $item->sku,
                'product_name' => $item->product_name,
                'qty' => (int) $item->getAttribute('qty'),
            ])
            ->all();

        $todayWibStart = now('Asia/Jakarta')->startOfDay()->utc();

        $opsOrderAgg = DB::table('omnichannel_orders')
            ->where('status_unified', '!=', UnifiedOrderStatus::Cancelled->value)
            ->selectRaw(
                'channel_id, COUNT(*) AS orders_count, SUM(CASE WHEN status_unified = ? THEN 1 ELSE 0 END) AS ready_count',
                [UnifiedOrderStatus::ReadyToShip->value]
            )
            ->groupBy('channel_id')
            ->get()
            ->keyBy('channel_id');

        $opsUnitsAgg = DB::table('omnichannel_order_items')
            ->join('omnichannel_orders', 'omnichannel_orders.id', '=', 'omnichannel_order_items.omnichannel_order_id')
            ->where('omnichannel_orders.status_unified', '!=', UnifiedOrderStatus::Cancelled->value)
            ->selectRaw('omnichannel_orders.channel_id AS channel_id, COALESCE(SUM(omnichannel_order_items.qty), 0) AS units_count')
            ->groupBy('omnichannel_orders.channel_id')
            ->pluck('units_count', 'channel_id');

        $channelOpsSummary = Channel::query()
            ->orderBy('id')
            ->get()
            ->map(function (Channel $ch) use ($opsOrderAgg, $opsUnitsAgg): array {
                $row = $opsOrderAgg->get($ch->id);

                return [
                    'code' => $ch->code->value,
                    'label' => $ch->code->label(),
                    'orders_count' => (int) ($row->orders_count ?? 0),
                    'ready_count' => (int) ($row->ready_count ?? 0),
                    'units_count' => (int) ($opsUnitsAgg[$ch->id] ?? 0),
                ];
            })
            ->values()
            ->all();

        $webOverview = $sync->getWebBridgeOverview();

        return Inertia::render('karyawan/dashboard', [
            // Ringkasan pcs per produk 7 hari (tanpa rupiah) → kartu "Penjualan Produk".
            'salesSnapshot' => app(SalesAnalyticsService::class)->snapshot(7),
            'liveMonitor' => app(LiveMonitorService::class)->dashboard($request->user()->canViewFinancialReports()),
            'tiktokAffiliate' => app(\App\Services\TikTokAffiliatePlatformService::class)->dashboardWidget(false),
            'metaSuite' => app(\App\Services\Social\MetaPlatformSuiteService::class)->dashboardWidget(false),
            'opsKpis' => [
                'ready_to_ship' => OmnichannelOrder::query()->where('status_unified', UnifiedOrderStatus::ReadyToShip->value)->count(),
                'new_orders_today' => OmnichannelOrder::query()->where('ordered_at', '>=', $todayWibStart)->count(),
                'tasks_active' => $allMyTasks->whereIn('status', [TaskStatus::Pending, TaskStatus::InProgress, TaskStatus::Revision])->count(),
                'tasks_submitted' => $allMyTasks->where('status', TaskStatus::Submitted)->count(),
                'tasks_completed' => $allMyTasks->where('status', TaskStatus::Completed)->count(),
                'low_stock_count' => $inventory->countLowStockSkus(),
                'total_customers' => CrmCustomer::query()->count(),
            ],
            'channelOpsSummary' => $channelOpsSummary,
            'webOpsOverview' => [
                'source_url' => $webOverview['source_url'],
                'products' => $webOverview['products'],
                'variants' => $webOverview['variants'],
                'web_stock_total' => $webOverview['web_stock_total'],
                'orders_total' => $webOverview['orders_total'],
                'units_sold' => $webOverview['units_sold'],
                'customers_count' => $webOverview['customers_count'],
                'active_members' => $webOverview['active_members'],
                'products_breakdown' => array_map(fn (array $item): array => [
                    'id' => $item['id'],
                    'sku' => $item['sku'],
                    'accurate_code' => $item['accurate_code'],
                    'name' => $item['name'],
                    'web_stock' => $item['web_stock'],
                    'warehouse_stock' => $item['warehouse_stock'],
                ], $webOverview['products_breakdown']),
            ],
            'myTasks' => $myTasks,
            'readyQueue' => $readyQueue,
            'lowStockItems' => $lowStockItems,
            'topUnitMovers' => $topUnitMovers,
        ]);
    }
}
