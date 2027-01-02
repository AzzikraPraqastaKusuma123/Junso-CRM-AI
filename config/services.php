<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'junso_web' => [
        'base_url' => env('JUNSO_WEB_BASE_URL', 'http://127.0.0.1:8000'),
        'secret' => env('JUNSO_BRIDGE_SECRET', ''),
        'timeout' => (int) env('JUNSO_WEB_TIMEOUT', 20),
    ],

    'shopee' => [
        'partner_id' => env('SHOPEE_PARTNER_ID'),
        'partner_key' => env('SHOPEE_PARTNER_KEY'),
        'env' => 'production',
        'production_url' => 'https://partner.shopeemobile.com',
        // Opsional: app / lokasi khusus sinkronisasi stok & gudang marketplace.
        'warehouse_partner_id' => env('SHOPEE_WAREHOUSE_PARTNER_ID'),
        'warehouse_partner_key' => env('SHOPEE_WAREHOUSE_PARTNER_KEY'),
        'warehouse_location_id' => env('SHOPEE_WAREHOUSE_LOCATION_ID'),
        // App terpisah Shopee Open Platform untuk Shopee Video Management & Livestream Management.
        'video_partner_id' => env('SHOPEE_VIDEO_PARTNER_ID'),
        'video_partner_key' => env('SHOPEE_VIDEO_PARTNER_KEY'),
        'live_partner_id' => env('SHOPEE_LIVE_PARTNER_ID'),
        'live_partner_key' => env('SHOPEE_LIVE_PARTNER_KEY'),
    ],

    'tiktok' => [
        'app_key' => env('TIKTOK_APP_KEY'),
        'app_secret' => env('TIKTOK_APP_SECRET'),
        'env' => 'production',
        'service_id' => env('TIKTOK_SERVICE_ID'),
        'warehouse_app_key' => env('TIKTOK_WAREHOUSE_APP_KEY'),
        'warehouse_app_secret' => env('TIKTOK_WAREHOUSE_APP_SECRET'),
        'warehouse_service_id' => env('TIKTOK_WAREHOUSE_SERVICE_ID'),
        'warehouse_id' => env('TIKTOK_WAREHOUSE_ID'),
        'auto_sync_analytics' => env('TIKTOK_AUTO_SYNC_ANALYTICS', true),
        'production_url' => 'https://open-api.tiktokglobalshop.com',
    ],

    // TikTok for Developers (Login Kit + Display API): konten TikTok biasa akun resmi.
    'tiktok_content' => [
        'client_key' => env('TIKTOK_CONTENT_CLIENT_KEY'),
        'client_secret' => env('TIKTOK_CONTENT_CLIENT_SECRET'),
    ],

    // Aplikasi Meta for Developers: posting Reels/Feed, Analitik, Komentar, DM, Meta Ads, dan Conversions API (CAPI).
    'meta' => [
        'app_id' => env('META_APP_ID'),
        'app_secret' => env('META_APP_SECRET'),
        'login_config_id' => env('META_LOGIN_CONFIG_ID'),
        'graph_version' => env('META_GRAPH_VERSION', 'v27.0'),
        'ad_account_id' => env('META_AD_ACCOUNT_ID'),
        'pixel_id' => env('META_PIXEL_ID'),
        'capi_access_token' => env('META_CAPI_ACCESS_TOKEN'),
        'capi_test_event_code' => env('META_CAPI_TEST_EVENT_CODE'),
        'capi_enabled' => (bool) env('META_CAPI_ENABLED', false),
    ],

    // Threads memakai App ID dan App Secret khusus Threads dari dashboard Meta, diisi langsung di .env.
    'threads' => [
        'app_id' => env('THREADS_APP_ID'),
        'app_secret' => env('THREADS_APP_SECRET'),
    ],

    // Mesin posting terjadwal. Nyalakan HANYA di server hosting agar video tidak terposting dua kali
    // bila salinan CRM di laptop juga menjalankan jadwal.
    'social_publish' => [
        'enabled' => (bool) env('SOCIAL_PUBLISH_ENABLED', false),
    ],

    // Server lokal menolak panggilan ke akun perusahaan (Meta, TikTok, Shopee, WhatsApp, toko) secara bawaan.
    'platform_guard' => [
        'enabled' => (bool) env('CRM_BLOCK_PLATFORM_API', env('APP_ENV') === 'local'),
    ],

    // Jeda otomatis panggilan Meta dan Threads saat aplikasi diblokir atau batas panggilan hampir habis.
    'meta_breaker' => [
        'enabled' => (bool) env('CRM_META_BREAKER', env('APP_ENV') !== 'testing'),
    ],

    'alerts' => [
        'telegram_bot_token' => env('ALERT_TELEGRAM_BOT_TOKEN'),
        'telegram_chat_id' => env('ALERT_TELEGRAM_CHAT_ID'),
        'email_enabled' => env('ALERT_EMAIL_ENABLED', false),
        'email_recipients' => env('ALERT_EMAIL_RECIPIENTS'),
    ],

    'ai' => [
        'provider' => env('AI_PROVIDER', 'local'),
        'api_key' => env('AI_API_KEY'),
        'model' => env('AI_MODEL', 'gemini-2.5-flash-lite'),
        'daily_token_limit' => (int) env('AI_DAILY_TOKEN_LIMIT', 0),
        'monthly_token_limit' => (int) env('AI_MONTHLY_TOKEN_LIMIT', 0),
    ],

    // Studio Editor AI di dalam CRM (/studio).
    'studio' => [
        // Host foto produk yang boleh diambil lewat /studio/crm-gambar supaya ekspor MP4 tidak gagal. Hanya https.
        'image_hosts' => array_values(array_filter(array_map(
            fn (string $h): string => strtolower(trim($h)),
            explode(',', (string) env(
                'STUDIO_IMAGE_HOSTS',
                'junso.id,www.junso.id,crm.junso.id,cf.shopee.co.id,down-id.img.susercontent.com,p16-oec-va.ibyteimg.com,p16-oec-sg.ibyteimg.com,p19-oec-va.ibyteimg.com,p16-sign-sg.tiktokcdn.com,p16-sign-va.tiktokcdn.com,images.tokopedia.net'
            )),
        ))),
        // Wajib sambung Claude sebelum membuat proyek. Mati bawaan: Studio bisa dipakai tanpa Claude. Isi true di .env untuk mewajibkan lagi.
        'require_claude' => (bool) env('STUDIO_REQUIRE_CLAUDE', false),
        // Alamat kembali OAuth tambahan selain callback resmi Claude, dipisah koma. Biasanya kosong.
        'oauth_callbacks' => array_values(array_filter(array_map('trim', explode(',', (string) env('STUDIO_OAUTH_CALLBACKS', ''))))),
    ],

    'public_forms' => [
        // Opsional: isi domain khusus form publik (mis. form.junso.id) agar seluruh rute login/CRM diblokir 404 di host tersebut.
        'host' => env('PUBLIC_FORM_HOST', ''),
    ],

];
