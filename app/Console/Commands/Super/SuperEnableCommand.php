<?php

namespace App\Console\Commands\Super;

use App\Models\User;

/**
 * Aktifkan kembali satu pengguna, atau semua pengguna sekaligus dengan --all.
 */
class SuperEnableCommand extends SuperCommand
{
    protected $signature = 'super:enable {user? : ID atau email pengguna} {--all : Aktifkan SEMUA pengguna}';

    protected $description = 'Aktifkan kembali pengguna (satu atau semua)';

    public function handle(): int
    {
        if (! $this->unlock()) {
            return self::FAILURE;
        }

        if ($this->option('all')) {
            $count = User::where('is_active', false)->update(['is_active' => true]);
            $this->vault()->audit('AKTIF_SEMUA', "jumlah={$count}");
            $this->info("{$count} pengguna diaktifkan kembali.");

            return self::SUCCESS;
        }

        $user = $this->resolveUser((string) ($this->argument('user') ?? ''));
        if ($user === null) {
            $this->error('Sebutkan ID atau email pengguna, atau pakai --all.');

            return self::FAILURE;
        }

        $user->is_active = true;
        $user->save();
        $this->vault()->audit('AKTIF', "user_id={$user->id} email={$user->email}");
        $this->info("{$user->email} diaktifkan kembali.");

        return self::SUCCESS;
    }
}
