<?php

namespace App\Console\Commands\Super;

use App\Services\DatabaseBackupService;

/**
 * Buat cadangan seluruh database aplikasi (.sql.gz) ke storage/app/private/backups.
 */
class SuperBackupCommand extends SuperCommand
{
    protected $signature = 'super:backup';

    protected $description = 'Buat cadangan database aplikasi sekarang';

    public function handle(DatabaseBackupService $backup): int
    {
        if (! $this->unlock()) {
            return self::FAILURE;
        }

        $this->vault()->assertNotStoreDatabase();

        $this->line('Membuat cadangan...');
        $result = $backup->createBackup();

        $mb = number_format($result['size_bytes'] / 1048576, 2);
        $this->vault()->audit('CADANGAN', "file={$result['filename']} tabel={$result['tables_count']} baris={$result['rows_count']}");
        $this->info("Cadangan selesai: {$result['filename']} ({$mb} MB, {$result['tables_count']} tabel, {$result['rows_count']} baris).");

        return self::SUCCESS;
    }
}
