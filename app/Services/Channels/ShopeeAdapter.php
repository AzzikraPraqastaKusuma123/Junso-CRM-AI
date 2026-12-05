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
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Adapter Shopee Open Platform API v2 (OAuth, HMAC-SHA256, Sync Stok/Order, Resi).
 * Berjalan dalam mode Sandbox Simulasi secara otomatis bila Partner ID/Key belum diisi.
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

            $channel->update([
                'external_shop_id' => $shopId,
                'access_token' => (string) $res['access_token'],
                'refresh_token' => (string) ($res['refresh_token'] ?? ''),
                'token_expires_at' => isset($res['expire_in']) ? now()->addSeconds((int) $res['expire_in']) : null,
                'mode' => 'live',
                'is_active' => true,
            ]);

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
    public function refreshAccessToken(Channel $channel): array
    {
        $partnerId = (string) $this->settings->get('shopee_partner_id');
        $partnerKey = (string) $this->settings->get('shopee_partner_key');
        $refreshToken = (string) $channel->refresh_token;
        $shopId = (string) $channel->external_shop_id;

        if ($partnerId === '' || $partnerKey === '' || $refreshToken === '' || $shopId === '') {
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

            $channel->update([
                'access_token' => (string) $res['access_token'],
                'refresh_token' => (string) ($res['refresh_token'] ?? $refreshToken),
                'token_expires_at' => now()->addSeconds((int) ($res['expire_in'] ?? 14400)),
            ]);

            return ['ok' => true, 'message' => 'Access token Shopee berhasil diperbarui.'];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Gagal memperbarui token Shopee: '.$e->getMessage()];
        }
    }

    /**
     * Refresh otomatis bila token akan kedaluwarsa dalam 10 menit.
     */
    public function ensureFreshToken(Channel $channel): void
    {
        if ((string) $channel->refresh_token === '' || $channel->token_expires_at === null) {
            return;
        }

        if ($channel->token_expires_at->gt(now()->addMinutes(10))) {
            return;
        }

        $this->refreshAccessToken($channel);
    }

    public function testConnection(Channel $channel): array
    {
        if (! $this->isConfigured($channel)) {
            return [
                'ok' => true,
                'mode' => 'sandbox',
                'message' => 'Shopee berjalan dalam mode Sandbox/Simulasi (isi Partner ID, Partner Key & OAuth Token di Pengaturan untuk Live API).',
            ];
        }

        try {
            $res = $this->callShopApi($channel, 'GET', '/api/v2/shop/get_shop_info');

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

        // Shopee membatasi rentang waktu get_order_list maksimal 15 hari.
        $earliest = now()->subDays(15)->addMinute();
        $from = $since === null || $since->lt($earliest) ? ($since === null ? now()->subDays(7) : $earliest) : $since;

        $sns = [];
        $cursor = '';
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $list = $this->callShopApi($channel, 'GET', '/api/v2/order/get_order_list', [
                'time_range_field' => 'update_time',
                'time_from' => $from->timestamp,
                'time_to' => time(),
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

    public function pushStock(Channel $channel, ChannelListing $listing, int $availableStock): bool
    {
        if (! $this->isConfigured($channel)) {
            // Mode sandbox: tetap catat sebagai sukses tersinkronisasi untuk uji alur.
            return true;
        }

        $res = $this->callShopApi($channel, 'POST', '/api/v2/product/update_stock', [], [
            'item_id' => (int) $listing->external_product_id,
            'stock_list' => [[
                'model_id' => $listing->external_variant_id !== '' ? (int) $listing->external_variant_id : 0,
                'seller_stock' => [['stock' => max(0, $availableStock)]],
            ]],
        ]);

        return empty($res['error']);
    }

    public function shipOrder(Channel $channel, OmnichannelOrder $order, array $options = []): array
    {
        if (! $this->isConfigured($channel)) {
            $awb = 'SHP-JNS-'.strtoupper(substr(md5($order->order_number.time()), 0, 10));

            return [
                'ok' => true,
                'airwaybill' => $awb,
                'message' => 'Pengiriman Shopee (Sandbox) berhasil diproses. Resi: '.$awb,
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
        $fee = (int) round($total * 0.065); // estimasi admin fee Shopee jika escrow belum terbit

        return [
            'external_order_id' => (string) $row['order_sn'],
            'order_number' => (string) $row['order_sn'],
            'status_unified' => $unified,
            'status_raw' => $raw,
            'subtotal' => $subtotal,
            'discount_amount' => max(0, $subtotal - $total),
            'platform_fee' => $fee,
            'shipping_cost' => (int) round((float) ($row['actual_shipping_fee'] ?? 0)),
            'gross_amount' => $total,
            'net_payout' => max(0, $total - $fee),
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
    private function callShopApi(Channel $channel, string $method, string $path, array $query = [], ?array $body = null): array
    {
        $this->ensureFreshToken($channel);

        $partnerId = (string) $this->settings->get('shopee_partner_id');
        $partnerKey = (string) $this->settings->get('shopee_partner_key');
        $accessToken = (string) $channel->access_token;
        $shopId = (string) $channel->external_shop_id;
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

        $response = strtoupper($method) === 'POST'
            ? Http::timeout(15)->post($url, $body ?? [])
            : Http::timeout(15)->get($url);

        return (array) ($response->json() ?? []);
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

    private function baseUrl(): string
    {
        return $this->settings->get('shopee_env') === 'production'
            ? (string) config('services.shopee.production_url')
            : (string) config('services.shopee.sandbox_url');
    }
}
