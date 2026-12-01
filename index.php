<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Inti aplikasi Laravel ada di sebelah folder ini: laravel_app
// (dilindungi .htaccess "Require all denied" agar tak bisa diakses publik)
$base = __DIR__.'/laravel_app';

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = $base.'/storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require $base.'/vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once $base.'/bootstrap/app.php';

// public/ Laravel diletakkan di folder ini (public_html/), bukan di laravel_app/public.
// Beri tahu Laravel agar public_path() (mis. manifest Vite) menunjuk ke sini.
$app->usePublicPath(__DIR__);

$app->handleRequest(Request::capture());
