<?php

namespace App\Enums;

enum TaskPriority: string
{
    case Normal = 'normal';
    case High = 'high';
    case Urgent = 'urgent';

    public function label(): string
    {
        return match ($this) {
            self::Normal => 'Normal',
            self::High => 'Penting',
            self::Urgent => 'Mendesak',
        };
    }
}
