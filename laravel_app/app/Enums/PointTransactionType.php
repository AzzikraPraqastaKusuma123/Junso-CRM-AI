<?php

namespace App\Enums;

enum PointTransactionType: string
{
    case Earn = 'earn';
    case Adjust = 'adjust';
    case Redeem = 'redeem';

    public function label(): string
    {
        return match ($this) {
            self::Earn => 'Poin Transaksi',
            self::Adjust => 'Penyesuaian Admin',
            self::Redeem => 'Penukaran Poin',
        };
    }
}
