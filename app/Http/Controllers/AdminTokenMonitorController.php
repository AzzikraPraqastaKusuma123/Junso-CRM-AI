<?php

namespace App\Http\Controllers;

use App\Services\DatabaseBackupService;
use App\Services\SystemDiagnosticsService;
use App\Services\TokenMonitorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Monitor durasi token OAuth marketplace, pemakaian token AI riil,
 * diagnostik jalur koneksi 1-klik, & manajemen backup database (khusus Administrator).
 */
class AdminTokenMonitorController extends Controller
{
    public function index(
        Request $request,
        TokenMonitorService $monitor,
        SystemDiagnosticsService $diagnostics,
        DatabaseBackupService $backups,
    ): Response {
        $days = in_array((int) $request->query('days', 30), [7, 14, 30, 90], true)
            ? (int) $request->query('days', 30)
            : 30;

        return Inertia::render('admin/tokens', [
            'monitor' => $monitor->buildOverview($days),
            'diagnostics' => $diagnostics->lastRun(),
            'backups' => $backups->listBackups(),
        ]);
    }

    public function live(
        Request $request,
        TokenMonitorService $monitor,
        SystemDiagnosticsService $diagnostics,
        DatabaseBackupService $backups,
    ): JsonResponse {
        $days = in_array((int) $request->query('days', 30), [7, 14, 30, 90], true)
            ? (int) $request->query('days', 30)
            : 30;

        return response()->json([
            ...$monitor->buildOverview($days),
            'diagnostics' => $diagnostics->lastRun(),
            'backups' => $backups->listBackups(),
        ]);
    }

    public function checkAi(Request $request, TokenMonitorService $monitor): RedirectResponse
    {
        $res = $monitor->checkAiLive($request->user()?->id);

        return back()->with($res['ok'] ? 'success' : 'error', (string) ($res['message'] ?? 'Pemeriksaan AI selesai.'));
    }

    public function runDiagnostics(Request $request, SystemDiagnosticsService $diagnostics): RedirectResponse
    {
        $res = $diagnostics->runAll($request->user()?->id);
        $s = $res['summary'];
        $msg = "Diagnostik selesai: {$s['ok']} normal, {$s['warn']} peringatan, {$s['error']} error dari {$s['total']} jalur.";

        return back()->with($s['error'] > 0 ? 'error' : 'success', $msg);
    }

    public function createBackup(DatabaseBackupService $backups): RedirectResponse
    {
        try {
            $res = $backups->createBackup();
            $kb = number_format($res['size_bytes'] / 1024, 1, ',', '.');

            return back()->with('success', "Backup {$res['filename']} selesai ({$res['tables_count']} tabel · {$res['rows_count']} baris · {$kb} KB).");
        } catch (Throwable $e) {
            return back()->with('error', 'Gagal membuat backup database: '.$e->getMessage());
        }
    }

    public function downloadBackup(string $filename, DatabaseBackupService $backups): BinaryFileResponse
    {
        $path = $backups->resolveBackupPath($filename);
        abort_if($path === null, 404, 'File backup tidak ditemukan.');

        $lower = strtolower($filename);
        $contentType = str_ends_with($lower, '.zip')
            ? 'application/zip'
            : (str_ends_with($lower, '.sql') ? 'application/sql' : 'application/gzip');

        return response()->download($path, $filename, [
            'Content-Type' => $contentType,
        ]);
    }

    public function deleteBackup(string $filename, DatabaseBackupService $backups): RedirectResponse
    {
        if (! $backups->deleteBackup($filename)) {
            return back()->with('error', 'File backup tidak ditemukan atau nama tidak valid.');
        }

        return back()->with('success', "File backup {$filename} telah dihapus.");
    }
}
