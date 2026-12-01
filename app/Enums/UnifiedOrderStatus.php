<?php

namespace App\Enums;

enum UnifiedOrderStatus: string
{
    case Unpaid = 'unpaid';
    case ReadyToShip = 'ready_to_ship';
    case Processing = 'processing';
    case Shipped = 'shipped';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Unpaid => 'Belum Bayar',
            self::ReadyToShip => 'Perlu Dikirim',
            self::Processing => 'Diproses',
            self::Shipped => 'Dikirim',
            self::Completed => 'Selesai',
            self::Cancelled => 'Dibatalkan',
        };
    }
}
