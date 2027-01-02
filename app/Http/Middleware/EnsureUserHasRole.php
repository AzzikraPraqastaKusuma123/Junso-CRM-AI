<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserHasRole
{
    public function handle(Request $request, Closure $next, string ...$allowedRoles): Response
    {
        $wantsJson = $request->expectsJson() && ! $request->header('X-Inertia');
        $user = $request->user();
        if ($user === null) {
            return redirect()->route('login');
        }

        // Pastikan status aktif dan role selalu sinkron dengan database (mencegah akses sisa sesi saat akun dinonaktifkan/diturunkan).
        $fresh = $user->exists ? $user->fresh() : $user;
        if ($fresh === null || ! $fresh->is_active) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()
                ->route('login')
                ->withErrors(['email' => 'Akun Anda sedang dinonaktifkan oleh Administrator.']);
        }

        if ($allowedRoles !== [] && ! in_array($fresh->userRole()->value, $allowedRoles, true)) {
            if ($wantsJson) {
                return response()->json(['message' => 'Akses ditolak: role akun Anda tidak memiliki izin untuk halaman ini.'], 403);
            }

            abort(403, 'Akses ditolak: role akun Anda tidak memiliki izin untuk halaman ini.');
        }

        return $next($request);
    }
}
