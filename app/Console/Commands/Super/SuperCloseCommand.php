<?php

namespace App\Console\Commands\Super;

/**
 * Tutup aplikasi untuk semua orang (mode perawatan Laravel). Website dan
 * aplikasi HP akan menampilkan halaman tertutup. Buka lagi dengan super:open.
 * Perintah CMD superadmin tetap jalan walau aplikasi tertutup.
 */
class SuperCloseCommand extends SuperCommand
{
    protected $signature = 'super:close';

    protected $description = 'Tutup aplikasi untuk semua pengguna';

    public function handle(): int
    {
        $this->banner('Tutup Aplikasi');

        if (! $this->unlock()) {
            return self::FAILURE;
        }

        if ($this->laravel->isDownForMaintenance()) {
            $this->components->warn('Aplikasi memang sudah tertutup.');

            return self::SUCCESS;
        }

        $this->components->task('Menutup aplikasi untuk publik', function (): void {
            $this->callSilent('down', ['--retry' => 60]);
        });

        $this->record('TUTUP_APLIKASI');
        $this->components->info('Aplikasi ditutup. Buka lagi dengan: php artisan super:open');

        return self::SUCCESS;
    }
}
