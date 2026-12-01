<?php

namespace App\Services\Shipping;

use App\Contracts\ShippingProviderInterface;
use App\Models\Order;

/**
 * Provider tiruan untuk pengembangan & demo SEBELUM kredensial Lion Parcel
 * tersedia (docs/business-rules.md §7 — API key blocking). Tarif dihitung
 * deterministik dari berat agar checkout end-to-end bisa didemokan dan diuji
 * tanpa memanggil API asli.
 *
 * Aktif saat config('services.lionparcel.driver') !== 'http'. Begitu kredensial
 * masuk, set LIONPARCEL_DRIVER=http untuk beralih ke {@see LionParcelClient}.
 */
class FakeShippingProvider implements ShippingProviderInterface
{
    public function getRates(string $originPostalCode, string $destinationPostalCode, int $weightGrams, ?string $destinationAreaId = null): array
    {
        $weightKg = max(1, (int) ($weightGrams / 1000));

        // Selisih 2 digit pertama kode pos jadi proksi "jarak" agar tarif
        // bervariasi antar tujuan namun tetap deterministik.
        $zone = abs(((int) substr($originPostalCode.'00', 0, 2)) - ((int) substr($destinationPostalCode.'00', 0, 2)));
        $distanceSurcharge = min($zone, 40) * 250;

        return [
            [
                'service' => 'REGPACK',
                'label' => 'REGPACK (Reguler)',
                'cost' => (9_000 + $distanceSurcharge) * $weightKg,
                'etd' => '2-3 hari',
            ],
            [
                'service' => 'ONEPACK',
                'label' => 'ONEPACK (Express)',
                'cost' => (16_000 + $distanceSurcharge) * $weightKg,
                'etd' => '1-2 hari',
            ],
        ];
    }

    public function searchAreas(string $query): array
    {
        // Daftar area contoh untuk demo/dev tanpa kredensial agregator. Disaring
        // sederhana dengan substring agar form pencarian alamat tetap bisa diuji.
        $samples = [
            ['id' => 'FAKE-34384', 'province' => 'Lampung', 'city' => 'Lampung Timur', 'district' => 'Jabung', 'postal_code' => '34384'],
            ['id' => 'FAKE-10110', 'province' => 'DKI Jakarta', 'city' => 'Jakarta Pusat', 'district' => 'Gambir', 'postal_code' => '10110'],
            ['id' => 'FAKE-40111', 'province' => 'Jawa Barat', 'city' => 'Bandung', 'district' => 'Sumur Bandung', 'postal_code' => '40111'],
            ['id' => 'FAKE-55281', 'province' => 'DI Yogyakarta', 'city' => 'Sleman', 'district' => 'Depok', 'postal_code' => '55281'],
            ['id' => 'FAKE-60111', 'province' => 'Jawa Timur', 'city' => 'Surabaya', 'district' => 'Tegalsari', 'postal_code' => '60111'],
        ];

        $needle = mb_strtolower(trim($query));

        $areas = [];

        foreach ($samples as $row) {
            $haystack = mb_strtolower($row['district'].' '.$row['city'].' '.$row['province'].' '.$row['postal_code']);

            if ($needle !== '' && ! str_contains($haystack, $needle)) {
                continue;
            }

            $areas[] = [
                ...$row,
                'label' => trim($row['district'].', '.$row['city'].', '.$row['province'].' '.$row['postal_code']),
            ];
        }

        return $areas;
    }

    public function createShipment(Order $order): array
    {
        // Resi tiruan deterministik per pesanan untuk keperluan demo.
        return [
            'waybill' => 'FAKE'.str_pad((string) $order->id, 10, '0', STR_PAD_LEFT),
            'tracking_id' => null,
            'external_id' => null,
        ];
    }

    public function track(string $airwaybillNumber): array
    {
        return [
            [
                'status' => 'MANIFESTED',
                'description' => 'Pesanan diterima dan sedang disiapkan.',
                'timestamp' => now()->toIso8601String(),
            ],
        ];
    }
}
