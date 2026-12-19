<?php

namespace App\Console\Commands\Super;

use App\Services\DatabaseBackupService;
use Illuminate\Support\Facades\DB;

/**
 * Hapus SELURUH data aplikasi. Langkah pengaman, berurutan:
 *   1. minta kunci superadmin,
 *   2. tolak keras bila koneksi mengarah ke database toko,
 *   3. buat cadangan otomatis lebih dulu (kecuali --no-backup),
 *   4. minta diketik ulang kalimat penegasan.
 * Struktur tabel dibiarkan utuh (hanya isinya yang dikosongkan), sehingga
 * aplikasi tetap bisa dipakai setelah data dibuat ulang.
 */
class SuperWipeCommand extends SuperCommand
{
    protected $signature = 'super:wipe {--no-backup : Lewati cadangan otomatis (tidak disarankan)}';

    protected $description = 'Hapus semua data aplikasi (dengan cadangan otomatis)';

    public function handle(DatabaseBackupService $backup): int
    {
        $this->banner('Hapus Semua Data');

        if (! $this->unlock()) {
            return self::FAILURE;
        }

        $vault = $this->vault();
        $vault->assertNotStoreDatabase();

        $this->newLine();
        $this->components->alert('PERINGATAN: ini menghapus SEMUA data di database "'.$vault->currentDatabaseName().'"');

        if (! $this->option('no-backup')) {
            $result = null;
            $this->components->task('Membuat cadangan pengaman lebih dulu', function () use ($backup, &$result): void {
                $result = $backup->createBackup();
            });
            $vault->audit('CADANGAN_SEBELUM_HAPUS', "file={$result['filename']}");
            $this->components->info("Cadangan tersimpan: {$result['filename']}");
        }

        if (strtoupper(trim((string) $this->ask('Ketik HAPUS SEMUA DATA untuk melanjutkan'))) !== 'HAPUS SEMUA DATA') {
            $this->components->warn('Dibatalkan.');

            return self::FAILURE;
        }

        if (! $this->confirmSecond()) {
            return self::FAILURE;
        }

        $driver = DB::getDriverName();
        $grammar = DB::getQueryGrammar();
        $tables = array_values(array_filter(
            $this->listTables($driver),
            static fn (string $t): bool => $t !== 'migrations',
        ));

        if ($driver === 'mysql') {
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
        }

        $wiped = 0;
        foreach ($tables as $table) {
            if ($driver === 'sqlite') {
                DB::table($table)->delete();
            } else {
                DB::statement('TRUNCATE TABLE '.$grammar->wrapTable($table));
            }
            $wiped++;
        }

        if ($driver === 'mysql') {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        $vault->audit('HAPUS_SEMUA_DATA', "tabel_dikosongkan={$wiped}");
        $this->newLine();
        $this->components->info("Selesai. {$wiped} tabel dikosongkan. Tidak ada pengguna tersisa; buat ulang data lewat seeder atau pembuatan akun.");

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function listTables(string $driver): array
    {
        if ($driver === 'sqlite') {
            return array_map(
                static fn (object $r): string => (string) $r->name,
                DB::select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'"),
            );
        }

        return array_map(
            static fn (object $r): string => (string) array_values((array) $r)[0],
            DB::select('SHOW TABLES'),
        );
    }
}
