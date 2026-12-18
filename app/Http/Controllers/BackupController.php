<?php

namespace App\Http\Controllers;

use App\Services\DatabaseBackupService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Halaman Backup Data khusus Administrator: backup database dan backup lengkap
 * (database + file unggahan) untuk diunduh atau dipindah ke hosting.
 */
class BackupController extends Controller
{
    public function index(DatabaseBackupService $backups): Response
    {
        return Inertia::render('admin/backups', [
            'backups' => array_map(fn (array $b): array => [
                ...$b,
                'type' => str_ends_with($b['filename'], '.zip')
                    ? 'lengkap'
                    : (str_ends_with($b['filename'], '.sql') ? 'sql' : 'database'),
            ], $backups->listBackups()),
            'schedule' => '02:30 WIB setiap hari',
            'keepDays' => 14,
        ]);
    }

    public function store(Request $request, DatabaseBackupService $backups): RedirectResponse
    {
        $type = $request->validate(['type' => ['required', 'in:database,sql,lengkap']])['type'];

        try {
            if ($type === 'lengkap') {
                $res = $backups->createFullBackup();
                $mb = number_format($res['size_bytes'] / 1048576, 2, ',', '.');

                return back()->with('success', "Backup lengkap selesai: database dan {$res['files_count']} file unggahan, ukuran {$mb} MB.");
            }

            $res = $backups->createBackup(compress: $type === 'database');
            $kb = number_format($res['size_bytes'] / 1024, 1, ',', '.');
            $label = $type === 'sql' ? 'Backup SQL' : 'Backup database';

            return back()->with('success', "{$label} selesai: {$res['tables_count']} tabel, {$res['rows_count']} baris, ukuran {$kb} KB.");
        } catch (Throwable $e) {
            Log::error('Backup gagal', ['type' => $type, 'error' => $e->getMessage()]);

            return back()->with('error', 'Backup gagal dibuat. Periksa ruang disk server lalu coba lagi.');
        }
    }

    public function download(string $filename, DatabaseBackupService $backups): BinaryFileResponse
    {
        $path = $backups->resolveBackupPath($filename);
        abort_if($path === null, 404, 'File backup tidak ditemukan.');

        return response()->download($path, $filename, [
            'Content-Type' => str_ends_with($filename, '.zip')
                ? 'application/zip'
                : (str_ends_with($filename, '.sql') ? 'application/sql' : 'application/gzip'),
        ]);
    }

    public function destroy(string $filename, DatabaseBackupService $backups): RedirectResponse
    {
        if (! $backups->deleteBackup($filename)) {
            return back()->with('error', 'File backup tidak ditemukan.');
        }

        return back()->with('success', "File {$filename} dihapus.");
    }
}
