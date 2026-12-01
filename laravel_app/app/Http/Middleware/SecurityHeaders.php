<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Header keamanan (defense-in-depth). Header dasar selalu dipasang;
 * Content-Security-Policy hanya di produksi agar tidak mengganggu Vite/HMR
 * saat pengembangan lokal.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        // Nonce per-request dibuat SEBELUM view dirender, lalu dibagikan ke Blade
        // agar skrip inline (analytics, brand name) bisa ditandai sah tanpa
        // 'unsafe-inline'. Selalu dibagikan; header CSP hanya dipasang di produksi.
        $nonce = base64_encode(random_bytes(16));
        app()->instance('csp.nonce', $nonce);
        view()->share('cspNonce', $nonce);

        $response = $next($request);

        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'geolocation=(), microphone=(), camera=(), interest-cohort=()');

        if (app()->isProduction()) {
            $response->headers->set('Content-Security-Policy', $this->contentSecurityPolicy($nonce));
        }

        return $response;
    }

    /**
     * CSP yang menyesuaikan sumber daya yang dipakai aplikasi: aset sendiri,
     * font Bunny, serta GA4 & Meta Pixel (bila diaktifkan). Skrip inline
     * diizinkan lewat nonce per-request (bukan 'unsafe-inline') agar XSS
     * injeksi skrip tetap terblokir. Style inline tetap perlu 'unsafe-inline'
     * (atribut style React/Vite).
     */
    private function contentSecurityPolicy(string $nonce): string
    {
        return implode('; ', [
            "default-src 'self'",
            "base-uri 'self'",
            "script-src 'self' 'nonce-{$nonce}' https://www.googletagmanager.com https://connect.facebook.net",
            "style-src 'self' 'unsafe-inline' https://fonts.bunny.net",
            'font-src \'self\' https://fonts.bunny.net data:',
            'img-src \'self\' data: https:',
            "connect-src 'self' https://www.google-analytics.com https://*.google-analytics.com https://*.facebook.com",
            "frame-ancestors 'self'",
            "form-action 'self'",
            "object-src 'none'",
        ]);
    }
}
