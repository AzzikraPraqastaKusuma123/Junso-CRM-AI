<?php

use App\Http\Middleware\EnforcePublicFormHostIsolation;
use App\Http\Middleware\EnsureUserHasPermission;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LockAffiliateFormVisitor;
use App\Http\Middleware\RecordActivity;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SuperReadOnly;
use App\Http\Middleware\ThrottlePerRoute;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: [
            __DIR__.'/../routes/web.php',
            // Posting otomatis Content Planner ke Instagram, Facebook, dan TikTok.
            __DIR__.'/../routes/social.php',
            // Aplikasi HP NOT Junso: chat NOT dan notifikasi.
            __DIR__.'/../routes/not-app.php',
            // Studio Editor AI di edit.junso.id: tiket masuk dan tukar tiket.
            __DIR__.'/../routes/editor.php',
        ],
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Percayai reverse proxy lokal/internal hosting (atau daftar IP/CIDR dari TRUSTED_PROXIES di .env)
        // agar header X-Forwarded-For tidak bisa dipalsukan langsung dari klien luar.
        $rawProxies = trim((string) env('TRUSTED_PROXIES', ''));
        $trustedProxies = $rawProxies === '*'
            ? '*'
            : ($rawProxies !== ''
                ? array_values(array_filter(array_map('trim', explode(',', $rawProxies))))
                : ['127.0.0.1', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16']);

        $middleware->trustProxies(
            at: $trustedProxies,
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );

        // Tautan unduh APK langsung yang dibuka tamu diarahkan ke halaman khusus unduh aplikasi, bukan ke login.
        $middleware->redirectGuestsTo(fn (Request $request): string => $request->is('app/android/download') ? '/unduh-aplikasi' : route('login'));

        $middleware->validateCsrfTokens(except: [
            'webhooks/junso',
            'webhooks/junso/*',
            'webhooks/shopee',
            'webhooks/tiktok',
            'webhooks/wa',
            'api/editor/*',
        ]);

        $middleware->web(prepend: [
            EnforcePublicFormHostIsolation::class,
        ]);

        $middleware->web(append: [
            SuperReadOnly::class,
            LockAffiliateFormVisitor::class,
            SecurityHeaders::class,
            HandleInertiaRequests::class,
            RecordActivity::class,
        ]);

        // Pastikan kunci pengunjung form affiliate berjalan sebelum middleware auth
        // agar tamu yang mencoba membuka /owner atau /admin langsung dikembalikan ke form tanpa melihat redirect /login.
        $middleware->prependToPriorityList(
            AuthenticatesRequests::class,
            LockAffiliateFormVisitor::class,
        );

        $middleware->alias([
            'role' => EnsureUserHasRole::class,
            'permission' => EnsureUserHasPermission::class,
            // Setiap rute punya penghitung batas permintaan sendiri, lihat ThrottlePerRoute.
            'throttle' => ThrottlePerRoute::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
