<?php

namespace App\Enums;

enum UserRole: string
{
    case Administrator = 'administrator';
    case Owner = 'owner';
    case Karyawan = 'karyawan';

    public function label(): string
    {
        return match ($this) {
            self::Administrator => 'Administrator',
            self::Owner => 'Owner',
            self::Karyawan => 'Karyawan',
        };
    }

    public function canViewFinancialReports(): bool
    {
        return match ($this) {
            self::Administrator, self::Owner => true,
            self::Karyawan => false,
        };
    }

    public function canManageUsers(): bool
    {
        return $this === self::Administrator;
    }

    public function canManageSettings(): bool
    {
        return $this === self::Administrator;
    }
}
