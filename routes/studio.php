<?php

use App\Http\Controllers\Studio\ClaudeConnectorController;
use App\Http\Controllers\Studio\CrmProductController;
use App\Http\Controllers\Studio\HomeController;
use App\Http\Controllers\Studio\MediaController;
use App\Http\Controllers\Studio\OauthController;
use App\Http\Controllers\Studio\ProjectController;
use App\Http\Controllers\Studio\TimAiController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\HandleStudioInertia;
use Illuminate\Support\Facades\Route;

/*
| Studio Editor AI di dalam CRM, di alamat /studio.
| Halamannya terpisah dari menu CRM dan memakai file tampilan sendiri, jadi dasbor tetap ringan.
| Semua akun CRM yang aktif boleh membuka Studio; proyek hanya bisa diubah pemiliknya.
*/
Route::prefix('studio')
    ->name('studio.')
    ->middleware(['auth', 'role', HandleStudioInertia::class])
    ->withoutMiddleware([HandleInertiaRequests::class])
    ->group(function (): void {
        Route::get('/', HomeController::class)->name('home');

        // Token CSRF baru untuk sesi yang lama terbuka, supaya simpan otomatis tidak gagal.
        Route::get('/sesi', fn () => response()->json(['token' => csrf_token()]))->middleware('throttle:30,1')->name('session.token');

        Route::get('/proyek', [ProjectController::class, 'index'])->name('projects.index');
        Route::post('/proyek', [ProjectController::class, 'store'])->middleware('throttle:30,1')->name('projects.store');
        Route::get('/proyek/{project}', [ProjectController::class, 'show'])->name('projects.show');
        Route::put('/proyek/{project}', [ProjectController::class, 'update'])->middleware('throttle:120,1')->name('projects.update');
        Route::delete('/proyek/{project}', [ProjectController::class, 'destroy'])->middleware('throttle:30,1')->name('projects.destroy');
        Route::get('/proyek/{project}/versi', [ProjectController::class, 'version'])->middleware('throttle:120,1')->name('projects.version');

        // Media proyek di server: terlihat dari browser mana pun, termasuk panel browser Claude.
        Route::get('/proyek/{project}/unggah', [MediaController::class, 'page'])->name('projects.upload');
        Route::post('/proyek/{project}/media/chunk', [MediaController::class, 'chunk'])->middleware('throttle:900,1')->name('projects.media.chunk');
        Route::get('/media/{project}/{asset}', [MediaController::class, 'show'])->middleware('throttle:300,1')->name('media.show');

        // Produk CRM untuk panel Produk, tanpa HPP dan tanpa data pelanggan.
        Route::middleware('throttle:120,1')->group(function (): void {
            Route::get('/crm/produk', [CrmProductController::class, 'index'])->name('products');
            Route::get('/crm/produk/{product}', [CrmProductController::class, 'show'])->whereNumber('product')->name('product');
            Route::get('/crm-gambar', [CrmProductController::class, 'image'])->name('image');
        });

        // Halaman Izinkan saat Claude menyambung lewat tombol Connect. Bisa dibuka dari perangkat apa pun.
        Route::get('/oauth/authorize', [OauthController::class, 'authorize'])->middleware('throttle:30,1')->name('oauth.authorize');
        Route::post('/oauth/authorize', [OauthController::class, 'decide'])->middleware('throttle:30,1')->name('oauth.decide');

        // Sambungkan Claude Desktop lewat connector, tanpa API key.
        Route::get('/claude', [ClaudeConnectorController::class, 'show'])->name('claude.show');
        Route::post('/claude/kunci', [ClaudeConnectorController::class, 'issue'])->middleware('throttle:10,1')->name('claude.issue');
        Route::delete('/claude/kunci', [ClaudeConnectorController::class, 'revoke'])->middleware('throttle:10,1')->name('claude.revoke');

        // Skrip Tim AI Marketing, video mentahnya, dan kirim video jadi ke Upload Konten.
        Route::get('/tim-ai', [TimAiController::class, 'index'])->name('tim-ai.index');
        Route::get('/dari-tim-ai/{job}/{konten}', [TimAiController::class, 'open'])->whereNumber(['job', 'konten'])->middleware('throttle:30,1')->name('tim-ai.open');
        Route::get('/crm/tim-ai/{job}/video', [TimAiController::class, 'video'])->whereNumber('job')->middleware('throttle:30,1')->name('tim-ai.video');
        Route::post('/proyek/{project}/susun-animasi', [TimAiController::class, 'rebuild'])->middleware('throttle:30,1')->name('projects.rebuild');
        Route::post('/proyek/{project}/pulihkan-susunan', [TimAiController::class, 'restore'])->middleware('throttle:30,1')->name('projects.restore');
        Route::post('/proyek/{project}/kirim/chunk', [TimAiController::class, 'chunk'])->middleware('throttle:900,1')->name('projects.send.chunk');
        Route::post('/proyek/{project}/kirim', [TimAiController::class, 'send'])->middleware('throttle:10,1')->name('projects.send');
        Route::get('/crm/jam-terbaik', [TimAiController::class, 'bestTimes'])->middleware('throttle:30,1')->name('best-times');
    });
