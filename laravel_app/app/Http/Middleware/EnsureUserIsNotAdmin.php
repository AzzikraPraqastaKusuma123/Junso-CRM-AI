<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsNotAdmin
{
    /**
     * Cegah akun admin berbelanja (tambah keranjang & checkout). Admin adalah
     * pengelola toko, bukan pembeli. Jaring pengaman; UI juga menyembunyikan
     * tombol belanja untuk admin.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->is_admin) {
            abort(403, 'Akun admin tidak dapat berbelanja. Gunakan akun pelanggan untuk memesan.');
        }

        return $next($request);
    }
}
