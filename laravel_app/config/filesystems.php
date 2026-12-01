<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            // Shared hosting yang mematikan symlink() (mis. Hostinger) tak bisa
            // `php artisan storage:link`. Set PUBLIC_DISK_IN_WEBROOT=true agar
            // file publik ditulis langsung ke doc-root (folder yang sudah
            // dilayani web), tanpa perlu symlink. Default: perilaku normal.
            //
            // SENGAJA base_path('../storage') — BUKAN public_path('storage').
            // public_path() bergantung pada usePublicPath() yang dipanggil
            // index.php produksi saat request nyata; tapi `config:cache`
            // (Illuminate\Foundation\Console\ConfigCacheCommand) internal
            // mem-boot instance Application BARU dari bootstrap/app.php untuk
            // membaca config (lihat getFreshConfiguration()) — instance itu
            // TIDAK PERNAH memanggil usePublicPath(), jadi public_path() di
            // situ selalu default ke base_path('public') (laravel_app/public,
            // folder yang diproteksi .htaccess). Akibatnya path SALAH ini
            // ikut terbekukan permanen ke bootstrap/cache/config.php begitu
            // config:cache dijalankan — upload gambar baru "berhasil" tapi
            // nyasar ke folder tak publik (insiden 01/07/2026). base_path()
            // tidak terpengaruh usePublicPath() sama sekali, jadi aman
            // dipakai di kedua konteks (request nyata & config:cache).
            'root' => env('PUBLIC_DISK_IN_WEBROOT', false)
                ? base_path('../storage')
                : storage_path('app/public'),
            'url' => rtrim((string) env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
