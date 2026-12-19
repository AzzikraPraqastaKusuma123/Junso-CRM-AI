<?php

namespace App\Console\Commands\Super;

use App\Models\User;

/**
 * Nonaktifkan satu pengguna, atau semua pengguna sekaligus dengan --all.
 * Pengguna nonaktif tidak bisa login. Bisa diaktifkan lagi dengan super:enable.
 */
class SuperDisableCommand extends SuperCommand
{
    protected $signature = 'super:disable {user? : ID atau email pengguna} {--all : Nonaktifkan SEMUA pengguna}';

    protected $description = 'Nonaktifkan pengguna (satu atau semua)';

    public function handle(): int
    {
        if (! $this->unlock()) {
            return self::FAILURE;
        }

        if ($this->option('all')) {
            if (strtoupper(trim((string) $this->ask('Ketik NONAKTIFKAN SEMUA untuk melanjutkan'))) !== 'NONAKTIFKAN SEMUA') {
                $this->line('Dibatalkan.');

                return self::FAILURE;
            }

            $count = User::where('is_active', true)->update(['is_active' => false]);
            $this->vault()->audit('NONAKTIF_SEMUA', "jumlah={$count}");
            $this->info("{$count} pengguna dinonaktifkan. Pulihkan dengan: php artisan super:enable --all");

            return self::SUCCESS;
        }

        $arg = (string) ($this->argument('user') ?? '');
        $user = $this->resolveUser($arg);
        if ($user === null) {
            $this->error('Sebutkan ID atau email pengguna, atau pakai --all.');

            return self::FAILURE;
        }

        $user->is_active = false;
        $user->save();
        $this->vault()->audit('NONAKTIF', "user_id={$user->id} email={$user->email}");
        $this->info("{$user->email} dinonaktifkan.");

        return self::SUCCESS;
    }
}
