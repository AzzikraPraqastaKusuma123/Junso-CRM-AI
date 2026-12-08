<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Backup database SQL terkompresi (.sql.gz) berbasis PHP murni (berjalan di MySQL
 * maupun SQLite tanpa bergantung binary mysqldump di PATH), lengkap dengan retensi otomatis.
 */
class DatabaseBackupService
{
    public const FILE_PATTERN = '/^junso-backup-\d{8}-\d{6}\.sql\.gz$/';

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
    public function createBackup(): array
    {
        $filename = 'junso-backup-'.now('Asia/Jakarta')->format('Ymd-His').'.sql.gz';
        $fullPath = $this->directory().DIRECTORY_SEPARATOR.$filename;
        $gz = gzopen($fullPath, 'wb9');
        if ($gz === false) {
            throw new RuntimeException('Gagal membuka file backup untuk ditulis.');
        }

        $driver = DB::getDriverName();
        $pdo = DB::connection()->getPdo();
        $tables = $this->listTables($driver);
        $tablesCount = 0;
        $rowsCount = 0;

        try {
            gzwrite($gz, "-- Junso CRM AI Database Backup\n");
            gzwrite($gz, '-- Generated: '.now('Asia/Jakarta')->toIso8601String()."\n");
            gzwrite($gz, "-- Driver: {$driver}\n\n");
            if ($driver === 'mysql') {
                gzwrite($gz, "SET FOREIGN_KEY_CHECKS=0;\n\n");
            }

            foreach ($tables as $table) {
                $tablesCount++;
                $quotedTable = $this->quoteIdentifier($table, $driver);
                gzwrite($gz, "-- Table: {$table}\n");

                if ($driver === 'mysql') {
                    $create = DB::select("SHOW CREATE TABLE {$quotedTable}");
                    $createSql = $create[0]->{'Create Table'} ?? null;
                    if (is_string($createSql)) {
                        gzwrite($gz, "DROP TABLE IF EXISTS {$quotedTable};\n{$createSql};\n\n");
                    }
                } elseif ($driver === 'sqlite') {
                    $create = DB::selectOne('SELECT sql FROM sqlite_master WHERE type = ? AND name = ?', ['table', $table]);
                    if (isset($create->sql) && is_string($create->sql)) {
                        gzwrite($gz, "DROP TABLE IF EXISTS {$quotedTable};\n{$create->sql};\n\n");
                    }
                }

                // Stream per 250 baris agar memori tetap hemat untuk tabel log besar.
                $offset = 0;
                $chunkSize = 250;
                while (true) {
                    $rows = DB::table($table)->offset($offset)->limit($chunkSize)->get();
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
                        gzwrite($gz, "INSERT INTO {$quotedTable} ({$cols}) VALUES ({$vals});\n");
                        $rowsCount++;
                    }
                    $offset += $chunkSize;
                }
                gzwrite($gz, "\n");
            }

            if ($driver === 'mysql') {
                gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
            }
        } finally {
            gzclose($gz);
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
