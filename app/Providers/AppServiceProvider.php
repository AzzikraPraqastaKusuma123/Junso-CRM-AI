<?php

namespace App\Providers;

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
