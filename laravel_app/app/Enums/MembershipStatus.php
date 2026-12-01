<?php

namespace App\Enums;

/**
 * Status keanggotaan Junso Skin Club (berbayar, tier VIP opsional):
 *
 * pending (sudah daftar, menunggu verifikasi pembayaran via WhatsApp)
 *   → active (admin aktifkan; berlaku started_at .. expires_at)
 *   → expired (lewat masa berlaku)
 * pending → rejected (ditolak admin)
 */
enum MembershipStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Expired = 'expired';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Menunggu Verifikasi',
            self::Active => 'Aktif',
            self::Expired => 'Kedaluwarsa',
            self::Rejected => 'Ditolak',
        };
    }
}
