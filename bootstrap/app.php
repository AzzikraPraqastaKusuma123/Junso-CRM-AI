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
use Illuminate\Support\Facades\Route;
use Inertia\EncryptHistoryMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: [
            __DIR__.'/../routes/web.php',
            // Posting otomatis Content Planner ke Instagram, Facebook, dan TikTok.
            __DIR__.'/../routes/social.php',
            // Aplikasi HP NOT Junso: chat NOT dan notifikasi.
            __DIR__.'/../routes/not-app.php',
            // Tombol Studio Editor AI di menu CRM dan AI Marketing.
            __DIR__.'/../routes/editor.php',
            // Studio Editor AI di dalam CRM, halaman sendiri di /studio.
            __DIR__.'/../routes/studio.php',
            // Absensi kehadiran karyawan dengan zona GPS dan foto AI.
            __DIR__.'/../routes/attendance.php',
            // Analisis Link konten video di AI Marketing.
            __DIR__.'/../routes/content-analysis.php',
        ],
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Connector Claude Desktop di /studio/mcp: tanpa sesi dan cookie, memakai kunci di header.
        then: function (): void {
            Route::group([], __DIR__.'/../routes/studio-mcp.php');
        },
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
        ]);

        $middleware->web(prepend: [
            EnforcePublicFormHostIsolation::class,
        ]);

        $middleware->web(append: [
            SuperReadOnly::class,
            LockAffiliateFormVisitor::class,
            SecurityHeaders::class,
            HandleInertiaRequests::class,
            // Riwayat halaman dienkripsi supaya tombol Kembali setelah ganti akun tidak menampilkan data akun sebelumnya.
            EncryptHistoryMiddleware::class,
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

        $exceptions->respond(function (\Symfony\Component\HttpFoundation\Response $response, \Throwable $exception, Request $request) {
            $status = $response->getStatusCode();

            if ($status === 419 && $request->header('X-Inertia')) {
                return back()->with('error', 'Sesi formulir kedaluwarsa. Halaman sudah disegarkan, silakan kirim ulang.');
            }

            if (! app()->runningUnitTests()
                && ! config('app.debug')
                && ! $request->expectsJson()
                && in_array($status, [403, 404, 429, 500, 503], true)
                && ! $request->is('api/*')
                && ! $request->is('studio/mcp*')) {
                return \Inertia\Inertia::render('error', [
                    'status' => $status,
                    'message' => $status === 403 ? ($exception->getMessage() ?: null) : null,
                ])->toResponse($request)->setStatusCode($status);
            }

            return $response;
        });
    })->create();
