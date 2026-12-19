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
        if (! $this->unlock()) {
            return self::FAILURE;
        }

        if (! $this->laravel->isDownForMaintenance()) {
            $this->line('Aplikasi memang sedang terbuka.');

            return self::SUCCESS;
        }

        $this->call('up');
        $this->vault()->audit('BUKA_APLIKASI');
        $this->info('Aplikasi dibuka kembali.');

        return self::SUCCESS;
    }
}
