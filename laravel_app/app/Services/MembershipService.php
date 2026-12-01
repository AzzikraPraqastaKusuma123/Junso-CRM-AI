<?php

namespace App\Services;

use App\Enums\PointTransactionType;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;

/**
 * Junso Club: harga khusus (diskon member) & poin. Fase ini baru memuat
 * perhitungan diskon untuk checkout; engine poin (earn saat pesanan selesai)
 * ditambahkan pada fase membership berikutnya (docs/business-rules.md §6).
 *
 * Generik — ambang & besaran dibaca dari Pengaturan/config, tanpa hardcode brand.
 */
class MembershipService
{
    /**
     * Diskon member atas subtotal produk. Berlaku bila SALAH SATU:
     *  - pembeli adalah member Junso Skin Club aktif (memasukkan nomor member
     *    saat checkout), ATAU
     *  - subtotal MELEBIHI ambang (default Rp 2.000.000).
     * Besaran default 10%. Dibulatkan ke bawah, integer rupiah.
     */
    public function discountFor(int $subtotal, bool $memberRate = false): int
    {
        $config = $this->discountConfig();
        $qualifies = $memberRate || $subtotal > $config['threshold'];

        if (! $qualifies) {
            return 0;
        }

        return intdiv($subtotal * $config['percent'], 100);
    }

    /**
     * Apakah nomor member yang dimasukkan saat checkout valid untuk diskon:
     * harus MILIK akun yang login & keanggotaan masih aktif.
     */
    public function appliesMemberRate(User $user, ?string $memberNumber): bool
    {
        if ($memberNumber === null || trim($memberNumber) === '') {
            return false;
        }

        $membership = $user->membership;

        return $membership !== null
            && $membership->isActive()
            && $membership->member_no !== null
            && hash_equals($membership->member_no, trim($memberNumber));
    }

    /**
     * @return array{threshold: int, percent: int}
     */
    public function discountConfig(): array
    {
        return [
            'threshold' => (int) Setting::get('member_discount_threshold', config('store.member_discount.threshold')),
            'percent' => (int) Setting::get('member_discount_percent', config('store.member_discount.percent')),
        ];
    }

    /**
     * Poin yang diperoleh dari subtotal produk: 1 poin per N rupiah
     * (default Rp 10.000), dibulatkan ke bawah (docs/business-rules.md §6).
     */
    public function pointsFor(int $subtotal): int
    {
        $rupiahPerPoint = $this->rupiahPerPoint();

        if ($rupiahPerPoint < 1) {
            return 0;
        }

        return intdiv($subtotal, $rupiahPerPoint);
    }

    /**
     * Berapa rupiah untuk memperoleh 1 poin (default Rp 10.000).
     */
    public function rupiahPerPoint(): int
    {
        return (int) Setting::get('points_rupiah_per_point', config('store.points.rupiah_per_point', 10_000));
    }

    /**
     * Berikan poin saat pesanan SELESAI. Idempoten — pesanan yang sudah
     * pernah diberi poin tidak digandakan.
     */
    public function awardPointsForOrder(Order $order): void
    {
        $alreadyAwarded = $order->pointTransactions()
            ->where('type', PointTransactionType::Earn->value)
            ->exists();

        if ($alreadyAwarded) {
            return;
        }

        $points = $this->pointsFor($order->subtotal);

        if ($points < 1) {
            return;
        }

        $order->pointTransactions()->create([
            'user_id' => $order->user_id,
            'type' => PointTransactionType::Earn,
            'points' => $points,
            'note' => "Poin dari pesanan {$order->order_number}",
        ]);
    }

    /**
     * Saldo poin pengguna = jumlah seluruh transaksi (earn/adjust/redeem).
     */
    public function balance(User $user): int
    {
        return (int) $user->pointTransactions()->sum('points');
    }

    /**
     * Penyesuaian poin manual oleh admin (bisa negatif), dengan catatan alasan
     * (docs/business-rules.md §6 — Member).
     */
    public function adjust(User $user, int $points, string $note, User $admin): void
    {
        $user->pointTransactions()->create([
            'type' => PointTransactionType::Adjust,
            'points' => $points,
            'note' => $note,
            'created_by' => $admin->id,
        ]);
    }
}
