<?php

use App\Http\Controllers\MetaConnectionController;
use App\Http\Controllers\MetaPlatformController;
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
        // Cek izin Meta dan Threads langsung ke platform, hanya membaca.
        Route::post('/settings/meta/check', [MetaConnectionController::class, 'check'])->middleware('throttle:10,1')->name('meta.check');
        Route::post('/settings/threads/check', [MetaConnectionController::class, 'checkThreads'])->middleware('throttle:10,1')->name('threads.check');
    });

    // Pusat Kendali Ekosistem Meta (Analitik, Komentar, Inbox DM, Meta Ads, dan Pixel CAPI).
    Route::prefix('/meta-suite')->name('meta-suite.')->group(function (): void {
        Route::get('/analytics', [MetaPlatformController::class, 'analytics'])->name('analytics');
        Route::post('/sync-feeds', [MetaPlatformController::class, 'syncFeeds'])->middleware('throttle:10,1')->name('sync-feeds');
        Route::post('/analytics/diagnose', [MetaPlatformController::class, 'diagnoseContent'])->middleware('throttle:15,1')->name('analytics.diagnose');
        Route::get('/comments', [MetaPlatformController::class, 'comments'])->name('comments.index');
        Route::post('/comments/ai-reply', [MetaPlatformController::class, 'aiReplyComment'])->middleware('throttle:20,1')->name('comments.ai-reply');
        Route::post('/comments/{commentId}/reply', [MetaPlatformController::class, 'replyComment'])
            ->where('commentId', '[A-Za-z0-9_.-]{1,120}')
            ->middleware(['role:owner,karyawan', 'permission:sales.manage,owner', 'throttle:30,1'])
            ->name('comments.reply');
        Route::post('/comments/{commentId}/hide', [MetaPlatformController::class, 'hideComment'])
            ->where('commentId', '[A-Za-z0-9_.-]{1,120}')
            ->middleware(['role:owner,karyawan', 'permission:sales.manage,owner', 'throttle:30,1'])
            ->name('comments.hide');
        Route::middleware('role:owner,karyawan')->group(function (): void {
            Route::get('/inbox/conversations', [MetaPlatformController::class, 'inboxConversations'])->name('inbox.index');
            Route::get('/inbox/conversations/{conversationId}/messages', [MetaPlatformController::class, 'inboxMessages'])
                ->where('conversationId', '[A-Za-z0-9_.-]{1,160}')
                ->name('inbox.messages');
            Route::post('/inbox/messages/send', [MetaPlatformController::class, 'sendInboxMessage'])
                ->middleware(['permission:sales.manage,owner', 'throttle:30,1'])
                ->name('inbox.send');
            Route::post('/inbox/ai-reply', [MetaPlatformController::class, 'aiReplyDm'])->middleware('throttle:20,1')->name('inbox.ai-reply');
            Route::post('/inbox/save-customer', [MetaPlatformController::class, 'saveInboxCustomer'])
                ->middleware(['permission:sales.manage,owner', 'throttle:20,1'])
                ->name('inbox.save-customer');
        });
        Route::get('/ads', [MetaPlatformController::class, 'adsOverview'])->name('ads.index');
        Route::post('/ads/diagnose', [MetaPlatformController::class, 'diagnoseAds'])->middleware('throttle:15,1')->name('ads.diagnose');
        Route::get('/capi/status', [MetaPlatformController::class, 'capiStatus'])->name('capi.status');

        Route::middleware('role:owner,administrator')->group(function (): void {
            Route::post('/capi/sync', [MetaPlatformController::class, 'syncCapi'])->middleware('throttle:15,1')->name('capi.sync');
            Route::post('/capi/test', [MetaPlatformController::class, 'testCapi'])->middleware('throttle:10,1')->name('capi.test');
        });

        Route::middleware('role:owner')->group(function (): void {
            Route::post('/ads/campaigns/{campaignId}/status', [MetaPlatformController::class, 'toggleCampaignStatus'])
                ->where('campaignId', '[A-Za-z0-9_-]{1,64}')
                ->middleware('throttle:20,1')
                ->name('ads.campaigns.status');
        });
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
