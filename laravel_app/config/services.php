<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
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

    // Kurir — dipakai LionParcelClient (ShippingProviderInterface).
    // Kredensial menunggu data dari klien (docs/business-rules.md §7).
    // driver: 'http' = panggil API Lion Parcel; selain itu pakai provider
    // tiruan (FakeShippingProvider) agar checkout bisa didemokan tanpa key.
    // Default otomatis 'http' bila API key sudah diisi.
    'lionparcel' => [
        'driver' => env('LIONPARCEL_DRIVER', env('LIONPARCEL_API_KEY') ? 'http' : 'fake'),
        'key' => env('LIONPARCEL_API_KEY'),
        'base_url' => env('LIONPARCEL_BASE_URL', 'https://api.lionparcel.com'),
        'timeout' => (int) env('LIONPARCEL_TIMEOUT', 10),
    ],

    // Agregator pengiriman aktif (keputusan klien 16/06/2026, step.md §3d).
    // Provider pengiriman dipilih lewat SHIPPING_DRIVER: 'biteship' = BiteshipClient,
    // 'lionparcel' = LionParcelClient, selain itu provider tiruan (FakeShippingProvider)
    // agar checkout tetap bisa didemokan tanpa kredensial. Default otomatis ke
    // 'biteship' bila BITESHIP_API_KEY sudah diisi.
    'shipping' => [
        'driver' => env('SHIPPING_DRIVER', env('BITESHIP_API_KEY') ? 'biteship' : 'fake'),
    ],

    'biteship' => [
        'key' => env('BITESHIP_API_KEY'),
        'base_url' => env('BITESHIP_BASE_URL', 'https://api.biteship.com'),
        // Daftar kode kurir yang ditawarkan di checkout (dipisah koma).
        'couriers' => env('BITESHIP_COURIERS', 'jne,jnt,sicepat,anteraja,lion,ide,sap'),
        'timeout' => (int) env('BITESHIP_TIMEOUT', 15),
        // Kontak pengirim/gudang untuk pembuatan order (resi).
        'shipper_name' => env('BITESHIP_SHIPPER_NAME'),
        'shipper_phone' => env('BITESHIP_SHIPPER_PHONE'),
        // Token rahasia untuk memverifikasi webhook/callback status Biteship.
        // Isi nilai yang sama di dashboard Biteship (header X-Callback-Token
        // atau query ?token=) dan di sini. Bila kosong, endpoint webhook
        // menolak semua request (fail closed) demi keamanan.
        'webhook_token' => env('BITESHIP_WEBHOOK_TOKEN'),
    ],

    // Pembayaran otomatis DOKU Checkout (keputusan klien 01/09/2026, mengganti
    // transfer manual — docs/business-rules.md §5). client_id/secret_key di
    // sini HANYA fallback; nilai asli diisi admin lewat Pengaturan (tabel
    // settings, seperti kredensial Biteship) — lihat SettingsService.
    'doku' => [
        'mode' => env('DOKU_MODE', 'sandbox'), // 'sandbox' | 'production'
        'sandbox_base_url' => env('DOKU_SANDBOX_BASE_URL', 'https://api-sandbox.doku.com'),
        'production_base_url' => env('DOKU_PRODUCTION_BASE_URL', 'https://api.doku.com'),
        'client_id' => env('DOKU_CLIENT_ID'),
        'secret_key' => env('DOKU_SECRET_KEY'),
        'timeout' => (int) env('DOKU_TIMEOUT', 20),
    ],

];
