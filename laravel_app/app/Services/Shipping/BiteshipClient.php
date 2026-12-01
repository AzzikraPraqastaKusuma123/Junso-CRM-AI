<?php

namespace App\Services\Shipping;

use App\Contracts\ShippingProviderInterface;
use App\Models\Order;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Klien HTTP agregator Biteship di belakang {@see ShippingProviderInterface}
 * (keputusan klien 16/06/2026 — lihat step.md §3d). Biteship menyatukan banyak
 * kurir (JNE, J&T, SiCepat, Lion Parcel, AnterAja, dll) dalam satu API: cek
 * ongkir, buat order + resi, dan tracking.
 *
 * KODE LAYANAN: karena multi-kurir, satu "service" memuat kurir + layanan dalam
 * format "courier_code:service_code" (mis. "jne:reg"). createShipment memecahnya
 * kembali saat membuat order.
 *
 * Endpoint & field dicocokkan ke dokumentasi resmi Biteship (17/06/2026):
 * rates `POST /v1/rates/couriers`, order `POST /v1/orders` (origin_contact_*,
 * origin_address, origin_collection_method pickup|drop_off wajib), tracking
 * `GET /v1/trackings/:id` memakai courier.tracking_id (≠ nomor resi/waybill).
 * Sisa yang masih perlu dicek ke akun asli: penerbitan resi langsung vs lewat
 * webhook untuk sebagian kurir.
 *
 * @see https://biteship.com/id/docs/api/orders/create
 * @see https://biteship.com/id/docs/api/trackings/retrieve
 */
class BiteshipClient implements ShippingProviderInterface
{
    /**
     * @param  string  $couriers  daftar kode kurir dipisah koma (mis. "jne,jnt,sicepat,lion")
     * @param  array{name?: string, phone?: string, note?: string}  $shipper  kontak pengirim/gudang
     * @param  string  $deliveryType  PREFERENSI cara serah paket: 'pickup' (dijemput) | 'dropoff'
     *                                (antar ke gerai). Bukan keharusan — postOrder() otomatis
     *                                fallback ke metode yang didukung kurir.
     * @param  string|null  $originAddress  alamat lengkap gudang asal (dari Pengaturan, WAJIB Biteship)
     * @param  string|null  $originPostalCode  kode pos gudang asal (dari Pengaturan)
     * @param  string|null  $originLatitude  latitude gudang (WAJIB utk pickup Lion Parcel)
     * @param  string|null  $originLongitude  longitude gudang (WAJIB utk pickup Lion Parcel)
     */
    public function __construct(
        private readonly string $baseUrl,
        private readonly ?string $apiKey,
        private readonly string $couriers,
        private readonly array $shipper = [],
        private readonly string $deliveryType = 'pickup',
        private readonly ?string $originAddress = null,
        private readonly ?string $originPostalCode = null,
        private readonly ?string $originLatitude = null,
        private readonly ?string $originLongitude = null,
        private readonly int $timeout = 15,
    ) {}

    public function getRates(string $originPostalCode, string $destinationPostalCode, int $weightGrams, ?string $destinationAreaId = null): array
    {
        $payload = [
            'origin_postal_code' => $originPostalCode,
            'couriers' => $this->couriers,
            'items' => [[
                'name' => 'Paket',
                'weight' => $weightGrams, // Biteship memakai gram
                'quantity' => 1,
                'value' => 0,
            ]],
        ];

        // Area_id tujuan lebih presisi (kode pos bisa menaungi banyak kelurahan).
        // Pakai area_id bila ada; selain itu jatuh ke kode pos.
        if ($destinationAreaId !== null && $destinationAreaId !== '') {
            $payload['destination_area_id'] = $destinationAreaId;
        } else {
            $payload['destination_postal_code'] = $destinationPostalCode;
        }

        $response = $this->request()->post('/v1/rates/couriers', $payload);

        if ($response->failed()) {
            $this->fail('getRates', $response->status(), $response->body());
        }

        $rates = [];

        foreach ($this->rows($response->json('pricing')) as $row) {
            $courier = (string) ($row['courier_code'] ?? '');
            $service = (string) ($row['courier_service_code'] ?? '');
            $cost = (int) round((float) ($row['price'] ?? 0));

            if ($courier === '' || $service === '' || $cost <= 0) {
                continue;
            }

            $courierName = (string) ($row['courier_name'] ?? mb_strtoupper($courier));
            $serviceName = (string) ($row['courier_service_name'] ?? $service);

            $rates[] = [
                'service' => $courier.':'.$service,
                'label' => trim($courierName.' — '.$serviceName),
                'cost' => $cost,
                'etd' => isset($row['duration']) ? (string) $row['duration'] : null,
            ];
        }

        return $rates;
    }

    public function searchAreas(string $query): array
    {
        $response = $this->request()->get('/v1/maps/areas', [
            'countries' => 'ID',
            'input' => $query,
            'type' => 'single',
        ]);

        if ($response->failed()) {
            // Pencarian area tak boleh menggagalkan form; kembalikan kosong saja.
            Log::warning('Biteship searchAreas gagal', [
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 300),
            ]);

            return [];
        }

        $areas = [];

        foreach ($this->rows($response->json('areas')) as $row) {
            $id = (string) ($row['id'] ?? '');
            $postalCode = isset($row['postal_code']) ? (string) $row['postal_code'] : '';

            if ($id === '' || $postalCode === '') {
                continue;
            }

            $province = (string) ($row['administrative_division_level_1_name'] ?? '');
            $city = (string) ($row['administrative_division_level_2_name'] ?? '');
            $district = (string) ($row['administrative_division_level_3_name'] ?? '');
            // Kelurahan/desa (level 4): pembeda utama antar area "Gambir" yang
            // beda kode pos. Tidak selalu ada, jadi diperlakukan opsional.
            $subdistrict = (string) ($row['administrative_division_level_4_name'] ?? '');

            // Label dari yang paling spesifik → umum + kode pos, supaya tiap entri
            // (mis. beberapa kelurahan di Kec. Gambir) jelas berbeda.
            $parts = array_values(array_filter([$subdistrict, $district, $city, $province]));

            $areas[] = [
                'id' => $id,
                'label' => trim(implode(', ', $parts).' — '.$postalCode),
                'province' => $province,
                'city' => $city,
                // Simpan kecamatan + kelurahan agar kolom "Kecamatan" tetap informatif.
                'district' => $subdistrict !== '' ? $subdistrict.', '.$district : $district,
                'postal_code' => $postalCode,
            ];
        }

        return $areas;
    }

    public function createShipment(Order $order): array
    {
        [$courierCompany, $courierType] = $this->splitService((string) $order->shipping_service);

        $shipperName = $this->shipper['name'] ?? config('app.name');
        $shipperPhone = $this->shipper['phone'] ?? '';

        $payload = [
            'reference_id' => $order->order_number,

            // Shipper = brand/penjual yang tercetak di label.
            'shipper_contact_name' => $shipperName,
            'shipper_contact_phone' => $shipperPhone,
            'shipper_organization' => $shipperName,

            // Origin = gudang asal (dari Pengaturan), bukan alamat tujuan pesanan.
            // Kontak & alamat origin WAJIB di Biteship; untuk toko satu gudang
            // kontak pengirim sekaligus jadi kontak pengambilan.
            'origin_contact_name' => $shipperName,
            'origin_contact_phone' => $shipperPhone,
            'origin_address' => $this->originAddress ?? '',
            'origin_postal_code' => $this->originPostalCode ?? '',
            'origin_note' => $this->shipper['note'] ?? '',
        ];

        // Koordinat gudang (dari Pengaturan) — Lion Parcel MENOLAK booking pickup
        // tanpa origin_coordinate ("Lion pickup booking require origin coordinate",
        // 40002040); kurir lain mengabaikannya, jadi aman dikirim selalu.
        if (is_numeric($this->originLatitude) && is_numeric($this->originLongitude)) {
            $payload['origin_coordinate'] = [
                'latitude' => (float) $this->originLatitude,
                'longitude' => (float) $this->originLongitude,
            ];
        }

        $payload += [

            // origin_collection_method (pickup | drop_off) diisi dinamis di
            // postOrder() — menyesuaikan kurir yang dipilih (lihat metode itu).

            'destination_contact_name' => $order->shipping_recipient_name,
            'destination_contact_phone' => $order->shipping_phone,
            'destination_address' => $order->shipping_address_line,
            'destination_postal_code' => $order->shipping_postal_code,
            'destination_note' => $order->shipping_district.', '.$order->shipping_city,

            'courier_company' => $courierCompany,
        ];

        // Area_id tujuan (bila tersimpan saat checkout) → booking lebih presisi.
        if (is_string($order->shipping_area_code) && $order->shipping_area_code !== '') {
            $payload['destination_area_id'] = $order->shipping_area_code;
        }

        $payload += [
            'courier_type' => $courierType,
            'delivery_type' => 'now',

            'items' => $this->items($order),
        ];

        $response = $this->postOrder($payload);

        // Biteship menandai reference_id terpakai PERMANEN — termasuk oleh
        // percobaan yang gagal di sisi kurir (code 40002060). Dua kemungkinan:
        // (1) order lama NYATA (mis. klik ganda) → respons menyertakan details
        //     order lama; pakai resinya, JANGAN buat order duplikat (dobel biaya);
        // (2) reference cuma "terbakar" tanpa order → ulangi sekali dengan sufiks
        //     unik "-R<timestamp>"; webhook melucuti sufiks ini saat mencocokkan
        //     pesanan (lihat BiteshipWebhookController).
        if ($response->failed() && (int) $response->json('code') === 40002060) {
            $existing = $this->existingOrderShipment($response);

            if ($existing !== null) {
                return $existing;
            }

            $payload['reference_id'] = $order->order_number.'-R'.now()->format('ymdHis');
            $response = $this->postOrder($payload);
        }

        if ($response->failed()) {
            $this->fail('createShipment', $response->status(), $response->body());
        }

        // tracking_id = id internal Biteship untuk endpoint /v1/trackings/:id.
        $trackingId = $response->json('courier.tracking_id');
        $trackingId = is_string($trackingId) && $trackingId !== '' ? $trackingId : null;

        // Resi (waybill) kerap tersedia langsung; untuk sebagian kurir baru terbit
        // setelah pickup. Bila kosong, pakai tracking id / order id sebagai acuan.
        $waybill = $response->json('courier.waybill_id')
            ?? $trackingId
            ?? $response->json('id');

        if (! is_string($waybill) || $waybill === '') {
            $this->fail('createShipment', $response->status(), 'nomor resi/tracking kosong pada respons');
        }

        $externalId = $response->json('id');

        return [
            'waybill' => $waybill,
            'tracking_id' => $trackingId,
            'external_id' => is_string($externalId) && $externalId !== '' ? $externalId : null,
        ];
    }

    /**
     * Detail order Biteship untuk pelengkap label cetak (routing code — elemen
     * wajib menurut panduan shipping label Biteship — dan nama kurir). Dicari
     * via external id (tersimpan saat buat resi); fallback reference_id untuk
     * pesanan lama yang belum menyimpannya. Best-effort: null bila tak
     * ditemukan/gagal — label tetap dirender dari data lokal.
     *
     * @return array{routing_code: string|null, courier_company: string|null}|null
     */
    public function orderDetail(?string $externalId, ?string $reference = null): ?array
    {
        try {
            $data = null;

            if ($externalId !== null && $externalId !== '') {
                $response = $this->request()->get('/v1/orders/'.urlencode($externalId));
                $data = $response->failed() ? null : $response->json();
            }

            if ($data === null && $reference !== null && $reference !== '') {
                $response = $this->request()->get('/v1/orders', ['reference_id' => $reference]);
                $rows = $this->rows($response->failed() ? null : $response->json('orders'));
                $data = $rows[0] ?? null;
            }

            if (! is_array($data)) {
                return null;
            }

            $courier = is_array($data['courier'] ?? null) ? $data['courier'] : [];
            $routing = $courier['routing_code'] ?? null;
            $company = $courier['company'] ?? null;

            return [
                'routing_code' => is_string($routing) && $routing !== '' ? $routing : null,
                'courier_company' => is_string($company) && $company !== '' ? $company : null,
            ];
        } catch (\Throwable $e) {
            Log::warning('Biteship orderDetail gagal', ['message' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Resi dari order Biteship yang SUDAH ada saat reference ditolak (40002060).
     * Respons penolakan menyertakan `details.order_id`/`details.waybill_id` bila
     * reference dipakai order nyata (dok. Biteship). Ambil tracking_id (dan resi,
     * bila belum ada) dari detail order lama itu. Null bila `details` kosong —
     * reference hanya terbakar oleh percobaan yang gagal, tanpa order nyata.
     *
     * @return array{waybill: string, tracking_id: string|null, external_id: string|null}|null
     */
    private function existingOrderShipment(Response $response): ?array
    {
        $waybill = $response->json('details.waybill_id');
        $waybill = is_string($waybill) && $waybill !== '' ? $waybill : null;

        $orderId = $response->json('details.order_id');
        $orderId = is_string($orderId) && $orderId !== '' ? $orderId : null;
        $trackingId = null;

        if ($orderId !== null) {
            $detail = $this->request()->get('/v1/orders/'.urlencode($orderId));

            if (! $detail->failed()) {
                $tracking = $detail->json('courier.tracking_id');
                $trackingId = is_string($tracking) && $tracking !== '' ? $tracking : null;

                if ($waybill === null) {
                    $detailWaybill = $detail->json('courier.waybill_id');
                    $waybill = is_string($detailWaybill) && $detailWaybill !== '' ? $detailWaybill : null;
                }
            }
        }

        if ($waybill === null && $trackingId === null) {
            return null;
        }

        return [
            'waybill' => $waybill ?? $trackingId,
            'tracking_id' => $trackingId,
            'external_id' => $orderId,
        ];
    }

    /**
     * Buat order dengan cara serah paket yang DIDUKUNG kurir. Tiap kurir punya
     * kemampuan berbeda (lihat `available_collection_method` pada respons rates);
     * banyak kurir hanya 'pickup' dan menolak 'drop_off' (code 40002031). Maka:
     * coba metode preferensi (dari Pengaturan) lebih dulu, lalu fallback otomatis
     * ke metode lain bila ditolak karena alasan itu — jadi tak bergantung pada
     * satu setting global yang kaku. deliveryType = preferensi, bukan keharusan.
     *
     * @param  array<string, mixed>  $payload
     */
    private function postOrder(array $payload): Response
    {
        $preferred = $this->deliveryType === 'dropoff' ? 'drop_off' : 'pickup';
        $methods = $preferred === 'pickup' ? ['pickup', 'drop_off'] : ['drop_off', 'pickup'];

        $response = null;

        foreach ($methods as $method) {
            $payload['origin_collection_method'] = $method;
            $response = $this->request()->post('/v1/orders', $payload);

            // Berhenti bila sukses, atau gagal karena alasan LAIN (bukan metode
            // serah paket) — error lain tak akan tertolong dengan ganti metode.
            if (! $response->failed() || ! $this->isCollectionMethodError($response)) {
                break;
            }
        }

        return $response;
    }

    /**
     * Apakah kegagalan disebabkan kurir tak mendukung cara serah paket terpilih
     * (sehingga layak dicoba dengan metode lain).
     */
    private function isCollectionMethodError(Response $response): bool
    {
        if ($response->status() !== 400) {
            return false;
        }

        if ((int) $response->json('code') === 40002031) {
            return true;
        }

        $error = mb_strtolower((string) $response->json('error'));

        return str_contains($error, 'collection method')
            || str_contains($error, 'dropping off')
            || str_contains($error, 'drop off')
            || str_contains($error, 'pick up')
            || str_contains($error, 'pickup');
    }

    /**
     * Saldo (prepaid) akun Biteship dalam Rupiah, atau null bila tak tersedia
     * (API key kosong / endpoint gagal). Dipakai admin untuk memantau saldo —
     * cek ongkir & tracking memotong saldo, kalau habis checkout tak jalan.
     *
     * CATATAN: endpoint `GET /v1/wallets` tidak ada di dokumentasi publik (terverifikasi
     * jalan di API live 17/06). Karena itu ditangani aman: kegagalan apa pun → null.
     */
    public function getBalance(): ?int
    {
        if ($this->apiKey === null || $this->apiKey === '') {
            return null;
        }

        try {
            $response = Http::baseUrl(rtrim($this->baseUrl, '/'))
                ->timeout(8)
                ->acceptJson()
                ->withHeaders(['Authorization' => $this->apiKey])
                ->get('/v1/wallets');

            if ($response->failed()) {
                return null;
            }

            $balance = $response->json('wallet.balance');

            return is_numeric($balance) ? (int) $balance : null;
        } catch (\Throwable $e) {
            Log::warning('Biteship getBalance gagal', ['message' => $e->getMessage()]);

            return null;
        }
    }

    public function track(string $airwaybillNumber): array
    {
        // Tracking berbasis tracking id / order id Biteship.
        $response = $this->request()->get('/v1/trackings/'.urlencode($airwaybillNumber));

        if ($response->failed()) {
            $this->fail('track', $response->status(), $response->body());
        }

        $history = [];

        foreach ($this->rows($response->json('history')) as $row) {
            $history[] = [
                'status' => (string) ($row['status'] ?? ''),
                'description' => isset($row['note']) ? (string) $row['note'] : null,
                'timestamp' => (string) ($row['updated_at'] ?? $row['timestamp'] ?? ''),
            ];
        }

        return $history;
    }

    /**
     * Bangun daftar item dari baris pesanan (nama, harga satuan, qty, berat gram).
     *
     * @return array<int, array{name: string, value: int, quantity: int, weight: int}>
     */
    private function items(Order $order): array
    {
        $items = [];

        foreach ($order->items as $item) {
            $items[] = [
                'name' => trim($item->product_name.' '.($item->variant_name ?? '')),
                'value' => (int) $item->price,
                'quantity' => (int) $item->qty,
                'weight' => max(1, (int) $item->weight_grams),
            ];
        }

        // Jaga-jaga bila pesanan tanpa baris item (mestinya tak terjadi).
        return $items === [] ? [[
            'name' => 'Paket '.$order->order_number,
            'value' => (int) $order->subtotal,
            'quantity' => 1,
            'weight' => 1000,
        ]] : $items;
    }

    /**
     * Pecah "courier:service" → [courier, service]. Toleran bila tanpa pemisah.
     *
     * @return array{0: string, 1: string}
     */
    private function splitService(string $service): array
    {
        if (! str_contains($service, ':')) {
            return [$service, ''];
        }

        [$courier, $type] = explode(':', $service, 2);

        return [$courier, $type];
    }

    /**
     * Normalisasi payload API (mixed) menjadi daftar baris array yang valid.
     *
     * @return array<int, array<string, mixed>>
     */
    private function rows(mixed $data): array
    {
        if (! is_array($data)) {
            return [];
        }

        return array_values(array_filter($data, 'is_array'));
    }

    private function request(): PendingRequest
    {
        // Biteship memakai API key langsung pada header Authorization (tanpa "Bearer").
        return Http::baseUrl(rtrim($this->baseUrl, '/'))
            ->timeout($this->timeout)
            // Ulang HANYA untuk kegagalan transien (koneksi/timeout, 5xx, 429).
            // Error 4xx bersifat deterministik (mis. kode pos/area salah, kurir tak
            // dukung drop_off) — diulang pun hasil sama, jadi langsung diteruskan.
            ->retry(2, 200, function (\Throwable $e): bool {
                if ($e instanceof ConnectionException) {
                    return true;
                }

                $status = $e instanceof RequestException ? (int) $e->response->status() : 0;

                return $status >= 500 || $status === 429;
            }, throw: false)
            ->acceptJson()
            ->when(
                $this->apiKey !== null && $this->apiKey !== '',
                fn (PendingRequest $http) => $http->withHeaders(['Authorization' => $this->apiKey]),
            );
    }

    /**
     * @throws ShippingException
     */
    private function fail(string $operation, int $status, string $body): never
    {
        // LOG_LEVEL produksi biasanya 'error' — 'warning' tak pernah tersimpan,
        // jadi kegagalan ini tak bisa ditelusuri. Simpan sebagai error.
        Log::error('Biteship API gagal', [
            'operation' => $operation,
            'status' => $status,
            'body' => mb_substr($body, 0, 500),
        ]);

        $decoded = json_decode($body, true);
        $reason = is_array($decoded) && is_string($decoded['error'] ?? null) ? $decoded['error'] : null;

        throw match ($operation) {
            'createShipment' => ShippingException::shipmentFailed($reason),
            default => ShippingException::ratesUnavailable(),
        };
    }
}
