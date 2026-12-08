<?php

namespace App\Http\Middleware;

use App\Enums\Permission;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mengubah data butuh izin dari Administrator. Bila belum punya, pengguna
 * diarahkan kembali dengan tawaran "Minta akses".
 */
class EnsureUserHasPermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $perm = Permission::from($permission);
        $user = $request->user();

        if ($user !== null && $user->hasPermission($perm)) {
            return $next($request);
        }

        $message = "Anda belum punya izin \"{$perm->label()}\". Minta akses ke Administrator terlebih dahulu.";

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => $message,
                'permission' => $perm->value,
                'access_required' => true,
            ], 403);
        }

        return back()
            ->with('error', $message)
            ->with('access_required', $perm->value);
    }
}
