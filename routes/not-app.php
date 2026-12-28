<?php

use App\Http\Controllers\AndroidAppController;
use App\Http\Controllers\AppDownloadController;
use App\Http\Controllers\GuideController;
use App\Http\Controllers\WaGroupSetupController;
use App\Http\Controllers\NotAppController;
use Illuminate\Support\Facades\Route;

/*
| Aplikasi HP NOT Junso: halaman NOT website yang asli dalam bingkai aplikasi HP, plus notifikasi.
| Semua fitur NOT dan hak akses per akun memakai rute NOT yang sudah ada.
| Dipisah dari web.php agar tidak bentrok dengan perubahan lain di file itu.
*/

// Halaman unduh aplikasi Android: terbuka untuk siapa saja, file APK tetap butuh login.
Route::get('/unduh-aplikasi', [AppDownloadController::class, 'show'])->middleware('throttle:60,1')->name('app-download.show');
Route::get('/unduh-aplikasi/masuk', [AppDownloadController::class, 'login'])->middleware('throttle:30,1')->name('app-download.login');

Route::middleware(['auth', 'role'])->group(function (): void {
    Route::middleware('role:owner,karyawan')
        ->prefix('/not-app')
        ->name('not-app.')
        ->group(function (): void {
            Route::get('/', [NotAppController::class, 'show'])->name('show');
        });

    // Web Push notifikasi browser/HP untuk semua peran (Owner, Karyawan, dan Administrator).
    Route::middleware('role:owner,karyawan,administrator')
        ->prefix('/not-app')
        ->name('not-app.')
        ->group(function (): void {
            Route::get('/push', [NotAppController::class, 'pushKey'])->middleware('throttle:60,1')->name('push.key');
            Route::post('/push', [NotAppController::class, 'subscribe'])->middleware('throttle:20,1')->name('push.subscribe');
            Route::delete('/push', [NotAppController::class, 'unsubscribe'])->middleware('throttle:20,1')->name('push.unsubscribe');
        });

    // Aplikasi Android mengambil notifikasinya sendiri, karena tidak bisa menerima notifikasi web.
    // Semua akun: Administrator menerima kabar Chat Semua Orang dan grup yang ia ikuti.
    Route::get('/not-app/notifications', [NotAppController::class, 'notifications'])
        ->middleware(['role:owner,karyawan,administrator', 'throttle:60,1'])
        ->name('not-app.notifications');

    // Update otomatis aplikasi Android CRM Junso untuk semua akun yang login.
    Route::prefix('/app/android')->name('android-app.')->group(function (): void {
        Route::get('/latest', [AndroidAppController::class, 'latest'])->middleware('throttle:60,1')->name('latest');
        Route::get('/download', [AndroidAppController::class, 'download'])->middleware('throttle:10,1')->name('download');
        Route::post('/', [AndroidAppController::class, 'store'])->middleware(['role:administrator', 'throttle:10,1'])->name('store');
    });

    // Notifikasi Bot Grup WA untuk aplikasi Android: Owner, Administrator, dan Karyawan yang ditunjuk sebagai CS grup.
    Route::get('/admin/wa-groups/notifications', [WaGroupSetupController::class, 'notifications'])
        ->middleware(['role:owner,administrator,karyawan', 'throttle:60,1'])
        ->name('admin.wa-groups.notifications');

    // Bot grup komunitas WA: kirim pesan uji ke grup yang disetujui untuk memastikan sambungan di hosting.
    Route::post('/admin/wa-groups/{waGroupSession}/test', [WaGroupSetupController::class, 'test'])
        ->middleware(['role:administrator', 'throttle:5,1'])
        ->name('admin.wa-groups.test');

    // Pusat Panduan: penjelasan otomatis cukup tampil sekali per akun dan per versi baru.
    Route::post('/guide/seen', [GuideController::class, 'seen'])->middleware('throttle:30,1')->name('guide.seen');
});
