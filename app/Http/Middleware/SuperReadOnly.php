<?php

namespace App\Http\Middleware;

use App\Support\SuperAdmin\Vault;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mode baca-saja superadmin.
 *
 * Saat penanda baca-saja aktif (disetel lewat `php artisan super:readonly`),
 * semua permintaan yang mengubah data (POST, PUT, PATCH, DELETE) ditolak,
 * sedangkan membaca halaman (GET) tetap jalan. Pilihan di tengah antara aplikasi
 * terbuka penuh dan tertutup total. Dimatikan lewat `php artisan super:write`.
 *
 * Jalur yang tetap diizinkan: login, logout, bantuan login, dan webhook, supaya
 * pemilik tetap bisa masuk dan integrasi luar tidak error beruntun.
 */
class SuperReadOnly
{
    /** Jalur yang tetap boleh menulis walau mode baca-saja aktif. */
    private const ALLOW = [
        'login',
        'login/help',
        'logout',
        'webhooks/*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe()) {
            return $next($request);
        }

        $vault = app(Vault::class);
        if (! $vault->isReadOnly()) {
            return $next($request);
        }

        foreach (self::ALLOW as $pattern) {
            if ($request->is($pattern)) {
                return $next($request);
            }
        }

        $note = $vault->readOnlyNote();

        if ($request->expectsJson()) {
            return response()->json(['message' => $note], Response::HTTP_LOCKED);
        }

        return back()->withErrors(['superadmin' => $note]);
    }
}
