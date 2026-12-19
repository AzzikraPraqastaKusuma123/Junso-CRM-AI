<?php

namespace App\Console\Commands\Super;

use App\Models\User;

/**
 * Cairkan pembekuan login: aktifkan kembali PERSIS pengguna yang tadinya aktif
 * saat super:freeze dijalankan, tanpa menyentuh pengguna yang memang sengaja
 * dinonaktifkan sebelumnya.
 */
class SuperUnfreezeCommand extends SuperCommand
{
    protected $signature = 'super:unfreeze';

    protected $description = 'Cairkan pembekuan login ke keadaan semula';

    public function handle(): int
    {
        $this->banner('Cairkan Login');

        if (! $this->unlock()) {
            return self::FAILURE;
        }

        if (! $this->vault()->isFrozen()) {
            $this->components->warn('Login memang tidak sedang dibekukan.');

            return self::SUCCESS;
        }

        $ids = $this->vault()->clearFreeze();
        $count = $ids === [] ? 0 : User::whereIn('id', $ids)->update(['is_active' => true]);

        $this->record('CAIRKAN_LOGIN', "jumlah_dipulihkan={$count}");
        $this->components->info("{$count} pengguna diaktifkan kembali ke keadaan semula.");

        return self::SUCCESS;
    }
}
