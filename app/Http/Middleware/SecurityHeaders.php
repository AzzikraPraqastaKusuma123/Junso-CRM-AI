<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        // Lewat HTTPS (domain/ngrok), cookie sesi & XSRF wajib "Secure" agar tidak
        // pernah terkirim lewat koneksi http polos. Nilai .env tetap dihormati bila diisi.
        if ($request->isSecure() && config('session.secure') === null) {
            config(['session.secure' => true]);
        }

        $response = $next($request);

        $headers = $response->headers;
        // Form publik affiliate tidak boleh dibingkai situs mana pun (anti phishing/clickjacking).
        $headers->set('X-Frame-Options', $request->is('f/*') ? 'DENY' : 'SAMEORIGIN');
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        // Kamera dan lokasi hanya untuk situs ini sendiri, dipakai scan resi dan halaman Absensi.
        $headers->set('Permissions-Policy', 'camera=(self), microphone=(), geolocation=(self), payment=(), usb=()');
        $headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        // CSP minimal yang tidak mengganggu Vite/Inertia: blok plugin, <base> palsu, dan pembingkaian situs lain.
        // Halaman yang sudah punya CSP lebih ketat (form publik) tidak ditimpa.
        if (! $headers->has('Content-Security-Policy')) {
            $headers->set('Content-Security-Policy', "object-src 'none'; base-uri 'self'; frame-ancestors 'self'");
        }
        // Jangan umumkan versi PHP ke penyerang.
        $headers->remove('X-Powered-By');
        header_remove('X-Powered-By');

        if ($request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        // Halaman berisi data bisnis tidak boleh disimpan cache browser/proxy (mis. komputer bersama).
        $isFile = $response instanceof BinaryFileResponse || $response instanceof StreamedResponse;
        if ($request->user() !== null && ! $isFile && ! $request->is('build/*', 'icons/*')) {
            $headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
