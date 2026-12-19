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
        if (! $this->unlock()) {
            return self::FAILURE;
        }

        if ($this->laravel->isDownForMaintenance()) {
            $this->line('Aplikasi memang sudah tertutup.');

            return self::SUCCESS;
        }

        $this->call('down', ['--retry' => 60]);
        $this->vault()->audit('TUTUP_APLIKASI');
        $this->info('Aplikasi ditutup. Buka lagi dengan: php artisan super:open');

        return self::SUCCESS;
    }
}
