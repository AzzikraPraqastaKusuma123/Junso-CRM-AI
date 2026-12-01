<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use Illuminate\Validation\ValidationException;

/**
 * Voucher potongan nominal tetap, sekali pakai (docs/business-rules.md §3a).
 *
 * Urutan hitung di checkout: subtotal − diskon member − voucher + ongkir.
 * Minimal belanja dibandingkan ke subtotal produk SEBELUM diskon apa pun;
 * potongan voucher tidak pernah melebihi sisa subtotal setelah diskon member
 * (tidak memotong ongkir, sisa nilai voucher hangus).
 */
class VoucherService
{
    /**
     * Cari kode & periksa apakah bisa dipakai untuk subtotal ini. Tanpa kunci
     * baris — untuk pratinjau di halaman checkout.
     *
     * @return array{voucher: Voucher|null, error: string|null}
     */
    public function check(string $code, int $subtotal): array
    {
        $voucher = Voucher::query()
            ->with('batch')
            ->where('code', Voucher::normalize($code))
            ->first();

        return ['voucher' => $voucher, 'error' => $this->problemWith($voucher, $subtotal)];
    }

    /**
     * Ambil & kunci kode untuk pesanan yang sedang dibuat. WAJIB dipanggil di
     * dalam transaksi pembuatan pesanan: kunci baris mencegah satu kode
     * dipakai dua pesanan yang checkout bersamaan.
     *
     * @throws ValidationException
     */
    public function claim(string $code, int $subtotal): Voucher
    {
        $voucher = Voucher::query()
            ->with('batch')
            ->where('code', Voucher::normalize($code))
            ->lockForUpdate()
            ->first();

        $error = $this->problemWith($voucher, $subtotal);

        if ($error !== null) {
            throw ValidationException::withMessages(['voucher_code' => $error]);
        }

        /** @var Voucher $voucher */
        return $voucher;
    }

    /** Tempelkan kode yang sudah di-claim ke pesanannya. */
    public function attach(Voucher $voucher, Order $order): void
    {
        $voucher->update(['order_id' => $order->id, 'used_at' => now()]);
    }

    /**
     * Potongan rupiah: nilai voucher, dibatasi sisa subtotal setelah diskon
     * member supaya total produk tidak pernah minus.
     */
    public function discountFor(Voucher $voucher, int $subtotalAfterMemberDiscount): int
    {
        return max(0, min($voucher->batch->amount, $subtotalAfterMemberDiscount));
    }

    /**
     * Pesanan batal → kode kembali tersedia. Snapshot voucher_code &
     * voucher_discount di pesanan tetap tersimpan untuk riwayat.
     */
    public function release(Order $order): void
    {
        Voucher::query()
            ->where('order_id', $order->id)
            ->update(['order_id' => null, 'used_at' => null]);
    }

    /**
     * Tambah kode ke batch dari teks tempelan (mis. satu kolom disalin dari
     * Excel). Satu kode per baris; opsional "KODE,Nama Partner" atau
     * dipisah tab. Kode yang sudah ada (di batch mana pun) dilewati.
     *
     * @return array{added: int, skipped: array<int, string>}
     */
    public function import(VoucherBatch $batch, string $text, ?string $partner = null): array
    {
        $rows = [];

        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $parts = preg_split('/[,;\t]/', $line, 2) ?: [];
            $code = Voucher::normalize($parts[0] ?? '');

            if ($code === '') {
                continue;
            }

            $rowPartner = trim($parts[1] ?? '');
            $rows[$code] = $rowPartner !== '' ? $rowPartner : $partner;
        }

        $existing = Voucher::query()
            ->whereIn('code', array_keys($rows))
            ->pluck('code')
            ->all();

        $now = now();
        $insert = [];

        foreach ($rows as $code => $rowPartner) {
            if (in_array($code, $existing, true)) {
                continue;
            }

            $insert[] = [
                'voucher_batch_id' => $batch->id,
                'code' => $code,
                'partner' => $rowPartner !== null ? mb_substr($rowPartner, 0, 120) : null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($insert, 500) as $chunk) {
            Voucher::query()->insert($chunk);
        }

        return ['added' => count($insert), 'skipped' => $existing];
    }

    /** Pesan ramah bila kode tidak bisa dipakai; null = sah. */
    private function problemWith(?Voucher $voucher, int $subtotal): ?string
    {
        if ($voucher === null) {
            return 'Kode voucher tidak ditemukan.';
        }

        $batch = $voucher->batch;

        if ($voucher->order_id !== null) {
            return 'Kode voucher ini sudah dipakai.';
        }

        if (! $batch->is_active) {
            return 'Kode voucher ini sedang tidak berlaku.';
        }

        if ($batch->isExpired()) {
            return 'Kode voucher ini sudah kedaluwarsa.';
        }

        if ($subtotal < $batch->min_purchase) {
            return 'Voucher ini berlaku untuk belanja minimal Rp '
                .number_format($batch->min_purchase, 0, ',', '.').'.';
        }

        return null;
    }
}
