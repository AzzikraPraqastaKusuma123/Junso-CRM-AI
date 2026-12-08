<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pengunci sesi khusus pengunjung halaman formulir publik affiliate (`/f/{slug}`).
 *
 * - Jika pengunjung TAMU (belum login staf CRM) membuka `/f/{slug}`, browser tersebut
 *   dikunci dengan cookie HttpOnly terenkripsi `junso_affiliate_form_lock`.
 * - Jika pengunjung tersebut kemudian mencoba menghapus URL untuk membuka `/`,
 *   `/login`, `/owner`, `/admin`, `/karyawan`, atau halaman dashboard CRM mana pun,
 *   aksesnya langsung ditolak dan dikembalikan ke formulir affiliate saja.
 * - Staf CRM yang SUDAH login (`$request->user() !== null`) tidak diberi cookie kunci
 *   sehingga tetap bisa meninjau halaman publik tanpa kehilangan akses dashboard.
 */
class LockAffiliateFormVisitor
{
    public const COOKIE_NAME = 'junso_affiliate_form_lock';

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('webhooks/*', 't/*', 'build/*', 'icons/*', 'favicon*', 'up')) {
            return $next($request);
        }

        // Pengunjung tamu membuka atau mengirim formulir publik affiliate -> kunci browser ke mode form.
        if ($request->is('f/*')) {
            $response = $next($request);

            if ($request->user() === null) {
                $slug = (string) ($request->route('slug') ?? 'affiliate-junso');
                if (preg_match('/^[a-z0-9-]+$/', $slug) !== 1) {
                    $slug = 'affiliate-junso';
                }

                $response->headers->setCookie(
                    cookie(
                        name: self::COOKIE_NAME,
                        value: $slug,
                        minutes: 720,
                        path: '/',
                        domain: null,
                        secure: $request->isSecure() || strtolower((string) $request->headers->get('X-Forwarded-Proto')) === 'https',
                        httpOnly: true,
                        raw: false,
                        sameSite: 'lax',
                    )
                );
            }

            return $response;
        }

        // Jika pengunjung tamu membawa cookie kunci form lalu mencoba membuka /login atau dashboard CRM -> blokir!
        $lockedSlug = trim((string) $request->cookie(self::COOKIE_NAME, ''));
        if ($request->user() === null && $lockedSlug !== '') {
            if ($request->expectsJson() || $request->header('X-Inertia')) {
                abort(404);
            }

            $safeSlug = preg_match('/^[a-z0-9-]+$/', $lockedSlug) === 1
                ? $lockedSlug
                : 'affiliate-junso';

            return redirect('/f/'.$safeSlug)
                ->header('X-Robots-Tag', 'noindex, nofollow, noarchive');
        }

        return $next($request);
    }
}
