<?php

namespace App\Console\Commands\Super;

use App\Services\DatabaseBackupService;
use Illuminate\Support\Carbon;

/**
 * Kelola berkas cadangan: lihat daftar, hapus satu, atau buang yang lebih tua
 * dari sekian hari.
 */
class SuperBackupsCommand extends SuperCommand
{
    protected $signature = 'super:backups {--delete= : Hapus satu berkas cadangan berdasarkan nama} {--prune= : Buang cadangan lebih tua dari sekian hari}';

    protected $description = 'Lihat dan kelola berkas cadangan';

    public function handle(DatabaseBackupService $backup): int
    {
        $this->banner('Berkas Cadangan');

        if (! $this->unlock()) {
            return self::FAILURE;
        }

        if (($name = (string) $this->option('delete')) !== '') {
            $ok = $backup->deleteBackup($name);
            $this->record('HAPUS_CADANGAN', "file={$name} hasil=".($ok ? 'ok' : 'gagal'), notify: false);
            $ok
                ? $this->components->info("Cadangan {$name} dihapus.")
                : $this->components->error("Cadangan {$name} tidak ditemukan.");

            return $ok ? self::SUCCESS : self::FAILURE;
        }

        if (($days = $this->option('prune')) !== null) {
            $deleted = $backup->pruneOld(max(1, (int) $days));
            $this->record('BUANG_CADANGAN_LAMA', "lebih_tua_dari={$days}hari jumlah={$deleted}", notify: false);
            $this->components->info("{$deleted} cadangan lama dibuang.");

            return self::SUCCESS;
        }

        $list = $backup->listBackups();
        $this->newLine();
        if ($list === []) {
            $this->components->info('Belum ada cadangan. Buat dengan: php artisan super:backup');

            return self::SUCCESS;
        }

        $rows = array_map(static function (array $b): array {
            return [
                $b['filename'],
                number_format($b['size_bytes'] / 1048576, 2).' MB',
                Carbon::parse($b['created_at'])->timezone('Asia/Jakarta')->format('Y-m-d H:i'),
                Carbon::parse($b['created_at'])->diffForHumans(),
            ];
        }, $list);

        $this->table(['Berkas', 'Ukuran', 'Dibuat', 'Umur'], $rows);
        $this->components->info(count($list).' berkas cadangan.');
        $this->vault()->audit('LIHAT_CADANGAN', 'jumlah='.count($list));

        return self::SUCCESS;
    }
}
