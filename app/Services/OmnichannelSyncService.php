<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\ContentPost;
use App\Models\CrmCustomer;
use App\Models\CrmSetting;
use App\Models\InventoryMovement;
use App\Models\LiveSession;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\OmnichannelOrderItem;
use App\Models\SyncLog;
use App\Models\SystemAlert;
use App\Services\Channels\ChannelRegistry;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\Channels\WebsiteJunsoAdapter;
use App\Services\Social\MetaConversionsService;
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
        private readonly TikTokShopAdapter $tiktokAdapter,
        private readonly SystemAlertService $alerts,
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
                'mode' => 'live',
                'is_active' => true,
            ],
            [
                'code' => ChannelCode::TikTok->value,
                'name' => 'TikTok Shop',
                'shop_name' => 'Junso TikTok Shop',
                'mode' => 'live',
                'is_active' => true,
            ],
            [
                'code' => ChannelCode::OfflineEvent->value,
                'name' => 'Event / Acara (Offline)',
                'shop_name' => 'Event dan Booth Offline Junso',
                'mode' => 'manual',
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

        if ($result['ok']) {
            $this->alerts->resolveByCode($channel->code->value.'.connection_failed', $channel, 'Tes koneksi berhasil.');
        } elseif (! ($result['unconfigured'] ?? false)) {
            $this->alerts->report(
                code: $channel->code->value.'.connection_failed',
                title: "Koneksi API {$channel->name} bermasalah",
                message: (string) $result['message'],
                channel: $channel,
                severity: SystemAlert::SEVERITY_CRITICAL,
                actionHint: "Periksa kredensial di Setelan API dan sambungkan ulang akun {$channel->name} di menu Toko Online.",
                actionUrl: '/channels',
                context: $result['details'] ?? null,
            );
        }

        return $result;
    }

    /**
     * @return array{synced: int, created_skus: int}
     */
    public function syncProducts(Channel $channel): array
    {
        try {
            $items = $this->registry->resolve($channel->code)->fetchProducts($channel);
        } catch (Throwable $e) {
            SyncLog::query()->create([
                'channel_id' => $channel->id,
                'direction' => 'inbound',
                'topic' => 'products.sync',
                'external_id' => null,
                'status' => 'failed',
                'message' => $e->getMessage(),
                'payload' => ['channel' => $channel->code->value],
                'created_at' => now(),
            ]);

            $this->alerts->report(
                code: $channel->code->value.'.sync_products_failed',
                title: "Sinkron produk {$channel->name} gagal",
                message: $e->getMessage(),
                channel: $channel,
                severity: SystemAlert::SEVERITY_CRITICAL,
                actionHint: "Cek koneksi dan izin Product API pada kanal {$channel->name} di menu Toko Online.",
                actionUrl: '/channels',
            );

            throw $e;
        }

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
                        'weight_grams' => $item['weight_grams'] > 0 && ($channel->code === ChannelCode::WebJunso || ! $this->hasWebListing($sku->id))
                            ? $item['weight_grams']
                            : $sku->weight_grams,
                        'is_active' => (bool) ($item['is_active'] ?? $sku->is_active),
                        'junso_variant_id' => $item['junso_variant_id'] ?? $sku->junso_variant_id,
                    ];

                    // Jika sumber adalah Website junso.id dan stok gudang belum pernah diisi secara resmi
                    // (Accurate, opname, PO, manual adjustment, atau retur), sejajarkan dengan website.
                    $hasWarehouseBaseline = InventoryMovement::query()
                        ->where('master_sku_id', $sku->id)
                        ->where(function ($q): void {
                            $q->whereIn('source', [
                                'accurate_import', 'accurate_sync',
                                'manual', 'manual_adjustment', 'manual_create',
                                'opname', 'stock_opname',
                                'purchase_receive', 'return_restock', 'reconcile_web_junso',
                            ])->orWhere('source', 'like', 'order_%');
                        })
                        ->exists();

                    if ($channel->code === ChannelCode::WebJunso && ! $sku->is_bundle && ! $hasWarehouseBaseline && $sku->stock_on_hand !== $item['stock']) {
                        $lockedSku = MasterSku::query()->whereKey($sku->id)->lockForUpdate()->first();
                        if ($lockedSku !== null && $lockedSku->stock_on_hand !== $item['stock']) {
                            $delta = $item['stock'] - $lockedSku->stock_on_hand;
                            $updatePayload['stock_on_hand'] = $item['stock'];

                            InventoryMovement::query()->create([
                                'master_sku_id' => $lockedSku->id,
                                'delta' => $delta,
                                'stock_after' => $item['stock'],
                                'source' => 'reconcile_'.$channel->code->value,
                                'reference_id' => $skuCode,
                                'note' => 'Penyelarasan stok dengan '.$channel->name,
                                'created_at' => now(),
                            ]);
                        }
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

        if ($synced > 0 && in_array($channel->code, [ChannelCode::TikTok, ChannelCode::Shopee], true)) {
            $placeholderPrefix = $channel->code === ChannelCode::TikTok ? 'TIKTOK-%' : 'SHOPEE-%';
            ChannelListing::query()
                ->where('channel_id', $channel->id)
                ->where('external_variant_id', '')
                ->where('external_product_id', 'like', $placeholderPrefix)
                ->delete();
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

        $this->alerts->resolveByCode($channel->code->value.'.sync_products_failed', $channel);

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

    /** Tarikan penuh riwayat pesanan paling lama sekali dalam rentang ini; selebihnya hanya yang berubah. */
    public const FULL_ORDER_SYNC_HOURS = 24;

    /** Tumpang tindih jendela tarikan supaya pesanan yang berubah saat sinkron sebelumnya tidak terlewat. */
    public const ORDER_SYNC_OVERLAP_MINUTES = 30;

    /**
     * Batas waktu tarikan pesanan untuk sinkron terjadwal tiap 5 menit. Null berarti tarik penuh.
     * TikTok dan website dulu menarik seluruh riwayat toko setiap 5 menit, yang makin berat dan
     * berisiko terkena batas panggilan seiring pesanan bertambah. Shopee sudah memakai jendela 14 hari.
     */
    public function ordersSince(Channel $channel): ?Carbon
    {
        if (! in_array($channel->code, [ChannelCode::TikTok, ChannelCode::WebJunso], true)) {
            return null;
        }

        $lastFull = (string) CrmSetting::get($this->fullOrderSyncKey($channel), '');
        try {
            if ($lastFull === '' || Carbon::parse($lastFull)->lt(now()->subHours(self::FULL_ORDER_SYNC_HOURS))) {
                return null;
            }
        } catch (Throwable) {
            return null;
        }

        $lastSuccess = SyncLog::query()
            ->where('channel_id', $channel->id)
            ->where('topic', 'orders.sync')
            ->where('status', 'success')
            ->latest('created_at')
            ->value('created_at');

        return $lastSuccess === null
            ? null
            : Carbon::parse($lastSuccess)->subMinutes(self::ORDER_SYNC_OVERLAP_MINUTES);
    }

    private function fullOrderSyncKey(Channel $channel): string
    {
        return 'orders_full_sync_at_'.$channel->id;
    }

    /**
     * @return array{synced: int}
     */
    public function syncOrders(Channel $channel, ?Carbon $since = null): array
    {
        try {
            $rows = $this->registry->resolve($channel->code)->fetchOrders($channel, $since);
        } catch (Throwable $e) {
            SyncLog::query()->create([
                'channel_id' => $channel->id,
                'direction' => 'inbound',
                'topic' => 'orders.sync',
                'external_id' => null,
                'status' => 'failed',
                'message' => $e->getMessage(),
                'payload' => ['channel' => $channel->code->value, 'since' => $since?->toIso8601String()],
                'created_at' => now(),
            ]);

            $this->alerts->report(
                code: $channel->code->value.'.sync_orders_failed',
                title: "Sinkron pesanan {$channel->name} gagal",
                message: $e->getMessage(),
                channel: $channel,
                severity: SystemAlert::SEVERITY_CRITICAL,
                actionHint: "Cek status token dan izin Order API {$channel->name} di Toko Online atau Setelan API.",
                actionUrl: '/channels',
            );

            throw $e;
        }

        $count = 0;
        $newOrders = [];

        foreach ($rows as $row) {
            // Order historis sebelum sinkronisasi awal sudah mengurangi stok di toko asalnya,
            // sehingga tidak memotong stok gudang Hub dua kali.
            $orderedAt = Carbon::parse((string) ($row['ordered_at'] ?? now()->toIso8601String()));
            $statusUnified = $row['status_unified'] instanceof UnifiedOrderStatus
                ? $row['status_unified']
                : UnifiedOrderStatus::tryFrom((string) ($row['status_unified'] ?? ''));
            $extId = (string) ($row['external_order_id'] ?? '');
            $alreadyTracked = $extId !== '' && OmnichannelOrder::query()
                ->where('channel_id', $channel->id)
                ->where('external_order_id', $extId)
                ->exists();
            $isHistoricalPull = ! $alreadyTracked && (
                ($channel->code === ChannelCode::WebJunso
                    && $since === null
                    && $orderedAt->lt($channel->created_at ?? now()))
                || ($channel->code !== ChannelCode::WebJunso
                    && $since === null
                    && $orderedAt->lt(now()->subDay())
                    && in_array($statusUnified, [UnifiedOrderStatus::Completed, UnifiedOrderStatus::Cancelled], true))
            );

            $saved = $this->upsertNormalizedOrder($channel, $row, affectStock: ! $isHistoricalPull);
            if (! $isHistoricalPull && $this->isFreshNewOrder($saved)) {
                $newOrders[] = $saved;
            }
            $count++;
        }

        $this->notifyNewOrders($channel, $newOrders);

        if ($channel->code === ChannelCode::TikTok) {
            $this->detectLiveFromOrders($rows);
        }

        $channel->update(['last_synced_at' => now()]);
        if ($since === null) {
            CrmSetting::set($this->fullOrderSyncKey($channel), now()->toIso8601String());
        }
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

        $this->alerts->resolveByCode($channel->code->value.'.sync_orders_failed', $channel);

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

        try {
            $rows = $this->webAdapter->fetchCustomers($since);
        } catch (Throwable $e) {
            SyncLog::query()->create([
                'channel_id' => $webChannel->id,
                'direction' => 'inbound',
                'topic' => 'customers.sync',
                'external_id' => null,
                'status' => 'failed',
                'message' => $e->getMessage(),
                'payload' => ['since' => $since?->toIso8601String()],
                'created_at' => now(),
            ]);

            $this->alerts->report(
                code: 'web_junso.sync_customers_failed',
                title: 'Sinkron pelanggan Website junso.id gagal',
                message: $e->getMessage(),
                channel: $webChannel,
                severity: SystemAlert::SEVERITY_CRITICAL,
                actionHint: 'Pastikan Bridge API di Website junso.id aktif dan Bridge Secret di Setelan API cocok.',
                actionUrl: '/settings',
            );

            throw $e;
        }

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
            'message' => "Sinkronisasi {$count} profil pelanggan dan Skin Club dari junso.id.",
            'payload' => ['synced' => $count],
            'created_at' => now(),
        ]);

        $this->alerts->resolveByCode('web_junso.sync_customers_failed', $webChannel);

        return ['synced' => $count];
    }

    /**
     * Tarik otomatis performa TikTok LIVE & Konten Video dari TikTok Shop Analytics API
     * ke tabel live_sessions dan content_posts tanpa duplikat (berdasarkan external_id).
     *
     * @return array{live_synced: int, video_synced: int, skipped: bool}
     */
    public function syncTikTokAnalytics(Channel $channel, int $days = 7): array
    {
        if ($channel->code !== ChannelCode::TikTok || ! $this->tiktokAdapter->isConfigured($channel)) {
            return ['live_synced' => 0, 'video_synced' => 0, 'skipped' => true];
        }

        $clampedDays = max(1, min(29, $days));
        $end = now('Asia/Jakarta')->addDay()->startOfDay();
        $start = $end->copy()->subDays($clampedDays);
        $liveSynced = 0;
        $videoSynced = 0;
        $errors = [];

        try {
            $liveRows = $this->tiktokAdapter->fetchLivePerformance($channel, $start, $end, 'OFFICIAL_ACCOUNTS');
            try {
                $marketingLives = $this->tiktokAdapter->fetchLivePerformance($channel, $start, $end, 'MARKETING_ACCOUNTS');
                foreach ($marketingLives as $ml) {
                    $liveRows[] = $ml;
                }
            } catch (Throwable) {
                // Opsional: abaikan bila toko tidak memiliki marketing account.
            }

            $seenLiveIds = [];
            $productDetailCalls = 0;
            $trafficDetailCalls = 0;

            foreach ($liveRows as $row) {
                if (isset($seenLiveIds[$row['external_id']])) {
                    continue;
                }
                $seenLiveIds[$row['external_id']] = true;

                $prev = LiveSession::query()->where('platform', 'tiktok')->where('external_id', $row['external_id'])->first([
                    'id', 'is_live', 'order_signal_at', 'views_total', 'live_impressions', 'enter_room_rate_pct',
                    'unique_viewers', 'viewers_total', 'peak_viewers', 'acu', 'engaged_viewers', 'over_1m_view_rate_pct',
                    'likes_count', 'comments_count', 'comment_rate_pct', 'shares_count', 'product_clicks', 'add_to_cart_count',
                    'product_impressions', 'products_pinned', 'ctr_pct', 'click_to_order_pct', 'ctor_sku_pct',
                    'order_rate_sku_pct', 'payment_rate_pct', 'orders_count', 'main_orders_count', 'created_sku_orders_count',
                    'buyers_count', 'units_sold', 'gmv', 'attributed_gmv', 'watch_gpm', 'show_gpm', 'gmv_per_hour',
                    'avg_price', 'aov', 'live_url', 'traffic_sources_json', 'pinned_products_json', 'extra_metrics_json',
                ]);

                $hasRealRoom = ! empty($row['has_real_room_id']);
                $isRecentSession = $row['started_at'] instanceof Carbon && $row['started_at']->gt(now()->subDays(7));
                $needsIdrReconcile = ! empty($row['extra_metrics']['needs_idr_reconciliation']);

                // Tarik rincian produk pin (202512/products_performance, selalu mengembalikan nominal IDR asli).
                $pinnedProducts = is_array($prev?->pinned_products_json) ? $prev->pinned_products_json : [];
                $productsRaw = (array) ($row['products'] ?? []);
                $shouldFetchPinned = $hasRealRoom && $productDetailCalls < 12 && (
                    $pinnedProducts === []
                    || $isRecentSession
                    || $needsIdrReconcile
                );
                if ($shouldFetchPinned) {
                    $fetchedPinned = $this->tiktokAdapter->fetchLiveProductsPerformance($channel, (string) $row['external_id']);
                    $productDetailCalls++;
                    if ($fetchedPinned !== []) {
                        $pinnedProducts = $fetchedPinned;
                        $productsRaw = array_values(array_map(
                            static fn (array $p): array => [
                                'sku' => (string) ($p['sku'] ?? ''),
                                'external_product_id' => (string) ($p['product_id'] ?? ''),
                                'units' => max(0, (int) ($p['items_sold'] ?? 0)),
                            ],
                            $fetchedPinned
                        ));
                    }
                }

                // Tarik rincian sumber trafik resmi TikTok (202612/traffic_performance) untuk sesi yang sudah selesai.
                $trafficSources = is_array($prev?->traffic_sources_json) ? $prev->traffic_sources_json : [];
                $shouldFetchTraffic = $hasRealRoom && ! ($row['is_live'] ?? false) && $trafficDetailCalls < 12 && (
                    $trafficSources === []
                    || ($isRecentSession && empty($prev?->extra_metrics_json['traffic_synced_at']))
                );
                $trafficSyncedNow = false;
                if ($shouldFetchTraffic) {
                    $fetchedTraffic = $this->tiktokAdapter->fetchLiveTrafficPerformance($channel, (string) $row['external_id']);
                    $trafficDetailCalls++;
                    if ($fetchedTraffic !== []) {
                        $trafficSources = $fetchedTraffic;
                        $trafficSyncedNow = true;
                    }
                }

                $wasLive = (bool) $prev?->is_live;
                if (! ($row['is_live'] ?? false) && LiveMonitorService::hasFreshOrderSignal($prev)) {
                    // Pesanan dari ruang LIVE ini masih masuk: LIVE belum selesai walau daftar Analytics
                    // sudah mencantumkannya. Jam selesai menunggu sampai pesanan berhenti.
                    $row['is_live'] = true;
                    $row['ended_at'] = null;
                }
                $preserveEndedMetrics = $prev !== null && ! ($row['is_live'] ?? false);

                // Hitung rekonsiliasi IDR akurat dari products_performance (202512) agar USD dari 202609 tidak menimpa Rp.
                $productsSumGmv = (int) array_sum(array_map(static fn (array $p): int => (int) ($p['direct_gmv'] ?? 0), $pinnedProducts));
                $productsSumAtc = (int) array_sum(array_map(static fn (array $p): int => (int) ($p['atc'] ?? 0), $pinnedProducts));
                $productsSumClicks = (int) array_sum(array_map(static fn (array $p): int => (int) ($p['clicks'] ?? 0), $pinnedProducts));
                $productsSumMainOrders = (int) array_sum(array_map(static fn (array $p): int => (int) ($p['main_orders'] ?? 0), $pinnedProducts));
                $productsSumSkuOrders = (int) array_sum(array_map(static fn (array $p): int => (int) ($p['sku_orders'] ?? 0), $pinnedProducts));
                $productsSumItems = (int) array_sum(array_map(static fn (array $p): int => (int) ($p['items_sold'] ?? 0), $pinnedProducts));

                $effectiveGmv = max(
                    (int) $row['gmv'],
                    $productsSumGmv,
                    $preserveEndedMetrics ? (int) $prev->gmv : 0
                );
                $effectiveAttributedGmv = max(
                    (int) ($row['attributed_gmv'] ?? 0),
                    $effectiveGmv,
                    $preserveEndedMetrics ? (int) ($prev->attributed_gmv ?? 0) : 0
                );
                $effectiveViews = $preserveEndedMetrics ? max((int) $row['views_total'], (int) $prev->views_total) : (int) $row['views_total'];
                $effectiveImpressions = max((int) ($row['live_impressions'] ?? 0), (int) ($prev?->live_impressions ?? 0));
                $effectiveOrders = max(
                    $preserveEndedMetrics ? max((int) $row['orders_count'], (int) $prev->orders_count) : (int) $row['orders_count'],
                    $productsSumSkuOrders,
                    $productsSumMainOrders
                );
                $effectiveMainOrders = max((int) ($row['main_orders_count'] ?? 0), $productsSumMainOrders, (int) ($prev?->main_orders_count ?? 0));
                $effectiveCreatedSku = max((int) ($row['created_sku_orders_count'] ?? 0), $productsSumSkuOrders, (int) ($prev?->created_sku_orders_count ?? 0));
                $effectiveUnits = max(
                    $preserveEndedMetrics ? max((int) $row['units_sold'], (int) $prev->units_sold) : (int) $row['units_sold'],
                    $productsSumItems
                );
                $effectiveBuyers = max((int) $row['buyers_count'], (int) ($prev?->buyers_count ?? 0));
                $durationMin = $row['ended_at'] instanceof Carbon
                    ? max(1, (int) $row['started_at']->diffInMinutes($row['ended_at']))
                    : max(1, (int) $row['started_at']->diffInMinutes(now()));

                $watchGpm = max((int) ($row['watch_gpm'] ?? 0), (int) ($prev?->watch_gpm ?? 0));
                if ($effectiveGmv > 0 && $effectiveViews > 0) {
                    $watchGpm = (int) round($effectiveGmv / ($effectiveViews / 1000));
                }
                $showGpm = max((int) ($row['show_gpm'] ?? 0), (int) ($prev?->show_gpm ?? 0));
                if ($effectiveGmv > 0 && $effectiveImpressions > 0) {
                    $showGpm = (int) round($effectiveGmv / ($effectiveImpressions / 1000));
                }
                $gmvPerHour = max((int) ($row['gmv_per_hour'] ?? 0), (int) ($prev?->gmv_per_hour ?? 0));
                if ($effectiveGmv > 0 && $durationMin > 0) {
                    $gmvPerHour = (int) round($effectiveGmv / ($durationMin / 60));
                }
                $aov = max((int) ($row['aov'] ?? 0), (int) ($prev?->aov ?? 0));
                $aovDenom = $effectiveMainOrders > 0 ? $effectiveMainOrders : $effectiveOrders;
                if ($effectiveGmv > 0 && $aovDenom > 0) {
                    $aov = (int) round($effectiveGmv / $aovDenom);
                }
                $avgPrice = max((int) ($row['avg_price'] ?? 0), (int) ($prev?->avg_price ?? 0));
                if ($effectiveGmv > 0 && $effectiveUnits > 0) {
                    $avgPrice = (int) round($effectiveGmv / $effectiveUnits);
                }

                // Konversi GMV sumber trafik ke IDR berdasarkan porsi GMV resmi ketika 202612 memberi USD.
                if ($trafficSources !== [] && $effectiveGmv > 0) {
                    $trafficSources = array_map(static function (array $src) use ($effectiveGmv): array {
                        if (($src['gmv_currency'] ?? 'IDR') !== 'IDR' || (int) ($src['gmv_idr'] ?? 0) === 0) {
                            $share = (float) ($src['gmv_share_pct'] ?? 0);
                            if ($share > 0.0) {
                                $src['gmv_idr'] = (int) round($effectiveGmv * ($share / 100.0));
                            }
                        }

                        return $src;
                    }, $trafficSources);
                }

                $mergedExtra = array_merge(
                    (array) ($prev?->extra_metrics_json ?? []),
                    (array) ($row['extra_metrics'] ?? []),
                    $trafficSyncedNow ? ['traffic_synced_at' => now()->toIso8601String()] : []
                );
                if ($effectiveGmv > 0) {
                    $mergedExtra['idr_reconciled'] = true;
                }

                $session = LiveSession::query()->updateOrCreate(
                    [
                        'platform' => 'tiktok',
                        'external_id' => $row['external_id'],
                    ],
                    [
                        'host_name' => $row['host_name'],
                        'title' => $row['title'],
                        'live_url' => $row['live_url'] ?: $prev?->live_url,
                        'started_at' => $row['started_at'],
                        'ended_at' => $row['ended_at'],
                        'is_live' => (bool) ($row['is_live'] ?? false),
                        'current_viewers' => (int) ($row['current_viewers'] ?? 0),
                        'last_seen_at' => now(),
                        'views_total' => $effectiveViews,
                        'live_impressions' => $effectiveImpressions,
                        'enter_room_rate_pct' => max((float) ($row['enter_room_rate_pct'] ?? 0), (float) ($prev?->enter_room_rate_pct ?? 0)),
                        'unique_viewers' => $preserveEndedMetrics ? max((int) $row['unique_viewers'], (int) $prev->unique_viewers) : (int) $row['unique_viewers'],
                        'viewers_total' => $preserveEndedMetrics ? max((int) $row['viewers_total'], (int) $prev->viewers_total) : (int) $row['viewers_total'],
                        'peak_viewers' => max((int) $row['peak_viewers'], (int) $prev?->peak_viewers),
                        'acu' => max((int) ($row['acu'] ?? 0), (int) ($prev?->acu ?? 0)),
                        'engaged_viewers' => max((int) ($row['engaged_viewers'] ?? 0), (int) ($prev?->engaged_viewers ?? 0)),
                        'over_1m_view_rate_pct' => max((float) ($row['over_1m_view_rate_pct'] ?? 0), (float) ($prev?->over_1m_view_rate_pct ?? 0)),
                        'avg_watch_seconds' => $row['avg_watch_seconds'],
                        'new_followers' => $row['new_followers'],
                        'likes_count' => $preserveEndedMetrics ? max((int) $row['likes_count'], (int) $prev->likes_count) : (int) $row['likes_count'],
                        'comments_count' => $preserveEndedMetrics ? max((int) $row['comments_count'], (int) $prev->comments_count) : (int) $row['comments_count'],
                        'comment_rate_pct' => max((float) ($row['comment_rate_pct'] ?? 0), (float) ($prev?->comment_rate_pct ?? 0)),
                        'shares_count' => $preserveEndedMetrics ? max((int) $row['shares_count'], (int) $prev->shares_count) : (int) $row['shares_count'],
                        'product_clicks' => max((int) $row['product_clicks'], $productsSumClicks, (int) ($prev?->product_clicks ?? 0)),
                        'add_to_cart_count' => max((int) ($row['add_to_cart_count'] ?? 0), $productsSumAtc, (int) ($prev?->add_to_cart_count ?? 0)),
                        'product_impressions' => max((int) ($row['product_impressions'] ?? 0), (int) ($prev?->product_impressions ?? 0)),
                        'products_pinned' => max((int) ($row['products_pinned'] ?? 0), count($pinnedProducts), (int) ($prev?->products_pinned ?? 0)),
                        'ctr_pct' => max((float) ($row['ctr_pct'] ?? 0), (float) ($prev?->ctr_pct ?? 0)),
                        'click_to_order_pct' => max((float) ($row['click_to_order_pct'] ?? 0), (float) ($prev?->click_to_order_pct ?? 0)),
                        'ctor_sku_pct' => max((float) ($row['ctor_sku_pct'] ?? 0), (float) ($prev?->ctor_sku_pct ?? 0)),
                        'order_rate_sku_pct' => max((float) ($row['order_rate_sku_pct'] ?? 0), (float) ($prev?->order_rate_sku_pct ?? 0)),
                        'payment_rate_pct' => max((float) ($row['payment_rate_pct'] ?? 0), (float) ($prev?->payment_rate_pct ?? 0)),
                        'orders_count' => $effectiveOrders,
                        'main_orders_count' => $effectiveMainOrders,
                        'created_sku_orders_count' => $effectiveCreatedSku,
                        'buyers_count' => $effectiveBuyers,
                        'units_sold' => $effectiveUnits,
                        'gmv' => $effectiveGmv,
                        'attributed_gmv' => $effectiveAttributedGmv,
                        'watch_gpm' => $watchGpm,
                        'show_gpm' => $showGpm,
                        'gmv_per_hour' => $gmvPerHour,
                        'avg_price' => $avgPrice,
                        'aov' => $aov,
                        'ad_spend' => $row['ad_spend'],
                        'traffic_sources_json' => $trafficSources !== [] ? $trafficSources : $prev?->traffic_sources_json,
                        'pinned_products_json' => $pinnedProducts !== [] ? $pinnedProducts : $prev?->pinned_products_json,
                        'extra_metrics_json' => $mergedExtra !== [] ? $mergedExtra : $prev?->extra_metrics_json,
                        'source' => 'api',
                        'account_type' => 'official',
                    ]
                );

                $pivot = $this->resolveAnalyticsProductPivot($channel, $productsRaw);
                if ($pivot !== []) {
                    $session->products()->sync($pivot);
                } elseif ($session->orders_count > 0 || $session->units_sold > 0) {
                    $this->linkLiveProductsFromOrders($session, $channel);
                }

                $monitor = app(LiveMonitorService::class);
                $monitor->afterSync($session, $wasLive, $session->wasRecentlyCreated);

                // Story per menit (tersedia dari TikTok setelah LIVE selesai) sekaligus rekonsiliasi overall IDR.
                if ($monitor->needsStory($session)) {
                    try {
                        $minuteRows = $this->tiktokAdapter->fetchLiveMinutePerformance($channel, (string) $session->external_id);
                        $monitor->storeStory($session, $minuteRows);

                        $overall = $this->tiktokAdapter->lastLiveMinuteOverall((string) $session->external_id);
                        if ($overall !== null) {
                            $session->refresh();
                            $ovGmv = max((int) $session->gmv, (int) ($overall['gmv'] ?? 0));
                            $ovViews = max((int) $session->views_total, (int) ($overall['views'] ?? 0));
                            $ovDur = max(1, $session->durationMinutes());
                            $patch = [
                                'views_total' => $ovViews,
                                'unique_viewers' => max((int) $session->unique_viewers, (int) ($overall['unique_viewers'] ?? 0)),
                                'units_sold' => max((int) $session->units_sold, (int) ($overall['items_sold'] ?? 0)),
                                'gmv' => $ovGmv,
                                'attributed_gmv' => max((int) $session->attributed_gmv, $ovGmv),
                            ];
                            if ($ovGmv > 0) {
                                $patch['watch_gpm'] = $ovViews > 0 ? (int) round($ovGmv / ($ovViews / 1000)) : (int) $session->watch_gpm;
                                $patch['show_gpm'] = (int) $session->live_impressions > 0 ? (int) round($ovGmv / ((int) $session->live_impressions / 1000)) : (int) $session->show_gpm;
                                $patch['gmv_per_hour'] = (int) round($ovGmv / ($ovDur / 60));
                                $denom = (int) $session->main_orders_count > 0 ? (int) $session->main_orders_count : (int) $session->orders_count;
                                if ($denom > 0) {
                                    $patch['aov'] = (int) round($ovGmv / $denom);
                                }
                            }
                            $session->update($patch);
                        }
                    } catch (Throwable $e) {
                        $msg = $e->getMessage();
                        // Kode 28001006: TikTok menyatakan room_id tidak memiliki data per menit (permanen — jangan ulangi tiap 30 menit).
                        $isPermanentUnavailable = str_contains($msg, '28001006') || str_contains(strtolower($msg), 'existing `room_id`');
                        $session->update(['story_synced_at' => $isPermanentUnavailable ? now()->addDays(14) : now()]);

                        if (! $isPermanentUnavailable) {
                            SyncLog::query()->create([
                                'channel_id' => $channel->id,
                                'direction' => 'inbound',
                                'topic' => 'analytics.live_minutes',
                                'external_id' => (string) $session->external_id,
                                'status' => 'failed',
                                'message' => mb_substr($msg, 0, 500),
                                'payload' => null,
                                'created_at' => now(),
                            ]);
                        }
                    }
                }
                $liveSynced++;
            }
        } catch (Throwable $e) {
            $errors[] = 'LIVE: '.$e->getMessage();
        }

        try {
            // Khusus konten akun resmi & marketing JUNSO (tidak mencampur kreator affiliate!).
            $videoStart = $end->copy()->subDays(29);
            $videoRows = $this->tiktokAdapter->fetchVideoPerformance($channel, $videoStart, $end, 'OFFICIAL_ACCOUNTS');
            try {
                $marketingVideos = $this->tiktokAdapter->fetchVideoPerformance($channel, $videoStart, $end, 'MARKETING_ACCOUNTS');
                foreach ($marketingVideos as $mv) {
                    $videoRows[] = $mv;
                }
            } catch (Throwable) {
                // Opsional: abaikan bila toko tidak memiliki marketing account.
            }

            $detailCalls = 0;
            $seenVideoIds = [];

            foreach ($videoRows as $row) {
                if (isset($seenVideoIds[$row['external_id']])) {
                    continue;
                }
                $seenVideoIds[$row['external_id']] = true;

                $productsRaw = (array) ($row['products'] ?? []);
                $prevPost = ContentPost::query()
                    ->where('platform', 'tiktok')
                    ->where('external_id', $row['external_id'])
                    ->first(['title', 'url', 'posted_at', 'duration_seconds', 'views', 'likes', 'comments', 'shares', 'product_clicks', 'ctr_pct', 'orders_count', 'units_sold', 'avg_customers', 'gmv', 'gpm']);

                // Hemat kuota detail video: panggil detail hanya untuk video baru, video yang punya penjualan/belum tertaut produk,
                // atau video terbaru <= 30 hari pada sinkron mendalam (maks 12 panggilan per sinkron).
                $detail = null;
                $isRecentVideo = $row['posted_at'] instanceof Carbon && $row['posted_at']->gt(now()->subDays(30));
                $needsDetail = ! empty($row['has_real_video_id'])
                    && $detailCalls < 12
                    && (
                        $prevPost === null
                        || $this->isPlaceholderVideo($row, $prevPost)
                        || (int) $row['orders_count'] > 0
                        || (int) $row['gmv'] > 0
                        || ($productsRaw === [] && $isRecentVideo)
                        || ($days >= 14 && $isRecentVideo)
                    );

                if ($needsDetail) {
                    $detailCalls++;
                    $detail = $this->tiktokAdapter->fetchVideoDetail(
                        $channel,
                        (string) $row['external_id'],
                        $end->copy()->subDays(59),
                        $end
                    );
                    if ($productsRaw === [] && $detail['products'] !== []) {
                        $productsRaw = $detail['products'];
                    }
                    $row = $this->withRealVideoMeta($row, $detail);
                }

                // Hindari sinkron jendela pendek menimpa angka kumulatif yang lebih besar menjadi kecil.
                $views = max(
                    (int) $row['views'],
                    (int) ($detail['views'] ?? 0),
                    (int) ($prevPost?->views ?? 0)
                );
                $likes = max((int) $row['likes'], (int) ($detail['likes'] ?? 0), (int) ($prevPost?->likes ?? 0));
                $comments = max((int) $row['comments'], (int) ($detail['comments'] ?? 0), (int) ($prevPost?->comments ?? 0));
                $shares = max((int) $row['shares'], (int) ($detail['shares'] ?? 0), (int) ($prevPost?->shares ?? 0));
                $clicks = max((int) $row['product_clicks'], (int) ($detail['product_clicks'] ?? 0), (int) ($prevPost?->product_clicks ?? 0));
                $orders = max((int) $row['orders_count'], (int) ($detail['orders_count'] ?? 0), (int) ($prevPost?->orders_count ?? 0));
                $units = max((int) $row['units_sold'], (int) ($detail['units_sold'] ?? 0), (int) ($prevPost?->units_sold ?? 0));
                $gmv = max((int) $row['gmv'], (int) ($detail['gmv'] ?? 0), (int) ($prevPost?->gmv ?? 0));
                $postedAt = ($detail['posted_at'] ?? null) ?: $row['posted_at'];

                $post = ContentPost::query()->updateOrCreate(
                    [
                        'platform' => 'tiktok',
                        'external_id' => $row['external_id'],
                    ],
                    [
                        'title' => $this->bestVideoTitle((string) $row['title'], $prevPost?->title),
                        'url' => $row['url'] ?: $prevPost?->url,
                        'posted_at' => $postedAt,
                        'duration_seconds' => max((int) ($row['duration_seconds'] ?? 0), (int) ($prevPost?->duration_seconds ?? 0)),
                        'views' => $views,
                        'likes' => $likes,
                        'comments' => $comments,
                        'shares' => $shares,
                        'product_clicks' => $clicks,
                        'ctr_pct' => max((float) ($row['ctr_pct'] ?? 0), (float) ($prevPost?->ctr_pct ?? 0)),
                        'orders_count' => $orders,
                        'units_sold' => $units,
                        'avg_customers' => max((int) ($row['avg_customers'] ?? 0), (int) ($prevPost?->avg_customers ?? 0)),
                        'gmv' => $gmv,
                        'gpm' => max((int) ($row['gpm'] ?? 0), (int) ($prevPost?->gpm ?? 0)),
                        'ad_spend' => $row['ad_spend'],
                        'source' => 'api',
                        'account_type' => 'official',
                    ]
                );

                $pivot = $this->resolveAnalyticsProductPivot($channel, $productsRaw);
                if ($pivot !== []) {
                    $post->products()->sync($pivot);
                }

                $videoSynced++;
            }
        } catch (Throwable $e) {
            $errors[] = 'Video: '.$e->getMessage();
        }

        if ($errors !== []) {
            $errMsg = implode(' | ', $errors);
            SyncLog::query()->create([
                'channel_id' => $channel->id,
                'direction' => 'inbound',
                'topic' => 'analytics.sync',
                'external_id' => null,
                'status' => 'failed',
                'message' => $errMsg,
                'payload' => ['live_synced' => $liveSynced, 'video_synced' => $videoSynced, 'days' => $days],
                'created_at' => now(),
            ]);

            $this->alerts->report(
                code: 'tiktok.sync_analytics_failed',
                title: 'Sinkron API TikTok Live dan Video gagal',
                message: $errMsg,
                channel: $channel,
                severity: SystemAlert::SEVERITY_WARNING,
                actionHint: 'Pastikan aplikasi TikTok Shop Partner Center memiliki scope Analytics (data.shop_analytics.public.read) dan token masih aktif.',
                actionUrl: '/channels',
                context: ['live_synced' => $liveSynced, 'video_synced' => $videoSynced],
            );

            throw new \RuntimeException($errMsg);
        }

        $channel->update(['last_synced_at' => now()]);
        $this->alerts->resolveByCode('tiktok.sync_analytics_failed', $channel);

        SyncLog::query()->create([
            'channel_id' => $channel->id,
            'direction' => 'inbound',
            'topic' => 'analytics.sync',
            'external_id' => null,
            'status' => 'success',
            'message' => "Sinkron {$liveSynced} sesi Live & {$videoSynced} konten video dari TikTok Shop Analytics API.",
            'payload' => [
                'live_synced' => $liveSynced,
                'video_synced' => $videoSynced,
                'days' => $days,
            ],
            'created_at' => now(),
        ]);

        return ['live_synced' => $liveSynced, 'video_synced' => $videoSynced, 'skipped' => false];
    }

    /**
     * Sapu mundur riwayat Video & LIVE kreator affiliate TikTok (`account_type=AFFILIATE_ACCOUNTS`)
     * dalam potongan jendela 29 hari (aman di bawah batas 30 hari TikTok Analytics API) hingga 12 bulan ke belakang.
     * Menggunakan scope `data.shop_analytics.public.read` yang sudah aktif.
     *
     * @return array{chunks_scanned: int, videos_synced: int, lives_synced: int, oldest_date: string|null, stop_reason: string|null, skipped: bool}
     */
    public function syncTikTokAffiliateHistory(Channel $channel, int $daysBack = 360): array
    {
        if ($channel->code !== ChannelCode::TikTok || ! $this->tiktokAdapter->isConfigured($channel)) {
            return [
                'chunks_scanned' => 0,
                'videos_synced' => 0,
                'lives_synced' => 0,
                'oldest_date' => null,
                'stop_reason' => 'not_configured',
                'skipped' => true,
            ];
        }

        $maxChunks = max(1, min(13, (int) ceil(max(29, $daysBack) / 29)));
        $cursorEnd = now('Asia/Jakarta')->addDay()->startOfDay();
        $chunksScanned = 0;
        $videosSynced = 0;
        $livesSynced = 0;
        $oldestDate = null;
        $stopReason = null;

        for ($i = 0; $i < $maxChunks; $i++) {
            $chunkEnd = $cursorEnd->copy();
            $chunkStart = $chunkEnd->copy()->subDays(29);
            $chunkHadData = false;
            $videoErr = null;
            $liveErr = null;

            // 1) Tarik Video Affiliate pada potongan 29 hari ini
            try {
                $videoRows = $this->tiktokAdapter->fetchVideoPerformance($channel, $chunkStart, $chunkEnd, 'AFFILIATE_ACCOUNTS');
                foreach ($videoRows as $row) {
                    $prevPost = ContentPost::query()
                        ->where('platform', 'tiktok')
                        ->where('external_id', $row['external_id'])
                        ->first(['title', 'url', 'posted_at', 'views', 'likes', 'comments', 'shares', 'product_clicks', 'orders_count', 'units_sold', 'gmv']);

                    $post = ContentPost::query()->updateOrCreate(
                        [
                            'platform' => 'tiktok',
                            'external_id' => $row['external_id'],
                        ],
                        [
                            'title' => $this->bestVideoTitle((string) $row['title'], $prevPost?->title),
                            'url' => $row['url'] ?: $prevPost?->url,
                            'posted_at' => $row['posted_at'] ?: $prevPost?->posted_at,
                            'views' => max((int) $row['views'], (int) ($prevPost?->views ?? 0)),
                            'likes' => max((int) $row['likes'], (int) ($prevPost?->likes ?? 0)),
                            'comments' => max((int) $row['comments'], (int) ($prevPost?->comments ?? 0)),
                            'shares' => max((int) $row['shares'], (int) ($prevPost?->shares ?? 0)),
                            'product_clicks' => max((int) $row['product_clicks'], (int) ($prevPost?->product_clicks ?? 0)),
                            'orders_count' => max((int) $row['orders_count'], (int) ($prevPost?->orders_count ?? 0)),
                            'units_sold' => max((int) $row['units_sold'], (int) ($prevPost?->units_sold ?? 0)),
                            'gmv' => max((int) $row['gmv'], (int) ($prevPost?->gmv ?? 0)),
                            'ad_spend' => (int) ($row['ad_spend'] ?? 0),
                            'source' => 'api',
                            'account_type' => 'affiliate',
                        ]
                    );

                    $pivot = $this->resolveAnalyticsProductPivot($channel, (array) ($row['products'] ?? []));
                    if ($pivot !== []) {
                        $post->products()->sync($pivot);
                    }

                    $videosSynced++;
                    $chunkHadData = true;
                }
            } catch (Throwable $e) {
                $videoErr = $e->getMessage();
            }

            // 2) Tarik LIVE Affiliate pada potongan 29 hari ini
            try {
                $liveRows = $this->tiktokAdapter->fetchLivePerformance($channel, $chunkStart, $chunkEnd, 'AFFILIATE_ACCOUNTS');
                foreach ($liveRows as $row) {
                    $prev = LiveSession::query()->where('platform', 'tiktok')->where('external_id', $row['external_id'])->first([
                        'views_total', 'unique_viewers', 'viewers_total', 'peak_viewers',
                        'likes_count', 'comments_count', 'shares_count', 'orders_count', 'units_sold', 'gmv', 'live_url',
                    ]);
                    $session = LiveSession::query()->updateOrCreate(
                        [
                            'platform' => 'tiktok',
                            'external_id' => $row['external_id'],
                        ],
                        [
                            'host_name' => $row['host_name'],
                            'title' => $row['title'],
                            'live_url' => $row['live_url'] ?: $prev?->live_url,
                            'started_at' => $row['started_at'],
                            'ended_at' => $row['ended_at'],
                            'is_live' => (bool) ($row['is_live'] ?? false),
                            'current_viewers' => (int) ($row['current_viewers'] ?? 0),
                            'last_seen_at' => now(),
                            'views_total' => max((int) $row['views_total'], (int) ($prev?->views_total ?? 0)),
                            'unique_viewers' => max((int) $row['unique_viewers'], (int) ($prev?->unique_viewers ?? 0)),
                            'viewers_total' => max((int) $row['viewers_total'], (int) ($prev?->viewers_total ?? 0)),
                            'peak_viewers' => max((int) $row['peak_viewers'], (int) ($prev?->peak_viewers ?? 0)),
                            'avg_watch_seconds' => $row['avg_watch_seconds'],
                            'new_followers' => $row['new_followers'],
                            'likes_count' => max((int) $row['likes_count'], (int) ($prev?->likes_count ?? 0)),
                            'comments_count' => max((int) $row['comments_count'], (int) ($prev?->comments_count ?? 0)),
                            'shares_count' => max((int) $row['shares_count'], (int) ($prev?->shares_count ?? 0)),
                            'product_clicks' => $row['product_clicks'],
                            'orders_count' => max((int) $row['orders_count'], (int) ($prev?->orders_count ?? 0)),
                            'buyers_count' => $row['buyers_count'],
                            'units_sold' => max((int) $row['units_sold'], (int) ($prev?->units_sold ?? 0)),
                            'gmv' => max((int) $row['gmv'], (int) ($prev?->gmv ?? 0)),
                            'ad_spend' => $row['ad_spend'],
                            'source' => 'api',
                            'account_type' => 'affiliate',
                        ]
                    );

                    $pivot = $this->resolveAnalyticsProductPivot($channel, (array) ($row['products'] ?? []));
                    if ($pivot !== []) {
                        $session->products()->sync($pivot);
                    }

                    $livesSynced++;
                    $chunkHadData = true;
                }
            } catch (Throwable $e) {
                $liveErr = $e->getMessage();
            }

            if ($videoErr !== null && $liveErr !== null && ! $chunkHadData) {
                $stopReason = mb_substr("Chunk {$chunkStart->format('Y-m-d')}..{$chunkEnd->format('Y-m-d')}: {$videoErr}", 0, 260);
                break;
            }

            $chunksScanned++;
            $oldestDate = $chunkStart->format('Y-m-d');
            $cursorEnd = $chunkStart;
        }

        CrmSetting::set('tiktok_affiliate_history_synced_at', now()->toIso8601String());

        SyncLog::query()->create([
            'channel_id' => $channel->id,
            'direction' => 'inbound',
            'topic' => 'analytics.affiliate_history',
            'external_id' => 'tiktok',
            'status' => $chunksScanned > 0 ? 'success' : 'failed',
            'message' => "Backfill riwayat affiliate TikTok selesai ({$chunksScanned} jendela 29h s/d ".($oldestDate ?? '-')."): {$videosSynced} video & {$livesSynced} LIVE affiliate diproses.",
            'payload' => [
                'chunks_scanned' => $chunksScanned,
                'videos_synced' => $videosSynced,
                'lives_synced' => $livesSynced,
                'oldest_date' => $oldestDate,
                'stop_reason' => $stopReason,
            ],
            'created_at' => now(),
        ]);

        return [
            'chunks_scanned' => $chunksScanned,
            'videos_synced' => $videosSynced,
            'lives_synced' => $livesSynced,
            'oldest_date' => $oldestDate,
            'stop_reason' => $stopReason,
            'skipped' => false,
        ];
    }

    /**
     * Sapu mundur riwayat Video & LIVE AKUN RESMI JUNSO (`OFFICIAL_ACCOUNTS` + `MARKETING_ACCOUNTS`)
     * dalam potongan 29 hari non-overlapping (hingga batas retensi ~180 hari TikTok Analytics API),
     * lalu menjumlahkan metrik detail (views, likes, comments, shares, orders, GMV) lintas jendela 59 hari
     * non-overlapping agar angka konten lama `@junsoofficial` 100% akurat dan tidak terpotong 29 hari terakhir saja.
     *
     * @return array{chunks_scanned: int, videos_synced: int, lives_synced: int, oldest_date: string|null, stop_reason: string|null, skipped: bool}
     */
    public function syncTikTokOfficialHistory(Channel $channel, int $daysBack = 360): array
    {
        if ($channel->code !== ChannelCode::TikTok || ! $this->tiktokAdapter->isConfigured($channel)) {
            return [
                'chunks_scanned' => 0,
                'videos_synced' => 0,
                'lives_synced' => 0,
                'oldest_date' => null,
                'stop_reason' => 'not_configured',
                'skipped' => true,
            ];
        }

        $maxChunks = max(1, min(13, (int) ceil(max(29, $daysBack) / 29)));
        $nowEnd = now('Asia/Jakarta')->addDay()->startOfDay();
        $cursorEnd = $nowEnd->copy();
        $chunksScanned = 0;
        $livesSynced = 0;
        $oldestDate = null;
        $stopReason = null;

        /** @var array<string, array<string, mixed>> $videoAgg */
        $videoAgg = [];

        for ($i = 0; $i < $maxChunks; $i++) {
            $chunkEnd = $cursorEnd->copy();
            $chunkStart = $chunkEnd->copy()->subDays(29);
            $chunkHadData = false;
            $videoErr = null;
            $liveErr = null;

            foreach (['OFFICIAL_ACCOUNTS', 'MARKETING_ACCOUNTS'] as $acctType) {
                try {
                    $videoRows = $this->tiktokAdapter->fetchVideoPerformance($channel, $chunkStart, $chunkEnd, $acctType);
                    foreach ($videoRows as $row) {
                        $extId = (string) $row['external_id'];
                        if (! isset($videoAgg[$extId])) {
                            $videoAgg[$extId] = [
                                'row' => $row,
                                'duration_seconds' => (int) ($row['duration_seconds'] ?? 0),
                                'views' => 0,
                                'likes' => 0,
                                'comments' => 0,
                                'shares' => 0,
                                'product_clicks' => 0,
                                'ctr_pct' => 0.0,
                                'orders_count' => 0,
                                'units_sold' => 0,
                                'avg_customers' => 0,
                                'gmv' => 0,
                                'gpm' => 0,
                                'ad_spend' => 0,
                                'products' => [],
                            ];
                        }
                        // Potongan tanggal non-overlapping: jumlahkan metrik lintas jendela!
                        $videoAgg[$extId]['duration_seconds'] = max($videoAgg[$extId]['duration_seconds'], (int) ($row['duration_seconds'] ?? 0));
                        $videoAgg[$extId]['views'] += (int) $row['views'];
                        $videoAgg[$extId]['likes'] += (int) $row['likes'];
                        $videoAgg[$extId]['comments'] += (int) $row['comments'];
                        $videoAgg[$extId]['shares'] += (int) $row['shares'];
                        $videoAgg[$extId]['product_clicks'] += (int) $row['product_clicks'];
                        $videoAgg[$extId]['ctr_pct'] = max($videoAgg[$extId]['ctr_pct'], (float) ($row['ctr_pct'] ?? 0));
                        $videoAgg[$extId]['orders_count'] += (int) $row['orders_count'];
                        $videoAgg[$extId]['units_sold'] += (int) $row['units_sold'];
                        $videoAgg[$extId]['avg_customers'] = max($videoAgg[$extId]['avg_customers'], (int) ($row['avg_customers'] ?? 0));
                        $videoAgg[$extId]['gmv'] += (int) $row['gmv'];
                        $videoAgg[$extId]['gpm'] = max($videoAgg[$extId]['gpm'], (int) ($row['gpm'] ?? 0));
                        $videoAgg[$extId]['ad_spend'] += (int) ($row['ad_spend'] ?? 0);
                        if ($videoAgg[$extId]['products'] === [] && ! empty($row['products'])) {
                            $videoAgg[$extId]['products'] = (array) $row['products'];
                        }
                        if (empty($videoAgg[$extId]['row']['url']) && ! empty($row['url'])) {
                            $videoAgg[$extId]['row']['url'] = $row['url'];
                        }
                        $chunkHadData = true;
                    }
                } catch (Throwable $e) {
                    if ($acctType === 'OFFICIAL_ACCOUNTS') {
                        $videoErr = $e->getMessage();
                    }
                }

                try {
                    $liveRows = $this->tiktokAdapter->fetchLivePerformance($channel, $chunkStart, $chunkEnd, $acctType);
                    foreach ($liveRows as $row) {
                        $prev = LiveSession::query()->where('platform', 'tiktok')->where('external_id', $row['external_id'])->first([
                            'views_total', 'live_impressions', 'enter_room_rate_pct', 'unique_viewers', 'viewers_total',
                            'peak_viewers', 'acu', 'engaged_viewers', 'over_1m_view_rate_pct', 'likes_count', 'comments_count',
                            'comment_rate_pct', 'shares_count', 'product_clicks', 'add_to_cart_count', 'product_impressions',
                            'products_pinned', 'ctr_pct', 'click_to_order_pct', 'ctor_sku_pct', 'order_rate_sku_pct',
                            'payment_rate_pct', 'orders_count', 'main_orders_count', 'created_sku_orders_count', 'buyers_count',
                            'units_sold', 'gmv', 'attributed_gmv', 'watch_gpm', 'show_gpm', 'gmv_per_hour', 'avg_price', 'aov', 'live_url',
                        ]);
                        $session = LiveSession::query()->updateOrCreate(
                            [
                                'platform' => 'tiktok',
                                'external_id' => $row['external_id'],
                            ],
                            [
                                'host_name' => $row['host_name'],
                                'title' => $row['title'],
                                'live_url' => $row['live_url'] ?: $prev?->live_url,
                                'started_at' => $row['started_at'],
                                'ended_at' => $row['ended_at'],
                                'is_live' => (bool) ($row['is_live'] ?? false),
                                'current_viewers' => (int) ($row['current_viewers'] ?? 0),
                                'last_seen_at' => now(),
                                'views_total' => max((int) $row['views_total'], (int) ($prev?->views_total ?? 0)),
                                'live_impressions' => max((int) ($row['live_impressions'] ?? 0), (int) ($prev?->live_impressions ?? 0)),
                                'enter_room_rate_pct' => max((float) ($row['enter_room_rate_pct'] ?? 0), (float) ($prev?->enter_room_rate_pct ?? 0)),
                                'unique_viewers' => max((int) $row['unique_viewers'], (int) ($prev?->unique_viewers ?? 0)),
                                'viewers_total' => max((int) $row['viewers_total'], (int) ($prev?->viewers_total ?? 0)),
                                'peak_viewers' => max((int) $row['peak_viewers'], (int) ($prev?->peak_viewers ?? 0)),
                                'acu' => max((int) ($row['acu'] ?? 0), (int) ($prev?->acu ?? 0)),
                                'engaged_viewers' => max((int) ($row['engaged_viewers'] ?? 0), (int) ($prev?->engaged_viewers ?? 0)),
                                'over_1m_view_rate_pct' => max((float) ($row['over_1m_view_rate_pct'] ?? 0), (float) ($prev?->over_1m_view_rate_pct ?? 0)),
                                'avg_watch_seconds' => $row['avg_watch_seconds'],
                                'new_followers' => $row['new_followers'],
                                'likes_count' => max((int) $row['likes_count'], (int) ($prev?->likes_count ?? 0)),
                                'comments_count' => max((int) $row['comments_count'], (int) ($prev?->comments_count ?? 0)),
                                'comment_rate_pct' => max((float) ($row['comment_rate_pct'] ?? 0), (float) ($prev?->comment_rate_pct ?? 0)),
                                'shares_count' => max((int) $row['shares_count'], (int) ($prev?->shares_count ?? 0)),
                                'product_clicks' => max((int) $row['product_clicks'], (int) ($prev?->product_clicks ?? 0)),
                                'add_to_cart_count' => max((int) ($row['add_to_cart_count'] ?? 0), (int) ($prev?->add_to_cart_count ?? 0)),
                                'product_impressions' => max((int) ($row['product_impressions'] ?? 0), (int) ($prev?->product_impressions ?? 0)),
                                'products_pinned' => max((int) ($row['products_pinned'] ?? 0), (int) ($prev?->products_pinned ?? 0)),
                                'ctr_pct' => max((float) ($row['ctr_pct'] ?? 0), (float) ($prev?->ctr_pct ?? 0)),
                                'click_to_order_pct' => max((float) ($row['click_to_order_pct'] ?? 0), (float) ($prev?->click_to_order_pct ?? 0)),
                                'ctor_sku_pct' => max((float) ($row['ctor_sku_pct'] ?? 0), (float) ($prev?->ctor_sku_pct ?? 0)),
                                'order_rate_sku_pct' => max((float) ($row['order_rate_sku_pct'] ?? 0), (float) ($prev?->order_rate_sku_pct ?? 0)),
                                'payment_rate_pct' => max((float) ($row['payment_rate_pct'] ?? 0), (float) ($prev?->payment_rate_pct ?? 0)),
                                'orders_count' => max((int) $row['orders_count'], (int) ($prev?->orders_count ?? 0)),
                                'main_orders_count' => max((int) ($row['main_orders_count'] ?? 0), (int) ($prev?->main_orders_count ?? 0)),
                                'created_sku_orders_count' => max((int) ($row['created_sku_orders_count'] ?? 0), (int) ($prev?->created_sku_orders_count ?? 0)),
                                'buyers_count' => max((int) $row['buyers_count'], (int) ($prev?->buyers_count ?? 0)),
                                'units_sold' => max((int) $row['units_sold'], (int) ($prev?->units_sold ?? 0)),
                                'gmv' => max((int) $row['gmv'], (int) ($prev?->gmv ?? 0)),
                                'attributed_gmv' => max((int) ($row['attributed_gmv'] ?? 0), (int) ($prev?->attributed_gmv ?? 0)),
                                'watch_gpm' => max((int) ($row['watch_gpm'] ?? 0), (int) ($prev?->watch_gpm ?? 0)),
                                'show_gpm' => max((int) ($row['show_gpm'] ?? 0), (int) ($prev?->show_gpm ?? 0)),
                                'gmv_per_hour' => max((int) ($row['gmv_per_hour'] ?? 0), (int) ($prev?->gmv_per_hour ?? 0)),
                                'avg_price' => max((int) ($row['avg_price'] ?? 0), (int) ($prev?->avg_price ?? 0)),
                                'aov' => max((int) ($row['aov'] ?? 0), (int) ($prev?->aov ?? 0)),
                                'ad_spend' => $row['ad_spend'],
                                'source' => 'api',
                                'account_type' => 'official',
                            ]
                        );

                        $pivot = $this->resolveAnalyticsProductPivot($channel, (array) ($row['products'] ?? []));
                        if ($pivot !== []) {
                            $session->products()->sync($pivot);
                        } elseif ($session->orders_count > 0 || $session->units_sold > 0) {
                            $this->linkLiveProductsFromOrders($session, $channel);
                        }

                        $livesSynced++;
                        $chunkHadData = true;
                    }
                } catch (Throwable $e) {
                    if ($acctType === 'OFFICIAL_ACCOUNTS') {
                        $liveErr = $e->getMessage();
                    }
                }
            }

            if ($videoErr !== null && $liveErr !== null && ! $chunkHadData) {
                $stopReason = mb_substr("Chunk {$chunkStart->format('Y-m-d')}..{$chunkEnd->format('Y-m-d')}: {$videoErr}", 0, 260);
                break;
            }

            $chunksScanned++;
            $oldestDate = $chunkStart->format('Y-m-d');
            $cursorEnd = $chunkStart;
        }

        // Lengkapi detail likes/comments/shares/views setiap video resmi JUNSO lintas jendela 59 hari non-overlapping
        // sejak tanggal unggah (atau batas retensi terlama yang tersedia) sampai hari ini.
        $earliestAllowed = $oldestDate !== null
            ? Carbon::parse($oldestDate, 'Asia/Jakarta')->startOfDay()
            : $nowEnd->copy()->subDays(174);

        $videosSynced = 0;
        $detailBudget = 30;

        foreach ($videoAgg as $extId => $agg) {
            $row = $agg['row'];
            $prevPost = ContentPost::query()
                ->where('platform', 'tiktok')
                ->where('external_id', $extId)
                ->first(['title', 'url', 'posted_at', 'duration_seconds', 'views', 'likes', 'comments', 'shares', 'product_clicks', 'ctr_pct', 'orders_count', 'units_sold', 'avg_customers', 'gmv', 'gpm']);

            $postedAt = $row['posted_at'] ?? $prevPost?->posted_at;
            $productsRaw = $agg['products'];

            $detViews = 0;
            $detLikes = 0;
            $detComments = 0;
            $detShares = 0;
            $detClicks = 0;
            $detOrders = 0;
            $detUnits = 0;
            $detGmv = 0;
            $hasDetail = false;

            // Hemat kuota detail: panggil endpoint detail hanya jika video punya penjualan/GMV, belum punya produk tertaut,
            // atau diunggah dalam 45 hari terakhir (maks 1 jendela untuk video tanpa penjualan, maks 3 jendela untuk video berpenjualan).
            $hasSales = $agg['orders_count'] > 0 || $agg['gmv'] > 0;
            $isRecent = $postedAt instanceof Carbon && $postedAt->gt(now()->subDays(45));
            $needsDetail = ! empty($row['has_real_video_id'])
                && $detailBudget > 0
                && ($hasSales || $isRecent || $prevPost === null);

            if ($needsDetail) {
                $winStart = $hasSales
                    ? ($postedAt instanceof Carbon ? $postedAt->copy()->timezone('Asia/Jakarta')->startOfDay() : $earliestAllowed->copy())
                    : $nowEnd->copy()->subDays(59);
                if ($winStart->lt($earliestAllowed)) {
                    $winStart = $earliestAllowed->copy();
                }

                $maxWins = $hasSales ? 3 : 1;
                $winGuard = 0;
                while ($winStart->lt($nowEnd) && $winGuard < $maxWins && $detailBudget > 0) {
                    $winEnd = $winStart->copy()->addDays(59);
                    if ($winEnd->gt($nowEnd)) {
                        $winEnd = $nowEnd->copy();
                    }
                    $detailBudget--;
                    $winGuard++;

                    $detail = $this->tiktokAdapter->fetchVideoDetail($channel, $extId, $winStart, $winEnd);
                    if ($detail['ok']) {
                        $hasDetail = true;
                        $detViews += (int) $detail['views'];
                        $detLikes += (int) $detail['likes'];
                        $detComments += (int) $detail['comments'];
                        $detShares += (int) $detail['shares'];
                        $detClicks += (int) $detail['product_clicks'];
                        $detOrders += (int) $detail['orders_count'];
                        $detUnits += (int) $detail['units_sold'];
                        $detGmv += (int) $detail['gmv'];
                        if ($productsRaw === [] && $detail['products'] !== []) {
                            $productsRaw = $detail['products'];
                        }
                        if ($detail['posted_at'] !== null) {
                            $postedAt = $detail['posted_at'];
                        }
                        $row = $this->withRealVideoMeta($row, $detail);
                    }

                    $winStart = $winEnd;
                }
            }

            $post = ContentPost::query()->updateOrCreate(
                [
                    'platform' => 'tiktok',
                    'external_id' => $extId,
                ],
                [
                    'title' => $this->bestVideoTitle((string) $row['title'], $prevPost?->title),
                    'url' => $row['url'] ?: $prevPost?->url,
                    'posted_at' => $postedAt,
                    'duration_seconds' => max((int) $agg['duration_seconds'], (int) ($prevPost?->duration_seconds ?? 0)),
                    'views' => max($agg['views'], $hasDetail ? $detViews : 0, (int) ($prevPost?->views ?? 0)),
                    'likes' => max($agg['likes'], $hasDetail ? $detLikes : 0, (int) ($prevPost?->likes ?? 0)),
                    'comments' => max($agg['comments'], $hasDetail ? $detComments : 0, (int) ($prevPost?->comments ?? 0)),
                    'shares' => max($agg['shares'], $hasDetail ? $detShares : 0, (int) ($prevPost?->shares ?? 0)),
                    'product_clicks' => max($agg['product_clicks'], $hasDetail ? $detClicks : 0, (int) ($prevPost?->product_clicks ?? 0)),
                    'ctr_pct' => max((float) $agg['ctr_pct'], (float) ($prevPost?->ctr_pct ?? 0)),
                    'orders_count' => max($agg['orders_count'], $hasDetail ? $detOrders : 0, (int) ($prevPost?->orders_count ?? 0)),
                    'units_sold' => max($agg['units_sold'], $hasDetail ? $detUnits : 0, (int) ($prevPost?->units_sold ?? 0)),
                    'avg_customers' => max((int) $agg['avg_customers'], (int) ($prevPost?->avg_customers ?? 0)),
                    'gmv' => max($agg['gmv'], $hasDetail ? $detGmv : 0, (int) ($prevPost?->gmv ?? 0)),
                    'gpm' => max((int) $agg['gpm'], (int) ($prevPost?->gpm ?? 0)),
                    'ad_spend' => max($agg['ad_spend'], 0),
                    'source' => 'api',
                    'account_type' => 'official',
                ]
            );

            $pivot = $this->resolveAnalyticsProductPivot($channel, $productsRaw);
            if ($pivot !== []) {
                $post->products()->sync($pivot);
            }

            $videosSynced++;
        }

        CrmSetting::set('tiktok_official_history_synced_at', now()->toIso8601String());

        SyncLog::query()->create([
            'channel_id' => $channel->id,
            'direction' => 'inbound',
            'topic' => 'analytics.official_history',
            'external_id' => 'tiktok',
            'status' => $chunksScanned > 0 ? 'success' : 'failed',
            'message' => "Backfill akun resmi JUNSO selesai ({$chunksScanned} jendela 29h s/d ".($oldestDate ?? '-')."): {$videosSynced} video resmi & {$livesSynced} LIVE resmi diperbarui.",
            'payload' => array_filter([
                'chunks_scanned' => $chunksScanned,
                'videos_synced' => $videosSynced,
                'lives_synced' => $livesSynced,
                'oldest_date' => $oldestDate,
                'stop_reason' => $stopReason,
            ], static fn ($v) => $v !== null),
            'created_at' => now(),
        ]);

        return [
            'chunks_scanned' => $chunksScanned,
            'videos_synced' => $videosSynced,
            'lives_synced' => $livesSynced,
            'oldest_date' => $oldestDate,
            'stop_reason' => $stopReason,
            'skipped' => false,
        ];
    }

    /**
     * Tautkan produk terjual asli dari pesanan TikTok Shop (`omnichannel_orders`) yang masuk
     * tepat pada jendela sesi LIVE ketika TikTok Analytics API tidak mengembalikan rincian SKU per LIVE.
     */
    public function linkLiveProductsFromOrders(LiveSession $session, Channel $channel): int
    {
        if ($session->started_at === null) {
            return 0;
        }

        $windowStart = $session->started_at->copy()->subMinutes(5);
        $windowEnd = ($session->ended_at ?? $session->started_at->copy()->addHours(4))->copy()->addMinutes(15);

        $orders = OmnichannelOrder::query()
            ->with('items')
            ->where('channel_id', $channel->id)
            ->where('status_unified', '!=', 'cancelled')
            ->whereBetween('ordered_at', [$windowStart, $windowEnd])
            ->get();

        // Fallback atribusi 24 jam (selaras dengan metrik 24h_live_gmv TikTok) bila order masuk tepat setelah LIVE selesai.
        if ($orders->isEmpty()) {
            $orders = OmnichannelOrder::query()
                ->with('items')
                ->where('channel_id', $channel->id)
                ->where('status_unified', '!=', 'cancelled')
                ->whereBetween('ordered_at', [$windowStart, $windowEnd->copy()->addHours(24)])
                ->get();
        }

        if ($orders->isEmpty()) {
            return 0;
        }

        $pivot = [];
        foreach ($orders as $order) {
            foreach ($order->items as $item) {
                $skuId = $item->master_sku_id;
                if ($skuId === null && $item->sku) {
                    $skuId = MasterSku::query()->whereRaw('LOWER(sku) = ?', [mb_strtolower((string) $item->sku)])->value('id');
                }
                if ($skuId === null) {
                    continue;
                }
                $qty = max(1, (int) $item->qty);
                $pivot[(int) $skuId] = ['units_sold' => ($pivot[(int) $skuId]['units_sold'] ?? 0) + $qty];
            }
        }

        if ($pivot !== []) {
            $session->products()->sync($pivot);
        }

        return count($pivot);
    }

    /**
     * @param  list<array{sku: string, external_product_id: string, units: int}>  $products
     * @return array<int, array{units_sold: int}>
     */
    private function resolveAnalyticsProductPivot(Channel $channel, array $products): array
    {
        $pivot = [];

        foreach ($products as $item) {
            $sku = null;
            if (! empty($item['sku'])) {
                $sku = MasterSku::query()->where('sku', $item['sku'])->first();
            }

            if ($sku === null && ! empty($item['external_product_id'])) {
                $listing = ChannelListing::query()
                    ->where('channel_id', $channel->id)
                    ->where('external_product_id', $item['external_product_id'])
                    ->first();
                $sku = $listing?->masterSku;
            }

            if ($sku !== null) {
                $pivot[$sku->id] = [
                    'units_sold' => ($pivot[$sku->id]['units_sold'] ?? 0) + max(0, (int) ($item['units'] ?? 0)),
                ];
            }
        }

        return $pivot;
    }

    /**
     * Deteksi LIVE yang sedang berjalan dari pesanan TikTok: setiap item pesanan dari
     * ruang LIVE membawa line_items[].room_id = ID sesi LIVE (sama dengan ID di Analytics).
     * Daftar LIVE Analytics tidak punya status "sedang live", jadi pesanan baru adalah
     * bukti nyata paling cepat bahwa LIVE masih berlangsung.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function detectLiveFromOrders(array $rows): void
    {
        $window = now()->subMinutes(LiveMonitorService::ORDER_SIGNAL_MINUTES);
        $signals = [];
        foreach ($rows as $row) {
            if (empty($row['ordered_at'])) {
                continue;
            }
            $orderedAt = Carbon::parse((string) $row['ordered_at']);
            if ($orderedAt->lt($window) || $orderedAt->gt(now()->addMinutes(5))) {
                continue;
            }
            foreach ((array) ($row['raw_payload']['line_items'] ?? []) as $item) {
                $roomId = is_array($item) ? trim((string) ($item['room_id'] ?? '')) : '';
                if (preg_match('/^\d{6,}$/', $roomId) === 1 && (! isset($signals[$roomId]) || $orderedAt->gt($signals[$roomId]))) {
                    $signals[$roomId] = $orderedAt;
                }
            }
        }

        $monitor = app(LiveMonitorService::class);
        foreach ($signals as $roomId => $at) {
            $session = LiveSession::query()->where('platform', 'tiktok')->where('external_id', (string) $roomId)->first();

            // Pesanan dibuat sebelum jam selesai yang sudah tercatat: bukan bukti LIVE masih berjalan.
            if ($session !== null && ! $session->is_live && $session->ended_at !== null && $session->ended_at->gte($at)) {
                continue;
            }

            $isNew = $session === null;
            $wasLive = (bool) $session?->is_live;

            if ($isNew) {
                $session = LiveSession::query()->create([
                    'platform' => 'tiktok',
                    'external_id' => (string) $roomId,
                    'host_name' => 'LIVE TikTok',
                    'title' => 'Terdeteksi dari pesanan masuk (detail menyusul dari TikTok Analytics)',
                    'started_at' => $at,
                    'ended_at' => null,
                    'is_live' => true,
                    'order_signal_at' => $at,
                    'source' => 'api',
                ]);
            } else {
                $session->update([
                    'is_live' => true,
                    'ended_at' => null,
                    'order_signal_at' => $session->order_signal_at !== null && $session->order_signal_at->gt($at) ? $session->order_signal_at : $at,
                ]);
            }

            $monitor->afterSync($session, $wasLive, $isNew);
        }
    }

    /**
     * Video yang belum punya judul/URL asli (judul pengganti "Video TikTok #id").
     *
     * @param  array<string, mixed>  $row
     */
    private function isPlaceholderVideo(array $row, ?ContentPost $prevPost): bool
    {
        $title = (string) ($prevPost?->title ?? $row['title'] ?? '');

        return str_starts_with($title, 'Video TikTok #') || (($prevPost?->url ?? $row['url'] ?? null) === null);
    }

    /** Judul asli yang sudah tersimpan tidak boleh tertimpa judul pengganti. */
    private function bestVideoTitle(string $title, ?string $previous): string
    {
        return str_starts_with($title, 'Video TikTok #') && $previous !== null && $previous !== '' && ! str_starts_with($previous, 'Video TikTok #')
            ? $previous
            : $title;
    }

    /**
     * Pakai judul & URL asli dari detail video TikTok bila daftar video tidak menyertakannya.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $detail
     * @return array<string, mixed>
     */
    private function withRealVideoMeta(array $row, array $detail): array
    {
        if (! empty($detail['title']) && str_starts_with((string) $row['title'], 'Video TikTok #')) {
            $row['title'] = $detail['title'];
        }
        if (empty($row['url']) && ! empty($detail['url'])) {
            $row['url'] = $detail['url'];
        }

        return $row;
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

            $existingOrder = OmnichannelOrder::query()
                ->with('customer')
                ->where('channel_id', $channel->id)
                ->where('external_order_id', (string) $row['external_order_id'])
                ->first();

            $customer = $this->findCustomer($junsoUserId, $phone, $email)
                ?? $existingOrder?->customer;

            $buyerName = trim((string) ($row['buyer_name'] ?? '')) ?: ($customer?->name ?? 'Pelanggan');
            if ($customer === null && $junsoUserId === null && $phone === null && $email === null) {
                $customer = CrmCustomer::query()
                    ->whereNull('junso_user_id')
                    ->whereNull('phone_normalized')
                    ->whereNull('email')
                    ->where('name', $buyerName)
                    ->when(
                        ! empty($row['shipping_city']),
                        fn ($q) => $q->where('city', (string) $row['shipping_city']),
                        fn ($q) => $q->whereNull('city')
                    )
                    ->first();
            }

            $safePhone = $this->resolveUniquePhone($phone ?? $customer?->phone_normalized, $customer?->id);

            $customerPayload = [
                'name' => $buyerName,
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

            // Angka potongan resmi dari Finance API (settlement / estimasi TikTok)
            // tidak boleh tertimpa lagi oleh sinkron pesanan biasa, kecuali pesanan batal.
            $feePayload = [
                'platform_fee' => (int) ($row['platform_fee'] ?? 0),
                'net_payout' => (int) ($row['net_payout'] ?? 0),
                'fee_source' => $row['fee_source'] ?? null,
            ];
            $hasOfficialFee = in_array($existingOrder?->fee_source, OmnichannelOrder::OFFICIAL_FEE_SOURCES, true);
            if ($hasOfficialFee && $statusUnified !== UnifiedOrderStatus::Cancelled) {
                $feePayload = [];
            }

            $order = OmnichannelOrder::query()->updateOrCreate(
                [
                    'channel_id' => $channel->id,
                    'external_order_id' => (string) $row['external_order_id'],
                ],
                $feePayload + [
                    'crm_customer_id' => $customer->id,
                    'order_number' => (string) $row['order_number'],
                    'status_unified' => $statusUnified,
                    'status_raw' => (string) ($row['status_raw'] ?? $statusUnified->value),
                    'subtotal' => (int) ($row['subtotal'] ?? 0),
                    'discount_amount' => (int) ($row['discount_amount'] ?? 0),
                    'shipping_cost' => (int) ($row['shipping_cost'] ?? 0),
                    'gross_amount' => (int) ($row['gross_amount'] ?? 0),
                    'is_sample' => (bool) ($row['is_sample'] ?? false),
                    'voucher_code' => $row['voucher_code'] ?? null,
                    'shipping_provider' => $row['shipping_provider'] ?? null,
                    'shipping_service' => $row['shipping_service'] ?? null,
                    'airwaybill_number' => $row['airwaybill_number'] ?? null,
                    'buyer_name' => (string) ($row['buyer_name'] ?? 'Pelanggan'),
                    'buyer_phone' => $phone ?? ($row['buyer_phone'] ?? null),
                    'shipping_city' => $row['shipping_city'] ?? null,
                    'ordered_at' => Carbon::parse((string) ($row['ordered_at'] ?? now()->toIso8601String()))->utc(),
                    'shipped_at' => isset($row['shipped_at']) ? Carbon::parse((string) $row['shipped_at'])->utc() : null,
                    'completed_at' => isset($row['completed_at']) ? Carbon::parse((string) $row['completed_at'])->utc() : null,
                    'cancelled_at' => isset($row['cancelled_at']) ? Carbon::parse((string) $row['cancelled_at'])->utc() : null,
                    'raw_payload' => $row['raw_payload'] ?? $row,
                ]
            );

            $items = (array) ($row['items'] ?? []);
            if ($items !== []) {
                // Pertahankan pemetaan master_sku_id manual yang sudah ada sebelum item diperbarui.
                $existingLinksBySku = $order->items()
                    ->whereNotNull('master_sku_id')
                    ->pluck('master_sku_id', 'sku')
                    ->all();

                $order->items()->delete();
                foreach ($items as $item) {
                    $skuCode = trim((string) ($item['sku'] ?? ''));
                    $masterSkuId = $existingLinksBySku[$skuCode] ?? null;
                    if ($masterSkuId === null && $skuCode !== '') {
                        $listingSkuId = ChannelListing::query()
                            ->where('channel_id', $channel->id)
                            ->where('external_sku', $skuCode)
                            ->whereNotNull('master_sku_id')
                            ->value('master_sku_id');
                        if ($listingSkuId !== null) {
                            $masterSkuId = (int) $listingSkuId;
                        } else {
                            $masterSku = MasterSku::query()
                                ->whereRaw('LOWER(sku) = ?', [strtolower($skuCode)])
                                ->orWhereRaw('LOWER(accurate_code) = ?', [strtolower($skuCode)])
                                ->first();
                            $masterSkuId = $masterSku?->id;
                        }
                    }

                    $unitPrice = (int) ($item['unit_price'] ?? $item['price'] ?? 0);
                    $qty = max(1, (int) ($item['qty'] ?? 1));
                    $lineTotal = (int) ($item['line_total'] ?? ($unitPrice * $qty));

                    $order->items()->create([
                        'master_sku_id' => $masterSkuId,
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
        if ($order !== null) {
            $order->wasRecentlyCreated = $result['order']->wasRecentlyCreated;
            // Kirim event konversi Purchase server-side ke Meta Pixel CAPI bila pesanan website junso.id lunas.
            if ($channel->code === ChannelCode::WebJunso && ! app()->runningUnitTests()) {
                try {
                    app(MetaConversionsService::class)->sendOrderPurchase($order);
                } catch (Throwable) {
                    // CAPI tidak boleh mengganggu sinkronisasi pesanan utama.
                }
            }
        }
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
            if (in_array($event, ['ping', 'ping.test', 'webhook.test'], true)) {
                $message = 'Webhook uji coba dari junso.id berhasil diterima.';
            } elseif (in_array($event, ['order.created', 'order.paid', 'order.updated', 'order.cancelled'], true)) {
                if (isset($data['order']) && is_array($data['order'])) {
                    $normalized = $this->webAdapter->normalizeOrder($data['order']);
                    $saved = $this->upsertNormalizedOrder($webChannel, $normalized);
                    $this->notifyNewOrders($webChannel, $this->isFreshNewOrder($saved) ? [$saved] : []);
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

            $this->notifyWebAdminEvent($event, $data);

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
     * Hal yang perlu ditindak di admin junso.id masuk ke lonceng Owner dan Administrator.
     *
     * @param  array<string, mixed>  $data
     */
    private function notifyWebAdminEvent(string $event, array $data): void
    {
        $status = (string) ($data['status'] ?? '');
        if ($event === 'order.updated' && $status === 'menunggu_verifikasi') {
            $number = trim((string) ($data['order_number'] ?? ''));
            $message = 'Bukti transfer masuk'.($number !== '' ? " untuk pesanan #{$number}" : '').'. Cek lalu terima atau tolak pembayarannya.';
            $link = '/website-admin?tab=pesanan&status=menunggu_verifikasi';
        } elseif ($event === 'membership.updated' && $status === 'pending') {
            $message = 'Pendaftaran Skin Club baru menunggu persetujuan.';
            $link = '/website-admin?tab=skin-club&status=pending';
        } else {
            return;
        }

        foreach ([UserRole::Owner, UserRole::Administrator] as $role) {
            app(ActivityService::class)->record(null, 'Website junso.id', $message, null, $link, null, $role, 'website-admin.incoming');
        }
    }

    /** Pesanan yang benar-benar baru masuk: baru dibuat, tidak batal, dipesan dalam 24 jam terakhir. */
    private function isFreshNewOrder(OmnichannelOrder $order): bool
    {
        return $order->wasRecentlyCreated
            && $order->status_unified !== UnifiedOrderStatus::Cancelled
            && $order->ordered_at !== null
            && $order->ordered_at->gte(now()->subDay());
    }

    /**
     * Satu notifikasi lonceng per sekali sinkron, supaya lonceng tidak banjir.
     *
     * @param  list<OmnichannelOrder>  $orders
     */
    private function notifyNewOrders(Channel $channel, array $orders): void
    {
        if ($orders === []) {
            return;
        }

        $count = count($orders);
        if ($count === 1) {
            $order = $orders[0];
            $order->loadMissing('items');
            $qty = (int) $order->items->sum('qty');
            $first = $order->items->first()?->product_name;
            $detail = $qty > 0 ? " · {$qty} barang".($first ? ", {$first}" : '') : '';
            $message = "Pesanan baru #{$order->order_number} dari {$channel->name}{$detail}";
        } else {
            $numbers = collect($orders)->take(3)->map(fn (OmnichannelOrder $o): string => '#'.$o->order_number)->implode(', ');
            $rest = $count > 3 ? ' dan '.($count - 3).' lainnya' : '';
            $message = "{$count} pesanan baru dari {$channel->name}: {$numbers}{$rest}";
        }

        app(ActivityService::class)->record(null, 'Pesanan', $message, null, '/orders', null, null, 'orders.incoming');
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
                        // Harga jual boleh dilihat semua peran; modal/HPP tidak ada di sini.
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
            'failed_logs_24h' => $webChannel !== null
                ? SyncLog::query()
                    ->where('channel_id', $webChannel->id)
                    ->where('created_at', '>=', now()->subDay())
                    ->where('status', 'failed')
                    ->count()
                : 0,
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

    /** SKU yang dijual di website junso.id memakai berat dari website sebagai acuan. */
    private function hasWebListing(int $masterSkuId): bool
    {
        return ChannelListing::query()
            ->where('master_sku_id', $masterSkuId)
            ->whereHas('channel', fn ($q) => $q->where('code', ChannelCode::WebJunso->value))
            ->exists();
    }
}
