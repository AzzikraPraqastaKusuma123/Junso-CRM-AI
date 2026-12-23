<?php

namespace App\Services\Channels;

use App\Contracts\MarketplaceChannelInterface;
use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\OmnichannelOrder;
use App\Services\CrmSettingsService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Adapter HTTP ke Website Resmi https://junso.id (Bridge API HMAC-SHA256).
 */
class WebsiteJunsoAdapter implements MarketplaceChannelInterface
{
    public function __construct(private readonly CrmSettingsService $settings) {}

    public function code(): ChannelCode
    {
        return ChannelCode::WebJunso;
    }

    public function isConfigured(?Channel $channel = null): bool
    {
        $baseUrl = trim((string) $this->settings->get('junso_web_base_url'));
        $secret = trim((string) $this->settings->get('junso_bridge_secret'));

        return $baseUrl !== '' && $secret !== '';
    }

    public function testConnection(Channel $channel): array
    {
        try {
            $res = $this->signedRequest('GET', '/api/bridge/health');
            $json = $res->json();

            if ($res->failed() || ! is_array($json) || ($json['status'] ?? null) !== 'ok') {
                return [
                    'ok' => false,
                    'mode' => 'live',
                    'message' => 'Gagal terhubung ke junso.id (HTTP '.$res->status().'). Pastikan URL, router server, dan Bridge Secret cocok.',
                ];
            }

            if (is_array($json['counts'] ?? null)) {
                $creds = is_array($channel->credentials) ? $channel->credentials : [];
                $creds['web_counts'] = array_merge($json['counts'], [
                    'fetched_at' => now()->toIso8601String(),
                    'source_url' => rtrim((string) $this->settings->get('junso_web_base_url'), '/'),
                ]);
                $channel->update(['credentials' => $creds]);
            }

            return [
                'ok' => true,
                'mode' => 'live',
                'message' => 'Terhubung ke '.($json['store'] ?? 'junso.id'),
                'details' => $json,
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'mode' => 'live',
                'message' => 'Tidak dapat menjangkau Bridge API: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Ambil ringkasan jumlah langsung dari /api/bridge/health & simpan snapshotnya ke kanal Web.
     *
     * @return array<string, mixed>|null
     */
    public function fetchAndCacheHealth(Channel $channel): ?array
    {
        try {
            $res = $this->signedRequest('GET', '/api/bridge/health');
            $json = $res->json();

            if ($res->failed() || ! is_array($json) || ($json['status'] ?? null) !== 'ok') {
                return null;
            }

            $counts = is_array($json['counts'] ?? null) ? $json['counts'] : [];
            $snapshot = array_merge($counts, [
                'fetched_at' => now()->toIso8601String(),
                'source_url' => rtrim((string) $this->settings->get('junso_web_base_url'), '/'),
            ]);

            $creds = is_array($channel->credentials) ? $channel->credentials : [];
            $creds['web_counts'] = $snapshot;
            $channel->update(['credentials' => $creds]);

            return $snapshot;
        } catch (Throwable) {
            return null;
        }
    }

    public function fetchProducts(Channel $channel): array
    {
        $res = $this->signedRequest('GET', '/api/bridge/products');

        if ($res->failed()) {
            throw new \RuntimeException('Gagal menarik produk dari junso.id: HTTP '.$res->status());
        }

        $items = [];
        foreach ((array) $res->json('data', []) as $product) {
            foreach ((array) ($product['variants'] ?? []) as $variant) {
                $variantName = $variant['name'] ?? null;
                $fullName = trim($product['name'].($variantName ? ' — '.$variantName : ''));

                $items[] = [
                    'external_product_id' => (string) $product['id'],
                    'external_variant_id' => (string) $variant['id'],
                    'external_sku' => (string) $variant['sku'],
                    'name' => $fullName,
                    'product_name' => (string) $product['name'],
                    'variant_name' => is_string($variantName) ? $variantName : null,
                    'category_name' => $product['category'] ?? null,
                    'image_url' => $product['image_url'] ?? null,
                    'price' => (int) $variant['price'],
                    'weight_grams' => (int) ($variant['weight_grams'] ?? 0),
                    'stock' => (int) $variant['stock'],
                    'is_active' => (bool) ($product['is_active'] && $variant['is_active']),
                    'junso_variant_id' => (int) $variant['id'],
                ];
            }
        }

        return $items;
    }

    public function fetchOrders(Channel $channel, ?Carbon $since = null): array
    {
        $orders = [];
        $page = 1;

        do {
            $query = ['page' => $page, 'per_page' => 50];
            if ($since !== null) {
                $query['updated_since'] = $since->toIso8601String();
            }

            $res = $this->signedRequest('GET', '/api/bridge/orders', $query);
            if ($res->failed()) {
                throw new \RuntimeException('Gagal menarik pesanan junso.id: HTTP '.$res->status());
            }

            foreach ((array) $res->json('data', []) as $row) {
                $orders[] = $this->normalizeOrder($row);
            }

            $lastPage = (int) ($res->json('meta.last_page') ?? 1);
            $page++;
        } while ($page <= $lastPage);

        return $orders;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fetchCustomers(?Carbon $since = null): array
    {
        $customers = [];
        $page = 1;

        do {
            $query = ['page' => $page, 'per_page' => 50];
            if ($since !== null) {
                $query['updated_since'] = $since->toIso8601String();
            }

            $res = $this->signedRequest('GET', '/api/bridge/customers', $query);
            if ($res->failed()) {
                throw new \RuntimeException('Gagal menarik pelanggan junso.id: HTTP '.$res->status());
            }

            foreach ((array) $res->json('data', []) as $row) {
                $customers[] = $row;
            }

            $lastPage = (int) ($res->json('meta.last_page') ?? 1);
            $page++;
        } while ($page <= $lastPage);

        return $customers;
    }

    public function pushStock(Channel $channel, ChannelListing $listing, int $availableStock): bool
    {
        $sku = $listing->external_sku ?: $listing->masterSku?->sku;

        if (! is_string($sku) || $sku === '') {
            return false;
        }

        $res = $this->signedRequest('POST', '/api/bridge/variants/'.rawurlencode($sku).'/stock', [], [
            'stock' => max(0, $availableStock),
        ]);

        return $res->successful();
    }

    /**
     * Perbarui harga jual (dan opsional status aktif) varian produk di website junso.id.
     *
     * @return array{ok: bool, message: string}
     */
    public function pushPrice(Channel $channel, ChannelListing $listing, int $price, ?bool $isActive = null): array
    {
        $sku = $listing->external_sku ?: $listing->masterSku?->sku;
        if (! is_string($sku) || trim($sku) === '') {
            return ['ok' => false, 'message' => 'SKU website junso.id belum tertaut pada listing ini.'];
        }

        try {
            $payload = ['price' => max(100, $price)];
            if ($isActive !== null) {
                $payload['is_active'] = $isActive;
            }
            $res = $this->signedRequest('POST', '/api/bridge/variants/'.rawurlencode($sku).'/price', [], $payload);
            if ($res->successful()) {
                return ['ok' => true, 'message' => 'Harga produk berhasil diperbarui di Website junso.id.'];
            }
            if ($res->status() === 404) {
                return ['ok' => false, 'message' => 'Endpoint update harga belum terpasang di Bridge junso.id (deploy folder junso-id-bridge-deploy terbaru ke junso.id).'];
            }

            return ['ok' => false, 'message' => 'Website junso.id menolak update harga (HTTP '.$res->status().'): '.(string) ($res->json('message') ?? 'Error')];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Gagal menghubungi Bridge Website junso.id: '.$e->getMessage()];
        }
    }

    /**
     * Terapkan harga promo / diskon produk langsung ke Website junso.id lewat Bridge API.
     *
     * @param  list<array{external_sku: string, promo_price: int, original_price: int}>  $items
     * @return array{ok: bool, external_id: string|null, message: string}
     */
    public function applyPromotionPrices(string $title, array $items, bool $restoreOriginal = false): array
    {
        try {
            $payloadItems = [];
            foreach ($items as $item) {
                $sku = trim((string) ($item['external_sku'] ?? ''));
                if ($sku === '') {
                    continue;
                }
                $payloadItems[] = [
                    'sku' => $sku,
                    'price' => $restoreOriginal
                        ? max(100, (int) ($item['original_price'] ?? 0))
                        : max(100, (int) ($item['promo_price'] ?? 0)),
                ];
            }

            if ($payloadItems === []) {
                return ['ok' => false, 'external_id' => null, 'message' => 'Tidak ada SKU Website junso.id yang valid untuk promo ini.'];
            }

            $res = $this->signedRequest('POST', '/api/bridge/promotions/apply', [], [
                'title' => $title,
                'restore' => $restoreOriginal,
                'items' => $payloadItems,
            ]);

            if ($res->successful()) {
                $updated = (int) ($res->json('updated_count') ?? count($payloadItems));

                return [
                    'ok' => true,
                    'external_id' => (string) ($res->json('batch_id') ?? 'web-'.time()),
                    'message' => $restoreOriginal
                        ? "Harga normal {$updated} SKU dikembalikan di Website junso.id."
                        : "Harga promo {$updated} SKU aktif di Website junso.id.",
                ];
            }

            if ($res->status() === 404) {
                return [
                    'ok' => false,
                    'external_id' => null,
                    'message' => 'Endpoint promo belum terpasang di Bridge junso.id (unggah BridgeController.php terbaru ke junso.id agar sinkron otomatis).',
                ];
            }

            return [
                'ok' => false,
                'external_id' => null,
                'message' => 'Website junso.id menolak promo (HTTP '.$res->status().'): '.(string) ($res->json('message') ?? 'Error'),
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'external_id' => null, 'message' => 'Gagal menghubungi Bridge Website junso.id: '.$e->getMessage()];
        }
    }

    /**
     * Minta website junso.id membuat resi lewat kurir yang dipakai toko
     * (Biteship / Lion Parcel), persis seperti tombol "Buat Resi" di panel admin web.
     */
    public function shipOrder(Channel $channel, OmnichannelOrder $order, array $options = []): array
    {
        try {
            $res = $this->signedRequest('POST', '/api/bridge/orders/'.rawurlencode((string) $order->external_order_id).'/ship', [], []);
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'airwaybill' => $order->airwaybill_number,
                'message' => 'Tidak dapat menghubungi junso.id: '.$e->getMessage(),
            ];
        }

        if ($res->failed()) {
            return [
                'ok' => false,
                'airwaybill' => $order->airwaybill_number,
                'message' => 'junso.id menolak pengiriman: '.(string) ($res->json('message') ?? 'HTTP '.$res->status()),
            ];
        }

        $awb = $res->json('airwaybill_number');

        return [
            'ok' => true,
            'airwaybill' => is_string($awb) && $awb !== '' ? $awb : $order->airwaybill_number,
            'message' => 'Resi junso.id diterbitkan: '.(is_string($awb) && $awb !== '' ? $awb : '-'),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function normalizeOrder(array $row): array
    {
        $rawStatus = (string) ($row['status'] ?? 'menunggu_pembayaran');
        $unified = match ($rawStatus) {
            'menunggu_pembayaran', 'menunggu_verifikasi' => UnifiedOrderStatus::Unpaid,
            'diproses' => UnifiedOrderStatus::ReadyToShip,
            'dikirim' => UnifiedOrderStatus::Shipped,
            'selesai' => UnifiedOrderStatus::Completed,
            'dibatalkan' => UnifiedOrderStatus::Cancelled,
            default => UnifiedOrderStatus::Processing,
        };

        $discount = (int) ($row['member_discount'] ?? 0) + (int) ($row['voucher_discount'] ?? 0);
        $total = (int) ($row['total'] ?? 0);

        return [
            'external_order_id' => (string) $row['id'],
            'order_number' => (string) $row['order_number'],
            'status_unified' => $unified,
            'status_raw' => $rawStatus,
            'subtotal' => (int) ($row['subtotal'] ?? 0),
            'discount_amount' => $discount,
            'platform_fee' => 0,
            'shipping_cost' => (int) ($row['shipping_cost'] ?? 0),
            'gross_amount' => $total,
            // Pesanan batal tidak menghasilkan dana. Website sendiri tidak memotong komisi marketplace.
            'net_payout' => $unified === UnifiedOrderStatus::Cancelled ? 0 : $total,
            'voucher_code' => $row['voucher_code'] ?? null,
            'shipping_provider' => $row['shipping_provider'] ?? 'biteship',
            'shipping_service' => $row['shipping_service'] ?? null,
            'airwaybill_number' => $row['airwaybill_number'] ?? null,
            'buyer_name' => (string) ($row['customer']['name'] ?? 'Pelanggan Web'),
            'buyer_phone' => $row['customer']['phone'] ?? null,
            'buyer_email' => $row['customer']['email'] ?? null,
            'junso_user_id' => $row['customer']['user_id'] ?? null,
            'shipping_city' => $row['customer']['city'] ?? null,
            'ordered_at' => $row['created_at'] ?? now()->toIso8601String(),
            'shipped_at' => $row['shipped_at'] ?? null,
            'completed_at' => $row['completed_at'] ?? null,
            'cancelled_at' => $row['cancelled_at'] ?? null,
            'items' => $row['items'] ?? [],
            'raw_payload' => $row,
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $jsonBody
     */
    /**
     * Panel admin junso.id lewat Bridge: aksi dijalankan atas nama akun admin toko.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $jsonBody
     */
    public function adminRequest(string $method, string $path, array $query = [], ?array $jsonBody = null, int $timeout = 20): Response
    {
        return $this->signedRequest($method, '/api/bridge/admin'.$path, $query, $jsonBody, $timeout);
    }

    private function signedRequest(string $method, string $path, array $query = [], ?array $jsonBody = null, ?int $timeout = null): Response
    {
        $baseUrl = rtrim((string) $this->settings->get('junso_web_base_url'), '/');
        $secret = (string) $this->settings->get('junso_bridge_secret');

        if ($baseUrl === '' || $secret === '') {
            throw new \RuntimeException('URL Bridge junso.id atau Bridge Secret belum diisi di Pengaturan.');
        }

        $body = $jsonBody !== null
            ? (json_encode($jsonBody, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}')
            : '';

        $timestamp = (string) time();
        $signaturePayload = $timestamp.'.'.strtoupper($method).'.'.$path.'.'.$body;
        $signature = hash_hmac('sha256', $signaturePayload, $secret);

        $url = $baseUrl.$path;
        if ($query !== []) {
            $url .= '?'.http_build_query($query);
        }

        $pending = Http::connectTimeout(10)
            ->timeout($timeout ?? max(20, (int) config('services.junso_web.timeout', 20)))
            ->withHeaders([
                'Accept' => 'application/json',
                'X-Bridge-Timestamp' => $timestamp,
                'X-Bridge-Signature' => $signature,
            ]);

        if (self::isLoopbackUrl($url)) {
            $pending = $pending->withOptions(['proxy' => '']);
        }

        if (strtoupper($method) === 'POST') {
            return $pending->withBody($body, 'application/json')->post($url);
        }

        // Permintaan baca diulang sekali bila server junso.id sempat lambat menerima koneksi.
        return $pending
            ->retry(2, 1000, fn (Throwable $e): bool => $e instanceof ConnectionException, throw: false)
            ->get($url);
    }

    public static function isLoopbackUrl(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
    }
}
