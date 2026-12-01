<?php

namespace App\Enums;

/**
 * Alur status pesanan (docs/business-rules.md §4):
 *
 * menunggu_pembayaran → menunggu_verifikasi → diproses → dikirim → selesai
 *         ↓ (timeout / dibatalkan)
 *      dibatalkan
 */
enum OrderStatus: string
{
    case AwaitingPayment = 'menunggu_pembayaran';
    case AwaitingVerification = 'menunggu_verifikasi';
    case Processing = 'diproses';
    case Shipped = 'dikirim';
    case Completed = 'selesai';
    case Cancelled = 'dibatalkan';

    public function label(): string
    {
        return match ($this) {
            self::AwaitingPayment => 'Menunggu Pembayaran',
            self::AwaitingVerification => 'Menunggu Verifikasi',
            self::Processing => 'Diproses',
            self::Shipped => 'Dikirim',
            self::Completed => 'Selesai',
            self::Cancelled => 'Dibatalkan',
        };
    }

    /**
     * Transisi status yang diizinkan dari status saat ini.
     *
     * @return array<int, self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            // AwaitingPayment → Processing (skip verifikasi) TIDAK masuk daftar
            // di sini dengan sengaja: itu jalur khusus PaymentService::markPaid()
            // dari webhook gateway (pengecekan status dilakukan langsung di sana,
            // BUKAN lewat canTransitionTo), supaya aksi admin "Terima Pembayaran"
            // manual (assertTransition di OrderManagementService) tetap hanya
            // berlaku dari AwaitingVerification — mencegah admin "menerima
            // pembayaran" pesanan yang belum ada bukti sama sekali.
            self::AwaitingPayment => [self::AwaitingVerification, self::Cancelled],
            self::AwaitingVerification => [self::Processing, self::AwaitingPayment, self::Cancelled],
            // Cancelled dari Processing: aksi admin (mis. stok fisik ternyata
            // kosong / permintaan pelanggan) — pengembalian dana diurus manual.
            self::Processing => [self::Shipped, self::Cancelled],
            self::Shipped => [self::Completed],
            self::Completed, self::Cancelled => [],
        };
    }

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, $this->allowedTransitions(), true);
    }

    public function isFinal(): bool
    {
        return $this->allowedTransitions() === [];
    }
}
