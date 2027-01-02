<?php

namespace App\Services\Channels;

use App\Contracts\MarketplaceChannelInterface;
use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\OmnichannelOrder;
use App\Services\CrmSettingsService;
use App\Support\PlatformCallGuard;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Adapter Shopee Open Platform API v2 (OAuth, HMAC-SHA256, Sync Stok/Order, Resi).
 */
class ShopeeAdapter implements MarketplaceChannelInterface
{
    /** Batas aman jumlah halaman per sinkronisasi (100 item/halaman). */
    private const MAX_PAGES = 30;

    public function __construct(private readonly CrmSettingsService $settings) {}

    public function code(): ChannelCode
    {
        return ChannelCode::Shopee;
    }

    public function isConfigured(Channel $channel): bool
    {
        $partnerId = (string) $this->settings->get('shopee_partner_id');
        $partnerKey = (string) $this->settings->get('shopee_partner_key');

        return $partnerId !== '' && $partnerKey !== '' && (string) $channel->access_token !== '' && (string) $channel->external_shop_id !== '';
    }

    public function authorizationUrl(string $redirectUri): ?string
    {
        $partnerId = (string) $this->settings->get('shopee_partner_id');
        $partnerKey = (string) $this->settings->get('shopee_partner_key');

        if ($partnerId === '' || $partnerKey === '') {
            return null;
        }

        $path = '/api/v2/shop/auth_partner';
        $timestamp = time();
        $sign = hash_hmac('sha256', $partnerId.$path.$timestamp, $partnerKey);

        return $this->baseUrl().$path.'?'.http_build_query([
            'partner_id' => (int) $partnerId,
            'timestamp' => $timestamp,
            'sign' => $sign,
            'redirect' => $redirectUri,
        ]);
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function exchangeAuthCode(Channel $channel, string $code, string $shopId): array
    {
        $partnerId = (string) $this->settings->get('shopee_partner_id');
        $partnerKey = (string) $this->settings->get('shopee_partner_key');

        if ($partnerId === '' || $partnerKey === '') {
            return ['ok' => false, 'message' => 'Partner ID / Partner Key Shopee belum diisi di Setelan API.'];
        }

        $path = '/api/v2/auth/token/get';
        $timestamp = time();
        $sign = hash_hmac('sha256', $partnerId.$path.$timestamp, $partnerKey);

        try {
            $url = $this->baseUrl().$path.'?'.http_build_query([
                'partner_id' => (int) $partnerId,
                'timestamp' => $timestamp,
                'sign' => $sign,
            ]);

            $res = Http::timeout(15)->post($url, [
                'code' => $code,
                'shop_id' => (int) $shopId,
                'partner_id' => (int) $partnerId,
            ])->json();

            if (! is_array($res) || empty($res['access_token'])) {
                return [
                    'ok' => false,
                    'message' => 'OAuth Shopee gagal: '.(string) ($res['message'] ?? $res['error'] ?? 'Token tidak dikembalikan.'),
                ];
            }

            $creds = is_array($channel->credentials) ? $channel->credentials : [];
            $creds['refresh_token_expires_at'] = now()->addDays(30)->toIso8601String();
            $channel->update([
                'external_shop_id' => $shopId,
                'access_token' => (string) $res['access_token'],
                'refresh_token' => (string) ($res['refresh_token'] ?? ''),
                'token_expires_at' => isset($res['expire_in']) ? now()->addSeconds((int) $res['expire_in']) : null,
                'credentials' => $creds,
                'mode' => 'live',
                'is_active' => true,
            ]);

            try {
                $shopInfo = $this->callShopApi($channel->fresh(), 'GET', '/api/v2/shop/get_shop_info');
                if (empty($shopInfo['error']) && ! empty($shopInfo['shop_name'])) {
                    $channel->update(['shop_name' => mb_substr((string) $shopInfo['shop_name'], 0, 120)]);
                }
            } catch (Throwable) {
                // Nama toko hanya pelengkap tampilan.
            }

            return ['ok' => true, 'message' => "Akun Shopee (Shop ID {$shopId}) berhasil terhubung."];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Gagal menghubungi server OAuth Shopee: '.$e->getMessage()];
        }
    }

    /**
     * Perbarui access token memakai refresh token (access token Shopee berlaku ±4 jam,
     * refresh token ±30 hari dan ikut diganti setiap kali refresh).
     *
     * @return array{ok: bool, message: string}
     */
    public function refreshAccessToken(Channel $channel, bool $force = false): array
    {
        $partnerId = (string) $this->settings->get('shopee_partner_id');
        $partnerKey = (string) $this->settings->get('shopee_partner_key');

        if ($partnerId === '' || $partnerKey === '') {
            return ['ok' => false, 'message' => 'Partner ID / Partner Key Shopee belum tersedia.'];
        }

        $originalToken = (string) $channel->access_token;

        // Kunci antar proses agar rotasi refresh_token Shopee tidak bertabrakan antar cron dan web.
        return \Illuminate\Support\Facades\Cache::lock('shopee-token-refresh:'.$channel->id, 25)->block(20, function () use ($channel, $partnerId, $partnerKey, $originalToken, $force): array {
            $channel->refresh();
            if ((string) $channel->access_token !== '' && (string) $channel->access_token !== $originalToken) {
                return ['ok' => true, 'message' => 'Access token Shopee sudah diperbarui proses lain.'];
            }
            if (! $force && $channel->token_expires_at !== null && $channel->token_expires_at->gt(now()->addMinutes(12))) {
                return ['ok' => true, 'message' => 'Access token Shopee masih aktif.'];
            }

            $refreshToken = (string) $channel->refresh_token;
            $shopId = (string) $channel->external_shop_id;
            if ($refreshToken === '' || $shopId === '') {
                return ['ok' => false, 'message' => 'Refresh token Shopee belum tersedia. Sambungkan ulang akun Shopee.'];
            }

            $path = '/api/v2/auth/access_token/get';
            $timestamp = time();
            $sign = hash_hmac('sha256', $partnerId.$path.$timestamp, $partnerKey);

            try {
                $url = $this->baseUrl().$path.'?'.http_build_query([
                    'partner_id' => (int) $partnerId,
                    'timestamp' => $timestamp,
                    'sign' => $sign,
                ]);

                $res = Http::timeout(15)->post($url, [
                    'refresh_token' => $refreshToken,
                    'shop_id' => (int) $shopId,
                    'partner_id' => (int) $partnerId,
                ])->json();

                if (! is_array($res) || empty($res['access_token'])) {
                    return [
                        'ok' => false,
                        'message' => 'Refresh token Shopee gagal: '.(string) ($res['message'] ?? $res['error'] ?? 'Token tidak dikembalikan.'),
                    ];
                }

                $creds = is_array($channel->credentials) ? $channel->credentials : [];
                $creds['refresh_token_expires_at'] = now()->addDays(30)->toIso8601String();
                $channel->update([
                    'access_token' => (string) $res['access_token'],
                    'refresh_token' => (string) ($res['refresh_token'] ?? $refreshToken),
                    'token_expires_at' => now()->addSeconds((int) ($res['expire_in'] ?? 14400)),
                    'credentials' => $creds,
                ]);

                return ['ok' => true, 'message' => 'Access token Shopee berhasil diperbarui.'];
            } catch (Throwable $e) {
                return ['ok' => false, 'message' => 'Gagal memperbarui token Shopee: '.$e->getMessage()];
            }
        });
    }

    /**
     * Refresh otomatis bila token akan kedaluwarsa dalam 10 menit.
     *
     * @return array{ok: bool, message: string}|null
     */
    public function ensureFreshToken(Channel $channel): ?array
    {
        if ((string) $channel->refresh_token === '' || $channel->token_expires_at === null) {
            return null;
        }

        if ($channel->token_expires_at->gt(now()->addMinutes(10))) {
            return null;
        }

        return $this->refreshAccessToken($channel);
    }

    public function testConnection(Channel $channel): array
    {
        if (! $this->isConfigured($channel)) {
            return [
                'ok' => false,
                'unconfigured' => true,
                'mode' => 'live',
                'message' => 'Akun Shopee belum terhubung. Lengkapi Partner ID dan Partner Key di Setelan API lalu klik Sambungkan Akun Shopee.',
            ];
        }

        try {
            $res = $this->callShopApi($channel, 'GET', '/api/v2/shop/get_shop_info');

            if (empty($res['error']) && ! empty($res['shop_name']) && $channel->shop_name !== $res['shop_name']) {
                $channel->update(['shop_name' => mb_substr((string) $res['shop_name'], 0, 120)]);
            }

            return [
                'ok' => empty($res['error']),
                'mode' => (string) $this->settings->get('shopee_env'),
                'message' => empty($res['error'])
                    ? 'Terhubung ke toko Shopee: '.($res['shop_name'] ?? $channel->external_shop_id)
                    : 'Shopee error: '.($res['message'] ?? $res['error']),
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

        // Paginasi: get_item_list maksimal 100/halaman, get_item_base_info maksimal 50 ID per panggilan.
        $ids = [];
        $offset = 0;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $list = $this->callShopApi($channel, 'GET', '/api/v2/product/get_item_list', [
                'offset' => $offset,
                'page_size' => 100,
                'item_status' => 'NORMAL',
            ]);

            $this->throwIfError($list, 'get_item_list');

            foreach ((array) ($list['response']['item'] ?? []) as $row) {
                $ids[] = $row['item_id'];
            }

            if (empty($list['response']['has_next_page'])) {
                break;
            }
            $offset = (int) ($list['response']['next_offset'] ?? $offset + 100);
        }

        if ($ids === []) {
            return [];
        }

        $itemList = [];
        foreach (array_chunk($ids, 50) as $chunk) {
            $info = $this->callShopApi($channel, 'GET', '/api/v2/product/get_item_base_info', [
                'item_id_list' => implode(',', $chunk),
            ]);
            $this->throwIfError($info, 'get_item_base_info');
            array_push($itemList, ...(array) ($info['response']['item_list'] ?? []));
        }

        $products = [];
        foreach ($itemList as $item) {
            $itemId = (string) $item['item_id'];
            $itemName = (string) ($item['item_name'] ?? '');
            $imageUrl = $item['image']['image_url_list'][0] ?? null;
            $weightGrams = (int) round(((float) ($item['weight'] ?? 0.2)) * 1000);
            $isActive = ($item['item_status'] ?? 'NORMAL') === 'NORMAL';

            if (! empty($item['has_model'])) {
                $models = $this->callShopApi($channel, 'GET', '/api/v2/product/get_model_list', [
                    'item_id' => $itemId,
                ]);
                $modelList = (array) ($models['response']['model'] ?? []);
                if ($modelList !== []) {
                    foreach ($modelList as $model) {
                        $modelName = (string) ($model['model_name'] ?? '');
                        $products[] = [
                            'external_product_id' => $itemId,
                            'external_variant_id' => (string) ($model['model_id'] ?? ''),
                            'external_sku' => (string) ($model['model_sku'] ?: $item['item_sku'] ?: ''),
                            'name' => trim($itemName.($modelName !== '' ? ' — '.$modelName : '')),
                            'product_name' => $itemName,
                            'variant_name' => $modelName !== '' ? $modelName : null,
                            'category_name' => null,
                            'image_url' => $imageUrl,
                            'price' => (int) ($model['price_info'][0]['current_price'] ?? $item['price_info'][0]['current_price'] ?? 0),
                            'weight_grams' => $weightGrams,
                            'stock' => (int) ($model['stock_info_v2']['summary_info']['total_available_stock'] ?? 0),
                            'is_active' => $isActive,
                            'junso_variant_id' => null,
                        ];
                    }

                    continue;
                }
            }

            $products[] = [
                'external_product_id' => $itemId,
                'external_variant_id' => '',
                'external_sku' => (string) ($item['item_sku'] ?? ''),
                'name' => $itemName,
                'product_name' => $itemName,
                'variant_name' => null,
                'category_name' => null,
                'image_url' => $imageUrl,
                'price' => (int) ($item['price_info'][0]['current_price'] ?? 0),
                'weight_grams' => $weightGrams,
                'stock' => (int) ($item['stock_info_v2']['summary_info']['total_available_stock'] ?? 0),
                'is_active' => $isActive,
                'junso_variant_id' => null,
            ];
        }

        return $products;
    }

    public function fetchOrders(Channel $channel, ?Carbon $since = null): array
    {
        if (! $this->isConfigured($channel)) {
            return [];
        }

        // Shopee membatasi 1 panggilan get_order_list maksimal 15 hari.
        // Default ($since = null) menarik 14 hari terakhir (1 jendela cepat);
        // jika $since > 14 hari ke belakang (mis. backfill 90 hari), otomatis dipotong per 14 hari.
        $now = now();
        $start = $since === null
            ? $now->copy()->subDays(14)
            : $since->copy();

        $maxBack = $now->copy()->subDays(180);
        if ($start->lt($maxBack)) {
            $start = $maxBack;
        }

        $sns = [];
        $windowStart = $start->copy();
        $windows = 0;

        while ($windowStart->lt($now) && $windows < 14) {
            $windowEnd = $windowStart->copy()->addDays(14);
            if ($windowEnd->gt($now)) {
                $windowEnd = $now->copy();
            }

            $cursor = '';
            for ($page = 0; $page < self::MAX_PAGES; $page++) {
                $list = $this->callShopApi($channel, 'GET', '/api/v2/order/get_order_list', [
                    'time_range_field' => 'update_time',
                    'time_from' => $windowStart->timestamp,
                    'time_to' => $windowEnd->timestamp,
                    'page_size' => 100,
                    'cursor' => $cursor,
                ]);

                $this->throwIfError($list, 'get_order_list');
                array_push($sns, ...array_column((array) ($list['response']['order_list'] ?? []), 'order_sn'));

                if (empty($list['response']['more'])) {
                    break;
                }
                $cursor = (string) ($list['response']['next_cursor'] ?? '');
                if ($cursor === '') {
                    break;
                }
            }

            $windowStart = $windowEnd->copy()->addSecond();
            $windows++;
        }

        if ($sns === []) {
            return [];
        }

        $orders = [];
        foreach (array_chunk(array_values(array_unique($sns)), 50) as $chunk) {
            $detail = $this->callShopApi($channel, 'GET', '/api/v2/order/get_order_detail', [
                'order_sn_list' => implode(',', $chunk),
                'response_optional_fields' => 'buyer_username,recipient_address,item_list,total_amount,shipping_carrier,package_list,actual_shipping_fee',
            ]);
            $this->throwIfError($detail, 'get_order_detail');

            foreach ((array) ($detail['response']['order_list'] ?? []) as $row) {
                $orders[] = $this->normalizeOrder($row);
            }
        }

        return $orders;
    }

    /**
     * Ambil rincian escrow & potongan resmi Shopee untuk 1 pesanan (v2.payment.get_escrow_detail).
     *
     * @return array{ok: bool, order_sn: string, settled: bool, escrow_amount: int, platform_fee: int, commission_fee: int, service_fee: int, transaction_fee: int, message: string}
     */
    public function fetchEscrowDetail(Channel $channel, string $orderSn): array
    {
        $empty = [
            'ok' => false,
            'order_sn' => $orderSn,
            'settled' => false,
            'escrow_amount' => 0,
            'platform_fee' => 0,
            'commission_fee' => 0,
            'service_fee' => 0,
            'transaction_fee' => 0,
            'message' => '',
        ];

        if (! $this->isConfigured($channel)) {
            $empty['message'] = 'Akun Shopee belum terhubung.';

            return $empty;
        }

        try {
            $res = $this->callShopApi($channel, 'GET', '/api/v2/payment/get_escrow_detail', [
                'order_sn' => $orderSn,
            ]);

            if (! empty($res['error'])) {
                $empty['message'] = (string) ($res['message'] ?? $res['error']);

                return $empty;
            }

            $income = (array) ($res['response']['order_income'] ?? $res['response']['escrow_detail']['order_income'] ?? []);
            if ($income === []) {
                return [
                    ...$empty,
                    'ok' => true,
                    'settled' => false,
                    'message' => 'Data escrow belum tersedia dari Shopee.',
                ];
            }

            return $this->parseEscrowIncome($orderSn, $income);
        } catch (Throwable $e) {
            $empty['message'] = $e->getMessage();

            return $empty;
        }
    }

    /**
     * Ambil rincian escrow resmi secara batch (maks 20 pesanan per panggilan).
     *
     * @param  list<string>  $orderSns
     * @return array{ok: bool, items: array<string, array<string, mixed>>, message: string}
     */
    public function fetchEscrowDetailBatch(Channel $channel, array $orderSns): array
    {
        if (! $this->isConfigured($channel) || $orderSns === []) {
            return ['ok' => false, 'items' => [], 'message' => 'Tidak ada pesanan Shopee untuk ditarik escrow.'];
        }

        $items = [];
        try {
            foreach (array_chunk(array_values(array_unique($orderSns)), 20) as $chunk) {
                $res = $this->callShopApi($channel, 'POST', '/api/v2/payment/get_escrow_detail_batch', [], [
                    'order_sn_list' => $chunk,
                ]);

                if (! empty($res['error'])) {
                    return [
                        'ok' => false,
                        'items' => $items,
                        'message' => (string) ($res['message'] ?? $res['error']),
                    ];
                }

                foreach ((array) ($res['response'] ?? []) as $entry) {
                    $detail = (array) ($entry['escrow_detail'] ?? $entry);
                    $sn = (string) ($detail['order_sn'] ?? '');
                    $income = (array) ($detail['order_income'] ?? []);
                    if ($sn !== '' && $income !== []) {
                        $items[$sn] = $this->parseEscrowIncome($sn, $income);
                    }
                }
            }

            return ['ok' => true, 'items' => $items, 'message' => 'OK'];
        } catch (Throwable $e) {
            return ['ok' => false, 'items' => $items, 'message' => $e->getMessage()];
        }
    }

    /**
     * @param  array<string, mixed>  $income
     * @return array{ok: bool, order_sn: string, settled: bool, escrow_amount: int, platform_fee: int, commission_fee: int, service_fee: int, transaction_fee: int, message: string}
     */
    private function parseEscrowIncome(string $orderSn, array $income): array
    {
        $escrow = (int) round((float) ($income['escrow_amount'] ?? 0));
        $commission = max(0, (int) round(abs((float) ($income['commission_fee'] ?? 0))));
        $service = max(0, (int) round(abs((float) ($income['service_fee'] ?? 0))));
        $transaction = max(0, (int) round(abs((float) ($income['seller_transaction_fee'] ?? $income['credit_card_transaction_fee'] ?? 0))));
        $amsCommission = max(0, (int) round(abs((float) ($income['order_ams_commission_fee'] ?? 0))));
        $totalFee = $commission + $service + $transaction + $amsCommission;

        return [
            'ok' => true,
            'order_sn' => $orderSn,
            'settled' => true,
            'escrow_amount' => $escrow,
            'platform_fee' => $totalFee,
            'commission_fee' => $commission,
            'service_fee' => $service,
            'transaction_fee' => $transaction,
            'message' => 'OK',
        ];
    }

    /**
     * Ambil performa & kesehatan akun toko Shopee resmi (v2.account_health.get_shop_performance).
     *
     * @return array{ok: bool, rating: int|null, overall_label: string|null, metrics: list<array<string, mixed>>, message: string}
     */
    public function fetchShopPerformance(Channel $channel): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'rating' => null, 'overall_label' => null, 'metrics' => [], 'message' => 'Shopee belum terhubung.'];
        }

        try {
            $res = $this->callShopApi($channel, 'GET', '/api/v2/account_health/get_shop_performance');
            if (! empty($res['error'])) {
                return [
                    'ok' => false,
                    'rating' => null,
                    'overall_label' => null,
                    'metrics' => [],
                    'message' => (string) ($res['message'] ?? $res['error']),
                ];
            }

            $resp = (array) ($res['response'] ?? []);
            $rating = isset($resp['overall_performance']['rating']) ? (int) $resp['overall_performance']['rating'] : null;
            $label = match ($rating) {
                4 => 'Sangat Baik',
                3 => 'Baik',
                2 => 'Perlu Perbaikan',
                1 => 'Buruk',
                default => null,
            };

            $metrics = [];
            foreach ((array) ($resp['metric_list'] ?? []) as $m) {
                if (! is_array($m)) {
                    continue;
                }
                $metrics[] = [
                    'id' => (int) ($m['metric_id'] ?? 0),
                    'name' => (string) ($m['metric_name'] ?? ''),
                    'current' => $m['current_period'] ?? null,
                    'target' => $m['target'] ?? null,
                    'unit' => (string) ($m['unit'] ?? ''),
                ];
            }

            return [
                'ok' => true,
                'rating' => $rating,
                'overall_label' => $label,
                'metrics' => $metrics,
                'message' => 'OK',
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'rating' => null, 'overall_label' => null, 'metrics' => [], 'message' => $e->getMessage()];
        }
    }

    /**
     * Performa harian iklan CPC tingkat toko Shopee (v2.ads.get_all_cpc_ads_daily_performance).
     * Tanggal memakai format DD-MM-YYYY, rentang minimal 2 hari dan paling lama 30 hari per panggilan.
     * Nilai uang dikembalikan apa adanya dari Shopee, tanpa konversi.
     *
     * @return array{ok: bool, rows: list<array<string, mixed>>, message: string}
     */
    public function fetchAdsDailyPerformance(Channel $channel, Carbon $start, Carbon $end): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'rows' => [], 'message' => 'Shopee belum terhubung.'];
        }

        try {
            $res = $this->callShopApi($channel, 'GET', '/api/v2/ads/get_all_cpc_ads_daily_performance', [
                'start_date' => $start->format('d-m-Y'),
                'end_date' => $end->format('d-m-Y'),
            ]);
            if (! empty($res['error'])) {
                return ['ok' => false, 'rows' => [], 'message' => (string) ($res['message'] ?? $res['error'])];
            }

            $rows = array_values(array_filter((array) ($res['response'] ?? []), 'is_array'));

            return ['ok' => true, 'rows' => $rows, 'message' => 'OK'];
        } catch (Throwable $e) {
            return ['ok' => false, 'rows' => [], 'message' => $e->getMessage()];
        }
    }

    /**
     * Ambil daftar retur & pengembalian dana Shopee (v2.returns.get_return_list).
     *
     * @return array{ok: bool, returns: list<array<string, mixed>>, message: string}
     */
    public function fetchReturns(Channel $channel, int $days = 30): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'returns' => [], 'message' => 'Shopee belum terhubung.'];
        }

        $now = now();
        $start = $now->copy()->subDays(max(1, min(14, $days)));
        $returns = [];

        try {
            $pageNo = 0;
            do {
                $res = $this->callShopApi($channel, 'GET', '/api/v2/returns/get_return_list', [
                    'page_no' => $pageNo,
                    'page_size' => 50,
                    'create_time_from' => $start->timestamp,
                    'create_time_to' => $now->timestamp,
                ]);

                if (! empty($res['error'])) {
                    return [
                        'ok' => false,
                        'returns' => $returns,
                        'message' => (string) ($res['message'] ?? $res['error']),
                    ];
                }

                foreach ((array) ($res['response']['return'] ?? []) as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $firstItem = is_array($row['item'][0] ?? null) ? $row['item'][0] : [];
                    $returnSn = (string) ($row['return_sn'] ?? '');
                    $orderSn = (string) ($row['order_sn'] ?? '');
                    $returns[] = [
                        'return_sn' => $returnSn,
                        'return_id' => $returnSn,
                        'order_sn' => $orderSn,
                        'order_number' => $orderSn !== '' ? $orderSn : $returnSn,
                        'status' => (string) ($row['status'] ?? ''),
                        'reason' => (string) ($row['reason'] ?? $row['text_reason'] ?? ''),
                        'sku' => (string) ($firstItem['model_sku'] ?? $firstItem['item_sku'] ?? ''),
                        'product_name' => (string) ($firstItem['name'] ?? 'Produk Shopee'),
                        'qty' => max(1, (int) ($firstItem['amount'] ?? 1)),
                        'refund_amount' => (int) round((float) ($row['refund_amount'] ?? 0)),
                        'create_time' => isset($row['create_time']) ? Carbon::createFromTimestamp((int) $row['create_time'])->toIso8601String() : null,
                    ];
                }

                $more = (bool) ($res['response']['more'] ?? false);
                $pageNo++;
            } while ($more && $pageNo < 10);

            return ['ok' => true, 'returns' => $returns, 'message' => 'OK'];
        } catch (Throwable $e) {
            return ['ok' => false, 'returns' => $returns, 'message' => $e->getMessage()];
        }
    }

    public function pushStock(Channel $channel, ChannelListing $listing, int $availableStock): bool
    {
        if (! $this->hasWarehouseCredentials($channel)) {
            return false;
        }

        $productId = trim((string) $listing->external_product_id);
        if ($productId === '' || preg_match('/^(TIKTOK|SHOPEE)-\d+$/i', $productId)) {
            return false;
        }

        $sellerStock = ['stock' => max(0, $availableStock)];
        $locationId = trim((string) $this->settings->get('shopee_warehouse_location_id'));
        if ($locationId !== '') {
            $sellerStock['location_id'] = $locationId;
        }

        [$partnerId, $partnerKey] = $this->warehousePartnerPair();
        $mainPartnerId = trim((string) $this->settings->get('shopee_partner_id'));
        $useOverride = $partnerId !== '' && $partnerId !== $mainPartnerId;
        $res = $this->callShopApi(
            $channel,
            'POST',
            '/api/v2/product/update_stock',
            [],
            [
                'item_id' => (int) $productId,
                'stock_list' => [[
                    'model_id' => $listing->external_variant_id !== '' ? (int) $listing->external_variant_id : 0,
                    'seller_stock' => [$sellerStock],
                ]],
            ],
            $useOverride ? $partnerId : null,
            $useOverride ? $partnerKey : null,
        );

        return empty($res['error']);
    }

    /**
     * Perbarui harga jual reguler di Shopee (`POST /api/v2/product/update_price`).
     *
     * @return array{ok: bool, message: string}
     */
    public function pushPrice(Channel $channel, ChannelListing $listing, int $price): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'message' => 'Koneksi API Shopee belum aktif.'];
        }

        $productId = trim((string) $listing->external_product_id);
        if ($productId === '' || preg_match('/^(TIKTOK|SHOPEE)-\d+$/i', $productId)) {
            return ['ok' => false, 'message' => 'Listing belum memiliki item_id resmi Shopee.'];
        }

        try {
            $res = $this->callShopApi(
                $channel,
                'POST',
                '/api/v2/product/update_price',
                [],
                [
                    'item_id' => (int) $productId,
                    'price_list' => [[
                        'model_id' => $listing->external_variant_id !== '' ? (int) $listing->external_variant_id : 0,
                        'original_price' => (float) max(100, $price),
                    ]],
                ],
            );

            if (empty($res['error'])) {
                return ['ok' => true, 'message' => 'Harga berhasil diperbarui di Shopee.'];
            }

            return ['ok' => false, 'message' => 'Shopee menolak update harga: '.(string) ($res['message'] ?? $res['error'])];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Gagal kirim harga ke Shopee: '.$e->getMessage()];
        }
    }

    /**
     * Buat campaign diskon Shopee (`v2.discount.add_discount` + `v2.discount.add_discount_item`).
     *
     * @param  list<array{external_product_id: string, external_variant_id: string, promo_price: int, quantity_limit: int, purchase_limit: int}>  $items
     * @return array{ok: bool, external_id: string|null, message: string}
     */
    public function createDiscountPromotion(
        Channel $channel,
        string $title,
        Carbon $startsAt,
        Carbon $endsAt,
        array $items,
    ): array {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'external_id' => null, 'message' => 'Koneksi API Shopee belum aktif.'];
        }

        try {
            $addRes = $this->callShopApi(
                $channel,
                'POST',
                '/api/v2/discount/add_discount',
                [],
                [
                    'discount_name' => mb_substr(trim($title), 0, 100),
                    'start_time' => max(time() + 3600, $startsAt->timestamp),
                    'end_time' => max(time() + 7200, $endsAt->timestamp),
                ],
            );

            $discountId = (string) ($addRes['response']['discount_id'] ?? '');
            if (! empty($addRes['error']) || $discountId === '') {
                return [
                    'ok' => false,
                    'external_id' => null,
                    'message' => 'Shopee menolak buat diskon: '.(string) ($addRes['message'] ?? $addRes['error'] ?? 'Unknown'),
                ];
            }

            $byItem = [];
            foreach ($items as $item) {
                $pid = trim((string) ($item['external_product_id'] ?? ''));
                if ($pid === '' || ! ctype_digit($pid)) {
                    continue;
                }
                $byItem[$pid][] = $item;
            }

            if ($byItem !== []) {
                $itemList = [];
                foreach ($byItem as $pid => $rows) {
                    $hasModels = count($rows) > 1 || ((string) ($rows[0]['external_variant_id'] ?? '') !== '' && (string) $rows[0]['external_variant_id'] !== '0');
                    if ($hasModels) {
                        $modelList = [];
                        foreach ($rows as $r) {
                            $mRow = [
                                'model_id' => (int) ($r['external_variant_id'] ?? 0),
                                'model_promotion_price' => (float) max(100, (int) $r['promo_price']),
                            ];
                            if ((int) ($r['quantity_limit'] ?? 0) > 0) {
                                $mRow['model_promotion_stock'] = (int) $r['quantity_limit'];
                            }
                            $modelList[] = $mRow;
                        }
                        $itemList[] = [
                            'item_id' => (int) $pid,
                            'purchase_limit' => max(0, (int) ($rows[0]['purchase_limit'] ?? 0)),
                            'model_list' => $modelList,
                        ];
                    } else {
                        $r = $rows[0];
                        $entry = [
                            'item_id' => (int) $pid,
                            'purchase_limit' => max(0, (int) ($r['purchase_limit'] ?? 0)),
                            'item_promotion_price' => (float) max(100, (int) $r['promo_price']),
                        ];
                        if ((int) ($r['quantity_limit'] ?? 0) > 0) {
                            $entry['item_promotion_stock'] = (int) $r['quantity_limit'];
                        }
                        $itemList[] = $entry;
                    }
                }

                $itemRes = $this->callShopApi(
                    $channel,
                    'POST',
                    '/api/v2/discount/add_discount_item',
                    [],
                    [
                        'discount_id' => (int) $discountId,
                        'item_list' => $itemList,
                    ],
                );
                if (! empty($itemRes['error'])) {
                    return [
                        'ok' => false,
                        'external_id' => $discountId,
                        'message' => 'Diskon Shopee dibuat (ID '.$discountId.'), tetapi gagal menautkan produk: '.(string) ($itemRes['message'] ?? $itemRes['error']),
                    ];
                }
            }

            return [
                'ok' => true,
                'external_id' => $discountId,
                'message' => 'Promo diskon aktif di Shopee (Discount ID: '.$discountId.').',
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'external_id' => null, 'message' => 'Gagal kirim promo ke Shopee: '.$e->getMessage()];
        }
    }

    /**
     * Akhiri campaign diskon Shopee (`POST /api/v2/discount/end_discount`).
     *
     * @return array{ok: bool, message: string}
     */
    public function endDiscountPromotion(Channel $channel, string $discountId): array
    {
        if (! $this->isConfigured($channel) || ! ctype_digit(trim($discountId))) {
            return ['ok' => false, 'message' => 'Koneksi API Shopee belum aktif atau Discount ID tidak valid.'];
        }

        try {
            $res = $this->callShopApi(
                $channel,
                'POST',
                '/api/v2/discount/end_discount',
                [],
                ['discount_id' => (int) trim($discountId)],
            );
            if (empty($res['error'])) {
                return ['ok' => true, 'message' => 'Promo diskon berhasil diakhiri di Shopee.'];
            }

            return ['ok' => false, 'message' => 'Shopee gagal mengakhiri diskon: '.(string) ($res['message'] ?? $res['error'])];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Gagal mengakhiri diskon Shopee: '.$e->getMessage()];
        }
    }

    /**
     * Tarik daftar gudang & location_id dari Shopee Open Platform (`GET /api/v2/shop/get_warehouse_detail`).
     *
     * @return array{ok: bool, message: string, warehouses: list<array{location_id: string, warehouse_id: string, warehouse_name: string, address: string}>}
     */
    public function fetchWarehouses(Channel $channel): array
    {
        if (! $this->hasWarehouseCredentials($channel)) {
            return [
                'ok' => false,
                'message' => 'Partner ID/Key atau koneksi toko Shopee belum aktif. Simpan API Key lalu sambungkan akun Shopee di Kanal & Toko.',
                'warehouses' => [],
            ];
        }

        try {
            [$partnerId, $partnerKey] = $this->warehousePartnerPair();
            $res = $this->callShopApi($channel, 'GET', '/api/v2/shop/get_warehouse_detail', [], null, $partnerId, $partnerKey);

            if (! empty($res['error'])) {
                return [
                    'ok' => false,
                    'message' => 'Shopee menolak ambil gudang: '.(string) ($res['message'] ?? $res['error']),
                    'warehouses' => [],
                ];
            }

            $rows = $res['response'] ?? [];
            $items = is_array($rows) && array_is_list($rows) ? $rows : (is_array($rows) ? [$rows] : []);
            $warehouses = [];

            foreach ($items as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $locId = trim((string) ($row['location_id'] ?? ''));
                $whId = (string) ($row['warehouse_id'] ?? '');
                if ($locId === '' && $whId === '') {
                    continue;
                }
                $warehouses[] = [
                    'location_id' => $locId,
                    'warehouse_id' => $whId,
                    'warehouse_name' => trim((string) ($row['warehouse_name'] ?? 'Gudang Shopee')) ?: 'Gudang Shopee',
                    'address' => trim((string) ($row['address'] ?? '')),
                ];
            }

            return [
                'ok' => true,
                'message' => count($warehouses) > 0
                    ? 'Berhasil menarik '.count($warehouses).' lokasi gudang dari Shopee.'
                    : 'Terhubung ke Shopee (single warehouse / belum ada lokasi tambahan).',
                'warehouses' => $warehouses,
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'message' => 'Gagal menghubungi API Gudang Shopee: '.$e->getMessage(),
                'warehouses' => [],
            ];
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function warehousePartnerPair(): array
    {
        $whId = trim((string) $this->settings->get('shopee_warehouse_partner_id'));
        $whKey = trim((string) $this->settings->get('shopee_warehouse_partner_key'));

        return [
            $whId !== '' ? $whId : trim((string) $this->settings->get('shopee_partner_id')),
            $whKey !== '' ? $whKey : trim((string) $this->settings->get('shopee_partner_key')),
        ];
    }

    private function hasWarehouseCredentials(Channel $channel): bool
    {
        [$partnerId, $partnerKey] = $this->warehousePartnerPair();

        return $partnerId !== '' && $partnerKey !== '' && (string) $channel->access_token !== '' && (string) $channel->external_shop_id !== '';
    }

    public function shipOrder(Channel $channel, OmnichannelOrder $order, array $options = []): array
    {
        if (! $this->isConfigured($channel)) {
            return [
                'ok' => false,
                'airwaybill' => null,
                'message' => 'Akun Shopee belum terhubung ke API resmi.',
            ];
        }

        $res = $this->callShopApi($channel, 'POST', '/api/v2/logistics/ship_order', [], [
            'order_sn' => $order->external_order_id,
            // Shopee mewajibkan object JSON ({}), bukan array kosong ([]).
            'dropoff' => (object) ($options['dropoff'] ?? []),
        ]);

        if (! empty($res['error'])) {
            return ['ok' => false, 'airwaybill' => null, 'message' => (string) ($res['message'] ?? $res['error'])];
        }

        $track = $this->callShopApi($channel, 'GET', '/api/v2/logistics/get_tracking_number', [
            'order_sn' => $order->external_order_id,
        ]);

        $awb = $track['response']['tracking_number'] ?? null;

        return [
            'ok' => true,
            'airwaybill' => is_string($awb) && $awb !== '' ? $awb : null,
            'message' => 'Resi Shopee diterbitkan.',
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function normalizeOrder(array $row): array
    {
        $raw = (string) ($row['order_status'] ?? 'UNPAID');
        $unified = match ($raw) {
            'UNPAID' => UnifiedOrderStatus::Unpaid,
            'READY_TO_SHIP' => UnifiedOrderStatus::ReadyToShip,
            'PROCESSED' => UnifiedOrderStatus::Processing,
            'SHIPPED' => UnifiedOrderStatus::Shipped,
            'COMPLETED' => UnifiedOrderStatus::Completed,
            'CANCELLED', 'IN_CANCEL' => UnifiedOrderStatus::Cancelled,
            default => UnifiedOrderStatus::Processing,
        };

        $items = [];
        $subtotal = 0;
        foreach ((array) ($row['item_list'] ?? []) as $item) {
            $qty = (int) ($item['model_quantity_purchased'] ?? 1);
            $price = (int) round((float) ($item['model_discounted_price'] ?? 0));
            $line = $qty * $price;
            $subtotal += $line;

            $items[] = [
                'sku' => (string) ($item['model_sku'] ?: $item['item_sku'] ?: ''),
                'product_name' => (string) ($item['item_name'] ?? ''),
                'variant_name' => $item['model_name'] ?? null,
                'qty' => $qty,
                'unit_price' => $price,
                'line_total' => $line,
            ];
        }

        $total = (int) round((float) ($row['total_amount'] ?? $subtotal));
        $cancelled = $unified === UnifiedOrderStatus::Cancelled;
        // Potongan Shopee tidak ditebak: angka resmi baru ada dari escrow detail.

        return [
            'external_order_id' => (string) $row['order_sn'],
            'order_number' => (string) $row['order_sn'],
            'status_unified' => $unified,
            'status_raw' => $raw,
            'subtotal' => $subtotal,
            'discount_amount' => max(0, $subtotal - $total),
            'platform_fee' => 0,
            'shipping_cost' => (int) round((float) ($row['actual_shipping_fee'] ?? 0)),
            'gross_amount' => $total,
            'net_payout' => $cancelled ? 0 : $total,
            'fee_source' => $cancelled ? 'none' : 'pending',
            'shipping_provider' => 'shopee',
            'shipping_service' => $row['shipping_carrier'] ?? null,
            'airwaybill_number' => $row['package_list'][0]['tracking_number'] ?? null,
            'buyer_name' => (string) ($row['recipient_address']['name'] ?? $row['buyer_username'] ?? 'Pembeli Shopee'),
            'buyer_phone' => $row['recipient_address']['phone'] ?? null,
            'shipping_city' => $row['recipient_address']['city'] ?? null,
            'ordered_at' => isset($row['create_time']) ? Carbon::createFromTimestamp((int) $row['create_time'])->toIso8601String() : now()->toIso8601String(),
            'items' => $items,
            'raw_payload' => $row,
        ];
    }

    public function verifyWebhookSignature(string $url, string $rawBody, string $signatureHeader): bool
    {
        $partnerKey = (string) $this->settings->get('shopee_partner_key');
        if ($partnerKey === '') {
            return false;
        }

        $expected = hash_hmac('sha256', $url.'|'.$rawBody, $partnerKey);

        return hash_equals($expected, $signatureHeader);
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>
     */
    private function callShopApi(Channel $channel, string $method, string $path, array $query = [], ?array $body = null, ?string $partnerIdOverride = null, ?string $partnerKeyOverride = null): array
    {
        $this->ensureFreshToken($channel);

        $partnerId = trim((string) ($partnerIdOverride ?? $this->settings->get('shopee_partner_id')));
        $partnerKey = trim((string) ($partnerKeyOverride ?? $this->settings->get('shopee_partner_key')));
        $shopId = (string) $channel->external_shop_id;
        $methodUpper = strtoupper($method);
        $tokenRefreshed = false;

        while (true) {
            $accessToken = (string) $channel->access_token;
            $timestamp = time();
            $sign = hash_hmac('sha256', $partnerId.$path.$timestamp.$accessToken.$shopId, $partnerKey);

            $params = array_merge($query, [
                'partner_id' => (int) $partnerId,
                'timestamp' => $timestamp,
                'access_token' => $accessToken,
                'shop_id' => (int) $shopId,
                'sign' => $sign,
            ]);

            $url = $this->baseUrl().$path.'?'.http_build_query($params);

            $req = Http::connectTimeout(10)->timeout(20);
            if ($methodUpper !== 'POST') {
                $req = $req->retry(2, 1000, fn (Throwable $e): bool => PlatformCallGuard::shouldRetry($e), throw: false);
            }

            $response = $methodUpper === 'POST'
                ? $req->post($url, $body ?? [])
                : $req->get($url);

            $json = (array) ($response->json() ?? []);
            $errCode = strtolower((string) ($json['error'] ?? ''));
            $errMsg = strtolower((string) ($json['message'] ?? ''));
            $isAuthExpired = $errCode === 'error_auth'
                || str_contains($errCode, 'invalid_access_token')
                || str_contains($errMsg, 'invalid access_token')
                || str_contains($errMsg, 'access_token expired');

            if ($isAuthExpired && ! $tokenRefreshed && $partnerIdOverride === null && (string) $channel->refresh_token !== '') {
                $tokenRefreshed = true;
                $refreshed = $this->refreshAccessToken($channel, force: true);
                if ($refreshed['ok'] ?? false) {
                    $channel->refresh();

                    continue;
                }
            }

            return $json;
        }
    }

    /**
     * Error Shopee tidak boleh dianggap "0 data": lempar agar tercatat gagal di Sync Log.
     *
     * @param  array<string, mixed>  $res
     */
    private function throwIfError(array $res, string $endpoint): void
    {
        if (! empty($res['error'])) {
            throw new \RuntimeException("Shopee {$endpoint}: ".(string) ($res['message'] ?? $res['error']));
        }
    }

    /**
     * Daftar percakapan CS pembeli Shopee (`GET /api/v2/sellerchat/get_conversation_list`).
     *
     * @return array{ok: bool, message: string, conversations: list<array<string, mixed>>}
     */
    public function fetchBuyerConversations(Channel $channel, int $pageSize = 25): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'message' => 'Akun Shopee belum aktif.', 'conversations' => []];
        }

        try {
            $res = $this->callShopApi($channel, 'GET', '/api/v2/sellerchat/get_conversation_list', [
                'direction' => 'latest',
                'type' => 'all',
                'page_size' => max(1, min(25, $pageSize)),
            ]);
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'conversations' => []];
        }

        if (! empty($res['error'])) {
            return ['ok' => false, 'message' => (string) ($res['message'] ?? $res['error']), 'conversations' => []];
        }

        $items = [];
        foreach ((array) ($res['response']['conversations'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $id = trim((string) ($row['conversation_id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $ts = $row['last_message_timestamp'] ?? null;
            $lastMsgIso = is_numeric($ts) && (int) $ts > 0 ? Carbon::createFromTimestamp((int) ((int) $ts > 2000000000 ? round((int) $ts / 1000) : $ts))->toIso8601String() : null;
            $toId = (string) ($row['to_id'] ?? '');
            $items[] = [
                'conversation_id' => $id,
                'to_id' => $toId,
                'buyer_id' => $toId,
                'buyer_name' => trim((string) ($row['to_name'] ?? 'Pembeli Shopee')),
                'buyer_avatar' => (string) ($row['to_avatar'] ?? '') ?: null,
                'unread_count' => max(0, (int) ($row['unread_count'] ?? 0)),
                'last_message' => trim((string) ($row['latest_message_content']['text'] ?? $row['snippet'] ?? '')),
                'last_message_at' => $lastMsgIso,
                'updated_at' => $lastMsgIso,
            ];
        }

        return ['ok' => true, 'message' => 'OK', 'conversations' => $items];
    }

    /**
     * Daftar pesan percakapan pembeli Shopee (`GET /api/v2/sellerchat/get_message`).
     *
     * @return array{ok: bool, message: string, messages: list<array<string, mixed>>}
     */
    public function fetchBuyerMessages(Channel $channel, string $conversationId, int $pageSize = 25): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'message' => 'Akun Shopee belum aktif.', 'messages' => []];
        }

        try {
            $res = $this->callShopApi($channel, 'GET', '/api/v2/sellerchat/get_message', [
                'conversation_id' => trim($conversationId),
                'page_size' => max(1, min(25, $pageSize)),
            ]);
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'messages' => []];
        }

        if (! empty($res['error'])) {
            return ['ok' => false, 'message' => (string) ($res['message'] ?? $res['error']), 'messages' => []];
        }

        $shopId = (string) $channel->external_shop_id;
        $messages = [];
        foreach ((array) ($res['response']['messages'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $fromShop = (string) ($row['from_shop_id'] ?? '') === $shopId || (string) ($row['source_content']['from_role'] ?? '') === 'seller';
            $ts = $row['created_timestamp'] ?? null;
            $messages[] = [
                'message_id' => (string) ($row['message_id'] ?? uniqid('shcs_', true)),
                'sender_role' => $fromShop ? 'SELLER' : 'BUYER',
                'sender_name' => $fromShop ? ($channel->shop_name ?: 'JUNSO Shopee') : 'Pembeli Shopee',
                'content' => trim((string) ($row['content']['text'] ?? $row['message_type'] ?? '')),
                'sent_at' => is_numeric($ts) && (int) $ts > 0 ? Carbon::createFromTimestamp((int) $ts)->toIso8601String() : null,
            ];
        }
        usort($messages, static fn (array $a, array $b): int => strcmp((string) ($a['sent_at'] ?? ''), (string) ($b['sent_at'] ?? '')));

        return ['ok' => true, 'message' => 'OK', 'messages' => $messages];
    }

    /**
     * Kirim pesan CS ke pembeli Shopee (`POST /api/v2/sellerchat/send_message`).
     *
     * @return array{ok: bool, message_id: string|null, message: string}
     */
    public function sendBuyerMessage(Channel $channel, string $toId, string $content): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'message_id' => null, 'message' => 'Akun Shopee belum aktif.'];
        }

        try {
            $res = $this->callShopApi($channel, 'POST', '/api/v2/sellerchat/send_message', [], [
                'to_id' => is_numeric($toId) ? (int) $toId : $toId,
                'message_type' => 'text',
                'content' => ['text' => trim($content)],
            ]);
        } catch (Throwable $e) {
            return ['ok' => false, 'message_id' => null, 'message' => $e->getMessage()];
        }

        if (empty($res['error'])) {
            return [
                'ok' => true,
                'message_id' => (string) ($res['response']['message_id'] ?? ''),
                'message' => 'Balasan berhasil dikirim ke pembeli Shopee.',
            ];
        }

        return ['ok' => false, 'message_id' => null, 'message' => (string) ($res['message'] ?? $res['error'])];
    }

    /**
     * Detail produk Shopee (`GET /api/v2/product/get_item_base_info`).
     *
     * @return array{ok: bool, message: string, product: array<string, mixed>|null}
     */
    public function fetchProductDetail(Channel $channel, string $itemId): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'message' => 'Akun Shopee belum aktif.', 'product' => null];
        }

        try {
            $res = $this->callShopApi($channel, 'GET', '/api/v2/product/get_item_base_info', [
                'item_id_list' => trim($itemId),
            ]);
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'product' => null];
        }

        if (! empty($res['error'])) {
            return ['ok' => false, 'message' => (string) ($res['message'] ?? $res['error']), 'product' => null];
        }

        $row = $res['response']['item_list'][0] ?? null;
        if (! is_array($row)) {
            return ['ok' => false, 'message' => 'Produk Shopee tidak ditemukan.', 'product' => null];
        }

        return [
            'ok' => true,
            'message' => 'OK',
            'product' => [
                'item_id' => (string) ($row['item_id'] ?? $itemId),
                'item_name' => (string) ($row['item_name'] ?? ''),
                'description' => (string) ($row['description'] ?? ''),
                'item_sku' => (string) ($row['item_sku'] ?? ''),
                'item_status' => (string) ($row['item_status'] ?? 'NORMAL'),
                'image_url' => (string) ($row['image']['image_url_list'][0] ?? '') ?: null,
            ],
        ];
    }

    /**
     * Perbarui judul dan deskripsi produk Shopee (`POST /api/v2/product/update_item`).
     *
     * @return array{ok: bool, message: string}
     */
    public function updateProductInfo(Channel $channel, string $itemId, string $itemName, string $description): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'message' => 'Akun Shopee belum aktif.'];
        }

        try {
            $res = $this->callShopApi($channel, 'POST', '/api/v2/product/update_item', [], [
                'item_id' => is_numeric($itemId) ? (int) $itemId : $itemId,
                'item_name' => trim($itemName),
                'description' => trim($description),
            ]);
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }

        if (empty($res['error'])) {
            return ['ok' => true, 'message' => 'Judul dan deskripsi produk Shopee berhasil diperbarui.'];
        }

        return ['ok' => false, 'message' => (string) ($res['message'] ?? $res['error'])];
    }

    /**
     * Daftar kampanye Shopee Affiliate Marketing Solution (AMS).
     *
     * @return array{ok: bool, message: string, campaigns: list<array<string, mixed>>}
     */
    public function fetchAffiliateCampaigns(Channel $channel): array
    {
        if (! $this->isConfigured($channel)) {
            return ['ok' => false, 'message' => 'Akun Shopee belum aktif.', 'campaigns' => []];
        }

        try {
            $res = $this->callShopApi($channel, 'GET', '/api/v2/ams/get_open_campaign_added_product', [
                'page_size' => 50,
            ]);
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'campaigns' => []];
        }

        if (! empty($res['error'])) {
            return ['ok' => false, 'message' => (string) ($res['message'] ?? $res['error']), 'campaigns' => []];
        }

        $campaigns = [];
        foreach ((array) ($res['response']['list'] ?? $res['response']['campaigns'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $rate = round((float) ($row['commission_rate'] ?? 0), 2);
            $campaigns[] = [
                'campaign_id' => (string) ($row['campaign_id'] ?? $row['item_id'] ?? ''),
                'item_id' => (string) ($row['item_id'] ?? ''),
                'title' => (string) ($row['item_name'] ?? $row['campaign_name'] ?? 'Produk Shopee AMS'),
                'commission_percent' => $rate,
                'commission_rate' => $rate,
                'orders' => max(0, (int) ($row['order_count'] ?? $row['orders'] ?? 0)),
                'status' => strtoupper((string) ($row['status'] ?? 'ACTIVE')),
            ];
        }

        return ['ok' => true, 'message' => count($campaigns).' kampanye Shopee AMS ditemukan.', 'campaigns' => $campaigns];
    }

    private function baseUrl(): string
    {
        return (string) config('services.shopee.production_url');
    }
}
