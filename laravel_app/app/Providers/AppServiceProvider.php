<?php

namespace App\Providers;

use App\Contracts\PaymentGatewayInterface;
use App\Contracts\ShippingProviderInterface;
use App\Models\Setting;
use App\Services\Payment\DokuClient;
use App\Services\Payment\FakePaymentGateway;
use App\Services\SettingsService;
use App\Services\Shipping\BiteshipClient;
use App\Services\Shipping\FakeShippingProvider;
use App\Services\Shipping\LionParcelClient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->registerShippingProvider();
        $this->registerPaymentGateway();
    }

    /**
     * Pilih implementasi kurir berdasarkan SHIPPING_DRIVER (services.shipping.driver):
     * 'biteship' = agregator Biteship (aktif, step.md §3d), 'lionparcel' = API Lion
     * Parcel langsung (cadangan), selain itu provider tiruan agar checkout bisa
     * dipakai/diuji tanpa kredensial.
     */
    protected function registerShippingProvider(): void
    {
        $this->app->bind(ShippingProviderInterface::class, function (): ShippingProviderInterface {
            $settings = app(SettingsService::class);

            // API key dari Pengaturan admin (fallback .env) menentukan driver:
            // ada key → agregator Biteship; selain itu ikut SHIPPING_DRIVER (default fake).
            $biteshipKey = (string) ($settings->get('biteship_api_key') ?? '');
            $driver = $biteshipKey !== '' ? 'biteship' : (string) config('services.shipping.driver');

            return match ($driver) {
                'biteship' => new BiteshipClient(
                    baseUrl: (string) config('services.biteship.base_url'),
                    apiKey: $biteshipKey,
                    couriers: (string) ($settings->get('biteship_couriers') ?? ''),
                    shipper: [
                        'name' => $settings->get('biteship_shipper_name'),
                        'phone' => $settings->get('biteship_shipper_phone'),
                    ],
                    originAddress: $settings->get('origin_address'),
                    originPostalCode: $settings->get('origin_postal_code'),
                    originLatitude: $settings->get('origin_latitude'),
                    originLongitude: $settings->get('origin_longitude'),
                    timeout: (int) config('services.biteship.timeout', 15),
                ),
                'lionparcel' => new LionParcelClient(
                    baseUrl: (string) config('services.lionparcel.base_url'),
                    apiKey: config('services.lionparcel.key'),
                    timeout: (int) config('services.lionparcel.timeout', 10),
                ),
                default => new FakeShippingProvider,
            };
        });
    }

    /**
     * Bind gateway pembayaran: DokuClient bila kredensial (Pengaturan admin,
     * fallback .env) sudah terisi, selain itu FakePaymentGateway agar dev/test
     * tetap jalan tanpa akun DOKU (mirror registerShippingProvider()).
     */
    protected function registerPaymentGateway(): void
    {
        $this->app->bind(PaymentGatewayInterface::class, function (): PaymentGatewayInterface {
            $settings = app(SettingsService::class);

            $clientId = (string) ($settings->get('doku_client_id') ?? '');
            $secretKey = (string) ($settings->get('doku_secret_key') ?? '');

            if ($clientId === '' || $secretKey === '') {
                return new FakePaymentGateway;
            }

            $mode = (string) ($settings->get('doku_mode') ?? 'sandbox');
            $baseUrl = $mode === 'production'
                ? (string) config('services.doku.production_base_url')
                : (string) config('services.doku.sandbox_base_url');

            return new DokuClient(
                baseUrl: $baseUrl,
                clientId: $clientId,
                secretKey: $secretKey,
                timeout: (int) config('services.doku.timeout', 20),
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureMailFromSettings();
        $this->shareBrandingWithRootView();
    }

    /**
     * Sediakan branding (favicon + nama brand) ke template root Blade `app`.
     * Nama brand dipakai untuk judul tab awal; favicon null = pakai file bawaan.
     */
    protected function shareBrandingWithRootView(): void
    {
        view()->composer('app', function ($view): void {
            $faviconUrl = null;
            $brandName = config('store.name');
            $metaDescription = config('store.seo.description');
            $shareTitle = $brandName;
            $shareImageUrl = null;

            try {
                if (Schema::hasTable('settings')) {
                    $settings = app(SettingsService::class);
                    $brandName = $settings->get('brand_name');

                    $favicon = $settings->get('brand_favicon_path');
                    $faviconUrl = is_string($favicon) && $favicon !== ''
                        ? Storage::disk('public')->url($favicon)
                        : null;

                    $metaDescription = $settings->get('seo_meta_description')
                        ?: config('store.seo.description');

                    // Judul share pakai SEO title; kosong = nama brand.
                    $seoTitle = $settings->get('seo_title');
                    $shareTitle = is_string($seoTitle) && $seoTitle !== '' ? $seoTitle : $brandName;

                    // Gambar share: SEO share image, jatuh ke logo bila ada.
                    $share = $settings->get('seo_share_image_path') ?: $settings->get('brand_logo_path');
                    $shareImageUrl = is_string($share) && $share !== ''
                        ? Storage::disk('public')->url($share)
                        : null;
                }
            } catch (Throwable) {
                $faviconUrl = null;
            }

            $view->with('faviconUrl', $faviconUrl);
            $view->with('brandName', $brandName);
            $view->with('metaDescription', $metaDescription);
            $view->with('shareTitle', $shareTitle);
            $view->with('shareImageUrl', $shareImageUrl);
        });
    }

    /**
     * Timpa konfigurasi mailer dengan SMTP yang diatur admin (tabel settings).
     * Hanya aktif bila admin sudah mengisi host SMTP di DB — selain itu aplikasi
     * tetap memakai default dari .env (mis. driver 'log' saat dev). Dibungkus
     * try/catch + cek tabel agar aman dipanggil sebelum migrasi / tanpa koneksi DB.
     */
    protected function configureMailFromSettings(): void
    {
        try {
            if (! Schema::hasTable('settings') || Setting::get('mail_host') === null) {
                return;
            }
        } catch (Throwable) {
            return;
        }

        $settings = app(SettingsService::class);

        // Symfony Mailer (Laravel 11+) memakai "scheme", bukan "ssl"/"tls":
        // ssl (port 465) → smtps (TLS implisit), tls (port 587) → smtp (STARTTLS).
        $scheme = match ($settings->get('mail_encryption')) {
            'ssl' => 'smtps',
            'tls' => 'smtp',
            default => null,
        };

        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => $settings->get('mail_host'),
            'mail.mailers.smtp.port' => $settings->get('mail_port'),
            'mail.mailers.smtp.username' => $settings->get('mail_username'),
            'mail.mailers.smtp.password' => $settings->get('mail_password'),
            'mail.mailers.smtp.scheme' => $scheme,
            'mail.from.address' => $settings->get('mail_from_address'),
            'mail.from.name' => $settings->get('mail_from_name'),
        ]);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): Password => Password::min(8));
    }
}
