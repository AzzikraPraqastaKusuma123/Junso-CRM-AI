<?php

namespace App\Services\Channels;

use App\Contracts\MarketplaceChannelInterface;
use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\OmnichannelOrder;
use App\Services\CrmSettingsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Adapter TikTok Shop Partner API v2 (OAuth, HMAC-SHA256 Signer, Stok, Order, Resi, Analytics).
 */
class TikTokShopAdapter implements MarketplaceChannelInterface
{
    /** Batas aman jumlah halaman per sinkronisasi (100 item/halaman). */
    private const MAX_PAGES = 30;

    /** @var array<string, mixed> */
    private array $lastAnalyticsRawSample = [];

    public function __construct(private readonly CrmSettingsService $settings) {}

    /**
     * Contoh payload mentah terakhir dari Analytics API untuk verifikasi pemetaan kolom.
     *
     * @return array<string, mixed>
     */
    public function lastAnalyticsRawSample(): array
    {
        return $this->lastAnalyticsRawSample;
    }

    public function code(): ChannelCode
    {
        return ChannelCode::TikTok;
    }

    public function isConfigured(Channel $channel): bool
    {
        $appKey = (string) $this->settings->get('tiktok_app_key');
        $appSecret = (string) $this->settings->get('tiktok_app_secret');

        return $appKey !== '' && $appSecret !== '' && (string) $channel->access_token !== '' && (string) $channel->external_shop_id !== '';
    }

    /**
     * URL otorisasi seller. Partner Center versi baru memakai Service ID
     * (services.tiktokshop.com/open/authorize?service_id=...). Bila Service ID
     * belum diisi, gunakan format lama berbasis app_key sebagai cadangan.
     */
    public function authorizationUrl(string $state): ?string
    {
        $appKey = (string) $this->settings->get('tiktok_app_key');
        $serviceId = (string) $this->settings->get('tiktok_service_id');

        if ($serviceId !== '') {
            return 'https://services.tiktokshop.com/open/authorize?'.http_build_query([
                'service_id' => $serviceId,
                'state' => $state,
            ]);
        }

        if ($appKey === '') {
            return null;
        }

        return $this->authHost().'/oauth/authorize?'.http_build_query([
            'app_key' => $appKey,
            'state' => $state,
        ]);
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function refreshAccessToken(Channel $channel): array
    {
        $appKey = (string) $this->settings->get('tiktok_app_key');
        $secret = (string) $this->settings->get('tiktok_app_secret');
        $refreshToken = (string) $channel->refresh_token;

        if ($appKey === '' || $secret === '' || $refreshToken === '') {
            return ['ok' => false, 'message' => 'Refresh token TikTok Shop belum tersedia. Sambungkan ulang akun TikTok Shop.'];
        }

        try {
            $res = Http::timeout(15)->get($this->authHost().'/api/v2/token/refresh', [
                'app_key' => $appKey,
                'app_secret' => $secret,
                'refresh_token' => $refreshToken,
                'grant_type' => 'refresh_token',
            ])->json();

            $tokenData = (array) ($res['data'] ?? []);
            if (empty($tokenData['access_token'])) {
                return [
                    'ok' => false,
                    'message' => 'Refresh token TikTok Shop gagal: '.(string) ($res['message'] ?? 'Access token tidak tersedia.'),
                ];
            }

            $creds = is_array($channel->credentials) ? $channel->credentials : [];
            if (isset($tokenData['granted_scopes']) && is_array($tokenData['granted_scopes'])) {
                $creds['granted_scopes'] = array_values(array_map('strval', $tokenData['granted_scopes']));
            }

            $channel->update([
                'access_token' => (string) $tokenData['access_token'],
                'refresh_token' => (string) ($tokenData['refresh_token'] ?? $refreshToken),
                'token_expires_at' => isset($tokenData['access_token_expire_in'])
                    ? Carbon::createFromTimestamp((int) $tokenData['access_token_expire_in'])
                    : now()->addDays(7),
                'credentials' => $creds,
            ]);

            return ['ok' => true, 'message' => 'Access token TikTok Shop berhasil diperbarui.'];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Gagal memperbarui token TikTok Shop: '.$e->getMessage()];
        }
    }

    /**
     * Refresh otomatis bila token akan kedaluwarsa dalam 1 jam.
     *
     * @return array{ok: bool, message: string}|null
     */
    public function ensureFreshToken(Channel $channel): ?array
    {
        if ((string) $channel->refresh_token === '' || $channel->token_expires_at === null) {
            return null;
        }

        if ($channel->token_expires_at->gt(now()->addHour())) {
            return null;
        }

        return $this->refreshAccessToken($channel);
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function exchangeAuthCode(Channel $channel, string $code): array
    {
        $appKey = (string) $this->settings->get('tiktok_app_key');
        $secret = (string) $this->settings->get('tiktok_app_secret');

        if ($appKey === '' || $secret === '') {
            return ['ok' => false, 'message' => 'App Key / App Secret TikTok Shop belum diisi di Setelan API.'];
        }

        try {
            $res = Http::timeout(15)->get($this->authHost().'/api/v2/token/get', [
                'app_key' => $appKey,
                'app_secret' => $secret,
                'auth_code' => $code,
                'grant_type' => 'authorized_code',
            ])->json();

            $tokenData = (array) ($res['data'] ?? []);
            if (empty($tokenData['access_token'])) {
                return [
                    'ok' => false,
                    'message' => 'OAuth TikTok Shop gagal: '.(string) ($res['message'] ?? 'Access token tidak tersedia.'),
                ];
            }

            $channel->access_token = (string) $tokenData['access_token'];
            $channel->refresh_token = (string) ($tokenData['refresh_token'] ?? '');
            $channel->token_expires_at = isset($tokenData['access_token_expire_in'])
                ? Carbon::createFromTimestamp((int) $tokenData['access_token_expire_in'])
                : null;
            $channel->mode = 'live';
            $channel->is_active = true;

            $creds = is_array($channel->credentials) ? $channel->credentials : [];
            if (isset($tokenData['granted_scopes']) && is_array($tokenData['granted_scopes'])) {
                $creds['granted_scopes'] = array_values(array_map('strval', $tokenData['granted_scopes']));
            }
            $creds['authorized_at'] = now()->toIso8601String();
            $channel->credentials = $creds;

            $shopsRes = $this->callApi($channel, 'GET', '/authorization/202309/shops', [], null, false);
            $firstShop = $shopsRes['data']['shops'][0] ?? null;
            if (is_array($firstShop)) {
                $channel->external_shop_id = (string) ($firstShop['id'] ?? $channel->external_shop_id);
                $channel->shop_name = (string) ($firstShop['name'] ?? $channel->shop_name);
                if (! empty($firstShop['cipher'])) {
                    $creds['shop_cipher'] = (string) $firstShop['cipher'];
                }
                $channel->credentials = $creds;
            }

            $channel->save();

            return ['ok' => true, 'message' => 'Akun TikTok Shop berhasil terhubung.'];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Gagal menghubungi OAuth TikTok Shop: '.$e->getMessage()];
        }
    }

    public function testConnection(Channel $channel): array
    {
        if (! $this->isConfigured($channel)) {
            return [
                'ok' => false,
                'unconfigured' => true,
                'mode' => 'live',
                'message' => 'Akun TikTok Shop belum terhubung. Lengkapi App Key dan App Secret di Setelan API lalu klik Sambungkan Akun TikTok Shop.',
            ];
        }

        try {
            $res = $this->callApi($channel, 'GET', '/authorization/202309/shops', [], null, false);

            return [
                'ok' => ((int) ($res['code'] ?? -1)) === 0,
                'mode' => (string) $this->settings->get('tiktok_env'),
                'message' => ((int) ($res['code'] ?? -1)) === 0
                    ? 'Terhubung ke TikTok Shop: '.($res['data']['shops'][0]['name'] ?? $channel->external_shop_id)
                    : 'TikTok Shop error: '.($res['message'] ?? 'Unknown'),
                'details' => $res,
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'mode' => 'live', 'message' => $e->getMessage()];
        }
    }

    public function fetchProducts(Channel $channel): array
    {
        if (! $this->isConfigured($channel)) {
            return [];
        }

        $products = $this->searchAllPages($channel, '/product/202309/products/search', ['status' => 'ACTIVATE'], 'products');
        $items = [];

        foreach ($products as $product) {
            foreach ((array) ($product['skus'] ?? []) as $sku) {
                $stock = array_sum(array_column((array) ($sku['inventory'] ?? []), 'quantity'));

                $items[] = [
                    'external_product_id' => (string) $product['id'],
                    'external_variant_id' => (string) $sku['id'],
                    'external_sku' => (string) ($sku['seller_sku'] ?? ''),
                    'name' => (string) ($product['title'] ?? ''),
                    'product_name' => (string) ($product['title'] ?? ''),
                    'variant_name' => null,
                    'category_name' => null,
                    'image_url' => null,
                    'price' => (int) round((float) ($sku['price']['tax_exclusive_price'] ?? 0)),
                    'weight_grams' => $this->productPackageWeightGrams($channel, (string) $product['id']),
                    'stock' => (int) $stock,
                    'is_active' => ($product['status'] ?? '') === 'ACTIVATE',
                    'junso_variant_id' => null,
                ];
            }
        }

        return $items;
    }

    /**
     * Berat paket resmi produk (detail produk 202309 `package_weight`). 0 = tidak diketahui.
     * Disimpan di cache 24 jam agar sinkron produk berkala tidak memanggil detail berulang.
     */
    public function productPackageWeightGrams(Channel $channel, string $productId): int
    {
        if ($productId === '') {
            return 0;
        }

        $key = 'tiktok:product_weight:'.$channel->id.':'.$productId;
        $cached = Cache::get($key);
        if (is_int($cached)) {
            return $cached;
        }

        try {
            $res = $this->callApi($channel, 'GET', '/product/202309/products/'.$productId);
        } catch (Throwable) {
            return 0;
        }
        if ((int) ($res['code'] ?? -1) !== 0) {
            return 0;
        }

        $grams = self::weightToGrams((array) ($res['data']['package_weight'] ?? []));
        Cache::put($key, $grams, now()->addDay());

        return $grams;
    }

    /**
     * @param  array<string, mixed>  $weight  {value: "0.35", unit: "KILOGRAM"}
     */
    public static function weightToGrams(array $weight): int
    {
        $value = (float) ($weight['value'] ?? 0);
        if ($value <= 0) {
            return 0;
        }

        return (int) round(match (strtoupper((string) ($weight['unit'] ?? 'KILOGRAM'))) {
            'GRAM' => $value,
            'POUND' => $value * 453.59237,
            'OUNCE' => $value * 28.349523125,
            default => $value * 1000,
        });
    }

    public function fetchOrders(Channel $channel, ?Carbon $since = null): array
    {
        if (! $this->isConfigured($channel)) {
            return [];
        }

        // Bila penarikan penuh ($since === null), kosongkan update_time_ge agar TikTok Shop
        // mengembalikan seluruh riwayat pesanan sejak awal toko.
        $body = ['update_time_lt' => time()];
        if ($since !== null) {
            $body['update_time_ge'] = $since->timestamp;
        }

        $orders = $this->searchAllPages($channel, '/order/202309/orders/search', $body, 'orders');

        return array_map(
            fn (array $row): array => $this->normalizeOrder($row),
            $orders
        );
    }

    public function pushStock(Channel $channel, ChannelListing $listing, int $availableStock): bool
    {
        if (! $this->hasWarehouseCredentials($channel)) {
            return false;
        }

        $productId = trim((string) $listing->external_product_id);
        $variantId = trim((string) $listing->external_variant_id);
        if ($productId === '' || $variantId === '' || preg_match('/^(TIKTOK|SHOPEE)-\d+$/i', $productId)) {
            return false;
        }

        $inventoryRow = ['quantity' => max(0, $availableStock)];
        $warehouseId = trim((string) $this->settings->get('tiktok_warehouse_id'));
        if ($warehouseId !== '') {
            $inventoryRow['warehouse_id'] = $warehouseId;
        }

        [$appKey, $secret] = $this->warehouseKeyPair();
        $res = $this->callApi(
            $channel,
            'POST',
            '/product/202309/products/'.rawurlencode($productId).'/inventory/update',
            [],
            [
                'skus' => [[
                    'id' => $variantId,
                    'inventory' => [$inventoryRow],
                ]],
            ],
            true,
            $appKey,
            $secret,
        );

        return ((int) ($res['code'] ?? -1)) === 0;
    }

    /**
     * Perbarui harga jual reguler SKU di TikTok Shop (`POST /product/202309/products/{product_id}/prices/update`).
     *
     * @return array{ok: bool, message: string}
     */
    public function pushPrice(Channel $channel, ChannelListing $listing, int $price): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'message' => 'Koneksi API TikTok Shop belum aktif.'];
        }

        $productId = trim((string) $listing->external_product_id);
        $variantId = trim((string) $listing->external_variant_id);
        if ($productId === '' || $variantId === '' || preg_match('/^(TIKTOK|SHOPEE)-\d+$/i', $productId)) {
            return ['ok' => false, 'message' => 'Listing belum memiliki product_id / sku_id resmi TikTok Shop.'];
        }

        try {
            $res = $this->callApi(
                $channel,
                'POST',
                '/product/202309/products/'.rawurlencode($productId).'/prices/update',
                [],
                [
                    'skus' => [[
                        'id' => $variantId,
                        'price' => [
                            'currency' => 'IDR',
                            'amount' => (string) max(100, $price),
                            'sale_price' => (string) max(100, $price),
                        ],
                    ]],
                ],
                true,
            );
            $code = (int) ($res['code'] ?? -1);
            if ($code === 0) {
                return ['ok' => true, 'message' => 'Harga berhasil diperbarui di TikTok Shop.'];
            }

            return ['ok' => false, 'message' => 'TikTok Shop menolak update harga [code '.$code.']: '.(string) ($res['message'] ?? 'Unknown')];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Gagal kirim harga ke TikTok Shop: '.$e->getMessage()];
        }
    }

    /**
     * Buat campaign diskon/promo di TikTok Shop Promotion API (`202309`):
     * 1) `POST /promotion/202309/activities`
     * 2) `PUT /promotion/202309/activities/{activity_id}/products`
     *
     * @param  list<array{external_product_id: string, external_variant_id: string, promo_price: int, discount_percent: int|null, quantity_limit: int, purchase_limit: int}>  $items
     * @return array{ok: bool, external_id: string|null, message: string}
     */
    public function createDiscountPromotion(
        Channel $channel,
        string $title,
        string $promoType,
        Carbon $startsAt,
        Carbon $endsAt,
        array $items,
    ): array {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'external_id' => null, 'message' => 'Koneksi API TikTok Shop belum aktif.'];
        }

        $activityType = match ($promoType) {
            'flash_sale' => 'FLASHSALE',
            'percentage' => 'DIRECT_DISCOUNT',
            default => 'FIXED_PRICE',
        };

        try {
            $createRes = $this->callApi(
                $channel,
                'POST',
                '/promotion/202309/activities',
                [],
                [
                    'title' => mb_substr(trim($title), 0, 50),
                    'activity_type' => $activityType,
                    'product_level' => 'VARIATION',
                    'begin_time' => $startsAt->timestamp,
                    'end_time' => $endsAt->timestamp,
                ],
                true,
            );

            $code = (int) ($createRes['code'] ?? -1);
            $activityId = trim((string) ($createRes['data']['activity_id'] ?? ''));
            if ($code !== 0 || $activityId === '') {
                return [
                    'ok' => false,
                    'external_id' => null,
                    'message' => 'TikTok Shop menolak pembuatan promo [code '.$code.']: '.(string) ($createRes['message'] ?? 'Unknown'),
                ];
            }

            $grouped = [];
            foreach ($items as $item) {
                $pid = trim((string) ($item['external_product_id'] ?? ''));
                $vid = trim((string) ($item['external_variant_id'] ?? ''));
                if ($pid === '' || $vid === '' || preg_match('/^(TIKTOK|SHOPEE)-\d+$/i', $pid)) {
                    continue;
                }
                $skuPayload = [
                    'id' => $vid,
                    'quantity_limit' => (int) ($item['quantity_limit'] ?? -1) > 0 ? (int) $item['quantity_limit'] : -1,
                    'quantity_per_user' => (int) ($item['purchase_limit'] ?? -1) > 0 ? (int) $item['purchase_limit'] : -1,
                ];
                if ($activityType === 'DIRECT_DISCOUNT' && ($item['discount_percent'] ?? 0) > 0) {
                    $skuPayload['discount'] = (string) min(90, max(1, (int) $item['discount_percent']));
                } else {
                    $skuPayload['activity_price_amount'] = (string) max(100, (int) $item['promo_price']);
                }
                $grouped[$pid][] = $skuPayload;
            }

            if ($grouped !== []) {
                $productsPayload = [];
                foreach ($grouped as $pid => $skus) {
                    $productsPayload[] = [
                        'id' => (string) $pid,
                        'skus' => $skus,
                    ];
                }

                $attachRes = $this->callApi(
                    $channel,
                    'PUT',
                    '/promotion/202309/activities/'.rawurlencode($activityId).'/products',
                    [],
                    [
                        'activity_id' => $activityId,
                        'products' => $productsPayload,
                    ],
                    true,
                );
                $attachCode = (int) ($attachRes['code'] ?? -1);
                if ($attachCode !== 0) {
                    return [
                        'ok' => false,
                        'external_id' => $activityId,
                        'message' => 'Promo TikTok dibuat (ID '.$activityId.'), tetapi gagal menautkan produk [code '.$attachCode.']: '.(string) ($attachRes['message'] ?? 'Unknown'),
                    ];
                }
            }

            return [
                'ok' => true,
                'external_id' => $activityId,
                'message' => 'Promo aktif di TikTok Shop (Activity ID: '.$activityId.').',
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'external_id' => null, 'message' => 'Gagal kirim promo ke TikTok Shop: '.$e->getMessage()];
        }
    }

    /**
     * Nonaktifkan promo TikTok Shop (`POST /promotion/202309/activities/{activity_id}/deactivate`).
     *
     * @return array{ok: bool, message: string}
     */
    public function endDiscountPromotion(Channel $channel, string $activityId): array
    {
        if (! $this->isConfigured($channel) || trim($activityId) === '') {
            return ['ok' => false, 'message' => 'Koneksi API TikTok Shop belum aktif atau Activity ID kosong.'];
        }

        try {
            $res = $this->callApi(
                $channel,
                'POST',
                '/promotion/202309/activities/'.rawurlencode(trim($activityId)).'/deactivate',
                [],
                [],
                true,
            );
            $code = (int) ($res['code'] ?? -1);
            if ($code === 0) {
                return ['ok' => true, 'message' => 'Promo berhasil dihentikan di TikTok Shop.'];
            }

            return ['ok' => false, 'message' => 'TikTok Shop gagal menghentikan promo [code '.$code.']: '.(string) ($res['message'] ?? 'Unknown')];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Gagal menghentikan promo TikTok Shop: '.$e->getMessage()];
        }
    }

    /**
     * Tarik daftar gudang toko dari TikTok Shop Logistics API (`GET /logistics/202309/warehouses`).
     *
     * @return array{ok: bool, scope_missing: bool, message: string, warehouses: list<array{id: string, name: string, type: string, effect_status: string, is_default: bool}>}
     */
    public function fetchWarehouses(Channel $channel): array
    {
        if (! $this->hasWarehouseCredentials($channel)) {
            return [
                'ok' => false,
                'scope_missing' => false,
                'message' => 'App Key/Secret atau koneksi akun TikTok Shop belum aktif. Simpan API Key lalu sambungkan akun TikTok Shop di Kanal & Toko.',
                'warehouses' => [],
            ];
        }

        try {
            [$appKey, $secret] = $this->warehouseKeyPair();
            $res = $this->callApi($channel, 'GET', '/logistics/202309/warehouses', [], null, true, $appKey, $secret);
            $code = (int) ($res['code'] ?? -1);
            $msg = (string) ($res['message'] ?? 'Unknown');

            if ($code !== 0) {
                $lower = strtolower($msg);
                $scopeMissing = in_array($code, [105002, 105005, 36009004, 403], true)
                    || str_contains($lower, 'scope')
                    || str_contains($lower, 'permission')
                    || str_contains($lower, 'authorized');

                return [
                    'ok' => false,
                    'scope_missing' => $scopeMissing,
                    'message' => $scopeMissing
                        ? "Izin Logistics Basic (seller.logistics) belum aktif pada aplikasi TikTok Shop [code {$code}: {$msg}]."
                        : "TikTok Shop menolak ambil gudang [code {$code}: {$msg}].",
                    'warehouses' => [],
                ];
            }

            $list = [];
            foreach ((array) ($res['data']['warehouses'] ?? []) as $row) {
                $id = trim((string) ($row['id'] ?? ''));
                if ($id === '') {
                    continue;
                }
                $list[] = [
                    'id' => $id,
                    'name' => trim((string) ($row['name'] ?? 'Gudang TikTok')) ?: 'Gudang TikTok',
                    'type' => (string) ($row['type'] ?? 'SALES_WAREHOUSE'),
                    'effect_status' => (string) ($row['effect_status'] ?? 'ENABLED'),
                    'is_default' => (bool) ($row['is_default'] ?? false),
                ];
            }

            return [
                'ok' => true,
                'scope_missing' => false,
                'message' => count($list) > 0
                    ? 'Berhasil menarik '.count($list).' gudang dari TikTok Shop.'
                    : 'Terhubung ke TikTok Shop, tetapi belum ada gudang aktif.',
                'warehouses' => $list,
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'scope_missing' => false,
                'message' => 'Gagal menghubungi API Gudang TikTok Shop: '.$e->getMessage(),
                'warehouses' => [],
            ];
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function warehouseKeyPair(): array
    {
        $whKey = trim((string) $this->settings->get('tiktok_warehouse_app_key'));
        $whSecret = trim((string) $this->settings->get('tiktok_warehouse_app_secret'));

        return [
            $whKey !== '' ? $whKey : trim((string) $this->settings->get('tiktok_app_key')),
            $whSecret !== '' ? $whSecret : trim((string) $this->settings->get('tiktok_app_secret')),
        ];
    }

    private function hasWarehouseCredentials(Channel $channel): bool
    {
        [$appKey, $secret] = $this->warehouseKeyPair();

        return $appKey !== '' && $secret !== '' && (string) $channel->access_token !== '' && (string) $channel->external_shop_id !== '';
    }

    public function shipOrder(Channel $channel, OmnichannelOrder $order, array $options = []): array
    {
        if (! $this->isConfigured($channel)) {
            return [
                'ok' => false,
                'airwaybill' => null,
                'message' => 'Akun TikTok Shop belum terhubung ke API resmi.',
            ];
        }

        $packageId = $order->raw_payload['packages'][0]['id'] ?? null;
        if (! is_string($packageId) || $packageId === '') {
            return ['ok' => false, 'airwaybill' => null, 'message' => 'Package ID TikTok tidak ditemukan pada payload order.'];
        }

        $res = $this->callApi($channel, 'POST', '/fulfillment/202309/packages/'.urlencode($packageId).'/ship', [], [
            'handover_method' => $options['handover_method'] ?? 'PICKUP',
        ]);

        return [
            'ok' => ((int) ($res['code'] ?? -1)) === 0,
            'airwaybill' => $order->airwaybill_number,
            'message' => ((int) ($res['code'] ?? -1)) === 0 ? 'Paket TikTok Shop dijadwalkan untuk pickup.' : (string) ($res['message'] ?? 'Gagal'),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function normalizeOrder(array $row): array
    {
        $raw = (string) ($row['status'] ?? $row['order_status'] ?? 'UNPAID');
        $unified = match ($raw) {
            'UNPAID', 'ON_HOLD' => UnifiedOrderStatus::Unpaid,
            'AWAITING_SHIPMENT' => UnifiedOrderStatus::ReadyToShip,
            'AWAITING_COLLECTION' => UnifiedOrderStatus::Processing,
            'IN_TRANSIT', 'PARTIALLY_SHIPPING' => UnifiedOrderStatus::Shipped,
            'DELIVERED', 'COMPLETED' => UnifiedOrderStatus::Completed,
            'CANCELLED' => UnifiedOrderStatus::Cancelled,
            default => UnifiedOrderStatus::Processing,
        };

        $itemBuckets = [];
        $subtotal = 0;
        foreach ((array) ($row['line_items'] ?? []) as $item) {
            $price = (int) round((float) ($item['sale_price'] ?? $item['original_price'] ?? 0));
            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $sku = trim((string) ($item['seller_sku'] ?? ''));
            if ($sku === '' && ! empty($item['product_id']) && ! empty($item['sku_id'])) {
                $sku = 'TIKTOK-'.$item['product_id'].'-'.$item['sku_id'];
            }
            $key = $sku !== '' ? $sku : (string) ($item['sku_id'] ?? $item['product_name'] ?? uniqid('tts_', true));

            if (! isset($itemBuckets[$key])) {
                $itemBuckets[$key] = [
                    'sku' => $sku,
                    'product_name' => (string) ($item['product_name'] ?? ''),
                    'variant_name' => $item['sku_name'] ?? null,
                    'qty' => 0,
                    'unit_price' => $price,
                    'line_total' => 0,
                ];
            }

            $itemBuckets[$key]['qty'] += $qty;
            $itemBuckets[$key]['line_total'] += $price * $qty;
            $subtotal += $price * $qty;
        }
        $items = array_values($itemBuckets);

        $payment = (array) ($row['payment'] ?? []);
        $total = (int) round((float) ($payment['total_amount'] ?? $subtotal));
        $discount = isset($payment['seller_discount']) || isset($payment['platform_discount'])
            ? (int) round((float) ($payment['seller_discount'] ?? 0) + (float) ($payment['platform_discount'] ?? 0))
            : max(0, $subtotal - $total);
        $cancelled = $unified === UnifiedOrderStatus::Cancelled;

        // Potongan TikTok (komisi, biaya layanan, ongkir, pajak) TIDAK ditebak:
        // angka resmi diambil terpisah dari Finance API (lihat TikTokFinanceSyncService).
        // Sampai angka itu ada, net_payout = total dan fee_source = pending.

        return [
            'external_order_id' => (string) $row['id'],
            'order_number' => (string) $row['id'],
            'status_unified' => $unified,
            'status_raw' => $raw,
            'subtotal' => $subtotal,
            'discount_amount' => $discount,
            'platform_fee' => 0,
            'shipping_cost' => (int) round((float) ($payment['shipping_fee'] ?? 0)),
            'gross_amount' => $total,
            'net_payout' => $cancelled ? 0 : $total,
            'fee_source' => $cancelled ? 'none' : 'pending',
            'is_sample' => (bool) ($row['is_sample_order'] ?? false),
            'shipping_provider' => 'tiktok',
            'shipping_service' => $row['shipping_provider'] ?? null,
            'airwaybill_number' => $row['tracking_number'] ?? null,
            'buyer_name' => trim((string) ($row['recipient_address']['name'] ?? '')) ?: 'Pembeli TikTok Shop',
            'buyer_phone' => $row['recipient_address']['phone_number'] ?? null,
            'shipping_city' => $this->districtName((array) ($row['recipient_address']['district_info'] ?? []), 'L2'),
            'ordered_at' => isset($row['create_time']) ? Carbon::createFromTimestamp((int) $row['create_time'])->toIso8601String() : now()->toIso8601String(),
            'items' => $items,
            'raw_payload' => $row,
        ];
    }

    /**
     * Nama wilayah pada level tertentu (L0 negara, L1 provinsi, L2 kota/kabupaten,
     * L3 kecamatan, L4 kelurahan) dari recipient_address.district_info.
     *
     * @param  array<int, mixed>  $districts
     */
    private function districtName(array $districts, string $level): ?string
    {
        foreach ($districts as $district) {
            if (is_array($district) && strtoupper((string) ($district['address_level'] ?? '')) === $level) {
                $name = trim((string) ($district['address_name'] ?? ''));

                return $name !== '' ? $name : null;
            }
        }

        $index = (int) substr($level, 1);
        $name = trim((string) ($districts[$index]['address_name'] ?? ''));

        return $name !== '' ? $name : null;
    }

    /**
     * Tarik performa sesi TikTok LIVE dari TikTok Shop Analytics API
     * (membutuhkan scope `data.shop_analytics.public.read` pada aplikasi Partner Center).
     * Versi 202509 dipensiunkan TikTok (kode 36009034), jadi memakai 202609 dengan
     * account_type OFFICIAL_ACCOUNTS, MARKETING_ACCOUNTS, atau AFFILIATE_ACCOUNTS.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchLivePerformance(Channel $channel, ?Carbon $start = null, ?Carbon $end = null, string $accountType = 'ALL'): array
    {
        if (! $this->isConfigured($channel)) {
            return [];
        }

        [$from, $to] = $this->clampAnalyticsWindow($start, $end, 7, 29);

        $rows = $this->fetchAnalyticsPages(
            $channel,
            '/analytics/202609/shop_lives/performance',
            [
                'start_date_ge' => $from->format('Y-m-d'),
                'end_date_lt' => $to->format('Y-m-d'),
                'account_type' => $accountType,
                'currency' => 'LOCAL',
                // Versi 202609 menolak sort_field gmv; TikTok menyarankan tanpa sort_field.
            ],
            ['live_stream_sessions', 'live_performance_list', 'shop_lives', 'lives', 'list']
        );

        if (isset($rows[0]) && is_array($rows[0])) {
            $this->lastAnalyticsRawSample['live'] = $this->summarizeRawRow($rows[0]);
        }

        return array_values(array_filter(array_map(
            fn (array $row): ?array => $this->normalizeLiveSession($row),
            $rows
        )));
    }

    /**
     * Tarik performa konten video TikTok Shop dari TikTok Shop Analytics API
     * (membutuhkan scope `data.shop_analytics.public.read` pada aplikasi Partner Center).
     *
     * @return list<array<string, mixed>>
     */
    public function fetchVideoPerformance(Channel $channel, ?Carbon $start = null, ?Carbon $end = null, string $accountType = 'ALL'): array
    {
        if (! $this->isConfigured($channel)) {
            return [];
        }

        [$from, $to] = $this->clampAnalyticsWindow($start, $end, 29, 29);

        $rows = $this->fetchAnalyticsPages(
            $channel,
            '/analytics/202605/shop_videos/performance',
            [
                'start_date_ge' => $from->format('Y-m-d'),
                'end_date_lt' => $to->format('Y-m-d'),
                'account_type' => $accountType,
                'currency' => 'LOCAL',
                'sort_field' => 'views',
                'sort_order' => 'DESC',
            ],
            ['videos', 'shop_videos', 'list']
        );

        if (isset($rows[0]) && is_array($rows[0])) {
            $this->lastAnalyticsRawSample['video'] = $this->summarizeRawRow($rows[0]);
        }

        return array_values(array_filter(array_map(
            fn (array $row): ?array => $this->normalizeVideoPost($row),
            $rows
        )));
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    public function normalizeLiveSession(array $row): ?array
    {
        $extId = trim((string) ($row['id'] ?? $row['live_id'] ?? $row['room_id'] ?? $row['session_id'] ?? ''));
        $host = trim((string) ($row['host_name'] ?? $row['creator_name'] ?? $row['username'] ?? $row['account_name'] ?? 'Host TikTok'));
        if ($host === '') {
            $host = 'Host TikTok';
        }

        $startedAt = $this->parseTikTokTime($row['start_time'] ?? $row['started_at'] ?? $row['launch_time'] ?? $row['created_at'] ?? null);
        if ($startedAt === null) {
            return null;
        }

        $endedAt = $this->parseTikTokTime($row['end_time'] ?? $row['ended_at'] ?? $row['finish_time'] ?? null);
        $durationSec = (int) ($row['duration_seconds'] ?? $row['duration'] ?? 0);

        // Sesi yang masih berjalan hanya bila TikTok menyatakannya eksplisit; sesi berjalan
        // tidak diberi jam selesai tebakan. Batas 12 jam mencegah status macet.
        $statusRaw = strtoupper(trim((string) ($row['status'] ?? $row['live_status'] ?? $row['room_status'] ?? '')));
        $isLive = (in_array($statusRaw, ['LIVE', 'LIVING', 'ONGOING', 'IN_PROGRESS', 'STREAMING'], true)
            || filter_var($row['is_live'] ?? false, FILTER_VALIDATE_BOOLEAN))
            && $startedAt->gt(now()->subHours(12));
        if ($isLive) {
            $endedAt = null;
        } elseif ($endedAt === null || $endedAt->lte($startedAt)) {
            $endedAt = $startedAt->copy()->addSeconds($durationSec > 0 ? $durationSec : 3600);
        }

        if ($extId === '') {
            $extId = 'live_'.$startedAt->timestamp.'_'.substr(md5($host.($row['title'] ?? '')), 0, 8);
        }

        $sources = $this->analyticsMetricSources($row);

        $viewsTotal = $this->pickInt($sources, ['views', 'live_views', 'room_views', 'total_views', 'viewers', 'total_viewers', 'impressions']);
        $uniqueViewers = $this->pickInt($sources, ['unique_visitors', 'unique_viewers', 'uv', 'room_users', 'viewers', 'total_viewers']);
        $viewersTotal = $uniqueViewers > 0 ? $uniqueViewers : $viewsTotal;
        if ($viewsTotal === 0 && $uniqueViewers > 0) {
            $viewsTotal = $uniqueViewers;
        }

        $productClicks = $this->pickInt($sources, ['product_clicks', 'live_product_clicks', 'sku_clicks', 'click_count', 'anchor_clicks']);
        $ordersCount = $this->pickInt($sources, ['sku_orders', 'created_sku_orders', 'live_orders', 'orders', 'orders_count', 'paid_orders']);
        $buyersCount = $this->pickInt($sources, ['buyers', 'customers', 'paying_users', 'buyers_count', 'unique_buyers']);
        $unitsSold = $this->pickInt($sources, ['units_sold', 'items_sold', 'sales_volume', 'sold_items']);

        $liveUrl = trim((string) ($row['live_url'] ?? $row['room_url'] ?? ''));
        $username = ltrim(trim((string) ($row['username'] ?? '')), '@');
        if ($liveUrl === '' && $username !== '' && preg_match('/^[A-Za-z0-9._]{2,40}$/', $username) === 1) {
            $liveUrl = 'https://www.tiktok.com/@'.$username.'/live';
        }

        return [
            'external_id' => mb_substr($extId, 0, 120),
            'has_real_room_id' => ! str_starts_with($extId, 'live_'),
            'host_name' => mb_substr($host, 0, 120),
            'title' => isset($row['title']) || isset($row['room_title'])
                ? mb_substr((string) ($row['title'] ?? $row['room_title']), 0, 180)
                : null,
            'started_at' => $startedAt,
            'ended_at' => $endedAt,
            'is_live' => $isLive,
            'current_viewers' => $isLive ? $this->pickInt($sources, ['current_viewers', 'online_viewers', 'concurrent_viewers', 'ccu']) : 0,
            'live_url' => $liveUrl !== '' ? mb_substr($liveUrl, 0, 500) : null,
            'views_total' => $viewsTotal,
            'unique_viewers' => $uniqueViewers,
            'viewers_total' => $viewersTotal,
            'peak_viewers' => $this->pickInt($sources, ['peak_viewers', 'max_concurrent_viewers', 'pcu', 'pcv', 'max_viewers', 'acuv', 'avg_concurrent_viewers']),
            'avg_watch_seconds' => (int) round($this->pickFloat($sources, ['avg_watch_seconds', 'avg_viewing_duration', 'avg_watch_duration', 'average_stay_time', 'avg_stay_time'])),
            'new_followers' => $this->pickInt($sources, ['new_followers', 'followers_gained', 'fans_increment', 'followers']),
            'likes_count' => $this->pickInt($sources, ['likes', 'like_count']),
            'comments_count' => $this->pickInt($sources, ['comments', 'comment_count']),
            'shares_count' => $this->pickInt($sources, ['shares', 'share_count']),
            'product_clicks' => $productClicks,
            'product_impressions' => $this->pickInt($sources, ['product_impressions', 'sku_impressions']),
            'products_pinned' => $this->pickInt($sources, ['products_added', 'products_pinned', 'product_count']),
            'ctr_pct' => $this->pickPercent($sources, ['click_through_rate', 'ctr', 'product_click_rate']),
            'click_to_order_pct' => $this->pickPercent($sources, ['click_to_order_rate', 'ctor', 'conversion_rate']),
            'orders_count' => $ordersCount,
            'buyers_count' => $buyersCount,
            'units_sold' => $unitsSold,
            'gmv' => $this->pickMoney($sources, ['gmv', 'direct_gmv', 'live_attributed_gmv', '24h_live_gmv', 'gross_revenue']),
            'avg_price' => $this->pickMoney($sources, ['avg_price', 'average_price', 'average_order_value']),
            'ad_spend' => $this->pickMoney($sources, ['ad_spend', 'live_ad_spend']),
            'products' => $this->extractAnalyticsProducts($row),
        ];
    }

    /**
     * "Story" LIVE: angka per menit sebuah sesi (Get Shop LIVE Minute Performance).
     * Menurut dokumentasi TikTok, data ini tersedia setelah LIVE selesai dan hanya
     * untuk akun resmi/marketing toko. Nama kolom ditangani secara defensif.
     *
     * @return list<array{captured_at: Carbon, current_viewers: int, views_total: int, likes_count: int, orders_count: int, units_sold: int, gmv: int}>
     */
    public function fetchLiveMinutePerformance(Channel $channel, string $liveId): array
    {
        if (! $this->isConfigured($channel) || trim($liveId) === '') {
            return [];
        }

        $items = [];
        $pageToken = '';
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $query = ['currency' => 'LOCAL', 'page_size' => 100];
            if ($pageToken !== '') {
                $query['page_token'] = $pageToken;
            }
            $res = $this->callApi($channel, 'GET', '/analytics/202510/shop_lives/'.rawurlencode($liveId).'/performance_per_minutes', $query);
            if (((int) ($res['code'] ?? -1)) !== 0) {
                $code = (string) ($res['code'] ?? 'ERR');
                throw new \RuntimeException("TikTok LIVE per menit (code {$code}): ".(string) ($res['message'] ?? 'respon tidak valid'));
            }

            $data = (array) ($res['data'] ?? []);
            $batch = [];
            foreach (['performance_per_minutes', 'performance_per_minute', 'minute_performances', 'per_minute_performances', 'intervals', 'minutes', 'metrics', 'list'] as $key) {
                if (isset($data[$key]) && is_array($data[$key])) {
                    $batch = $data[$key];
                    break;
                }
            }
            if ($batch === []) {
                foreach (['performance', 'live_stream_session', 'session'] as $wrapper) {
                    if (isset($data[$wrapper]) && is_array($data[$wrapper])) {
                        foreach (['intervals', 'performance_per_minutes', 'minute_performances', 'minutes', 'list'] as $subKey) {
                            if (isset($data[$wrapper][$subKey]) && is_array($data[$wrapper][$subKey])) {
                                $batch = $data[$wrapper][$subKey];
                                break 2;
                            }
                        }
                    }
                }
            }

            foreach ($batch as $row) {
                if (is_array($row)) {
                    $items[] = $row;
                }
            }

            $pageToken = (string) ($data['next_page_token'] ?? '');
            if ($pageToken === '') {
                break;
            }
        }

        if ($items !== []) {
            $this->lastAnalyticsRawSample['live_minute_row'] = $this->summarizeRawRow($items[0]);
        }

        $rows = [];
        $views = 0;
        foreach ($items as $row) {
            $at = $this->parseTikTokTime($row['timestamp'] ?? $row['time'] ?? $row['minute'] ?? $row['start_time'] ?? $row['date_time'] ?? null);
            if ($at === null) {
                continue;
            }
            $sources = $this->analyticsMetricSources($row);

            // Ada API yang memberi view kumulatif, ada yang per menit: simpan sebagai kumulatif.
            $cumulative = $row['total_views'] ?? $row['cumulative_views'] ?? null;
            $views = $cumulative !== null
                ? max(0, (int) $cumulative)
                : $views + $this->pickInt($sources, ['views', 'live_views', 'enter_count', 'enter_room_count', 'room_views', 'view_count']);

            $rows[] = [
                'captured_at' => $at,
                'current_viewers' => $this->pickInt($sources, ['viewers', 'current_online_users', 'online_users', 'concurrent_viewers', 'online_viewers', 'current_viewers', 'ccu', 'acuv', 'acu', 'live_viewers', 'active_viewers', 'room_viewers']),
                'views_total' => $views,
                'likes_count' => $this->pickInt($sources, ['likes', 'like_count', 'new_likes']),
                'orders_count' => $this->pickInt($sources, ['sku_orders', 'created_sku_orders', 'orders', 'orders_count', 'paid_orders']),
                'units_sold' => $this->pickInt($sources, ['units_sold', 'items_sold']),
                'gmv' => $this->pickMoney($sources, ['gmv', 'direct_gmv', 'live_gmv']),
            ];
        }

        usort($rows, fn (array $a, array $b): int => $a['captured_at'] <=> $b['captured_at']);

        return $rows;
    }

    /**
     * Tarik rincian produk terjual per ruang TikTok LIVE (sub-endpoint product_performance).
     *
     * @return list<array{sku: string, external_product_id: string, units: int}>
     */
    public function fetchLiveProducts(Channel $channel, string $liveId, ?Carbon $start = null, ?Carbon $end = null): array
    {
        if (! $this->isConfigured($channel) || trim($liveId) === '') {
            return [];
        }

        [$from, $to] = $this->clampAnalyticsWindow($start, $end, 7, 29);

        try {
            $res = $this->callApi($channel, 'GET', '/analytics/202509/shop_lives/product_performance', [
                'live_id' => $liveId,
                'start_date_ge' => $from->format('Y-m-d'),
                'end_date_lt' => $to->format('Y-m-d'),
                'currency' => 'LOCAL',
                'page_size' => 50,
            ]);

            if (((int) ($res['code'] ?? -1)) !== 0) {
                return [];
            }

            $data = (array) ($res['data'] ?? []);
            $items = $data['products'] ?? $data['product_performance_list'] ?? $data['list'] ?? [];

            return is_array($items) ? $this->extractAnalyticsProducts(['products' => $items]) : [];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Tarik rincian performa sebuah video TikTok lewat endpoint batch resmi
     * (`GET /analytics/202609/shop_videos/batch_performance`), pengganti endpoint
     * single-video 202509 yang dipensiunkan TikTok. Rincian produk terjual per video
     * diambil dari `/analytics/202509/shop_videos/{id}/products/performance` hanya
     * bila video tersebut punya penjualan (hemat kuota).
     *
     * @return array{
     *   ok: bool,
     *   views: int,
     *   likes: int,
     *   comments: int,
     *   shares: int,
     *   product_clicks: int,
     *   orders_count: int,
     *   units_sold: int,
     *   gmv: int,
     *   posted_at: Carbon|null,
     *   title: string|null,
     *   url: string|null,
     *   products: list<array{sku: string, external_product_id: string, units: int}>
     * }
     */
    public function fetchVideoDetail(Channel $channel, string $videoId, ?Carbon $start = null, ?Carbon $end = null): array
    {
        $empty = [
            'ok' => false,
            'views' => 0,
            'likes' => 0,
            'comments' => 0,
            'shares' => 0,
            'product_clicks' => 0,
            'orders_count' => 0,
            'units_sold' => 0,
            'gmv' => 0,
            'posted_at' => null,
            'title' => null,
            'url' => null,
            'products' => [],
        ];

        if (! $this->isConfigured($channel) || preg_match('/^\d{6,}$/', trim($videoId)) !== 1) {
            return $empty;
        }

        [$from, $to] = $this->clampAnalyticsWindow($start, $end, 59, 59);

        try {
            $query = fn (Carbon $from, Carbon $to): array => [
                'video_ids' => '['.trim($videoId).']',
                'start_date_ge' => $from->format('Y-m-d'),
                'end_date_lt' => $to->format('Y-m-d'),
                'granularity' => 'ALL',
                'currency' => 'LOCAL',
            ];
            $res = $this->callApi($channel, 'GET', '/analytics/202609/shop_videos/batch_performance', $query($from, $to));

            if (((int) ($res['code'] ?? -1)) === 28001022) {
                [$from, $to] = $this->clampAnalyticsWindow($start, $end, 29, 29);
                $res = $this->callApi($channel, 'GET', '/analytics/202609/shop_videos/batch_performance', $query($from, $to));
            }

            if (((int) ($res['code'] ?? -1)) !== 0) {
                return $empty;
            }

            $data = null;
            foreach ((array) ($res['data']['videos'] ?? []) as $video) {
                if (is_array($video) && empty($video['error'])) {
                    $data = $video;
                    break;
                }
            }
            if ($data === null) {
                return $empty;
            }

            if (! isset($this->lastAnalyticsRawSample['video_detail'])) {
                $this->lastAnalyticsRawSample['video_detail'] = $this->summarizeRawRow($data);
            }

            $sources = [];
            foreach ((array) ($data['performance']['intervals'] ?? []) as $iv) {
                if (! is_array($iv)) {
                    continue;
                }
                $sources[] = $iv;
                foreach (['traffic', 'sales'] as $group) {
                    if (isset($iv[$group]) && is_array($iv[$group])) {
                        $sources[] = $iv[$group];
                        if (isset($iv[$group]['overall']) && is_array($iv[$group]['overall'])) {
                            $sources[] = $iv[$group]['overall'];
                        }
                    }
                }
            }
            $meta = is_array($data['video'] ?? null) ? $data['video'] : [];

            $title = trim((string) ($meta['title'] ?? ''));
            $username = ltrim(trim((string) ($meta['username'] ?? '')), '@');
            $url = $username !== '' && preg_match('/^[A-Za-z0-9._]{2,40}$/', $username) === 1
                ? 'https://www.tiktok.com/@'.$username.'/video/'.trim($videoId)
                : null;
            $postedAt = $this->parseTikTokTime($meta['video_post_time'] ?? $meta['post_time'] ?? null);

            $unitsSold = $this->pickInt($sources, ['items_sold', 'units_sold']);
            $gmv = $this->pickMoney($sources, ['gmv']);

            return [
                'ok' => true,
                'views' => $this->pickInt($sources, ['views']),
                'likes' => $this->pickInt($sources, ['likes']),
                'comments' => $this->pickInt($sources, ['comments']),
                'shares' => $this->pickInt($sources, ['shares']),
                'product_clicks' => $this->pickInt($sources, ['product_clicks']),
                'orders_count' => $this->pickInt($sources, ['sku_orders', 'customers']),
                'units_sold' => $unitsSold,
                'gmv' => $gmv,
                'posted_at' => $postedAt,
                'title' => $title !== '' ? mb_substr($title, 0, 180) : null,
                'url' => $url,
                'products' => $unitsSold > 0 || $gmv > 0
                    ? $this->fetchVideoProductUnits($channel, trim($videoId), $from, $to)
                    : [],
            ];
        } catch (Throwable) {
            return $empty;
        }
    }

    /**
     * Unit terjual per produk untuk satu video (Get Shop Video Product Performance List 202509).
     *
     * @return list<array{sku: string, external_product_id: string, units: int}>
     */
    private function fetchVideoProductUnits(Channel $channel, string $videoId, Carbon $from, Carbon $to): array
    {
        $res = $this->callApi($channel, 'GET', '/analytics/202509/shop_videos/'.rawurlencode($videoId).'/products/performance', [
            'start_date_ge' => $from->format('Y-m-d'),
            'end_date_lt' => $to->format('Y-m-d'),
            'currency' => 'LOCAL',
            'page_size' => 50,
        ]);

        if (((int) ($res['code'] ?? -1)) !== 0) {
            return [];
        }

        return array_values(array_filter(
            $this->extractAnalyticsProducts(['products' => (array) ($res['data']['products'] ?? [])]),
            fn (array $p): bool => $p['units'] > 0
        ));
    }

    /**
     * Tarik rincian produk terjual untuk sebuah video TikTok (sub-endpoint video detail performance).
     *
     * @return list<array{sku: string, external_product_id: string, units: int}>
     */
    public function fetchVideoProducts(Channel $channel, string $videoId, ?Carbon $start = null, ?Carbon $end = null): array
    {
        return $this->fetchVideoDetail($channel, $videoId, $start, $end)['products'];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    public function normalizeVideoPost(array $row): ?array
    {
        $extId = trim((string) ($row['id'] ?? $row['video_id'] ?? $row['item_id'] ?? ''));
        $title = trim((string) ($row['title'] ?? $row['video_title'] ?? $row['caption'] ?? ''));
        if ($title === '' && $extId !== '') {
            $title = 'Video TikTok #'.$extId;
        }
        if ($title === '') {
            return null;
        }

        $postedAt = $this->parseTikTokTime($row['video_post_time'] ?? $row['post_time'] ?? $row['posted_at'] ?? $row['publish_time'] ?? $row['created_at'] ?? null);
        if ($postedAt === null && preg_match('/^\d{15,20}$/', $extId) === 1) {
            $snowflakeTs = (int) $extId >> 32;
            if ($snowflakeTs >= 1_577_836_800 && $snowflakeTs <= time() + 86400) {
                $postedAt = Carbon::createFromTimestampUTC($snowflakeTs);
            }
        }
        $postedAt ??= now()->utc();

        if ($extId === '') {
            $extId = 'vid_'.$postedAt->timestamp.'_'.substr(md5($title), 0, 8);
        }

        $url = trim((string) ($row['video_url'] ?? $row['share_url'] ?? $row['url'] ?? ''));
        $username = ltrim(trim((string) ($row['username'] ?? '')), '@');
        if (
            $url === ''
            && $username !== ''
            && preg_match('/^[A-Za-z0-9._]{2,40}$/', $username) === 1
            && preg_match('/^\d{6,}$/', $extId) === 1
        ) {
            $url = 'https://www.tiktok.com/@'.$username.'/video/'.$extId;
        }
        $sources = $this->analyticsMetricSources($row);

        return [
            'external_id' => mb_substr($extId, 0, 120),
            'has_real_video_id' => ! str_starts_with($extId, 'vid_'),
            'title' => mb_substr($title, 0, 180),
            'url' => $url !== '' ? mb_substr($url, 0, 500) : null,
            'posted_at' => $postedAt,
            'duration_seconds' => $this->pickInt($sources, ['duration', 'video_duration', 'duration_seconds']),
            'views' => $this->pickInt($sources, ['views', 'video_views', 'play_count']),
            'likes' => $this->pickInt($sources, ['likes', 'like_count']),
            'comments' => $this->pickInt($sources, ['comments', 'comment_count']),
            'shares' => $this->pickInt($sources, ['shares', 'share_count']),
            'product_clicks' => $this->pickInt($sources, ['product_clicks', 'sku_clicks', 'click_count', 'anchor_clicks']),
            'ctr_pct' => $this->pickPercent($sources, ['click_through_rate', 'ctr', 'product_click_rate']),
            'orders_count' => $this->pickInt($sources, ['sku_orders', 'created_sku_orders', 'orders', 'orders_count']),
            'units_sold' => $this->pickInt($sources, ['units_sold', 'items_sold', 'sales_volume']),
            'avg_customers' => $this->pickInt($sources, ['avg_customers', 'customers', 'buyers']),
            'gmv' => $this->pickMoney($sources, ['gmv', 'direct_gmv', 'gross_revenue']),
            'gpm' => $this->pickMoney($sources, ['gpm', 'video_gpm']),
            'ad_spend' => $this->pickMoney($sources, ['ad_spend']),
            'products' => $this->extractAnalyticsProducts($row),
        ];
    }

    /**
     * Ambil seluruh halaman GET endpoint Analytics TikTok Shop (next_page_token).
     *
     * @param  array<string, mixed>  $baseQuery
     * @param  list<string>  $listKeys
     * @return list<array<string, mixed>>
     */
    private function fetchAnalyticsPages(Channel $channel, string $path, array $baseQuery, array $listKeys): array
    {
        $rows = [];
        $pageToken = '';

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $query = array_merge($baseQuery, ['page_size' => 50]);
            if ($pageToken !== '') {
                $query['page_token'] = $pageToken;
            }

            $res = $this->callApi($channel, 'GET', $path, $query);

            if (((int) ($res['code'] ?? -1)) !== 0) {
                $code = (string) ($res['code'] ?? 'ERR');
                $msg = (string) ($res['message'] ?? 'respon tidak valid');
                throw new \RuntimeException("TikTok Analytics {$path} (code {$code}): {$msg}");
            }

            $data = (array) ($res['data'] ?? []);
            $items = [];
            foreach ($listKeys as $key) {
                if (isset($data[$key]) && is_array($data[$key])) {
                    $items = $data[$key];
                    break;
                }
            }

            foreach ($items as $row) {
                if (is_array($row)) {
                    $rows[] = $row;
                }
            }

            $pageToken = (string) ($data['next_page_token'] ?? '');
            if ($pageToken === '') {
                break;
            }
        }

        return $rows;
    }

    /**
     * Pastikan rentang `start_date_ge`..`end_date_lt` tidak pernah melampaui batas maksimum TikTok Analytics API
     * (30 hari untuk daftar LIVE/Video, 60 hari untuk detail video) agar tidak terkena error code 28001022.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function clampAnalyticsWindow(?Carbon $start, ?Carbon $end, int $defaultDays, int $maxSpanDays): array
    {
        $to = ($end ?? now('Asia/Jakarta')->addDay())->copy()->timezone('Asia/Jakarta')->startOfDay();
        $from = ($start ?? $to->copy()->subDays(max(1, min($defaultDays, $maxSpanDays))))
            ->copy()
            ->timezone('Asia/Jakarta')
            ->startOfDay();

        if ($from->greaterThanOrEqualTo($to)) {
            $from = $to->copy()->subDay();
        }

        if ($from->diffInDays($to) > $maxSpanDays) {
            $from = $to->copy()->subDays($maxSpanDays);
        }

        return [$from, $to];
    }

    private function parseTikTokTime(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            $num = (int) $value;
            if ($num > 9_999_999_999) {
                $num = (int) floor($num / 1000);
            }

            return $num > 0 ? Carbon::createFromTimestampUTC($num) : null;
        }

        try {
            return Carbon::parse((string) $value, 'Asia/Jakarta')->utc();
        } catch (Throwable) {
            return null;
        }
    }

    private function parseTikTokMoney(mixed $value): int
    {
        if (is_array($value)) {
            $value = $value['amount'] ?? $value['value'] ?? 0;
        }

        if (is_int($value) || is_float($value)) {
            return max(0, (int) round((float) $value));
        }

        $clean = preg_replace('/[^0-9.\-]/', '', (string) $value) ?? '';

        return $clean === '' ? 0 : max(0, (int) round((float) $clean));
    }

    /**
     * Gabungkan root row dengan sub-objek performa TikTok Analytics 202509
     * (`sales_performance`, `interaction_performance`, `engagement_performance`, dll).
     *
     * @param  array<string, mixed>  $row
     * @return list<array<string, mixed>>
     */
    private function analyticsMetricSources(array $row): array
    {
        $sources = [$row];
        foreach (['sales_performance', 'interaction_performance', 'engagement_performance', 'engagement_data', 'engagement', 'traffic_performance', 'viewer_performance', 'performance', 'overview', 'viewers', 'metrics', 'stats', 'traffic', 'interaction', 'interactions', 'conversion', 'sales'] as $nested) {
            if (isset($row[$nested]) && is_array($row[$nested])) {
                $sources[] = $row[$nested];
            }
        }

        return $sources;
    }

    /**
     * @param  list<array<string, mixed>>  $sources
     * @param  list<string>  $keys
     */
    private function pickInt(array $sources, array $keys): int
    {
        foreach ($keys as $key) {
            foreach ($sources as $src) {
                if (array_key_exists($key, $src) && $src[$key] !== null && $src[$key] !== '' && ! is_array($src[$key])) {
                    return max(0, (int) round((float) $src[$key]));
                }
            }
        }

        return 0;
    }

    /**
     * @param  list<array<string, mixed>>  $sources
     * @param  list<string>  $keys
     */
    private function pickFloat(array $sources, array $keys): float
    {
        foreach ($keys as $key) {
            foreach ($sources as $src) {
                if (array_key_exists($key, $src) && $src[$key] !== null && $src[$key] !== '' && ! is_array($src[$key])) {
                    return max(0.0, (float) $src[$key]);
                }
            }
        }

        return 0.0;
    }

    /**
     * Baca persentase baik format string persen (`"4.39%"` → `4.39`) maupun desimal rasio (`"0.0220"` → `2.20`).
     *
     * @param  list<array<string, mixed>>  $sources
     * @param  list<string>  $keys
     */
    private function pickPercent(array $sources, array $keys): float
    {
        foreach ($keys as $key) {
            foreach ($sources as $src) {
                if (! array_key_exists($key, $src) || $src[$key] === null || $src[$key] === '' || is_array($src[$key])) {
                    continue;
                }
                $raw = trim((string) $src[$key]);
                $hasPctSign = str_ends_with($raw, '%');
                $clean = preg_replace('/[^0-9.\-]/', '', $raw) ?? '';
                if ($clean === '') {
                    continue;
                }
                $num = max(0.0, (float) $clean);
                if (! $hasPctSign && $num > 0.0 && $num <= 1.0) {
                    $num *= 100.0;
                }

                return round(min(999.99, $num), 2);
            }
        }

        return 0.0;
    }

    /**
     * @param  list<array<string, mixed>>  $sources
     * @param  list<string>  $keys
     */
    private function pickMoney(array $sources, array $keys): int
    {
        foreach ($keys as $key) {
            foreach ($sources as $src) {
                if (array_key_exists($key, $src) && $src[$key] !== null && $src[$key] !== '') {
                    return $this->parseTikTokMoney($src[$key]);
                }
            }
        }

        return 0;
    }

    /**
     * Ringkasan 1 baris mentah untuk diagnostik SyncLog (tanpa teks panjang).
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function summarizeRawRow(array $row): array
    {
        $out = [];
        foreach ($row as $k => $v) {
            if (is_array($v)) {
                $out[$k] = array_is_list($v) ? ['count' => count($v)] : array_slice($v, 0, 20, true);
            } elseif (is_string($v)) {
                $out[$k] = mb_substr($v, 0, 120);
            } else {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<array{sku: string, external_product_id: string, units: int}>
     */
    private function extractAnalyticsProducts(array $row): array
    {
        $list = $row['products'] ?? $row['skus'] ?? $row['product_list'] ?? [];
        if (! is_array($list)) {
            return [];
        }

        $out = [];
        foreach ($list as $item) {
            if (! is_array($item)) {
                continue;
            }

            $sku = trim((string) ($item['seller_sku'] ?? $item['sku'] ?? ''));
            $prodId = trim((string) ($item['product_id'] ?? $item['id'] ?? ''));
            $units = max(0, (int) ($item['units_sold'] ?? $item['items_sold'] ?? $item['quantity'] ?? 0));

            if ($sku === '' && $prodId === '') {
                continue;
            }

            $out[] = [
                'sku' => $sku,
                'external_product_id' => $prodId,
                'units' => $units,
            ];
        }

        return $out;
    }

    /**
     * Tarik rincian potongan & pencairan asli per pesanan dari TikTok Shop Finance API
     * (`GET /finance/202501/orders/{order_id}/statement_transactions`).
     * Memerlukan scope `seller.finance.info` di TikTok Shop Partner Center.
     *
     * Angka di level pesanan (resmi TikTok): revenue_amount (penjualan bersih),
     * fee_and_tax_amount (negatif), shipping_cost_amount (negatif), settlement_amount (cair).
     *
     * @return array{
     *   ok: bool,
     *   settled?: bool,
     *   code?: int,
     *   message?: string,
     *   settlement_amount?: int,
     *   platform_fee?: int,
     *   fee_and_tax_amount?: int,
     *   shipping_cost_amount?: int,
     *   revenue_amount?: int,
     *   transactions_count?: int,
     *   raw?: array<string, mixed>
     * }
     */
    public function fetchOrderStatementTransactions(Channel $channel, string $orderId): array
    {
        if (! $this->isConfigured($channel) || trim($orderId) === '') {
            return [
                'ok' => false,
                'code' => -1,
                'message' => 'TikTok Shop belum terhubung atau ID pesanan kosong.',
            ];
        }

        $res = $this->callApi(
            $channel,
            'GET',
            '/finance/202501/orders/'.rawurlencode($orderId).'/statement_transactions'
        );

        $code = (int) ($res['code'] ?? -1);
        if ($code !== 0) {
            return [
                'ok' => false,
                'code' => $code,
                'message' => (string) ($res['message'] ?? 'TikTok Finance API menolak permintaan.'),
            ];
        }

        $data = (array) ($res['data'] ?? []);
        $skuTransactions = array_values(array_filter((array) ($data['sku_transactions'] ?? []), 'is_array'));

        if (! isset($data['settlement_amount']) || ($skuTransactions === [] && $this->money($data['settlement_amount']) === 0)) {
            return [
                'ok' => true,
                'settled' => false,
                'transactions_count' => 0,
                'message' => 'Pesanan belum masuk statement pencairan TikTok.',
            ];
        }

        $settlement = $this->money($data['settlement_amount']);
        $revenue = $this->money($data['revenue_amount'] ?? 0);
        $feeTax = abs($this->money($data['fee_and_tax_amount'] ?? 0));
        $shippingCost = abs($this->money($data['shipping_cost_amount'] ?? 0));

        return [
            'ok' => true,
            'settled' => true,
            'settlement_amount' => $settlement,
            'platform_fee' => $feeTax + $shippingCost,
            'fee_and_tax_amount' => $feeTax,
            'shipping_cost_amount' => $shippingCost,
            'revenue_amount' => $revenue,
            'transactions_count' => count($skuTransactions),
            'raw' => [
                'order_id' => $orderId,
                'currency' => (string) ($data['currency'] ?? 'IDR'),
                'settlement_amount' => $settlement,
                'revenue_amount' => $revenue,
                'fee_and_tax_amount' => $feeTax,
                'shipping_cost_amount' => $shippingCost,
                'transactions_count' => count($skuTransactions),
            ],
        ];
    }

    /**
     * Perkiraan resmi TikTok untuk pesanan yang BELUM cair
     * (`GET /finance/202507/orders/unsettled`). Dijumlah per order_id karena satu
     * pesanan bisa punya transaksi ORDER dan ADJUSTMENT.
     *
     * @return array{ok: bool, code?: int, message?: string, orders: array<string, array{est_settlement_amount: int, est_revenue_amount: int, est_fee_tax_amount: int, est_shipping_cost_amount: int, unsettled_reason: ?string, estimated_settlement: ?string}>}
     */
    public function fetchUnsettledOrderTransactions(Channel $channel, Carbon $since, ?Carbon $until = null, int $maxPages = 20): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'code' => -1, 'message' => 'TikTok Shop belum terhubung.', 'orders' => []];
        }

        $orders = [];
        $pageToken = null;
        $until ??= now();

        for ($page = 0; $page < $maxPages; $page++) {
            $query = [
                'sort_field' => 'order_create_time',
                'sort_order' => 'DESC',
                'page_size' => 100,
                'search_time_ge' => $since->getTimestamp(),
                'search_time_lt' => $until->getTimestamp(),
            ];
            if ($pageToken !== null) {
                $query['page_token'] = $pageToken;
            }

            $res = $this->callApi($channel, 'GET', '/finance/202507/orders/unsettled', $query);
            $code = (int) ($res['code'] ?? -1);
            if ($code !== 0) {
                return [
                    'ok' => false,
                    'code' => $code,
                    'message' => (string) ($res['message'] ?? 'TikTok Finance API menolak permintaan.'),
                    'orders' => $orders,
                ];
            }

            $data = (array) ($res['data'] ?? []);
            foreach ((array) ($data['transactions'] ?? []) as $tx) {
                if (! is_array($tx)) {
                    continue;
                }
                $orderId = (string) ($tx['order_id'] ?? $tx['adjustment_order_id'] ?? '');
                if ($orderId === '') {
                    continue;
                }

                $orders[$orderId] ??= [
                    'est_settlement_amount' => 0,
                    'est_revenue_amount' => 0,
                    'est_fee_tax_amount' => 0,
                    'est_shipping_cost_amount' => 0,
                    'unsettled_reason' => null,
                    'estimated_settlement' => null,
                ];
                $orders[$orderId]['est_settlement_amount'] += $this->money($tx['est_settlement_amount'] ?? 0);
                $orders[$orderId]['est_revenue_amount'] += $this->money($tx['est_revenue_amount'] ?? 0);
                $orders[$orderId]['est_fee_tax_amount'] += abs($this->money($tx['est_fee_tax_amount'] ?? 0));
                $orders[$orderId]['est_shipping_cost_amount'] += abs($this->money($tx['est_shipping_cost_amount'] ?? 0));
                $orders[$orderId]['unsettled_reason'] ??= isset($tx['unsettled_reason']) ? (string) $tx['unsettled_reason'] : null;
                $orders[$orderId]['estimated_settlement'] ??= isset($tx['estimated_settlement']) ? (string) $tx['estimated_settlement'] : null;
            }

            $pageToken = trim((string) ($data['next_page_token'] ?? ''));
            if ($pageToken === '') {
                break;
            }
        }

        return ['ok' => true, 'orders' => $orders];
    }

    /** Topik webhook yang dibutuhkan CRM (dipakai saat mendaftarkan webhook toko). */
    public const WEBHOOK_EVENT_TYPES = [
        'ORDER_STATUS_CHANGE',
        'RECIPIENT_ADDRESS_UPDATE',
        'PACKAGE_UPDATE',
        'CANCELLATION_STATUS_CHANGE',
        'RETURN_STATUS_CHANGE',
        'PRODUCT_STATUS_CHANGE',
        'PRODUCT_INFORMATION_CHANGE',
        'PRODUCT_CREATION',
        'SELLER_DEAUTHORIZATION',
        'UPCOMING_AUTHORIZATION_EXPIRATION',
    ];

    /**
     * Webhook yang terdaftar di TikTok untuk toko ini (`GET /event/202309/webhooks`).
     *
     * @return array{ok: bool, code?: int, message?: string, webhooks: list<array{event_type: string, address: string}>}
     */
    public function listWebhooks(Channel $channel): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'code' => -1, 'message' => 'TikTok Shop belum terhubung.', 'webhooks' => []];
        }

        $res = $this->callApi($channel, 'GET', '/event/202309/webhooks');
        if ((int) ($res['code'] ?? -1) !== 0) {
            return ['ok' => false, 'code' => (int) ($res['code'] ?? -1), 'message' => (string) ($res['message'] ?? 'Gagal membaca webhook.'), 'webhooks' => []];
        }

        $webhooks = [];
        foreach ((array) ($res['data']['webhooks'] ?? []) as $hook) {
            if (is_array($hook)) {
                $webhooks[] = ['event_type' => (string) ($hook['event_type'] ?? ''), 'address' => (string) ($hook['address'] ?? '')];
            }
        }

        return ['ok' => true, 'webhooks' => $webhooks];
    }

    /**
     * Daftarkan / ubah alamat webhook satu topik (`PUT /event/202309/webhooks`).
     *
     * @return array{ok: bool, code: int, message: string}
     */
    public function registerWebhook(Channel $channel, string $eventType, string $address): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'code' => -1, 'message' => 'TikTok Shop belum terhubung.'];
        }

        $res = $this->callApi($channel, 'PUT', '/event/202309/webhooks', [], [
            'address' => $address,
            'event_type' => $eventType,
        ]);
        $code = (int) ($res['code'] ?? -1);

        return ['ok' => $code === 0, 'code' => $code, 'message' => (string) ($res['message'] ?? '')];
    }

    /** Nilai uang TikTok (string bertanda, mis. "-30" atau "12500.00") menjadi rupiah bulat. */
    private function money(mixed $value): int
    {
        if (is_array($value)) {
            $value = $value['amount'] ?? $value['value'] ?? 0;
        }
        if (is_int($value) || is_float($value)) {
            return (int) round((float) $value);
        }
        $clean = preg_replace('/[^0-9.\-]/', '', (string) $value) ?? '';

        return $clean === '' || $clean === '-' ? 0 : (int) round((float) $clean);
    }

    /**
     * Ambil daftar order affiliate asli dari TikTok Shop Affiliate Seller API
     * (`POST /affiliate_seller/202410/orders/search`, fallback `202409`).
     * Memerlukan scope Affiliate Seller (`733764` / Read Seller Affiliate Collaboration).
     *
     * @return array{
     *   ok: bool,
     *   scope_missing: bool,
     *   message: string,
     *   orders: list<array<string, mixed>>
     * }
     */
    public function fetchAffiliateOrders(Channel $channel, Carbon $since, ?Carbon $until = null): array
    {
        if (! $this->isConfigured($channel)) {
            return [
                'ok' => false,
                'scope_missing' => false,
                'message' => 'TikTok Shop belum terhubung ke Live API.',
                'orders' => [],
            ];
        }

        $body = [
            'create_time_ge' => $since->timestamp,
            'create_time_lt' => ($until ?? now())->timestamp,
        ];

        $paths = [
            '/affiliate_seller/202410/orders/search',
            '/affiliate_seller/202501/orders/search',
            '/affiliate_seller/202409/orders/search',
        ];

        $lastError = 'Tidak dapat menghubungi TikTok Shop Affiliate Seller API.';
        $rawCode = null;
        $rawMessage = null;
        $scopeMissing = false;

        foreach ($paths as $path) {
            $rows = [];
            $pageToken = '';
            $pathFailed = false;
            $versionUnsupported = false;

            for ($page = 0; $page < 10; $page++) {
                $query = ['page_size' => 50];
                if ($pageToken !== '') {
                    $query['page_token'] = $pageToken;
                }

                try {
                    $res = $this->callApi($channel, 'POST', $path, $query, $body);
                } catch (Throwable $e) {
                    $lastError = $e->getMessage();
                    $rawMessage = $e->getMessage();
                    $pathFailed = true;
                    break;
                }

                $code = (int) ($res['code'] ?? -1);
                $msg = (string) ($res['message'] ?? 'Respon TikTok Affiliate API tidak valid.');

                if ($code !== 0) {
                    $rawCode = $code;
                    $rawMessage = $msg;
                    $lower = strtolower($msg);
                    if (
                        in_array($code, [105002, 105005, 36009004, 106001, 403], true)
                        || str_contains($lower, 'scope')
                        || str_contains($lower, 'permission')
                        || str_contains($lower, 'not authorized')
                        || str_contains($lower, 'unauthorized')
                        || str_contains($lower, 'access denied')
                        || str_contains($lower, 'no access')
                    ) {
                        $scopeMissing = true;
                        $lastError = "Izin Affiliate Seller API (Scope ID 733764 · Read Seller Affiliate Collaboration) belum aktif pada token saat ini [TikTok code {$code}: {$msg}]. Nyalakan scope di Partner Center → klik Publish changes → klik Sambungkan Ulang Akun TikTok Shop di menu Toko Online.";
                        $pathFailed = true;
                        break;
                    }

                    if (str_contains($lower, 'not found') || str_contains($lower, 'invalid path') || $code === 404) {
                        $versionUnsupported = true;
                        $lastError = "[TikTok code {$code}] {$msg}";
                        $pathFailed = true;
                        break;
                    }

                    $lastError = "[TikTok code {$code}] {$msg}";
                    $pathFailed = true;
                    break;
                }

                $data = (array) ($res['data'] ?? []);
                $rawOrders = (array) ($data['orders'] ?? $data['affiliate_orders'] ?? []);

                foreach ($rawOrders as $order) {
                    if (! is_array($order)) {
                        continue;
                    }
                    foreach ($this->normalizeAffiliateOrderRows($order) as $normalized) {
                        $rows[] = $normalized;
                    }
                }

                $pageToken = (string) ($data['next_page_token'] ?? '');
                if ($pageToken === '') {
                    break;
                }
            }

            if (! $pathFailed) {
                return [
                    'ok' => true,
                    'scope_missing' => false,
                    'message' => count($rows) > 0
                        ? count($rows).' transaksi affiliate berhasil ditarik dari TikTok Shop.'
                        : 'Terhubung ke TikTok Affiliate API (belum ada transaksi affiliate pada periode ini).',
                    'orders' => $rows,
                ];
            }

            if ($scopeMissing || ! $versionUnsupported) {
                break;
            }
        }

        return [
            'ok' => false,
            'scope_missing' => $scopeMissing,
            'raw_code' => $rawCode,
            'raw_message' => $rawMessage,
            'message' => $lastError,
            'orders' => [],
        ];
    }

    /**
     * Normalisasi struktur respons TikTok Affiliate Order (baik flat maupun nested `skus[]`).
     *
     * @param  array<string, mixed>  $order
     * @return list<array<string, mixed>>
     */
    private function normalizeAffiliateOrderRows(array $order): array
    {
        $moneyInt = static function (mixed $value): int {
            if (is_array($value)) {
                $value = $value['amount'] ?? $value['value'] ?? 0;
            }
            if (is_int($value) || is_float($value)) {
                return max(0, (int) round((float) $value));
            }
            $clean = preg_replace('/[^0-9.\-]/', '', (string) $value) ?? '';

            return $clean === '' ? 0 : max(0, (int) round((float) $clean));
        };

        // Dokumentasi resmi: commission_rate dalam per-seratus persen (1550 = 15,50%),
        // jadi nilainya langsung disimpan sebagai basis point tanpa tebakan skala.
        $rateBps = static function (mixed $value): int {
            if ($value === null || $value === '' || ! is_numeric($value)) {
                return 0;
            }

            return max(0, (int) round((float) $value));
        };

        // Status per SKU: field `status` pesanan sudah deprecated, pakai settlement_status.
        $settlementStatus = static function (mixed $value): string {
            $clean = strtoupper(trim((string) $value));

            return match ($clean) {
                'AWAITING PAYMENT', 'AWAITING_PAYMENT' => 'AWAITING_PAYMENT',
                'TO-SETTLE', 'TO_SETTLE', 'TO SETTLE' => 'TO_SETTLE',
                'SETTLED' => 'SETTLED',
                'INELIGIBLE' => 'INELIGIBLE',
                default => $clean !== '' ? str_replace([' ', '-'], '_', $clean) : 'UNKNOWN',
            };
        };

        $orderId = (string) ($order['id'] ?? $order['order_id'] ?? '');
        if ($orderId === '') {
            return [];
        }

        $orderedAt = isset($order['create_time']) && is_numeric($order['create_time'])
            ? Carbon::createFromTimestamp((int) $order['create_time'])
            : now();

        $topStatus = strtoupper((string) ($order['status'] ?? $order['order_status'] ?? 'UNKNOWN'));
        $skus = is_array($order['skus'] ?? null) && $order['skus'] !== []
            ? $order['skus']
            : [$order];

        $result = [];
        foreach ($skus as $idx => $item) {
            if (! is_array($item)) {
                continue;
            }

            $lineId = (string) ($item['sku_id'] ?? $item['product_id'] ?? $item['id'] ?? $idx);
            $creatorUsername = trim((string) (
                $item['creator_username']
                ?? $order['creator_username']
                ?? $item['creator']['username']
                ?? $order['creator']['username']
                ?? ''
            ));
            $creatorOpenId = trim((string) (
                $item['creator_open_id']
                ?? $order['creator_open_id']
                ?? $item['creator']['open_id']
                ?? $order['creator']['open_id']
                ?? ''
            ));

            $gross = $moneyInt(
                $item['actual_commission_base']
                ?? $item['estimated_commission_base']
                ?? $item['price']
                ?? $item['sale_price']
                ?? $order['payment_amount']
                ?? 0
            );

            $estCommission = $moneyInt(
                $item['estimated_paid_commission']
                ?? $item['estimated_paid_partner_commission']
                ?? $item['estimated_commission']
                ?? $item['estimated_standard_commission']
                ?? $order['estimated_commission']
                ?? 0
            );
            $actualCommission = $moneyInt(
                $item['actual_paid_commission']
                ?? $item['actual_paid_partner_commission']
                ?? $item['actual_commission']
                ?? $item['actual_standard_commission']
                ?? $order['actual_commission']
                ?? 0
            );

            $result[] = [
                'external_order_id' => $orderId,
                'external_line_id' => $lineId !== '' ? $lineId : (string) $idx,
                'creator_username' => $creatorUsername !== '' ? '@'.ltrim($creatorUsername, '@') : null,
                'creator_open_id' => $creatorOpenId !== '' ? $creatorOpenId : null,
                'product_id' => isset($item['product_id']) ? (string) $item['product_id'] : null,
                'product_name' => (string) ($item['product_name'] ?? $item['title'] ?? ''),
                'sku_id' => isset($item['sku_id']) ? (string) $item['sku_id'] : null,
                'seller_sku' => isset($item['seller_sku']) ? (string) $item['seller_sku'] : null,
                'content_type' => strtoupper((string) ($item['content_type'] ?? $order['content_type'] ?? '')),
                'content_id' => isset($item['content_id'])
                    ? (string) $item['content_id']
                    : (isset($order['content_id']) ? (string) $order['content_id'] : null),
                'collaboration_type' => strtoupper((string) (
                    $item['campaign_type']
                    ?? $item['collaboration_type']
                    ?? (isset($item['open_collaboration_id']) ? 'OPEN' : (isset($item['target_collaboration_id']) ? 'TARGET' : ''))
                )),
                'order_status' => isset($item['settlement_status'])
                    ? $settlementStatus($item['settlement_status'])
                    : strtoupper((string) ($item['status'] ?? $item['order_status'] ?? $topStatus)),
                'quantity' => max(1, (int) ($item['quantity'] ?? $item['item_quantity'] ?? 1)),
                'gross_amount' => $gross,
                'commission_rate_bps' => $rateBps(
                    $item['commission_rate']
                    ?? $item['partner_commission_rate']
                    ?? $item['standard_commission_rate']
                    ?? $order['commission_rate']
                    ?? 0
                ),
                'estimated_commission' => $estCommission,
                'actual_commission' => $actualCommission,
                'ordered_at' => $orderedAt,
                'raw_payload' => $item,
            ];
        }

        return $result;
    }

    /**
     * Cek validitas akun TikTok affiliate beserta Followers & rata-rata Viewers asli
     * melalui TikTok Shop Seller Creator Marketplace API (`POST /affiliate_seller/.../marketplace_creators/search`).
     * Memerlukan scope `seller.creator_marketplace.read` (Read Creator Marketplace).
     *
     * @return array{
     *   ok: bool,
     *   found: bool,
     *   status: 'verified'|'not_found'|'scope_missing'|'error',
     *   message: string,
     *   creator: array<string, mixed>|null
     * }
     */
    public function lookupMarketplaceCreator(Channel $channel, string $username): array
    {
        $cleanHandle = strtolower(ltrim(trim($username), '@'));
        if ($cleanHandle === '') {
            return [
                'ok' => false,
                'found' => false,
                'status' => 'not_found',
                'message' => 'Username TikTok kosong.',
                'creator' => null,
            ];
        }

        if (! $this->isConfigured($channel)) {
            return [
                'ok' => false,
                'found' => false,
                'status' => 'error',
                'message' => 'TikTok Shop belum terhubung ke Live API.',
                'creator' => null,
            ];
        }

        $paths = [
            '/affiliate_seller/202508/marketplace_creators/search',
            '/affiliate_seller/202608/marketplace_creators/search',
            '/affiliate_seller/202501/marketplace_creators/search',
            '/affiliate_seller/202412/marketplace_creators/search',
            '/affiliate_seller/202406/marketplace_creators/search',
        ];

        $body = [
            'keyword' => $cleanHandle,
        ];

        $lastError = 'Tidak dapat menghubungi TikTok Creator Marketplace API.';
        $scopeMissing = false;

        foreach ($paths as $path) {
            try {
                $res = $this->callApi($channel, 'POST', $path, ['page_size' => 20], $body);
            } catch (Throwable $e) {
                $lastError = $e->getMessage();

                continue;
            }

            $code = (int) ($res['code'] ?? -1);
            $msg = (string) ($res['message'] ?? 'Respon TikTok Creator Marketplace tidak valid.');

            if ($code !== 0) {
                $lower = strtolower($msg);
                if (
                    in_array($code, [105002, 105005, 36009004, 106001, 403], true)
                    || str_contains($lower, 'scope')
                    || str_contains($lower, 'permission')
                    || str_contains($lower, 'not authorized')
                    || str_contains($lower, 'unauthorized')
                    || str_contains($lower, 'access denied')
                    || str_contains($lower, 'no access')
                ) {
                    $scopeMissing = true;
                    $lastError = "Izin Read Creator Marketplace (seller.creator_marketplace.read) belum aktif pada token saat ini [TikTok code {$code}: {$msg}]. Aktifkan di Partner Center → Publish changes → Sambungkan Ulang Akun TikTok Shop.";
                    break;
                }

                if (str_contains($lower, 'not found') || str_contains($lower, 'invalid path') || $code === 404) {
                    $lastError = "[TikTok code {$code}] {$msg}";

                    continue;
                }

                $lastError = "[TikTok code {$code}] {$msg}";
                break;
            }

            $creators = (array) ($res['data']['creators'] ?? $res['data']['creator_list'] ?? []);
            $matched = null;
            foreach ($creators as $c) {
                if (! is_array($c)) {
                    continue;
                }
                $u = strtolower(ltrim(trim((string) ($c['username'] ?? $c['handle'] ?? '')), '@'));
                if ($u === $cleanHandle) {
                    $matched = $c;
                    break;
                }
            }

            if ($matched === null) {
                return [
                    'ok' => true,
                    'found' => false,
                    'status' => 'not_found',
                    'message' => "Akun @{$cleanHandle} tidak ditemukan di TikTok Shop Creator Marketplace (mungkin salah ketik atau belum mengaktifkan akun Affiliate TikTok Shop).",
                    'creator' => null,
                ];
            }

            $moneyInt = static function (mixed $value): int {
                if (is_array($value)) {
                    $value = $value['amount'] ?? $value['value'] ?? 0;
                }
                if (is_int($value) || is_float($value)) {
                    return max(0, (int) round((float) $value));
                }
                $clean = preg_replace('/[^0-9.\-]/', '', (string) $value) ?? '';

                return $clean === '' ? 0 : max(0, (int) round((float) $clean));
            };

            $avatarUrl = is_array($matched['avatar'] ?? null)
                ? (string) ($matched['avatar']['url'] ?? '')
                : (string) ($matched['avatar_url'] ?? $matched['avatar'] ?? '');

            $followers = (int) ($matched['follower_count'] ?? $matched['followers_count'] ?? 0);
            $avgVideoViews = (int) (
                $matched['avg_ec_video_view_count']
                ?? $matched['avg_video_views']
                ?? $matched['video_avg_view_count']
                ?? 0
            );
            $avgLiveViews = (int) (
                $matched['avg_ec_live_uv']
                ?? $matched['avg_ec_live_view_count']
                ?? $matched['avg_live_views']
                ?? $matched['live_avg_view_count']
                ?? 0
            );
            $creatorGmv = $moneyInt($matched['gmv'] ?? $matched['ec_gmv'] ?? 0);

            return [
                'ok' => true,
                'found' => true,
                'status' => 'verified',
                'message' => "Terverifikasi di TikTok Shop: @{$cleanHandle} ({$followers} followers).",
                'creator' => [
                    'creator_user_id' => (string) ($matched['creator_user_id'] ?? $matched['creator_open_id'] ?? $matched['id'] ?? ''),
                    'username' => '@'.ltrim((string) ($matched['username'] ?? $cleanHandle), '@'),
                    'nickname' => trim((string) ($matched['nickname'] ?? $matched['name'] ?? '')) ?: null,
                    'avatar_url' => $avatarUrl !== '' ? $avatarUrl : null,
                    'creator_level' => isset($matched['creator_level']) ? (int) $matched['creator_level'] : null,
                    'followers' => max(0, $followers),
                    'avg_video_views' => max(0, $avgVideoViews),
                    'avg_live_views' => max(0, $avgLiveViews),
                    'gmv' => $creatorGmv,
                ],
            ];
        }

        return [
            'ok' => false,
            'found' => false,
            'status' => $scopeMissing ? 'scope_missing' : 'error',
            'message' => $lastError,
            'creator' => null,
        ];
    }

    public function verifyWebhookSignature(string $rawBody, string $signatureHeader): bool
    {
        $secret = (string) $this->settings->get('tiktok_app_secret');
        $appKey = (string) $this->settings->get('tiktok_app_key');

        if ($secret === '' || $appKey === '') {
            return false;
        }

        $expected = hash_hmac('sha256', $appKey.$rawBody, $secret);

        return hash_equals($expected, $signatureHeader);
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>
     */
    /**
     * Ambil seluruh halaman endpoint search TikTok (next_page_token).
     *
     * @param  array<string, mixed>  $body
     * @return list<array<string, mixed>>
     */
    private function searchAllPages(Channel $channel, string $path, array $body, string $listKey): array
    {
        $rows = [];
        $pageToken = '';

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $query = ['page_size' => 100];
            if ($pageToken !== '') {
                $query['page_token'] = $pageToken;
            }

            $res = $this->callApi($channel, 'POST', $path, $query, $body);

            if (((int) ($res['code'] ?? -1)) !== 0) {
                throw new \RuntimeException('TikTok Shop '.$path.': '.(string) ($res['message'] ?? 'respon tidak valid'));
            }

            foreach ((array) ($res['data'][$listKey] ?? []) as $row) {
                if (is_array($row)) {
                    $rows[] = $row;
                }
            }

            $pageToken = (string) ($res['data']['next_page_token'] ?? '');
            if ($pageToken === '') {
                break;
            }
        }

        return $rows;
    }

    /**
     * Link resmi TikTok untuk kreator affiliate.
     *
     * Dengan token seller, TikTok Shop API hanya menyediakan satu cara resmi:
     * Generate Target Collaboration Link
     * (`POST /affiliate_seller/202509/target_collaboration/{target_collaboration_id}/link`),
     * yaitu link undangan untuk Target Collaboration yang sudah dibuat di Seller Center.
     * TikTok tidak menyediakan pembuatan link promosi dari ID produk untuk token seller,
     * jadi ID yang diisi harus ID Target Collaboration.
     *
     * @return array{ok: bool, scope_missing: bool, share_link: string|null, message: string}
     */
    public function generateAffiliateTrackingLink(Channel $channel, string $materialId, string $tag = ''): array
    {
        if (! $this->isConfigured($channel)) {
            return [
                'ok' => false,
                'scope_missing' => false,
                'share_link' => null,
                'message' => 'TikTok Shop belum terhubung ke Live API.',
            ];
        }

        $collaborationId = trim($materialId);
        if (preg_match('/^\d{1,30}$/', $collaborationId) !== 1) {
            return [
                'ok' => false,
                'scope_missing' => false,
                'share_link' => null,
                'message' => 'Isi ID Target Collaboration TikTok (angka) untuk membuat link undangan resmi; link pelacak JUNSO (/t/...) tetap aktif.',
            ];
        }

        try {
            $res = $this->callApi(
                $channel,
                'POST',
                '/affiliate_seller/202509/target_collaboration/'.rawurlencode($collaborationId).'/link',
                [],
                [],
            );
        } catch (Throwable $e) {
            return ['ok' => false, 'scope_missing' => false, 'share_link' => null, 'message' => $e->getMessage()];
        }

        $code = (int) ($res['code'] ?? -1);
        $msg = (string) ($res['message'] ?? '');
        $link = trim((string) ($res['data']['link'] ?? ''));

        if ($code === 0 && $link !== '') {
            return [
                'ok' => true,
                'scope_missing' => false,
                'share_link' => $link,
                'message' => 'Link undangan Target Collaboration resmi berhasil dibuat lewat TikTok Shop Affiliate API.',
            ];
        }

        $lower = strtolower($msg);
        $scopeMissing = in_array($code, [105002, 105005, 36009004, 403], true)
            || str_contains($lower, 'scope')
            || str_contains($lower, 'permission')
            || str_contains($lower, 'unauthorized')
            || str_contains($lower, 'not authorized')
            || str_contains($lower, 'access denied');

        return [
            'ok' => false,
            'scope_missing' => $scopeMissing,
            'share_link' => null,
            'message' => $scopeMissing
                ? "Izin Affiliate Seller (kolaborasi) belum aktif pada token TikTok [TikTok code {$code}: {$msg}]. Aktifkan di Partner Center lalu sambungkan ulang akun. Link pelacak JUNSO (/t/...) tetap aktif dan mencatat klik."
                : "TikTok menolak membuat link untuk ID {$collaborationId} [TikTok code {$code}: {$msg}]. Pastikan itu ID Target Collaboration (bukan ID produk): TikTok tidak menyediakan link promosi dari ID produk untuk akun seller. Link pelacak JUNSO (/t/...) tetap aktif.",
        ];
    }

    private function authHost(): string
    {
        return 'https://auth.tiktok-shops.com';
    }

    /** Kode bisnis TikTok untuk "terlalu banyak permintaan". */
    private const RATE_LIMIT_CODE = 36009002;

    private function callApi(Channel $channel, string $method, string $path, array $query = [], ?array $body = null, bool $includeShopCipher = true, ?string $appKeyOverride = null, ?string $secretOverride = null): array
    {
        $this->ensureFreshToken($channel);

        // Rate limit TikTok (HTTP 429 / kode 36009002): coba lagi dengan jeda 1 dtk lalu 2 dtk.
        $attempts = 0;
        while (true) {
            $result = $this->sendSignedRequest($channel, $method, $path, $query, $body, $includeShopCipher, $appKeyOverride, $secretOverride);
            $rateLimited = ($result['_http_status'] ?? 200) === 429 || (int) ($result['code'] ?? 0) === self::RATE_LIMIT_CODE;
            unset($result['_http_status']);

            if (! $rateLimited || $attempts >= 2) {
                return $result;
            }

            Sleep::for(2 ** $attempts)->seconds();
            $attempts++;
        }
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>
     */
    private function sendSignedRequest(Channel $channel, string $method, string $path, array $query, ?array $body, bool $includeShopCipher, ?string $appKeyOverride = null, ?string $secretOverride = null): array
    {
        $appKey = trim((string) ($appKeyOverride ?? $this->settings->get('tiktok_app_key')));
        $secret = trim((string) ($secretOverride ?? $this->settings->get('tiktok_app_secret')));
        $shopCipher = (string) ($channel->credentials['shop_cipher'] ?? '');
        $timestamp = time();

        $params = array_merge($query, [
            'app_key' => $appKey,
            'timestamp' => $timestamp,
        ]);

        if ($includeShopCipher && $shopCipher !== '') {
            $params['shop_cipher'] = $shopCipher;
        }

        ksort($params);
        $canonical = '';
        foreach ($params as $k => $v) {
            $canonical .= $k.$v;
        }

        $rawBody = $body !== null
            ? ($body === [] ? '{}' : (json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}'))
            : '';
        $signString = $secret.$path.$canonical.$rawBody.$secret;
        $params['sign'] = hash_hmac('sha256', $signString, $secret);

        $url = $this->baseUrl().$path.'?'.http_build_query($params);

        $req = Http::timeout(15)->withHeaders([
            'x-tts-access-token' => (string) $channel->access_token,
            'Content-Type' => 'application/json',
        ]);

        $method = strtoupper($method);
        $response = $method === 'GET'
            ? $req->get($url)
            : $req->withBody($rawBody, 'application/json')->send($method, $url);

        $json = $response->json();
        if (is_array($json)) {
            return $json + ['_http_status' => $response->status()];
        }

        return [
            'code' => $response->status() ?: -1,
            'message' => 'HTTP '.$response->status().': '.mb_substr(trim($response->body()), 0, 220),
            '_http_status' => $response->status(),
        ];
    }

    private function baseUrl(): string
    {
        return (string) config('services.tiktok.production_url');
    }
}
