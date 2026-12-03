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
 * Adapter TikTok Shop Partner API v2 (OAuth, HMAC-SHA256 Signer, Stok, Order, Resi).
 * Berjalan dalam mode Sandbox Simulasi otomatis jika App Key/Secret belum terisi.
 */
class TikTokShopAdapter implements MarketplaceChannelInterface
{
    public function __construct(private readonly CrmSettingsService $settings) {}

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

    public function authorizationUrl(string $state = 'junso_crm'): ?string
    {
        $appKey = (string) $this->settings->get('tiktok_app_key');
        if ($appKey === '') {
            return null;
        }

        $authHost = $this->settings->get('tiktok_env') === 'production'
            ? 'https://services.tiktokshop.com/open/authorize'
            : 'https://auth-sandbox.tiktok-shops.com/oauth/authorize';

        return $authHost.'?'.http_build_query([
            'app_key' => $appKey,
            'state' => $state,
        ]);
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

        $tokenUrl = $this->settings->get('tiktok_env') === 'production'
            ? 'https://auth.tiktok-shops.com/api/v2/token/get'
            : 'https://auth-sandbox.tiktok-shops.com/api/v2/token/get';

        try {
            $res = Http::timeout(15)->get($tokenUrl, [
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

            $shopsRes = $this->callApi($channel, 'GET', '/authorization/202309/shops');
            $firstShop = $shopsRes['data']['shops'][0] ?? null;
            if (is_array($firstShop)) {
                $channel->external_shop_id = (string) ($firstShop['id'] ?? $channel->external_shop_id);
                $channel->shop_name = (string) ($firstShop['name'] ?? $channel->shop_name);
                $creds = is_array($channel->credentials) ? $channel->credentials : [];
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
                'ok' => true,
                'mode' => 'sandbox',
                'message' => 'TikTok Shop berjalan dalam mode Sandbox/Simulasi (isi App Key, App Secret & OAuth Token di Pengaturan untuk Live API).',
            ];
        }

        try {
            $res = $this->callApi($channel, 'GET', '/authorization/202309/shops');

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

        $res = $this->callApi($channel, 'POST', '/product/202309/products/search', ['page_size' => 50], ['status' => 'ACTIVATE']);
        $items = [];

        foreach ((array) ($res['data']['products'] ?? []) as $product) {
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
                    'weight_grams' => 200,
                    'stock' => (int) $stock,
                    'is_active' => ($product['status'] ?? '') === 'ACTIVATE',
                    'junso_variant_id' => null,
                ];
            }
        }

        return $items;
    }

    public function fetchOrders(Channel $channel, ?Carbon $since = null): array
    {
        if (! $this->isConfigured($channel)) {
            return [];
        }

        $res = $this->callApi($channel, 'POST', '/order/202309/orders/search', ['page_size' => 50], [
            'update_time_ge' => ($since ?? now()->subDays(7))->timestamp,
            'update_time_lt' => time(),
        ]);

        return array_map(
            fn (array $row): array => $this->normalizeOrder($row),
            (array) ($res['data']['orders'] ?? [])
        );
    }

    public function pushStock(Channel $channel, ChannelListing $listing, int $availableStock): bool
    {
        if (! $this->isConfigured($channel)) {
            return true;
        }

        $res = $this->callApi($channel, 'POST', '/product/202309/products/'.urlencode($listing->external_product_id).'/inventory/update', [], [
            'skus' => [[
                'id' => $listing->external_variant_id,
                'inventory' => [['quantity' => max(0, $availableStock)]],
            ]],
        ]);

        return ((int) ($res['code'] ?? -1)) === 0;
    }

    public function shipOrder(Channel $channel, OmnichannelOrder $order, array $options = []): array
    {
        if (! $this->isConfigured($channel)) {
            $awb = 'TTS-JNS-'.strtoupper(substr(md5($order->order_number.time()), 0, 10));

            return [
                'ok' => true,
                'airwaybill' => $awb,
                'message' => 'Pengiriman TikTok Shop (Sandbox) berhasil diatur. Resi: '.$awb,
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
        $raw = (string) ($row['status'] ?? 'UNPAID');
        $unified = match ($raw) {
            'UNPAID', 'ON_HOLD' => UnifiedOrderStatus::Unpaid,
            'AWAITING_SHIPMENT' => UnifiedOrderStatus::ReadyToShip,
            'AWAITING_COLLECTION' => UnifiedOrderStatus::Processing,
            'IN_TRANSIT' => UnifiedOrderStatus::Shipped,
            'DELIVERED', 'COMPLETED' => UnifiedOrderStatus::Completed,
            'CANCELLED' => UnifiedOrderStatus::Cancelled,
            default => UnifiedOrderStatus::Processing,
        };

        $itemBuckets = [];
        $subtotal = 0;
        foreach ((array) ($row['line_items'] ?? []) as $item) {
            $price = (int) round((float) ($item['sale_price'] ?? 0));
            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $sku = (string) ($item['seller_sku'] ?? '');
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

        $total = (int) round((float) ($row['payment']['total_amount'] ?? $subtotal));
        $fee = (int) round($total * 0.08); // estimasi admin + affiliate TikTok Shop

        return [
            'external_order_id' => (string) $row['id'],
            'order_number' => (string) $row['id'],
            'status_unified' => $unified,
            'status_raw' => $raw,
            'subtotal' => $subtotal,
            'discount_amount' => max(0, $subtotal - $total),
            'platform_fee' => $fee,
            'shipping_cost' => (int) round((float) ($row['payment']['shipping_fee'] ?? 0)),
            'gross_amount' => $total,
            'net_payout' => max(0, $total - $fee),
            'shipping_provider' => 'tiktok',
            'shipping_service' => $row['shipping_provider'] ?? null,
            'airwaybill_number' => $row['tracking_number'] ?? null,
            'buyer_name' => (string) ($row['recipient_address']['name'] ?? 'Pembeli TikTok Shop'),
            'buyer_phone' => $row['recipient_address']['phone_number'] ?? null,
            'shipping_city' => $row['recipient_address']['district_info'][1]['address_name'] ?? null,
            'ordered_at' => isset($row['create_time']) ? Carbon::createFromTimestamp((int) $row['create_time'])->toIso8601String() : now()->toIso8601String(),
            'items' => $items,
            'raw_payload' => $row,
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
    private function callApi(Channel $channel, string $method, string $path, array $query = [], ?array $body = null): array
    {
        $appKey = (string) $this->settings->get('tiktok_app_key');
        $secret = (string) $this->settings->get('tiktok_app_secret');
        $shopCipher = (string) ($channel->credentials['shop_cipher'] ?? '');
        $timestamp = time();

        $params = array_merge($query, [
            'app_key' => $appKey,
            'timestamp' => $timestamp,
        ]);

        if ($shopCipher !== '') {
            $params['shop_cipher'] = $shopCipher;
        }

        ksort($params);
        $canonical = '';
        foreach ($params as $k => $v) {
            $canonical .= $k.$v;
        }

        $rawBody = $body !== null ? (json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '') : '';
        $signString = $secret.$path.$canonical.$rawBody.$secret;
        $params['sign'] = hash_hmac('sha256', $signString, $secret);

        $url = $this->baseUrl().$path.'?'.http_build_query($params);

        $req = Http::timeout(15)->withHeaders([
            'x-tts-access-token' => (string) $channel->access_token,
            'Content-Type' => 'application/json',
        ]);

        $response = strtoupper($method) === 'POST'
            ? $req->withBody($rawBody, 'application/json')->post($url)
            : $req->get($url);

        return (array) ($response->json() ?? []);
    }

    private function baseUrl(): string
    {
        return $this->settings->get('tiktok_env') === 'production'
            ? (string) config('services.tiktok.production_url')
            : (string) config('services.tiktok.sandbox_url');
    }
}
