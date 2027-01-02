<?php

namespace App\Providers;

use App\Support\MetaApiBreaker;
use App\Support\PlatformCallGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // CRM lokal memakai salinan token hosting: tolak panggilan ke akun perusahaan dari sini.
        Http::globalMiddleware(PlatformCallGuard::middleware());
        // Berhenti memanggil Meta dan Threads sementara saat aplikasi diblokir atau batas panggilan hampir habis.
        Http::globalMiddleware(MetaApiBreaker::middleware());

        // Form publik affiliate: cegah spam & tebak kode undangan (per IP, per menit & per hari).
        RateLimiter::for('public-form', fn (Request $request): array => [
            Limit::perMinute(5)->by('pf-m:'.$request->ip()),
            Limit::perDay(40)->by('pf-d:'.$request->ip()),
        ]);

        // Saat CRM diakses via domain publik / tunnel HTTPS (mis. ngrok atau crm.junso.id),
        // abaikan public/hot (Vite dev server lokal http://[::1]:5183) agar CSS/JS dimuat
        // dari bundle produksi /build/assets secara aman via HTTPS tanpa terblokir Mixed Content.
        if (! $this->app->runningInConsole()) {
            $req = request();
            $host = strtolower((string) ($req->headers->get('X-Forwarded-Host') ?: $req->getHost()));
            $hostOnly = explode(':', $host)[0];
            $isHttps = $req->isSecure()
                || strtolower((string) $req->headers->get('X-Forwarded-Proto')) === 'https';

            if ($isHttps) {
                URL::forceScheme('https');
            }

            if ($isHttps || ! in_array($hostOnly, ['127.0.0.1', 'localhost', '::1', ''], true)) {
                Vite::useHotFile(storage_path('framework/vite.disabled.hot'));
            }
        }
    }
}
