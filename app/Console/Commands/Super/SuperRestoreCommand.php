<?php

namespace App\Console\Commands\Super;

use App\Services\DatabaseBackupService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Pulihkan database dari berkas cadangan (.sql atau .sql.gz). Langkah pengaman,
 * berurutan:
 *   1. minta kunci superadmin,
 *   2. tolak keras bila koneksi mengarah ke database toko,
 *   3. pilih berkas cadangan,
 *   4. buat cadangan keadaan sekarang lebih dulu (kecuali --no-backup),
 *   5. minta diketik ulang kalimat penegasan dan kunci kedua bila disetel,
 *   6. jalankan skrip SQL cadangan.
 *
 * Berkas backup lengkap (.zip) tidak dipulihkan di sini; itu untuk pindah
 * hosting lewat phpMyAdmin sesuai petunjuk di dalam ZIP-nya.
 */
class SuperRestoreCommand extends SuperCommand
{
    protected $signature = 'super:restore {file? : Nama berkas cadangan .sql atau .sql.gz} {--no-backup : Lewati cadangan pengaman}';

    protected $description = 'Pulihkan database dari berkas cadangan';

    public function handle(DatabaseBackupService $backup): int
    {
        $this->banner('Pulihkan Database');

        if (! $this->unlock()) {
            return self::FAILURE;
        }

        $vault = $this->vault();
        $vault->assertNotStoreDatabase();

        $file = $this->pickFile($backup);
        if ($file === null) {
            return self::FAILURE;
        }

        $path = $backup->resolveBackupPath($file);
        if ($path === null || ! str_contains($file, '.sql')) {
            $this->components->error('Berkas tidak ditemukan atau bukan cadangan database (.sql / .sql.gz).');

            return self::FAILURE;
        }

        $this->newLine();
        $this->components->alert('PERINGATAN: ini menimpa SEMUA data sekarang dengan isi "'.$file.'"');

        if (! $this->option('no-backup')) {
            $result = null;
            $this->components->task('Mencadangkan keadaan sekarang lebih dulu', function () use ($backup, &$result): void {
                $result = $backup->createBackup();
            });
            $vault->audit('CADANGAN_SEBELUM_PULIHKAN', "file={$result['filename']}");
            $this->components->info("Cadangan pengaman tersimpan: {$result['filename']}");
        }

        if (strtoupper(trim((string) $this->ask('Ketik PULIHKAN DATA untuk melanjutkan'))) !== 'PULIHKAN DATA') {
            $this->components->warn('Dibatalkan.');

            return self::FAILURE;
        }

        if (! $this->confirmSecond()) {
            return self::FAILURE;
        }

        $sql = $this->readDump($path);

        $this->components->task('Memulihkan data dari cadangan', function () use ($sql): void {
            $pdo = DB::connection()->getPdo();
            $driver = DB::getDriverName();
            if ($driver === 'mysql') {
                $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
            } elseif ($driver === 'sqlite') {
                // foreign_keys=OFF berlaku saat autocommit (produksi); defer_foreign_keys
                // berlaku di dalam transaksi, menunda pengecekan sampai commit.
                $pdo->exec('PRAGMA foreign_keys=OFF');
                $pdo->exec('PRAGMA defer_foreign_keys=ON');
            }
            $pdo->exec($sql);
            if ($driver === 'mysql') {
                $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
            } elseif ($driver === 'sqlite') {
                $pdo->exec('PRAGMA foreign_keys=ON');
            }
        });

        $vault->audit('PULIHKAN_DATA', "file={$file}");
        $vault->notifyOwners('PULIHKAN_DATA', "file={$file}");
        $this->newLine();
        $this->components->info("Data dipulihkan dari {$file}.");

        return self::SUCCESS;
    }

    private function pickFile(DatabaseBackupService $backup): ?string
    {
        $arg = trim((string) ($this->argument('file') ?? ''));
        if ($arg !== '') {
            return $arg;
        }

        $sqls = array_values(array_filter(
            array_map(static fn (array $b): string => $b['filename'], $backup->listBackups()),
            static fn (string $n): bool => str_contains($n, '.sql'),
        ));

        if ($sqls === []) {
            $this->components->error('Belum ada cadangan database untuk dipulihkan.');

            return null;
        }

        return (string) $this->choice('Pilih berkas cadangan yang mau dipulihkan', $sqls, 0);
    }

    private function readDump(string $path): string
    {
        if (str_ends_with($path, '.gz')) {
            $sql = '';
            $gz = gzopen($path, 'rb');
            if ($gz === false) {
                throw new RuntimeException('Gagal membuka berkas cadangan.');
            }
            while (! gzeof($gz)) {
                $sql .= gzread($gz, 262144);
            }
            gzclose($gz);

            return $sql;
        }

        return (string) file_get_contents($path);
    }
}
