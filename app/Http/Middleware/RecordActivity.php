<?php

namespace App\Http\Middleware;

use App\Services\ActivityService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Mencatat perubahan data yang berhasil sebagai notifikasi untuk pengguna lain. */
class RecordActivity
{
    public function __construct(private ActivityService $activity) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->isMethodSafe() || $response->getStatusCode() >= 400) {
            return $response;
        }

        // Validasi gagal / izin ditolak / error: tidak ada data yang berubah.
        $flashed = $request->hasSession() ? (array) $request->session()->get('_flash.new', []) : [];
        if (array_intersect($flashed, ['errors', 'error', 'access_required']) !== []) {
            return $response;
        }

        $this->activity->recordFromRequest($request);

        return $response;
    }
}
