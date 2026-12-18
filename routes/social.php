<?php

use App\Http\Controllers\MetaConnectionController;
use App\Http\Controllers\SocialScheduleController;
use Illuminate\Support\Facades\Route;

/*
| Posting otomatis Content Planner ke Instagram, Facebook, dan TikTok pada jam berbeda per platform.
| Dipisah dari web.php agar tidak bentrok dengan perubahan lain di file itu.
*/

Route::middleware(['auth', 'role'])->group(function (): void {
    // Sambungan Meta: khusus Administrator, sama seperti Setelan API lainnya.
    Route::middleware('role:administrator')->group(function (): void {
        Route::get('/settings/meta/connect', [MetaConnectionController::class, 'connect'])->name('meta.connect');
        Route::get('/settings/meta/callback', [MetaConnectionController::class, 'callback'])->name('meta.callback');
        Route::post('/settings/meta/page', [MetaConnectionController::class, 'selectPage'])->name('meta.page');
        Route::delete('/settings/meta', [MetaConnectionController::class, 'disconnect'])->name('meta.disconnect');
    });

    // Ringkasan jadwal posting untuk tanda di kalender dan daftar Content Planner.
    Route::middleware('role:owner,karyawan')
        ->get('/tasks/content-planner/social-summary', [SocialScheduleController::class, 'summary'])
        ->middleware('throttle:60,1')
        ->name('tasks.content-planner.social.summary');

    Route::middleware('role:owner,karyawan')
        ->prefix('/tasks/content-planner/items/{contentPlannerItem}/social')
        ->name('tasks.content-planner.social.')
        ->group(function (): void {
            // Melihat jadwal dan video: semua staf NOT.
            Route::get('/', [SocialScheduleController::class, 'show'])->name('show');
            Route::get('/video', [SocialScheduleController::class, 'video'])->name('video');

            // Mengubah: Owner atau Karyawan berizin "Buat jadwal konten".
            Route::middleware('permission:content_planner.manage,owner')->group(function (): void {
                Route::get('/suggest', [SocialScheduleController::class, 'suggest'])->middleware('throttle:60,1')->name('suggest');
                Route::get('/tiktok-creator', [SocialScheduleController::class, 'tiktokCreator'])->middleware('throttle:15,1')->name('tiktok-creator');
                Route::post('/video/chunk', [SocialScheduleController::class, 'uploadChunk'])->middleware('throttle:400,1')->name('video.chunk');
                Route::delete('/video', [SocialScheduleController::class, 'destroyVideo'])->name('video.destroy');
                Route::post('/posts', [SocialScheduleController::class, 'store'])->middleware('throttle:30,1')->name('posts.store');
                Route::put('/posts/{socialPost}', [SocialScheduleController::class, 'update'])->middleware('throttle:30,1')->name('posts.update');
                Route::post('/posts/{socialPost}/cancel', [SocialScheduleController::class, 'cancel'])->name('posts.cancel');
                Route::post('/posts/{socialPost}/retry', [SocialScheduleController::class, 'retry'])->middleware('throttle:20,1')->name('posts.retry');
            });
        });
});
