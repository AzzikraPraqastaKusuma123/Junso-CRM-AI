<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Isolasi ketat host formulir publik (jika env PUBLIC_FORM_HOST diaktifkan,
 * mis. form.junso.id). Pada host khusus tersebut, seluruh halaman login dan
 * dashboard CRM diblokir total (404) — hanya halaman `/f/*` & aset statis yang dibuka.
 */
class EnforcePublicFormHostIsolation
{
    public function handle(Request $request, Closure $next): Response
    {
        $configured = strtolower(trim((string) config('services.public_forms.host', '')));
        if ($configured === '') {
            return $next($request);
        }

        $configuredHost = preg_replace('#^https?://#', '', $configured);
        $configuredHost = explode('/', (string) $configuredHost)[0];
        $configuredHost = explode(':', (string) $configuredHost)[0];

        $rawHost = strtolower(explode(':', (string) $request->getHost())[0]);
        $forwardedHost = strtolower(explode(':', trim((string) $request->headers->get('X-Forwarded-Host', '')))[0]);

        if ($configuredHost !== '' && ($rawHost === $configuredHost || ($forwardedHost !== '' && $forwardedHost === $configuredHost))) {
            if ($request->path() === '/') {
                return redirect('/f/affiliate-junso');
            }

            $allowed = $request->is('f/*')
                || $request->is('build/*')
                || $request->is('icons/*')
                || $request->is('favicon*');

            if (! $allowed) {
                abort(404);
            }
        }

        return $next($request);
    }
}
