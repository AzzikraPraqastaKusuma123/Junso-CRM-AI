<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;

/**
 * Setelah login: admin diarahkan ke dashboard admin, pelanggan ke beranda.
 * Tetap menghormati intended URL (mis. lanjut checkout setelah login).
 */
class LoginResponse implements LoginResponseContract
{
    public function toResponse($request): RedirectResponse|JsonResponse
    {
        if ($request->wantsJson()) {
            return new JsonResponse('', 204);
        }

        return redirect()->intended(self::destinationFor($request));
    }

    /** Tujuan default setelah login: admin → dashboard admin, lainnya → beranda. */
    public static function destinationFor(Request $request): string
    {
        return $request->user()?->is_admin
            ? route('admin.dashboard')
            : (string) config('fortify.home');
    }
}
