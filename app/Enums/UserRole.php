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

    public function homeRouteName(): string
    {
        return match ($this) {
            self::Administrator => 'admin.dashboard',
            self::Owner => 'owner.dashboard',
            self::Karyawan => 'karyawan.dashboard',
        };
    }

    public function homePath(): string
    {
        return match ($this) {
            self::Administrator => '/admin',
            self::Owner => '/owner',
            self::Karyawan => '/karyawan',
        };
    }

    public function canViewFinancialReports(): bool
    {
        return $this === self::Owner;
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
