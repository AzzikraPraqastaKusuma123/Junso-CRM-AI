<?php

namespace App\Http\Controllers;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\OmnichannelOrder;
use App\Models\OmnichannelOrderItem;
use App\Models\SyncLog;
use App\Services\CrmSettingsService;
use App\Services\OmnichannelSyncService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class OrderController extends Controller
{
    public function index(Request $request, CrmSettingsService $settings): Response
    {
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;
        $channelCode = (string) $request->query('channel', 'all');
        $status = (string) $request->query('status', 'all');
        $search = trim((string) $request->query('search', ''));
        $webBaseUrl = rtrim((string) $settings->get('junso_web_base_url'), '/');

        $baseQuery = OmnichannelOrder::query()
            ->when($channelCode !== 'all', function ($q) use ($channelCode): void {
                $q->whereHas('channel', fn ($ch) => $ch->where('code', $channelCode));
            })
            ->when($search !== '', function ($q) use ($search): void {
                $q->where(function ($sub) use ($search): void {
                    $sub->where('order_number', 'like', "%{$search}%")
                        ->orWhere('buyer_name', 'like', "%{$search}%")
                        ->orWhere('airwaybill_number', 'like', "%{$search}%");
                });
            });

        $orders = (clone $baseQuery)
            ->with(['channel:id,code,name', 'items'])
            ->when($status !== 'all', fn ($q) => $q->where('status_unified', $status))
            ->latest('ordered_at')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (OmnichannelOrder $order): array => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'channel_code' => $order->channel?->code->value,
                'channel_name' => $order->channel?->name,
                'status_unified' => $order->status_unified->value,
                'status_label' => $order->status_unified->label(),
                'status_raw' => $order->status_raw,
                'buyer_name' => $order->buyer_name,
                'shipping_city' => $order->shipping_city,
                'items_count' => $order->items->sum('qty'),
                'gross_amount' => $canViewFinancials ? $order->gross_amount : null,
                'platform_fee' => $canViewFinancials ? $order->platform_fee : null,
                'net_payout' => $canViewFinancials ? $order->net_payout : null,
                'airwaybill_number' => $order->airwaybill_number,
                'web_order_url' => $order->channel?->code === ChannelCode::WebJunso && $webBaseUrl !== ''
                    ? $webBaseUrl.'/admin/orders/'.$order->external_order_id
                    : null,
                'ordered_at' => $order->ordered_at->toIso8601String(),
            ]);

        $statusCounts = (clone $baseQuery)
            ->selectRaw('status_unified, count(*) as total')
            ->groupBy('status_unified')
            ->pluck('total', 'status_unified')
            ->all();

        return Inertia::render('orders/index', [
            'orders' => $orders,
            'filters' => [
                'channel' => $channelCode,
                'status' => $status,
                'search' => $search,
            ],
            'channels' => array_map(fn (ChannelCode $c): array => [
                'value' => $c->value,
                'label' => $c->label(),
            ], ChannelCode::cases()),
            'statuses' => array_map(fn (UnifiedOrderStatus $s): array => [
                'value' => $s->value,
                'label' => $s->label(),
                'count' => (int) ($statusCounts[$s->value] ?? 0),
            ], UnifiedOrderStatus::cases()),
        ]);
    }

    public function show(Request $request, OmnichannelOrder $order, CrmSettingsService $settings): Response
    {
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;
        $order->load(['channel', 'customer', 'items']);
        $webBaseUrl = rtrim((string) $settings->get('junso_web_base_url'), '/');

        return Inertia::render('orders/show', [
            'order' => [
                'id' => $order->id,
                'external_order_id' => $order->external_order_id,
                'order_number' => $order->order_number,
                'channel_code' => $order->channel?->code->value,
                'channel_name' => $order->channel?->name,
                'web_order_url' => $order->channel?->code === ChannelCode::WebJunso && $webBaseUrl !== ''
                    ? $webBaseUrl.'/admin/orders/'.$order->external_order_id
                    : null,
                'status_unified' => $order->status_unified->value,
                'status_label' => $order->status_unified->label(),
                'status_raw' => $order->status_raw,
                'subtotal' => $canViewFinancials ? $order->subtotal : null,
                'discount_amount' => $canViewFinancials ? $order->discount_amount : null,
                'platform_fee' => $canViewFinancials ? $order->platform_fee : null,
                'shipping_cost' => $canViewFinancials ? $order->shipping_cost : null,
                'gross_amount' => $canViewFinancials ? $order->gross_amount : null,
                'net_payout' => $canViewFinancials ? $order->net_payout : null,
                'voucher_code' => $order->voucher_code,
                'shipping_provider' => $order->shipping_provider,
                'shipping_service' => $order->shipping_service,
                'airwaybill_number' => $order->airwaybill_number,
                'buyer_name' => $order->buyer_name,
                'buyer_phone' => $order->buyer_phone,
                'shipping_city' => $order->shipping_city,
                'ordered_at' => $order->ordered_at->toIso8601String(),
                'shipped_at' => $order->shipped_at?->toIso8601String(),
                'completed_at' => $order->completed_at?->toIso8601String(),
                'cancelled_at' => $order->cancelled_at?->toIso8601String(),
                'customer' => $order->customer === null ? null : [
                    'id' => $order->customer->id,
                    'name' => $order->customer->name,
                    'rfm_segment' => $order->customer->rfm_segment->label(),
                ],
                'items' => $order->items->map(fn (OmnichannelOrderItem $item): array => [
                    'id' => $item->id,
                    'sku' => $item->sku,
                    'product_name' => $item->product_name,
                    'variant_name' => $item->variant_name,
                    'qty' => $item->qty,
                    'unit_price' => $canViewFinancials ? $item->unit_price : null,
                    'line_total' => $canViewFinancials ? $item->line_total : null,
                ])->values()->all(),
                'raw_payload' => $canViewFinancials ? $order->raw_payload : null,
            ],
        ]);
    }

    public function ship(OmnichannelOrder $order, OmnichannelSyncService $sync): RedirectResponse
    {
        $res = $sync->shipOrder($order);

        return back()->with($res['ok'] ? 'success' : 'error', $res['message']);
    }

    public function syncAll(OmnichannelSyncService $sync): RedirectResponse
    {
        $sync->ensureDefaultChannels();
        $totalOrders = 0;
        $errors = [];

        foreach (Channel::query()->where('is_active', true)->get() as $channel) {
            try {
                if ($channel->code === ChannelCode::WebJunso) {
                    $sync->syncProducts($channel);
                    $sync->syncCustomersFromWeb($channel);
                }
                $res = $sync->syncOrders($channel);
                $totalOrders += $res['synced'];
            } catch (Throwable $e) {
                $errors[] = "{$channel->name}: {$e->getMessage()}";
                SyncLog::query()->create([
                    'channel_id' => $channel->id,
                    'direction' => 'inbound',
                    'topic' => 'orders.sync_all',
                    'external_id' => null,
                    'status' => 'failed',
                    'message' => $e->getMessage(),
                    'payload' => ['channel' => $channel->code->value],
                    'created_at' => now(),
                ]);
            }
        }

        if ($errors !== []) {
            return back()->with('error', "Sinkron selesai ({$totalOrders} pesanan), kendala: ".implode(' | ', $errors));
        }

        return back()->with('success', "Berhasil sinkron {$totalOrders} pesanan dari seluruh kanal aktif.");
    }
}
