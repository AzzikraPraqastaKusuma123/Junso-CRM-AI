<?php

namespace App\Console\Commands\Super;

/**
 * Buka kembali aplikasi yang sedang ditutup oleh super:close.
 */
class SuperOpenCommand extends SuperCommand
{
    protected $signature = 'super:open';

    protected $description = 'Buka kembali aplikasi untuk semua pengguna';

    public function handle(): int
    {
        $this->banner('Buka Aplikasi');

        if (! $this->unlock()) {
            return self::FAILURE;
        }

        if (! $this->laravel->isDownForMaintenance()) {
            $this->components->warn('Aplikasi memang sedang terbuka.');

            return self::SUCCESS;
        }

        $this->components->task('Membuka aplikasi untuk publik', function (): void {
            $this->callSilent('up');
        });

        $this->record('BUKA_APLIKASI');
        $this->components->info('Aplikasi dibuka kembali.');

        return self::SUCCESS;
    }
}
