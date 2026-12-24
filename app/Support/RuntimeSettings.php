<?php

namespace App\Support;

use App\Models\CrmSetting;
use Throwable;

/**
 * Menerapkan pengaturan dari halaman Setelan API ke config saat aplikasi menyala,
 * supaya fitur yang membaca config langsung ikut, tanpa mengedit file .env di hosting.
 *
 * Posting otomatis memakai dua pengunci agar salinan database di laptop tidak ikut memposting:
 * 1. hanya berlaku di lingkungan production;
 * 2. hanya berlaku di alamat server tempat sakelar itu dinyalakan.
 */
class RuntimeSettings
{
    public const PUBLISH_ENABLED = 'social_publish_enabled';

    public const PUBLISH_HOST = 'social_publish_host';

    public const FORM_HOST = 'public_form_host';

    public static function apply(): void
    {
        try {
            config(['services.social_publish.enabled_from_env' => (bool) config('services.social_publish.enabled')]);

            if (! config('services.social_publish.enabled') && self::publishSwitchActiveHere()) {
                config(['services.social_publish.enabled' => true]);
            }

            $formHost = self::normalizeHost((string) (CrmSetting::get(self::FORM_HOST) ?? ''));
            if ($formHost !== '' && ! self::isOwnHost($formHost)) {
                config(['services.public_forms.host' => $formHost]);
            }
        } catch (Throwable) {
            // Database belum siap, misalnya saat pemasangan awal: tetap pakai .env.
        }
    }

    /** Sakelar di halaman Setelan API menyala dan dinyalakan di server ini. */
    public static function publishSwitchActiveHere(): bool
    {
        if (! app()->isProduction() || ! filter_var(CrmSetting::get(self::PUBLISH_ENABLED), FILTER_VALIDATE_BOOL)) {
            return false;
        }

        $locked = self::normalizeHost((string) (CrmSetting::get(self::PUBLISH_HOST) ?? ''));

        return $locked !== '' && $locked === self::appHost();
    }

    public static function appHost(): string
    {
        return self::normalizeHost((string) parse_url((string) config('app.url'), PHP_URL_HOST));
    }

    public static function normalizeHost(string $host): string
    {
        $host = strtolower(trim($host));
        $host = (string) preg_replace('#^https?://#', '', $host);
        $host = explode('/', $host)[0];

        return explode(':', $host)[0];
    }

    /** Domain formulir tidak boleh sama dengan alamat CRM, karena seluruh CRM akan terkunci 404. */
    public static function isOwnHost(string $host, ?string $requestHost = null): bool
    {
        $host = self::normalizeHost($host);
        $own = array_filter([self::appHost(), $requestHost !== null ? self::normalizeHost($requestHost) : null]);

        return in_array($host, $own, true);
    }
}
