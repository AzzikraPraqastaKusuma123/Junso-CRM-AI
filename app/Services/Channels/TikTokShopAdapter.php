<?php

namespace App\Services\Channels;

use App\Contracts\MarketplaceChannelInterface;
use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\OmnichannelOrder;
use App\Models\SyncLog;
use App\Models\SystemAlert;
use App\Services\CrmSettingsService;
use App\Services\SystemAlertService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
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

    /** Token diperbarui bila sisa masa berlakunya kurang dari jumlah jam ini. */
    private const REFRESH_WINDOW_HOURS = 24;

    /** Jeda sebelum mencoba memperbarui token lagi setelah gagal. */
    private const REFRESH_BACKOFF_MINUTES = 3;

    /** @var array<string, mixed> */
    private array $lastAnalyticsRawSample = [];

    /** @var array<string, array<string, mixed>> */
    private array $lastLiveMinuteOverall = [];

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

    /** @return array<string, mixed>|null */
    public function lastLiveMinuteOverall(string $liveId): ?array
    {
        return $this->lastLiveMinuteOverall[$liveId] ?? null;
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
        $expiryBefore = $channel->token_expires_at?->getTimestamp();

        // Kunci agar beberapa proses sinkron tidak memperbarui token bersamaan.
        // Bila proses lain sudah memperbarui saat kita menunggu, pakai token barunya.
        try {
            return Cache::lock('tiktok-token-refresh:'.$channel->id, 30)->block(20, function () use ($channel, $expiryBefore): array {
                $channel->refresh();
                $expiryNow = $channel->token_expires_at?->getTimestamp();
                if ($expiryBefore !== null && $expiryNow !== null && $expiryNow > $expiryBefore) {
                    return ['ok' => true, 'message' => 'Access token TikTok Shop sudah diperbarui proses lain.'];
                }

                return $this->requestTokenRefresh($channel);
            });
        } catch (LockTimeoutException) {
            return ['ok' => false, 'message' => 'Pembaruan token TikTok Shop sedang berjalan di proses lain.'];
        }
    }

    /**
     * @return array{ok: bool, message: string}
     */
    private function requestTokenRefresh(Channel $channel): array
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
     * Refresh otomatis bila token akan kedaluwarsa dalam 24 jam, sehingga gangguan
     * jaringan sesaat masih punya banyak kesempatan ulang sebelum token benar-benar habis.
     * Setelah gagal, jeda beberapa menit agar tidak membanjiri TikTok.
     *
     * @return array{ok: bool, message: string}|null
     */
    public function ensureFreshToken(Channel $channel): ?array
    {
        if ((string) $channel->refresh_token === '' || $channel->token_expires_at === null) {
            return null;
        }

        if ($channel->token_expires_at->gt(now()->addHours(self::REFRESH_WINDOW_HOURS))) {
            return null;
        }

        if (Cache::has(self::refreshBackoffKey($channel))) {
            return null;
        }

        return $this->refreshAccessToken($channel);
    }

    /** Perbarui token bila perlu lalu catat hasilnya ke Log Sinkronisasi dan Alert Sistem. */
    private function autoRefreshToken(Channel $channel): void
    {
        $result = $this->ensureFreshToken($channel);
        if ($result !== null) {
            $this->recordTokenRefresh($channel, $result);
        }
    }

    /**
     * @param  array{ok: bool, message: string}  $result
     */
    private function recordTokenRefresh(Channel $channel, array $result): void
    {
        try {
            if ($result['ok']) {
                Cache::forget(self::refreshBackoffKey($channel));
            } else {
                Cache::put(self::refreshBackoffKey($channel), true, now()->addMinutes(self::REFRESH_BACKOFF_MINUTES));
            }

            SyncLog::query()->create([
                'channel_id' => $channel->id,
                'direction' => 'outbound',
                'topic' => 'channel.token_refresh',
                'external_id' => $channel->code->value,
                'status' => $result['ok'] ? 'success' : 'failed',
                'message' => $result['message'],
                'payload' => null,
                'created_at' => now(),
            ]);

            $alerts = app(SystemAlertService::class);
            if ($result['ok']) {
                $alerts->resolveByCode('tiktok.token_refresh_failed', $channel);
            } else {
                $alerts->report(
                    code: 'tiktok.token_refresh_failed',
                    title: 'Gagal memperbarui token otomatis '.$channel->name,
                    message: $result['message'],
                    channel: $channel,
                    severity: SystemAlert::SEVERITY_CRITICAL,
                    actionHint: 'CRM akan mencoba lagi otomatis. Bila tetap gagal, buka Toko Online lalu klik Sambungkan Ulang Akun '.$channel->name.'.',
                    actionUrl: '/channels',
                );
            }
        } catch (Throwable) {
            // Pencatatan tidak boleh menghentikan sinkron.
        }
    }

    private static function refreshBackoffKey(Channel $channel): string
    {
        return 'tiktok-token-refresh-backoff:'.$channel->id;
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
                $isExpired = $code === 105002
                    || str_contains($lower, 'expired credentials')
                    || str_contains($lower, 'token has expired');
                $scopeMissing = ! $isExpired && (
                    in_array($code, [105005, 36009004, 403], true)
                    || str_contains($lower, 'scope')
                    || str_contains($lower, 'permission')
                    || str_contains($lower, 'authorized')
                );

                return [
                    'ok' => false,
                    'scope_missing' => $scopeMissing,
                    'message' => $isExpired
                        ? "Token akses TikTok Shop sudah kedaluwarsa [code {$code}: {$msg}]. Sambungkan ulang akun TikTok Shop di Toko Online."
                        : ($scopeMissing
                            ? "Izin Logistics Basic (seller.logistics) belum aktif pada aplikasi TikTok Shop [code {$code}: {$msg}]."
                            : "TikTok Shop menolak ambil gudang [code {$code}: {$msg}]."),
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
        $creator = is_array($row['creator'] ?? null) ? $row['creator'] : [];
        $creatorNick = trim((string) ($creator['nick_name'] ?? $creator['nickname'] ?? ''));
        $creatorUser = ltrim(trim((string) ($creator['user_name'] ?? $creator['username'] ?? $row['username'] ?? '')), '@');

        $host = trim((string) ($row['host_name'] ?? $row['creator_name'] ?? ($creatorNick !== '' ? $creatorNick : ($creatorUser !== '' ? $creatorUser : ($row['account_name'] ?? 'Host TikTok')))));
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

        $liveImpressions = $this->pickInt($sources, ['impressions', 'live_impressions', 'exposure_count']);
        $enterRoomRatePct = $this->pickPercent($sources, ['enter_room_rate', 'tap_through_rate']);
        $uniqueViewers = $this->pickInt($sources, ['unique_visitors', 'unique_viewers', 'uv', 'room_users', 'viewers', 'total_viewers']);
        $engagedViewers = $this->pickInt($sources, ['over_1m_views', 'engaged_viewers', 'engaged_views']);
        $over1mRatePct = $this->pickPercent($sources, ['over_1m_live_viewing_rate', 'engaged_view_rate']);

        $viewsTotal = $this->pickInt($sources, ['views', 'live_views', 'room_views', 'total_views']);
        if ($viewsTotal === 0) {
            if ($engagedViewers > 0 && $over1mRatePct > 0.0) {
                $viewsTotal = (int) round($engagedViewers / ($over1mRatePct / 100.0));
            } elseif ($liveImpressions > 0 && $enterRoomRatePct > 0.0) {
                $viewsTotal = (int) round($liveImpressions * ($enterRoomRatePct / 100.0));
            } else {
                $viewsTotal = $uniqueViewers;
            }
        }
        $viewsTotal = max($viewsTotal, $uniqueViewers);
        $viewersTotal = $uniqueViewers > 0 ? $uniqueViewers : $viewsTotal;

        $productClicks = $this->pickInt($sources, ['product_clicks', 'produt_clicks', 'live_product_clicks', 'sku_clicks', 'click_count', 'anchor_clicks']);
        $addToCartCount = $this->pickInt($sources, ['add_to_cart_count', 'atc', 'add_to_cart']);
        $mainOrders = $this->pickInt($sources, ['live_attributed_orders', 'main_orders', 'paid_orders']);
        $createdSkuOrders = $this->pickInt($sources, ['created_sku_orders', 'live_attributed_sku_orders', 'sku_orders']);
        $ordersCount = $this->pickInt($sources, ['live_attributed_sku_orders', 'sku_orders', 'created_sku_orders', 'live_attributed_orders', 'live_orders', 'orders', 'orders_count', 'paid_orders']);
        $buyersCount = $this->pickInt($sources, ['attributed_customers', 'buyers', 'customers', 'paying_users', 'buyers_count', 'unique_buyers']);
        $unitsSold = $this->pickInt($sources, ['live_attributed_items_sold', 'products_sold', 'units_sold', 'items_sold', 'sales_volume', 'sold_items']);

        $liveUrl = trim((string) ($row['live_url'] ?? $row['room_url'] ?? ''));
        if ($liveUrl === '' && $creatorUser !== '' && preg_match('/^[A-Za-z0-9._]{2,40}$/', $creatorUser) === 1) {
            $liveUrl = 'https://www.tiktok.com/@'.$creatorUser.'/live';
        }

        // Endpoint 202609/shop_lives/performance kadang mengembalikan currency USD meski currency=LOCAL.
        // Jangan pernah menyimpan angka USD seolah-olah Rupiah; tandai agar direkonsiliasi dari
        // endpoint 202510 (performance_per_minutes.overall) & 202512 (products_performance) yang IDR asli.
        $directGmvPicked = $this->pickMoneyWithCurrency($sources, ['live_gmv', 'direct_gmv', 'gmv', 'gross_revenue']);
        $attrGmvPicked = $this->pickMoneyWithCurrency($sources, ['live_attributed_gmv', '24h_live_gmv', 'attributed_gmv', 'live_gmv', 'gmv']);
        $currencyRaw = strtoupper($directGmvPicked['currency'] !== '' ? $directGmvPicked['currency'] : $attrGmvPicked['currency']);
        $isLocalIdr = $currencyRaw === '' || $currencyRaw === 'IDR';

        $gmv = $isLocalIdr ? $directGmvPicked['amount'] : 0;
        $attributedGmv = $isLocalIdr ? max($gmv, $attrGmvPicked['amount']) : 0;
        $avgPrice = $isLocalIdr ? $this->pickMoney($sources, ['avg_price', 'average_price']) : 0;
        $aov = $isLocalIdr ? $this->pickMoney($sources, ['aov', 'average_order_value', 'avg_price']) : 0;
        $showGpm = $isLocalIdr ? $this->pickMoney($sources, ['show_gpm']) : 0;
        $watchGpm = $isLocalIdr ? $this->pickMoney($sources, ['watch_gpm', 'gpm']) : 0;
        $gmvPerHour = $isLocalIdr ? $this->pickMoney($sources, ['gmv_per_hour']) : 0;
        $adSpendPicked = $this->pickMoneyWithCurrency($sources, ['ad_spend', 'live_ad_spend', 'ads_cost']);
        $adSpend = ($adSpendPicked['currency'] === '' || strtoupper($adSpendPicked['currency']) === 'IDR') ? $adSpendPicked['amount'] : 0;

        $durationMinutes = $endedAt !== null ? max(1, (int) $startedAt->diffInMinutes($endedAt)) : max(1, (int) round($durationSec / 60));
        if ($isLocalIdr && $gmv > 0) {
            if ($watchGpm === 0 && $viewsTotal > 0) {
                $watchGpm = (int) round($gmv / ($viewsTotal / 1000));
            }
            if ($showGpm === 0 && $liveImpressions > 0) {
                $showGpm = (int) round($gmv / ($liveImpressions / 1000));
            }
            if ($gmvPerHour === 0 && $durationMinutes > 0) {
                $gmvPerHour = (int) round($gmv / ($durationMinutes / 60));
            }
            if ($aov === 0 && ($mainOrders > 0 || $ordersCount > 0)) {
                $aov = (int) round($gmv / max(1, $mainOrders > 0 ? $mainOrders : $ordersCount));
            }
        }

        $extraMetrics = array_filter([
            'creator_username' => $creatorUser !== '' ? $creatorUser : null,
            'creator_nickname' => $creatorNick !== '' ? $creatorNick : null,
            'avg_viewing_duration_per_viewer' => $this->pickInt($sources, ['avg_viewing_duration_per_viewer']) ?: null,
            'impressions_per_hour' => $this->pickInt($sources, ['impressions_per_hour']) ?: null,
            'like_rate_pct' => $this->pickFloat($sources, ['like_rate']) > 0 ? round($this->pickFloat($sources, ['like_rate']), 2) : null,
            'share_rate_pct' => $this->pickPercent($sources, ['share_rate']) > 0 ? $this->pickPercent($sources, ['share_rate']) : null,
            'follow_rate_pct' => $this->pickPercent($sources, ['follow_rate']) > 0 ? $this->pickPercent($sources, ['follow_rate']) : null,
            'raw_currency' => $currencyRaw !== '' ? $currencyRaw : 'IDR',
            'needs_idr_reconciliation' => ! $isLocalIdr && ($directGmvPicked['raw_float'] > 0.0 || $attrGmvPicked['raw_float'] > 0.0 || $ordersCount > 0),
            'raw_usd_gmv' => ! $isLocalIdr && $directGmvPicked['raw_float'] > 0.0 ? round($directGmvPicked['raw_float'], 2) : null,
        ], static fn (mixed $v): bool => $v !== null && $v !== false);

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
            'live_impressions' => $liveImpressions,
            'enter_room_rate_pct' => $enterRoomRatePct,
            'unique_viewers' => $uniqueViewers,
            'viewers_total' => $viewersTotal,
            'peak_viewers' => $this->pickInt($sources, ['peak_viewers', 'max_concurrent_viewers', 'pcu', 'pcv', 'max_viewers', 'acuv', 'avg_concurrent_viewers']),
            'acu' => $this->pickInt($sources, ['acu', 'acuv', 'avg_concurrent_viewers']),
            'engaged_viewers' => $engagedViewers,
            'over_1m_view_rate_pct' => $over1mRatePct,
            'avg_watch_seconds' => (int) round($this->pickFloat($sources, ['avg_watch_seconds', 'avg_viewing_duration', 'avg_watch_duration', 'average_stay_time', 'avg_stay_time'])),
            'new_followers' => $this->pickInt($sources, ['new_followers', 'followers_gained', 'fans_increment', 'followers']),
            'likes_count' => $this->pickInt($sources, ['likes', 'like_count']),
            'comments_count' => $this->pickInt($sources, ['comments', 'comment_count']),
            'comment_rate_pct' => $this->pickPercent($sources, ['comment_rate', 'comments_rate']),
            'shares_count' => $this->pickInt($sources, ['shares', 'share_count']),
            'product_clicks' => $productClicks,
            'add_to_cart_count' => $addToCartCount,
            'product_impressions' => $this->pickInt($sources, ['product_impressions', 'sku_impressions']),
            'products_pinned' => $this->pickInt($sources, ['products_added', 'products_pinned', 'product_count']),
            'ctr_pct' => $this->pickPercent($sources, ['live_ctr', 'click_through_rate', 'ctr', 'product_click_rate']),
            'click_to_order_pct' => $this->pickPercent($sources, ['ctor', 'main_order_ctor', 'click_to_order_rate', 'conversion_rate']),
            'ctor_sku_pct' => $this->pickPercent($sources, ['ctor_sku_order', 'sku_order_ctor']),
            'order_rate_sku_pct' => $this->pickPercent($sources, ['order_rate_sku_orders', 'sku_order_rate', 'order_rate']),
            'payment_rate_pct' => $this->pickPercent($sources, ['payment_rate']),
            'orders_count' => $ordersCount,
            'main_orders_count' => $mainOrders,
            'created_sku_orders_count' => $createdSkuOrders,
            'buyers_count' => $buyersCount,
            'units_sold' => $unitsSold,
            'gmv' => $gmv,
            'attributed_gmv' => $attributedGmv,
            'watch_gpm' => $watchGpm,
            'show_gpm' => $showGpm,
            'gmv_per_hour' => $gmvPerHour,
            'avg_price' => $avgPrice,
            'aov' => $aov,
            'ad_spend' => $adSpend,
            'extra_metrics' => $extraMetrics,
            'products' => $this->extractAnalyticsProducts($row),
        ];
    }

    /**
     * "Story" LIVE: angka per menit sebuah sesi (Get Shop LIVE Minute Performance 202510).
     * Menurut dokumentasi TikTok, data ini tersedia setelah LIVE selesai dan hanya
     * untuk akun resmi/marketing toko. Sekaligus menangkap ringkasan `overall` (IDR asli).
     *
     * @return list<array{captured_at: Carbon, current_viewers: int, entering_viewers: int, views_total: int, impressions: int, likes_count: int, comments_count: int, shares_count: int, product_clicks: int, orders_count: int, units_sold: int, gmv: int}>
     */
    public function fetchLiveMinutePerformance(Channel $channel, string $liveId): array
    {
        if (! $this->isConfigured($channel) || trim($liveId) === '') {
            return [];
        }

        $items = [];
        $pageToken = '';
        $overallCaptured = null;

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
            if ($overallCaptured === null && isset($data['performance']['overall']) && is_array($data['performance']['overall'])) {
                $ov = $data['performance']['overall'];
                $ovGmv = $this->pickMoneyWithCurrency([$ov], ['gmv', 'direct_gmv']);
                $overallCaptured = [
                    'gmv' => ($ovGmv['currency'] === '' || strtoupper($ovGmv['currency']) === 'IDR') ? $ovGmv['amount'] : 0,
                    'currency' => strtoupper($ovGmv['currency'] ?: 'IDR'),
                    'views' => max(0, (int) ($ov['impressions'] ?? $ov['views'] ?? 0)),
                    'unique_viewers' => max(0, (int) ($ov['unique_viewers'] ?? 0)),
                    'items_sold' => max(0, (int) ($ov['items_sold'] ?? 0)),
                    'duration' => max(0, (int) ($ov['duration'] ?? 0)),
                    'live_title' => trim((string) ($ov['live_title'] ?? '')) ?: null,
                ];
            }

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

        if ($overallCaptured !== null) {
            $this->lastLiveMinuteOverall[$liveId] = $overallCaptured;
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

            // Ada API yang memberi view kumulatif, ada yang per menit: simpan sebagai kumulatif
            // sekaligus simpan jumlah penonton baru masuk pada menit ini (entering_viewers).
            $cumulative = $row['total_views'] ?? $row['cumulative_views'] ?? null;
            $minuteViews = $this->pickInt($sources, ['views', 'live_views', 'enter_count', 'enter_room_count', 'room_views', 'view_count']);
            $views = $cumulative !== null
                ? max(0, (int) $cumulative)
                : $views + $minuteViews;

            $rows[] = [
                'captured_at' => $at,
                'current_viewers' => $this->pickInt($sources, ['viewers', 'current_online_users', 'online_users', 'concurrent_viewers', 'online_viewers', 'current_viewers', 'ccu', 'acuv', 'acu', 'live_viewers', 'active_viewers', 'room_viewers']),
                'entering_viewers' => $minuteViews,
                'views_total' => $views,
                'impressions' => $this->pickInt($sources, ['impressions', 'live_impressions']),
                'likes_count' => $this->pickInt($sources, ['likes', 'like_count', 'new_likes']),
                'comments_count' => $this->pickInt($sources, ['comments', 'comment_count']),
                'shares_count' => $this->pickInt($sources, ['shares', 'share_count']),
                'product_clicks' => $this->pickInt($sources, ['product_clicks', 'produt_clicks', 'sku_clicks']),
                'orders_count' => $this->pickInt($sources, ['sku_orders', 'created_sku_orders', 'orders', 'orders_count', 'paid_orders', 'main_orders']),
                'units_sold' => $this->pickInt($sources, ['units_sold', 'items_sold']),
                'gmv' => $this->pickMoney($sources, ['gmv', 'direct_gmv', 'live_gmv']),
            ];
        }

        usort($rows, fn (array $a, array $b): int => $a['captured_at'] <=> $b['captured_at']);

        return $rows;
    }

    /**
     * Tarik rincian performa setiap produk yang dipin/ditampilkan dalam ruang TikTok LIVE
     * (`GET /analytics/202512/shop/{live_id}/products_performance`, mengembalikan nominal IDR asli).
     * Menangani typo resmi TikTok `produt_clicks` sekaligus `product_clicks`.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchLiveProductsPerformance(Channel $channel, string $liveId): array
    {
        if (! $this->isConfigured($channel) || trim($liveId) === '') {
            return [];
        }

        try {
            $res = $this->callApi($channel, 'GET', '/analytics/202512/shop/'.rawurlencode(trim($liveId)).'/products_performance', [
                'currency' => 'LOCAL',
                'page_size' => 50,
            ]);

            if (((int) ($res['code'] ?? -1)) !== 0) {
                return [];
            }

            $data = (array) ($res['data'] ?? []);
            $items = $data['products'] ?? $data['product_performance_list'] ?? $data['list'] ?? [];
            if (! is_array($items)) {
                return [];
            }

            $out = [];
            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $sales = is_array($item['sales'] ?? null) ? $item['sales'] : [];
                $traffic = is_array($item['traffic'] ?? null) ? $item['traffic'] : [];
                $ctorObj = is_array($traffic['click_to_order_rate'] ?? null) ? $traffic['click_to_order_rate'] : [];
                $gpmObj = is_array($traffic['gpm'] ?? null) ? $traffic['gpm'] : [];

                $productId = trim((string) ($item['id'] ?? $item['product_id'] ?? ''));
                $sku = trim((string) ($item['seller_sku'] ?? $item['sku'] ?? ''));
                $name = trim((string) ($item['name'] ?? $item['product_name'] ?? ''));
                if ($productId === '' && $sku === '' && $name === '') {
                    continue;
                }

                $directGmv = $this->pickMoney([$sales, $item], ['direct_gmv', 'gmv']);
                $avgPrice = $this->pickMoney([$sales, $item], ['avg_price', 'average_price']);
                $watchGpm = $this->pickMoney([$gpmObj, $traffic, $item], ['watch_gpm', 'gpm']);
                $clicks = $this->pickInt([$traffic, $item], ['product_clicks', 'produt_clicks', 'clicks']);
                $impressions = $this->pickInt([$traffic, $item], ['product_impressions', 'impressions']);
                $atc = $this->pickInt([$traffic, $item], ['add_to_cart_count', 'atc']);
                $mainOrders = $this->pickInt([$sales, $item], ['main_orders', 'orders']);
                $skuOrders = $this->pickInt([$sales, $item], ['sku_orders', 'created_sku_orders']);
                $createdSkuOrders = $this->pickInt([$sales, $item], ['created_sku_orders', 'sku_orders']);
                $itemsSold = $this->pickInt([$sales, $item], ['items_sold', 'units_sold']);
                $customers = $this->pickInt([$sales, $item], ['customers', 'buyers']);

                $out[] = [
                    'product_id' => $productId,
                    'sku' => $sku,
                    'name' => mb_substr($name !== '' ? $name : ($sku !== '' ? $sku : "Produk #{$productId}"), 0, 180),
                    'impressions' => $impressions,
                    'clicks' => $clicks,
                    'atc' => $atc,
                    'ctr_pct' => $this->pickPercent([$traffic, $item], ['ctr', 'click_through_rate']),
                    'ctor_main_pct' => $this->pickPercent([$ctorObj, $traffic, $item], ['main_order_ctor', 'ctor']),
                    'ctor_sku_pct' => $this->pickPercent([$ctorObj, $traffic, $item], ['sku_order_ctor', 'ctor_sku_order']),
                    'main_orders' => $mainOrders,
                    'sku_orders' => $skuOrders,
                    'created_sku_orders' => $createdSkuOrders,
                    'items_sold' => $itemsSold,
                    'customers' => $customers,
                    'direct_gmv' => $directGmv,
                    'avg_price' => $avgPrice,
                    'watch_gpm' => $watchGpm,
                    'payment_rate_pct' => $this->pickPercent([$sales, $item], ['payment_rate']),
                    'pinned' => true,
                ];
            }

            usort($out, static fn (array $a, array $b): int => [$b['direct_gmv'], $b['items_sold'], $b['clicks'], $b['impressions']] <=> [$a['direct_gmv'], $a['items_sold'], $a['clicks'], $a['impressions']]);

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Tarik rincian sumber trafik resmi TikTok LIVE (`GET /analytics/202612/shop_lives/{live_id}/traffic_performance`):
     * For You Feed (+ LIVE preview, LIVE swipe), LIVE feed, Search, Inbox, Following, Shop tab, Other channels.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchLiveTrafficPerformance(Channel $channel, string $liveId): array
    {
        if (! $this->isConfigured($channel) || trim($liveId) === '') {
            return [];
        }

        try {
            $res = $this->callApi($channel, 'GET', '/analytics/202612/shop_lives/'.rawurlencode(trim($liveId)).'/traffic_performance', [
                'currency' => 'LOCAL',
            ]);

            if (((int) ($res['code'] ?? -1)) !== 0) {
                return [];
            }

            $sources = $res['data']['summary_sources'] ?? [];
            if (! is_array($sources)) {
                return [];
            }

            $rows = [];
            $topImpTotal = 0;
            $topViewsTotal = 0;
            $topGmvRawTotal = 0.0;

            foreach ($sources as $src) {
                if (! is_array($src)) {
                    continue;
                }
                $code = trim((string) ($src['traffic_source_code'] ?? ''));
                $name = trim((string) ($src['traffic_source_name'] ?? $code));
                $parent = trim((string) ($src['parent_traffic_source_code'] ?? ''));
                $imp = max(0, (int) ($src['impressions'] ?? 0));
                $views = max(0, (int) ($src['views'] ?? 0));
                $gmvPicked = $this->pickMoneyWithCurrency([$src], ['live_attributed_gmv', 'direct_gmv', 'gmv']);

                if ($code === '' || ($imp === 0 && $views === 0 && $gmvPicked['raw_float'] <= 0.0)) {
                    continue;
                }

                if ($parent === '') {
                    $topImpTotal += $imp;
                    $topViewsTotal += $views;
                    $topGmvRawTotal += $gmvPicked['raw_float'];
                }

                $rows[] = [
                    'code' => $code,
                    'name' => $name,
                    'parent' => $parent !== '' ? $parent : null,
                    'impressions' => $imp,
                    'views' => $views,
                    'enter_room_rate_pct' => $this->pickPercent([$src], ['enter_room_rate']),
                    'product_click_rate_pct' => $this->pickPercent([$src], ['product_click_rate', 'ctr']),
                    'ctor_sku_pct' => $this->pickPercent([$src], ['ctor_sku_order', 'ctor']),
                    'gmv_raw' => round($gmvPicked['raw_float'], 4),
                    'gmv_currency' => strtoupper($gmvPicked['currency'] ?: 'IDR'),
                    'gmv_idr' => strtoupper($gmvPicked['currency'] ?: 'IDR') === 'IDR' ? $gmvPicked['amount'] : 0,
                ];
            }

            foreach ($rows as &$r) {
                $r['impressions_share_pct'] = $topImpTotal > 0 ? round(($r['impressions'] / $topImpTotal) * 100, 2) : 0.0;
                $r['views_share_pct'] = $topViewsTotal > 0 ? round(($r['views'] / $topViewsTotal) * 100, 2) : 0.0;
                $r['gmv_share_pct'] = $topGmvRawTotal > 0.0 ? round(($r['gmv_raw'] / $topGmvRawTotal) * 100, 2) : 0.0;
            }
            unset($r);

            $parents = array_values(array_filter($rows, static fn (array $r): bool => $r['parent'] === null));
            $childrenByParent = [];
            foreach ($rows as $r) {
                if ($r['parent'] !== null) {
                    $childrenByParent[$r['parent']][] = $r;
                }
            }
            usort($parents, static fn (array $a, array $b): int => [$b['gmv_share_pct'], $b['impressions'], $b['views']] <=> [$a['gmv_share_pct'], $a['impressions'], $a['views']]);

            $ordered = [];
            foreach ($parents as $p) {
                $ordered[] = $p;
                $kids = $childrenByParent[$p['code']] ?? [];
                usort($kids, static fn (array $a, array $b): int => [$b['impressions'], $b['views']] <=> [$a['impressions'], $a['views']]);
                foreach ($kids as $k) {
                    $ordered[] = $k;
                }
            }

            return $ordered;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Tarik rincian produk terjual per ruang TikTok LIVE untuk tautan SKU pivot.
     *
     * @return list<array{sku: string, external_product_id: string, units: int}>
     */
    public function fetchLiveProducts(Channel $channel, string $liveId, ?Carbon $start = null, ?Carbon $end = null): array
    {
        return array_values(array_map(
            static fn (array $p): array => [
                'sku' => (string) ($p['sku'] ?? ''),
                'external_product_id' => (string) ($p['product_id'] ?? ''),
                'units' => max(0, (int) ($p['items_sold'] ?? 0)),
            ],
            $this->fetchLiveProductsPerformance($channel, $liveId)
        ));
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
        return $this->pickMoneyWithCurrency($sources, $keys)['amount'];
    }

    /**
     * @param  list<array<string, mixed>>  $sources
     * @param  list<string>  $keys
     * @return array{amount: int, raw_float: float, currency: string}
     */
    private function pickMoneyWithCurrency(array $sources, array $keys): array
    {
        foreach ($keys as $key) {
            foreach ($sources as $src) {
                if (array_key_exists($key, $src) && $src[$key] !== null && $src[$key] !== '') {
                    $val = $src[$key];
                    $currency = is_array($val) ? trim((string) ($val['currency'] ?? '')) : '';
                    $raw = is_array($val) ? ($val['amount'] ?? $val['value'] ?? 0) : $val;
                    $clean = is_int($raw) || is_float($raw)
                        ? (string) $raw
                        : (preg_replace('/[^0-9.\-]/', '', (string) $raw) ?? '');
                    $float = $clean === '' ? 0.0 : max(0.0, (float) $clean);

                    return [
                        'amount' => (int) round($float),
                        'raw_float' => $float,
                        'currency' => $currency,
                    ];
                }
            }
        }

        return ['amount' => 0, 'raw_float' => 0.0, 'currency' => ''];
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
            // Endpoint 202512 menaruh jumlah terjual di dalam sales.items_sold.
            $units = max(0, (int) ($item['units_sold'] ?? $item['items_sold'] ?? $item['sales']['items_sold'] ?? $item['quantity'] ?? 0));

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
                    $err = $this->classifyAffiliateApiError(
                        $code,
                        $msg,
                        'Read Seller Affiliate Collaboration (seller.affiliate_collaboration.read)',
                    );

                    if ($err['scope_missing']) {
                        $scopeMissing = true;
                        $lastError = $err['message'];
                        $pathFailed = true;
                        break;
                    }

                    if ($err['version_unsupported']) {
                        $versionUnsupported = true;
                        $lastError = $err['message'];
                        $pathFailed = true;
                        break;
                    }

                    $lastError = $err['message'];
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
                $err = $this->classifyAffiliateApiError(
                    $code,
                    $msg,
                    'Read Creator Marketplace (seller.creator_marketplace.read)',
                );

                if ($err['scope_missing']) {
                    $scopeMissing = true;
                    $lastError = $err['message'];
                    break;
                }

                if ($err['version_unsupported']) {
                    $lastError = $err['message'];

                    continue;
                }

                $lastError = $err['message'];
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

            $normalizedCreator = $this->normalizeMarketplaceCreatorRow($matched, $cleanHandle);

            return [
                'ok' => true,
                'found' => true,
                'status' => 'verified',
                'message' => "Terverifikasi di TikTok Shop: @{$cleanHandle} ({$normalizedCreator['followers']} followers).",
                'creator' => $normalizedCreator,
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

        $err = $this->classifyAffiliateApiError(
            $code,
            $msg,
            'Seller Affiliate Collaboration (seller.affiliate_collaboration.write)',
        );

        return [
            'ok' => false,
            'scope_missing' => $err['scope_missing'],
            'share_link' => null,
            'message' => $err['expired']
                ? $err['message'].' Link pelacak JUNSO (/t/...) tetap aktif dan mencatat klik.'
                : ($err['scope_missing']
                    ? $err['message'].' Link pelacak JUNSO (/t/...) tetap aktif dan mencatat klik.'
                    : "TikTok menolak membuat link untuk ID {$collaborationId} [TikTok code {$code}: {$msg}]. Pastikan itu ID Target Collaboration (bukan ID produk): TikTok tidak menyediakan link promosi dari ID produk untuk akun seller. Link pelacak JUNSO (/t/...) tetap aktif."),
        ];
    }

    /**
     * Daftar produk Open Collaboration aktif di TikTok Shop Affiliate Seller API.
     * Memerlukan scope `seller.affiliate_collaboration.read`.
     *
     * @return array{ok: bool, scope_missing: bool, message: string, items: list<array<string, mixed>>}
     */
    public function fetchOpenCollaborations(Channel $channel, ?string $search = null, int $pageSize = 30): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'items' => []];
        }

        $body = [];
        $keyword = trim((string) $search);
        if ($keyword !== '') {
            $body['title_keyword'] = $keyword;
        }

        $paths = [
            '/affiliate_seller/202412/open_collaborations/search',
            '/affiliate_seller/202409/open_collaborations/search',
            '/affiliate_seller/202501/open_collaborations/search',
        ];

        $lastError = 'Tidak dapat memuat Open Collaboration dari TikTok Shop.';
        $scopeMissing = false;

        foreach ($paths as $path) {
            try {
                $res = $this->callApi($channel, 'POST', $path, ['page_size' => max(1, min(20, $pageSize))], $body);
            } catch (Throwable $e) {
                $lastError = $e->getMessage();

                continue;
            }

            $code = (int) ($res['code'] ?? -1);
            $msg = (string) ($res['message'] ?? 'Respon Open Collaboration tidak valid.');
            if ($code !== 0) {
                $err = $this->classifyAffiliateApiError($code, $msg, 'Read Seller Affiliate Collaboration (seller.affiliate_collaboration.read)');
                $lastError = $err['message'];
                if ($err['scope_missing']) {
                    $scopeMissing = true;
                    break;
                }
                if ($err['version_unsupported']) {
                    continue;
                }
                break;
            }

            $data = (array) ($res['data'] ?? []);
            $rawList = (array) ($data['open_collaborations'] ?? $data['products'] ?? $data['items'] ?? []);
            $items = [];

            foreach ($rawList as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $product = is_array($row['product'] ?? null) ? $row['product'] : $row;
                $productId = trim((string) ($product['id'] ?? $row['product_id'] ?? $row['id'] ?? ''));
                if ($productId === '') {
                    continue;
                }

                $commBps = (int) ($row['current_commission']['rate'] ?? $row['commission_rate'] ?? $product['commission_rate'] ?? 0);
                // Beberapa endpoint mengembalikan angka 100-8000 (bps) atau 1000-80000 (1e-4). Normalisasikan ke bps (100 = 1%).
                if ($commBps > 10000) {
                    $commBps = (int) round($commBps / 10);
                }

                $imageUrl = (string) ($product['main_image_url'] ?? $product['image_url'] ?? $row['image_url'] ?? '');
                if ($imageUrl === '' && is_array($product['images'][0] ?? null)) {
                    $imageUrl = (string) ($product['images'][0]['url'] ?? $product['images'][0]['urls'][0] ?? '');
                }

                $items[] = [
                    'open_collaboration_id' => (string) ($row['id'] ?? $row['open_collaboration_id'] ?? $productId),
                    'product_id' => $productId,
                    'title' => trim((string) ($product['title'] ?? $product['name'] ?? $row['title'] ?? 'Produk TikTok #'.$productId)),
                    'image_url' => $imageUrl !== '' ? $imageUrl : null,
                    'commission_rate_bps' => max(0, $commBps),
                    'commission_percent' => round(max(0, $commBps) / 100, 2),
                    'require_approval' => (bool) ($row['require_seller_approve_creator'] ?? $row['is_approval_required'] ?? $row['require_approval'] ?? false),
                    'status' => strtoupper((string) ($product['status'] ?? $row['status'] ?? 'ACTIVE')),
                    'creator_count' => (int) ($row['showcase_creator_count'] ?? $row['creator_count'] ?? $row['joined_creator_count'] ?? 0),
                    'sales_count' => (int) ($row['content_creator_count'] ?? $row['units_sold'] ?? $row['sales_count'] ?? 0),
                    'price' => $this->extractMoneyInt($product['sales_price'] ?? $product['original_price'] ?? $product['price'] ?? $row['price'] ?? 0),
                ];
            }

            return [
                'ok' => true,
                'scope_missing' => false,
                'message' => count($items) > 0
                    ? count($items).' produk aktif di Open Collaboration TikTok Shop.'
                    : 'Belum ada produk yang didaftarkan ke Open Collaboration TikTok Shop.',
                'items' => $items,
            ];
        }

        return [
            'ok' => false,
            'scope_missing' => $scopeMissing,
            'message' => $lastError,
            'items' => [],
        ];
    }

    /**
     * Tambah atau perbarui komisi produk di Open Collaboration TikTok Shop.
     * Memerlukan scope `seller.affiliate_collaboration.write`.
     *
     * @return array{ok: bool, scope_missing: bool, open_collaboration_id: string|null, message: string}
     */
    public function upsertOpenCollaboration(Channel $channel, string $productId, int $commissionRateBps, bool $requireApproval = false): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'open_collaboration_id' => null, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        $productId = trim($productId);
        $commissionRateBps = max(100, min(8000, $commissionRateBps));
        $body = [
            'product_id' => $productId,
            'commission_rate' => $commissionRateBps,
            'require_seller_approve_creator' => $requireApproval,
        ];

        $paths = [
            '/affiliate_seller/202412/open_collaborations',
            '/affiliate_seller/202405/open_collaborations',
            '/affiliate_seller/202409/open_collaborations',
            '/affiliate_seller/202501/open_collaborations',
        ];

        $lastError = 'Gagal menyimpan pengaturan Open Collaboration di TikTok Shop.';
        $scopeMissing = false;

        foreach ($paths as $path) {
            try {
                $res = $this->callApi($channel, 'POST', $path, [], $body);
            } catch (Throwable $e) {
                $lastError = $e->getMessage();

                continue;
            }

            $code = (int) ($res['code'] ?? -1);
            $msg = (string) ($res['message'] ?? 'Respon TikTok Open Collaboration tidak valid.');
            if ($code === 0) {
                $collabId = (string) ($res['data']['open_collaboration']['id'] ?? $res['data']['open_collaboration_id'] ?? $res['data']['id'] ?? $productId);
                $pct = round($commissionRateBps / 100, 2);

                return [
                    'ok' => true,
                    'scope_missing' => false,
                    'open_collaboration_id' => $collabId,
                    'message' => "Open Collaboration produk berhasil disimpan dengan komisi {$pct}%.",
                ];
            }

            $err = $this->classifyAffiliateApiError($code, $msg, 'Manage Seller Affiliate Collaboration (seller.affiliate_collaboration.write)');
            $lastError = $err['message'];
            if ($err['scope_missing']) {
                $scopeMissing = true;
                break;
            }
            if ($err['version_unsupported']) {
                continue;
            }
            break;
        }

        return [
            'ok' => false,
            'scope_missing' => $scopeMissing,
            'open_collaboration_id' => null,
            'message' => $lastError,
        ];
    }

    /**
     * Hapus produk dari Open Collaboration TikTok Shop.
     *
     * @return array{ok: bool, scope_missing: bool, message: string}
     */
    public function deleteOpenCollaboration(Channel $channel, string $productId): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        $productId = trim($productId);
        $paths = [
            "/affiliate_seller/202409/open_collaborations/products/{$productId}",
            "/affiliate_seller/202412/open_collaborations/products/{$productId}",
            "/affiliate_seller/202405/open_collaborations/products/{$productId}",
            "/affiliate_seller/202409/open_collaborations/{$productId}",
        ];

        $lastError = 'Gagal menghapus produk dari Open Collaboration TikTok Shop.';
        $scopeMissing = false;

        foreach ($paths as $path) {
            try {
                $res = $this->callApi($channel, 'DELETE', $path, [], null);
            } catch (Throwable $e) {
                $lastError = $e->getMessage();

                continue;
            }

            $code = (int) ($res['code'] ?? -1);
            $msg = (string) ($res['message'] ?? 'Respon hapus Open Collaboration tidak valid.');
            if ($code === 0) {
                return [
                    'ok' => true,
                    'scope_missing' => false,
                    'message' => 'Produk berhasil dikeluarkan dari Open Collaboration TikTok Shop.',
                ];
            }

            $err = $this->classifyAffiliateApiError($code, $msg, 'Manage Seller Affiliate Collaboration (seller.affiliate_collaboration.write)');
            $lastError = $err['message'];
            if ($err['scope_missing']) {
                $scopeMissing = true;
                break;
            }
            if ($err['version_unsupported']) {
                continue;
            }
            break;
        }

        return [
            'ok' => false,
            'scope_missing' => $scopeMissing,
            'message' => $lastError,
        ];
    }

    /**
     * Ambil aturan sampel (Free Sample dan Refundable Sample) untuk produk Open Collaboration.
     * Endpoint resmi: `GET /affiliate_seller/202410/open_collaborations/sample_rules`.
     *
     * @param  list<string>  $productIds
     * @return array{ok: bool, scope_missing: bool, message: string, rules: array<string, array<string, mixed>>}
     */
    public function fetchOpenCollaborationSampleRules(Channel $channel, array $productIds): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'rules' => []];
        }

        $cleanIds = array_values(array_unique(array_filter(array_map(static fn ($id): string => trim((string) $id), $productIds))));
        if ($cleanIds === []) {
            return ['ok' => true, 'scope_missing' => false, 'message' => 'Tidak ada ID produk untuk dicek.', 'rules' => []];
        }

        try {
            $res = $this->callApi(
                $channel,
                'GET',
                '/affiliate_seller/202410/open_collaborations/sample_rules',
                ['product_ids' => implode(',', array_slice($cleanIds, 0, 20))],
                null,
            );
        } catch (Throwable $e) {
            return ['ok' => false, 'scope_missing' => false, 'message' => $e->getMessage(), 'rules' => []];
        }

        $code = (int) ($res['code'] ?? -1);
        $msg = (string) ($res['message'] ?? 'Respon aturan sampel tidak valid.');
        if ($code !== 0) {
            $err = $this->classifyAffiliateApiError($code, $msg, 'Read Seller Affiliate Collaboration (seller.affiliate_collaboration.read)');

            return ['ok' => false, 'scope_missing' => $err['scope_missing'], 'message' => $err['message'], 'rules' => []];
        }

        $rules = [];
        foreach ((array) ($res['data']['sample_rules'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $pid = trim((string) ($row['product_id'] ?? ''));
            if ($pid === '') {
                continue;
            }
            $thresholds = is_array($row['thresholds'] ?? null) ? $row['thresholds'] : [];
            $refundable = is_array($row['refundable_sample_rule'] ?? null) ? $row['refundable_sample_rule'] : [];
            $rules[$pid] = [
                'product_id' => $pid,
                'status' => strtoupper((string) ($row['status'] ?? 'NOT_CREATED')),
                'sample_quota' => max(0, (int) ($row['sample_quota'] ?? 0)),
                'is_sample_time_unlimited' => (bool) ($row['is_sample_time_unlimited'] ?? true),
                'start_time' => isset($row['start_time']) && is_numeric($row['start_time']) ? Carbon::createFromTimestamp((int) $row['start_time'])->toIso8601String() : null,
                'end_time' => isset($row['end_time']) && is_numeric($row['end_time']) ? Carbon::createFromTimestamp((int) $row['end_time'])->toIso8601String() : null,
                'min_follower_count' => isset($thresholds['minimum_follower_count']) ? (int) $thresholds['minimum_follower_count'] : (isset($thresholds['min_follower_count']) ? (int) $thresholds['min_follower_count'] : 0),
                'min_avg_video_views' => isset($thresholds['minimum_avg_ec_video_views']) ? (int) $thresholds['minimum_avg_ec_video_views'] : 0,
                'predicted_fulfillment_rank' => (string) ($thresholds['predicted_fulfillment_rank'] ?? 'UNKNOWN'),
                'refundable_enabled' => (bool) ($refundable['is_enrolled'] ?? false),
                'refundable_min_sales' => max(0, (int) ($refundable['min_sale_count'] ?? 0)),
            ];
        }

        return [
            'ok' => true,
            'scope_missing' => false,
            'message' => count($rules).' aturan sampel Open Collaboration dimuat.',
            'rules' => $rules,
        ];
    }

    /**
     * Simpan atau perbarui aturan sampel (Free Sample / Refundable Sample) untuk produk Open Collaboration.
     * Endpoint resmi: `POST /affiliate_seller/202410/open_collaborations/sample_rules`.
     *
     * @param  array<string, mixed>  $rulePayload
     * @return array{ok: bool, scope_missing: bool, message: string}
     */
    public function saveOpenCollaborationSampleRule(Channel $channel, array $rulePayload): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        $body = [
            'product_id' => trim((string) ($rulePayload['product_id'] ?? '')),
            'sample_rules' => [
                [
                    'sample_quota' => max(0, (int) ($rulePayload['sample_quota'] ?? 0)),
                    'is_sample_time_unlimited' => (bool) ($rulePayload['is_sample_time_unlimited'] ?? true),
                    'thresholds' => array_filter([
                        'minimum_follower_count' => ($rulePayload['min_follower_count'] ?? 0) > 0 ? (int) $rulePayload['min_follower_count'] : null,
                        'minimum_avg_ec_video_views' => ($rulePayload['min_avg_video_views'] ?? 0) > 0 ? (int) $rulePayload['min_avg_video_views'] : null,
                        'predicted_fulfillment_rank' => ! empty($rulePayload['predicted_fulfillment_rank']) && $rulePayload['predicted_fulfillment_rank'] !== 'UNKNOWN'
                            ? (string) $rulePayload['predicted_fulfillment_rank']
                            : null,
                    ], static fn ($v): bool => $v !== null),
                    'refundable_sample_rule' => [
                        'is_enrolled' => (bool) ($rulePayload['refundable_enabled'] ?? false),
                        'min_sale_count' => max(1, (int) ($rulePayload['refundable_min_sales'] ?? 3)),
                    ],
                ],
            ],
        ];

        $paths = [
            '/affiliate_seller/202410/open_collaborations/sample_rules',
            '/affiliate_seller/202508/open_collaborations/sample_rules',
        ];
        $lastError = 'Gagal menyimpan aturan sampel Open Collaboration.';
        $scopeMissing = false;

        foreach ($paths as $path) {
            try {
                $res = $this->callApi($channel, 'POST', $path, [], $body);
            } catch (Throwable $e) {
                $lastError = $e->getMessage();

                continue;
            }

            $code = (int) ($res['code'] ?? -1);
            $msg = (string) ($res['message'] ?? 'Respon simpan aturan sampel tidak valid.');
            if ($code === 0) {
                return [
                    'ok' => true,
                    'scope_missing' => false,
                    'message' => 'Aturan sampel Open Collaboration berhasil disimpan di TikTok Shop.',
                ];
            }

            $err = $this->classifyAffiliateApiError($code, $msg, 'Manage Seller Affiliate Collaboration (seller.affiliate_collaboration.write)');
            $lastError = $err['message'];
            if ($err['scope_missing']) {
                $scopeMissing = true;
                break;
            }
            if ($err['version_unsupported']) {
                continue;
            }
            break;
        }

        return ['ok' => false, 'scope_missing' => $scopeMissing, 'message' => $lastError];
    }

    /**
     * Daftar kreator dan konten (video/LIVE) yang mempromosikan 1 produk di Open Collaboration.
     * Endpoint resmi: `GET /affiliate_seller/202508/open_collaborations/creator_content_details`.
     *
     * @return array{ok: bool, scope_missing: bool, message: string, creators: list<array<string, mixed>>, total_count: int}
     */
    public function fetchOpenCollaborationCreatorContent(Channel $channel, string $productId, int $pageSize = 20): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'creators' => [], 'total_count' => 0];
        }

        try {
            $res = $this->callApi(
                $channel,
                'GET',
                '/affiliate_seller/202508/open_collaborations/creator_content_details',
                [
                    'product_id' => trim($productId),
                    'page_size' => max(1, min(50, $pageSize)),
                ],
                null,
            );
        } catch (Throwable $e) {
            return ['ok' => false, 'scope_missing' => false, 'message' => $e->getMessage(), 'creators' => [], 'total_count' => 0];
        }

        $code = (int) ($res['code'] ?? -1);
        $msg = (string) ($res['message'] ?? 'Respon konten kreator Open Collaboration tidak valid.');
        if ($code !== 0) {
            $err = $this->classifyAffiliateApiError($code, $msg, 'Read Seller Affiliate Collaboration (seller.affiliate_collaboration.read)');

            return ['ok' => false, 'scope_missing' => $err['scope_missing'], 'message' => $err['message'], 'creators' => [], 'total_count' => 0];
        }

        $creators = [];
        foreach ((array) ($res['data']['creator_content_details'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $profile = is_array($row['creator_profile'] ?? null) ? $row['creator_profile'] : $row;
            $username = ltrim(trim((string) ($profile['username'] ?? '')), '@');
            $avatarUrl = is_array($profile['avatar'] ?? null)
                ? (string) ($profile['avatar']['url'] ?? '')
                : (string) ($profile['avatar_url'] ?? '');
            $endTs = isset($row['promotion_end_time']) && is_numeric($row['promotion_end_time']) ? (int) $row['promotion_end_time'] : null;

            $creators[] = [
                'creator_open_id' => (string) ($profile['creator_open_id'] ?? $row['creator_open_id'] ?? ''),
                'username' => $username !== '' ? '@'.$username : 'Kreator TikTok',
                'nickname' => trim((string) ($profile['nickname'] ?? '')) ?: null,
                'avatar_url' => $avatarUrl !== '' ? $avatarUrl : null,
                'followers' => max(0, (int) ($profile['follower_count'] ?? 0)),
                'video_count' => max(0, (int) ($row['video_count'] ?? 0)),
                'live_count' => max(0, (int) ($row['live_count'] ?? 0)),
                'promotion_status' => strtoupper((string) ($row['promotion_status'] ?? 'NORMAL')),
                'promotion_end_time' => $endTs && $endTs < 4102444800 ? Carbon::createFromTimestamp($endTs)->toIso8601String() : null,
            ];
        }

        return [
            'ok' => true,
            'scope_missing' => false,
            'message' => count($creators) > 0
                ? count($creators).' kreator aktif mempromosikan produk ini.'
                : 'Belum ada kreator yang menambahkan produk ini ke etalase.',
            'creators' => $creators,
            'total_count' => (int) ($res['data']['total_count'] ?? count($creators)),
        ];
    }

    /**
     * Cabut / hapus kreator tertentu dari produk Open Collaboration.
     * Endpoint resmi: `POST /affiliate_seller/202508/open_collaborations/{open_collaboration_id}/remove_creator`.
     *
     * @return array{ok: bool, scope_missing: bool, message: string}
     */
    public function removeCreatorFromOpenCollaboration(Channel $channel, string $openCollaborationId, string $creatorOpenId, string $productId = ''): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        $oid = rawurlencode(trim($openCollaborationId));
        $body = array_filter([
            'creator_user_open_id' => trim($creatorOpenId),
            'product_id' => trim($productId) !== '' ? trim($productId) : null,
        ], static fn ($v): bool => $v !== null);

        $paths = [
            "/affiliate_seller/202508/open_collaborations/{$oid}/remove_creator",
            "/affiliate_seller/202405/open_collaborations/{$oid}/remove_creator",
        ];
        $lastError = 'Gagal menghapus kreator dari Open Collaboration.';
        $scopeMissing = false;

        foreach ($paths as $path) {
            try {
                $res = $this->callApi($channel, 'POST', $path, [], $body);
            } catch (Throwable $e) {
                $lastError = $e->getMessage();

                continue;
            }

            $code = (int) ($res['code'] ?? -1);
            $msg = (string) ($res['message'] ?? 'Respon hapus kreator tidak valid.');
            if ($code === 0) {
                return ['ok' => true, 'scope_missing' => false, 'message' => 'Kreator berhasil dihapus dari Open Collaboration.'];
            }

            $err = $this->classifyAffiliateApiError($code, $msg, 'Manage Seller Affiliate Collaboration (seller.affiliate_collaboration.write)');
            $lastError = $err['message'];
            if ($err['scope_missing']) {
                $scopeMissing = true;
                break;
            }
            if ($err['version_unsupported']) {
                continue;
            }
            break;
        }

        return ['ok' => false, 'scope_missing' => $scopeMissing, 'message' => $lastError];
    }

    /**
     * Daftar kampanye Target Collaboration di TikTok Shop Affiliate Seller API.
     *
     * @return array{ok: bool, scope_missing: bool, message: string, items: list<array<string, mixed>>}
     */
    public function fetchTargetCollaborations(
        Channel $channel,
        int $pageSize = 20,
        string $status = 'ONGOING',
        ?string $keyword = null,
        string $freeSampleSetting = 'ALL',
    ): array {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'items' => []];
        }

        $paths = [
            '/affiliate_seller/202508/target_collaborations/search',
            '/affiliate_seller/202501/target_collaborations/search',
            '/affiliate_seller/202409/target_collaborations/search',
            '/affiliate_seller/202405/target_collaborations/search',
        ];

        $lastError = 'Tidak dapat memuat Target Collaboration dari TikTok Shop.';
        $scopeMissing = false;

        // TikTok 202508 mewajibkan page_size bernilai 20, 50, atau 100.
        $safePageSize = $pageSize >= 100 ? 100 : ($pageSize >= 50 ? 50 : 20);
        $statusNorm = strtoupper(trim($status));
        if (! in_array($statusNorm, ['ONGOING', 'EXPIRING', 'COMPLETED', 'CANCELING'], true)) {
            $statusNorm = 'ONGOING';
        }

        $body = [
            'collaboration_status' => $statusNorm,
        ];
        if (strtoupper(trim($freeSampleSetting)) === 'WITH_FREE_SAMPLE') {
            $body['free_sample_setting'] = 'WITH_FREE_SAMPLE';
        }
        $cleanKeyword = trim((string) $keyword);
        if ($cleanKeyword !== '') {
            $body['search_param'] = [
                'keyword_type' => 'TARGET_COLLABORATION_NAME',
                'keyword' => $cleanKeyword,
            ];
        }

        foreach ($paths as $path) {
            try {
                $res = $this->callApi($channel, 'POST', $path, ['page_size' => $safePageSize], $body);
            } catch (Throwable $e) {
                $lastError = $e->getMessage();

                continue;
            }

            $code = (int) ($res['code'] ?? -1);
            $msg = (string) ($res['message'] ?? 'Respon Target Collaboration tidak valid.');
            if ($code !== 0) {
                $err = $this->classifyAffiliateApiError($code, $msg, 'Read Seller Affiliate Collaboration (seller.affiliate_collaboration.read)');
                $lastError = $err['message'];
                if ($err['scope_missing']) {
                    $scopeMissing = true;
                    break;
                }
                if ($err['version_unsupported']) {
                    continue;
                }
                break;
            }

            $data = (array) ($res['data'] ?? []);
            $rawList = (array) ($data['target_collaborations'] ?? $data['collaborations'] ?? []);
            $items = [];

            foreach ($rawList as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $id = trim((string) ($row['id'] ?? $row['target_collaboration_id'] ?? ''));
                if ($id === '') {
                    continue;
                }

                $products = [];
                foreach ((array) ($row['products'] ?? []) as $p) {
                    if (! is_array($p)) {
                        continue;
                    }
                    $bps = (int) ($p['commission_rate'] ?? 0);
                    if ($bps > 10000) {
                        $bps = (int) round($bps / 10);
                    }
                    $products[] = [
                        'product_id' => (string) ($p['id'] ?? $p['product_id'] ?? ''),
                        'title' => (string) ($p['title'] ?? $p['name'] ?? ('Produk #'.($p['id'] ?? $p['product_id'] ?? ''))),
                        'commission_rate_bps' => max(0, $bps),
                        'commission_percent' => round(max(0, $bps) / 100, 2),
                    ];
                }

                $creators = [];
                foreach ((array) ($row['creator_user_open_ids'] ?? $row['creators'] ?? []) as $c) {
                    if (is_string($c) && trim($c) !== '') {
                        $creators[] = ['id' => trim($c), 'username' => trim($c)];
                    } elseif (is_array($c)) {
                        $u = (string) ($c['username'] ?? $c['handle'] ?? $c['creator_open_id'] ?? $c['id'] ?? '');
                        if ($u !== '') {
                            $creators[] = [
                                'id' => (string) ($c['creator_open_id'] ?? $c['creator_user_id'] ?? $c['id'] ?? $u),
                                'username' => str_starts_with($u, '@') ? $u : '@'.$u,
                            ];
                        }
                    }
                }

                $startTs = isset($row['start_time']) && is_numeric($row['start_time']) ? (int) $row['start_time'] : (isset($row['create_time']) && is_numeric($row['create_time']) ? (int) $row['create_time'] : null);
                $endTs = isset($row['end_time']) && is_numeric($row['end_time']) ? (int) $row['end_time'] : null;

                $items[] = [
                    'id' => $id,
                    'name' => trim((string) ($row['name'] ?? 'Kampanye Target #'.$id)),
                    'status' => strtoupper((string) ($row['status'] ?? $statusNorm)),
                    'start_time' => $startTs ? Carbon::createFromTimestamp($startTs)->toIso8601String() : null,
                    'end_time' => $endTs ? Carbon::createFromTimestamp($endTs)->toIso8601String() : null,
                    'message' => (string) ($row['message'] ?? ''),
                    'has_free_sample' => (bool) ($row['free_sample_rule']['has_free_sample'] ?? $row['has_free_sample'] ?? false),
                    'is_sample_approval_exempt' => (bool) ($row['free_sample_rule']['is_sample_approval_exempt'] ?? false),
                    'product_count' => (int) ($row['product_count'] ?? count($products)),
                    'creator_count' => (int) ($row['creator_invited_count'] ?? $row['creator_inivited_count'] ?? $row['creator_count'] ?? count($creators)),
                    'content_creator_count' => (int) ($row['content_creator_count'] ?? 0),
                    'products' => $products,
                    'creators' => $creators,
                ];
            }

            return [
                'ok' => true,
                'scope_missing' => false,
                'message' => count($items) > 0
                    ? count($items).' kampanye Target Collaboration ditemukan di TikTok Shop.'
                    : 'Belum ada kampanye Target Collaboration pada status ini.',
                'items' => $items,
            ];
        }

        return [
            'ok' => false,
            'scope_missing' => $scopeMissing,
            'message' => $lastError,
            'items' => [],
        ];
    }

    /**
     * Detail lengkap 1 kampanye Target Collaboration beserta seluruh kreator yang diundang dan statusnya.
     * Endpoint resmi: `GET /affiliate_seller/202508/target_collaborations/{id}`.
     *
     * @return array{ok: bool, scope_missing: bool, message: string, detail: array<string, mixed>|null}
     */
    public function fetchTargetCollaborationDetail(Channel $channel, string $targetCollaborationId): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'detail' => null];
        }

        $tid = rawurlencode(trim($targetCollaborationId));
        $paths = [
            "/affiliate_seller/202508/target_collaborations/{$tid}",
            "/affiliate_seller/202412/target_collaborations/{$tid}",
            "/affiliate_seller/202409/target_collaborations/{$tid}",
        ];
        $lastError = 'Gagal mengambil detail Target Collaboration.';
        $scopeMissing = false;

        foreach ($paths as $path) {
            try {
                $res = $this->callApi($channel, 'GET', $path, [], null);
            } catch (Throwable $e) {
                $lastError = $e->getMessage();

                continue;
            }

            $code = (int) ($res['code'] ?? -1);
            $msg = (string) ($res['message'] ?? 'Respon detail Target Collaboration tidak valid.');
            if ($code !== 0) {
                $err = $this->classifyAffiliateApiError($code, $msg, 'Read Seller Affiliate Collaboration (seller.affiliate_collaboration.read)');
                $lastError = $err['message'];
                if ($err['scope_missing']) {
                    $scopeMissing = true;
                    break;
                }
                if ($err['version_unsupported']) {
                    continue;
                }
                break;
            }

            $row = is_array($res['data']['target_collaboration'] ?? null)
                ? $res['data']['target_collaboration']
                : (is_array($res['data'] ?? null) ? $res['data'] : []);

            $products = [];
            foreach ((array) ($row['products'] ?? []) as $p) {
                if (! is_array($p)) {
                    continue;
                }
                $bps = (int) ($p['commission_rate'] ?? 0);
                if ($bps > 10000) {
                    $bps = (int) round($bps / 10);
                }
                $products[] = [
                    'product_id' => (string) ($p['id'] ?? $p['product_id'] ?? ''),
                    'title' => (string) ($p['title'] ?? $p['name'] ?? ('Produk #'.($p['id'] ?? $p['product_id'] ?? ''))),
                    'image_url' => (string) ($p['main_image_url'] ?? $p['image_url'] ?? '') ?: null,
                    'commission_rate_bps' => max(0, $bps),
                    'commission_percent' => round(max(0, $bps) / 100, 2),
                ];
            }

            $creators = [];
            foreach ((array) ($row['creators'] ?? []) as $c) {
                if (! is_array($c)) {
                    continue;
                }
                $u = ltrim(trim((string) ($c['username'] ?? '')), '@');
                $avatarUrl = is_array($c['avatar'] ?? null)
                    ? (string) ($c['avatar']['url'] ?? '')
                    : (string) ($c['avatar_url'] ?? '');

                $creators[] = [
                    'creator_open_id' => (string) ($c['creator_open_id'] ?? $c['id'] ?? ''),
                    'username' => $u !== '' ? '@'.$u : 'Kreator TikTok',
                    'nickname' => trim((string) ($c['nickname'] ?? '')) ?: null,
                    'avatar_url' => $avatarUrl !== '' ? $avatarUrl : null,
                    'collaboration_status' => strtoupper((string) ($c['collaboration_status'] ?? 'NORMAL')),
                    'product_effective_status' => strtoupper((string) ($c['product_effective_status'] ?? '')),
                    'showcase_product_count' => max(0, (int) ($c['showcase_product_count'] ?? 0)),
                    'content_product_count' => max(0, (int) ($c['content_product_count'] ?? 0)),
                    'region' => (string) ($c['selection_region'] ?? 'ID'),
                ];
            }

            $startTs = isset($row['start_time']) && is_numeric($row['start_time']) ? (int) $row['start_time'] : (isset($row['create_time']) && is_numeric($row['create_time']) ? (int) $row['create_time'] : null);
            $endTs = isset($row['end_time']) && is_numeric($row['end_time']) ? (int) $row['end_time'] : null;

            return [
                'ok' => true,
                'scope_missing' => false,
                'message' => 'Detail kampanye berhasil dimuat.',
                'detail' => [
                    'id' => (string) ($row['id'] ?? $targetCollaborationId),
                    'name' => trim((string) ($row['name'] ?? 'Kampanye Target #'.$targetCollaborationId)),
                    'status' => strtoupper((string) ($row['status'] ?? 'ONGOING')),
                    'start_time' => $startTs ? Carbon::createFromTimestamp($startTs)->toIso8601String() : null,
                    'end_time' => $endTs ? Carbon::createFromTimestamp($endTs)->toIso8601String() : null,
                    'message' => (string) ($row['message'] ?? ''),
                    'has_free_sample' => (bool) ($row['free_sample_rule']['has_free_sample'] ?? false),
                    'is_sample_approval_exempt' => (bool) ($row['free_sample_rule']['is_sample_approval_exempt'] ?? false),
                    'creator_invited_count' => (int) ($row['creator_invited_count'] ?? $row['creator_inivited_count'] ?? count($creators)),
                    'content_creator_count' => (int) ($row['content_creator_count'] ?? 0),
                    'products' => $products,
                    'creators' => $creators,
                ],
            ];
        }

        return ['ok' => false, 'scope_missing' => $scopeMissing, 'message' => $lastError, 'detail' => null];
    }

    /**
     * Perbarui kampanye Target Collaboration (perpanjang tanggal, ubah pesan, produk, komisi, atau tambah kreator).
     * Endpoint resmi: `PUT /affiliate_seller/202508/target_collaborations/{id}`.
     *
     * @param  array<string, mixed>  $payload
     * @return array{ok: bool, scope_missing: bool, message: string}
     */
    public function updateTargetCollaboration(Channel $channel, string $targetCollaborationId, array $payload): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        $tid = rawurlencode(trim($targetCollaborationId));
        $body = array_filter([
            'name' => isset($payload['name']) ? trim((string) $payload['name']) : null,
            'end_time' => isset($payload['end_time']) ? (int) $payload['end_time'] : null,
            'message' => isset($payload['message']) ? trim((string) $payload['message']) : null,
            'products' => ! empty($payload['products']) ? array_values($payload['products']) : null,
            'creator_user_open_ids' => ! empty($payload['creator_user_open_ids']) ? array_values($payload['creator_user_open_ids']) : null,
            'free_sample_rule' => isset($payload['has_free_sample'])
                ? [
                    'has_free_sample' => (bool) $payload['has_free_sample'],
                    'is_sample_approval_exempt' => (bool) ($payload['is_sample_approval_exempt'] ?? false),
                ]
                : null,
        ], static fn ($v): bool => $v !== null);

        $paths = [
            "/affiliate_seller/202508/target_collaborations/{$tid}",
            "/affiliate_seller/202409/target_collaborations/{$tid}",
            "/affiliate_seller/202405/target_collaborations/{$tid}",
        ];
        $lastError = 'Gagal memperbarui Target Collaboration di TikTok Shop.';
        $scopeMissing = false;

        foreach ($paths as $path) {
            try {
                $res = $this->callApi($channel, 'PUT', $path, [], $body);
            } catch (Throwable $e) {
                $lastError = $e->getMessage();

                continue;
            }

            $code = (int) ($res['code'] ?? -1);
            $msg = (string) ($res['message'] ?? 'Respon ubah Target Collaboration tidak valid.');
            if ($code === 0) {
                return ['ok' => true, 'scope_missing' => false, 'message' => 'Kampanye Target Collaboration berhasil diperbarui di TikTok Shop.'];
            }

            $err = $this->classifyAffiliateApiError($code, $msg, 'Manage Seller Affiliate Collaboration (seller.affiliate_collaboration.write)');
            $lastError = $err['message'];
            if ($err['scope_missing']) {
                $scopeMissing = true;
                break;
            }
            if ($err['version_unsupported']) {
                continue;
            }
            break;
        }

        return ['ok' => false, 'scope_missing' => $scopeMissing, 'message' => $lastError];
    }

    /**
     * Hapus atau batalkan kampanye Target Collaboration di TikTok Shop.
     * Endpoint resmi: `DELETE /affiliate_seller/202508/target_collaborations/{id}`.
     *
     * @return array{ok: bool, scope_missing: bool, message: string}
     */
    public function deleteTargetCollaboration(Channel $channel, string $targetCollaborationId): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        $tid = rawurlencode(trim($targetCollaborationId));
        $paths = [
            // Resmi: DELETE /affiliate_seller/202409/target_collaborations/{id}.
            "/affiliate_seller/202409/target_collaborations/{$tid}",
            "/affiliate_seller/202508/target_collaborations/{$tid}",
        ];
        $lastError = 'Gagal menghapus Target Collaboration di TikTok Shop.';
        $scopeMissing = false;

        foreach ($paths as $path) {
            try {
                $res = $this->callApi($channel, 'DELETE', $path, [], null);
            } catch (Throwable $e) {
                $lastError = $e->getMessage();

                continue;
            }

            $code = (int) ($res['code'] ?? -1);
            $msg = (string) ($res['message'] ?? 'Respon hapus Target Collaboration tidak valid.');
            if ($code === 0) {
                return ['ok' => true, 'scope_missing' => false, 'message' => 'Kampanye Target Collaboration berhasil dihapus di TikTok Shop.'];
            }

            $err = $this->classifyAffiliateApiError($code, $msg, 'Manage Seller Affiliate Collaboration (seller.affiliate_collaboration.write)');
            $lastError = $err['message'];
            if ($err['scope_missing']) {
                $scopeMissing = true;
                break;
            }
            if ($err['version_unsupported']) {
                continue;
            }
            break;
        }

        return ['ok' => false, 'scope_missing' => $scopeMissing, 'message' => $lastError];
    }

    /**
     * Buat kampanye Target Collaboration baru (komisi khusus + undangan kreator terpilih).
     *
     * @param  array{
     *   name: string,
     *   start_time: int,
     *   end_time: int,
     *   message?: string,
     *   has_free_sample?: bool,
     *   is_sample_approval_exempt?: bool,
     *   products: list<array{id: string, commission_rate: int}>,
     *   creator_user_open_ids?: list<string>,
     *   seller_contact_info?: array{email?: string}
     * }  $payload
     * @return array{ok: bool, scope_missing: bool, collaboration_id: string|null, share_link: string|null, message: string}
     */
    public function createTargetCollaboration(Channel $channel, array $payload): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'collaboration_id' => null, 'share_link' => null, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        $body = [
            'name' => trim((string) $payload['name']),
            'start_time' => (int) $payload['start_time'],
            'end_time' => (int) $payload['end_time'],
            'message' => trim((string) ($payload['message'] ?? 'Halo Kak, kami mengundang Kakak berkolaborasi mempromosikan produk JUNSO dengan komisi spesial.')),
            'free_sample_rule' => [
                'has_free_sample' => (bool) ($payload['has_free_sample'] ?? true),
                'is_sample_approval_exempt' => (bool) ($payload['is_sample_approval_exempt'] ?? false),
            ],
            'products' => array_values(array_map(static fn (array $p): array => [
                'id' => trim((string) $p['id']),
                'commission_rate' => max(100, min(8000, (int) $p['commission_rate'])),
            ], $payload['products'])),
        ];

        $creatorIds = array_values(array_filter(array_map(
            static fn ($id): string => trim((string) $id),
            (array) ($payload['creator_user_open_ids'] ?? []),
        )));
        if ($creatorIds !== []) {
            $body['creator_user_open_ids'] = $creatorIds;
        }
        if (! empty($payload['seller_contact_info'])) {
            $body['seller_contact_info'] = $payload['seller_contact_info'];
        }

        $paths = [
            '/affiliate_seller/202508/target_collaborations',
            '/affiliate_seller/202501/target_collaborations',
            '/affiliate_seller/202409/target_collaborations',
            '/affiliate_seller/202405/target_collaborations',
        ];

        $lastError = 'Gagal membuat Target Collaboration di TikTok Shop.';
        $scopeMissing = false;

        foreach ($paths as $path) {
            try {
                $res = $this->callApi($channel, 'POST', $path, [], $body);
            } catch (Throwable $e) {
                $lastError = $e->getMessage();

                continue;
            }

            $code = (int) ($res['code'] ?? -1);
            $msg = (string) ($res['message'] ?? 'Respon pembuatan Target Collaboration tidak valid.');
            if ($code === 0) {
                $collabId = (string) ($res['data']['target_collaboration']['id'] ?? $res['data']['target_collaboration_id'] ?? $res['data']['id'] ?? '');
                $shareLink = null;
                if ($collabId !== '') {
                    $linkRes = $this->generateAffiliateTrackingLink($channel, $collabId);
                    if ($linkRes['ok'] && ! empty($linkRes['share_link'])) {
                        $shareLink = $linkRes['share_link'];
                    }
                }

                return [
                    'ok' => true,
                    'scope_missing' => false,
                    'collaboration_id' => $collabId !== '' ? $collabId : null,
                    'share_link' => $shareLink,
                    'message' => 'Kampanye Target Collaboration berhasil dibuat di TikTok Shop.',
                ];
            }

            $err = $this->classifyAffiliateApiError($code, $msg, 'Manage Seller Affiliate Collaboration (seller.affiliate_collaboration.write)');
            $lastError = $err['message'];
            if ($err['scope_missing']) {
                $scopeMissing = true;
                break;
            }
            if ($err['version_unsupported']) {
                continue;
            }
            break;
        }

        return [
            'ok' => false,
            'scope_missing' => $scopeMissing,
            'collaboration_id' => null,
            'share_link' => null,
            'message' => $lastError,
        ];
    }

    /**
     * Daftar pengajuan sampel gratis (Sample Applications) dari kreator TikTok Affiliate.
     *
     * @return array{ok: bool, scope_missing: bool, message: string, items: list<array<string, mixed>>}
     */
    public function fetchSampleApplications(Channel $channel, ?string $status = null, int $pageSize = 30): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'items' => []];
        }

        $body = [];
        $statusNorm = strtoupper(trim((string) $status));
        if ($statusNorm !== '' && $statusNorm !== 'ALL') {
            $body['status'] = $statusNorm;
        }

        $paths = [
            '/affiliate_seller/202508/sample_applications/search',
            '/affiliate_seller/202507/sample_applications/search',
            '/affiliate_seller/202409/sample_applications/search',
            '/affiliate_seller/202412/sample_applications/search',
        ];

        $lastError = 'Tidak dapat memuat pengajuan sampel dari TikTok Shop.';
        $scopeMissing = false;

        foreach ($paths as $path) {
            try {
                $res = $this->callApi($channel, 'POST', $path, ['page_size' => max(1, min(50, $pageSize))], $body);
            } catch (Throwable $e) {
                $lastError = $e->getMessage();

                continue;
            }

            $code = (int) ($res['code'] ?? -1);
            $msg = (string) ($res['message'] ?? 'Respon pengajuan sampel tidak valid.');
            if ($code !== 0) {
                $err = $this->classifyAffiliateApiError($code, $msg, 'Read Seller Affiliate Collaboration (seller.affiliate_collaboration.read)');
                $lastError = $err['message'];
                if ($err['scope_missing']) {
                    $scopeMissing = true;
                    break;
                }
                if ($err['version_unsupported']) {
                    continue;
                }
                break;
            }

            $data = (array) ($res['data'] ?? []);
            $rawList = (array) ($data['sample_applications'] ?? $data['applications'] ?? []);
            $items = [];

            foreach ($rawList as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $appId = trim((string) ($row['id'] ?? $row['application_id'] ?? ''));
                if ($appId === '') {
                    continue;
                }

                $creator = is_array($row['creator'] ?? null) ? $row['creator'] : [];
                $product = is_array($row['product'] ?? null) ? $row['product'] : [];
                $handle = ltrim(trim((string) ($creator['username'] ?? $row['creator_username'] ?? '')), '@');
                $avatar = is_array($creator['avatar'] ?? null)
                    ? (string) ($creator['avatar']['url'] ?? '')
                    : (string) ($creator['avatar_url'] ?? '');

                $appliedTs = isset($row['create_time']) && is_numeric($row['create_time']) ? (int) $row['create_time'] : null;
                $deadlineTs = isset($row['approve_expiration_time']) && is_numeric($row['approve_expiration_time']) ? (int) $row['approve_expiration_time'] : null;

                $items[] = [
                    'application_id' => $appId,
                    'status' => strtoupper((string) ($row['status'] ?? 'PENDING')),
                    'creator_open_id' => (string) ($creator['user_open_id'] ?? $creator['creator_open_id'] ?? $creator['user_id'] ?? $row['creator_open_id'] ?? ''),
                    'creator_username' => $handle !== '' ? '@'.$handle : '-',
                    'creator_nickname' => trim((string) ($creator['nickname'] ?? $creator['name'] ?? '')) ?: null,
                    'creator_avatar_url' => $avatar !== '' ? $avatar : null,
                    'creator_followers' => max(0, (int) ($creator['follower_count'] ?? $creator['followers_count'] ?? 0)),
                    'creator_avg_video_views' => max(0, (int) ($creator['ec_video_view'] ?? $creator['avg_ec_video_view_count'] ?? $creator['avg_video_views'] ?? 0)),
                    'creator_gmv' => $this->extractMoneyInt($creator['gmv'] ?? $creator['ec_gmv'] ?? 0),
                    'product_id' => (string) ($product['id'] ?? $row['product_id'] ?? ''),
                    'product_title' => trim((string) ($product['title'] ?? $row['product_title'] ?? 'Produk JUNSO')),
                    'product_image_url' => (string) ($product['sku_image_url'] ?? $product['main_image_url'] ?? $product['image_url'] ?? '') ?: null,
                    'sku_id' => (string) ($product['sku_id'] ?? $row['sku_id'] ?? ''),
                    'quantity' => max(1, (int) ($row['available_quantity'] ?? $row['quantity'] ?? 1)),
                    'tracking_number' => trim((string) ($row['tracking_number'] ?? '')) ?: null,
                    'fulfillment_status' => strtoupper((string) ($row['fulfillment_status'] ?? '')),
                    'applied_at' => $appliedTs ? Carbon::createFromTimestamp($appliedTs)->toIso8601String() : null,
                    'approve_deadline' => $deadlineTs ? Carbon::createFromTimestamp($deadlineTs)->toIso8601String() : null,
                ];
            }

            return [
                'ok' => true,
                'scope_missing' => false,
                'message' => count($items) > 0
                    ? count($items).' pengajuan sampel ditemukan di TikTok Shop.'
                    : 'Belum ada pengajuan sampel kreator pada filter status ini.',
                'items' => $items,
            ];
        }

        return [
            'ok' => false,
            'scope_missing' => $scopeMissing,
            'message' => $lastError,
            'items' => [],
        ];
    }

    /**
     * Setujui (APPROVE) atau Tolak (REJECT) pengajuan sampel kreator TikTok Affiliate.
     *
     * @return array{ok: bool, scope_missing: bool, message: string}
     */
    public function reviewSampleApplication(Channel $channel, string $applicationId, string $decision, ?string $rejectReason = null): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        $decision = strtoupper(trim($decision)) === 'REJECT' ? 'REJECT' : 'APPROVE';
        $body = ['review_result' => $decision];
        if ($decision === 'REJECT') {
            $rawReason = strtoupper(trim((string) $rejectReason));
            $body['reject_reason'] = in_array($rawReason, ['NOT_MATCH', 'OFFLINE', 'OUT_OF_STOCK', 'OTHER'], true)
                ? $rawReason
                : 'OTHER';
        }

        $applicationId = trim($applicationId);
        $paths = [
            "/affiliate_seller/202507/sample_applications/{$applicationId}/review",
            "/affiliate_seller/202508/sample_applications/{$applicationId}/review",
            "/affiliate_seller/202409/sample_applications/{$applicationId}/review",
        ];

        $lastError = 'Gagal memproses keputusan sampel di TikTok Shop.';
        $scopeMissing = false;

        foreach ($paths as $path) {
            try {
                $res = $this->callApi($channel, 'POST', $path, [], $body);
            } catch (Throwable $e) {
                $lastError = $e->getMessage();

                continue;
            }

            $code = (int) ($res['code'] ?? -1);
            $msg = (string) ($res['message'] ?? 'Respon review sampel tidak valid.');
            if ($code === 0) {
                return [
                    'ok' => true,
                    'scope_missing' => false,
                    'message' => $decision === 'APPROVE'
                        ? 'Pengajuan sampel kreator berhasil disetujui di TikTok Shop.'
                        : 'Pengajuan sampel kreator berhasil ditolak di TikTok Shop.',
                ];
            }

            $err = $this->classifyAffiliateApiError($code, $msg, 'Manage Seller Affiliate Collaboration (seller.affiliate_collaboration.write)');
            $lastError = $err['message'];
            if ($err['scope_missing']) {
                $scopeMissing = true;
                break;
            }
            if ($err['version_unsupported']) {
                continue;
            }
            break;
        }

        return [
            'ok' => false,
            'scope_missing' => $scopeMissing,
            'message' => $lastError,
        ];
    }

    /**
     * Lacak status pemenuhan sampel (pengiriman, resi, dan konten video/LIVE yang diunggah kreator).
     * Endpoint resmi: `POST /affiliate_seller/202409/sample_applications/{application_id}/fulfillments/search`.
     *
     * @return array{ok: bool, scope_missing: bool, message: string, fulfillments: list<array<string, mixed>>}
     */
    public function fetchSampleApplicationFulfillments(Channel $channel, string $applicationId): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'fulfillments' => []];
        }

        $aid = rawurlencode(trim($applicationId));
        try {
            $res = $this->callApi(
                $channel,
                'POST',
                "/affiliate_seller/202409/sample_applications/{$aid}/fulfillments/search",
                ['page_size' => 20],
                [],
            );
        } catch (Throwable $e) {
            return ['ok' => false, 'scope_missing' => false, 'message' => $e->getMessage(), 'fulfillments' => []];
        }

        $code = (int) ($res['code'] ?? -1);
        $msg = (string) ($res['message'] ?? 'Respon pemenuhan sampel tidak valid.');
        if ($code === 98001004) {
            return [
                'ok' => true,
                'scope_missing' => false,
                'message' => 'Belum ada catatan pengiriman atau unggahan konten untuk pengajuan sampel ini.',
                'fulfillments' => [],
            ];
        }
        if ($code !== 0) {
            $err = $this->classifyAffiliateApiError($code, $msg, 'Read Seller Affiliate Collaboration (seller.affiliate_collaboration.read)');

            return ['ok' => false, 'scope_missing' => $err['scope_missing'], 'message' => $err['message'], 'fulfillments' => []];
        }

        $list = [];
        foreach ((array) ($res['data']['fulfillments'] ?? $res['data']['content_list'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $content = is_array($row['content'] ?? null) ? $row['content'] : $row;
            $pubTs = isset($content['create_time']) && is_numeric($content['create_time']) ? (int) $content['create_time'] : null;

            $list[] = [
                'content_id' => (string) ($content['id'] ?? $row['id'] ?? ''),
                'format' => strtoupper((string) ($content['format'] ?? $row['content_format'] ?? 'VIDEO')),
                'title' => trim((string) ($content['description'] ?? $content['title'] ?? 'Konten Sampel')),
                'url' => (string) ($content['url'] ?? $content['video_url'] ?? '') ?: null,
                'views' => max(0, (int) ($content['view_count'] ?? $row['views'] ?? 0)),
                'likes' => max(0, (int) ($content['like_count'] ?? $row['likes'] ?? 0)),
                'comments' => max(0, (int) ($content['comment_count'] ?? $row['comments'] ?? 0)),
                'orders' => max(0, (int) ($content['paid_order_count'] ?? $row['orders'] ?? 0)),
                'status' => strtoupper((string) ($row['status'] ?? $row['fulfillment_status'] ?? 'FULFILLED')),
                'published_at' => $pubTs ? Carbon::createFromTimestamp($pubTs)->toIso8601String() : null,
            ];
        }

        return [
            'ok' => true,
            'scope_missing' => false,
            'message' => count($list) > 0
                ? count($list).' konten pemenuhan sampel ditemukan.'
                : 'Belum ada video/LIVE pemenuhan yang diunggah kreator.',
            'fulfillments' => $list,
        ];
    }

    /**
     * Cari dan temukan kreator potensial di TikTok Creator Marketplace (skincare/grooming/kata kunci + filter lanjutan).
     *
     * @param  array{
     *   gender?: string|null,
     *   age_segment?: string|null,
     *   sort_by?: string|null,
     *   page_token?: string|null,
     *   search_key?: string|null
     * }  $filters
     * @return array{ok: bool, scope_missing: bool, message: string, creators: list<array<string, mixed>>, next_page_token?: string|null, search_key?: string|null}
     */
    public function discoverMarketplaceCreators(
        Channel $channel,
        string $keyword = '',
        ?int $minFollowers = null,
        int $pageSize = 20,
        array $filters = [],
    ): array {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'creators' => []];
        }

        $body = [];
        $cleanKeyword = trim($keyword);
        if ($cleanKeyword !== '') {
            $body['keyword'] = $cleanKeyword;
        }
        if (! empty($filters['search_key'])) {
            $body['search_key'] = (string) $filters['search_key'];
        }
        $demographics = [];
        $gender = strtoupper(trim((string) ($filters['gender'] ?? '')));
        if ($gender === 'MALE') {
            $demographics['genders'] = [1];
        } elseif ($gender === 'FEMALE') {
            $demographics['genders'] = [2];
        }
        $age = trim((string) ($filters['age_segment'] ?? ''));
        if ($age !== '') {
            $demographics['age_segments'] = [$age];
        }
        if ($demographics !== []) {
            $body['follower_demographics'] = $demographics;
        }

        $paths = [
            '/affiliate_seller/202508/marketplace_creators/search',
            '/affiliate_seller/202608/marketplace_creators/search',
            '/affiliate_seller/202501/marketplace_creators/search',
            '/affiliate_seller/202412/marketplace_creators/search',
            '/affiliate_seller/202406/marketplace_creators/search',
        ];

        // TikTok 202508 mewajibkan page_size tepat 12 atau 20.
        $safePageSize = $pageSize <= 12 ? 12 : 20;
        $query = ['page_size' => $safePageSize];
        if (! empty($filters['page_token'])) {
            $query['page_token'] = (string) $filters['page_token'];
        }

        $lastError = 'Tidak dapat mencari kreator di TikTok Creator Marketplace.';
        $scopeMissing = false;

        foreach ($paths as $path) {
            try {
                $res = $this->callApi($channel, 'POST', $path, $query, $body);
            } catch (Throwable $e) {
                $lastError = $e->getMessage();

                continue;
            }

            $code = (int) ($res['code'] ?? -1);
            $msg = (string) ($res['message'] ?? 'Respon TikTok Creator Marketplace tidak valid.');
            if ($code !== 0) {
                $err = $this->classifyAffiliateApiError($code, $msg, 'Read Creator Marketplace (seller.creator_marketplace.read)');
                $lastError = $err['message'];
                if ($err['scope_missing']) {
                    $scopeMissing = true;
                    break;
                }
                if ($err['version_unsupported']) {
                    continue;
                }
                break;
            }

            $rawList = (array) ($res['data']['creators'] ?? $res['data']['creator_list'] ?? []);
            $creators = [];
            foreach ($rawList as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $normalized = $this->normalizeMarketplaceCreatorRow($row);
                if ($minFollowers !== null && $minFollowers > 0 && $normalized['followers'] < $minFollowers) {
                    continue;
                }
                $creators[] = $normalized;
            }

            $sortBy = strtoupper(trim((string) ($filters['sort_by'] ?? '')));
            if ($sortBy === 'FOLLOWERS') {
                usort($creators, static fn (array $a, array $b): int => ($b['followers'] ?? 0) <=> ($a['followers'] ?? 0));
            } elseif ($sortBy === 'VIEWS') {
                usort($creators, static fn (array $a, array $b): int => ($b['avg_video_views'] ?? 0) <=> ($a['avg_video_views'] ?? 0));
            } elseif ($sortBy === 'GMV') {
                usort($creators, static fn (array $a, array $b): int => ($b['gmv'] ?? 0) <=> ($a['gmv'] ?? 0));
            }

            return [
                'ok' => true,
                'scope_missing' => false,
                'message' => count($creators) > 0
                    ? count($creators).' kreator ditemukan dari TikTok Creator Marketplace.'
                    : 'Tidak ada kreator yang cocok dengan kata kunci atau filter tersebut.',
                'creators' => $creators,
                'next_page_token' => (string) ($res['data']['next_page_token'] ?? '') ?: null,
                'search_key' => (string) ($res['data']['search_key'] ?? '') ?: null,
            ];
        }

        return [
            'ok' => false,
            'scope_missing' => $scopeMissing,
            'message' => $lastError,
            'creators' => [],
        ];
    }

    /**
     * Profil performa mendalam 1 kreator dari TikTok Creator Marketplace.
     * Endpoint resmi: `GET /affiliate_seller/{version}/marketplace_creators/{creator_user_id}`.
     *
     * @return array{ok: bool, scope_missing: bool, message: string, creator: array<string, mixed>|null}
     */
    public function fetchMarketplaceCreatorPerformance(Channel $channel, string $creatorUserId): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'creator' => null];
        }

        $cid = rawurlencode(trim($creatorUserId));
        $paths = [
            "/affiliate_seller/202508/marketplace_creators/{$cid}",
            "/affiliate_seller/202412/marketplace_creators/{$cid}",
            "/affiliate_seller/202406/marketplace_creators/{$cid}",
            "/affiliate_seller/202608/marketplace_creators/{$cid}",
        ];
        $lastError = 'Gagal mengambil detail performa kreator TikTok.';
        $scopeMissing = false;

        foreach ($paths as $path) {
            try {
                $res = $this->callApi($channel, 'GET', $path, [], null);
            } catch (Throwable $e) {
                $lastError = $e->getMessage();

                continue;
            }

            $code = (int) ($res['code'] ?? -1);
            $msg = (string) ($res['message'] ?? 'Respon detail kreator tidak valid.');
            if ($code !== 0) {
                $err = $this->classifyAffiliateApiError($code, $msg, 'Read Creator Marketplace (seller.creator_marketplace.read)');
                $lastError = $err['message'];
                if ($err['scope_missing']) {
                    $scopeMissing = true;
                    break;
                }
                if ($err['version_unsupported']) {
                    continue;
                }
                break;
            }

            $row = is_array($res['data']['creator'] ?? null)
                ? $res['data']['creator']
                : (is_array($res['data'] ?? null) ? $res['data'] : []);
            $base = $this->normalizeMarketplaceCreatorRow($row);
            $base['units_sold_range'] = (string) ($row['units_sold_range']['formatted_range'] ?? $row['units_sold'] ?? '');
            $base['gpm'] = $this->extractMoneyInt($row['video_gpm'] ?? $row['gpm'] ?? 0);
            $base['engagement_rate_pct'] = round(((float) ($row['avg_ec_video_engagement_rate'] ?? $row['engagement_rate'] ?? 0)) * ((float) ($row['avg_ec_video_engagement_rate'] ?? 0) <= 1 ? 100 : 1), 2);
            $base['sample_fulfillment_rate_pct'] = round(((float) ($row['sample_fulfillment_rate'] ?? 0)) * ((float) ($row['sample_fulfillment_rate'] ?? 0) <= 1 ? 100 : 1), 1);
            $base['brand_collab_count'] = max(0, (int) ($row['brand_collaboration_count'] ?? 0));
            $base['top_genders'] = (array) ($row['follower_demographics']['genders'] ?? []);
            $base['top_ages'] = (array) ($row['follower_demographics']['age_segments'] ?? []);
            $base['bio'] = trim((string) ($row['bio_description'] ?? $row['bio'] ?? '')) ?: null;

            return [
                'ok' => true,
                'scope_missing' => false,
                'message' => 'Detail performa kreator berhasil dimuat.',
                'creator' => $base,
            ];
        }

        return ['ok' => false, 'scope_missing' => $scopeMissing, 'message' => $lastError, 'creator' => null];
    }

    /**
     * Daftar percakapan DM dengan kreator affiliate TikTok (`seller.affiliate_messages.write`).
     * Mendukung pagination penuh (hingga `$maxPages` halaman x 50 percakapan) agar chat lama
     * yang sudah pernah dihubungi tetap terbaca, bukan hanya 25 teratas.
     *
     * @return array{
     *   ok: bool,
     *   scope_missing: bool,
     *   message: string,
     *   conversations: list<array<string, mixed>>,
     *   has_more: bool,
     *   next_page_token: string|null
     * }
     */
    public function fetchAffiliateConversations(
        Channel $channel,
        string $status = 'ALL',
        int $pageSize = 50,
        int $maxPages = 6,
    ): array {
        if (! $this->isConfigured($channel)) {
            return [
                'ok' => false,
                'scope_missing' => false,
                'message' => 'TikTok Shop belum terhubung ke Live API.',
                'conversations' => [],
                'has_more' => false,
                'next_page_token' => null,
            ];
        }

        $baseQuery = [
            'page_size' => max(1, min(50, $pageSize)),
            'only_need_conversation_id' => 'false',
        ];
        $statusNorm = strtoupper(trim($status));
        if (in_array($statusNorm, ['UNREAD', 'UNREPLIED'], true)) {
            $baseQuery['conversation_status'] = $statusNorm;
        }

        $paths = [
            '/affiliate_seller/202412/conversations',
            '/affiliate_seller/202501/conversations',
            '/affiliate_seller/202409/conversations',
        ];

        $lastError = 'Tidak dapat memuat Inbox Kreator TikTok Affiliate.';
        $scopeMissing = false;
        $maxPages = max(1, min(10, $maxPages));

        foreach ($paths as $path) {
            $conversations = [];
            $seenIds = [];
            $pageToken = '';
            $seenTokens = [];
            $hasMore = false;
            $pathSucceeded = false;

            for ($page = 1; $page <= $maxPages; $page++) {
                $query = $baseQuery;
                if ($pageToken !== '') {
                    $query['page_token'] = $pageToken;
                }

                try {
                    $res = $this->callApi($channel, 'GET', $path, $query, null);
                } catch (Throwable $e) {
                    $lastError = $e->getMessage();
                    if ($page === 1) {
                        break;
                    }
                    // Halaman selanjutnya gagal sementara: kembalikan halaman yang sudah berhasil dimuat.
                    $pathSucceeded = true;
                    break;
                }

                $code = (int) ($res['code'] ?? -1);
                $msg = (string) ($res['message'] ?? 'Respon percakapan affiliate tidak valid.');
                if ($code !== 0) {
                    if ($page > 1) {
                        $pathSucceeded = true;
                        break;
                    }
                    $err = $this->classifyAffiliateApiError($code, $msg, 'Affiliate Seller Messaging (seller.affiliate_messages.write)');
                    $lastError = $err['message'];
                    if ($err['scope_missing']) {
                        $scopeMissing = true;
                        break 2;
                    }
                    if ($err['version_unsupported']) {
                        break;
                    }
                    break 2;
                }

                $pathSucceeded = true;
                $rawList = (array) ($res['data']['conversations'] ?? $res['data']['conversation_list'] ?? []);

                foreach ($rawList as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $convId = trim((string) ($row['id'] ?? $row['conversation_id'] ?? ''));
                    if ($convId === '' || isset($seenIds[$convId])) {
                        continue;
                    }
                    $seenIds[$convId] = true;

                    $creator = is_array($row['creator'] ?? null)
                        ? $row['creator']
                        : (is_array($row['participant'] ?? null) ? $row['participant'] : []);
                    $handle = ltrim(trim((string) ($creator['username'] ?? $row['username'] ?? '')), '@');
                    $latest = is_array($row['latest_message'] ?? null) ? $row['latest_message'] : [];
                    $latestType = strtoupper((string) ($latest['type'] ?? 'TEXT'));
                    $rawContent = (string) ($latest['content'] ?? $row['last_message'] ?? '');
                    $preview = $this->decodeAffiliateMessageText($rawContent, $latestType);
                    $ts = $latest['create_time'] ?? $row['update_time'] ?? $row['last_message_time'] ?? null;
                    $creatorImId = trim((string) ($row['creator_im_id'] ?? $creator['im_id'] ?? $creator['creator_im_id'] ?? ''));

                    $conversations[] = [
                        'conversation_id' => $convId,
                        'creator_open_id' => (string) ($creator['user_open_id'] ?? $creator['open_id'] ?? $creator['id'] ?? $row['creator_open_id'] ?? $creatorImId),
                        'creator_im_id' => $creatorImId,
                        'creator_username' => $handle !== '' ? '@'.$handle : trim((string) ($creator['nickname'] ?? 'Kreator TikTok')),
                        'creator_nickname' => trim((string) ($creator['nickname'] ?? $creator['name'] ?? '')) ?: null,
                        'creator_avatar_url' => (string) ($row['avatar'] ?? $creator['avatar'] ?? $creator['avatar_url'] ?? '') ?: null,
                        'unread_count' => max(0, (int) ($row['unread_count'] ?? 0)),
                        'last_message_preview' => $preview,
                        'last_message_at' => is_numeric($ts) && (int) $ts > 0 ? Carbon::createFromTimestamp((int) $ts)->toIso8601String() : null,
                        'last_sender_role' => null,
                        'has_real_messages' => $preview !== '' && ! str_starts_with($preview, 'Info TikTok:'),
                        'creator_replied' => false,
                        'message_count' => $preview !== '' ? 1 : 0,
                        'preview_hydrated' => $preview !== '',
                    ];
                }

                $hasMore = (bool) ($res['data']['has_more'] ?? false);
                $nextToken = trim((string) ($res['data']['next_page_token'] ?? ''));
                if (! $hasMore || $nextToken === '' || isset($seenTokens[$nextToken]) || count($rawList) === 0) {
                    $pageToken = $nextToken;
                    break;
                }
                $seenTokens[$nextToken] = true;
                $pageToken = $nextToken;
            }

            if ($pathSucceeded) {
                return [
                    'ok' => true,
                    'scope_missing' => false,
                    'message' => count($conversations) > 0
                        ? count($conversations).' percakapan kreator dimuat dari TikTok Affiliate.'
                        : 'Belum ada percakapan kreator di Inbox TikTok Affiliate.',
                    'conversations' => $conversations,
                    'has_more' => $hasMore,
                    'next_page_token' => $hasMore && $pageToken !== '' ? $pageToken : null,
                ];
            }
        }

        return [
            'ok' => false,
            'scope_missing' => $scopeMissing,
            'message' => $lastError,
            'conversations' => [],
            'has_more' => false,
            'next_page_token' => null,
        ];
    }

    /**
     * Mulai atau ambil conversation_id untuk menghubungi kreator tertentu di TikTok Affiliate Chat.
     *
     * @return array{ok: bool, scope_missing: bool, conversation_id: string|null, message: string}
     */
    public function createAffiliateConversation(Channel $channel, string $creatorOpenId): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'conversation_id' => null, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        $body = ['creator_open_id' => trim($creatorOpenId)];
        // Resmi: POST /affiliate_seller/202508/conversations (Get or Create Creator Conversation).
        $paths = [
            '/affiliate_seller/202508/conversations',
            '/affiliate_seller/202412/conversations',
        ];

        $lastError = 'Gagal membuka ruang chat kreator TikTok.';
        $scopeMissing = false;

        foreach ($paths as $path) {
            try {
                $res = $this->callApi($channel, 'POST', $path, [], $body);
            } catch (Throwable $e) {
                $lastError = $e->getMessage();

                continue;
            }

            $code = (int) ($res['code'] ?? -1);
            $msg = (string) ($res['message'] ?? 'Respon buat percakapan tidak valid.');
            if ($code === 0) {
                $convId = trim((string) ($res['data']['conversation_id'] ?? $res['data']['id'] ?? ''));

                return [
                    'ok' => $convId !== '',
                    'scope_missing' => false,
                    'conversation_id' => $convId !== '' ? $convId : null,
                    'message' => $convId !== '' ? 'Ruang chat kreator siap digunakan.' : 'TikTok tidak mengembalikan ID percakapan.',
                ];
            }

            $err = $this->classifyAffiliateApiError($code, $msg, 'Affiliate Seller Messaging (seller.affiliate_messages.write)');
            $lastError = $err['message'];
            if ($err['scope_missing']) {
                $scopeMissing = true;
                break;
            }
            if ($err['version_unsupported']) {
                continue;
            }
            break;
        }

        return [
            'ok' => false,
            'scope_missing' => $scopeMissing,
            'conversation_id' => null,
            'message' => $lastError,
        ];
    }

    /**
     * Ambil daftar pesan pada 1 percakapan kreator TikTok Affiliate, lengkap dengan:
     * - identifikasi pengirim akurat (`SELLER` vs `CREATOR` vs `SYSTEM`) berdasarkan `sender_id` vs `creator_im_id`,
     * - parsing kartu kaya (`IMAGE`, `PRODUCT_CARD`, `TARGET_COLLABORATION_CARD`, `FREE_SAMPLE_CARD`),
     * - pagination `next_page_token` untuk memuat riwayat lama, serta `summary` untuk preview daftar kiri.
     *
     * @return array{
     *   ok: bool,
     *   scope_missing: bool,
     *   message: string,
     *   messages: list<array<string, mixed>>,
     *   has_more: bool,
     *   next_page_token: string|null,
     *   summary: array<string, mixed>|null
     * }
     */
    public function fetchAffiliateConversationMessages(
        Channel $channel,
        string $conversationId,
        int $pageSize = 20,
        ?string $pageToken = null,
        ?string $creatorImId = null,
    ): array {
        if (! $this->isConfigured($channel)) {
            return [
                'ok' => false,
                'scope_missing' => false,
                'message' => 'TikTok Shop belum terhubung ke Live API.',
                'messages' => [],
                'has_more' => false,
                'next_page_token' => null,
                'summary' => null,
            ];
        }

        $conversationId = trim($conversationId);
        // TikTok Affiliate IM API mewajibkan page_size antara 1 sampai 20 (nilai > 20 mengembalikan code 16032001).
        $query = ['page_size' => max(1, min(20, $pageSize))];
        if ($pageToken !== null && trim($pageToken) !== '') {
            $query['page_token'] = trim($pageToken);
        }

        $paths = [
            "/affiliate_seller/202412/conversation/{$conversationId}/messages",
            "/affiliate_seller/202501/conversation/{$conversationId}/messages",
            "/affiliate_seller/202412/conversations/{$conversationId}/messages",
            "/affiliate_seller/202409/conversation/{$conversationId}/messages",
        ];

        $lastError = 'Tidak dapat memuat isi chat kreator.';
        $scopeMissing = false;

        foreach ($paths as $path) {
            try {
                $res = $this->callApi($channel, 'GET', $path, $query, null);
            } catch (Throwable $e) {
                $lastError = $e->getMessage();

                continue;
            }

            $code = (int) ($res['code'] ?? -1);
            $msg = (string) ($res['message'] ?? 'Respon daftar pesan tidak valid.');
            if ($code !== 0) {
                $err = $this->classifyAffiliateApiError($code, $msg, 'Affiliate Seller Messaging (seller.affiliate_messages.write)');
                $lastError = $err['message'];
                if ($err['scope_missing']) {
                    $scopeMissing = true;
                    break;
                }
                if ($err['version_unsupported']) {
                    continue;
                }
                break;
            }

            $rawList = (array) ($res['data']['messages'] ?? $res['data']['message_list'] ?? []);

            // Resolusi creator_im_id: gunakan parameter jika tersedia, atau ambil dari pesan NOTIFICATION bawaan TikTok.
            $resolvedCreatorImId = trim((string) ($creatorImId ?? ''));
            if ($resolvedCreatorImId === '') {
                foreach ($rawList as $probeRow) {
                    if (! is_array($probeRow)) {
                        continue;
                    }
                    $mb = is_array($probeRow['message_body'] ?? null) ? $probeRow['message_body'] : $probeRow;
                    $t = strtoupper((string) ($mb['type'] ?? $probeRow['type'] ?? ''));
                    $sid = trim((string) ($mb['sender_id'] ?? $probeRow['sender_id'] ?? ''));
                    if ($t === 'NOTIFICATION' && $sid !== '') {
                        $resolvedCreatorImId = $sid;
                        break;
                    }
                }
            }

            $messages = [];
            foreach ($rawList as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $msgBody = is_array($row['message_body'] ?? null) ? $row['message_body'] : $row;
                $sender = is_array($msgBody['sender'] ?? null)
                    ? $msgBody['sender']
                    : (is_array($row['sender'] ?? null) ? $row['sender'] : []);
                $type = strtoupper((string) ($msgBody['type'] ?? $row['type'] ?? 'TEXT'));
                $senderId = trim((string) ($msgBody['sender_id'] ?? $sender['id'] ?? $row['sender_id'] ?? ''));
                $explicitRole = strtoupper(trim((string) ($sender['role'] ?? $msgBody['sender_role'] ?? '')));

                if ($explicitRole !== '') {
                    $role = match (true) {
                        $explicitRole === 'SYSTEM' => 'SYSTEM',
                        str_contains($explicitRole, 'SHOP') || str_contains($explicitRole, 'SELLER') => 'SELLER',
                        default => 'CREATOR',
                    };
                } elseif (in_array($type, ['NOTIFICATION', 'SYSTEM'], true)) {
                    $role = 'SYSTEM';
                } elseif ($resolvedCreatorImId !== '' && $senderId !== '') {
                    $role = $senderId === $resolvedCreatorImId ? 'CREATOR' : 'SELLER';
                } elseif (in_array($type, ['TARGET_COLLABORATION_CARD', 'PRODUCT_CARD'], true)) {
                    $role = 'SELLER';
                } else {
                    $role = 'CREATOR';
                }

                $ts = $msgBody['create_time'] ?? $msgBody['sent_time'] ?? $row['create_time'] ?? null;
                $rawContent = (string) ($msgBody['content'] ?? $row['content'] ?? '');
                $parsed = $this->parseAffiliateMessagePayload($rawContent, $type);

                $messages[] = [
                    'message_id' => (string) ($msgBody['id'] ?? $msgBody['message_id'] ?? $row['id'] ?? uniqid('msg_', true)),
                    'conversation_index' => (string) ($row['conversation_index'] ?? ''),
                    'sender_id' => $senderId,
                    'sender_role' => $role,
                    'sender_name' => trim((string) ($sender['nickname'] ?? $sender['username'] ?? ($role === 'SELLER' ? ($channel->shop_name ?: 'JUNSO STORE') : ($role === 'SYSTEM' ? 'Sistem TikTok' : 'Kreator')))),
                    'type' => $type,
                    'content' => $parsed['text'],
                    'image_url' => $parsed['image_url'],
                    'image_width' => $parsed['image_width'],
                    'image_height' => $parsed['image_height'],
                    'card' => $parsed['card'],
                    'sent_at' => is_numeric($ts) && (int) $ts > 0 ? Carbon::createFromTimestamp((int) $ts)->toIso8601String() : null,
                ];
            }

            // Urutkan kronologis dari terlama ke terbaru memakai conversation_index (presisi mikrodetik) lalu sent_at.
            usort($messages, static function (array $a, array $b): int {
                $ia = (string) ($a['conversation_index'] ?? '');
                $ib = (string) ($b['conversation_index'] ?? '');
                if ($ia !== '' && $ib !== '' && ctype_digit($ia) && ctype_digit($ib)) {
                    return strlen($ia) !== strlen($ib) ? (strlen($ia) <=> strlen($ib)) : strcmp($ia, $ib);
                }

                return strcmp((string) ($a['sent_at'] ?? ''), (string) ($b['sent_at'] ?? ''));
            });

            $hasMore = (bool) ($res['data']['has_more'] ?? false);
            $nextToken = trim((string) ($res['data']['next_page_token'] ?? ''));

            // Susun ringkasan percakapan untuk memperbarui preview daftar sebelah kiri.
            $realMessages = array_values(array_filter(
                $messages,
                static fn (array $m): bool => $m['sender_role'] !== 'SYSTEM',
            ));
            $latestReal = $realMessages !== [] ? $realMessages[count($realMessages) - 1] : null;
            $latestAny = $messages !== [] ? $messages[count($messages) - 1] : null;
            $creatorReplied = false;
            foreach ($realMessages as $rm) {
                if ($rm['sender_role'] === 'CREATOR') {
                    $creatorReplied = true;
                    break;
                }
            }

            $previewText = '';
            if ($latestReal !== null) {
                $rawPrev = match ($latestReal['type']) {
                    'IMAGE' => '[Foto]',
                    'PRODUCT_CARD' => '[Kartu Produk]',
                    'TARGET_COLLABORATION_CARD' => '[Undangan Target Collab]',
                    'FREE_SAMPLE_CARD' => '[Kartu Sampel Gratis]',
                    default => preg_replace('/\s+/', ' ', trim((string) $latestReal['content'])) ?? '',
                };
                $prefix = $latestReal['sender_role'] === 'SELLER' ? 'Anda: ' : '';
                $previewText = $prefix.mb_strimwidth($rawPrev, 0, 90, '…');
            } elseif ($latestAny !== null) {
                $previewText = 'Belum ada chat (batas 5 pesan awal)';
            }

            return [
                'ok' => true,
                'scope_missing' => false,
                'message' => 'Riwayat pesan berhasil dimuat.',
                'messages' => $messages,
                'has_more' => $hasMore,
                'next_page_token' => $hasMore && $nextToken !== '' ? $nextToken : null,
                'summary' => [
                    'last_message_preview' => $previewText,
                    'last_message_at' => $latestReal['sent_at'] ?? $latestAny['sent_at'] ?? null,
                    'last_sender_role' => $latestReal['sender_role'] ?? $latestAny['sender_role'] ?? null,
                    'has_real_messages' => count($realMessages) > 0,
                    'creator_replied' => $creatorReplied,
                    'message_count' => count($realMessages),
                    'preview_hydrated' => true,
                ],
            ];
        }

        return [
            'ok' => false,
            'scope_missing' => $scopeMissing,
            'message' => $lastError,
            'messages' => [],
            'has_more' => false,
            'next_page_token' => null,
            'summary' => null,
        ];
    }

    /**
     * Kirim pesan teks, kartu produk (`PRODUCT_CARD`), atau kartu Target Collaboration (`TARGET_COLLABORATION_CARD`)
     * ke kreator TikTok Affiliate melalui TikTok Affiliate Chat API.
     *
     * @param  array<string, mixed>  $cardData
     * @return array{ok: bool, scope_missing: bool, message_id: string|null, message: string}
     */
    public function sendAffiliateMessage(
        Channel $channel,
        string $conversationId,
        string $content,
        string $type = 'TEXT',
        array $cardData = [],
    ): array {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message_id' => null, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        $conversationId = trim($conversationId);
        $typeNorm = strtoupper(trim($type));
        $text = trim($content);

        if ($typeNorm === 'PRODUCT_CARD' && ! empty($cardData['product_id'])) {
            $encodedContent = json_encode([
                'product_id' => (string) $cardData['product_id'],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
            $apiType = 'PRODUCT_CARD';
        } elseif (in_array($typeNorm, ['TARGET_COLLABORATION', 'TARGET_COLLABORATION_CARD'], true) && ! empty($cardData['target_collaboration_id'])) {
            $encodedContent = json_encode([
                'target_collaboration_id' => (string) $cardData['target_collaboration_id'],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
            $apiType = 'TARGET_COLLABORATION_CARD';
        } else {
            $encodedContent = json_encode(['content' => $text], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"content":""}';
            $apiType = 'TEXT';
        }

        // Resmi: POST /affiliate_seller/202412/conversations/{conversation_id}/messages dengan kolom msg_type.
        $candidates = [
            ['/affiliate_seller/202412/conversations/'.rawurlencode($conversationId).'/messages', ['msg_type' => $apiType, 'content' => $encodedContent]],
            ['/affiliate_seller/202412/messages/send', ['conversation_id' => $conversationId, 'type' => $apiType, 'content' => $encodedContent]],
            ['/affiliate_seller/202501/messages/send', ['conversation_id' => $conversationId, 'type' => $apiType, 'content' => $encodedContent]],
            ["/affiliate_seller/202412/conversation/{$conversationId}/messages", ['type' => $apiType, 'content' => $encodedContent]],
            ['/affiliate_seller/202409/messages/send', ['conversation_id' => $conversationId, 'type' => $apiType, 'content' => $encodedContent]],
        ];

        $lastError = 'Gagal mengirim pesan ke kreator TikTok.';
        $scopeMissing = false;

        foreach ($candidates as [$path, $body]) {
            try {
                $res = $this->callApi($channel, 'POST', $path, [], $body);
            } catch (Throwable $e) {
                $lastError = $e->getMessage();

                continue;
            }

            $code = (int) ($res['code'] ?? -1);
            $msg = (string) ($res['message'] ?? 'Respon kirim pesan tidak valid.');
            if ($code === 0) {
                return [
                    'ok' => true,
                    'scope_missing' => false,
                    'message_id' => (string) ($res['data']['message_id'] ?? $res['data']['id'] ?? ''),
                    'message' => match ($apiType) {
                        'PRODUCT_CARD' => 'Kartu produk JUNSO berhasil dikirim ke chat kreator.',
                        'TARGET_COLLABORATION_CARD' => 'Kartu undangan Target Collaboration berhasil dikirim ke chat kreator.',
                        default => 'Pesan berhasil dikirim ke kreator TikTok.',
                    },
                ];
            }

            $err = $this->classifyAffiliateApiError($code, $msg, 'Affiliate Seller Messaging (seller.affiliate_messages.write)');
            $lastError = $err['message'];
            if ($err['scope_missing']) {
                $scopeMissing = true;
                break;
            }
            if ($err['version_unsupported']) {
                continue;
            }
            break;
        }

        return [
            'ok' => false,
            'scope_missing' => $scopeMissing,
            'message_id' => null,
            'message' => $lastError,
        ];
    }

    /**
     * Tandai percakapan kreator di Inbox TikTok Affiliate sebagai sudah dibaca.
     *
     * @return array{ok: bool, scope_missing: bool, message: string}
     */
    public function markAffiliateConversationRead(Channel $channel, string $conversationId): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        $cid = trim($conversationId);
        // Resmi: POST /affiliate_seller/202412/conversatons/read. Ejaan "conversatons" memang begitu di TikTok.
        $candidates = [
            ['/affiliate_seller/202412/conversatons/read', ['conversation_ids' => [$cid]]],
            ['/affiliate_seller/202412/conversations/read', ['conversation_ids' => [$cid]]],
            ['/affiliate_seller/202412/conversation/'.rawurlencode($cid).'/read', []],
        ];
        $lastError = 'Gagal menandai percakapan dibaca.';
        $scopeMissing = false;

        foreach ($candidates as [$path, $body]) {
            try {
                $res = $this->callApi($channel, 'POST', $path, [], $body);
            } catch (Throwable $e) {
                $lastError = $e->getMessage();

                continue;
            }
            $code = (int) ($res['code'] ?? -1);
            $msg = (string) ($res['message'] ?? 'Respon tandai dibaca tidak valid.');
            if ($code === 0) {
                $failed = array_map('strval', (array) ($res['data']['failed_conversation_ids'] ?? []));
                if (in_array($cid, $failed, true)) {
                    return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok belum bisa menandai percakapan ini sudah dibaca.'];
                }

                return ['ok' => true, 'scope_missing' => false, 'message' => 'Percakapan ditandai sudah dibaca.'];
            }
            $err = $this->classifyAffiliateApiError($code, $msg, 'Affiliate Seller Messaging (seller.affiliate_messages.write)');
            $lastError = $err['message'];
            if ($err['scope_missing']) {
                $scopeMissing = true;
                break;
            }
        }

        return ['ok' => false, 'scope_missing' => $scopeMissing, 'message' => $lastError];
    }

    /**
     * Ambil detail lengkap 1 produk TikTok Shop (judul, deskripsi HTML, foto, berat, kategori, SKU, status audit).
     * Memerlukan scope `seller.product.basic`.
     *
     * @return array{ok: bool, scope_missing: bool, message: string, product: array<string, mixed>|null}
     */
    public function fetchProductDetail(Channel $channel, string $productId): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'product' => null];
        }

        $pid = trim($productId);
        try {
            $res = $this->callApi($channel, 'GET', '/product/202309/products/'.rawurlencode($pid), [], null);
        } catch (Throwable $e) {
            return ['ok' => false, 'scope_missing' => false, 'message' => $e->getMessage(), 'product' => null];
        }

        $code = (int) ($res['code'] ?? -1);
        $msg = (string) ($res['message'] ?? 'Gagal mengambil detail produk TikTok Shop.');
        if ($code !== 0 || ! is_array($res['data'] ?? null)) {
            $err = $this->classifyAffiliateApiError($code, $msg, 'Product Basic (seller.product.basic)');

            return ['ok' => false, 'scope_missing' => $err['scope_missing'], 'message' => $err['message'], 'product' => null];
        }

        $d = $res['data'];
        $images = [];
        foreach ((array) ($d['main_images'] ?? []) as $img) {
            if (is_array($img)) {
                $url = (string) ($img['urls'][0] ?? $img['thumb_urls'][0] ?? $img['url'] ?? '');
                if ($url !== '') {
                    $images[] = $url;
                }
            }
        }

        $categories = [];
        foreach ((array) ($d['category_chains'] ?? []) as $cat) {
            if (is_array($cat) && ! empty($cat['local_name'])) {
                $categories[] = (string) $cat['local_name'];
            }
        }

        $skus = [];
        foreach ((array) ($d['skus'] ?? []) as $sku) {
            if (! is_array($sku)) {
                continue;
            }
            $stock = array_sum(array_column((array) ($sku['inventory'] ?? []), 'quantity'));
            $skus[] = [
                'id' => (string) ($sku['id'] ?? ''),
                'seller_sku' => (string) ($sku['seller_sku'] ?? ''),
                'price' => $this->extractMoneyInt($sku['price']['sale_price'] ?? $sku['price']['tax_exclusive_price'] ?? 0),
                'stock' => max(0, (int) $stock),
            ];
        }

        $weight = is_array($d['package_weight'] ?? null) ? $d['package_weight'] : [];
        $dims = is_array($d['package_dimensions'] ?? null) ? $d['package_dimensions'] : [];
        $updatedTs = isset($d['update_time']) && is_numeric($d['update_time']) ? (int) $d['update_time'] : null;

        return [
            'ok' => true,
            'scope_missing' => false,
            'message' => 'Detail produk TikTok Shop berhasil dimuat.',
            'product' => [
                'product_id' => (string) ($d['id'] ?? $pid),
                'title' => (string) ($d['title'] ?? ''),
                'description' => (string) ($d['description'] ?? ''),
                'status' => strtoupper((string) ($d['status'] ?? 'UNKNOWN')),
                'audit_status' => strtoupper((string) ($d['audit']['status'] ?? '')),
                'brand_name' => trim((string) ($d['brand']['name'] ?? '')) ?: null,
                'category_path' => $categories !== [] ? implode(' › ', $categories) : null,
                'main_images' => $images,
                'is_cod_allowed' => (bool) ($d['is_cod_allowed'] ?? false),
                'package_weight_value' => (string) ($weight['value'] ?? ''),
                'package_weight_unit' => strtoupper((string) ($weight['unit'] ?? 'GRAM')),
                'dimensions' => [
                    'length' => (string) ($dims['length'] ?? ''),
                    'width' => (string) ($dims['width'] ?? ''),
                    'height' => (string) ($dims['height'] ?? ''),
                    'unit' => strtoupper((string) ($dims['unit'] ?? 'CENTIMETER')),
                ],
                'skus' => $skus,
                'updated_at' => $updatedTs ? Carbon::createFromTimestamp($updatedTs)->toIso8601String() : null,
            ],
        ];
    }

    /**
     * Perbarui judul, penjelasan/deskripsi HTML, berat paket, atau status aktif produk TikTok Shop.
     * Memerlukan scope `seller.product.write`.
     *
     * @param  array{
     *   title?: string,
     *   description?: string,
     *   package_weight_value?: string|float|int|null,
     *   package_weight_unit?: string|null,
     *   is_cod_allowed?: bool|null,
     *   status_action?: string|null
     * }  $fields
     * @return array{ok: bool, scope_missing: bool, message: string, audit_note: string|null}
     */
    public function updateProductContent(Channel $channel, string $productId, array $fields): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'audit_note' => null];
        }

        $pid = trim($productId);

        // Aksi khusus aktifkan / nonaktifkan produk.
        $statusAction = strtolower(trim((string) ($fields['status_action'] ?? '')));
        if (in_array($statusAction, ['activate', 'deactivate'], true)) {
            try {
                $statusRes = $this->callApi(
                    $channel,
                    'POST',
                    "/product/202309/products/{$statusAction}",
                    [],
                    ['product_ids' => [$pid]],
                );
                $code = (int) ($statusRes['code'] ?? -1);
                $msg = (string) ($statusRes['message'] ?? 'Gagal mengubah status produk.');
                if ($code !== 0) {
                    $err = $this->classifyAffiliateApiError($code, $msg, 'Product Write (seller.product.write)');

                    return ['ok' => false, 'scope_missing' => $err['scope_missing'], 'message' => $err['message'], 'audit_note' => null];
                }

                return [
                    'ok' => true,
                    'scope_missing' => false,
                    'message' => $statusAction === 'activate'
                        ? 'Produk berhasil diaktifkan kembali di TikTok Shop.'
                        : 'Produk berhasil dinonaktifkan sementara di TikTok Shop.',
                    'audit_note' => null,
                ];
            } catch (Throwable $e) {
                return ['ok' => false, 'scope_missing' => false, 'message' => $e->getMessage(), 'audit_note' => null];
            }
        }

        $body = [];
        if (isset($fields['title']) && trim((string) $fields['title']) !== '') {
            $body['title'] = mb_substr(trim((string) $fields['title']), 0, 255);
        }
        if (isset($fields['description']) && trim((string) $fields['description']) !== '') {
            $body['description'] = (string) $fields['description'];
        }
        if (isset($fields['package_weight_value']) && is_numeric($fields['package_weight_value']) && (float) $fields['package_weight_value'] > 0) {
            $unit = strtoupper(trim((string) ($fields['package_weight_unit'] ?? 'GRAM')));
            if (! in_array($unit, ['GRAM', 'KILOGRAM', 'POUND'], true)) {
                $unit = 'GRAM';
            }
            $body['package_weight'] = [
                'value' => (string) $fields['package_weight_value'],
                'unit' => $unit,
            ];
        }
        if (array_key_exists('is_cod_allowed', $fields) && $fields['is_cod_allowed'] !== null) {
            $body['is_cod_allowed'] = (bool) $fields['is_cod_allowed'];
        }

        if ($body === []) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'Tidak ada perubahan judul, deskripsi, atau detail produk yang dikirim.', 'audit_note' => null];
        }

        $paths = [
            '/product/202309/products/'.rawurlencode($pid).'/partial_edit',
            '/product/202405/products/'.rawurlencode($pid).'/partial_edit',
        ];

        $lastError = 'Gagal memperbarui konten produk TikTok Shop.';
        $scopeMissing = false;

        foreach ($paths as $path) {
            try {
                $res = $this->callApi($channel, 'POST', $path, [], $body);
            } catch (Throwable $e) {
                $lastError = $e->getMessage();

                continue;
            }

            $code = (int) ($res['code'] ?? -1);
            $msg = (string) ($res['message'] ?? 'Respon edit produk TikTok tidak valid.');
            if ($code === 0) {
                return [
                    'ok' => true,
                    'scope_missing' => false,
                    'message' => 'Judul dan deskripsi produk berhasil dikirim ke TikTok Shop.',
                    'audit_note' => 'Perubahan judul atau deskripsi sedang ditinjau otomatis oleh TikTok Shop (versi sebelumnya tetap tayang hingga lolos audit).',
                ];
            }

            $err = $this->classifyAffiliateApiError($code, $msg, 'Product Write (seller.product.write)');
            $lastError = $err['message'];
            if ($err['scope_missing']) {
                $scopeMissing = true;
                break;
            }
            if ($err['version_unsupported']) {
                continue;
            }
            break;
        }

        return ['ok' => false, 'scope_missing' => $scopeMissing, 'message' => $lastError, 'audit_note' => null];
    }

    /**
     * Analitik performa keseluruhan toko TikTok Shop (impressions, page views, pengunjung, order, unit, GMV,
     * serta breakdown trafik LIVE vs Video vs Kartu Produk beserta perbandingan periode sebelumnya).
     * Memerlukan scope `data.shop_analytics.public.read`.
     *
     * @return array<string, mixed>
     */
    public function fetchShopPerformance(Channel $channel, Carbon $start, Carbon $end): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'performance' => null];
        }

        $query = [
            'start_date_ge' => $start->format('Y-m-d'),
            'end_date_lt' => $end->format('Y-m-d'),
            'with_comparison' => 'true',
        ];

        $paths = [
            '/analytics/202405/shop/performance',
            '/analytics/202509/shop/performance',
            '/analytics/202605/shop/performance',
        ];

        $lastError = 'Gagal mengambil analitik performa toko TikTok Shop.';
        $scopeMissing = false;

        foreach ($paths as $path) {
            try {
                $res = $this->callApi($channel, 'GET', $path, $query, null);
            } catch (Throwable $e) {
                $lastError = $e->getMessage();

                continue;
            }

            $code = (int) ($res['code'] ?? -1);
            $msg = (string) ($res['message'] ?? 'Respon analitik toko tidak valid.');
            if ($code !== 0) {
                $err = $this->classifyAffiliateApiError($code, $msg, 'Shop Analytics (data.shop_analytics.public.read)');
                $lastError = $err['message'];
                if ($err['scope_missing']) {
                    $scopeMissing = true;
                    break;
                }
                if ($err['version_unsupported']) {
                    continue;
                }
                break;
            }

            $data = (array) ($res['data'] ?? []);
            $perf = (array) ($data['performance'] ?? []);
            $current = is_array($perf['intervals'][0] ?? null) ? $perf['intervals'][0] : [];
            $previous = is_array($perf['comparison_intervals'][0] ?? null) ? $perf['comparison_intervals'][0] : [];

            $parseInterval = function (array $iv): array {
                $impressions = max(0, (int) ($iv['product_impressions'] ?? 0));
                $pageViews = max(0, (int) ($iv['product_page_views'] ?? 0));
                $visitors = max(0, (int) ($iv['avg_product_page_visitors'] ?? 0));
                $buyers = max(0, (int) ($iv['buyers'] ?? 0));
                $orders = max(0, (int) ($iv['orders'] ?? 0));
                $units = max(0, (int) ($iv['units_sold'] ?? 0));
                $gmv = $this->extractMoneyInt($iv['gmv'] ?? 0);
                $aov = $this->extractMoneyInt($iv['avg_order_value'] ?? 0);
                $refunds = $this->extractMoneyInt($iv['refunds'] ?? 0);
                $cancelsReturns = max(0, (int) ($iv['cancellations_and_returns'] ?? 0));

                $breakdown = function (array $list, bool $money = false): array {
                    $out = ['LIVE' => 0, 'VIDEO' => 0, 'PRODUCT_CARD' => 0];
                    foreach ($list as $item) {
                        if (! is_array($item)) {
                            continue;
                        }
                        $type = strtoupper((string) ($item['type'] ?? ''));
                        if (array_key_exists($type, $out)) {
                            $out[$type] = $money
                                ? $this->extractMoneyInt($item['amount'] ?? 0)
                                : max(0, (int) ($item['amount'] ?? 0));
                        }
                    }

                    return $out;
                };

                return [
                    'start_date' => (string) ($iv['start_date'] ?? ''),
                    'end_date' => (string) ($iv['end_date'] ?? ''),
                    'impressions' => $impressions,
                    'page_views' => $pageViews,
                    'avg_daily_visitors' => $visitors,
                    'buyers' => $buyers,
                    'orders' => $orders,
                    'units_sold' => $units,
                    'gmv' => $gmv,
                    'avg_order_value' => $aov,
                    'refunds_amount' => $refunds,
                    'cancellations_and_returns' => $cancelsReturns,
                    'ctr_pct' => $impressions > 0 ? round(($pageViews / $impressions) * 100, 2) : 0.0,
                    'conversion_pct' => $pageViews > 0 ? round(($orders / $pageViews) * 100, 2) : 0.0,
                    'impressions_by_source' => $breakdown((array) ($iv['product_impression_breakdowns'] ?? [])),
                    'views_by_source' => $breakdown((array) ($iv['product_page_view_breakdowns'] ?? [])),
                    'gmv_by_source' => $breakdown((array) ($iv['gmv_breakdowns'] ?? []), true),
                ];
            };

            return [
                'ok' => true,
                'scope_missing' => false,
                'message' => 'Analitik performa toko TikTok Shop berhasil dimuat.',
                'latest_available_date' => (string) ($data['latest_available_date'] ?? ''),
                'current' => $parseInterval($current),
                'previous' => $parseInterval($previous),
            ];
        }

        return [
            'ok' => false,
            'scope_missing' => $scopeMissing,
            'message' => $lastError,
            'current' => null,
            'previous' => null,
        ];
    }

    /**
     * Analitik performa per produk dan ranking terlaris (bestselling) di TikTok Shop.
     *
     * @return array{ok: bool, scope_missing: bool, message: string, products: list<array<string, mixed>>}
     */
    public function fetchProductPerformance(Channel $channel, Carbon $start, Carbon $end, int $pageSize = 20): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'products' => []];
        }

        $query = [
            'start_date_ge' => $start->format('Y-m-d'),
            'end_date_lt' => $end->format('Y-m-d'),
            'page_size' => max(1, min(20, $pageSize)),
        ];

        $paths = [
            '/analytics/202405/shop_products/performance',
            '/analytics/202509/shop_products/performance',
            '/analytics/202605/shop_products/performance',
        ];

        $lastError = 'Gagal mengambil performa per produk TikTok Shop.';
        $scopeMissing = false;

        foreach ($paths as $path) {
            try {
                $res = $this->callApi($channel, 'GET', $path, $query, null);
            } catch (Throwable $e) {
                $lastError = $e->getMessage();

                continue;
            }

            $code = (int) ($res['code'] ?? -1);
            $msg = (string) ($res['message'] ?? 'Respon analitik produk tidak valid.');
            if ($code !== 0) {
                $err = $this->classifyAffiliateApiError($code, $msg, 'Shop Analytics (data.shop_analytics.public.read)');
                $lastError = $err['message'];
                if ($err['scope_missing']) {
                    $scopeMissing = true;
                    break;
                }
                if ($err['version_unsupported']) {
                    continue;
                }
                break;
            }

            $rawList = (array) ($res['data']['products'] ?? []);
            $products = [];
            foreach ($rawList as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $pid = trim((string) ($row['id'] ?? $row['product_id'] ?? ''));
                if ($pid === '') {
                    continue;
                }

                $ctrRaw = (float) ($row['click_through_rate'] ?? 0);
                // TikTok mengembalikan CTR rasio desimal (misal "0.0123" = 1.23%).
                $ctrPct = $ctrRaw <= 1.0 ? round($ctrRaw * 100, 2) : round($ctrRaw, 2);

                $products[] = [
                    'product_id' => $pid,
                    'orders' => max(0, (int) ($row['orders'] ?? 0)),
                    'units_sold' => max(0, (int) ($row['units_sold'] ?? 0)),
                    'gmv' => $this->extractMoneyInt($row['gmv'] ?? 0),
                    'click_through_rate_pct' => $ctrPct,
                    'impressions' => max(0, (int) ($row['impressions'] ?? $row['product_impressions'] ?? 0)),
                    'page_views' => max(0, (int) ($row['page_views'] ?? $row['product_page_views'] ?? 0)),
                ];
            }

            return [
                'ok' => true,
                'scope_missing' => false,
                'message' => count($products) > 0
                    ? count($products).' produk terdeteksi pada analitik performa TikTok Shop.'
                    : 'Belum ada trafik atau transaksi produk pada rentang tanggal ini.',
                'products' => $products,
            ];
        }

        return ['ok' => false, 'scope_missing' => $scopeMissing, 'message' => $lastError, 'products' => []];
    }

    /**
     * Tarik daftar retur, refund, dan pembatalan pembeli TikTok Shop untuk disinkronkan ke modul QC dan Komplain.
     * Memerlukan scope `seller.return_refund.basic`.
     *
     * @return array{ok: bool, scope_missing: bool, message: string, items: list<array<string, mixed>>}
     */
    public function fetchReturnsAndCancellations(Channel $channel, Carbon $since, ?Carbon $until = null): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'items' => []];
        }

        $body = [
            'create_time_ge' => $since->timestamp,
            'create_time_lt' => ($until ?? now())->timestamp,
        ];

        $items = [];
        $anyOk = false;
        $scopeMissing = false;
        $lastError = 'Tidak dapat menarik data retur/refund TikTok Shop.';

        // 1. Returns & Refunds
        try {
            $ret = $this->callApi($channel, 'POST', '/return_refund/202309/returns/search', ['page_size' => 50], $body);
            $code = (int) ($ret['code'] ?? -1);
            if ($code === 0) {
                $anyOk = true;
                foreach ((array) ($ret['data']['return_orders'] ?? []) as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $line = is_array($row['return_line_items'][0] ?? null) ? $row['return_line_items'][0] : [];
                    $ts = isset($row['create_time']) && is_numeric($row['create_time']) ? (int) $row['create_time'] : null;
                    $deadlineTs = isset($row['seller_next_action_response'][0]['deadline']) && is_numeric($row['seller_next_action_response'][0]['deadline'])
                        ? (int) $row['seller_next_action_response'][0]['deadline']
                        : null;

                    $items[] = [
                        'external_id' => (string) ($row['return_id'] ?? $row['id'] ?? ''),
                        'kind' => 'return',
                        'order_id' => (string) ($row['order_id'] ?? ''),
                        'status' => strtoupper((string) ($row['return_status'] ?? 'UNKNOWN')),
                        'return_type' => strtoupper((string) ($row['return_type'] ?? 'RETURN_AND_REFUND')),
                        'reason' => (string) ($row['return_reason'] ?? ''),
                        'reason_text' => trim((string) ($row['return_reason_text'] ?? $row['return_reason'] ?? 'Pengajuan retur pembeli TikTok')),
                        'sku' => trim((string) ($line['seller_sku'] ?? $line['sku_id'] ?? '')) ?: 'TIKTOK-RET',
                        'product_name' => trim((string) ($line['product_name'] ?? 'Produk TikTok Shop')),
                        'quantity' => max(1, (int) ($line['quantity'] ?? count((array) ($row['return_line_items'] ?? [])) ?: 1)),
                        'refund_amount' => $this->extractMoneyInt($row['refund_amount']['refund_total'] ?? $row['refund_amount'] ?? 0),
                        'created_at' => $ts ? Carbon::createFromTimestamp($ts)->toIso8601String() : now()->toIso8601String(),
                        'deadline_at' => $deadlineTs ? Carbon::createFromTimestamp($deadlineTs)->toIso8601String() : null,
                    ];
                }
            } else {
                $err = $this->classifyAffiliateApiError($code, (string) ($ret['message'] ?? ''), 'Return & Refund Basic (seller.return_refund.basic)');
                $scopeMissing = $err['scope_missing'];
                $lastError = $err['message'];
            }
        } catch (Throwable $e) {
            $lastError = $e->getMessage();
        }

        // 2. Order Cancellations
        try {
            $can = $this->callApi($channel, 'POST', '/return_refund/202309/cancellations/search', ['page_size' => 50], $body);
            $code = (int) ($can['code'] ?? -1);
            if ($code === 0) {
                $anyOk = true;
                foreach ((array) ($can['data']['cancellations'] ?? []) as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $line = is_array($row['cancel_line_items'][0] ?? null) ? $row['cancel_line_items'][0] : [];
                    $ts = isset($row['create_time']) && is_numeric($row['create_time']) ? (int) $row['create_time'] : null;

                    $items[] = [
                        'external_id' => (string) ($row['cancel_id'] ?? $row['id'] ?? ''),
                        'kind' => 'cancellation',
                        'order_id' => (string) ($row['order_id'] ?? ''),
                        'status' => strtoupper((string) ($row['cancel_status'] ?? 'UNKNOWN')),
                        'return_type' => strtoupper((string) ($row['cancel_type'] ?? 'CANCEL')),
                        'reason' => (string) ($row['cancel_reason'] ?? ''),
                        'reason_text' => trim((string) ($row['cancel_reason_text'] ?? $row['cancel_reason'] ?? 'Pembatalan pesanan TikTok Shop')),
                        'sku' => trim((string) ($line['seller_sku'] ?? $line['sku_id'] ?? '')) ?: 'TIKTOK-CAN',
                        'product_name' => trim((string) ($line['product_name'] ?? 'Produk TikTok Shop')),
                        'quantity' => max(1, (int) ($line['quantity'] ?? count((array) ($row['cancel_line_items'] ?? [])) ?: 1)),
                        'refund_amount' => $this->extractMoneyInt($row['refund_amount']['refund_total'] ?? $row['refund_amount'] ?? 0),
                        'created_at' => $ts ? Carbon::createFromTimestamp($ts)->toIso8601String() : now()->toIso8601String(),
                        'deadline_at' => null,
                    ];
                }
            } elseif (! $anyOk) {
                $err = $this->classifyAffiliateApiError($code, (string) ($can['message'] ?? ''), 'Return & Refund Basic (seller.return_refund.basic)');
                $scopeMissing = $scopeMissing || $err['scope_missing'];
                $lastError = $err['message'];
            }
        } catch (Throwable $e) {
            if (! $anyOk) {
                $lastError = $e->getMessage();
            }
        }

        usort($items, static fn (array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));

        if (! $anyOk) {
            return ['ok' => false, 'scope_missing' => $scopeMissing, 'message' => $lastError, 'items' => []];
        }

        return [
            'ok' => true,
            'scope_missing' => false,
            'message' => count($items) > 0
                ? count($items).' data retur dan pembatalan ditemukan dari TikTok Shop.'
                : 'Tidak ada retur atau pembatalan baru dari TikTok Shop pada periode ini.',
            'items' => $items,
        ];
    }

    /**
     * Klasifikasi error TikTok Affiliate API agar token expired (code 105002) tidak salah
     * dilabeli sebagai `scope_missing`.
     *
     * @return array{scope_missing: bool, version_unsupported: bool, expired: bool, message: string}
     */
    private function classifyAffiliateApiError(int $code, string $msg, string $scopeLabel): array
    {
        $lower = strtolower($msg);
        $mentionsScope = str_contains($lower, 'scope')
            || str_contains($lower, 'permission')
            || str_contains($lower, 'not authorized')
            || str_contains($lower, 'unauthorized')
            || str_contains($lower, 'access denied')
            || str_contains($lower, 'no access');

        $isExpired = ! $mentionsScope && (
            $code === 105002
            || str_contains($lower, 'expired credentials')
            || str_contains($lower, 'token has expired')
            || str_contains($lower, 'access token is invalid')
            || str_contains($lower, 'access token expired')
        );

        if ($isExpired) {
            return [
                'scope_missing' => false,
                'version_unsupported' => false,
                'expired' => true,
                'message' => "Token akses TikTok Shop kedaluwarsa dan tidak dapat diperbarui otomatis [TikTok code {$code}: {$msg}]. Klik Sambungkan Ulang Akun TikTok Shop di menu Toko Online.",
            ];
        }

        $versionUnsupported = str_contains($lower, 'invalid api version')
            || str_contains($lower, 'not found')
            || str_contains($lower, 'invalid path')
            || str_contains($lower, 'unsupported api')
            || $code === 404;

        if ($versionUnsupported) {
            return [
                'scope_missing' => false,
                'version_unsupported' => true,
                'expired' => false,
                'message' => "[TikTok code {$code}] {$msg}",
            ];
        }

        $scopeMissing = in_array($code, [105005, 106001, 403], true) || $mentionsScope;

        if ($scopeMissing) {
            return [
                'scope_missing' => true,
                'version_unsupported' => false,
                'expired' => false,
                'message' => "Izin Affiliate Seller · {$scopeLabel} belum aktif pada token saat ini [TikTok code {$code}: {$msg}]. Aktifkan di Partner Center → Publish changes → Sambungkan Ulang Akun TikTok Shop di menu Toko Online.",
            ];
        }

        return [
            'scope_missing' => false,
            'version_unsupported' => false,
            'expired' => false,
            'message' => "[TikTok code {$code}] {$msg}",
        ];
    }

    /**
     * Normalisasi profil kreator dari TikTok Creator Marketplace API.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function normalizeMarketplaceCreatorRow(array $row, ?string $fallbackHandle = null): array
    {
        $avatarUrl = is_array($row['avatar'] ?? null)
            ? (string) ($row['avatar']['url'] ?? '')
            : (string) ($row['avatar_url'] ?? $row['avatar'] ?? '');

        $rawUsername = ltrim(trim((string) ($row['username'] ?? $row['handle'] ?? $fallbackHandle ?? '')), '@');
        $followers = (int) ($row['follower_count'] ?? $row['followers_count'] ?? 0);
        $avgVideoViews = (int) (
            $row['avg_ec_video_view_count']
            ?? $row['avg_video_views']
            ?? $row['video_avg_view_count']
            ?? 0
        );
        $avgLiveViews = (int) (
            $row['avg_ec_live_uv']
            ?? $row['avg_ec_live_view_count']
            ?? $row['avg_live_views']
            ?? $row['live_avg_view_count']
            ?? 0
        );
        $creatorGmv = $this->extractMoneyInt($row['gmv'] ?? $row['ec_gmv'] ?? 0);
        $categories = [];
        foreach ((array) ($row['category_ids'] ?? $row['categories'] ?? $row['product_categories'] ?? []) as $cat) {
            if (is_string($cat) && trim($cat) !== '') {
                $categories[] = trim($cat);
            } elseif (is_array($cat) && ! empty($cat['name'])) {
                $categories[] = trim((string) $cat['name']);
            }
        }

        return [
            'creator_user_id' => (string) ($row['creator_user_id'] ?? $row['creator_open_id'] ?? $row['user_open_id'] ?? $row['id'] ?? ''),
            'creator_open_id' => (string) ($row['creator_open_id'] ?? $row['user_open_id'] ?? $row['creator_user_id'] ?? $row['id'] ?? ''),
            'username' => $rawUsername !== '' ? '@'.$rawUsername : '-',
            'handle_normalized' => strtolower($rawUsername),
            'profile_url' => $rawUsername !== '' ? 'https://www.tiktok.com/@'.$rawUsername : null,
            'nickname' => trim((string) ($row['nickname'] ?? $row['name'] ?? '')) ?: null,
            'avatar_url' => $avatarUrl !== '' ? $avatarUrl : null,
            'creator_level' => isset($row['creator_level']) ? (int) $row['creator_level'] : null,
            'followers' => max(0, $followers),
            'avg_video_views' => max(0, $avgVideoViews),
            'avg_live_views' => max(0, $avgLiveViews),
            'gmv' => $creatorGmv,
            'categories' => array_slice($categories, 0, 3),
        ];
    }

    private function extractMoneyInt(mixed $value): int
    {
        if (is_array($value)) {
            $value = $value['amount'] ?? $value['value'] ?? $value['minimum_amount'] ?? 0;
        }
        if (is_int($value) || is_float($value)) {
            return max(0, (int) round((float) $value));
        }
        $clean = preg_replace('/[^0-9.\-]/', '', (string) $value) ?? '';

        return $clean === '' ? 0 : max(0, (int) round((float) $clean));
    }

    /**
     * Dekode payload pesan JSON TikTok Affiliate IM menjadi teks ramah baca plus metadata kartu/gambar.
     *
     * @return array{
     *   text: string,
     *   image_url: string|null,
     *   image_width: int|null,
     *   image_height: int|null,
     *   card: array<string, mixed>|null
     * }
     */
    private function parseAffiliateMessagePayload(string $raw, string $type = 'TEXT'): array
    {
        $trimmed = trim($raw);
        $out = [
            'text' => '',
            'image_url' => null,
            'image_width' => null,
            'image_height' => null,
            'card' => null,
        ];
        if ($trimmed === '') {
            return $out;
        }

        $decoded = str_starts_with($trimmed, '{') ? json_decode($trimmed, true) : null;
        if (is_array($decoded)) {
            if ($type === 'IMAGE' || (! empty($decoded['url']) && filter_var((string) $decoded['url'], FILTER_VALIDATE_URL))) {
                $out['image_url'] = (string) $decoded['url'];
                $out['image_width'] = isset($decoded['width']) && is_numeric($decoded['width']) ? (int) $decoded['width'] : null;
                $out['image_height'] = isset($decoded['height']) && is_numeric($decoded['height']) ? (int) $decoded['height'] : null;
                $out['text'] = 'Foto terlampir';

                return $out;
            }
            if (! empty($decoded['product_id'])) {
                $pid = (string) $decoded['product_id'];
                $out['card'] = [
                    'kind' => 'product',
                    'product_id' => $pid,
                    'title' => trim((string) ($decoded['product_name'] ?? $decoded['title'] ?? '')) ?: null,
                    'sku' => null,
                ];
                $out['text'] = 'Kartu Produk #'.$pid;

                return $out;
            }
            $collabId = trim((string) ($decoded['target_collaboration_id'] ?? $decoded['invitation_group_id'] ?? $decoded['collaboration_id'] ?? ''));
            if ($collabId !== '' || $type === 'TARGET_COLLABORATION_CARD') {
                $out['card'] = [
                    'kind' => 'target_collaboration',
                    'id' => $collabId !== '' ? $collabId : null,
                    'title' => trim((string) ($decoded['name'] ?? $decoded['title'] ?? '')) ?: null,
                ];
                $out['text'] = $collabId !== ''
                    ? 'Kartu Undangan Target Collaboration #'.$collabId
                    : 'Kartu Undangan Target Collaboration';

                return $out;
            }
            if ($type === 'FREE_SAMPLE_CARD' || ! empty($decoded['apply_id']) || ! empty($decoded['sample_id'])) {
                $sampleId = trim((string) ($decoded['apply_id'] ?? $decoded['sample_id'] ?? ''));
                $out['card'] = [
                    'kind' => 'free_sample',
                    'id' => $sampleId !== '' ? $sampleId : null,
                    'title' => trim((string) ($decoded['product_name'] ?? $decoded['title'] ?? '')) ?: null,
                ];
                $out['text'] = $sampleId !== '' ? 'Kartu Pengajuan Sampel #'.$sampleId : 'Kartu Pengajuan Sampel';

                return $out;
            }
            $candidate = (string) ($decoded['content'] ?? $decoded['text'] ?? $decoded['title'] ?? '');
            if (trim($candidate) !== '') {
                $out['text'] = $this->translateAffiliateSystemNotice(trim($candidate));

                return $out;
            }
        }

        $out['text'] = $this->translateAffiliateSystemNotice($trimmed);

        return $out;
    }

    private function decodeAffiliateMessageText(string $raw, string $type = 'TEXT'): string
    {
        return $this->parseAffiliateMessagePayload($raw, $type)['text'];
    }

    private function translateAffiliateSystemNotice(string $text): string
    {
        // Terjemahkan kode notifikasi sistem bawaan TikTok IM agar enak dibaca tim.
        return match ($text) {
            'im_threshold_seller_five_before_respond' => 'Info TikTok: Anda dapat mengirim hingga 5 pesan awal sebelum kreator membalas.',
            'im_threshold_seller_three_before_respond' => 'Info TikTok: Anda dapat mengirim hingga 3 pesan awal sebelum kreator membalas.',
            'im_threshold_seller_one_before_respond' => 'Info TikTok: Anda dapat mengirim 1 pesan awal sebelum kreator membalas.',
            default => $text,
        };
    }

    private function authHost(): string
    {
        return 'https://auth.tiktok-shops.com';
    }

    /** Kode bisnis TikTok untuk "terlalu banyak permintaan". */
    private const RATE_LIMIT_CODE = 36009002;

    /** Kode bisnis TikTok untuk gangguan internal sementara di server TikTok. */
    private const INTERNAL_ERROR_CODE = 36009003;

    /** Kode TikTok untuk access token kedaluwarsa (perlu refresh otomatis). */
    private const EXPIRED_TOKEN_CODE = 105002;

    private function callApi(Channel $channel, string $method, string $path, array $query = [], ?array $body = null, bool $includeShopCipher = true, ?string $appKeyOverride = null, ?string $secretOverride = null): array
    {
        $this->autoRefreshToken($channel);

        // Auto-refresh token 1x bila TikTok mengembalikan code 105002 (Expired credentials),
        // dan coba lagi untuk rate limit (HTTP 429 / 36009002) atau error internal sementara (36009003 / 5xx pada GET).
        $isSafeRead = strtoupper($method) === 'GET';
        $attempts = 0;
        $tokenRefreshed = false;
        while (true) {
            $result = $this->sendSignedRequest($channel, $method, $path, $query, $body, $includeShopCipher, $appKeyOverride, $secretOverride);
            $httpStatus = (int) ($result['_http_status'] ?? 200);
            $bizCode = (int) ($result['code'] ?? 0);
            $bizMsgLower = strtolower((string) ($result['message'] ?? ''));

            $mentionsScope = str_contains($bizMsgLower, 'scope')
                || str_contains($bizMsgLower, 'permission')
                || str_contains($bizMsgLower, 'not authorized');

            $isExpiredToken = ! $mentionsScope && (
                $bizCode === self::EXPIRED_TOKEN_CODE
                || $httpStatus === 401
                || str_contains($bizMsgLower, 'expired credentials')
                || str_contains($bizMsgLower, 'token has expired')
                || str_contains($bizMsgLower, 'access token is invalid')
            );

            if ($isExpiredToken && ! $tokenRefreshed && $appKeyOverride === null && (string) $channel->refresh_token !== '' && ! Cache::has(self::refreshBackoffKey($channel))) {
                $tokenRefreshed = true;
                $refreshed = $this->refreshAccessToken($channel);
                $this->recordTokenRefresh($channel, $refreshed);
                if ($refreshed['ok']) {
                    $channel->refresh();

                    continue;
                }
            }

            $rateLimited = $httpStatus === 429 || $bizCode === self::RATE_LIMIT_CODE;
            $transientServerError = $isSafeRead && (
                $bizCode === self::INTERNAL_ERROR_CODE
                || ($httpStatus >= 500 && $httpStatus <= 504)
            );
            unset($result['_http_status']);

            if ((! $rateLimited && ! $transientServerError) || $attempts >= 2) {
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

        $method = strtoupper($method);

        $req = Http::connectTimeout(10)->timeout(20)->withHeaders([
            'x-tts-access-token' => (string) $channel->access_token,
            'Content-Type' => 'application/json',
        ]);

        // Permintaan baca diulang sekali bila koneksi ke TikTok sempat putus atau lambat.
        // Permintaan tulis tidak diulang agar tidak terkirim dua kali.
        if ($method === 'GET') {
            $req = $req->retry(2, 1000, fn (Throwable $e): bool => $e instanceof ConnectionException, throw: false);
        }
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

    /**
     * Daftar percakapan CS pembeli TikTok Shop lintas halaman (`GET /customer_service/202309/conversations`).
     * Mendukung paginasi otomatis, deteksi `can_send_message`, `buyer_id`, dan deteksi `scope_missing` untuk
     * `seller.customer_service`.
     *
     * @return array{
     *   ok: bool,
     *   scope_missing: bool,
     *   message: string,
     *   conversations: list<array<string, mixed>>,
     *   has_more: bool,
     *   next_page_token: string|null
     * }
     */
    public function fetchBuyerCsConversations(
        Channel $channel,
        int $pageSize = 20,
        ?string $pageToken = null,
        int $maxPages = 5,
    ): array {
        if (! $this->isConfigured($channel)) {
            return [
                'ok' => false,
                'scope_missing' => false,
                'message' => 'Akun TikTok Shop belum aktif.',
                'conversations' => [],
                'has_more' => false,
                'next_page_token' => null,
            ];
        }

        $items = [];
        $seen = [];
        $cursor = $pageToken;
        $hasMore = false;
        $pagesFetched = 0;
        $maxLoop = max(1, min(10, $maxPages));
        $safeSize = max(1, min(20, $pageSize));

        do {
            $query = ['page_size' => $safeSize, 'locale' => 'id-ID'];
            if ($cursor !== null && trim($cursor) !== '') {
                $query['page_token'] = trim($cursor);
            }

            try {
                $res = $this->callApi($channel, 'GET', '/customer_service/202309/conversations', $query, null);
            } catch (Throwable $e) {
                if ($items !== []) {
                    break;
                }

                return [
                    'ok' => false,
                    'scope_missing' => false,
                    'message' => $e->getMessage(),
                    'conversations' => [],
                    'has_more' => false,
                    'next_page_token' => null,
                ];
            }

            $code = (int) ($res['code'] ?? -1);
            if ($code !== 0) {
                if ($items !== []) {
                    break;
                }
                $err = $this->classifySellerApiError(
                    $code,
                    (string) ($res['message'] ?? 'Gagal mengambil inbox pembeli TikTok Shop.'),
                    'Customer Service (seller.customer_service)',
                );

                return [
                    'ok' => false,
                    'scope_missing' => $err['scope_missing'],
                    'message' => $err['message'],
                    'conversations' => [],
                    'has_more' => false,
                    'next_page_token' => null,
                ];
            }

            $data = (array) ($res['data'] ?? []);
            foreach ((array) ($data['conversations'] ?? []) as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $id = trim((string) ($row['id'] ?? $row['conversation_id'] ?? ''));
                if ($id === '' || isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;

                $participants = (array) ($row['participants'] ?? []);
                $buyer = collect($participants)->first(
                    fn ($p) => is_array($p) && strtoupper((string) ($p['role'] ?? '')) === 'BUYER',
                );
                $latest = is_array($row['latest_message'] ?? null) ? $row['latest_message'] : [];
                $latestType = strtoupper((string) ($latest['type'] ?? 'TEXT'));
                $parsedLatest = $this->parseBuyerCsMessagePayload((string) ($latest['content'] ?? ''), $latestType);
                $ts = $latest['create_time'] ?? $row['update_time'] ?? $row['create_time'] ?? null;
                $isoTs = is_numeric($ts) && (int) $ts > 0 ? Carbon::createFromTimestamp((int) $ts)->toIso8601String() : null;

                $items[] = [
                    'conversation_id' => $id,
                    'buyer_id' => trim((string) ($buyer['user_id'] ?? $buyer['im_user_id'] ?? $row['buyer_user_id'] ?? '')),
                    'buyer_name' => trim((string) ($buyer['nickname'] ?? $buyer['name'] ?? 'Pembeli TikTok')),
                    'buyer_avatar' => trim((string) ($buyer['avatar'] ?? '')) ?: null,
                    'unread_count' => max(0, (int) ($row['unread_count'] ?? 0)),
                    'can_send_message' => array_key_exists('can_send_message', $row) ? (bool) $row['can_send_message'] : true,
                    'participant_count' => max(1, (int) ($row['participant_count'] ?? count($participants) ?: 2)),
                    'last_message' => $parsedLatest['text'],
                    'last_message_type' => $latestType,
                    'last_message_at' => $isoTs,
                    'updated_at' => $isoTs,
                ];
            }

            $next = trim((string) ($data['next_page_token'] ?? ''));
            $hasMore = $next !== '' && $next !== (string) $cursor;
            $cursor = $hasMore ? $next : null;
            $pagesFetched++;
        } while ($hasMore && $pagesFetched < $maxLoop);

        usort($items, static fn (array $a, array $b): int => strcmp((string) ($b['last_message_at'] ?? ''), (string) ($a['last_message_at'] ?? '')));

        return [
            'ok' => true,
            'scope_missing' => false,
            'message' => 'OK',
            'conversations' => $items,
            'has_more' => $hasMore,
            'next_page_token' => $cursor,
        ];
    }

    /**
     * Pesan CS pembeli TikTok Shop lengkap dengan parsing foto dan kartu interaktif
     * (`GET /customer_service/202309/conversations/{id}/messages`).
     *
     * @return array{
     *   ok: bool,
     *   scope_missing: bool,
     *   message: string,
     *   messages: list<array<string, mixed>>,
     *   has_more: bool,
     *   next_page_token: string|null
     * }
     */
    public function fetchBuyerCsMessages(
        Channel $channel,
        string $conversationId,
        int $pageSize = 20,
        ?string $pageToken = null,
    ): array {
        if (! $this->isConfigured($channel)) {
            return [
                'ok' => false,
                'scope_missing' => false,
                'message' => 'Akun TikTok Shop belum aktif.',
                'messages' => [],
                'has_more' => false,
                'next_page_token' => null,
            ];
        }

        $cid = rawurlencode(trim($conversationId));
        $query = [
            'page_size' => max(1, min(20, $pageSize)),
            'locale' => 'id-ID',
            'sort_order' => 'DESC',
        ];
        if ($pageToken !== null && trim($pageToken) !== '') {
            $query['page_token'] = trim($pageToken);
        }

        try {
            $res = $this->callApi($channel, 'GET', "/customer_service/202309/conversations/{$cid}/messages", $query, null);
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'scope_missing' => false,
                'message' => $e->getMessage(),
                'messages' => [],
                'has_more' => false,
                'next_page_token' => null,
            ];
        }

        $code = (int) ($res['code'] ?? -1);
        if ($code !== 0) {
            $err = $this->classifySellerApiError(
                $code,
                (string) ($res['message'] ?? 'Gagal memuat pesan CS TikTok.'),
                'Customer Service (seller.customer_service)',
            );

            return [
                'ok' => false,
                'scope_missing' => $err['scope_missing'],
                'message' => $err['message'],
                'messages' => [],
                'has_more' => false,
                'next_page_token' => null,
            ];
        }

        $data = (array) ($res['data'] ?? []);
        $messages = [];
        foreach ((array) ($data['messages'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $sender = is_array($row['sender'] ?? null) ? $row['sender'] : [];
            $roleRaw = strtoupper((string) ($sender['role'] ?? 'BUYER'));
            $msgType = strtoupper((string) ($row['type'] ?? 'TEXT'));
            $parsed = $this->parseBuyerCsMessagePayload((string) ($row['content'] ?? ''), $msgType);
            $ts = $row['create_time'] ?? null;

            $isSystem = $roleRaw === 'SYSTEM'
                || $roleRaw === 'PLATFORM'
                || in_array($msgType, ['NOTIFICATION', 'BUYER_ENTER_FROM_TRANSFER', 'ALLOCATED_SERVICE'], true);

            $senderRole = $isSystem
                ? 'SYSTEM'
                : (in_array($roleRaw, ['CUSTOMER_SERVICE', 'SHOP', 'SELLER', 'SHOP_SUB_ACCOUNT'], true) ? 'SELLER' : 'BUYER');

            $messages[] = [
                'message_id' => (string) ($row['id'] ?? uniqid('ttcs_', true)),
                'type' => $msgType,
                'sender_role' => $senderRole,
                'sender_name' => trim((string) ($sender['nickname'] ?? $sender['name'] ?? ($senderRole === 'BUYER' ? 'Pembeli' : ($senderRole === 'SYSTEM' ? 'Sistem TikTok' : ($channel->shop_name ?: 'JUNSO STORE'))))),
                'content' => $parsed['text'],
                'image_url' => $parsed['image_url'],
                'image_width' => $parsed['image_width'],
                'image_height' => $parsed['image_height'],
                'video_url' => $parsed['video_url'],
                'card' => $parsed['card'],
                'sent_at' => is_numeric($ts) && (int) $ts > 0 ? Carbon::createFromTimestamp((int) $ts)->toIso8601String() : null,
            ];
        }
        usort($messages, static fn (array $a, array $b): int => strcmp((string) ($a['sent_at'] ?? ''), (string) ($b['sent_at'] ?? '')));

        $nextToken = trim((string) ($data['next_page_token'] ?? ''));

        return [
            'ok' => true,
            'scope_missing' => false,
            'message' => 'OK',
            'messages' => $messages,
            'has_more' => $nextToken !== '' && count($messages) > 0,
            'next_page_token' => $nextToken !== '' ? $nextToken : null,
        ];
    }

    /**
     * Kirim pesan CS ke pembeli TikTok Shop (mendukung TEXT, IMAGE, PRODUCT_CARD, ORDER_CARD,
     * LOGISTICS_CARD, RETURN_REFUND_CARD, COUPON_CARD) melalui
     * `POST /customer_service/202309/conversations/{id}/messages`.
     *
     * @param  array<string, mixed>  $cardData
     * @return array{ok: bool, scope_missing: bool, message_id: string|null, message: string}
     */
    public function sendBuyerCsMessage(
        Channel $channel,
        string $conversationId,
        string $content,
        string $type = 'TEXT',
        array $cardData = [],
    ): array {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message_id' => null, 'message' => 'Akun TikTok Shop belum aktif.'];
        }

        $typeNorm = strtoupper(trim($type));
        $encodedContent = match ($typeNorm) {
            'IMAGE' => json_encode(array_filter([
                'url' => (string) ($cardData['url'] ?? ''),
                'width' => isset($cardData['width']) ? (int) $cardData['width'] : null,
                'height' => isset($cardData['height']) ? (int) $cardData['height'] : null,
            ], static fn ($v): bool => $v !== null && $v !== ''), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'PRODUCT_CARD' => json_encode([
                'product_id' => (string) ($cardData['product_id'] ?? ''),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'ORDER_CARD' => json_encode([
                'order_id' => (string) ($cardData['order_id'] ?? ''),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'LOGISTICS_CARD' => json_encode(array_filter([
                'order_id' => (string) ($cardData['order_id'] ?? ''),
                'tracking_number' => (string) ($cardData['tracking_number'] ?? ''),
            ], static fn ($v): bool => $v !== ''), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'RETURN_REFUND_CARD' => json_encode(array_filter([
                'return_id' => (string) ($cardData['return_id'] ?? ''),
                'order_id' => (string) ($cardData['order_id'] ?? ''),
            ], static fn ($v): bool => $v !== ''), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'COUPON_CARD' => json_encode([
                'coupon_id' => (string) ($cardData['coupon_id'] ?? ''),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            default => json_encode(['content' => trim($content)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        };
        if (! in_array($typeNorm, ['TEXT', 'IMAGE', 'PRODUCT_CARD', 'ORDER_CARD', 'LOGISTICS_CARD', 'RETURN_REFUND_CARD', 'COUPON_CARD'], true)) {
            $typeNorm = 'TEXT';
        }

        $cid = rawurlencode(trim($conversationId));
        try {
            $res = $this->callApi($channel, 'POST', "/customer_service/202309/conversations/{$cid}/messages", [], [
                'type' => $typeNorm,
                'content' => $encodedContent ?: '{"content":""}',
            ]);
        } catch (Throwable $e) {
            return ['ok' => false, 'scope_missing' => false, 'message_id' => null, 'message' => $e->getMessage()];
        }

        $code = (int) ($res['code'] ?? -1);
        if ($code === 0) {
            return [
                'ok' => true,
                'scope_missing' => false,
                'message_id' => (string) ($res['data']['message_id'] ?? $res['data']['id'] ?? ''),
                'message' => match ($typeNorm) {
                    'IMAGE' => 'Foto berhasil dikirim ke pembeli TikTok Shop.',
                    'PRODUCT_CARD' => 'Kartu produk berhasil dikirim ke pembeli TikTok Shop.',
                    'ORDER_CARD' => 'Kartu pesanan berhasil dikirim ke pembeli TikTok Shop.',
                    'LOGISTICS_CARD' => 'Kartu lacak pengiriman berhasil dikirim ke pembeli TikTok Shop.',
                    'RETURN_REFUND_CARD' => 'Kartu retur berhasil dikirim ke pembeli TikTok Shop.',
                    default => 'Balasan berhasil dikirim ke pembeli TikTok Shop.',
                },
            ];
        }

        $err = $this->classifySellerApiError(
            $code,
            (string) ($res['message'] ?? 'Gagal mengirim balasan CS TikTok Shop.'),
            'Customer Service (seller.customer_service)',
        );

        return [
            'ok' => false,
            'scope_missing' => $err['scope_missing'],
            'message_id' => null,
            'message' => $err['message'],
        ];
    }

    /**
     * Unggah gambar ke server CS TikTok Shop sebelum dikirim sebagai pesan `IMAGE`
     * (`POST /customer_service/202309/images/upload`).
     *
     * @return array{ok: bool, scope_missing: bool, url: string|null, width: int|null, height: int|null, message: string}
     */
    public function uploadBuyerCsImage(Channel $channel, string $filePath, string $fileName, string $mimeType = 'image/jpeg'): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'url' => null, 'width' => null, 'height' => null, 'message' => 'Akun TikTok Shop belum aktif.'];
        }
        if (! is_file($filePath)) {
            return ['ok' => false, 'scope_missing' => false, 'url' => null, 'width' => null, 'height' => null, 'message' => 'Berkas gambar tidak ditemukan.'];
        }

        try {
            $res = $this->sendSignedMultipartRequest(
                channel: $channel,
                path: '/customer_service/202309/images/upload',
                fieldName: 'data',
                filePath: $filePath,
                fileName: $fileName,
                mimeType: $mimeType,
            );
        } catch (Throwable $e) {
            return ['ok' => false, 'scope_missing' => false, 'url' => null, 'width' => null, 'height' => null, 'message' => $e->getMessage()];
        }

        $code = (int) ($res['code'] ?? -1);
        $url = trim((string) ($res['data']['url'] ?? ''));
        if ($code === 0 && $url !== '') {
            return [
                'ok' => true,
                'scope_missing' => false,
                'url' => $url,
                'width' => isset($res['data']['width']) ? (int) $res['data']['width'] : null,
                'height' => isset($res['data']['height']) ? (int) $res['data']['height'] : null,
                'message' => 'Foto berhasil diunggah ke TikTok Shop.',
            ];
        }

        $err = $this->classifySellerApiError(
            $code,
            (string) ($res['message'] ?? 'Gagal mengunggah foto ke CS TikTok Shop.'),
            'Customer Service (seller.customer_service)',
        );

        return [
            'ok' => false,
            'scope_missing' => $err['scope_missing'],
            'url' => null,
            'width' => null,
            'height' => null,
            'message' => $err['message'],
        ];
    }

    /**
     * Mulai atau buka kembali percakapan CS dengan pembeli berdasarkan `buyer_user_id`
     * (`POST /customer_service/202309/conversations`).
     *
     * @return array{ok: bool, scope_missing: bool, conversation_id: string|null, message: string}
     */
    public function createBuyerCsConversation(Channel $channel, string $buyerUserId): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'conversation_id' => null, 'message' => 'Akun TikTok Shop belum aktif.'];
        }
        $uid = trim($buyerUserId);
        if ($uid === '') {
            return ['ok' => false, 'scope_missing' => false, 'conversation_id' => null, 'message' => 'ID pembeli TikTok Shop tidak ditemukan pada pesanan ini.'];
        }

        try {
            $res = $this->callApi($channel, 'POST', '/customer_service/202309/conversations', [], [
                'buyer_user_id' => $uid,
            ]);
        } catch (Throwable $e) {
            return ['ok' => false, 'scope_missing' => false, 'conversation_id' => null, 'message' => $e->getMessage()];
        }

        $code = (int) ($res['code'] ?? -1);
        $convId = trim((string) ($res['data']['conversation_id'] ?? $res['data']['id'] ?? ''));
        if ($code === 0 && $convId !== '') {
            return [
                'ok' => true,
                'scope_missing' => false,
                'conversation_id' => $convId,
                'message' => 'Percakapan dengan pembeli berhasil dibuka.',
            ];
        }

        $err = $this->classifySellerApiError(
            $code,
            (string) ($res['message'] ?? 'Gagal membuka percakapan dengan pembeli TikTok Shop.'),
            'Customer Service (seller.customer_service)',
        );

        return [
            'ok' => false,
            'scope_missing' => $err['scope_missing'],
            'conversation_id' => null,
            'message' => $err['message'],
        ];
    }

    /**
     * Tandai percakapan CS pembeli sudah dibaca (`POST /customer_service/202309/conversations/{id}/read`).
     *
     * @return array{ok: bool, scope_missing: bool, message: string}
     */
    public function markBuyerCsConversationRead(Channel $channel, string $conversationId): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'Akun TikTok Shop belum aktif.'];
        }

        $cid = rawurlencode(trim($conversationId));
        try {
            $res = $this->callApi($channel, 'POST', "/customer_service/202309/conversations/{$cid}/read", [], []);
        } catch (Throwable $e) {
            return ['ok' => false, 'scope_missing' => false, 'message' => $e->getMessage()];
        }

        if ((int) ($res['code'] ?? -1) === 0) {
            return ['ok' => true, 'scope_missing' => false, 'message' => 'Percakapan ditandai sudah dibaca.'];
        }

        $err = $this->classifySellerApiError(
            (int) ($res['code'] ?? -1),
            (string) ($res['message'] ?? 'Gagal menandai pesan sudah dibaca.'),
            'Customer Service (seller.customer_service)',
        );

        return ['ok' => false, 'scope_missing' => $err['scope_missing'], 'message' => $err['message']];
    }

    /**
     * Metrik performa dan SLA layanan pelanggan TikTok Shop (`GET /customer_service/202309/performance`).
     *
     * @return array{ok: bool, scope_missing: bool, message: string, performance: array<string, mixed>|null}
     */
    public function fetchBuyerCsPerformance(Channel $channel, Carbon $start, Carbon $end): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'Akun TikTok Shop belum aktif.', 'performance' => null];
        }

        try {
            $res = $this->callApi($channel, 'GET', '/customer_service/202309/performance', [
                'support_date_ge' => $start->format('Y-m-d'),
                'support_date_lt' => $end->format('Y-m-d'),
            ], null);
        } catch (Throwable $e) {
            return ['ok' => false, 'scope_missing' => false, 'message' => $e->getMessage(), 'performance' => null];
        }

        $code = (int) ($res['code'] ?? -1);
        if ($code !== 0) {
            $err = $this->classifySellerApiError(
                $code,
                (string) ($res['message'] ?? 'Gagal memuat performa CS TikTok Shop.'),
                'Customer Service (seller.customer_service)',
            );

            return ['ok' => false, 'scope_missing' => $err['scope_missing'], 'message' => $err['message'], 'performance' => null];
        }

        $perf = (array) ($res['data']['performance'] ?? $res['data'] ?? []);

        return [
            'ok' => true,
            'scope_missing' => false,
            'message' => 'Performa CS TikTok Shop berhasil dimuat.',
            'performance' => [
                'support_session_count' => max(0, (int) ($perf['support_session_count'] ?? 0)),
                'response_percentage' => (string) ($perf['response_percentage'] ?? '0%'),
                'response_time_mins' => is_numeric($perf['response_time_mins'] ?? null) ? round((float) $perf['response_time_mins'], 1) : 0.0,
                'satisfaction_percentage' => (string) ($perf['satisfaction_percentage'] ?? '0%'),
            ],
        ];
    }

    /**
     * Ambil timeline pelacakan paket resmi TikTok Shop (`GET /fulfillment/202309/orders/{order_id}/tracking`).
     * Memerlukan scope `seller.fulfillment.basic` (sudah aktif pada akun JUNSO STORE).
     *
     * @return array{ok: bool, scope_missing: bool, message: string, tracking: list<array{timestamp: string|null, description: string, status: string}>}
     */
    public function fetchOrderTracking(Channel $channel, string $externalOrderId): array
    {
        if (! $this->isConfigured($channel) || trim($externalOrderId) === '') {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'ID pesanan TikTok Shop tidak tersedia.', 'tracking' => []];
        }

        $oid = rawurlencode(trim($externalOrderId));
        try {
            $res = $this->callApi($channel, 'GET', "/fulfillment/202309/orders/{$oid}/tracking", [], null);
        } catch (Throwable $e) {
            return ['ok' => false, 'scope_missing' => false, 'message' => $e->getMessage(), 'tracking' => []];
        }

        $code = (int) ($res['code'] ?? -1);
        if ($code !== 0) {
            $err = $this->classifySellerApiError(
                $code,
                (string) ($res['message'] ?? 'Pelacakan paket TikTok Shop belum tersedia.'),
                'Fulfillment Basic (seller.fulfillment.basic)',
            );

            return ['ok' => false, 'scope_missing' => $err['scope_missing'], 'message' => $err['message'], 'tracking' => []];
        }

        $events = [];
        foreach ((array) ($res['data']['tracking'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $tsMs = $row['update_time_millis'] ?? $row['update_time'] ?? null;
            $iso = null;
            if (is_numeric($tsMs) && (int) $tsMs > 0) {
                $secs = (int) $tsMs > 9999999999 ? (int) floor(((int) $tsMs) / 1000) : (int) $tsMs;
                $iso = Carbon::createFromTimestamp($secs)->toIso8601String();
            }
            $events[] = [
                'timestamp' => $iso,
                'description' => trim((string) ($row['description'] ?? 'Pembaruan status pengiriman')),
                'status' => strtoupper(trim((string) ($row['status'] ?? 'IN_TRANSIT'))),
            ];
        }

        return [
            'ok' => true,
            'scope_missing' => false,
            'message' => count($events) > 0
                ? count($events).' titik pelacakan paket berhasil dimuat.'
                : 'Belum ada riwayat perpindahan paket dari kurir TikTok Shop.',
            'tracking' => $events,
        ];
    }

    /**
     * Setujui atau tolak pengajuan retur/refund pembeli di TikTok Shop
     * (`POST /return_refund/202309/returns/{return_id}/approve` atau `/reject`).
     *
     * @return array{ok: bool, scope_missing: bool, message: string}
     */
    public function reviewReturnRequest(
        Channel $channel,
        string $returnId,
        string $action,
        ?string $decision = null,
        ?string $rejectReason = null,
        ?string $comment = null,
    ): array {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'Akun TikTok Shop belum aktif.'];
        }

        $rid = rawurlencode(trim($returnId));
        $isApprove = strtolower(trim($action)) === 'approve';
        $path = $isApprove
            ? "/return_refund/202309/returns/{$rid}/approve"
            : "/return_refund/202309/returns/{$rid}/reject";

        if ($isApprove) {
            $allowedApprove = ['APPROVE_REFUND', 'APPROVE_RETURN', 'APPROVE_RECEIVED_PACKAGE', 'APPROVE_REPLACEMENT', 'ISSUE_REPLACEMENT_REFUND', 'OFFER_PARTIAL_REFUND'];
            $dec = strtoupper(trim((string) ($decision ?? 'APPROVE_RETURN')));
            $body = [
                'decision' => in_array($dec, $allowedApprove, true) ? $dec : 'APPROVE_RETURN',
            ];
        } else {
            $allowedReject = ['REJECT_REFUND', 'REJECT_RETURN', 'REJECT_RECEIVED_PACKAGE', 'REJECT_REPLACEMENT'];
            $dec = strtoupper(trim((string) ($decision ?? 'REJECT_RETURN')));
            $body = [
                'decision' => in_array($dec, $allowedReject, true) ? $dec : 'REJECT_RETURN',
                'reject_reason' => trim((string) ($rejectReason ?? '')) ?: 'seller_reject_apply_package_has_been_delivered',
            ];
            if ($comment !== null && trim($comment) !== '') {
                $body['comment'] = mb_substr(trim($comment), 0, 500);
            }
        }

        try {
            $res = $this->callApi($channel, 'POST', $path, [], $body);
        } catch (Throwable $e) {
            return ['ok' => false, 'scope_missing' => false, 'message' => $e->getMessage()];
        }

        $code = (int) ($res['code'] ?? -1);
        if ($code === 0) {
            return [
                'ok' => true,
                'scope_missing' => false,
                'message' => $isApprove
                    ? "Pengajuan retur #{$returnId} berhasil disetujui di TikTok Shop."
                    : "Pengajuan retur #{$returnId} berhasil ditolak di TikTok Shop.",
            ];
        }

        $err = $this->classifySellerApiError(
            $code,
            (string) ($res['message'] ?? 'Gagal memproses keputusan retur TikTok Shop.'),
            'Return & Refund (seller.return_refund)',
        );

        return ['ok' => false, 'scope_missing' => $err['scope_missing'], 'message' => $err['message']];
    }

    /**
     * Setujui atau tolak permintaan pembatalan pesanan di TikTok Shop
     * (`POST /return_refund/202309/cancellations/{cancel_id}/approve` atau `/reject`).
     *
     * @return array{ok: bool, scope_missing: bool, message: string}
     */
    public function reviewCancellationRequest(
        Channel $channel,
        string $cancelId,
        string $action,
        ?string $rejectReason = null,
        ?string $comment = null,
    ): array {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'Akun TikTok Shop belum aktif.'];
        }

        $cid = rawurlencode(trim($cancelId));
        $isApprove = strtolower(trim($action)) === 'approve';
        $path = $isApprove
            ? "/return_refund/202309/cancellations/{$cid}/approve"
            : "/return_refund/202309/cancellations/{$cid}/reject";

        $body = [];
        if (! $isApprove) {
            $body['reject_reason'] = trim((string) ($rejectReason ?? '')) ?: 'seller_reject_apply_package_has_been_packed';
            if ($comment !== null && trim($comment) !== '') {
                $body['comment'] = mb_substr(trim($comment), 0, 500);
            }
        }

        try {
            $res = $this->callApi($channel, 'POST', $path, [], $body);
        } catch (Throwable $e) {
            return ['ok' => false, 'scope_missing' => false, 'message' => $e->getMessage()];
        }

        $code = (int) ($res['code'] ?? -1);
        if ($code === 0) {
            return [
                'ok' => true,
                'scope_missing' => false,
                'message' => $isApprove
                    ? "Permintaan pembatalan #{$cancelId} berhasil disetujui di TikTok Shop."
                    : "Permintaan pembatalan #{$cancelId} berhasil ditolak di TikTok Shop.",
            ];
        }

        $err = $this->classifySellerApiError(
            $code,
            (string) ($res['message'] ?? 'Gagal memproses keputusan pembatalan TikTok Shop.'),
            'Return & Refund (seller.return_refund)',
        );

        return ['ok' => false, 'scope_missing' => $err['scope_missing'], 'message' => $err['message']];
    }

    /**
     * Diagnosa kualitas listing produk resmi TikTok Shop (`GET /product/202405/products/diagnoses`).
     * Menggunakan scope `seller.product.basic` yang sudah aktif di JUNSO STORE.
     *
     * @param  list<string>  $productIds
     * @return array{ok: bool, scope_missing: bool, message: string, diagnoses: list<array<string, mixed>>}
     */
    public function diagnoseProductListings(Channel $channel, array $productIds): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'Akun TikTok Shop belum aktif.', 'diagnoses' => []];
        }

        $ids = array_values(array_unique(array_filter(array_map('trim', $productIds))));
        if ($ids === []) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'Pilih minimal 1 produk TikTok Shop.', 'diagnoses' => []];
        }

        $paths = [
            '/product/202405/products/diagnoses',
            '/product/202411/products/diagnoses',
        ];
        $lastError = 'Endpoint diagnosa listing TikTok Shop tidak tersedia.';
        $scopeMissing = false;

        foreach ($paths as $path) {
            try {
                $res = $this->callApi($channel, 'GET', $path, [
                    'product_ids' => implode(',', array_slice($ids, 0, 20)),
                ], null);
            } catch (Throwable $e) {
                $lastError = $e->getMessage();

                continue;
            }

            $code = (int) ($res['code'] ?? -1);
            $msg = (string) ($res['message'] ?? 'Respon diagnosa produk tidak valid.');
            if ($code === 0) {
                $out = [];
                foreach ((array) ($res['data']['products'] ?? []) as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $issues = [];
                    foreach ((array) ($row['diagnoses'] ?? []) as $diag) {
                        if (! is_array($diag)) {
                            continue;
                        }
                        foreach ((array) ($diag['diagnosis_results'] ?? []) as $dr) {
                            if (! is_array($dr)) {
                                continue;
                            }
                            $issues[] = [
                                'field' => strtoupper((string) ($diag['field'] ?? 'GENERAL')),
                                'code' => (string) ($dr['code'] ?? ''),
                                'how_to_solve' => trim((string) ($dr['how_to_solve'] ?? '')),
                                'quality_tier' => strtoupper((string) ($dr['quality_tier'] ?? 'FAIR')),
                            ];
                        }
                    }

                    $quality = is_array($row['listing_quality'] ?? null) ? $row['listing_quality'] : [];
                    $out[] = [
                        'product_id' => (string) ($row['id'] ?? ''),
                        'quality_tier' => strtoupper((string) ($quality['current_tier'] ?? 'FAIR')),
                        'remaining_recommendations' => max(0, (int) ($quality['remaining_recommendations'] ?? count($issues))),
                        'issues' => $issues,
                    ];
                }

                return [
                    'ok' => true,
                    'scope_missing' => false,
                    'message' => 'Diagnosa listing resmi TikTok Shop selesai.',
                    'diagnoses' => $out,
                ];
            }

            $err = $this->classifySellerApiError($code, $msg, 'Product Basic (seller.product.basic)');
            $lastError = $err['message'];
            if ($err['scope_missing']) {
                $scopeMissing = true;
                break;
            }
            if ($err['version_unsupported']) {
                continue;
            }
            break;
        }

        return ['ok' => false, 'scope_missing' => $scopeMissing, 'message' => $lastError, 'diagnoses' => []];
    }

    /**
     * Dekode payload pesan CS pembeli TikTok Shop (TEXT, IMAGE, VIDEO, PRODUCT_CARD, ORDER_CARD,
     * LOGISTICS_CARD, RETURN_REFUND_CARD, COUPON_CARD, NOTIFICATION).
     *
     * @return array{
     *   text: string,
     *   image_url: string|null,
     *   image_width: int|null,
     *   image_height: int|null,
     *   video_url: string|null,
     *   card: array<string, mixed>|null
     * }
     */
    private function parseBuyerCsMessagePayload(string $raw, string $type = 'TEXT'): array
    {
        $trimmed = trim($raw);
        $out = [
            'text' => '',
            'image_url' => null,
            'image_width' => null,
            'image_height' => null,
            'video_url' => null,
            'card' => null,
        ];
        if ($trimmed === '') {
            return $out;
        }

        $decoded = str_starts_with($trimmed, '{') ? json_decode($trimmed, true) : null;
        if (is_array($decoded)) {
            if ($type === 'IMAGE' || (! empty($decoded['url']) && filter_var((string) $decoded['url'], FILTER_VALIDATE_URL) && $type !== 'VIDEO')) {
                $out['image_url'] = (string) $decoded['url'];
                $out['image_width'] = isset($decoded['width']) && is_numeric($decoded['width']) ? (int) $decoded['width'] : null;
                $out['image_height'] = isset($decoded['height']) && is_numeric($decoded['height']) ? (int) $decoded['height'] : null;
                $out['text'] = 'Foto terlampir';

                return $out;
            }
            if ($type === 'VIDEO' && ! empty($decoded['url'])) {
                $out['video_url'] = (string) $decoded['url'];
                $out['image_url'] = ! empty($decoded['cover_url']) ? (string) $decoded['cover_url'] : null;
                $out['text'] = 'Video terlampir';

                return $out;
            }
            if ($type === 'PRODUCT_CARD' || ! empty($decoded['product_id'])) {
                $pid = trim((string) ($decoded['product_id'] ?? ''));
                $out['card'] = [
                    'kind' => 'product',
                    'product_id' => $pid,
                    'title' => trim((string) ($decoded['product_name'] ?? $decoded['title'] ?? '')) ?: null,
                    'sku' => null,
                ];
                $out['text'] = $pid !== '' ? 'Kartu Produk #'.$pid : 'Kartu Produk';

                return $out;
            }
            if ($type === 'RETURN_REFUND_CARD' || ! empty($decoded['return_id'])) {
                $rid = trim((string) ($decoded['return_id'] ?? ''));
                $oid = trim((string) ($decoded['order_id'] ?? ''));
                $out['card'] = [
                    'kind' => 'return_refund',
                    'return_id' => $rid,
                    'order_id' => $oid !== '' ? $oid : null,
                ];
                $out['text'] = $rid !== '' ? 'Kartu Retur / Refund #'.$rid : 'Kartu Retur / Refund';

                return $out;
            }
            if ($type === 'LOGISTICS_CARD') {
                $oid = trim((string) ($decoded['order_id'] ?? ''));
                $trk = trim((string) ($decoded['tracking_number'] ?? ''));
                $out['card'] = [
                    'kind' => 'logistics',
                    'order_id' => $oid !== '' ? $oid : null,
                    'tracking_number' => $trk !== '' ? $trk : null,
                ];
                $out['text'] = $trk !== '' ? 'Kartu Pengiriman · Resi '.$trk : ($oid !== '' ? 'Kartu Pengiriman · Order #'.$oid : 'Kartu Pengiriman');

                return $out;
            }
            if ($type === 'ORDER_CARD' || ! empty($decoded['order_id'])) {
                $oid = trim((string) ($decoded['order_id'] ?? ''));
                $out['card'] = [
                    'kind' => 'order',
                    'order_id' => $oid,
                ];
                $out['text'] = $oid !== '' ? 'Kartu Pesanan #'.$oid : 'Kartu Pesanan';

                return $out;
            }
            if ($type === 'COUPON_CARD' || ! empty($decoded['coupon_id'])) {
                $cid = trim((string) ($decoded['coupon_id'] ?? ''));
                $out['card'] = [
                    'kind' => 'coupon',
                    'coupon_id' => $cid,
                    'title' => trim((string) ($decoded['title'] ?? '')) ?: null,
                ];
                $out['text'] = $cid !== '' ? 'Kartu Voucher #'.$cid : 'Kartu Voucher';

                return $out;
            }
            $candidate = (string) ($decoded['content'] ?? $decoded['text'] ?? $decoded['title'] ?? '');
            if (trim($candidate) !== '') {
                $out['text'] = trim($candidate);

                return $out;
            }
        }

        if ($type === 'BUYER_ENTER_FROM_TRANSFER') {
            $out['text'] = 'Pembeli dialihkan ke agen CS toko.';

            return $out;
        }

        $out['text'] = $trimmed;

        return $out;
    }

    /**
     * Klasifikasi error Seller API (CS, Fulfillment, Return/Refund, Product) agar pesan scope akurat.
     *
     * @return array{scope_missing: bool, version_unsupported: bool, expired: bool, message: string}
     */
    private function classifySellerApiError(int $code, string $msg, string $scopeLabel): array
    {
        $lower = strtolower($msg);
        $mentionsScope = str_contains($lower, 'scope')
            || str_contains($lower, 'permission')
            || str_contains($lower, 'not authorized')
            || str_contains($lower, 'unauthorized')
            || str_contains($lower, 'access denied')
            || str_contains($lower, 'no access');

        $isExpired = ! $mentionsScope && (
            $code === self::EXPIRED_TOKEN_CODE
            || str_contains($lower, 'expired credentials')
            || str_contains($lower, 'token has expired')
            || str_contains($lower, 'access token is invalid')
        );

        if ($isExpired) {
            return [
                'scope_missing' => false,
                'version_unsupported' => false,
                'expired' => true,
                'message' => "Token akses TikTok Shop kedaluwarsa [TikTok code {$code}]. Klik Sambungkan Ulang di menu Toko Online.",
            ];
        }

        $versionUnsupported = str_contains($lower, 'invalid api version')
            || str_contains($lower, 'not found')
            || str_contains($lower, 'invalid path')
            || str_contains($lower, 'unsupported api')
            || $code === 404;

        if ($versionUnsupported) {
            return [
                'scope_missing' => false,
                'version_unsupported' => true,
                'expired' => false,
                'message' => "[TikTok code {$code}] {$msg}",
            ];
        }

        $scopeMissing = in_array($code, [105005, 106001, 403], true) || $mentionsScope;
        if ($scopeMissing) {
            return [
                'scope_missing' => true,
                'version_unsupported' => false,
                'expired' => false,
                'message' => "Izin TikTok Seller · {$scopeLabel} belum aktif pada token toko saat ini. Aktifkan di TikTok Shop Partner Center → Manage API → Publish → lalu klik Sambungkan Ulang di menu Toko Online.",
            ];
        }

        return [
            'scope_missing' => false,
            'version_unsupported' => false,
            'expired' => false,
            'message' => "[TikTok code {$code}] {$msg}",
        ];
    }

    /**
     * Request multipart bertanda tangan HMAC-SHA256 sesuai spesifikasi TikTok Shop Open API
     * (untuk `multipart/form-data`, body biner tidak dimasukkan dalam string signature).
     *
     * @return array<string, mixed>
     */
    private function sendSignedMultipartRequest(
        Channel $channel,
        string $path,
        string $fieldName,
        string $filePath,
        string $fileName,
        string $mimeType,
    ): array {
        $this->autoRefreshToken($channel);
        $appKey = trim((string) $this->settings->get('tiktok_app_key'));
        $secret = trim((string) $this->settings->get('tiktok_app_secret'));
        $shopCipher = (string) ($channel->credentials['shop_cipher'] ?? '');
        $timestamp = time();

        $params = [
            'app_key' => $appKey,
            'timestamp' => $timestamp,
        ];
        if ($shopCipher !== '') {
            $params['shop_cipher'] = $shopCipher;
        }
        ksort($params);
        $canonical = '';
        foreach ($params as $k => $v) {
            $canonical .= $k.$v;
        }
        $signString = $secret.$path.$canonical.$secret;
        $params['sign'] = hash_hmac('sha256', $signString, $secret);

        $url = $this->baseUrl().$path.'?'.http_build_query($params);
        $response = Http::connectTimeout(10)
            ->timeout(25)
            ->withHeaders(['x-tts-access-token' => (string) $channel->access_token])
            ->attach($fieldName, (string) file_get_contents($filePath), $fileName, ['Content-Type' => $mimeType])
            ->post($url);

        $json = $response->json();

        return is_array($json)
            ? $json
            : ['code' => $response->status() ?: -1, 'message' => 'HTTP '.$response->status()];
    }

    /**
     * Ambil URL dokumen label pengiriman resmi TikTok Shop (`GET /fulfillment/202309/packages/{package_id}/shipping_documents`).
     *
     * @return array{ok: bool, doc_url: string|null, message: string}
     */
    public function fetchShippingDocumentUrl(Channel $channel, string $packageId, string $docType = 'SHIPPING_LABEL'): array
    {
        if (! $this->isConfigured($channel) || trim($packageId) === '') {
            return ['ok' => false, 'doc_url' => null, 'message' => 'Package ID tidak tersedia.'];
        }

        $pid = rawurlencode(trim($packageId));
        try {
            $res = $this->callApi($channel, 'GET', "/fulfillment/202309/packages/{$pid}/shipping_documents", [
                'document_type' => $docType,
                'document_size' => 'A6',
            ], null);
        } catch (Throwable $e) {
            return ['ok' => false, 'doc_url' => null, 'message' => $e->getMessage()];
        }

        $url = trim((string) ($res['data']['doc_url'] ?? ''));
        if ((int) ($res['code'] ?? -1) === 0 && $url !== '') {
            return ['ok' => true, 'doc_url' => $url, 'message' => 'Label pengiriman resmi siap diunduh.'];
        }

        return ['ok' => false, 'doc_url' => null, 'message' => (string) ($res['message'] ?? 'Label PDF TikTok belum tersedia.')];
    }

    private function baseUrl(): string
    {
        return (string) config('services.tiktok.production_url');
    }
}
