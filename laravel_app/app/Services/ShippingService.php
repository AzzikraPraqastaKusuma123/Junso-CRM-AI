<?php

namespace App\Services;

use App\Contracts\ShippingProviderInterface;
use App\Enums\OrderStatus;
use App\Models\Setting;
use App\Models\User;
use App\Services\Shipping\LionParcelClient;
use App\Services\Shipping\ShippingException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;

/**
 * Lapisan domain pengiriman di atas {@see ShippingProviderInterface}.
 * Bertugas: hitung berat tertagih (pembulatan ke atas kelipatan 1 kg),
 * suplai origin gudang dari Pengaturan, daftar tarif untuk tujuan, dan
 * kelayakan gratis ongkir pesanan pertama (docs/business-rules.md §7–§8).
 *
 * Generik — tanpa menyebut brand (CLAUDE.md "Reusability").
 */
class ShippingService
{
    private const GRAM_PER_KG = 1000;

    public function __construct(private readonly ShippingProviderInterface $provider) {}

    /**
     * Berat tertagih kurir: minimum 1 kg, dibulatkan ke atas kelipatan 1 kg
     * (docs/business-rules.md §7).
     */
    public function chargeableWeightGrams(int $totalWeightGrams): int
    {
        $kg = (int) ceil(max(1, $totalWeightGrams) / self::GRAM_PER_KG);

        return $kg * self::GRAM_PER_KG;
    }

    /**
     * Daftar layanan + tarif menuju kode pos tujuan. Berat akan dibulatkan
     * lebih dulu. Kegagalan kurir/koneksi dilempar sebagai {@see ShippingException}.
     *
     * @return array<int, array{service: string, label: string, cost: int, etd: string|null}>
     *
     * @throws ShippingException
     */
    public function ratesFor(string $destinationPostalCode, int $totalWeightGrams, ?string $destinationAreaCode = null): array
    {
        $origin = $this->originPostalCode();

        if ($origin === null || $origin === '') {
            throw ShippingException::originNotConfigured();
        }

        $weight = $this->chargeableWeightGrams($totalWeightGrams);

        try {
            return $this->provider->getRates($origin, $destinationPostalCode, $weight, $destinationAreaCode);
        } catch (ConnectionException) {
            throw ShippingException::ratesUnavailable();
        }
    }

    /**
     * Cari area untuk form alamat (provinsi → kota → kecamatan → kode pos).
     * Kegagalan koneksi tidak dilempar — kembalikan kosong agar form tetap jalan.
     *
     * Hasil di-cache 30 hari per kata kunci (dinormalkan) agar pencarian yang
     * sama tak memanggil API berulang — pemanggilan ke kurir gratis namun ~284ms,
     * cache memangkasnya jadi instan. Hanya hasil non-kosong yang disimpan supaya
     * kegagalan/koneksi sementara tidak "membeku" sebagai jawaban kosong.
     *
     * @return array<int, array{id: string, label: string, province: string, city: string, district: string, postal_code: string}>
     */
    public function searchAreas(string $query): array
    {
        // Normalisasi: rapikan spasi & samakan huruf agar "Bandung" / "bandung "
        // berbagi satu entri cache.
        $normalized = mb_strtolower((string) preg_replace('/\s+/', ' ', trim($query)));

        if (mb_strlen($normalized) < 3) {
            return [];
        }

        // Kunci diberi nama kelas provider agar cache tidak bocor antar provider
        // (mis. data tiruan dev vs Biteship produksi).
        $cacheKey = 'shipping:areas:'.md5($this->provider::class.'|'.$normalized);

        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            return $cached;
        }

        try {
            $areas = $this->provider->searchAreas($normalized);
        } catch (ConnectionException) {
            return [];
        }

        if ($areas !== []) {
            Cache::put($cacheKey, $areas, now()->addDays(30));
        }

        return $areas;
    }

    /**
     * Tarif satu layanan tertentu (dipakai checkout untuk mengunci pilihan
     * pengguna). Null bila layanan tak lagi tersedia.
     *
     * @return array{service: string, label: string, cost: int, etd: string|null}|null
     *
     * @throws ShippingException
     */
    public function rateForService(string $destinationPostalCode, int $totalWeightGrams, string $service, ?string $destinationAreaCode = null): ?array
    {
        foreach ($this->ratesFor($destinationPostalCode, $totalWeightGrams, $destinationAreaCode) as $rate) {
            if ($rate['service'] === $service) {
                return $rate;
            }
        }

        return null;
    }

    /**
     * Pesanan pertama per akun gratis ongkir bila toggle aktif. Pesanan yang
     * dibatalkan tidak dihitung sebagai "pertama" (docs/business-rules.md §8).
     */
    public function qualifiesForFreeFirstOrder(User $user): bool
    {
        if (! $this->freeFirstOrderEnabled()) {
            return false;
        }

        return ! $user->orders()
            ->where('status', '!=', OrderStatus::Cancelled->value)
            ->exists();
    }

    private function originPostalCode(): ?string
    {
        $value = Setting::get('origin_postal_code', config('store.origin.postal_code'));

        return $value === null ? null : (string) $value;
    }

    private function freeFirstOrderEnabled(): bool
    {
        $default = (bool) config('store.free_shipping_first_order.enabled', false);

        return filter_var(
            Setting::get('free_shipping_first_order_enabled', $default),
            FILTER_VALIDATE_BOOL,
        );
    }

    /**
     * Riwayat tracking sebuah resi. Kegagalan kurir dikembalikan sebagai
     * array kosong agar halaman tetap tampil.
     *
     * @return array<int, array{status: string, description: string|null, timestamp: string}>
     */
    public function track(string $airwaybillNumber): array
    {
        try {
            return $this->withProvider(
                fn (ShippingProviderInterface $provider): array => $provider->track($airwaybillNumber),
            );
        } catch (ShippingException) {
            return [];
        }
    }

    /**
     * Bungkus operasi kurir mentah agar error koneksi jadi pesan ramah.
     * Disediakan untuk pemanggil admin (buat resi / tracking).
     *
     * @template T
     *
     * @param  callable(ShippingProviderInterface): T  $callback
     * @return T
     *
     * @throws ShippingException
     */
    public function withProvider(callable $callback): mixed
    {
        return LionParcelClient::guard(fn () => $callback($this->provider));
    }
}
