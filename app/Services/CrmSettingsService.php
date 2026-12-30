<?php

namespace App\Services;

use App\Models\CrmSetting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Throwable;

class CrmSettingsService
{
    /** @var array<string, array{0: string, 1: string}> */
    private const SCHEMA = [
        'junso_web_base_url' => ['services.junso_web.base_url', 'string'],
        'junso_bridge_secret' => ['services.junso_web.secret', 'string'],
        'shopee_partner_id' => ['services.shopee.partner_id', 'string'],
        'shopee_partner_key' => ['services.shopee.partner_key', 'string'],
        'shopee_env' => ['services.shopee.env', 'string'],
        'shopee_warehouse_partner_id' => ['services.shopee.warehouse_partner_id', 'string'],
        'shopee_warehouse_partner_key' => ['services.shopee.warehouse_partner_key', 'string'],
        'shopee_warehouse_location_id' => ['services.shopee.warehouse_location_id', 'string'],
        'shopee_video_partner_id' => ['services.shopee.video_partner_id', 'string'],
        'shopee_video_partner_key' => ['services.shopee.video_partner_key', 'string'],
        'shopee_live_partner_id' => ['services.shopee.live_partner_id', 'string'],
        'shopee_live_partner_key' => ['services.shopee.live_partner_key', 'string'],
        'tiktok_app_key' => ['services.tiktok.app_key', 'string'],
        'tiktok_app_secret' => ['services.tiktok.app_secret', 'string'],
        'tiktok_env' => ['services.tiktok.env', 'string'],
        'tiktok_service_id' => ['services.tiktok.service_id', 'string'],
        'tiktok_warehouse_app_key' => ['services.tiktok.warehouse_app_key', 'string'],
        'tiktok_warehouse_app_secret' => ['services.tiktok.warehouse_app_secret', 'string'],
        'tiktok_warehouse_service_id' => ['services.tiktok.warehouse_service_id', 'string'],
        'tiktok_warehouse_id' => ['services.tiktok.warehouse_id', 'string'],
        'tiktok_auto_sync_analytics' => ['services.tiktok.auto_sync_analytics', 'bool'],
        // Aplikasi TikTok for Developers (Login Kit + Display API) untuk konten TikTok biasa.
        'tiktok_content_client_key' => ['services.tiktok_content.client_key', 'string'],
        'tiktok_content_client_secret' => ['services.tiktok_content.client_secret', 'string'],
        // Izinkan CRM memposting video ke akun TikTok konten (scope video.publish).
        'tiktok_publish_enabled' => ['services.tiktok_content.publish_enabled', 'bool'],
        // Aplikasi Meta for Developers untuk posting, analitik, komentar, DM, Meta Ads, dan Pixel CAPI.
        'meta_app_id' => ['services.meta.app_id', 'string'],
        'meta_app_secret' => ['services.meta.app_secret', 'string'],
        // Configuration ID dari Facebook Login for Business, untuk aplikasi Meta bertipe Business.
        'meta_login_config_id' => ['services.meta.login_config_id', 'string'],
        'meta_ad_account_id' => ['services.meta.ad_account_id', 'string'],
        'meta_pixel_id' => ['services.meta.pixel_id', 'string'],
        'meta_capi_access_token' => ['services.meta.capi_access_token', 'string'],
        'meta_capi_test_event_code' => ['services.meta.capi_test_event_code', 'string'],
        'meta_capi_enabled' => ['services.meta.capi_enabled', 'bool'],
        // Aplikasi Threads API (bisa diisi langsung di Setelan API tanpa edit .env).
        'threads_app_id' => ['services.threads.app_id', 'string'],
        'threads_app_secret' => ['services.threads.app_secret', 'string'],
        'alert_telegram_bot_token' => ['services.alerts.telegram_bot_token', 'string'],
        'alert_telegram_chat_id' => ['services.alerts.telegram_chat_id', 'string'],
        'alert_email_enabled' => ['services.alerts.email_enabled', 'bool'],
        'alert_email_recipients' => ['services.alerts.email_recipients', 'string'],
        'ai_provider' => ['services.ai.provider', 'string'], // local | gemini | openai
        'ai_api_key' => ['services.ai.api_key', 'string'],
        'ai_model' => ['services.ai.model', 'string'],
        'ai_daily_token_limit' => ['services.ai.daily_token_limit', 'int'],
        'ai_monthly_token_limit' => ['services.ai.monthly_token_limit', 'int'],
        // Model AI berat, dipakai asisten hanya untuk pertanyaan analisis yang rumit.
        'ai_heavy_model' => ['services.ai.heavy_model', 'string'],
        // Batas token AI asisten per orang per hari, 0 berarti tanpa batas.
        'ai_user_daily_token_limit' => ['services.ai.user_daily_token_limit', 'int'],
        // YouTube Data API untuk angka dan komentar video YouTube di Analisis Link.
        'youtube_api_key' => ['services.youtube.api_key', 'string'],
        'auto_sync_stock' => ['services.omnichannel.auto_sync_stock', 'bool'],
        'assistant_name' => ['services.assistant.name', 'string'],
        'assistant_avatar_path' => ['services.assistant.avatar_path', 'string'],
        'assistant_briefing_time' => ['services.assistant.briefing_time', 'string'],
        // TikTok Ads / GMV Max API (Business API v1.3)
        'tiktok_ads_advertiser_id' => ['services.tiktok_ads.advertiser_id', 'string'],
        'tiktok_ads_access_token' => ['services.tiktok_ads.access_token', 'string'],
        // Accurate Online OAuth2 API langsung
        'accurate_client_id' => ['services.accurate.client_id', 'string'],
        'accurate_client_secret' => ['services.accurate.client_secret', 'string'],
        'accurate_access_token' => ['services.accurate.access_token', 'string'],
        'accurate_refresh_token' => ['services.accurate.refresh_token', 'string'],
        'accurate_host' => ['services.accurate.host', 'string'],
        'accurate_session_id' => ['services.accurate.session_id', 'string'],
        'accurate_db_id' => ['services.accurate.db_id', 'string'],
        'accurate_db_name' => ['services.accurate.db_name', 'string'],
        // Bot grup WhatsApp lewat gerbang tidak resmi (Fonnte / Wablas).
        'wa_group_enabled' => ['services.wa_group.enabled', 'bool'],
        'wa_group_provider' => ['services.wa_group.provider', 'string'], // fonnte | wablas
        'wa_group_token' => ['services.wa_group.token', 'string'],
        'wa_group_base_url' => ['services.wa_group.base_url', 'string'], // domain server Wablas
        'wa_group_reply_mode' => ['services.wa_group.reply_mode', 'string'], // mention_or_question | all
        'wa_group_trigger_word' => ['services.wa_group.trigger_word', 'string'],
        'wa_group_webhook_secret' => ['services.wa_group.webhook_secret', 'string'],
        // Sakelar mesin posting otomatis. Sengaja tidak memakai .env sebagai nilai awal; lihat App\Support\RuntimeSettings.
        'social_publish_enabled' => ['services.social_publish.switch', 'bool'],
        // Domain khusus formulir affiliate, misalnya form.junso.id.
        'public_form_host' => ['services.public_forms.host', 'string'],
    ];

    public function get(string $key): mixed
    {
        if (! isset(self::SCHEMA[$key])) {
            return CrmSetting::get($key);
        }

        [$configPath, $cast] = self::SCHEMA[$key];
        $val = CrmSetting::get($key, config($configPath));
        if (is_string($val) && str_starts_with($val, self::ENC_PREFIX)) {
            $val = self::decryptSecret($key, $val);
        }

        if ($cast === 'bool') {
            if ($val === null) {
                return ! in_array($key, ['alert_email_enabled', 'tiktok_publish_enabled', 'wa_group_enabled', 'meta_capi_enabled', 'social_publish_enabled'], true);
            }

            return filter_var($val, FILTER_VALIDATE_BOOL);
        }

        if ($cast === 'int') {
            return max(0, (int) ($val ?? 0));
        }

        return $val === null ? '' : (string) $val;
    }

    /** Penanda nilai rahasia yang disimpan terenkripsi (AES-256 dengan APP_KEY). */
    public const ENC_PREFIX = 'enc:';

    public static function encryptSecret(string $plain): string
    {
        return self::ENC_PREFIX.Crypt::encryptString($plain);
    }

    private static function decryptSecret(string $key, string $stored): string
    {
        try {
            return Crypt::decryptString(substr($stored, strlen(self::ENC_PREFIX)));
        } catch (Throwable) {
            // APP_KEY berubah / data rusak: jangan bocorkan isi, cukup anggap kosong.
            Log::warning("Kunci rahasia '{$key}' tidak bisa didekripsi (APP_KEY berubah?). Isi ulang di Setelan API.");

            return '';
        }
    }

    /**
     * Enkripsi semua kunci rahasia lama yang masih tersimpan polos. Aman dijalankan berulang.
     */
    public function encryptStoredSecrets(): int
    {
        $count = 0;
        foreach (self::SECRET_KEYS as $key) {
            $raw = CrmSetting::query()->where('key', $key)->value('value');
            if (is_string($raw) && $raw !== '' && ! str_starts_with($raw, self::ENC_PREFIX)) {
                CrmSetting::set($key, self::encryptSecret($raw));
                $count++;
            }
        }

        return $count;
    }

    /** Kunci rahasia yang tidak boleh dikirim balik ke browser. */
    public const SECRET_KEYS = [
        'junso_bridge_secret',
        'shopee_partner_key',
        'shopee_warehouse_partner_key',
        'shopee_video_partner_key',
        'shopee_live_partner_key',
        'tiktok_app_secret',
        'tiktok_warehouse_app_secret',
        'tiktok_content_client_secret',
        'meta_app_secret',
        'meta_capi_access_token',
        'threads_app_secret',
        'ai_api_key',
        'youtube_api_key',
        'alert_telegram_bot_token',
        'wa_group_token',
        'wa_group_webhook_secret',
        'tiktok_ads_access_token',
        'accurate_client_secret',
        'accurate_access_token',
        'accurate_refresh_token',
        'accurate_session_id',
    ];

    /**
     * Pengaturan untuk ditampilkan di UI: nilai rahasia dikosongkan.
     *
     * @return array{settings: array<string, mixed>, secrets_set: array<string, bool>}
     */
    public function forDisplay(): array
    {
        $settings = $this->all();
        $secretsSet = [];

        foreach (self::SECRET_KEYS as $key) {
            $secretsSet[$key] = (string) $settings[$key] !== '';
            $settings[$key] = '';
        }

        return ['settings' => $settings, 'secrets_set' => $secretsSet];
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $out = [];
        foreach (array_keys(self::SCHEMA) as $key) {
            $out[$key] = $this->get($key);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function update(array $values): void
    {
        foreach (self::SCHEMA as $key => [, $cast]) {
            if (! array_key_exists($key, $values)) {
                continue;
            }

            $val = $values[$key];
            if ($cast === 'bool') {
                CrmSetting::set($key, $val ? '1' : '0');
            } elseif ($cast === 'int') {
                CrmSetting::set($key, (string) max(0, (int) ($val ?? 0)));
            } elseif ($val === null || $val === '') {
                CrmSetting::set($key, null);
            } elseif (in_array($key, self::SECRET_KEYS, true)) {
                CrmSetting::set($key, self::encryptSecret((string) $val));
            } else {
                CrmSetting::set($key, (string) $val);
            }
        }
    }
}
