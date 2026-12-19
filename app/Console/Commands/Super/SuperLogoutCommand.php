<?php

namespace App\Console\Commands\Super;

use Illuminate\Support\Facades\DB;

/**
 * Usir sesi login seketika: hapus sesi dari tabel sessions sehingga pengguna
 * harus login ulang. Bisa satu pengguna atau semua sekaligus dengan --all.
 */
class SuperLogoutCommand extends SuperCommand
{
    protected $signature = 'super:logout {user? : ID atau email pengguna} {--all : Usir SEMUA sesi}';

    protected $description = 'Usir sesi login (satu pengguna atau semua)';

    public function handle(): int
    {
        $this->banner('Usir Sesi Login');

        if (! $this->unlock()) {
            return self::FAILURE;
        }

        if ($this->option('all')) {
            $count = DB::table('sessions')->delete();
            $this->record('USIR_SEMUA_SESI', "jumlah={$count}");
            $this->components->info("{$count} sesi diusir. Semua orang harus login ulang.");

            return self::SUCCESS;
        }

        $user = $this->resolveUser((string) ($this->argument('user') ?? ''));
        if ($user === null) {
            $this->components->error('Sebutkan ID atau email pengguna, atau pakai --all.');

            return self::FAILURE;
        }

        $count = DB::table('sessions')->where('user_id', $user->id)->delete();
        $this->record('USIR_SESI', "user_id={$user->id} email={$user->email} jumlah={$count}");
        $this->components->info("{$count} sesi milik {$user->email} diusir.");

        return self::SUCCESS;
    }
}
