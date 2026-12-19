<?php

namespace App\Console\Commands\Super;

use App\Models\User;

/**
 * Bekukan login untuk semua pengguna sekaligus. Berbeda dari nonaktif-semua,
 * perintah ini mengingat persis siapa yang tadinya aktif, lalu super:unfreeze
 * memulihkan mereka kembali ke keadaan semula. Cocok sebagai rem darurat kalau
 * aplikasi dicurigai sedang coba diambil alih.
 */
class SuperFreezeCommand extends SuperCommand
{
    protected $signature = 'super:freeze';

    protected $description = 'Bekukan login semua pengguna (bisa dicairkan utuh)';

    public function handle(): int
    {
        $this->banner('Bekukan Login');

        if (! $this->unlock()) {
            return self::FAILURE;
        }

        if ($this->vault()->isFrozen()) {
            $this->components->warn('Login memang sudah dibekukan. Cairkan dengan: php artisan super:unfreeze');

            return self::SUCCESS;
        }

        $activeIds = User::where('is_active', true)->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $this->vault()->setFreeze($activeIds);
        User::where('is_active', true)->update(['is_active' => false]);

        $this->record('BEKUKAN_LOGIN', 'jumlah_dibekukan='.count($activeIds));
        $this->components->info(count($activeIds).' pengguna dibekukan. Yang sedang login pun langsung tertolak. Cairkan dengan: php artisan super:unfreeze');

        return self::SUCCESS;
    }
}
