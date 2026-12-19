<?php

namespace App\Http\Controllers;

use App\Services\AppRunLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Halaman & endpoint live Log Run Aplikasi (khusus Administrator):
 * menampilkan log runtime laravel.log, status server/DB/scheduler, dan proses latar belakang secara real-time.
 */
class AdminRunLogController extends Controller
{
    public function index(Request $request, AppRunLogService $logs): Response
    {
        $filters = $this->extractFilters($request);

        return Inertia::render('admin/run-logs', [
            'snapshot' => $logs->buildSnapshot(
                level: $filters['level'],
                env: $filters['env'],
                search: $filters['search'],
                file: $filters['file'],
            ),
            'filters' => $filters,
        ]);
    }

    public function live(Request $request, AppRunLogService $logs): JsonResponse
    {
        $filters = $this->extractFilters($request);

        return response()->json(
            $logs->buildSnapshot(
                level: $filters['level'],
                env: $filters['env'],
                search: $filters['search'],
                file: $filters['file'],
            ),
        );
    }

    public function clear(Request $request, AppRunLogService $logs): RedirectResponse
    {
        $file = $request->input('file');
        $actor = (string) ($request->user()?->name ?? 'Administrator');
        $res = $logs->clearLog(is_string($file) ? $file : null, $actor);

        return back()->with($res['ok'] ? 'success' : 'error', (string) $res['message']);
    }

    public function download(Request $request, AppRunLogService $logs): HttpResponse
    {
        $file = $request->query('file');
        $payload = $logs->sanitizedDownloadContent(is_string($file) ? $file : null);
        abort_if($payload === null, 404, 'File log tidak ditemukan.');

        return response($payload['content'], 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$payload['filename'].'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @return array{level: string, env: string, search: string, file: string}
     */
    private function extractFilters(Request $request): array
    {
        $level = (string) $request->query('level', 'all');
        if (! in_array($level, ['all', 'error', 'warning', 'info', 'debug'], true)) {
            $level = 'all';
        }

        $env = (string) $request->query('env', 'runtime');
        if (! in_array($env, ['runtime', 'all', 'production', 'local', 'testing'], true)) {
            $env = 'runtime';
        }

        return [
            'level' => $level,
            'env' => $env,
            'search' => trim((string) $request->query('search', '')),
            'file' => trim((string) $request->query('file', '')),
        ];
    }
}
