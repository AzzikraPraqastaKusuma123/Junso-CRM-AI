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
        $this->banner('Cadangkan Database');

        if (! $this->unlock()) {
            return self::FAILURE;
        }

        $this->vault()->assertNotStoreDatabase();

        $result = null;
        $this->components->task('Membuat cadangan database', function () use ($backup, &$result): void {
            $result = $backup->createBackup();
        });

        $mb = number_format($result['size_bytes'] / 1048576, 2);
        $this->vault()->audit('CADANGAN', "file={$result['filename']} tabel={$result['tables_count']} baris={$result['rows_count']}");

        $this->newLine();
        $this->detail('Berkas', '<options=bold>'.$result['filename'].'</>');
        $this->detail('Ukuran', $mb.' MB');
        $this->detail('Isi', $result['tables_count'].' tabel · '.$result['rows_count'].' baris');
        $this->newLine();
        $this->components->info('Cadangan selesai.');

        return self::SUCCESS;
    }
}
