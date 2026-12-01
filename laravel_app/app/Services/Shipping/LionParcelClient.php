<?php

namespace App\Services\Shipping;

use App\Contracts\ShippingProviderInterface;
use App\Models\Order;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Klien HTTP Lion Parcel di belakang {@see ShippingProviderInterface}
 * (CLAUDE.md "Reusability", docs/business-rules.md §7).
 *
 * CATATAN: bentuk endpoint & payload di bawah mengikuti pola umum API kurir
 * dan WAJIB diverifikasi terhadap dokumentasi resmi Lion Parcel begitu
 * kredensial dari klien tersedia (pertanyaan terbuka #8). Semua pemanggilan
 * memakai timeout + penanganan error ramah; kegagalan dilempar sebagai
 * {@see ShippingException} agar UI menampilkan pesan yang sopan.
 */
class LionParcelClient implements ShippingProviderInterface
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly ?string $apiKey,
        private readonly int $timeout = 10,
    ) {}

    public function getRates(string $originPostalCode, string $destinationPostalCode, int $weightGrams, ?string $destinationAreaId = null): array
    {
        $response = $this->request()
            ->get('/v3/tariff', [
                'origin' => $originPostalCode,
                'destination' => $destinationPostalCode,
                'weight' => round($weightGrams / 1000, 1), // API memakai satuan kg
            ]);

        if ($response->failed()) {
            $this->fail('getRates', $response->status(), $response->body());
        }

        $rates = [];

        foreach ($this->rows($response->json('data')) as $row) {
            $service = (string) ($row['service_code'] ?? $row['service'] ?? '');
            $cost = (int) round((float) ($row['total_tariff'] ?? $row['tariff'] ?? 0));

            if ($service === '' || $cost <= 0) {
                continue;
            }

            $rates[] = [
                'service' => $service,
                'label' => (string) ($row['service_name'] ?? $row['label'] ?? $service),
                'cost' => $cost,
                'etd' => isset($row['estimated_delivery']) ? (string) $row['estimated_delivery'] : null,
            ];
        }

        return $rates;
    }

    public function searchAreas(string $query): array
    {
        // Lion Parcel langsung belum dipakai/diverifikasi (proyek memakai
        // agregator Biteship — lihat BiteshipClient). Pencarian area belum
        // dipetakan ke endpoint resmi; kembalikan kosong agar form tetap aman.
        return [];
    }

    public function createShipment(Order $order): array
    {
        $response = $this->request()->post('/v3/booking', [
            'stt_external_id' => $order->order_number,
            'service_code' => $order->shipping_service,
            'origin_postal_code' => $order->shipping_postal_code, // diisi pemanggil dari origin
            'destination_postal_code' => $order->shipping_postal_code,
            'recipient_name' => $order->shipping_recipient_name,
            'recipient_phone' => $order->shipping_phone,
            'recipient_address' => $order->shipping_address_line,
        ]);

        if ($response->failed()) {
            $this->fail('createShipment', $response->status(), $response->body());
        }

        $airwaybill = $response->json('data.stt_no') ?? $response->json('data.airwaybill');

        if (! is_string($airwaybill) || $airwaybill === '') {
            $this->fail('createShipment', $response->status(), 'nomor resi kosong pada respons');
        }

        // Lion Parcel melacak langsung pakai nomor resi (stt_no), tanpa id terpisah.
        return ['waybill' => $airwaybill, 'tracking_id' => null, 'external_id' => null];
    }

    public function track(string $airwaybillNumber): array
    {
        $response = $this->request()->get('/v3/track', ['stt_no' => $airwaybillNumber]);

        if ($response->failed()) {
            $this->fail('track', $response->status(), $response->body());
        }

        $history = [];

        foreach ($this->rows($response->json('data.history')) as $row) {
            $history[] = [
                'status' => (string) ($row['status'] ?? ''),
                'description' => isset($row['description']) ? (string) $row['description'] : null,
                'timestamp' => (string) ($row['created_at'] ?? $row['timestamp'] ?? ''),
            ];
        }

        return $history;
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
        return Http::baseUrl(rtrim($this->baseUrl, '/'))
            ->timeout($this->timeout)
            ->retry(2, 200, throw: false)
            ->acceptJson()
            ->when($this->apiKey !== null, fn (PendingRequest $http) => $http->withToken($this->apiKey));
    }

    /**
     * @throws ShippingException
     */
    private function fail(string $operation, int $status, string $body): never
    {
        Log::warning('Lion Parcel API gagal', [
            'operation' => $operation,
            'status' => $status,
            'body' => mb_substr($body, 0, 500),
        ]);

        throw ShippingException::ratesUnavailable();
    }

    /**
     * Bungkus pengecualian koneksi mentah menjadi pesan ramah. Dipakai
     * pemanggil yang ingin menjaga UX saat jaringan kurir bermasalah.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     *
     * @throws ShippingException
     */
    public static function guard(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (ConnectionException) {
            // Hanya error jaringan kurir yang diubah jadi pesan ramah; error
            // lain (mis. bug program) sengaja dibiarkan naik agar terdeteksi.
            throw ShippingException::ratesUnavailable();
        }
    }
}
