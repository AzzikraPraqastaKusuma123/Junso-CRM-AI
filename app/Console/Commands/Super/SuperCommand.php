<?php

namespace App\Console\Commands\Super;

use App\Models\User;
use App\Support\SuperAdmin\Vault;
use Illuminate\Console\Command;

/**
 * Induk semua perintah superadmin.
 *
 * Menyediakan gerbang kunci rahasia dan pencarian pengguna. Perintah superadmin
 * HANYA berjalan di CMD; tidak ada rute web yang memanggilnya.
 */
abstract class SuperCommand extends Command
{
    protected function vault(): Vault
    {
        return app(Vault::class);
    }

    /**
     * Minta kunci rahasia (ketikan tersembunyi) lalu verifikasi.
     * Kembalikan false bila belum disiapkan atau kunci salah.
     */
    protected function unlock(): bool
    {
        $vault = $this->vault();

        if (! $vault->isConfigured()) {
            $this->error('Superadmin belum disiapkan. Jalankan dulu: php artisan super:setup');

            return false;
        }

        $key = (string) $this->secret('Masukkan kunci superadmin');

        if (! $vault->verify($key)) {
            $vault->audit('AKSES_DITOLAK', 'perintah='.static::class);
            $this->error('Kunci salah. Dibatalkan.');

            return false;
        }

        return true;
    }

    /**
     * Cari pengguna lewat ID angka atau alamat email.
     */
    protected function resolveUser(string $needle): ?User
    {
        $needle = trim($needle);

        if ($needle === '') {
            return null;
        }

        if (ctype_digit($needle)) {
            return User::find((int) $needle);
        }

        return User::where('email', $needle)->first();
    }
}
