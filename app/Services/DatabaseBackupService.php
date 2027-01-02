<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use ZipArchive;

/**
 * Backup database SQL terkompresi (.sql.gz) berbasis PHP murni (berjalan di MySQL
 * maupun SQLite tanpa bergantung binary mysqldump di PATH), lengkap dengan retensi otomatis.
 */
class DatabaseBackupService
{
    public const FILE_PATTERN = '/^junso-(backup-\d{8}-\d{6}\.sql(?:\.gz)?|lengkap-\d{8}-\d{6}\.zip)$/';

    /** Tabel sementara: strukturnya ikut, isinya tidak perlu dipindah. */
    private const SKIP_DATA_TABLES = ['cache', 'cache_locks', 'sessions'];

    public function directory(): string
    {
        $dir = storage_path('app/private/backups');
        if (! File::isDirectory($dir)) {
            File::makeDirectory($dir, 0755, true);
        }

        return $dir;
    }

    /**
     * @return array{filename: string, size_bytes: int, tables_count: int, rows_count: int, created_at: string}
     */
    public function createBackup(bool $compress = true): array
    {
        $ext = $compress ? '.sql.gz' : '.sql';
        $filename = 'junso-backup-'.now('Asia/Jakarta')->format('Ymd-His').$ext;
        $fullPath = $this->directory().DIRECTORY_SEPARATOR.$filename;
        $handle = $compress ? gzopen($fullPath, 'wb9') : fopen($fullPath, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Gagal membuka file backup untuk ditulis.');
        }

        $write = static function (string $chunk) use ($handle, $compress): void {
            if ($compress) {
                gzwrite($handle, $chunk);
            } else {
                fwrite($handle, $chunk);
            }
        };

        $driver = DB::getDriverName();
        $pdo = DB::connection()->getPdo();
        $tables = $this->listTables($driver);
        $tablesCount = 0;
        $rowsCount = 0;

        try {
            $write("-- Junso CRM AI Database Backup\n");
            $write('-- Generated: '.now('Asia/Jakarta')->toIso8601String()."\n");
            $write("-- Driver: {$driver}\n\n");
            if ($driver === 'mysql') {
                $write("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");
            }

            foreach ($tables as $table) {
                $tablesCount++;
                $quotedTable = $this->quoteIdentifier($table, $driver);
                $write("-- Table: {$table}\n");

                if ($driver === 'mysql') {
                    $create = DB::select("SHOW CREATE TABLE {$quotedTable}");
                    $createSql = $create[0]->{'Create Table'} ?? null;
                    if (is_string($createSql)) {
                        $write("DROP TABLE IF EXISTS {$quotedTable};\n{$createSql};\n\n");
                    }
                } elseif ($driver === 'sqlite') {
                    $create = DB::selectOne('SELECT sql FROM sqlite_master WHERE type = ? AND name = ?', ['table', $table]);
                    if (isset($create->sql) && is_string($create->sql)) {
                        $write("DROP TABLE IF EXISTS {$quotedTable};\n{$create->sql};\n\n");
                    }
                }

                if (in_array($table, self::SKIP_DATA_TABLES, true)) {
                    $write("\n");

                    continue;
                }

                // Stream per 250 baris dengan urutan tetap agar tidak ada baris terlewat/terduplikasi.
                $orderColumn = Schema::hasColumn($table, 'id') ? 'id' : (Schema::getColumnListing($table)[0] ?? null);
                $offset = 0;
                $chunkSize = 250;
                while (true) {
                    $rows = DB::table($table)
                        ->when($orderColumn !== null, fn ($q) => $q->orderBy($orderColumn))
                        ->offset($offset)->limit($chunkSize)->get();
                    if ($rows->isEmpty()) {
                        break;
                    }
                    foreach ($rows as $row) {
                        $arr = (array) $row;
                        $cols = implode(', ', array_map(fn (string $c): string => $this->quoteIdentifier($c, $driver), array_keys($arr)));
                        $vals = implode(', ', array_map(function (mixed $v) use ($pdo): string {
                            if ($v === null) {
                                return 'NULL';
                            }
                            if (is_int($v) || is_float($v)) {
                                return (string) $v;
                            }
                            if (is_bool($v)) {
                                return $v ? '1' : '0';
                            }

                            return $pdo->quote((string) $v);
                        }, array_values($arr)));
                        $write("INSERT INTO {$quotedTable} ({$cols}) VALUES ({$vals});\n");
                        $rowsCount++;
                    }
                    $offset += $chunkSize;
                }
                $write("\n");
            }

            if ($driver === 'mysql') {
                $write("SET FOREIGN_KEY_CHECKS=1;\n");
            }
        } finally {
            if ($compress) {
                gzclose($handle);
            } else {
                fclose($handle);
            }
        }

        $this->pruneOld(14);

        return [
            'filename' => $filename,
            'size_bytes' => (int) File::size($fullPath),
            'tables_count' => $tablesCount,
            'rows_count' => $rowsCount,
            'created_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @return list<array{filename: string, size_bytes: int, created_at: string}>
     */
    public function listBackups(): array
    {
        $dir = $this->directory();
        $out = [];

        foreach (File::files($dir) as $file) {
            $name = $file->getFilename();
            if (preg_match(self::FILE_PATTERN, $name) !== 1) {
                continue;
            }
            $out[] = [
                'filename' => $name,
                'size_bytes' => (int) $file->getSize(),
                'created_at' => date(DATE_ATOM, (int) $file->getMTime()),
            ];
        }

        usort($out, fn (array $a, array $b): int => strcmp($b['filename'], $a['filename']));

        return $out;
    }

    /**
     * Backup Lengkap untuk pindah hosting: database (.sql.gz) + semua file unggahan
     * (foto profil, lampiran NOT, file chat asisten) dalam satu ZIP.
     * APP_KEY sengaja TIDAK disertakan; simpan terpisah di tempat aman.
     *
     * @return array{filename: string, size_bytes: int, files_count: int, database: string, created_at: string}
     */
    public function createFullBackup(): array
    {
        $db = $this->createBackup();
        $filename = 'junso-lengkap-'.now('Asia/Jakarta')->format('Ymd-His').'.zip';
        $fullPath = $this->directory().DIRECTORY_SEPARATOR.$filename;

        $zip = new ZipArchive;
        if ($zip->open($fullPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Gagal membuat file ZIP backup lengkap.');
        }

        $zip->addFile($this->directory().DIRECTORY_SEPARATOR.$db['filename'], 'database/'.$db['filename']);

        $filesCount = 0;
        $roots = [
            'files/private' => storage_path('app/private'),
            'files/public' => storage_path('app/public'),
        ];
        foreach ($roots as $prefix => $root) {
            if (! File::isDirectory($root)) {
                continue;
            }
            foreach (File::allFiles($root) as $file) {
                $relative = str_replace(DIRECTORY_SEPARATOR, '/', $file->getRelativePathname());
                // Kecualikan folder backup, APK besar, dan video sementara agar backup web tidak timeout di Hostinger.
                if ($prefix === 'files/private' && preg_match('#^(backups|android-releases|ai-marketing-videos|social-uploads|social-videos|upload-tmp|studio-media|studio-gambar)/#', $relative) === 1) {
                    continue;
                }
                if ($file->getFilename() === '.gitignore') {
                    continue;
                }
                $zip->addFile($file->getPathname(), $prefix.'/'.$relative);
                $filesCount++;
            }
        }

        $zip->addFromString('PETUNJUK-PEMULIHAN.txt', implode("\n", [
            'BACKUP LENGKAP JUNSO CRM',
            'Dibuat: '.now('Asia/Jakarta')->format('d-m-Y H:i').' WIB',
            '',
            '1. Database: impor database/'.$db['filename'].' lewat phpMyAdmin (menu Import) ke database kosong di hosting.',
            '2. File unggahan: salin isi files/private ke storage/app/private, dan files/public ke storage/app/public di hosting.',
            '3. Pakai APP_KEY yang SAMA dengan server lama di file .env hosting. Tanpa APP_KEY yang sama, kunci API tersimpan tidak bisa dibuka.',
            '4. Jalankan: php artisan migrate --force lalu php artisan storage:link',
        ]));
        $zip->close();

        return [
            'filename' => $filename,
            'size_bytes' => (int) File::size($fullPath),
            'files_count' => $filesCount,
            'database' => $db['filename'],
            'created_at' => now()->toIso8601String(),
        ];
    }

    public function resolveBackupPath(string $filename): ?string
    {
        if (preg_match(self::FILE_PATTERN, $filename) !== 1) {
            return null;
        }
        $path = $this->directory().DIRECTORY_SEPARATOR.$filename;

        return File::exists($path) ? $path : null;
    }

    public function deleteBackup(string $filename): bool
    {
        $path = $this->resolveBackupPath($filename);
        if ($path === null) {
            return false;
        }

        return File::delete($path);
    }

    public function pruneOld(int $keepDays = 14): int
    {
        $cutoff = now()->subDays(max(1, $keepDays))->timestamp;
        $deleted = 0;

        foreach (File::files($this->directory()) as $file) {
            if (preg_match(self::FILE_PATTERN, $file->getFilename()) !== 1) {
                continue;
            }
            if ($file->getMTime() < $cutoff && File::delete($file->getPathname())) {
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * @return list<string>
     */
    private function listTables(string $driver): array
    {
        if ($driver === 'mysql') {
            return array_values(array_map(
                fn ($row): string => (string) array_values((array) $row)[0],
                DB::select('SHOW TABLES')
            ));
        }

        if ($driver === 'sqlite') {
            return array_values(array_filter(
                array_map(fn ($row): string => (string) $row->name, DB::select("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name")),
                fn (string $name): bool => ! str_starts_with($name, 'sqlite_')
            ));
        }

        return [];
    }

    private function quoteIdentifier(string $name, string $driver): string
    {
        return $driver === 'mysql' ? '`'.str_replace('`', '``', $name).'`' : '"'.str_replace('"', '""', $name).'"';
    }
}
