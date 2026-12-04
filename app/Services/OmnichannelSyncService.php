<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\CrmCustomer;
use App\Models\InventoryMovement;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\OmnichannelOrderItem;
use App\Models\SyncLog;
use App\Services\Channels\ChannelRegistry;
use App\Services\Channels\WebsiteJunsoAdapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Orkestrator sinkronisasi produk, pesanan, pelanggan (Skin Club), dan pengiriman
 * lintas Website junso.id, Shopee, dan TikTok Shop ke skema terpadu Hub CRM.
 */
class OmnichannelSyncService
{
    public function __construct(
        private readonly ChannelRegistry $registry,
        private readonly InventoryService $inventory,
        private readonly RfmAnalyzerService $rfm,
        private readonly WebsiteJunsoAdapter $webAdapter,
    ) {}

    public function ensureDefaultChannels(): void
    {
        $defaults = [
            [
                'code' => ChannelCode::WebJunso->value,
                'name' => 'Website junso.id',
                'shop_name' => 'Junso Official Store',
                'mode' => 'live',
                'is_active' => true,
            ],
            [
                'code' => ChannelCode::Shopee->value,
                'name' => 'Shopee',
                'shop_name' => 'Junso Official Shopee',
                'mode' => 'sandbox',
                'is_active' => true,
            ],
            [
                'code' => ChannelCode::TikTok->value,
                'name' => 'TikTok Shop',
                'shop_name' => 'Junso TikTok Shop',
                'mode' => 'sandbox',
                'is_active' => true,
            ],
        ];

        foreach ($defaults as $row) {
            Channel::query()->firstOrCreate(
                ['code' => $row['code']],
                $row
            );
        }
    }

    /**
     * @return array{ok: bool, mode: string, message: string, details?: array<string, mixed>}
     */
    public function testConnection(Channel $channel): array
    {
        $result = $this->registry->resolve($channel->code)->testConnection($channel);

        SyncLog::query()->create([
            'channel_id' => $channel->id,
            'direction' => 'outbound',
            'topic' => 'channel.test',
            'external_id' => $channel->code->value,
            'status' => $result['ok'] ? 'success' : 'failed',
            'message' => $result['message'],
            'payload' => $result['details'] ?? null,
            'created_at' => now(),
        ]);

        return $result;
    }

    /**
     * @return array{synced: int, created_skus: int}
     */
    public function syncProducts(Channel $channel): array
    {
        $items = $this->registry->resolve($channel->code)->fetchProducts($channel);
        $synced = 0;
        $createdSkus = 0;

        foreach ($items as $item) {
            $skuCode = trim((string) ($item['external_sku'] ?? ''));
            if ($skuCode === '') {
                $skuCode = strtoupper($channel->code->value).'-'.$item['external_product_id'].($item['external_variant_id'] !== '' ? '-'.$item['external_variant_id'] : '');
            }

            DB::transaction(function () use ($channel, $item, $skuCode, &$synced, &$createdSkus): void {
                $sku = MasterSku::query()->where('sku', $skuCode)->first();
                $isNew = $sku === null;

                if ($isNew) {
                    $sku = MasterSku::query()->create([
                        'sku' => $skuCode,
                        'name' => $item['name'],
                        'product_name' => $item['product_name'],
                        'variant_name' => $item['variant_name'],
                        'category_name' => $item['category_name'],
                        'image_url' => $item['image_url'],
                        'price' => $item['price'],
                        'weight_grams' => $item['weight_grams'],
                        'stock_on_hand' => $item['stock'],
                        'safety_buffer' => 2,
                        'is_bundle' => false,
                        'is_active' => $item['is_active'],
                        'junso_variant_id' => $item['junso_variant_id'],
                    ]);

                    InventoryMovement::query()->create([
                        'master_sku_id' => $sku->id,
                        'delta' => $item['stock'],
                        'stock_after' => $item['stock'],
                        'source' => 'initial_sync_'.$channel->code->value,
                        'reference_id' => $skuCode,
                        'note' => 'Inisialisasi stok awal dari '.$channel->name,
                        'created_at' => now(),
                    ]);

                    $createdSkus++;
                } else {
                    $updatePayload = [
                        'name' => $item['name'] ?: $sku->name,
                        'product_name' => $item['product_name'] ?: $sku->product_name,
                        'variant_name' => $item['variant_name'] ?? $sku->variant_name,
                        'category_name' => $item['category_name'] ?? $sku->category_name,
                        'image_url' => $item['image_url'] ?? $sku->image_url,
                        'price' => $item['price'] > 0 ? $item['price'] : $sku->price,
                        'weight_grams' => $item['weight_grams'] > 0 ? $item['weight_grams'] : $sku->weight_grams,
                        'is_active' => (bool) ($item['is_active'] ?? $sku->is_active),
                        'junso_variant_id' => $item['junso_variant_id'] ?? $sku->junso_variant_id,
                    ];

                    // Jika sumber adalah Website junso.id dan stok gudang belum pernah diimpor Accurate/opname/manual,
                    // sejajarkan stok fisik Hub agar akurat dengan database produk website.
                    $hasWarehouseBaseline = InventoryMovement::query()
                        ->where('master_sku_id', $sku->id)
                        ->whereIn('source', ['accurate_import', 'accurate_sync', 'manual', 'opname'])
                        ->exists();

                    if ($channel->code === ChannelCode::WebJunso && ! $sku->is_bundle && ! $hasWarehouseBaseline && $sku->stock_on_hand !== $item['stock']) {
                        $delta = $item['stock'] - $sku->stock_on_hand;
                        $updatePayload['stock_on_hand'] = $item['stock'];

                        InventoryMovement::query()->create([
                            'master_sku_id' => $sku->id,
                            'delta' => $delta,
                            'stock_after' => $item['stock'],
                            'source' => 'reconcile_'.$channel->code->value,
                            'reference_id' => $skuCode,
                            'note' => 'Penyelarasan stok dengan '.$channel->name,
                            'created_at' => now(),
                        ]);
                    }

                    $sku->update($updatePayload);
                }

                ChannelListing::query()->updateOrCreate(
                    [
                        'channel_id' => $channel->id,
                        'external_product_id' => (string) $item['external_product_id'],
                        'external_variant_id' => (string) ($item['external_variant_id'] ?? ''),
                    ],
                    [
                        'master_sku_id' => $sku->id,
                        'external_sku' => $skuCode,
                        'external_name' => $item['name'],
                        'channel_price' => $item['price'],
                        'last_synced_stock' => $item['stock'],
                        'last_synced_at' => now(),
                    ]
                );

                $synced++;
            });
        }

        $channel->update(['last_synced_at' => now()]);
        if ($channel->code === ChannelCode::WebJunso) {
            $this->webAdapter->fetchAndCacheHealth($channel);
        }

        SyncLog::query()->create([
            'channel_id' => $channel->id,
            'direction' => 'inbound',
            'topic' => 'products.sync',
            'external_id' => null,
            'status' => 'success',
            'message' => "Sinkron {$synced} listing produk ({$createdSkus} SKU baru) dari {$channel->name}.",
            'payload' => ['synced' => $synced, 'created_skus' => $createdSkus],
            'created_at' => now(),
        ]);

        return ['synced' => $synced, 'created_skus' => $createdSkus];
    }

    /**
     * Dorong stok seluruh Master SKU yang terhubung pada kanal tertentu.
     *
     * @return array{pushed: int, failed: int}
     */
    public function pushAllStockToChannel(Channel $channel): array
    {
        $summary = ['pushed' => 0, 'failed' => 0];

        $skus = MasterSku::query()
            ->with('bundleItems.component')
            ->where('is_active', true)
            ->whereHas('listings', fn ($q) => $q->where('channel_id', $channel->id)->where('sync_stock', true))
            ->get();

        foreach ($skus as $sku) {
            $res = $this->inventory->pushSkuToChannels($sku, onlyChannel: $channel);
            $summary['pushed'] += $res['pushed'];
            $summary['failed'] += $res['failed'];
        }

        return $summary;
    }

    /**
     * @return array{synced: int}
     */
    public function syncOrders(Channel $channel, ?Carbon $since = null): array
    {
        $rows = $this->registry->resolve($channel->code)->fetchOrders($channel, $since);
        $count = 0;

        foreach ($rows as $row) {
            // Order historis dari web_junso sebelum webhook/sinkronisasi sudah mengurangi stok di DB website,
            // sehingga hanya order terbaru (atau via webhook real-time) yang memicu pemotongan stok Hub.
            $orderedAt = Carbon::parse((string) ($row['ordered_at'] ?? now()->toIso8601String()));
            $isHistoricalWebPull = $channel->code === ChannelCode::WebJunso
                && $since === null
                && $orderedAt->lt($channel->created_at ?? now());

            $this->upsertNormalizedOrder($channel, $row, affectStock: ! $isHistoricalWebPull);
            $count++;
        }

        $channel->update(['last_synced_at' => now()]);
        if ($channel->code === ChannelCode::WebJunso) {
            $this->webAdapter->fetchAndCacheHealth($channel);
        }

        SyncLog::query()->create([
            'channel_id' => $channel->id,
            'direction' => 'inbound',
            'topic' => 'orders.sync',
            'external_id' => null,
            'status' => 'success',
            'message' => "Menarik dan menyinkronkan {$count} pesanan dari {$channel->name}.",
            'payload' => ['synced' => $count, 'since' => $since?->toIso8601String()],
            'created_at' => now(),
        ]);

        return ['synced' => $count];
    }

    /**
     * @return array{synced: int}
     */
    public function syncCustomersFromWeb(Channel $webChannel, ?Carbon $since = null): array
    {
        if ($webChannel->code !== ChannelCode::WebJunso) {
            return ['synced' => 0];
        }

        $rows = $this->webAdapter->fetchCustomers($since);
        $count = 0;

        foreach ($rows as $row) {
            $phone = CrmCustomer::normalizePhone($row['phone'] ?? null);
            $junsoUserId = isset($row['id']) ? (int) $row['id'] : null;
            $email = isset($row['email']) && is_string($row['email']) ? strtolower(trim($row['email'])) : null;

            $customer = $this->findCustomer($junsoUserId, $phone, $email);
            $safePhone = $this->resolveUniquePhone($phone ?? $customer?->phone_normalized, $customer?->id);
            $membership = is_array($row['membership'] ?? null) ? $row['membership'] : null;

            $attributes = [
                'junso_user_id' => $junsoUserId,
                'name' => (string) ($row['name'] ?? 'Pelanggan'),
                'phone_normalized' => $safePhone,
                'email' => $email ?? $customer?->email,
                'city' => $row['city'] ?? $customer?->city,
                'province' => $row['province'] ?? $customer?->province,
                'points_balance' => (int) ($row['points_balance'] ?? $customer?->points_balance ?? 0),
            ];

            if ($membership !== null) {
                $attributes['member_no'] = $membership['member_no'] ?? $customer?->member_no;
                $attributes['membership_status'] = $membership['status'] ?? $customer?->membership_status;
                $attributes['skin_type'] = $membership['skin_type'] ?? $customer?->skin_type;
                $attributes['goals'] = $membership['goals'] ?? $customer?->goals;
                $attributes['interest'] = $membership['interest'] ?? $customer?->interest;
            }

            if ($customer === null) {
                $customer = CrmCustomer::query()->create($attributes);
            } else {
                $customer->update($attributes);
            }

            $this->rfm->recalculate($customer);
            $count++;
        }

        $webChannel->update(['last_synced_at' => now()]);

        SyncLog::query()->create([
            'channel_id' => $webChannel->id,
            'direction' => 'inbound',
            'topic' => 'customers.sync',
            'external_id' => null,
            'status' => 'success',
            'message' => "Sinkronisasi {$count} profil pelanggan & Skin Club dari junso.id.",
            'payload' => ['synced' => $count],
            'created_at' => now(),
        ]);

        return ['synced' => $count];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function upsertNormalizedOrder(Channel $channel, array $row, bool $affectStock = true): OmnichannelOrder
    {
        /** @var array{order: OmnichannelOrder, customer: CrmCustomer} $result */
        $result = DB::transaction(function () use ($channel, $row): array {
            $phone = CrmCustomer::normalizePhone($row['buyer_phone'] ?? null);
            $email = isset($row['buyer_email']) && is_string($row['buyer_email'])
                ? strtolower(trim($row['buyer_email']))
                : null;
            $junsoUserId = isset($row['junso_user_id']) ? (int) $row['junso_user_id'] : null;

            $customer = $this->findCustomer($junsoUserId, $phone, $email);
            $safePhone = $this->resolveUniquePhone($phone ?? $customer?->phone_normalized, $customer?->id);

            $customerPayload = [
                'name' => (string) ($row['buyer_name'] ?? $customer?->name ?? 'Pelanggan'),
                'junso_user_id' => $junsoUserId ?? $customer?->junso_user_id,
                'phone_normalized' => $safePhone,
                'email' => $email ?? $customer?->email,
                'city' => $row['shipping_city'] ?? $customer?->city,
            ];

            if ($customer === null) {
                $customer = CrmCustomer::query()->create($customerPayload);
            } else {
                $customer->update(array_filter($customerPayload, static fn ($v) => $v !== null && $v !== ''));
            }

            /** @var UnifiedOrderStatus $statusUnified */
            $statusUnified = $row['status_unified'] instanceof UnifiedOrderStatus
                ? $row['status_unified']
                : UnifiedOrderStatus::from((string) $row['status_unified']);

            $order = OmnichannelOrder::query()->updateOrCreate(
                [
                    'channel_id' => $channel->id,
                    'external_order_id' => (string) $row['external_order_id'],
                ],
                [
                    'crm_customer_id' => $customer->id,
                    'order_number' => (string) $row['order_number'],
                    'status_unified' => $statusUnified,
                    'status_raw' => (string) ($row['status_raw'] ?? $statusUnified->value),
                    'subtotal' => (int) ($row['subtotal'] ?? 0),
                    'discount_amount' => (int) ($row['discount_amount'] ?? 0),
                    'platform_fee' => (int) ($row['platform_fee'] ?? 0),
                    'shipping_cost' => (int) ($row['shipping_cost'] ?? 0),
                    'gross_amount' => (int) ($row['gross_amount'] ?? 0),
                    'net_payout' => (int) ($row['net_payout'] ?? 0),
                    'voucher_code' => $row['voucher_code'] ?? null,
                    'shipping_provider' => $row['shipping_provider'] ?? null,
                    'shipping_service' => $row['shipping_service'] ?? null,
                    'airwaybill_number' => $row['airwaybill_number'] ?? null,
                    'buyer_name' => (string) ($row['buyer_name'] ?? 'Pelanggan'),
                    'buyer_phone' => $phone ?? ($row['buyer_phone'] ?? null),
                    'shipping_city' => $row['shipping_city'] ?? null,
                    'ordered_at' => Carbon::parse((string) ($row['ordered_at'] ?? now()->toIso8601String())),
                    'shipped_at' => isset($row['shipped_at']) ? Carbon::parse((string) $row['shipped_at']) : null,
                    'completed_at' => isset($row['completed_at']) ? Carbon::parse((string) $row['completed_at']) : null,
                    'cancelled_at' => isset($row['cancelled_at']) ? Carbon::parse((string) $row['cancelled_at']) : null,
                    'raw_payload' => $row['raw_payload'] ?? $row,
                ]
            );

            $items = (array) ($row['items'] ?? []);
            if ($items !== []) {
                $order->items()->delete();
                foreach ($items as $item) {
                    $skuCode = trim((string) ($item['sku'] ?? ''));
                    $masterSku = $skuCode !== ''
                        ? MasterSku::query()->where('sku', $skuCode)->first()
                        : null;

                    $unitPrice = (int) ($item['unit_price'] ?? $item['price'] ?? 0);
                    $qty = max(1, (int) ($item['qty'] ?? 1));
                    $lineTotal = (int) ($item['line_total'] ?? ($unitPrice * $qty));

                    $order->items()->create([
                        'master_sku_id' => $masterSku?->id,
                        'sku' => $skuCode !== '' ? $skuCode : 'UNKNOWN',
                        'product_name' => (string) ($item['product_name'] ?? 'Produk Junso'),
                        'variant_name' => $item['variant_name'] ?? null,
                        'qty' => $qty,
                        'unit_price' => $unitPrice,
                        'line_total' => $lineTotal,
                    ]);
                }
            }

            return ['order' => $order, 'customer' => $customer];
        });

        $order = $result['order']->fresh(['channel', 'items.masterSku']);
        if ($order !== null && $affectStock) {
            if ($order->status_unified === UnifiedOrderStatus::Cancelled) {
                $this->inventory->restoreForCancelledOrder($order, $channel);
            } else {
                $this->inventory->deductForOrder($order, $channel);
            }
        }

        $this->rfm->recalculate($result['customer']);

        return $order ?? $result['order'];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{ok: bool, airwaybill: ?string, message: string}
     */
    public function shipOrder(OmnichannelOrder $order, array $options = []): array
    {
        $order->loadMissing('channel');
        $channel = $order->channel;
        if ($channel === null) {
            return ['ok' => false, 'airwaybill' => null, 'message' => 'Channel pesanan tidak ditemukan.'];
        }

        $adapter = $this->registry->resolve($channel->code);
        $res = $adapter->shipOrder($channel, $order, $options);

        if ($res['ok']) {
            $order->update([
                'airwaybill_number' => $res['airwaybill'] ?? $order->airwaybill_number,
                'status_unified' => UnifiedOrderStatus::Shipped,
                'shipped_at' => $order->shipped_at ?? now(),
            ]);
        }

        SyncLog::query()->create([
            'channel_id' => $channel->id,
            'direction' => 'outbound',
            'topic' => 'order.ship',
            'external_id' => $order->order_number,
            'status' => $res['ok'] ? 'success' : 'failed',
            'message' => $res['message'],
            'payload' => ['airwaybill' => $res['airwaybill'] ?? null],
            'created_at' => now(),
        ]);

        return $res;
    }

    /**
     * Proses event webhook yang dikirim oleh BridgeNotifier milik junso.id.
     *
     * @param  array<string, mixed>  $payload
     * @return array{handled: bool, message: string}
     */
    public function handleWebBridgeWebhook(string $event, array $payload): array
    {
        $this->ensureDefaultChannels();
        $webChannel = Channel::query()->where('code', ChannelCode::WebJunso->value)->firstOrFail();

        $data = (array) ($payload['data'] ?? []);
        $externalId = (string) ($data['order_number'] ?? $data['product_id'] ?? $data['user_id'] ?? '');
        $message = "Event bridge '{$event}' diproses.";

        try {
            if (in_array($event, ['order.created', 'order.paid', 'order.updated', 'order.cancelled'], true)) {
                if (isset($data['order']) && is_array($data['order'])) {
                    $normalized = $this->webAdapter->normalizeOrder($data['order']);
                    $this->upsertNormalizedOrder($webChannel, $normalized);
                } elseif (app()->runningUnitTests()) {
                    $this->syncOrders($webChannel, now()->subMinutes(10));
                } else {
                    defer(fn () => $this->syncOrders($webChannel, now()->subMinutes(10)));
                }
            } elseif ($event === 'product.updated') {
                if (app()->runningUnitTests()) {
                    $this->syncProducts($webChannel);
                } else {
                    defer(fn () => $this->syncProducts($webChannel));
                }
            } elseif ($event === 'membership.updated') {
                if (app()->runningUnitTests()) {
                    $this->syncCustomersFromWeb($webChannel, now()->subMinutes(15));
                } else {
                    defer(fn () => $this->syncCustomersFromWeb($webChannel, now()->subMinutes(15)));
                }
            } else {
                SyncLog::query()->create([
                    'channel_id' => $webChannel->id,
                    'direction' => 'inbound',
                    'topic' => 'webhook.'.$event,
                    'external_id' => $externalId !== '' ? $externalId : null,
                    'status' => 'skipped',
                    'message' => "Event '{$event}' tidak dikenali.",
                    'payload' => $payload,
                    'created_at' => now(),
                ]);

                return ['handled' => false, 'message' => 'Event tidak dikenali.'];
            }

            SyncLog::query()->create([
                'channel_id' => $webChannel->id,
                'direction' => 'inbound',
                'topic' => 'webhook.'.$event,
                'external_id' => $externalId !== '' ? $externalId : null,
                'status' => 'success',
                'message' => $message,
                'payload' => $payload,
                'created_at' => now(),
            ]);

            return ['handled' => true, 'message' => $message];
        } catch (Throwable $e) {
            SyncLog::query()->create([
                'channel_id' => $webChannel->id,
                'direction' => 'inbound',
                'topic' => 'webhook.'.$event,
                'external_id' => $externalId !== '' ? $externalId : null,
                'status' => 'failed',
                'message' => $e->getMessage(),
                'payload' => $payload,
                'created_at' => now(),
            ]);

            return ['handled' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Buat pesanan uji coba untuk kanal marketplace (Shopee / TikTok) saat masih mode Sandbox
     * agar pemotongan stok terpusat, push stok silang kanal, RFM, dan AI insight bisa diuji penuh.
     */
    public function simulateSandboxOrder(Channel $channel): OmnichannelOrder
    {
        $skus = MasterSku::query()->where('is_active', true)->where('is_bundle', false)->limit(2)->get();

        if ($skus->isEmpty()) {
            $skus = collect([
                MasterSku::query()->firstOrCreate(
                    ['sku' => 'JUNSOFW'],
                    [
                        'name' => 'Junso Daily Face Cleanser',
                        'product_name' => 'Junso Daily Face Cleanser',
                        'category_name' => 'Cleanser',
                        'price' => 279000,
                        'weight_grams' => 100,
                        'stock_on_hand' => 85,
                        'safety_buffer' => 2,
                    ]
                ),
            ]);
        }

        $prefix = $channel->code === ChannelCode::Shopee ? 'SHP' : ($channel->code === ChannelCode::TikTok ? 'TTS' : 'WEB');
        $orderNo = $prefix.'-SIM-'.now()->format('YmdHis').'-'.random_int(10, 99);

        $items = [];
        $subtotal = 0;
        foreach ($skus as $sku) {
            $items[] = [
                'sku' => $sku->sku,
                'product_name' => $sku->product_name,
                'variant_name' => $sku->variant_name,
                'qty' => 1,
                'unit_price' => $sku->price,
                'line_total' => $sku->price,
            ];
            $subtotal += $sku->price;
        }

        $feeRate = $channel->code === ChannelCode::TikTok ? 0.08 : ($channel->code === ChannelCode::Shopee ? 0.065 : 0.0);
        $fee = (int) round($subtotal * $feeRate);

        $sampleBuyers = [
            ['name' => 'Raka Pratama', 'phone' => '081298765432', 'city' => 'Jakarta Selatan'],
            ['name' => 'Dimas Wijaya', 'phone' => '081355443322', 'city' => 'Bandung'],
            ['name' => 'Kevin Santoso', 'phone' => '081122334455', 'city' => 'Surabaya'],
        ];
        $buyer = $sampleBuyers[array_rand($sampleBuyers)];

        $order = $this->upsertNormalizedOrder($channel, [
            'external_order_id' => $orderNo,
            'order_number' => $orderNo,
            'status_unified' => UnifiedOrderStatus::ReadyToShip,
            'status_raw' => $channel->code === ChannelCode::TikTok ? 'AWAITING_SHIPMENT' : 'READY_TO_SHIP',
            'subtotal' => $subtotal,
            'discount_amount' => 0,
            'platform_fee' => $fee,
            'shipping_cost' => 15000,
            'gross_amount' => $subtotal,
            'net_payout' => max(0, $subtotal - $fee),
            'shipping_provider' => $channel->code->value,
            'shipping_service' => 'Reguler',
            'buyer_name' => $buyer['name'],
            'buyer_phone' => $buyer['phone'],
            'shipping_city' => $buyer['city'],
            'ordered_at' => now()->toIso8601String(),
            'items' => $items,
            'raw_payload' => ['sandbox' => true, 'simulated_at' => now()->toIso8601String()],
        ]);

        SyncLog::query()->create([
            'channel_id' => $channel->id,
            'direction' => 'inbound',
            'topic' => 'sandbox.simulate_order',
            'external_id' => $orderNo,
            'status' => 'success',
            'message' => "Simulasi pesanan sandbox {$orderNo} berhasil dibuat.",
            'payload' => ['order_number' => $orderNo],
            'created_at' => now(),
        ]);

        return $order;
    }

    private function findCustomer(?int $junsoUserId, ?string $phoneNormalized, ?string $email): ?CrmCustomer
    {
        if ($junsoUserId !== null) {
            $byUser = CrmCustomer::query()->where('junso_user_id', $junsoUserId)->first();
            if ($byUser !== null) {
                return $byUser;
            }
        }

        if ($email !== null && $email !== '') {
            $byEmail = CrmCustomer::query()->where('email', $email)->first();
            if ($byEmail !== null && ($junsoUserId === null || $byEmail->junso_user_id === null || $byEmail->junso_user_id === $junsoUserId)) {
                return $byEmail;
            }
        }

        if ($phoneNormalized !== null && $phoneNormalized !== '') {
            $byPhone = CrmCustomer::query()->where('phone_normalized', $phoneNormalized)->first();
            if ($byPhone !== null && ($junsoUserId === null || $byPhone->junso_user_id === null || $byPhone->junso_user_id === $junsoUserId)) {
                return $byPhone;
            }
        }

        return null;
    }

    private function resolveUniquePhone(?string $phone, ?int $ignoreCustomerId): ?string
    {
        if ($phone === null || $phone === '') {
            return null;
        }

        $conflict = CrmCustomer::query()
            ->where('phone_normalized', $phone)
            ->when($ignoreCustomerId !== null, fn ($q) => $q->where('id', '!=', $ignoreCustomerId))
            ->exists();

        return $conflict ? null : $phone;
    }

    /**
     * Ringkasan seluruh jumlah Website junso.id (produk, stok web, stok gudang, order, pelanggan, Skin Club)
     * yang terhubung ke CRM, menggabungkan snapshot /api/bridge/health dan data sinkron DB.
     *
     * @return array<string, mixed>
     */
    public function getWebBridgeOverview(): array
    {
        $webChannel = Channel::query()->where('code', ChannelCode::WebJunso->value)->first();
        $baseUrl = rtrim((string) app(CrmSettingsService::class)->get('junso_web_base_url'), '/');
        $snapshot = is_array($webChannel?->credentials['web_counts'] ?? null)
            ? $webChannel->credentials['web_counts']
            : [];

        $webListingsCount = $webChannel !== null
            ? ChannelListing::query()->where('channel_id', $webChannel->id)->count()
            : 0;
        $webListingStockSum = $webChannel !== null
            ? (int) ChannelListing::query()->where('channel_id', $webChannel->id)->sum('last_synced_stock')
            : 0;
        $warehouseSellableStock = (int) MasterSku::query()
            ->where('is_active', true)
            ->where('is_sellable', true)
            ->sum('stock_on_hand');

        $paidStatuses = [
            UnifiedOrderStatus::ReadyToShip->value,
            UnifiedOrderStatus::Processing->value,
            UnifiedOrderStatus::Shipped->value,
            UnifiedOrderStatus::Completed->value,
        ];

        $webOrdersTotal = $webChannel !== null
            ? OmnichannelOrder::query()->where('channel_id', $webChannel->id)->count()
            : 0;
        $webOrdersPaid = $webChannel !== null
            ? OmnichannelOrder::query()->where('channel_id', $webChannel->id)->whereIn('status_unified', $paidStatuses)->count()
            : 0;
        $webOrdersCancelled = $webChannel !== null
            ? OmnichannelOrder::query()->where('channel_id', $webChannel->id)->where('status_unified', UnifiedOrderStatus::Cancelled->value)->count()
            : 0;
        $webUnitsTotal = $webChannel !== null
            ? (int) OmnichannelOrderItem::query()->whereHas('order', fn ($q) => $q->where('channel_id', $webChannel->id))->sum('qty')
            : 0;
        $webUnitsSold = $webChannel !== null
            ? (int) OmnichannelOrderItem::query()->whereHas('order', fn ($q) => $q->where('channel_id', $webChannel->id)->whereIn('status_unified', $paidStatuses))->sum('qty')
            : 0;

        $webCustomersCount = CrmCustomer::query()->whereNotNull('junso_user_id')->count();
        $webActiveMembers = CrmCustomer::query()->where('membership_status', 'active')->count();
        $webPointsTotal = (int) CrmCustomer::query()->whereNotNull('junso_user_id')->sum('points_balance');

        $productsBreakdown = $webChannel !== null
            ? ChannelListing::query()
                ->with('masterSku.bundleItems.component')
                ->where('channel_id', $webChannel->id)
                ->orderBy('id')
                ->get()
                ->map(function (ChannelListing $listing): array {
                    $sku = $listing->masterSku;

                    return [
                        'id' => $listing->id,
                        'master_sku_id' => $listing->master_sku_id,
                        'sku' => $listing->external_sku ?: ($sku?->sku ?? '-'),
                        'accurate_code' => $sku?->resolvedAccurateCode(),
                        'name' => $sku?->product_name ?: $listing->external_name,
                        'variant_name' => $sku?->variant_name,
                        'price' => (int) ($listing->channel_price > 0 ? $listing->channel_price : ($sku?->price ?? 0)),
                        'web_stock' => (int) ($listing->last_synced_stock ?? 0),
                        'warehouse_stock' => $sku !== null ? $sku->effectiveStock() : 0,
                        'is_bundle' => (bool) ($sku?->is_bundle ?? false),
                        'sync_stock' => (bool) $listing->sync_stock,
                    ];
                })
                ->values()
                ->all()
            : [];

        $secret = trim((string) app(CrmSettingsService::class)->get('junso_bridge_secret'));
        $sourceUrl = $baseUrl !== '' ? $baseUrl : 'https://junso.id';
        $isProduction = str_contains($sourceUrl, 'junso.id');

        return [
            'source_url' => $sourceUrl,
            'is_production_domain' => $isProduction,
            'connection_label' => $isProduction ? 'Website junso.id (Produksi Live)' : 'Website junso.id (Server Bridge Lokal)',
            'connection_ok' => ($webChannel?->is_active ?? false) && $secret !== '' && $webChannel?->last_synced_at !== null,
            'failed_logs_24h' => SyncLog::query()->where('created_at', '>=', now()->subDay())->where('status', 'failed')->count(),
            'mode' => $webChannel?->mode ?? 'live',
            'last_synced_at' => $snapshot['fetched_at'] ?? $webChannel?->last_synced_at?->toIso8601String(),
            'products' => (int) ($snapshot['products'] ?? $webListingsCount),
            'variants' => (int) ($snapshot['active_variants'] ?? $snapshot['variants'] ?? $webListingsCount),
            'listings_count' => $webListingsCount,
            'web_stock_total' => (int) ($snapshot['total_stock'] ?? $webListingStockSum),
            'synced_listing_stock_total' => $webListingStockSum,
            'warehouse_sellable_stock' => $warehouseSellableStock,
            'orders_total' => (int) ($snapshot['orders'] ?? $webOrdersTotal),
            'orders_paid' => (int) ($snapshot['paid_orders'] ?? $webOrdersPaid),
            'orders_cancelled' => (int) ($snapshot['cancelled_orders'] ?? $webOrdersCancelled),
            'units_total' => (int) ($snapshot['units_total'] ?? $webUnitsTotal),
            'units_sold' => (int) ($snapshot['units_sold'] ?? $webUnitsSold),
            'customers_count' => (int) ($snapshot['customers'] ?? $webCustomersCount),
            'synced_customers_count' => $webCustomersCount,
            'active_members' => (int) ($snapshot['active_memberships'] ?? $webActiveMembers),
            'points_total' => (int) ($snapshot['points_total'] ?? $webPointsTotal),
            'products_breakdown' => $productsBreakdown,
        ];
    }
}
