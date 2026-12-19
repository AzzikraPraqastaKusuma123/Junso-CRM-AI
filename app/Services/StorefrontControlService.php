<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\ChannelPromotion;
use App\Models\MasterSku;
use App\Models\SyncLog;
use App\Models\User;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\Channels\WebsiteJunsoAdapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Pusat kendali toko online (TikTok Shop, Shopee, Website junso.id) dari halaman Gudang:
 * - Update & dorong stok per listing toko
 * - Update & dorong harga jual per toko + status aktif/sinkron
 * - Buat, dorong, dan akhiri promo / diskon lintas toko
 */
class StorefrontControlService
{
    /** @var list<string> */
    public const ONLINE_CODES = [
        ChannelCode::TikTok->value,
        ChannelCode::Shopee->value,
        ChannelCode::WebJunso->value,
    ];

    public function __construct(
        private readonly OmnichannelSyncService $sync,
        private readonly TikTokShopAdapter $tiktok,
        private readonly ShopeeAdapter $shopee,
        private readonly WebsiteJunsoAdapter $web,
    ) {}

    public function isChannelConfigured(Channel $channel): bool
    {
        return match ($channel->code) {
            ChannelCode::TikTok => $this->tiktok->isConfigured($channel),
            ChannelCode::Shopee => $this->shopee->isConfigured($channel),
            ChannelCode::WebJunso => $this->web->isConfigured($channel),
            default => false,
        };
    }

    /**
     * Ringkasan toko online, seluruh listing produk, dan daftar promo untuk tab Toko Online & Promo.
     *
     * @return array<string, mixed>
     */
    public function buildOverview(): array
    {
        $this->sync->ensureDefaultChannels();

        $channels = Channel::query()
            ->whereIn('code', self::ONLINE_CODES)
            ->orderByRaw("CASE code WHEN 'tiktok' THEN 1 WHEN 'shopee' THEN 2 WHEN 'web_junso' THEN 3 ELSE 4 END")
            ->get();

        $channelIds = $channels->pluck('id')->all();

        $listings = ChannelListing::query()
            ->with([
                'channel:id,code,name,shop_name',
                'masterSku:id,sku,name,price,stock_on_hand,safety_buffer,is_bundle,is_sellable,is_active',
                'masterSku.bundleItems.component:id,sku,stock_on_hand',
            ])
            ->whereIn('channel_id', $channelIds)
            ->orderBy('channel_id')
            ->orderBy('master_sku_id')
            ->get();

        $promotions = ChannelPromotion::query()
            ->with(['channel:id,code,name', 'creator:id,name'])
            ->whereIn('channel_id', $channelIds)
            ->latest('id')
            ->limit(50)
            ->get();

        $now = now();

        $channelCards = $channels->map(function (Channel $ch) use ($listings, $promotions, $now): array {
            $chListings = $listings->where('channel_id', $ch->id);
            $chPromos = $promotions->where('channel_id', $ch->id);
            $activePromos = $chPromos->filter(function (ChannelPromotion $p) use ($now): bool {
                if (! in_array($p->status, [ChannelPromotion::STATUS_ACTIVE, ChannelPromotion::STATUS_SCHEDULED], true)) {
                    return false;
                }

                return $p->ends_at === null || $p->ends_at->greaterThan($now);
            })->count();

            return [
                'id' => $ch->id,
                'code' => $ch->code->value,
                'name' => $ch->name,
                'shop_name' => $ch->shop_name,
                'connected' => $this->isChannelConfigured($ch),
                'external_shop_id' => $ch->external_shop_id,
                'listings_count' => $chListings->count(),
                'synced_stock_total' => (int) $chListings->sum(fn (ChannelListing $l): int => (int) ($l->last_synced_stock ?? 0)),
                'active_promos_count' => $activePromos,
                'last_synced_at' => $ch->last_synced_at?->toIso8601String(),
            ];
        })->values()->all();

        $listingRows = $listings->map(function (ChannelListing $l): array {
            $sku = $l->masterSku;
            $effective = $sku ? $sku->effectiveStock() : 0;
            $available = $sku ? max(0, $effective - $sku->safety_buffer) : 0;
            $normalPrice = (int) ($l->channel_price ?? $sku?->price ?? 0);

            return [
                'id' => $l->id,
                'channel_id' => $l->channel_id,
                'channel_code' => $l->channel?->code->value ?? '',
                'channel_name' => $l->channel?->name ?? '',
                'master_sku_id' => $l->master_sku_id,
                'sku' => $sku?->sku ?? $l->external_sku,
                'master_name' => $sku?->name ?? $l->external_name ?? '-',
                'external_product_id' => $l->external_product_id,
                'external_variant_id' => $l->external_variant_id,
                'external_sku' => $l->external_sku,
                'external_name' => $l->external_name,
                'master_price' => (int) ($sku?->price ?? 0),
                'channel_price' => $normalPrice,
                'promo_price' => $l->promo_price !== null ? (int) $l->promo_price : null,
                'warehouse_available_stock' => $available,
                'last_synced_stock' => $l->last_synced_stock,
                'sync_stock' => (bool) $l->sync_stock,
                'is_active' => (bool) ($l->is_active ?? true),
                'last_synced_at' => $l->last_synced_at?->toIso8601String(),
            ];
        })->values()->all();

        $promoRows = $promotions->map(function (ChannelPromotion $p) use ($now): array {
            $effectiveStatus = $p->status;
            if ($effectiveStatus === ChannelPromotion::STATUS_SCHEDULED && $p->starts_at && $p->starts_at->lessThanOrEqualTo($now)) {
                $effectiveStatus = ChannelPromotion::STATUS_ACTIVE;
            }
            if (in_array($effectiveStatus, [ChannelPromotion::STATUS_ACTIVE, ChannelPromotion::STATUS_SCHEDULED], true)
                && $p->ends_at && $p->ends_at->lessThanOrEqualTo($now)) {
                $effectiveStatus = ChannelPromotion::STATUS_ENDED;
            }

            return [
                'id' => $p->id,
                'channel_id' => $p->channel_id,
                'channel_code' => $p->channel?->code->value ?? '',
                'channel_name' => $p->channel?->name ?? '',
                'title' => $p->title,
                'promo_type' => $p->promo_type,
                'discount_percent' => $p->discount_percent,
                'purchase_limit' => $p->purchase_limit,
                'starts_at' => $p->starts_at?->setTimezone('Asia/Jakarta')->toIso8601String(),
                'ends_at' => $p->ends_at?->setTimezone('Asia/Jakarta')->toIso8601String(),
                'status' => $effectiveStatus,
                'external_promo_id' => $p->external_promo_id,
                'items' => is_array($p->items_json) ? $p->items_json : [],
                'last_sync_status' => $p->last_sync_status,
                'last_sync_message' => $p->last_sync_message,
                'last_synced_at' => $p->last_synced_at?->toIso8601String(),
                'created_by_name' => $p->creator?->name,
                'created_at' => $p->created_at?->toIso8601String(),
            ];
        })->values()->all();

        $sellableSkus = MasterSku::query()
            ->where('is_active', true)
            ->where('is_sellable', true)
            ->orderBy('name')
            ->get(['id', 'sku', 'name', 'price', 'stock_on_hand'])
            ->map(fn (MasterSku $s): array => [
                'id' => $s->id,
                'sku' => $s->sku,
                'name' => $s->name,
                'price' => (int) $s->price,
                'stock_on_hand' => (int) $s->stock_on_hand,
            ])
            ->values()
            ->all();

        return [
            'channels' => $channelCards,
            'listings' => $listingRows,
            'promotions' => $promoRows,
            'sellable_skus' => $sellableSkus,
        ];
    }

    /**
     * Dorong perubahan stok untuk satu listing langsung ke toko online (TikTok / Shopee / Website junso.id).
     *
     * @return array{ok: bool, pushed: bool, message: string}
     */
    public function updateListingStock(ChannelListing $listing, int $stock, ?bool $syncStock = null): array
    {
        $listing->loadMissing(['channel', 'masterSku']);
        $channel = $listing->channel;
        $stock = max(0, $stock);

        if (! $channel || ! in_array($channel->code->value, self::ONLINE_CODES, true)) {
            return ['ok' => false, 'pushed' => false, 'message' => 'Listing ini bukan berasal dari toko online yang didukung.'];
        }

        if ($syncStock !== null) {
            $listing->sync_stock = $syncStock;
            $listing->save();
        }

        if (! $this->isChannelConfigured($channel)) {
            return [
                'ok' => false,
                'pushed' => false,
                'message' => "API {$channel->name} belum terhubung. Lengkapi API Key di halaman Setelan agar stok dapat didorong otomatis.",
            ];
        }

        $pushed = match ($channel->code) {
            ChannelCode::TikTok => $this->tiktok->pushStock($channel, $listing, $stock),
            ChannelCode::Shopee => $this->shopee->pushStock($channel, $listing, $stock),
            ChannelCode::WebJunso => $this->web->pushStock($channel, $listing, $stock),
            default => false,
        };

        if ($pushed) {
            $listing->update([
                'last_synced_stock' => $stock,
                'last_synced_at' => now(),
            ]);
        }

        $skuLabel = $listing->masterSku?->sku ?: $listing->external_sku;
        $message = $pushed
            ? "Stok {$skuLabel} di {$channel->name} berhasil diperbarui menjadi {$stock} pcs."
            : "Gagal mendorong stok {$skuLabel} ke {$channel->name}. Pastikan ID produk/varian dan izin API toko sudah aktif.";

        $this->recordSyncLog($channel, 'storefront.stock', (string) $listing->id, $pushed ? 'success' : 'failed', $message, [
            'listing_id' => $listing->id,
            'sku' => $skuLabel,
            'stock' => $stock,
        ]);

        return ['ok' => $pushed, 'pushed' => $pushed, 'message' => $message];
    }

    /**
     * Ubah harga jual (dan status aktif / sinkron stok) listing di CRM lalu dorong ke API toko online.
     *
     * @return array{ok: bool, pushed: bool, message: string}
     */
    public function updateListingPrice(
        ChannelListing $listing,
        int $price,
        ?bool $isActive = null,
        ?bool $syncStock = null,
    ): array {
        $listing->loadMissing(['channel', 'masterSku']);
        $channel = $listing->channel;
        $price = max(100, $price);

        if (! $channel || ! in_array($channel->code->value, self::ONLINE_CODES, true)) {
            return ['ok' => false, 'pushed' => false, 'message' => 'Listing ini bukan berasal dari toko online yang didukung.'];
        }

        $updates = ['channel_price' => $price];
        if ($isActive !== null) {
            $updates['is_active'] = $isActive;
        }
        if ($syncStock !== null) {
            $updates['sync_stock'] = $syncStock;
        }
        $listing->update($updates);

        $skuLabel = $listing->masterSku?->sku ?: $listing->external_sku;
        $formatted = 'Rp '.number_format($price, 0, ',', '.');

        if (! $this->isChannelConfigured($channel)) {
            $msg = "Harga {$skuLabel} disimpan di CRM ({$formatted}). Sambungkan API {$channel->name} di Setelan untuk kirim langsung ke toko.";
            $this->recordSyncLog($channel, 'storefront.price', (string) $listing->id, 'skipped', $msg, [
                'listing_id' => $listing->id,
                'price' => $price,
            ]);

            return ['ok' => true, 'pushed' => false, 'message' => $msg];
        }

        $res = match ($channel->code) {
            ChannelCode::TikTok => $this->tiktok->pushPrice($channel, $listing, $price),
            ChannelCode::Shopee => $this->shopee->pushPrice($channel, $listing, $price),
            ChannelCode::WebJunso => $this->web->pushPrice($channel, $listing, $price, $isActive),
            default => ['ok' => false, 'message' => 'Kanal tidak didukung.'],
        };

        if ($res['ok']) {
            $listing->update(['last_synced_at' => now()]);
        }

        $finalMessage = $res['ok']
            ? "Harga {$skuLabel} di {$channel->name} diperbarui menjadi {$formatted}."
            : "Harga disimpan di CRM ({$formatted}), namun {$channel->name} menolak update: {$res['message']}";

        $this->recordSyncLog($channel, 'storefront.price', (string) $listing->id, $res['ok'] ? 'success' : 'failed', $finalMessage, [
            'listing_id' => $listing->id,
            'sku' => $skuLabel,
            'price' => $price,
            'is_active' => $isActive,
        ]);

        return ['ok' => $res['ok'], 'pushed' => $res['ok'], 'message' => $finalMessage];
    }

    /**
     * Buat promo / diskon untuk satu atau lebih toko online sekaligus.
     *
     * @param  array{
     *   title: string,
     *   channel_codes: list<string>,
     *   promo_type: string,
     *   discount_percent: int|null,
     *   purchase_limit: int,
     *   starts_at: Carbon,
     *   ends_at: Carbon,
     *   push_now: bool,
     *   items: list<array{master_sku_id: int, promo_price?: int|null, quantity_limit?: int|null}>
     * }  $payload
     * @return array{ok: bool, created_count: int, pushed_count: int, failed_count: int, messages: list<string>}
     */
    public function createPromotions(array $payload, ?User $actor = null): array
    {
        $this->sync->ensureDefaultChannels();

        $codes = array_values(array_intersect(self::ONLINE_CODES, $payload['channel_codes']));
        if ($codes === []) {
            return [
                'ok' => false,
                'created_count' => 0,
                'pushed_count' => 0,
                'failed_count' => 1,
                'messages' => ['Pilih minimal satu toko online (TikTok Shop, Shopee, atau Website junso.id).'],
            ];
        }

        $channels = Channel::query()->whereIn('code', $codes)->get()->keyBy(fn (Channel $c): string => $c->code->value);
        $itemConfigs = [];
        foreach ($payload['items'] as $row) {
            $skuId = (int) ($row['master_sku_id'] ?? 0);
            if ($skuId > 0) {
                $itemConfigs[$skuId] = [
                    'master_sku_id' => $skuId,
                    'promo_price' => isset($row['promo_price']) && $row['promo_price'] !== null && (int) $row['promo_price'] > 0
                        ? (int) $row['promo_price']
                        : null,
                    'quantity_limit' => isset($row['quantity_limit']) && $row['quantity_limit'] !== null && (int) $row['quantity_limit'] > 0
                        ? (int) $row['quantity_limit']
                        : 0,
                ];
            }
        }

        $skuIds = array_keys($itemConfigs);
        $skus = MasterSku::query()->whereIn('id', $skuIds)->get()->keyBy('id');

        $createdCount = 0;
        $pushedCount = 0;
        $failedCount = 0;
        $messages = [];

        foreach ($codes as $code) {
            /** @var Channel|null $channel */
            $channel = $channels->get($code);
            if (! $channel) {
                continue;
            }

            $listings = ChannelListing::query()
                ->where('channel_id', $channel->id)
                ->whereIn('master_sku_id', $skuIds)
                ->get();

            if ($listings->isEmpty()) {
                $failedCount++;
                $messages[] = "{$channel->name}: belum ada produk tertaut untuk SKU yang dipilih.";

                continue;
            }

            $promoItems = [];
            foreach ($listings as $listing) {
                $cfg = $itemConfigs[$listing->master_sku_id] ?? null;
                $sku = $skus->get($listing->master_sku_id);
                if (! $cfg || ! $sku) {
                    continue;
                }

                $originalPrice = max(100, (int) ($listing->channel_price ?: $sku->price ?: 100));
                $discountPercent = $payload['discount_percent'];

                if ($payload['promo_type'] === ChannelPromotion::TYPE_PERCENTAGE && $discountPercent !== null && $discountPercent > 0) {
                    $promoPrice = max(100, (int) round($originalPrice * (100 - $discountPercent) / 100));
                } elseif ($cfg['promo_price'] !== null) {
                    $promoPrice = max(100, $cfg['promo_price']);
                    $discountPercent = $originalPrice > $promoPrice
                        ? (int) round((($originalPrice - $promoPrice) / $originalPrice) * 100)
                        : null;
                } elseif ($discountPercent !== null && $discountPercent > 0) {
                    $promoPrice = max(100, (int) round($originalPrice * (100 - $discountPercent) / 100));
                } else {
                    $promoPrice = max(100, (int) round($originalPrice * 0.9));
                    $discountPercent = 10;
                }

                $promoItems[] = [
                    'listing_id' => $listing->id,
                    'master_sku_id' => $sku->id,
                    'sku' => $sku->sku,
                    'name' => $sku->name,
                    'external_product_id' => (string) $listing->external_product_id,
                    'external_variant_id' => (string) $listing->external_variant_id,
                    'external_sku' => (string) ($listing->external_sku ?: $sku->sku),
                    'original_price' => $originalPrice,
                    'promo_price' => $promoPrice,
                    'discount_percent' => $discountPercent,
                    'quantity_limit' => (int) $cfg['quantity_limit'],
                    'purchase_limit' => (int) $payload['purchase_limit'],
                ];
            }

            if ($promoItems === []) {
                $failedCount++;
                $messages[] = "{$channel->name}: tidak ada item valid untuk dibuatkan promo.";

                continue;
            }

            $promotion = ChannelPromotion::query()->create([
                'channel_id' => $channel->id,
                'title' => trim($payload['title']),
                'promo_type' => $payload['promo_type'],
                'discount_percent' => $payload['discount_percent'],
                'purchase_limit' => max(0, (int) $payload['purchase_limit']),
                'starts_at' => $payload['starts_at'],
                'ends_at' => $payload['ends_at'],
                'status' => ChannelPromotion::STATUS_DRAFT,
                'items_json' => $promoItems,
                'last_sync_status' => 'pending',
                'last_sync_message' => 'Promo tersimpan di CRM.',
                'created_by' => $actor?->id,
            ]);
            $createdCount++;

            if ($payload['push_now']) {
                $pushRes = $this->pushPromotion($promotion);
                if ($pushRes['ok']) {
                    $pushedCount++;
                    $messages[] = "{$channel->name}: {$pushRes['message']}";
                } else {
                    $failedCount++;
                    $messages[] = "{$channel->name}: {$pushRes['message']}";
                }
            } else {
                $messages[] = "{$channel->name}: promo disimpan sebagai draf di CRM.";
            }
        }

        return [
            'ok' => $createdCount > 0 && ($pushedCount > 0 || ! $payload['push_now']),
            'created_count' => $createdCount,
            'pushed_count' => $pushedCount,
            'failed_count' => $failedCount,
            'messages' => $messages,
        ];
    }

    /**
     * Dorong promo yang sudah tersimpan ke API resmi TikTok Shop / Shopee / Website junso.id.
     *
     * @return array{ok: bool, message: string}
     */
    public function pushPromotion(ChannelPromotion $promotion): array
    {
        $promotion->loadMissing('channel');
        $channel = $promotion->channel;

        if (! $channel || ! in_array($channel->code->value, self::ONLINE_CODES, true)) {
            return ['ok' => false, 'message' => 'Kanal promo tidak valid.'];
        }

        $items = is_array($promotion->items_json) ? $promotion->items_json : [];
        if ($items === []) {
            return ['ok' => false, 'message' => 'Daftar produk pada promo ini kosong.'];
        }

        if (! $this->isChannelConfigured($channel)) {
            $msg = "Disimpan sebagai draf — API {$channel->name} belum tersambung. Lengkapi API di Setelan lalu klik Dorong ke Toko.";
            $promotion->update([
                'status' => ChannelPromotion::STATUS_DRAFT,
                'last_sync_status' => 'pending',
                'last_sync_message' => $msg,
            ]);

            return ['ok' => false, 'message' => $msg];
        }

        $startsAt = $promotion->starts_at ?? now();
        $endsAt = $promotion->ends_at ?? $startsAt->copy()->addDays(7);

        $res = match ($channel->code) {
            ChannelCode::TikTok => $this->tiktok->createDiscountPromotion(
                $channel,
                $promotion->title,
                $promotion->promo_type,
                $startsAt,
                $endsAt,
                $items,
            ),
            ChannelCode::Shopee => $this->shopee->createDiscountPromotion(
                $channel,
                $promotion->title,
                $startsAt,
                $endsAt,
                $items,
            ),
            ChannelCode::WebJunso => $this->web->applyPromotionPrices(
                $promotion->title,
                $items,
                false,
            ),
            default => ['ok' => false, 'external_id' => null, 'message' => 'Kanal tidak didukung.'],
        };

        $now = now();

        DB::transaction(function () use ($promotion, $res, $startsAt, $now, $items): void {
            if ($res['ok']) {
                $promotion->update([
                    'external_promo_id' => $res['external_id'] ?: $promotion->external_promo_id,
                    'status' => $startsAt->greaterThan($now) ? ChannelPromotion::STATUS_SCHEDULED : ChannelPromotion::STATUS_ACTIVE,
                    'last_sync_status' => 'success',
                    'last_sync_message' => $res['message'],
                    'last_synced_at' => now(),
                ]);

                foreach ($items as $item) {
                    $listingId = (int) ($item['listing_id'] ?? 0);
                    $promoPrice = (int) ($item['promo_price'] ?? 0);
                    if ($listingId > 0 && $promoPrice > 0) {
                        ChannelListing::query()->whereKey($listingId)->update([
                            'promo_price' => $promoPrice,
                        ]);
                    }
                }
            } else {
                $promotion->update([
                    'external_promo_id' => $res['external_id'] ?: $promotion->external_promo_id,
                    'status' => ChannelPromotion::STATUS_SYNC_FAILED,
                    'last_sync_status' => 'failed',
                    'last_sync_message' => $res['message'],
                    'last_synced_at' => now(),
                ]);
            }
        });

        $this->recordSyncLog(
            $channel,
            'storefront.promotion.push',
            (string) $promotion->id,
            $res['ok'] ? 'success' : 'failed',
            $res['message'],
            ['promotion_id' => $promotion->id, 'title' => $promotion->title, 'external_id' => $res['external_id']],
        );

        return ['ok' => $res['ok'], 'message' => $res['message']];
    }

    /**
     * Akhiri promo di toko online (TikTok / Shopee / Website junso.id) dan kembalikan harga normal.
     *
     * @return array{ok: bool, message: string}
     */
    public function endPromotion(ChannelPromotion $promotion): array
    {
        $promotion->loadMissing('channel');
        $channel = $promotion->channel;
        $items = is_array($promotion->items_json) ? $promotion->items_json : [];

        if (! $channel) {
            return ['ok' => false, 'message' => 'Kanal promo tidak ditemukan.'];
        }

        $remoteOk = true;
        $message = 'Promo diakhiri di CRM.';

        $hasRemote = trim((string) $promotion->external_promo_id) !== '' && $this->isChannelConfigured($channel);
        if ($hasRemote) {
            $res = match ($channel->code) {
                ChannelCode::TikTok => $this->tiktok->endDiscountPromotion($channel, (string) $promotion->external_promo_id),
                ChannelCode::Shopee => $this->shopee->endDiscountPromotion($channel, (string) $promotion->external_promo_id),
                ChannelCode::WebJunso => $this->web->applyPromotionPrices($promotion->title, $items, true),
                default => ['ok' => true, 'message' => 'Promo diakhiri di CRM.'],
            };
            $remoteOk = (bool) ($res['ok'] ?? false);
            $message = (string) ($res['message'] ?? $message);
        }

        DB::transaction(function () use ($promotion, $remoteOk, $message, $items): void {
            $promotion->update([
                'status' => ChannelPromotion::STATUS_ENDED,
                'ends_at' => $promotion->ends_at && $promotion->ends_at->isFuture() ? now() : $promotion->ends_at,
                'last_sync_status' => $remoteOk ? 'success' : 'failed',
                'last_sync_message' => $message,
                'last_synced_at' => now(),
            ]);

            $listingIds = array_values(array_filter(array_map(
                fn (array $item): int => (int) ($item['listing_id'] ?? 0),
                $items,
            )));

            if ($listingIds !== []) {
                ChannelListing::query()
                    ->whereIn('id', $listingIds)
                    ->update(['promo_price' => null]);
            }
        });

        $this->recordSyncLog(
            $channel,
            'storefront.promotion.end',
            (string) $promotion->id,
            $remoteOk ? 'success' : 'failed',
            $message,
            ['promotion_id' => $promotion->id, 'external_id' => $promotion->external_promo_id],
        );

        return ['ok' => $remoteOk, 'message' => $message];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function recordSyncLog(
        Channel $channel,
        string $topic,
        string $externalId,
        string $status,
        string $message,
        array $payload = [],
    ): void {
        SyncLog::query()->create([
            'channel_id' => $channel->id,
            'direction' => 'outbound',
            'topic' => $topic,
            'external_id' => $externalId,
            'status' => $status,
            'message' => mb_substr($message, 0, 500),
            'payload' => $payload,
            'created_at' => now(),
        ]);
    }
}
