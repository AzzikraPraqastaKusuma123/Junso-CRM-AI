<?php

namespace App\Http\Controllers;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\OmnichannelOrderItem;
use App\Models\SyncLog;
use App\Models\Warehouse;
use App\Services\CrmSettingsService;
use App\Services\InventoryService;
use App\Services\MarketplaceOrderImportService;
use App\Services\OmnichannelSyncService;
use App\Services\RfmAnalyzerService;
use App\Services\WarehouseService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class OrderController extends Controller
{
    public function index(Request $request, CrmSettingsService $settings, OmnichannelSyncService $sync): Response
    {
        $sync->ensureDefaultChannels();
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

        $stuckCutoff = now()->subDays(3);
        $stuckScope = fn ($q) => $q
            ->where('status_unified', UnifiedOrderStatus::Shipped->value)
            ->whereRaw('COALESCE(shipped_at, ordered_at) <= ?', [$stuckCutoff]);

        $orders = (clone $baseQuery)
            ->with(['channel:id,code,name', 'items'])
            ->when($status === 'stuck_shipped', $stuckScope)
            ->when($status !== 'all' && $status !== 'stuck_shipped', fn ($q) => $q->where('status_unified', $status))
            ->latest('ordered_at')
            ->paginate(20)
            ->withQueryString()
            ->through(function (OmnichannelOrder $order) use ($canViewFinancials, $webBaseUrl, $stuckCutoff): array {
                $shippedRef = $order->shipped_at ?? $order->ordered_at;
                $isStuck = $order->status_unified === UnifiedOrderStatus::Shipped
                    && $shippedRef !== null
                    && $shippedRef->lte($stuckCutoff);

                return [
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'channel_code' => $order->channel?->code->value,
                    'channel_name' => $order->channel?->name,
                    'status_unified' => $order->status_unified->value,
                    'status_label' => $order->status_unified->label(),
                    'status_raw' => $order->status_raw,
                    'is_stuck' => $isStuck,
                    'shipped_days' => $isStuck && $shippedRef !== null ? max(3, (int) $shippedRef->diffInDays(now())) : null,
                    'buyer_name' => $order->buyer_name,
                    'shipping_city' => $order->shipping_city,
                    'items_count' => $order->items->sum('qty'),
                    'items' => $order->items->map(fn (OmnichannelOrderItem $item): array => [
                        'id' => $item->id,
                        'master_sku_id' => $item->master_sku_id,
                        'sku' => $item->sku,
                        'product_name' => $item->product_name,
                        'variant_name' => $item->variant_name,
                        'qty' => $item->qty,
                    ])->values()->all(),
                    'gross_amount' => $canViewFinancials ? $order->gross_amount : null,
                    'discount_amount' => $canViewFinancials ? $order->discount_amount : null,
                    'platform_fee' => $canViewFinancials ? $order->platform_fee : null,
                    'net_payout' => $canViewFinancials ? $order->net_payout : null,
                    'shipping_provider' => $order->shipping_provider,
                    'airwaybill_number' => $order->airwaybill_number,
                    'buyer_phone' => $order->buyer_phone,
                    'event_name' => is_array($order->raw_payload) ? ($order->raw_payload['event_name'] ?? null) : null,
                    'payment_method' => is_array($order->raw_payload) ? ($order->raw_payload['payment_method'] ?? $order->shipping_service) : $order->shipping_service,
                    'notes' => is_array($order->raw_payload) ? ($order->raw_payload['notes'] ?? null) : null,
                    'can_edit' => (is_array($order->raw_payload) ? ($order->raw_payload['source'] ?? '') : '') !== 'stock_checkout'
                        && ($order->channel?->code === ChannelCode::OfflineEvent
                        || in_array(is_array($order->raw_payload) ? ($order->raw_payload['source'] ?? '') : '', ['manual_entry', 'accurate_faktur', 'csv_import'], true)),
                    'web_order_url' => $order->channel?->code === ChannelCode::WebJunso && $webBaseUrl !== ''
                        ? $webBaseUrl.'/admin/orders/'.$order->external_order_id
                        : null,
                    'ordered_at' => $order->ordered_at->toIso8601String(),
                ];
            });

        $stuckShipmentsCount = (clone $baseQuery)->where($stuckScope)->count();

        $statusCounts = (clone $baseQuery)
            ->selectRaw('status_unified, count(*) as total')
            ->groupBy('status_unified')
            ->pluck('total', 'status_unified')
            ->all();

        $paidStatuses = [
            UnifiedOrderStatus::ReadyToShip->value,
            UnifiedOrderStatus::Processing->value,
            UnifiedOrderStatus::Shipped->value,
            UnifiedOrderStatus::Completed->value,
        ];

        $paidPlaceholders = implode(',', array_fill(0, count($paidStatuses), '?'));
        $orderAgg = DB::table('omnichannel_orders')
            ->selectRaw(
                "channel_id,
                 COUNT(*) AS orders_count,
                 SUM(CASE WHEN status_unified IN ({$paidPlaceholders}) THEN 1 ELSE 0 END) AS paid_orders_count,
                 SUM(CASE WHEN status_unified = ? THEN 1 ELSE 0 END) AS ready_count,
                 SUM(CASE WHEN status_unified IN ({$paidPlaceholders}) THEN gross_amount ELSE 0 END) AS gross_amount",
                [...$paidStatuses, UnifiedOrderStatus::ReadyToShip->value, ...$paidStatuses]
            )
            ->groupBy('channel_id')
            ->get()
            ->keyBy('channel_id');

        $unitsAgg = DB::table('omnichannel_order_items')
            ->join('omnichannel_orders', 'omnichannel_orders.id', '=', 'omnichannel_order_items.omnichannel_order_id')
            ->whereIn('omnichannel_orders.status_unified', $paidStatuses)
            ->where('omnichannel_orders.is_sample', false)
            ->selectRaw('omnichannel_orders.channel_id AS channel_id, COALESCE(SUM(omnichannel_order_items.qty), 0) AS units_count')
            ->groupBy('omnichannel_orders.channel_id')
            ->pluck('units_count', 'channel_id');

        $channelSummary = Channel::query()
            ->withCount('listings')
            ->orderBy('id')
            ->get()
            ->map(function (Channel $ch) use ($canViewFinancials, $orderAgg, $unitsAgg): array {
                $row = $orderAgg->get($ch->id);

                return [
                    'id' => $ch->id,
                    'code' => $ch->code->value,
                    'label' => $ch->code->label(),
                    'name' => $ch->name,
                    'mode' => $ch->mode,
                    'listings_count' => $ch->listings_count,
                    'orders_count' => (int) ($row->orders_count ?? 0),
                    'paid_orders_count' => (int) ($row->paid_orders_count ?? 0),
                    'ready_count' => (int) ($row->ready_count ?? 0),
                    'units_count' => (int) ($unitsAgg[$ch->id] ?? 0),
                    'gross_amount' => $canViewFinancials ? (int) ($row->gross_amount ?? 0) : null,
                ];
            })
            ->values()
            ->all();

        $event = Warehouse::query()->where('code', Warehouse::EVENT)->first();
        $eventMap = $event?->qtyMap() ?? [];
        $sellableSkus = $request->user() !== null
            ? MasterSku::query()
                ->with('bundleItems.component')
                ->where('is_active', true)
                ->orderByRaw('CASE WHEN is_sellable = 1 THEN 0 ELSE 1 END')
                ->orderBy('sku')
                ->get(['id', 'sku', 'accurate_code', 'name', 'unit', 'price', 'stock_on_hand', 'is_bundle', 'is_sellable'])
                ->map(fn (MasterSku $s): array => [
                    'id' => $s->id,
                    'sku' => $s->sku,
                    'accurate_code' => $s->accurate_code,
                    'name' => $s->name,
                    'unit' => $s->unit ?: ($s->is_bundle ? 'Paket' : 'PCS'),
                    'price' => $s->price,
                    'stock_on_hand' => $s->stock_on_hand,
                    'event_stock' => $event?->availableFor($s, $eventMap) ?? 0,
                    'is_sellable' => $s->is_sellable,
                ])->all()
            : [];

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
            'channelSummary' => $channelSummary,
            'sellableSkus' => $sellableSkus,
            'stuckShipmentsCount' => $stuckShipmentsCount,
            'statuses' => array_map(fn (UnifiedOrderStatus $s): array => [
                'value' => $s->value,
                'label' => $s->label(),
                'count' => (int) ($statusCounts[$s->value] ?? 0),
            ], UnifiedOrderStatus::cases()),
        ]);
    }

    /**
     * Halaman Packing Slip & Pick List siap cetak (tanpa data rupiah agar aman untuk Karyawan gudang).
     */
    public function packingSlip(Request $request): Response
    {
        $idsRaw = trim((string) $request->query('ids', ''));
        $ids = array_values(array_filter(
            array_map('intval', $idsRaw !== '' ? explode(',', $idsRaw) : []),
            fn (int $id): bool => $id > 0
        ));

        $status = (string) $request->query('status', UnifiedOrderStatus::ReadyToShip->value);

        $orders = OmnichannelOrder::query()
            ->with(['channel:id,code,name', 'items'])
            ->when(
                $ids !== [],
                fn ($q) => $q->whereIn('id', array_slice($ids, 0, 50)),
                fn ($q) => $q->when($status !== 'all', fn ($sub) => $sub->where('status_unified', $status))
            )
            ->orderBy('ordered_at')
            ->limit(50)
            ->get();

        $pickList = [];
        $mappedOrders = $orders->map(function (OmnichannelOrder $order) use (&$pickList): array {
            $items = $order->items->map(function (OmnichannelOrderItem $item) use (&$pickList): array {
                $key = strtoupper(trim($item->sku)) ?: 'TANPA-SKU';
                if (! isset($pickList[$key])) {
                    $pickList[$key] = [
                        'sku' => $item->sku,
                        'product_name' => $item->product_name,
                        'total_qty' => 0,
                    ];
                }
                $pickList[$key]['total_qty'] += $item->qty;

                return [
                    'id' => $item->id,
                    'sku' => $item->sku,
                    'product_name' => $item->product_name,
                    'variant_name' => $item->variant_name,
                    'qty' => $item->qty,
                ];
            })->values()->all();

            return [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'channel_code' => $order->channel?->code->value,
                'channel_name' => $order->channel?->name ?? 'Toko',
                'status_label' => $order->status_unified->label(),
                'buyer_name' => $order->buyer_name,
                'buyer_phone' => $order->buyer_phone,
                'shipping_city' => $order->shipping_city,
                'shipping_provider' => $order->shipping_provider,
                'shipping_service' => $order->shipping_service,
                'airwaybill_number' => $order->airwaybill_number,
                'ordered_at' => $order->ordered_at->timezone('Asia/Jakarta')->format('d M Y, H.i').' WIB',
                'total_qty' => (int) $order->items->sum('qty'),
                'items' => $items,
            ];
        })->values()->all();

        usort($pickList, fn (array $a, array $b): int => $b['total_qty'] <=> $a['total_qty']);

        return Inertia::render('orders/packing-slip', [
            'generatedAt' => now('Asia/Jakarta')->format('d M Y, H.i').' WIB',
            'orders' => $mappedOrders,
            'pickList' => array_values($pickList),
            'filterStatus' => $status,
        ]);
    }

    public function show(
        Request $request,
        OmnichannelOrder $order,
        CrmSettingsService $settings,
        MarketplaceOrderImportService $importer,
    ): Response {
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;
        $order->load(['channel', 'customer', 'items']);
        $webBaseUrl = rtrim((string) $settings->get('junso_web_base_url'), '/');
        $rawPayload = is_array($order->raw_payload) ? $order->raw_payload : [];
        $canEdit = $importer->canEditOrder($order);
        $canExposeItemRates = $canViewFinancials || $canEdit;

        return Inertia::render('orders/show', [
            'order' => [
                'id' => $order->id,
                'external_order_id' => $order->external_order_id,
                'order_number' => $order->order_number,
                'channel_code' => $order->channel?->code->value,
                'channel_name' => $order->channel?->name,
                'can_edit' => $canEdit,
                'event_name' => $rawPayload['event_name'] ?? null,
                'payment_method' => $rawPayload['payment_method'] ?? $order->shipping_service,
                'notes' => $rawPayload['notes'] ?? null,
                'web_order_url' => $order->channel?->code === ChannelCode::WebJunso && $webBaseUrl !== ''
                    ? $webBaseUrl.'/admin/orders/'.$order->external_order_id
                    : null,
                'status_unified' => $order->status_unified->value,
                'status_label' => $order->status_unified->label(),
                'status_raw' => $order->status_raw,
                'subtotal' => $canViewFinancials ? $order->subtotal : null,
                'discount_amount' => $canExposeItemRates ? $order->discount_amount : null,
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
                'tiktok_buyer_user_id' => $order->channel?->code === ChannelCode::TikTok
                    ? (trim((string) ($rawPayload['buyer_uid'] ?? $rawPayload['buyer_user_id'] ?? $rawPayload['user_id'] ?? '')) ?: null)
                    : null,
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
                    'master_sku_id' => $item->master_sku_id,
                    'sku' => $item->sku,
                    'product_name' => $item->product_name,
                    'variant_name' => $item->variant_name,
                    'qty' => $item->qty,
                    'unit_price' => $canExposeItemRates ? $item->unit_price : null,
                    'item_discount' => $canExposeItemRates
                        ? max(0, ((int) $item->unit_price * (int) $item->qty) - (int) $item->line_total)
                        : null,
                    'line_total' => $canViewFinancials ? $item->line_total : null,
                ])->values()->all(),
                'raw_payload' => $canViewFinancials ? $order->raw_payload : null,
            ],
            'sellableSkus' => $canEdit
                ? MasterSku::query()
                    ->where('is_active', true)
                    ->orderByRaw('CASE WHEN is_sellable = 1 THEN 0 ELSE 1 END')
                    ->orderBy('sku')
                    ->get(['id', 'sku', 'accurate_code', 'name', 'price', 'stock_on_hand'])
                    ->map(fn (MasterSku $s): array => [
                        'id' => $s->id,
                        'sku' => $s->sku,
                        'accurate_code' => $s->accurate_code,
                        'name' => $s->name,
                        'price' => $s->price,
                        'stock_on_hand' => $s->stock_on_hand,
                    ])->all()
                : [],
        ]);
    }

    public function ship(OmnichannelOrder $order, OmnichannelSyncService $sync): RedirectResponse
    {
        $res = $sync->shipOrder($order);

        return back()->with($res['ok'] ? 'success' : 'error', $res['message']);
    }

    /** Proses kirim dan buat resi massal untuk beberapa pesanan siap kemas sekaligus. */
    public function bulkShip(Request $request, OmnichannelSyncService $sync): RedirectResponse
    {
        $validated = $request->validate([
            'order_ids' => ['required', 'array', 'min:1', 'max:50'],
            'order_ids.*' => ['integer', 'distinct', 'exists:omnichannel_orders,id'],
        ], [
            'order_ids.required' => 'Pilih minimal 1 pesanan terlebih dahulu.',
        ]);

        $orders = OmnichannelOrder::query()
            ->with('channel')
            ->whereIn('id', $validated['order_ids'])
            ->get();

        $shipped = 0;
        $skipped = 0;
        $errors = [];

        foreach ($orders as $order) {
            if (! in_array($order->status_unified, [UnifiedOrderStatus::ReadyToShip, UnifiedOrderStatus::Processing], true)) {
                $skipped++;

                continue;
            }
            $res = $sync->shipOrder($order);
            if ($res['ok']) {
                $shipped++;
            } else {
                $errors[] = "{$order->order_number}: {$res['message']}";
            }
        }

        if ($shipped === 0 && $errors !== []) {
            return back()->with('error', 'Proses kirim massal gagal: '.implode(' | ', array_slice($errors, 0, 3)));
        }

        $parts = ["{$shipped} pesanan berhasil diproses kirim"];
        if ($skipped > 0) {
            $parts[] = "{$skipped} dilewati (bukan status Siap Dikemas)";
        }
        if ($errors !== []) {
            $parts[] = count($errors).' gagal ('.implode('; ', array_slice($errors, 0, 2)).')';
        }

        return back()->with($shipped > 0 ? 'success' : 'error', implode(', ', $parts).'.');
    }

    public function syncAll(OmnichannelSyncService $sync): RedirectResponse
    {
        $sync->ensureDefaultChannels();
        $totalOrders = 0;
        $errors = [];

        foreach (Channel::query()->where('is_active', true)->get() as $channel) {
            if (! $channel->code->isOnlineApi()) {
                continue;
            }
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

    public function storeManual(
        Request $request,
        MarketplaceOrderImportService $importer,
        OmnichannelSyncService $sync,
    ): RedirectResponse {
        $validated = $request->validate([
            'channel_id' => ['required', 'integer', 'exists:channels,id'],
            'master_sku_id' => ['required_without:items', 'nullable', 'integer', 'exists:master_skus,id'],
            'qty' => ['required_without:items', 'nullable', 'integer', 'min:1', 'max:999'],
            'unit_price' => ['nullable', 'integer', 'min:0'],
            'items' => ['nullable', 'array', 'min:1', 'max:30'],
            'items.*.master_sku_id' => ['required_with:items', 'integer', 'exists:master_skus,id'],
            'items.*.qty' => ['required_with:items', 'integer', 'min:1', 'max:999'],
            'items.*.unit_price' => ['nullable', 'integer', 'min:0'],
            'items.*.discount_amount' => ['nullable', 'integer', 'min:0'],
            'discount_amount' => ['nullable', 'integer', 'min:0'],
            'platform_fee' => ['nullable', 'integer', 'min:0'],
            'order_number' => ['nullable', 'string', 'max:80'],
            'ordered_at' => ['nullable', 'date'],
            'status' => ['required', Rule::enum(UnifiedOrderStatus::class)],
            'buyer_name' => ['required', 'string', 'max:120'],
            'buyer_phone' => ['nullable', 'string', 'max:40'],
            'shipping_city' => ['nullable', 'string', 'max:100'],
            'shipping_provider' => ['nullable', 'string', 'max:80'],
            'airwaybill_number' => ['nullable', 'string', 'max:80'],
            'event_name' => ['nullable', 'string', 'max:120'],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'notes' => ['nullable', 'string', 'max:400'],
        ]);

        /** @var Channel $channel */
        $channel = Channel::query()->findOrFail((int) $validated['channel_id']);

        // Pesanan kanal Event yang punya nama acara memotong Gudang Event.
        $isEventSale = $channel->code === ChannelCode::OfflineEvent
            && trim((string) ($validated['event_name'] ?? '')) !== ''
            && $validated['status'] !== UnifiedOrderStatus::Cancelled->value;
        if ($isEventSale) {
            $items = $validated['items'] ?? [[
                'master_sku_id' => (int) $validated['master_sku_id'],
                'qty' => (int) ($validated['qty'] ?? 1),
            ]];
            $shortage = $this->eventShortage($items);
            if ($shortage !== null) {
                return back()->withErrors(['items' => $shortage]);
            }
        }

        $order = $importer->createManualOrder($channel, $validated, $sync);

        return back()->with('success', "Pesanan {$channel->code->label()} ({$order->order_number}) berhasil dicatat dan stok gudang otomatis disesuaikan.");
    }

    /**
     * Input penjualan Event / Acara Offline oleh karyawan jaga booth.
     * Kanal selalu Event, status langsung selesai, stok langsung terpotong.
     */
    public function storeEvent(
        Request $request,
        MarketplaceOrderImportService $importer,
        OmnichannelSyncService $sync,
    ): RedirectResponse {
        $today = now('Asia/Jakarta')->toDateString();
        $validated = $request->validate([
            'event_name' => ['required', 'string', 'max:120'],
            'sale_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today, 'after_or_equal:'.now('Asia/Jakarta')->subDays(90)->toDateString()],
            'items' => ['required', 'array', 'min:1', 'max:30'],
            'items.*.master_sku_id' => ['required', 'integer', 'distinct', Rule::exists('master_skus', 'id')->where('is_active', true)],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:999'],
            'items.*.unit' => ['nullable', 'string', 'max:24'],
            'items.*.unit_size' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'items.*.unit_price' => ['required', 'integer', 'min:0'],
            'items.*.discount_amount' => ['nullable', 'integer', 'min:0'],
            'discount_amount' => ['nullable', 'integer', 'min:0'],
            'payment_method' => ['required', 'string', 'max:40'],
            'buyer_name' => ['nullable', 'string', 'max:120'],
            'buyer_phone' => ['nullable', 'string', 'max:40'],
            'shipping_city' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:400'],
        ], [
            'items.required' => 'Pilih minimal satu produk yang terjual.',
            'items.*.master_sku_id.distinct' => 'Produk yang sama dipilih dua kali. Gabungkan jumlahnya di satu baris.',
            'event_name.required' => 'Isi nama acara atau booth.',
            'sale_date.required' => 'Isi tanggal acara.',
            'sale_date.date_format' => 'Tanggal acara tidak valid.',
            'sale_date.before_or_equal' => 'Tanggal acara tidak boleh setelah hari ini.',
            'sale_date.after_or_equal' => 'Tanggal acara paling lama 90 hari ke belakang.',
            'items.*.unit_size.min' => 'Isi per satuan minimal 1.',
            'payment_method.required' => 'Pilih metode bayar.',
        ]);

        $channel = Channel::query()->where('code', ChannelCode::OfflineEvent->value)->first();

        if ($channel === null) {
            return back()->with('error', 'Kanal Event / Acara Offline belum ada. Minta Owner menambahkannya di Pengaturan kanal.');
        }

        [$validated['items'], $unitNotes] = $this->eventUnits($validated['items']);

        // Penjualan event memotong Gudang Event. Tolak kalau stoknya kurang,
        // supaya angka gudang tetap sama dengan barang yang benar-benar ada.
        $shortage = $this->eventShortage($validated['items']);
        if ($shortage !== null) {
            return back()->withErrors(['items' => $shortage]);
        }

        $buyer = trim((string) ($validated['buyer_name'] ?? ''));
        $staff = $request->user()?->name;
        $notes = trim(implode(' · ', array_filter([trim((string) ($validated['notes'] ?? '')), $unitNotes])));

        $order = $importer->createManualOrder($channel, [
            ...$validated,
            'channel_id' => $channel->id,
            'status' => UnifiedOrderStatus::Completed->value,
            'ordered_at' => $validated['sale_date'],
            'buyer_name' => $buyer !== '' ? $buyer : 'Pembeli booth',
            'notes' => trim($notes.($staff ? ($notes !== '' ? ' · ' : '').'Dicatat oleh '.$staff : '')),
        ], $sync);

        return back()->with('success', "Penjualan event {$order->order_number} tersimpan. Stok gudang sudah terpotong.");
    }

    /**
     * Ubah jumlah per satuan jual, misalnya 2 DUS isi 24, menjadi jumlah satuan dasar produk.
     * Harga per satuan jual dibagi rata. Sisa pembulatan menjadi potongan supaya total tetap sama persis.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{0: list<array<string, mixed>>, 1: string}
     */
    private function eventUnits(array $items): array
    {
        $skus = MasterSku::query()->whereIn('id', array_column($items, 'master_sku_id'))->get(['id', 'name', 'unit', 'is_bundle'])->keyBy('id');
        $notes = [];
        $out = [];

        foreach ($items as $item) {
            $sku = $skus->get((int) $item['master_sku_id']);
            $base = strtoupper(trim((string) ($sku?->unit ?: ($sku?->is_bundle ? 'Paket' : 'PCS'))));
            $unit = strtoupper(trim((string) ($item['unit'] ?? ''))) ?: $base;
            $size = $unit === $base ? 1 : max(1, (int) ($item['unit_size'] ?? 1));
            $qty = (int) $item['qty'];
            $price = (int) $item['unit_price'];
            $discount = (int) ($item['discount_amount'] ?? 0);

            if ($size > 1) {
                $basePrice = (int) ceil($price / $size);
                $discount += $basePrice * $qty * $size - $price * $qty;
                $notes[] = "{$sku?->name} {$qty} {$unit} isi {$size} {$base}";
                $price = $basePrice;
                $qty *= $size;
            } elseif ($unit !== $base) {
                $notes[] = "{$sku?->name} {$qty} {$unit}";
            }

            $out[] = [...$item, 'qty' => $qty, 'unit_price' => $price, 'discount_amount' => $discount];
        }

        return [$out, $notes === [] ? '' : 'Satuan: '.implode(', ', $notes)];
    }

    /**
     * @param  list<array{master_sku_id: int, qty: int}>  $items
     */
    private function eventShortage(array $items): ?string
    {
        $event = Warehouse::query()->where('code', Warehouse::EVENT)->first();
        if ($event === null) {
            return null;
        }

        $short = app(WarehouseService::class)->shortage($event, $items, excludeEventReserved: true);

        return $short === null ? null : $short.' Stok yang sedang dipakai acara tidak dihitung. Pindahkan stok dari Toko Online dulu di menu Gudang.';
    }

    public function update(
        Request $request,
        OmnichannelOrder $order,
        MarketplaceOrderImportService $importer,
        InventoryService $inventory,
        RfmAnalyzerService $rfm,
    ): RedirectResponse {
        $validated = $request->validate([
            'status' => ['required', Rule::enum(UnifiedOrderStatus::class)],
            'buyer_name' => ['required', 'string', 'max:120'],
            'buyer_phone' => ['nullable', 'string', 'max:40'],
            'shipping_city' => ['nullable', 'string', 'max:100'],
            'shipping_provider' => ['nullable', 'string', 'max:80'],
            'airwaybill_number' => ['nullable', 'string', 'max:80'],
            'ordered_at' => ['nullable', 'date'],
            'discount_amount' => ['nullable', 'integer', 'min:0'],
            'event_name' => ['nullable', 'string', 'max:120'],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'notes' => ['nullable', 'string', 'max:400'],
            'items' => ['nullable', 'array', 'min:1', 'max:30'],
            'items.*.master_sku_id' => ['required_with:items', 'integer', 'exists:master_skus,id'],
            'items.*.qty' => ['required_with:items', 'integer', 'min:1', 'max:999'],
            'items.*.unit_price' => ['nullable', 'integer', 'min:0'],
            'items.*.discount_amount' => ['nullable', 'integer', 'min:0'],
        ]);

        $updated = $importer->updateManualOrder($order, $validated, $inventory, $rfm);

        return back()->with('success', "Data pesanan / acara ({$updated->order_number}) berhasil diperbarui.");
    }

    public function importCsv(
        Request $request,
        MarketplaceOrderImportService $importer,
        OmnichannelSyncService $sync,
    ): RedirectResponse {
        $validated = $request->validate([
            'channel_id' => ['required', 'integer', 'exists:channels,id'],
            'csv_file' => ['required', 'file', 'mimes:xlsx,csv,txt', 'max:5120'],
        ], [
            'csv_file.required' => 'Pilih file Excel atau CSV ekspor pesanan terlebih dahulu.',
            'csv_file.mimes' => 'File harus berformat Excel .xlsx atau .csv.',
        ]);

        /** @var Channel $channel */
        $channel = Channel::query()->findOrFail((int) $validated['channel_id']);
        $res = $importer->importCsv($channel, $request->file('csv_file'), $sync);

        return back()->with('success', $res['summary_message'] ?? "Impor CSV {$channel->code->label()} selesai: {$res['imported']} pesanan ({$res['items']} item produk) masuk.");
    }

    public function exportOrderTemplate(MarketplaceOrderImportService $importer): BinaryFileResponse
    {
        return $importer->exportOrderTemplate();
    }

    public function linkChannelSkus(Channel $channel, MarketplaceOrderImportService $importer): RedirectResponse
    {
        $count = $importer->linkAllSellableSkus($channel);

        return back()->with('success', "{$count} produk jual berhasil ditautkan ke {$channel->code->label()}.");
    }
}
