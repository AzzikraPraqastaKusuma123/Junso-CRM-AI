<?php

namespace App\Services;

use App\Models\Setting;

/**
 * Sumber tunggal pengaturan toko yang bisa diubah admin. Tiap key punya
 * fallback ke config/store.php sehingga aplikasi tetap punya default aman
 * sebelum admin mengisi (docs/business-rules.md — banyak butir bertanda
 * "[Pengaturan]"). Service domain lain membaca Setting::get dengan key yang
 * sama, jadi perubahan di sini langsung berdampak.
 */
class SettingsService
{
    /**
     * key => [config fallback path, tipe].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const SCHEMA = [
        'brand_name' => ['store.name', 'string'],
        'brand_logo_path' => ['store.branding.logo', 'string'],
        'brand_favicon_path' => ['store.branding.favicon', 'string'],
        'bank_accounts' => ['store.bank_accounts', 'json'],

        // Banner hero halaman depan — array {image, link}. image = path di disk
        // publik (diunggah lewat form Banner Hero), link = URL tujuan opsional.
        // Kosong = home memakai hero brand bawaan (resources/js).
        'hero_banners' => ['store.hero_banners', 'json'],

        // SEO & pratinjau share (Open Graph). title kosong = pakai brand_name;
        // share_image = path di disk publik (diunggah lewat form Branding).
        'seo_title' => ['store.seo.title', 'string'],
        'seo_meta_description' => ['store.seo.description', 'string'],
        'seo_share_image_path' => ['store.seo.share_image', 'string'],

        'origin_address' => ['store.origin.address', 'string'],
        'origin_postal_code' => ['store.origin.postal_code', 'string'],
        // Koordinat gudang (lat/long, disimpan string agar presisi utuh).
        // WAJIB untuk booking pickup Lion Parcel via Biteship; kurir lain opsional.
        'origin_latitude' => ['store.origin.latitude', 'string'],
        'origin_longitude' => ['store.origin.longitude', 'string'],

        // Kredensial & opsi agregator Biteship. API key disimpan apa adanya
        // (seperti mail_password); halaman admin menyamarkannya dengan toggle
        // show/hide. Kosong = SHIPPING_DRIVER fallback (tarif tiruan).
        'biteship_api_key' => ['services.biteship.key', 'string'],
        'biteship_couriers' => ['services.biteship.couriers', 'string'],
        'biteship_shipper_name' => ['services.biteship.shipper_name', 'string'],
        'biteship_shipper_phone' => ['services.biteship.shipper_phone', 'string'],
        // Token rahasia webhook status Biteship — dicocokkan di endpoint
        // /webhooks/biteship. Disimpan apa adanya (seperti API key).
        'biteship_webhook_token' => ['services.biteship.webhook_token', 'string'],
        'whatsapp_number' => ['store.whatsapp', 'string'],
        // Email tujuan notifikasi pesanan baru ke admin/toko (AdminNewOrderMail).
        // Kosong = fallback ke default config/store.php (customercare@junso.id).
        'admin_notification_email' => ['store.contact_email', 'string'],
        // Kredensial DOKU Checkout (pembayaran otomatis, keputusan klien
        // 01/09/2026). Client ID/Secret Key disimpan apa adanya (seperti
        // API key Biteship); halaman admin menyamarkannya dengan toggle
        // show/hide. Kosong = PaymentGatewayInterface jatuh ke FakePaymentGateway.
        // Kanal pembayaran TIDAK dikonfigurasi di sini — DokuClient sengaja
        // kirim payment_method_types kosong supaya DOKU otomatis tampilkan
        // kanal yang aktif di akun merchant (lihat DokuClient).
        'doku_mode' => ['services.doku.mode', 'string'],
        'doku_client_id' => ['services.doku.client_id', 'string'],
        'doku_secret_key' => ['services.doku.secret_key', 'string'],
        'payment_deadline_hours' => ['store.payment_deadline_hours', 'int'],
        'auto_complete_days' => ['store.auto_complete_days', 'int'],
        'free_shipping_first_order_enabled' => ['store.free_shipping_first_order.enabled', 'bool'],
        'announcement_enabled' => ['store.announcement.enabled', 'bool'],
        'announcement_text' => ['store.announcement.text', 'string'],
        'points_rupiah_per_point' => ['store.points.rupiah_per_point', 'int'],
        'member_discount_threshold' => ['store.member_discount.threshold', 'int'],
        'member_discount_percent' => ['store.member_discount.percent', 'int'],

        // Junso Skin Club berbayar — iuran, masa berlaku, rekening tujuan iuran,
        // dan teks benefit. Pembayaran transfer manual + bukti via WhatsApp.
        'membership_fee' => ['store.membership.fee', 'int'],
        'membership_duration_months' => ['store.membership.duration_months', 'int'],
        'membership_benefit_text' => ['store.membership.benefit_text', 'string'],
        'membership_bank' => ['store.membership.bank', 'string'],
        'membership_account_number' => ['store.membership.account_number', 'string'],
        'membership_account_holder' => ['store.membership.account_holder', 'string'],
        // Promo facewash gratis — sementara. Saat aktif, form daftar member
        // minta alamat terstruktur & ongkir dihitung asli (Biteship) lalu
        // ditambahkan ke total bayar. Berat dipakai untuk hitung ongkir.
        'membership_facewash_promo_enabled' => ['store.membership.facewash_promo_enabled', 'bool'],
        'membership_facewash_free_shipping_enabled' => ['store.membership.facewash_free_shipping_enabled', 'bool'],
        'membership_facewash_weight_grams' => ['store.membership.facewash_weight_grams', 'int'],

        // Analytics — kosong = script tidak dirender (partials/analytics.blade.php).
        'analytics_ga4_id' => ['store.analytics.ga4_id', 'string'],
        'analytics_meta_pixel_id' => ['store.analytics.meta_pixel_id', 'string'],

        // SMTP pengiriman email. Diterapkan ke config mailer saat runtime oleh
        // AppServiceProvider hanya bila mail_host terisi (selain itu pakai .env).
        // Password disimpan & ditampilkan apa adanya agar admin mudah mengeceknya.
        'mail_host' => ['mail.mailers.smtp.host', 'string'],
        'mail_port' => ['mail.mailers.smtp.port', 'int'],
        'mail_username' => ['mail.mailers.smtp.username', 'string'],
        'mail_password' => ['mail.mailers.smtp.password', 'string'],
        'mail_encryption' => ['mail.mailers.smtp.scheme', 'string'],
        'mail_from_address' => ['mail.from.address', 'string'],
        'mail_from_name' => ['mail.from.name', 'string'],
    ];

    public function get(string $key): mixed
    {
        [$configPath, $cast] = self::SCHEMA[$key];

        return $this->cast(Setting::get($key, config($configPath)), $cast);
    }

    /**
     * Semua pengaturan ter-resolve — untuk halaman admin.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $values = [];

        foreach (array_keys(self::SCHEMA) as $key) {
            $values[$key] = $this->get($key);
        }

        return $values;
    }

    /**
     * Simpan sebagian/seluruh pengaturan. Key di luar skema diabaikan.
     *
     * @param  array<string, mixed>  $values
     */
    public function update(array $values): void
    {
        foreach (self::SCHEMA as $key => [, $cast]) {
            if (! array_key_exists($key, $values)) {
                continue;
            }

            Setting::set($key, $this->serialize($values[$key], $cast));
        }
    }

    private function cast(mixed $value, string $type): mixed
    {
        if ($type === 'json') {
            if (is_array($value)) {
                return $value;
            }

            $decoded = is_string($value) && $value !== '' ? json_decode($value, true) : null;

            return is_array($decoded) ? $decoded : [];
        }

        if ($type === 'bool') {
            return filter_var($value, FILTER_VALIDATE_BOOL);
        }

        if ($value === null) {
            return null;
        }

        return $type === 'int' ? (int) $value : (string) $value;
    }

    private function serialize(mixed $value, string $type): ?string
    {
        if ($type === 'json') {
            if (empty($value)) {
                return null;
            }

            $encoded = json_encode(array_values((array) $value));

            return $encoded === false ? null : $encoded;
        }

        if ($type === 'bool') {
            return $value ? '1' : '0';
        }

        return $value === null || $value === '' ? null : (string) $value;
    }
}
