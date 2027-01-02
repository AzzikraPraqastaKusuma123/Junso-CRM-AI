<?php

use App\Http\Controllers\AccessController;
use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\RecordHistoryController;
use App\Http\Controllers\WebsiteAdminController;
use App\Http\Controllers\AccurateApiController;
use App\Http\Controllers\AccurateController;
use App\Http\Controllers\AdminDashboardController;
use App\Http\Controllers\AdminRunLogController;
use App\Http\Controllers\AdminTokenMonitorController;
use App\Http\Controllers\AffiliateAutoChatController;
use App\Http\Controllers\AffiliateHubController;
use App\Http\Controllers\AffiliateTrackingLinkController;
use App\Http\Controllers\FulfillmentPackingController;
use App\Http\Controllers\OmnichannelCsController;
use App\Http\Controllers\RetentionLoyaltyController;
use App\Http\Controllers\ReturnInspectionController;
use App\Http\Controllers\SalesTargetController;
use App\Http\Controllers\ShopeeStoreSuiteController;
use App\Http\Controllers\TikTokAdsController;
use App\Http\Controllers\TikTokAffiliatePlatformController;
use App\Http\Controllers\TikTokStoreSuiteController;
use App\Http\Controllers\AiMarketingController;
use App\Http\Controllers\AssistantController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\BoothEventController;
use App\Http\Controllers\ChannelController;
use App\Http\Controllers\ContentPlannerAnalysisController;
use App\Http\Controllers\ContentPlannerController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DailyTaskController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FinanceErpController;
use App\Http\Controllers\HostLiveScheduleController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\KaryawanDashboardController;
use App\Http\Controllers\KnowledgeController;
use App\Http\Controllers\LivePulseController;
use App\Http\Controllers\LiveMonitorController;
use App\Http\Controllers\LivePageController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PasswordHelpController;
use App\Http\Controllers\PublicAffiliateFormController;
use App\Http\Controllers\SalesAnalyticsController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\ShopeeMediaController;
use App\Http\Controllers\StockCheckoutController;
use App\Http\Controllers\StorefrontControlController;
use App\Http\Controllers\SyncLogController;
use App\Http\Controllers\SystemAlertController;
use App\Http\Controllers\TikTokContentController;
use App\Http\Controllers\UserManagementController;
use App\Http\Controllers\WarehouseErpController;
use App\Http\Controllers\WarehouseStockController;
use App\Http\Controllers\WaGroupController;
use App\Http\Controllers\WaGroupWebhookController;
use App\Http\Controllers\WebChatBridgeController;
use App\Http\Controllers\WebChatController;
use App\Http\Controllers\WebhookController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;

// Inbound webhooks (CSRF dikecualikan di bootstrap/app.php, divalidasi via HMAC signature).
Route::post('/webhooks/junso', [WebhookController::class, 'junso'])->middleware('throttle:120,1')->name('webhooks.junso');
Route::prefix('/webhooks/junso/chat')->middleware('throttle:180,1')->group(function (): void {
    Route::post('/session', [WebChatBridgeController::class, 'session'])->name('webhooks.junso.chat.session');
    Route::get('/messages', [WebChatBridgeController::class, 'messages'])->name('webhooks.junso.chat.messages');
    Route::post('/message', [WebChatBridgeController::class, 'message'])->name('webhooks.junso.chat.message');
    Route::post('/handoff', [WebChatBridgeController::class, 'handoff'])->name('webhooks.junso.chat.handoff');
});
Route::post('/webhooks/shopee', [WebhookController::class, 'shopee'])->middleware('throttle:120,1')->name('webhooks.shopee');
Route::post('/webhooks/tiktok', [WebhookController::class, 'tiktok'])->middleware('throttle:120,1')->name('webhooks.tiktok');
// Pesan masuk grup WhatsApp dari gerbang Fonnte/Wablas (divalidasi secret bersama).
Route::post('/webhooks/wa', [WaGroupWebhookController::class, 'handle'])->middleware('throttle:240,1')->name('webhooks.wa');

// Gambar CAPTCHA sekali pakai untuk halaman login.
Route::get('/auth/captcha', [AuthController::class, 'captcha'])->middleware('throttle:30,1')->name('auth.captcha');

// Halaman Publik Terisolasi khusus Pengisian Formulir Anggota Affiliate JUNSO (tanpa akses login/CRM).
Route::get('/f/{slug}', [PublicAffiliateFormController::class, 'show'])
    ->where('slug', '[a-z0-9-]+')
    ->middleware('throttle:60,1')
    ->name('public.forms.show');
Route::post('/f/{slug}', [PublicAffiliateFormController::class, 'submit'])
    ->where('slug', '[a-z0-9-]+')
    ->middleware('throttle:public-form')
    ->name('public.forms.submit');

// Redirect publik Tracking Link Affiliate (`/t/{code}`) — nol login, langsung catat klik real-time & redirect.
Route::get('/t/{code}', [AffiliateTrackingLinkController::class, 'redirect'])
    ->where('code', '[A-Za-z0-9_-]{3,40}')
    ->middleware('throttle:120,1')
    ->name('public.affiliate-links.redirect');

// Halaman publik klaim poin Skin Club dan voucher repeat order lintas kanal (Shopee, TikTok Shop, Website).
Route::get('/klaim-poin', [RetentionLoyaltyController::class, 'publicClaimForm'])
    ->middleware('throttle:60,1')
    ->name('public.loyalty-claim.form');
Route::post('/klaim-poin', [RetentionLoyaltyController::class, 'submitPublicClaim'])
    ->middleware('throttle:10,1')
    ->name('public.loyalty-claim.submit');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.store');
    // "Lupa kata sandi? Hubungi Admin" — dibatasi 3 permintaan / 10 menit per IP.
    Route::post('/login/help', [PasswordHelpController::class, 'store'])->middleware('throttle:3,10')->name('login.help');
});

Route::middleware(['auth', 'role'])->group(function (): void {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // Arahkan otomatis ke halaman khusus tiap role (/admin, /owner, /karyawan).
    Route::get('/', function (Request $request) {
        return redirect()->route($request->user()->userRole()->homeRouteName());
    })->name('dashboard');

    Route::get('/account/security', [UserManagementController::class, 'security'])->name('account.security');
    Route::post('/account/profile', [UserManagementController::class, 'updateOwnProfile'])->name('account.profile');
    Route::put('/account/password', [UserManagementController::class, 'updateOwnPassword'])->middleware('throttle:10,1')->name('account.password');
    Route::post('/account/sessions/revoke-others', [UserManagementController::class, 'revokeOwnOtherSessions'])->name('account.sessions.revoke');
    Route::get('/users/{user}/avatar', [UserManagementController::class, 'showAvatar'])->name('users.avatar.show');

    // Asisten chat (semua peran; data dibatasi sesuai peran di AssistantService).
    Route::post('/assistant/ask', [AssistantController::class, 'ask'])->middleware('throttle:30,1')->name('assistant.ask');
    Route::get('/assistant/suggestions', [AssistantController::class, 'suggestions'])->name('assistant.suggestions');
    Route::get('/assistant/briefing', [AssistantController::class, 'briefing'])->name('assistant.briefing');
    Route::post('/assistant/briefing/refresh', [AssistantController::class, 'refreshBriefing'])->middleware('throttle:10,1')->name('assistant.briefing.refresh');
    Route::get('/assistant/avatar', [AssistantController::class, 'avatar'])->name('assistant.avatar');
    Route::post('/assistant/uploads', [AssistantController::class, 'upload'])->middleware('throttle:20,1')->name('assistant.uploads.store');
    Route::get('/assistant/files/{assistantFile}', [AssistantController::class, 'file'])->name('assistant.files.show');
    Route::post('/assistant/actions/{assistantAction}/approve', [AssistantController::class, 'approveAction'])->middleware('throttle:30,1')->name('assistant.actions.approve');
    Route::post('/assistant/actions/{assistantAction}/cancel', [AssistantController::class, 'cancelAction'])->name('assistant.actions.cancel');
    Route::post('/assistant/reports', [AssistantController::class, 'report'])->middleware('throttle:5,1')->name('assistant.reports.store');

    // Minta akses ubah data + lonceng notifikasi perubahan (semua peran).
    // Pencarian gabungan (kotak cari di atas), hasil mengikuti hak akses peran.
    Route::get('/search', SearchController::class)->middleware('throttle:60,1')->name('search');
    // Data LIVE & konten untuk semua peran (rupiah hanya untuk Owner, diatur di service).
    Route::get('/live-monitor', [LiveMonitorController::class, 'show'])->middleware('throttle:60,1')->name('live.monitor');
    Route::get('/live', [LivePageController::class, 'index'])->name('live.index');
    Route::get('/live/insight', [LivePageController::class, 'insight'])->middleware('throttle:20,1')->name('live.insight');
    Route::get('/live/sessions/{liveSession}', [LivePageController::class, 'show'])->middleware('throttle:120,1')->name('live.show');
    Route::get('/live/sessions/{liveSession}/analysis', [LivePageController::class, 'sessionAnalysis'])->middleware('throttle:20,1')->name('live.session-analysis');

    // 1 ruang chat permanen "Semua Orang" + grup buatan Admin (Admin, Owner, dan Karyawan).
    Route::get('/update-tim', [DailyTaskController::class, 'teamChat'])->name('team-chat.index');
    Route::get('/update-tim/live-pulse', [DailyTaskController::class, 'livePulse'])->middleware('throttle:180,1')->name('team-chat.live-pulse');
    Route::post('/update-tim/messages', [DailyTaskController::class, 'storeTeamMessage'])->middleware('throttle:60,1')->name('team-chat.messages.store');
    Route::delete('/update-tim/messages/{message}', [DailyTaskController::class, 'destroyTeamMessage'])->middleware('throttle:60,1')->name('team-chat.messages.destroy');
    Route::post('/update-tim/messages/{message}/promote', [DailyTaskController::class, 'promoteTeamMessage'])->middleware('throttle:60,1')->name('team-chat.messages.promote');
    Route::post('/update-tim/read', [DailyTaskController::class, 'markTeamRead'])->name('team-chat.read');
    Route::get('/update-tim/messages/{message}/attachment', [DailyTaskController::class, 'showTeamAttachment'])->name('team-chat.attachments.show');
    Route::post('/update-tim/rooms/{dailyTask}/messages', [DailyTaskController::class, 'storeTeamRoomMessage'])->middleware('throttle:60,1')->name('team-chat.rooms.messages.store');
    Route::delete('/update-tim/rooms/{dailyTask}/messages/{message}', [DailyTaskController::class, 'destroyTeamRoomMessage'])->middleware('throttle:60,1')->name('team-chat.rooms.messages.destroy');
    Route::post('/update-tim/rooms/{dailyTask}/messages/{message}/promote', [DailyTaskController::class, 'promoteTeamRoomMessage'])->middleware('throttle:60,1')->name('team-chat.rooms.messages.promote');
    Route::post('/update-tim/rooms/{dailyTask}/read', [DailyTaskController::class, 'markTeamRoomRead'])->name('team-chat.rooms.read');
    Route::get('/update-tim/rooms/{dailyTask}/messages/{message}/attachment', [DailyTaskController::class, 'showTeamRoomAttachment'])->name('team-chat.rooms.attachments.show');
    Route::middleware('role:administrator')->group(function (): void {
        Route::post('/update-tim/groups', [DailyTaskController::class, 'storeGroup'])->middleware('throttle:30,1')->name('team-chat.groups.store');
        Route::patch('/update-tim/groups/{dailyTask}', [DailyTaskController::class, 'updateGroup'])->middleware('throttle:30,1')->name('team-chat.groups.update');
        Route::delete('/update-tim/groups/{dailyTask}', [DailyTaskController::class, 'destroyGroup'])->middleware('throttle:30,1')->name('team-chat.groups.destroy');
    });
    Route::post('/access-requests', [AccessController::class, 'store'])->middleware('throttle:10,1')->name('access-requests.store');
    Route::get('/live/pulse', LivePulseController::class)->middleware('throttle:180,1')->name('live.pulse');
    Route::get('/activity', [AccessController::class, 'feed'])->name('activity.feed');
    Route::post('/activity/read', [AccessController::class, 'markRead'])->name('activity.read');
    // Halaman Riwayat Aktivitas: log siapa input dan siapa edit (semua peran).
    Route::get('/riwayat-aktivitas', [ActivityLogController::class, 'index'])->middleware('throttle:120,1')->name('activity-log.index');
    Route::get('/riwayat-data/{type}/{id}', [RecordHistoryController::class, 'show'])->whereNumber('id')->middleware('throttle:120,1')->name('record-history.show');

    // SOP Zikra: Analisis Marketplace, Operasional dan Affiliate, Asisten Konten, QC Pesanan.
    require __DIR__.'/agents.php';

    // Bot grup komunitas WhatsApp: pantau, setujui grup, dan balas manual. Owner dan Administrator,
    // plus Karyawan yang ditunjuk sebagai CS grup; pembatasannya ada di WaGroupController::middleware().
    Route::middleware('role:owner,administrator,karyawan')->group(function (): void {
            Route::get('/admin/wa-groups', [WaGroupController::class, 'index'])->name('admin.wa-groups.index');
            Route::get('/admin/wa-groups/live', [WaGroupController::class, 'live'])->middleware('throttle:60,1')->name('admin.wa-groups.live');
            Route::post('/admin/wa-groups/config', [WaGroupController::class, 'saveConfig'])->name('admin.wa-groups.config');
            Route::post('/admin/wa-groups/announcements', [WaGroupController::class, 'storeAnnouncement'])->middleware('throttle:30,1')->name('admin.wa-groups.announcements.store');
            Route::post('/admin/wa-groups/announcements/{announcement}/cancel', [WaGroupController::class, 'cancelAnnouncement'])->name('admin.wa-groups.announcements.cancel');
            Route::get('/admin/wa-groups/live-draft', [WaGroupController::class, 'liveDraft'])->middleware('throttle:30,1')->name('admin.wa-groups.live-draft');
            Route::post('/admin/wa-groups/{waGroupSession}/reply', [WaGroupController::class, 'reply'])->middleware('throttle:60,1')->name('admin.wa-groups.reply');
            Route::patch('/admin/wa-groups/{waGroupSession}', [WaGroupController::class, 'update'])->name('admin.wa-groups.update');
            Route::post('/admin/wa-groups/{waGroupSession}/read', [WaGroupController::class, 'markRead'])->name('admin.wa-groups.read');
            Route::post('/admin/wa-groups/messages/{waGroupMessage}/handled', [WaGroupController::class, 'markHandled'])->middleware('throttle:60,1')->name('admin.wa-groups.handled');
    });

    // Pusat pengetahuan: tetap khusus Owner dan Administrator.
    Route::middleware('role:owner,administrator')->group(function (): void {
            // Pusat pengetahuan toko untuk Chat Website, bot grup WA, dan AI asisten.
            Route::get('/pengetahuan', [KnowledgeController::class, 'index'])->name('knowledge.index');
            Route::post('/pengetahuan', [KnowledgeController::class, 'store'])->middleware('throttle:60,1')->name('knowledge.store');
            Route::put('/pengetahuan/{entry}', [KnowledgeController::class, 'update'])->middleware('throttle:60,1')->name('knowledge.update');
            Route::delete('/pengetahuan/{entry}', [KnowledgeController::class, 'destroy'])->name('knowledge.destroy');
    });

    // Panel admin junso.id di CRM, lewat Bridge bertanda tangan. Khusus Owner dan Administrator.
    Route::middleware(['role:owner,administrator', 'throttle:120,1'])
        ->prefix('/website-admin')
        ->name('website-admin.')
        ->controller(WebsiteAdminController::class)
        ->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('/detail/{kind}/{id}', 'show')->whereNumber('id')->name('show');
            Route::get('/biteship-balance', 'biteshipBalance')->name('biteship-balance');
            Route::get('/orders/{order}/proof/{proof}', 'proof')->whereNumber(['order', 'proof'])->name('orders.proof');
            Route::get('/orders/{order}/label', 'label')->whereNumber('order')->name('orders.label');
            Route::post('/orders/{order}/accept', 'acceptPayment')->whereNumber('order')->name('orders.accept');
            Route::post('/orders/{order}/reject', 'rejectPayment')->whereNumber('order')->name('orders.reject');
            Route::post('/orders/{order}/complete', 'completeOrder')->whereNumber('order')->name('orders.complete');
            Route::post('/orders/{order}/cancel', 'cancelOrder')->whereNumber('order')->name('orders.cancel');
            Route::post('/members/{member}/points', 'adjustPoints')->whereNumber('member')->name('members.points');
            Route::post('/memberships/{membership}/activate', 'activateMembership')->whereNumber('membership')->name('memberships.activate');
            Route::post('/memberships/{membership}/reject', 'rejectMembership')->whereNumber('membership')->name('memberships.reject');
            Route::post('/vouchers', 'storeVoucher')->name('vouchers.store');
            Route::post('/vouchers/{batch}', 'updateVoucher')->whereNumber('batch')->name('vouchers.update');
            Route::post('/vouchers/{batch}/delete', 'destroyVoucher')->whereNumber('batch')->name('vouchers.destroy');
            Route::get('/vouchers/{batch}/export', 'exportVoucher')->whereNumber('batch')->name('vouchers.export');
            Route::post('/vouchers/{batch}/codes', 'importVoucherCodes')->whereNumber('batch')->name('vouchers.codes.store');
            Route::post('/vouchers/{batch}/codes/{voucher}/delete', 'destroyVoucherCode')->whereNumber(['batch', 'voucher'])->name('vouchers.codes.destroy');
            Route::post('/products', 'storeProduct')->name('products.store');
            Route::post('/products/{product}', 'updateProduct')->whereNumber('product')->name('products.update');
            Route::post('/products/{product}/delete', 'destroyProduct')->whereNumber('product')->name('products.destroy');
            Route::post('/testimonials', 'storeTestimonial')->name('testimonials.store');
            Route::post('/testimonials/{testimonial}', 'updateTestimonial')->whereNumber('testimonial')->name('testimonials.update');
            Route::post('/testimonials/{testimonial}/delete', 'destroyTestimonial')->whereNumber('testimonial')->name('testimonials.destroy');
            Route::post('/pages', 'storePage')->name('pages.store');
            Route::post('/pages/{page}', 'updatePage')->whereNumber('page')->name('pages.update');
            Route::post('/pages/{page}/delete', 'destroyPage')->whereNumber('page')->name('pages.destroy');
            Route::post('/settings', 'updateSettings')->name('settings.update');
            Route::post('/settings/branding', 'updateBranding')->name('settings.branding');
            Route::post('/settings/banners', 'updateBanners')->name('settings.banners');
        });

    // Segarkan otomatis di latar belakang semua API terhubung saat aplikasi dibuka (maks 1x per 90 detik).
    // Jika Cron Job server sudah aktif (detak < 3 menit lalu), lewati agar worker PHP-FPM hosting tetap ringan.
    Route::post('/auto-refresh-apis', function () {
        if (app()->runningUnitTests()) {
            return response()->json(['ok' => true, 'triggered' => false]);
        }

        // CRM lokal memakai salinan token hosting: jangan perbarui token dari sini.
        if (\App\Support\PlatformCallGuard::active()) {
            return response()->json(['ok' => true, 'triggered' => false, 'reason' => 'local_guard']);
        }

        $heartbeat = \App\Models\CrmSetting::get('scheduler_last_heartbeat_at');
        if ($heartbeat) {
            try {
                if (\Illuminate\Support\Carbon::parse($heartbeat)->gt(now()->subMinutes(3))) {
                    return response()->json(['ok' => true, 'triggered' => false, 'reason' => 'cron_active']);
                }
            } catch (Throwable) {
            }
        }

        if (! Cache::add('crm:auto_bg_sync_lock', true, 300)) {
            return response()->json(['ok' => true, 'triggered' => false]);
        }

        // Jalankan hanya penyegaran token ringan agar worker web Hostinger tidak habis oleh sinkron berat.
        dispatch(function (): void {
            try {
                \App\Models\CrmSetting::set('browser_last_refresh_at', now()->toIso8601String());
                Artisan::call('crm:refresh-marketplace-tokens');
            } catch (\Throwable) {
                // Jangan ganggu sesi browser bila salah satu API eksternal sedang timeout.
            }
        })->afterResponse();

        return response()->json(['ok' => true, 'triggered' => true]);
    })->middleware('throttle:30,1')->name('auto-refresh-apis');

    // ------------------------------------------------------------------
    // 1. WORKSPACE ADMINISTRATOR (IT, Keamanan, User, API Key & Webhook)
    // ------------------------------------------------------------------
    Route::middleware('role:administrator')->group(function (): void {
        Route::get('/admin', [AdminDashboardController::class, 'index'])->name('admin.dashboard');

        Route::get('/users', [UserManagementController::class, 'index'])->name('users.index');
        Route::post('/users', [UserManagementController::class, 'store'])->name('users.store');
        Route::patch('/users/{user}', [UserManagementController::class, 'update'])->name('users.update');
        Route::post('/users/{user}/check-password', [UserManagementController::class, 'checkUserPassword'])->middleware('throttle:20,1')->name('users.check-password');
        Route::post('/users/{user}/reset-password', [UserManagementController::class, 'resetPassword'])->middleware('throttle:10,1')->name('users.reset-password');
        Route::post('/users/{user}/revoke-sessions', [UserManagementController::class, 'revokeUserSessions'])->name('users.revoke-sessions');
        Route::patch('/password-help/{passwordHelpRequest}/resolve', [PasswordHelpController::class, 'resolve'])->name('password-help.resolve');
        Route::delete('/users/{user}', [UserManagementController::class, 'destroy'])->name('users.destroy');
        Route::put('/users/{user}/permissions', [AccessController::class, 'updatePermissions'])->name('users.permissions.update');
        Route::post('/access-requests/{accessRequest}/decide', [AccessController::class, 'decide'])->name('access-requests.decide');

        Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
        Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');
        Route::post('/settings/marketplace-warehouse/tiktok/check', [SettingsController::class, 'checkTikTokWarehouses'])->middleware('throttle:15,1')->name('settings.marketplace-warehouse.tiktok.check');
        Route::post('/settings/marketplace-warehouse/shopee/check', [SettingsController::class, 'checkShopeeWarehouses'])->middleware('throttle:15,1')->name('settings.marketplace-warehouse.shopee.check');
        Route::post('/settings/tiktok-webhooks/check', [SettingsController::class, 'checkTikTokWebhooks'])->middleware('throttle:15,1')->name('settings.tiktok-webhooks.check');
        Route::post('/settings/tiktok-webhooks/register', [SettingsController::class, 'registerTikTokWebhooks'])->middleware('throttle:10,1')->name('settings.tiktok-webhooks.register');
        Route::get('/settings/tiktok-content/connect', [TikTokContentController::class, 'connect'])->name('tiktok-content.connect');
        Route::get('/settings/tiktok-content/callback', [TikTokContentController::class, 'callback'])->name('tiktok-content.callback');
        Route::post('/settings/tiktok-content/sync', [TikTokContentController::class, 'sync'])->middleware('throttle:10,1')->name('tiktok-content.sync');
        Route::delete('/settings/tiktok-content', [TikTokContentController::class, 'disconnect'])->name('tiktok-content.disconnect');
        Route::get('/settings/shopee-video/connect', [ShopeeMediaController::class, 'connectVideo'])->name('shopee-video.connect');
        Route::get('/settings/shopee-video/callback', [ShopeeMediaController::class, 'callbackVideo'])->name('shopee-video.callback');
        Route::post('/settings/shopee-video/sync', [ShopeeMediaController::class, 'syncVideo'])->middleware('throttle:10,1')->name('shopee-video.sync');
        Route::delete('/settings/shopee-video', [ShopeeMediaController::class, 'disconnectVideo'])->name('shopee-video.disconnect');
        Route::get('/settings/shopee-live/connect', [ShopeeMediaController::class, 'connectLive'])->name('shopee-live.connect');
        Route::get('/settings/shopee-live/callback', [ShopeeMediaController::class, 'callbackLive'])->name('shopee-live.callback');
        Route::delete('/settings/shopee-live', [ShopeeMediaController::class, 'disconnectLive'])->name('shopee-live.disconnect');
        Route::post('/settings/alerts/test', [SystemAlertController::class, 'testNotification'])->middleware('throttle:10,1')->name('settings.alerts.test');
        Route::get('/admin/alerts', [SystemAlertController::class, 'index'])->name('admin.alerts.index');
        Route::get('/admin/alerts/live', [SystemAlertController::class, 'live'])->name('admin.alerts.live');
        Route::post('/admin/alerts/check-health', [SystemAlertController::class, 'checkHealth'])->name('admin.alerts.check-health');
        Route::post('/admin/alerts/resolve-all', [SystemAlertController::class, 'resolveAll'])->name('admin.alerts.resolve-all');
        Route::post('/admin/alerts/{systemAlert}/resolve', [SystemAlertController::class, 'resolve'])->name('admin.alerts.resolve');
        Route::get('/admin/backups', [BackupController::class, 'index'])->name('admin.backups.index');
        Route::post('/admin/backups', [BackupController::class, 'store'])->middleware('throttle:6,1')->name('admin.backups.store');
        Route::get('/admin/backups/{filename}', [BackupController::class, 'download'])->where('filename', '[A-Za-z0-9._-]+')->name('admin.backups.download');
        Route::delete('/admin/backups/{filename}', [BackupController::class, 'destroy'])->where('filename', '[A-Za-z0-9._-]+')->name('admin.backups.destroy');
        Route::get('/admin/tokens', [AdminTokenMonitorController::class, 'index'])->name('admin.tokens.index');
        Route::get('/admin/tokens/live', [AdminTokenMonitorController::class, 'live'])->middleware('throttle:60,1')->name('admin.tokens.live');
        Route::post('/admin/tokens/check-ai', [AdminTokenMonitorController::class, 'checkAi'])->middleware('throttle:10,1')->name('admin.tokens.check-ai');
        Route::post('/admin/tokens/diagnostics', [AdminTokenMonitorController::class, 'runDiagnostics'])->middleware('throttle:10,1')->name('admin.tokens.diagnostics');
        Route::post('/admin/tokens/backup', [AdminTokenMonitorController::class, 'createBackup'])->middleware('throttle:10,1')->name('admin.tokens.backup');
        Route::get('/admin/tokens/backups/{filename}', [AdminTokenMonitorController::class, 'downloadBackup'])->where('filename', '[A-Za-z0-9._-]+')->name('admin.tokens.backups.download');
        Route::delete('/admin/tokens/backups/{filename}', [AdminTokenMonitorController::class, 'deleteBackup'])->where('filename', '[A-Za-z0-9._-]+')->name('admin.tokens.backups.destroy');
        Route::get('/admin/assistant-reports', [AssistantController::class, 'reports'])->name('admin.assistant-reports.index');
        Route::patch('/admin/assistant-reports/{assistantReport}', [AssistantController::class, 'resolveReport'])->name('admin.assistant-reports.resolve');
        Route::post('/settings/assistant/avatar', [AssistantController::class, 'uploadAvatar'])->name('settings.assistant.avatar');
        Route::delete('/settings/assistant/avatar', [AssistantController::class, 'removeAvatar'])->name('settings.assistant.avatar.remove');
        Route::post('/settings/assistant/test', [AssistantController::class, 'test'])->middleware('throttle:10,1')->name('settings.assistant.test');
        Route::post('/settings/assistant/briefing', [AssistantController::class, 'regenerateBriefing'])->middleware('throttle:10,1')->name('settings.assistant.briefing');

        Route::get('/channels', [ChannelController::class, 'index'])->name('channels.index');
        Route::get('/channels/shopee/callback', [ChannelController::class, 'shopeeCallback'])->name('channels.shopee.callback');
        Route::get('/channels/tiktok/callback', [ChannelController::class, 'tiktokCallback'])->name('channels.tiktok.callback');
        Route::post('/channels/sync-all', [ChannelController::class, 'syncAll'])->name('channels.sync-all');
        Route::patch('/channels/{channel}', [ChannelController::class, 'update'])->name('channels.update');
        Route::post('/channels/{channel}/test', [ChannelController::class, 'test'])->name('channels.test');
        Route::post('/channels/{channel}/refresh-token', [ChannelController::class, 'refreshToken'])->name('channels.refresh-token');
        Route::post('/channels/{channel}/sync-products', [ChannelController::class, 'syncProducts'])->name('channels.sync-products');
        Route::post('/channels/{channel}/sync-orders', [ChannelController::class, 'syncOrders'])->name('channels.sync-orders');
        Route::post('/channels/{channel}/sync-customers', [ChannelController::class, 'syncCustomers'])->name('channels.sync-customers');
        Route::post('/channels/{channel}/sync-analytics', [ChannelController::class, 'syncAnalytics'])->name('channels.sync-analytics');
        Route::post('/channels/{channel}/push-stock', [ChannelController::class, 'pushStock'])->name('channels.push-stock');

        Route::get('/sync-logs', [SyncLogController::class, 'index'])->name('sync-logs.index');
        Route::get('/admin/run-logs', [AdminRunLogController::class, 'index'])->name('admin.run-logs.index');
        Route::get('/admin/run-logs/live', [AdminRunLogController::class, 'live'])->middleware('throttle:60,1')->name('admin.run-logs.live');
        Route::post('/admin/run-logs/clear', [AdminRunLogController::class, 'clear'])->middleware('throttle:6,1')->name('admin.run-logs.clear');
        Route::get('/admin/run-logs/download', [AdminRunLogController::class, 'download'])->middleware('throttle:10,1')->name('admin.run-logs.download');
    });

    // ------------------------------------------------------------------
    // 2. WORKSPACE OWNER (Laporan Omzet Harian/Bulanan/Tahunan, Diagram, AI & Delegasi)
    // Mengubah data butuh izin per bagian dari Administrator (middleware "permission").
    // ------------------------------------------------------------------
    Route::middleware('role:owner')->group(function (): void {
        Route::get('/owner', [DashboardController::class, 'index'])->name('owner.dashboard');
        Route::post('/ai-summary', [DashboardController::class, 'aiSummary'])->middleware('throttle:10,1')->name('dashboard.ai-summary');
        Route::get('/reports/export', [DashboardController::class, 'exportCsv'])->name('reports.export');
        Route::get('/reports/executive-print', [DashboardController::class, 'executivePrint'])->name('reports.executive-print');
        Route::get('/owner/audit', [UserManagementController::class, 'ownerAudit'])->name('owner.audit');
        // Acara event: buat acara, input stok acara, mulai dan tutup acara hanya oleh Owner.
        Route::middleware('throttle:30,1')->group(function (): void {
            Route::post('/warehouse/events', [BoothEventController::class, 'store'])->name('warehouse.events.store');
            Route::post('/warehouse/events/{boothEvent}/stock', [BoothEventController::class, 'addStock'])->name('warehouse.events.stock');
            Route::post('/warehouse/events/{boothEvent}/start', [BoothEventController::class, 'start'])->name('warehouse.events.start');
            Route::post('/warehouse/events/{boothEvent}/close', [BoothEventController::class, 'close'])->name('warehouse.events.close');
        });
        Route::get('/accurate', [AccurateController::class, 'index'])->name('accurate.index');
        Route::post('/accurate/analyze', [AccurateController::class, 'analyze'])->middleware('throttle:6,10')->name('accurate.analyze');

        Route::post('/tasks/{dailyTask}/repeat-today', [DailyTaskController::class, 'duplicateToday'])->name('tasks.repeat-today');
        Route::patch('/tasks/{dailyTask}/pin', [DailyTaskController::class, 'togglePin'])->name('tasks.pin');
        Route::post('/tasks/weekly-recap/regenerate', [DailyTaskController::class, 'regenerateRecap'])->middleware('throttle:5,10')->name('tasks.weekly-recap.regenerate');
        Route::get('/inventory/export-accurate', [InventoryController::class, 'exportAccurateCsv'])->name('inventory.accurate.export');
        Route::post('/inventory/push-all-web', [InventoryController::class, 'pushAllWeb'])->middleware('permission:stock.manage')->name('inventory.push-all-web');

        Route::get('/finance', [FinanceErpController::class, 'index'])->name('finance.index');
        Route::get('/finance/blended-roas', [TikTokAdsController::class, 'summary'])->name('finance.blended-roas');
        Route::post('/finance/tiktok-ads/sync', [TikTokAdsController::class, 'sync'])->middleware('throttle:10,1')->name('finance.tiktok-ads.sync');
        Route::post('/finance/meta-ads/sync', [TikTokAdsController::class, 'syncMeta'])->middleware('throttle:10,1')->name('finance.meta-ads.sync');
        Route::post('/finance/tiktok-ads/manual', [TikTokAdsController::class, 'storeManual'])->middleware('throttle:30,1')->name('finance.tiktok-ads.manual');
        Route::middleware('permission:finance.manage')->group(function (): void {
            Route::post('/finance/expenses', [FinanceErpController::class, 'storeExpense'])->name('finance.expenses.store');
            Route::post('/finance/import-accurate', [FinanceErpController::class, 'importAccurateBank'])->name('finance.accurate.import');
            Route::delete('/finance/expenses/{expense}', [FinanceErpController::class, 'destroyExpense'])->name('finance.expenses.destroy');
            Route::put('/finance/sku-costs', [FinanceErpController::class, 'updateSkuCosts'])->name('finance.sku-costs.update');
            Route::post('/finance/reconcile-tiktok', [FinanceErpController::class, 'reconcileTikTok'])->middleware('throttle:10,1')->name('finance.reconcile-tiktok');
            Route::post('/finance/reconcile-shopee', [FinanceErpController::class, 'reconcileShopee'])->middleware('throttle:10,1')->name('finance.reconcile-shopee');
        });

        Route::middleware('permission:warehouse.manage')->group(function (): void {
            Route::post('/warehouse/purchase-orders', [WarehouseErpController::class, 'storePo'])->name('warehouse.po.store');
            Route::patch('/warehouse/purchase-orders/{purchaseOrder}/cancel', [WarehouseErpController::class, 'cancelPo'])->name('warehouse.po.cancel');
            Route::post('/warehouse/opnames', [WarehouseErpController::class, 'storeOpname'])->name('warehouse.opname.store');
            Route::post('/warehouse/opnames/{stockOpname}/approve', [WarehouseErpController::class, 'approveOpname'])->name('warehouse.opname.approve');
        });

        Route::middleware('permission:orders.manage')->group(function (): void {
            Route::post('/orders/channels/{channel}/link-skus', [OrderController::class, 'linkChannelSkus'])->name('orders.channels.link-skus');
        });
        Route::post('/sales-analytics/tasks', [SalesAnalyticsController::class, 'createTask'])->name('sales-analytics.tasks.store');
    });

    // ------------------------------------------------------------------
    // 3. WORKSPACE KARYAWAN (Operasional Harian, Packing, Stok & CRM tanpa Omzet)
    // ------------------------------------------------------------------
    Route::middleware('role:karyawan')->group(function (): void {
        Route::get('/karyawan', [KaryawanDashboardController::class, 'index'])->name('karyawan.dashboard');
    });

    // Produk & harga jual: boleh dilihat Owner, Karyawan, dan Administrator;
    // diubah hanya oleh yang diberi izin "Ubah produk & harga jual".
    Route::middleware('role:owner,karyawan,administrator')->group(function (): void {
        Route::get('/inventory', [InventoryController::class, 'index'])->name('inventory.index');

        // Chat Website junso.id (Bot AI + Handover ke Admin/Owner/Karyawan di Dashboard CRM).
        Route::get('/web-chat', [WebChatController::class, 'index'])->name('web-chat.index');
        Route::get('/web-chat/live', [WebChatController::class, 'live'])->middleware('throttle:120,1')->name('web-chat.live');
        Route::post('/web-chat/{session}/reply', [WebChatController::class, 'reply'])->middleware('throttle:60,1')->name('web-chat.reply');
        Route::post('/web-chat/{session}/draft-ai', [WebChatController::class, 'draftAi'])->middleware('throttle:20,1')->name('web-chat.draft-ai');
        Route::post('/web-chat/{session}/takeover', [WebChatController::class, 'takeover'])->middleware('throttle:30,1')->name('web-chat.takeover');
        Route::post('/web-chat/{session}/resume-bot', [WebChatController::class, 'resumeBot'])->middleware('throttle:30,1')->name('web-chat.resume-bot');
        Route::post('/web-chat/{session}/close', [WebChatController::class, 'close'])->middleware('throttle:30,1')->name('web-chat.close');
        Route::post('/web-chat/{session}/read', [WebChatController::class, 'markRead'])->middleware('throttle:120,1')->name('web-chat.read');

        // Tim AI Marketing: hak menjalankan dan memutuskan dicek di controller (Owner, Administrator, atau izin Karyawan).
        Route::get('/ai-marketing', [AiMarketingController::class, 'index'])->name('ai-marketing.index');
        Route::get('/ai-marketing/demo', [AiMarketingController::class, 'demo'])->name('ai-marketing.demo');
        Route::get('/ai-marketing/jobs/{aiMarketingJob}', [AiMarketingController::class, 'show'])->name('ai-marketing.show');
        Route::get('/ai-marketing/jobs/{aiMarketingJob}/video', [AiMarketingController::class, 'video'])->name('ai-marketing.video');
        Route::post('/ai-marketing/videos/chunk', [AiMarketingController::class, 'uploadVideoChunk'])->middleware('throttle:240,1')->name('ai-marketing.videos.chunk');
        Route::post('/ai-marketing/jobs', [AiMarketingController::class, 'store'])->middleware('throttle:10,1')->name('ai-marketing.store');
        Route::post('/ai-marketing/jobs/{aiMarketingJob}/advance', [AiMarketingController::class, 'advance'])->middleware('throttle:60,1')->name('ai-marketing.advance');
        Route::post('/ai-marketing/jobs/{aiMarketingJob}/continue', [AiMarketingController::class, 'continue'])->name('ai-marketing.continue');
        Route::post('/ai-marketing/jobs/{aiMarketingJob}/retry', [AiMarketingController::class, 'retry'])->middleware('throttle:20,1')->name('ai-marketing.retry');
        Route::post('/ai-marketing/jobs/{aiMarketingJob}/stop', [AiMarketingController::class, 'stop'])->name('ai-marketing.stop');
        Route::post('/ai-marketing/jobs/{aiMarketingJob}/revise', [AiMarketingController::class, 'revise'])->middleware('throttle:20,1')->name('ai-marketing.revise');
        Route::post('/ai-marketing/jobs/{aiMarketingJob}/send', [AiMarketingController::class, 'send'])->middleware('throttle:20,1')->name('ai-marketing.send');
        Route::put('/ai-marketing/brand', [AiMarketingController::class, 'updateBrand'])->name('ai-marketing.brand.update');
        Route::put('/ai-marketing/products/{masterSku}', [AiMarketingController::class, 'updateProductFacts'])->name('ai-marketing.products.update');
        Route::put('/ai-marketing/settings', [AiMarketingController::class, 'updateSettings'])->name('ai-marketing.settings.update');

        // Data Akun Affiliate, Halaman Kelola Form Terpisah, & Live JSON Auto-Update.
        Route::get('/affiliates', [AffiliateHubController::class, 'index'])->name('affiliates.index');
        Route::get('/affiliates/forms', [AffiliateHubController::class, 'forms'])->name('affiliates.forms');
        Route::get('/affiliates/live', [AffiliateHubController::class, 'live'])->middleware('throttle:120,1')->name('affiliates.live');
        Route::get('/affiliates/export', [AffiliateHubController::class, 'exportCsv'])->name('affiliates.export');

        // Formulir dan data affiliate: Owner, Admin, dan semua Karyawan boleh mengubah. Hapus tetap Owner dan Admin.
        Route::post('/affiliates/forms', [AffiliateHubController::class, 'storeForm'])->name('affiliates.forms.store');
        Route::put('/affiliates/forms/{affiliateForm}', [AffiliateHubController::class, 'updateForm'])->name('affiliates.forms.update');
        Route::patch('/affiliates/forms/{affiliateForm}/toggle', [AffiliateHubController::class, 'toggleForm'])->name('affiliates.forms.toggle');
        Route::put('/affiliates/submissions/{submission}', [AffiliateHubController::class, 'updateSubmission'])->middleware('throttle:60,1')->name('affiliates.submissions.update');
        Route::get('/affiliates/submissions/{submission}/screenshots/{shot}', [AffiliateHubController::class, 'showScreenshot'])
            ->where('shot', '[a-z0-9]{6,40}')
            ->name('affiliates.submissions.screenshot');

        // Pusat Kendali TikTok Shop Affiliate Seller Platform (baca, kelola sampel, cari kreator, dan inbox chat kreator).
        Route::get('/affiliates/tiktok-platform/bootstrap', [TikTokAffiliatePlatformController::class, 'bootstrap'])
            ->name('affiliates.tiktok-platform.bootstrap');
        Route::get('/affiliates/tiktok-platform/live-counts', [TikTokAffiliatePlatformController::class, 'liveCounts'])
            ->middleware('throttle:60,1')
            ->name('affiliates.tiktok-platform.live-counts');
        Route::get('/affiliates/tiktok-platform/open-collaborations', [TikTokAffiliatePlatformController::class, 'openCollaborations'])
            ->name('affiliates.tiktok-platform.open.index');
        Route::get('/affiliates/tiktok-platform/open-collaborations/sample-rules', [TikTokAffiliatePlatformController::class, 'openSampleRules'])
            ->name('affiliates.tiktok-platform.open.sample-rules.index');
        Route::get('/affiliates/tiktok-platform/open-collaborations/creators', [TikTokAffiliatePlatformController::class, 'openCreatorContent'])
            ->name('affiliates.tiktok-platform.open.creators');
        Route::get('/affiliates/tiktok-platform/target-collaborations', [TikTokAffiliatePlatformController::class, 'targetCollaborations'])
            ->name('affiliates.tiktok-platform.target.index');
        Route::get('/affiliates/tiktok-platform/target-collaborations/{collaborationId}', [TikTokAffiliatePlatformController::class, 'targetCollaborationDetail'])
            ->name('affiliates.tiktok-platform.target.show');
        Route::post('/affiliates/tiktok-platform/target-collaborations/{collaborationId}/link', [TikTokAffiliatePlatformController::class, 'generateTargetLink'])
            ->middleware('throttle:30,1')
            ->name('affiliates.tiktok-platform.target.link');
        Route::get('/affiliates/tiktok-platform/sample-applications', [TikTokAffiliatePlatformController::class, 'sampleApplications'])
            ->name('affiliates.tiktok-platform.samples.index');
        Route::get('/affiliates/tiktok-platform/sample-applications/{applicationId}/fulfillments', [TikTokAffiliatePlatformController::class, 'sampleFulfillments'])
            ->name('affiliates.tiktok-platform.samples.fulfillments');
        Route::post('/affiliates/tiktok-platform/sample-applications/{applicationId}/review', [TikTokAffiliatePlatformController::class, 'reviewSampleApplication'])
            ->middleware(['role:owner,karyawan', 'permission:orders.manage,owner', 'throttle:30,1'])
            ->name('affiliates.tiktok-platform.samples.review');
        Route::get('/affiliates/tiktok-platform/creators/discover', [TikTokAffiliatePlatformController::class, 'discoverCreators'])
            ->middleware('throttle:30,1')
            ->name('affiliates.tiktok-platform.creators.discover');
        Route::get('/affiliates/tiktok-platform/creators/{creatorUserId}/performance', [TikTokAffiliatePlatformController::class, 'creatorPerformance'])
            ->middleware('throttle:30,1')
            ->name('affiliates.tiktok-platform.creators.performance');
        Route::post('/affiliates/tiktok-platform/creators/import', [TikTokAffiliatePlatformController::class, 'importDiscoveredCreator'])
            ->middleware('throttle:30,1')
            ->name('affiliates.tiktok-platform.creators.import');
        Route::get('/affiliates/tiktok-platform/conversations', [TikTokAffiliatePlatformController::class, 'conversations'])
            ->name('affiliates.tiktok-platform.inbox.index');
        Route::post('/affiliates/tiktok-platform/conversations/hydrate-previews', [TikTokAffiliatePlatformController::class, 'hydrateConversationPreviews'])
            ->middleware('throttle:60,1')
            ->name('affiliates.tiktok-platform.inbox.hydrate-previews');
        Route::post('/affiliates/tiktok-platform/conversations', [TikTokAffiliatePlatformController::class, 'startConversation'])
            ->middleware('throttle:30,1')
            ->name('affiliates.tiktok-platform.inbox.start');
        Route::get('/affiliates/tiktok-platform/conversations/{conversationId}/messages', [TikTokAffiliatePlatformController::class, 'conversationMessages'])
            ->name('affiliates.tiktok-platform.inbox.messages');
        Route::post('/affiliates/tiktok-platform/conversations/{conversationId}/messages', [TikTokAffiliatePlatformController::class, 'sendMessage'])
            ->middleware('throttle:30,1')
            ->name('affiliates.tiktok-platform.inbox.send');
        Route::post('/affiliates/tiktok-platform/conversations/{conversationId}/read', [TikTokAffiliatePlatformController::class, 'markConversationRead'])
            ->middleware('throttle:60,1')
            ->name('affiliates.tiktok-platform.inbox.read');
        Route::post('/affiliates/tiktok-platform/inbox/ai-reply', [TikTokAffiliatePlatformController::class, 'draftAiInboxReply'])
            ->middleware('throttle:20,1')
            ->name('affiliates.tiktok-platform.inbox.ai-reply');
        Route::get('/affiliates/tiktok-platform/orders', [TikTokAffiliatePlatformController::class, 'affiliateOrders'])
            ->name('affiliates.tiktok-platform.orders.index');
        Route::post('/affiliates/tiktok-platform/orders/sync', [TikTokAffiliatePlatformController::class, 'syncAffiliateOrders'])
            ->middleware('throttle:15,1')
            ->name('affiliates.tiktok-platform.orders.sync');

        // Auto-Chat Outreach dan AI Auto-Reply Inbox Kreator TikTok:
        // Baca status tersedia untuk Administrator, Owner, dan Karyawan (Karyawan melihat tombol Minta Akses sebelum disetujui).
        Route::get('/affiliates/auto-chat', [AffiliateAutoChatController::class, 'index'])
            ->name('affiliates.auto-chat.index');
        Route::get('/affiliates/auto-chat/data', [AffiliateAutoChatController::class, 'data'])
            ->name('affiliates.auto-chat.data');
        Route::get('/affiliates/auto-chat/inbox-states', [AffiliateAutoChatController::class, 'inboxStates'])
            ->name('affiliates.auto-chat.inbox-states');

        // Seluruh perubahan data penawaran, template, simulasi, antrean, dan kirim AI wajib izin `affiliate.auto_chat` (Owner & Administrator otomatis boleh).
        Route::middleware('permission:affiliate.auto_chat,owner,administrator')->group(function (): void {
            Route::put('/affiliates/auto-chat/settings', [AffiliateAutoChatController::class, 'updateSettings'])
                ->middleware('throttle:30,1')
                ->name('affiliates.auto-chat.settings.update');
            Route::post('/affiliates/auto-chat/simulate-outreach', [AffiliateAutoChatController::class, 'simulateOutreach'])
                ->middleware('throttle:30,1')
                ->name('affiliates.auto-chat.simulate-outreach');
            Route::post('/affiliates/auto-chat/simulate-reply', [AffiliateAutoChatController::class, 'simulateReply'])
                ->middleware('throttle:30,1')
                ->name('affiliates.auto-chat.simulate-reply');
            Route::post('/affiliates/auto-chat/jobs/enqueue', [AffiliateAutoChatController::class, 'enqueue'])
                ->middleware('throttle:20,1')
                ->name('affiliates.auto-chat.jobs.enqueue');
            Route::post('/affiliates/auto-chat/jobs/process', [AffiliateAutoChatController::class, 'processQueue'])
                ->middleware('throttle:15,1')
                ->name('affiliates.auto-chat.jobs.process');
            Route::post('/affiliates/auto-chat/jobs/{job}/cancel', [AffiliateAutoChatController::class, 'cancelJob'])
                ->whereNumber('job')
                ->middleware('throttle:30,1')
                ->name('affiliates.auto-chat.jobs.cancel');
            Route::post('/affiliates/auto-chat/inbox/scan', [AffiliateAutoChatController::class, 'scanInbox'])
                ->middleware('throttle:15,1')
                ->name('affiliates.auto-chat.inbox.scan');
            Route::post('/affiliates/auto-chat/inbox/{state}/approve', [AffiliateAutoChatController::class, 'approveDraft'])
                ->whereNumber('state')
                ->middleware('throttle:30,1')
                ->name('affiliates.auto-chat.inbox.approve');
            Route::post('/affiliates/auto-chat/inbox/{state}/dismiss', [AffiliateAutoChatController::class, 'dismissState'])
                ->whereNumber('state')
                ->middleware('throttle:30,1')
                ->name('affiliates.auto-chat.inbox.dismiss');
        });

        // Fitur Lanjutan TikTok Shop (Editor Produk + Diagnosa + AI, Analitik Toko/Produk + Diagnosis AI, Retur -> QC, Pantauan Konten Kreator).
        Route::get('/tiktok-suite/products/{productId}', [TikTokStoreSuiteController::class, 'productDetail'])
            ->name('tiktok-suite.products.show');
        Route::get('/tiktok-suite/products/{productId}/diagnose', [TikTokStoreSuiteController::class, 'diagnoseProduct'])
            ->middleware('throttle:20,1')
            ->name('tiktok-suite.products.diagnose');
        Route::post('/tiktok-suite/products/ai-copy', [TikTokStoreSuiteController::class, 'generateAiProductCopy'])
            ->middleware('throttle:20,1')
            ->name('tiktok-suite.products.ai-copy');
        Route::get('/tiktok-suite/analytics', [TikTokStoreSuiteController::class, 'analytics'])
            ->name('tiktok-suite.analytics');
        Route::post('/tiktok-suite/analytics/diagnose', [TikTokStoreSuiteController::class, 'diagnoseAnalytics'])
            ->middleware('throttle:15,1')
            ->name('tiktok-suite.analytics.diagnose');
        Route::get('/tiktok-suite/returns', [TikTokStoreSuiteController::class, 'returns'])
            ->name('tiktok-suite.returns.index');
        Route::post('/tiktok-suite/returns/sync-qc', [TikTokStoreSuiteController::class, 'syncReturnsToQc'])
            ->middleware('throttle:20,1')
            ->name('tiktok-suite.returns.sync-qc');
        Route::get('/tiktok-suite/creator-content', [TikTokStoreSuiteController::class, 'creatorContent'])
            ->name('tiktok-suite.creator-content.index');
        Route::post('/tiktok-suite/creator-content/remind', [TikTokStoreSuiteController::class, 'remindPendingSamples'])
            ->middleware('throttle:15,1')
            ->name('tiktok-suite.creator-content.remind');

        // Inbox Chat Pembeli Omnichannel (CS TikTok Shop, CS Shopee, Follow-up WA 1-on-1, dan Bantu Tulis AI CS).
        Route::prefix('/cs')->name('cs.')->group(function (): void {
            Route::get('/tiktok/conversations', [OmnichannelCsController::class, 'tiktokConversations'])->name('tiktok.conversations');
            Route::post('/tiktok/conversations/start', [OmnichannelCsController::class, 'tiktokStartConversation'])->middleware('throttle:30,1')->name('tiktok.start');
            Route::get('/tiktok/conversations/{conversationId}/messages', [OmnichannelCsController::class, 'tiktokMessages'])->name('tiktok.messages');
            Route::post('/tiktok/conversations/{conversationId}/reply', [OmnichannelCsController::class, 'tiktokReply'])->middleware('throttle:30,1')->name('tiktok.reply');
            Route::post('/tiktok/conversations/{conversationId}/image', [OmnichannelCsController::class, 'tiktokUploadImage'])->middleware('throttle:20,1')->name('tiktok.image');
            Route::post('/tiktok/conversations/{conversationId}/read', [OmnichannelCsController::class, 'tiktokMarkRead'])->middleware('throttle:60,1')->name('tiktok.read');
            Route::get('/tiktok/performance', [OmnichannelCsController::class, 'tiktokPerformance'])->middleware('throttle:20,1')->name('tiktok.performance');
            Route::get('/tiktok/orders/{order}/tracking', [OmnichannelCsController::class, 'tiktokOrderTracking'])->whereNumber('order')->middleware('throttle:30,1')->name('tiktok.order-tracking');
            Route::get('/shopee/conversations', [OmnichannelCsController::class, 'shopeeConversations'])->name('shopee.conversations');
            Route::get('/shopee/conversations/{conversationId}/messages', [OmnichannelCsController::class, 'shopeeMessages'])->name('shopee.messages');
            Route::post('/shopee/reply', [OmnichannelCsController::class, 'shopeeReply'])->middleware('throttle:30,1')->name('shopee.reply');
            Route::get('/whatsapp/queue', [OmnichannelCsController::class, 'waQueue'])
                ->middleware('role:owner,karyawan')
                ->name('whatsapp.queue');
            Route::post('/whatsapp/send', [OmnichannelCsController::class, 'waSend'])
                ->middleware(['role:owner,karyawan', 'permission:orders.manage,owner', 'throttle:30,1'])
                ->name('whatsapp.send');
            Route::post('/ai-reply', [OmnichannelCsController::class, 'aiReply'])->middleware('throttle:20,1')->name('ai-reply');
        });

        // Retur Fisik Gudang (Inspeksi Restock vs Write-Off HPP) dan Sinkron Retur Shopee ke QC.
        Route::prefix('/qc/returns')->name('qc.returns.')->middleware('role:owner,karyawan')->group(function (): void {
            Route::get('/', [ReturnInspectionController::class, 'index'])->name('index');
            Route::middleware('permission:warehouse.manage,owner')->group(function (): void {
                Route::post('/sync-shopee', [ReturnInspectionController::class, 'syncShopee'])->middleware('throttle:15,1')->name('sync-shopee');
                Route::post('/', [ReturnInspectionController::class, 'store'])->middleware('throttle:30,1')->name('store');
                Route::post('/{inspection}/decide', [ReturnInspectionController::class, 'decide'])->middleware('throttle:30,1')->name('decide');
            });
        });

        // Shopee Store Suite (Editor Produk + AI, Analisis Performa Produk + Diagnosis AI, dan Shopee Affiliate AMS).
        Route::prefix('/shopee-suite')->name('shopee-suite.')->group(function (): void {
            Route::get('/listings', [ShopeeStoreSuiteController::class, 'listings'])->name('listings');
            Route::get('/products/{itemId}', [ShopeeStoreSuiteController::class, 'productDetail'])->name('products.show');
            Route::post('/products/ai-copy', [ShopeeStoreSuiteController::class, 'aiCopy'])->middleware('throttle:20,1')->name('products.ai-copy');
            Route::get('/analytics', [ShopeeStoreSuiteController::class, 'analytics'])->name('analytics');
            Route::post('/analytics/diagnose', [ShopeeStoreSuiteController::class, 'diagnose'])->middleware('throttle:15,1')->name('analytics.diagnose');
            Route::get('/affiliate', [ShopeeStoreSuiteController::class, 'affiliate'])->name('affiliate');
        });

        // Target Penjualan Bulanan, KPI Tim, dan Komisi Host LIVE (angka Rupiah disaring ketat khusus Owner di service).
        Route::get('/sales-targets', [SalesTargetController::class, 'index'])->name('sales-targets.index');

        // Ringkasan Automasi Retensi Pelanggan dan Klaim Poin Lintas Kanal (khusus Owner & Karyawan; PII pelanggan tidak dibuka untuk Admin).
        Route::get('/customers/retention', [RetentionLoyaltyController::class, 'overview'])
            ->middleware('role:owner,karyawan')
            ->name('customers.retention.overview');

        Route::middleware('permission:products.edit')->group(function (): void {
            Route::post('/inventory/skus', [InventoryController::class, 'storeSku'])->name('inventory.skus.store');
            Route::put('/inventory/skus/{masterSku}', [InventoryController::class, 'updateSku'])->name('inventory.skus.update');
            Route::post('/inventory/import-accurate', [InventoryController::class, 'importAccurateCsv'])->name('inventory.accurate.import');
            Route::post('/inventory/skus/{masterSku}/listings', [InventoryController::class, 'linkListing'])->name('inventory.listings.store');
            Route::patch('/inventory/listings/{listing}', [InventoryController::class, 'toggleListing'])->name('inventory.listings.toggle');
            Route::patch('/inventory/listings/{listing}/remap', [InventoryController::class, 'remapListing'])->name('inventory.listings.remap');

            // Kendali harga & promo toko online (TikTok Shop, Shopee, Website junso.id).
            Route::post('/inventory/storefront/listings/{listing}/price', [StorefrontControlController::class, 'updatePrice'])
                ->middleware('throttle:60,1')
                ->name('inventory.storefront.listings.price');
            Route::post('/inventory/storefront/promotions', [StorefrontControlController::class, 'storePromotion'])
                ->middleware('throttle:30,1')
                ->name('inventory.storefront.promotions.store');
            Route::post('/inventory/storefront/promotions/{promotion}/push', [StorefrontControlController::class, 'pushPromotion'])
                ->middleware('throttle:20,1')
                ->name('inventory.storefront.promotions.push');
            Route::post('/inventory/storefront/promotions/{promotion}/end', [StorefrontControlController::class, 'endPromotion'])
                ->middleware('throttle:20,1')
                ->name('inventory.storefront.promotions.end');
        });

        Route::post('/inventory/storefront/listings/{listing}/stock', [StorefrontControlController::class, 'updateStock'])
            ->middleware(['permission:stock.manage,owner,administrator', 'throttle:60,1'])
            ->name('inventory.storefront.listings.stock');
    });

    // Pengelolaan Form Builder, Edit Data Akun Affiliate, & Sinkronisasi/Verifikasi TikTok Affiliate (khusus Owner & Administrator).
    Route::middleware('role:owner,administrator')->group(function (): void {
        Route::get('/alerts/live', [SystemAlertController::class, 'live'])->middleware('throttle:60,1')->name('alerts.live');
        Route::post('/live/check-connections', [LivePageController::class, 'checkConnections'])->middleware('throttle:15,1')->name('live.check-connections');
        Route::post('/live/shopee-session', [ShopeeMediaController::class, 'syncLiveSession'])->middleware('throttle:20,1')->name('live.shopee-session');
        Route::post('/sync-all-apis', [ChannelController::class, 'syncAll'])->middleware('throttle:10,1')->name('sync-all-apis');
        Route::post('/affiliates/sync-tiktok', [AffiliateHubController::class, 'syncTikTok'])->middleware('throttle:10,1')->name('affiliates.sync-tiktok');
        Route::post('/affiliates/verify-tiktok-all', [AffiliateHubController::class, 'verifyAllSubmissions'])->middleware('throttle:10,1')->name('affiliates.verify-tiktok-all');
        Route::post('/affiliates/lookup-creator', [AffiliateHubController::class, 'lookupCreator'])->middleware('throttle:30,1')->name('affiliates.lookup-creator');
        Route::post('/affiliates/import-creator', [AffiliateHubController::class, 'importCreator'])->name('affiliates.import-creator');
        Route::post('/affiliates/import-all-detected', [AffiliateHubController::class, 'importAllDetected'])->name('affiliates.import-all-detected');
        Route::post('/affiliates/submissions/{submission}/verify-tiktok', [AffiliateHubController::class, 'verifySubmission'])->middleware('throttle:20,1')->name('affiliates.submissions.verify-tiktok');
        Route::delete('/affiliates/forms/{affiliateForm}', [AffiliateHubController::class, 'destroyForm'])->name('affiliates.forms.destroy');
        Route::delete('/affiliates/submissions/{submission}', [AffiliateHubController::class, 'destroySubmission'])->name('affiliates.submissions.destroy');

        // Manage Affiliate Tracking Links (Buat, Aktif/Nonaktif, Generate TikTok API Link, Hapus).
        Route::post('/affiliates/tracking-links', [AffiliateTrackingLinkController::class, 'store'])->name('affiliates.tracking-links.store');
        Route::patch('/affiliates/tracking-links/{trackingLink}/toggle', [AffiliateTrackingLinkController::class, 'toggle'])->name('affiliates.tracking-links.toggle');
        Route::post('/affiliates/tracking-links/{trackingLink}/tiktok-link', [AffiliateTrackingLinkController::class, 'regenerateTikTokLink'])->middleware('throttle:20,1')->name('affiliates.tracking-links.tiktok-link');
        Route::delete('/affiliates/tracking-links/{trackingLink}', [AffiliateTrackingLinkController::class, 'destroy'])->name('affiliates.tracking-links.destroy');

        // Pengaturan Komisi Open Collaboration, Aturan Sampel, dan Kampanye Target Collaboration (khusus Owner & Administrator).
        Route::post('/affiliates/tiktok-platform/open-collaborations', [TikTokAffiliatePlatformController::class, 'saveOpenCollaboration'])
            ->middleware('throttle:30,1')
            ->name('affiliates.tiktok-platform.open.save');
        Route::post('/affiliates/tiktok-platform/open-collaborations/sample-rules', [TikTokAffiliatePlatformController::class, 'saveOpenSampleRule'])
            ->middleware('throttle:30,1')
            ->name('affiliates.tiktok-platform.open.sample-rules.save');
        Route::post('/affiliates/tiktok-platform/open-collaborations/{openCollaborationId}/remove-creator', [TikTokAffiliatePlatformController::class, 'removeOpenCreator'])
            ->middleware('throttle:30,1')
            ->name('affiliates.tiktok-platform.open.remove-creator');
        Route::delete('/affiliates/tiktok-platform/open-collaborations/{productId}', [TikTokAffiliatePlatformController::class, 'deleteOpenCollaboration'])
            ->middleware('throttle:30,1')
            ->name('affiliates.tiktok-platform.open.destroy');
        Route::post('/affiliates/tiktok-platform/target-collaborations', [TikTokAffiliatePlatformController::class, 'createTargetCollaboration'])
            ->middleware('throttle:20,1')
            ->name('affiliates.tiktok-platform.target.store');
        Route::put('/affiliates/tiktok-platform/target-collaborations/{collaborationId}', [TikTokAffiliatePlatformController::class, 'updateTargetCollaboration'])
            ->middleware('throttle:20,1')
            ->name('affiliates.tiktok-platform.target.update');
        Route::delete('/affiliates/tiktok-platform/target-collaborations/{collaborationId}', [TikTokAffiliatePlatformController::class, 'deleteTargetCollaboration'])
            ->middleware('throttle:20,1')
            ->name('affiliates.tiktok-platform.target.destroy');
        Route::post('/tiktok-suite/products/{productId}', [TikTokStoreSuiteController::class, 'saveProductContent'])
            ->middleware('throttle:20,1')
            ->name('tiktok-suite.products.update');
        Route::post('/tiktok-suite/returns/{returnId}/review', [TikTokStoreSuiteController::class, 'reviewReturn'])
            ->middleware('throttle:20,1')
            ->name('tiktok-suite.returns.review');
        Route::post('/tiktok-suite/cancellations/{cancelId}/review', [TikTokStoreSuiteController::class, 'reviewCancellation'])
            ->middleware('throttle:20,1')
            ->name('tiktok-suite.cancellations.review');

        // Simpan pembaruan judul dan deskripsi produk Shopee langsung ke Shopee Open API.
        Route::post('/shopee-suite/products/{itemId}', [ShopeeStoreSuiteController::class, 'updateProduct'])
            ->middleware('throttle:20,1')
            ->name('shopee-suite.products.update');

        // Kelola target penjualan, KPI tim, dan aturan komisi Host LIVE.
        Route::post('/sales-targets', [SalesTargetController::class, 'store'])
            ->middleware('throttle:30,1')
            ->name('sales-targets.store');
        Route::delete('/sales-targets/{salesTarget}', [SalesTargetController::class, 'destroy'])
            ->middleware('throttle:30,1')
            ->name('sales-targets.destroy');

        // Kelola kampanye automasi retensi pelanggan (RFM win-back dan repeat order).
        Route::prefix('/customers/retention/campaigns')->name('customers.retention.campaigns.')->group(function (): void {
            Route::post('/', [RetentionLoyaltyController::class, 'storeCampaign'])->middleware('throttle:20,1')->name('store');
            Route::patch('/{campaign}/toggle', [RetentionLoyaltyController::class, 'toggleCampaign'])->middleware('throttle:30,1')->name('toggle');
            Route::post('/{campaign}/run', [RetentionLoyaltyController::class, 'runCampaign'])->middleware('throttle:10,1')->name('run');
            Route::delete('/{campaign}', [RetentionLoyaltyController::class, 'destroyCampaign'])->middleware('throttle:20,1')->name('destroy');
        });

        // Integrasi API OAuth2 Accurate Online langsung (otorisasi, tarik saldo kas/bank, dorong faktur harian).
        Route::get('/accurate/api/status', [AccurateApiController::class, 'status'])->name('accurate.api.status');
        Route::get('/auth/accurate/redirect', [AccurateApiController::class, 'redirect'])->name('accurate.api.redirect');
        Route::get('/auth/accurate/callback', [AccurateApiController::class, 'callback'])->name('accurate.api.callback');
        Route::post('/accurate/api/cash-bank', [AccurateApiController::class, 'pullCashBank'])->middleware('throttle:15,1')->name('accurate.api.cash-bank');
        Route::post('/accurate/api/push-invoices', [AccurateApiController::class, 'pushInvoices'])->middleware('throttle:10,1')->name('accurate.api.push-invoices');
    });

    // Modul Tugas Harian & Operasional Lapangan bersama Owner & Karyawan (diblokir untuk Administrator).
    Route::middleware('role:owner,karyawan')->group(function (): void {
        Route::get('/tasks', [DailyTaskController::class, 'index'])->name('tasks.index');
        Route::post('/tasks', [DailyTaskController::class, 'store'])->name('tasks.store');
        Route::post('/tasks/direct', [DailyTaskController::class, 'openDirect'])->middleware('throttle:60,1')->name('tasks.direct.open');
        Route::post('/tasks/{dailyTask}/bot-report', [DailyTaskController::class, 'triggerBotReport'])->middleware('throttle:30,1')->name('tasks.bot-report');
        Route::patch('/tasks/{dailyTask}/status', [DailyTaskController::class, 'updateStatus'])->name('tasks.status');
        Route::post('/tasks/{dailyTask}/messages', [DailyTaskController::class, 'storeMessage'])->name('tasks.messages.store');
        Route::post('/tasks/{dailyTask}/read', [DailyTaskController::class, 'markRead'])->name('tasks.read');
        Route::post('/tasks/schedule', [DailyTaskController::class, 'storeSchedule'])->middleware(['permission:schedule.manage,owner', 'throttle:60,1'])->name('tasks.schedule.store');
        Route::patch('/tasks/{dailyTask}/schedule', [DailyTaskController::class, 'updateSchedule'])->name('tasks.schedule');
        Route::patch('/tasks/{dailyTask}/messages/{message}/note', [DailyTaskController::class, 'toggleNote'])->name('tasks.messages.note');
        Route::patch('/tasks/{dailyTask}/messages/{message}/decision', [DailyTaskController::class, 'toggleDecision'])->name('tasks.messages.decision');
        Route::get('/tasks/{dailyTask}/messages/{message}/attachment', [DailyTaskController::class, 'showAttachment'])->name('tasks.attachments.show');
        Route::post('/tasks/{dailyTask}/messages/{message}/forward', [DailyTaskController::class, 'forwardMessage'])->middleware('throttle:60,1')->name('tasks.messages.forward');
        Route::post('/tasks/{dailyTask}/messages/{message}/reply-private', [DailyTaskController::class, 'replyPrivate'])->middleware('throttle:60,1')->name('tasks.messages.reply-private');
        Route::post('/tasks/{dailyTask}/messages/{message}/promote', [DailyTaskController::class, 'promoteMessage'])->middleware('throttle:60,1')->name('tasks.messages.promote');
        Route::delete('/tasks/{dailyTask}/messages/{message}', [DailyTaskController::class, 'destroyMessage'])->middleware('throttle:60,1')->name('tasks.messages.destroy');
        Route::post('/tasks/{dailyTask}/messages/bulk-delete', [DailyTaskController::class, 'destroyMessagesBulk'])->middleware('throttle:30,1')->name('tasks.messages.bulk-destroy');
        Route::post('/tasks/bulk-delete', [DailyTaskController::class, 'destroyBulk'])->middleware('throttle:30,1')->name('tasks.bulk-destroy');
        Route::patch('/tasks/{dailyTask}/hide', [DailyTaskController::class, 'toggleHidden'])->name('tasks.hide');
        // Hapus NOT: pembuatnya atau Owner.
        Route::delete('/tasks/{dailyTask}', [DailyTaskController::class, 'destroy'])->name('tasks.destroy');

        // Jadwal Host Live di NOT: semua bisa melihat, ubah hanya Owner atau orang yang diberi izin Buat jadwal host live.
        Route::middleware(['permission:live_schedule.manage,owner', 'throttle:60,1'])->prefix('/tasks/host-live')->name('tasks.host-live.')->group(function (): void {
            Route::post('/slots', [HostLiveScheduleController::class, 'storeSlot'])->name('slots.store');
            Route::put('/slots/{slot}', [HostLiveScheduleController::class, 'updateSlot'])->name('slots.update');
            Route::delete('/slots/{slot}', [HostLiveScheduleController::class, 'destroySlot'])->name('slots.destroy');
            Route::post('/copy-day', [HostLiveScheduleController::class, 'copyDay'])->name('copy-day');
            Route::put('/shifts', [HostLiveScheduleController::class, 'setShifts'])->name('shifts');
            Route::post('/crews', [HostLiveScheduleController::class, 'storeCrew'])->name('crews.store');
            Route::put('/crews/{crew}', [HostLiveScheduleController::class, 'updateCrew'])->name('crews.update');
        });

        // Jadwal Konten & Content Planner di NOT: semua bisa melihat, ubah hanya Owner atau orang yang diberi izin Buat jadwal konten.
        Route::get('/tasks/content-planner/export', [ContentPlannerController::class, 'export'])->name('tasks.content-planner.export');
        // Analisis AI konten yang tayang: hasil dibaca semua staf NOT, menjalankan dicek di controller.
        Route::get('/tasks/content-planner/items/{contentPlannerItem}/analisis', [ContentPlannerAnalysisController::class, 'show'])->name('tasks.content-planner.analysis.show');
        Route::middleware('throttle:20,1')->group(function (): void {
            Route::post('/tasks/content-planner/items/{contentPlannerItem}/analisis', [ContentPlannerAnalysisController::class, 'store'])->name('tasks.content-planner.analysis.store');
            Route::post('/tasks/content-planner/items/{contentPlannerItem}/analisis/proses', [ContentPlannerAnalysisController::class, 'process'])->name('tasks.content-planner.analysis.process');
            Route::post('/tasks/content-planner/items/{contentPlannerItem}/jadwal-baru', [ContentPlannerAnalysisController::class, 'newPlan'])->name('tasks.content-planner.analysis.new-plan');
        });
        Route::middleware(['permission:content_planner.manage,owner', 'throttle:60,1'])->prefix('/tasks/content-planner')->name('tasks.content-planner.')->group(function (): void {
            Route::post('/items', [ContentPlannerController::class, 'store'])->name('items.store');
            Route::put('/items/{contentPlannerItem}', [ContentPlannerController::class, 'update'])->name('items.update');
            Route::patch('/items/{contentPlannerItem}/status', [ContentPlannerController::class, 'updateStatus'])->name('items.status');
            Route::delete('/items/{contentPlannerItem}', [ContentPlannerController::class, 'destroy'])->name('items.destroy');
            Route::post('/import', [ContentPlannerController::class, 'import'])->name('import');
        });

        Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
        Route::get('/orders/packing-slip', [OrderController::class, 'packingSlip'])->name('orders.packing-slip');
        Route::get('/orders/shipping-labels', [FulfillmentPackingController::class, 'shippingLabels'])->name('orders.shipping-labels');
        Route::get('/orders/packing-scan/lookup', [FulfillmentPackingController::class, 'lookupScan'])->middleware('throttle:60,1')->name('orders.packing-scan.lookup');
        Route::post('/orders/{order}/packing-scan/verify', [FulfillmentPackingController::class, 'verifyScan'])->middleware('throttle:60,1')->name('orders.packing-scan.verify');
        Route::get('/orders/template-csv', [OrderController::class, 'exportOrderTemplate'])->name('orders.template-csv');
        Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');
        Route::middleware('permission:orders.manage')->group(function (): void {
            Route::post('/orders/sync-all', [OrderController::class, 'syncAll'])->name('orders.sync-all');
            Route::post('/orders/bulk-ship', [OrderController::class, 'bulkShip'])->middleware('throttle:20,1')->name('orders.bulk-ship');
            Route::post('/orders/{order}/ship', [OrderController::class, 'ship'])->name('orders.ship');
            Route::post('/orders/manual', [OrderController::class, 'storeManual'])->name('orders.manual.store');
            Route::put('/orders/{order}', [OrderController::class, 'update'])->name('orders.update');
            Route::post('/orders/import-csv', [OrderController::class, 'importCsv'])->name('orders.import-csv');
        });
        // Karyawan jaga booth: hanya kanal Event / Acara Offline, stok langsung terpotong.
        Route::post('/orders/event', [OrderController::class, 'storeEvent'])
            ->middleware(['permission:orders.event_input,owner', 'throttle:60,1'])
            ->name('orders.event.store');

        Route::middleware('permission:stock.manage,owner')->group(function (): void {
            Route::post('/inventory/skus/{masterSku}/adjust', [InventoryController::class, 'adjustStock'])->name('inventory.skus.adjust');
            Route::post('/inventory/skus/{masterSku}/push', [InventoryController::class, 'pushStock'])->name('inventory.skus.push');
            Route::post('/warehouse/stock/transfer', [WarehouseStockController::class, 'transfer'])->middleware('throttle:30,1')->name('warehouse.stock.transfer');
            Route::post('/warehouse/stock/input', [WarehouseStockController::class, 'input'])->middleware('throttle:30,1')->name('warehouse.stock.input');
            Route::post('/warehouse/stock/opening', [WarehouseStockController::class, 'opening'])->middleware('throttle:30,1')->name('warehouse.stock.opening');
            Route::post('/warehouse/stock/items', [WarehouseStockController::class, 'storeItem'])->middleware('throttle:30,1')->name('warehouse.stock.items.store');
            Route::post('/warehouse/stock/import-accurate', [WarehouseStockController::class, 'importAccurate'])->middleware('throttle:15,1')->name('warehouse.stock.import-accurate');
            Route::get('/warehouse/stock/template', [WarehouseStockController::class, 'template'])->name('warehouse.stock.template');
        });

        Route::get('/warehouse', [WarehouseErpController::class, 'index'])->name('warehouse.index');
        // Checkout COD acara: dibuat di booth, lalu bagian gudang menekan Konfirmasi COD.
        Route::middleware(['permission:warehouse.manage,owner', 'throttle:60,1'])->group(function (): void {
            Route::post('/warehouse/checkouts', [StockCheckoutController::class, 'store'])->name('warehouse.checkouts.store');
            Route::post('/warehouse/checkouts/{checkout}/complete', [StockCheckoutController::class, 'complete'])->name('warehouse.checkouts.complete');
            Route::post('/warehouse/checkouts/{checkout}/cancel', [StockCheckoutController::class, 'cancel'])->name('warehouse.checkouts.cancel');
        });
        Route::middleware('permission:warehouse.manage')->group(function (): void {
            Route::post('/warehouse/purchase-orders/{purchaseOrder}/receive', [WarehouseErpController::class, 'receivePo'])->name('warehouse.po.receive');
            Route::post('/warehouse/opnames/{stockOpname}/submit', [WarehouseErpController::class, 'submitOpname'])->name('warehouse.opname.submit');
        });

        // Analisis Penjualan, Live & Konten (rupiah hanya untuk Owner, diatur di controller).
        Route::get('/sales-analytics', [SalesAnalyticsController::class, 'index'])->name('sales-analytics.index');
        Route::get('/sales-analytics/template/{type}', [SalesAnalyticsController::class, 'template'])->name('sales-analytics.template');
        Route::middleware('permission:sales.manage')->group(function (): void {
            Route::post('/sales-analytics/sync-live', [SalesAnalyticsController::class, 'syncRealtime'])->name('sales-analytics.sync-live');
            Route::post('/sales-analytics/import', [SalesAnalyticsController::class, 'import'])->name('sales-analytics.import');
            Route::post('/sales-analytics/live', [SalesAnalyticsController::class, 'storeLive'])->name('sales-analytics.live.store');
            Route::put('/sales-analytics/live/{liveSession}', [SalesAnalyticsController::class, 'updateLive'])->name('sales-analytics.live.update');
            Route::delete('/sales-analytics/live/{liveSession}', [SalesAnalyticsController::class, 'destroyLive'])->name('sales-analytics.live.destroy');
            Route::post('/sales-analytics/content', [SalesAnalyticsController::class, 'storeContent'])->name('sales-analytics.content.store');
            Route::put('/sales-analytics/content/{contentPost}', [SalesAnalyticsController::class, 'updateContent'])->name('sales-analytics.content.update');
            Route::delete('/sales-analytics/content/{contentPost}', [SalesAnalyticsController::class, 'destroyContent'])->name('sales-analytics.content.destroy');
            Route::post('/live-schedules', [LiveMonitorController::class, 'storeSchedule'])->name('live.schedules.store');
            Route::delete('/live-schedules/{liveSchedule}', [LiveMonitorController::class, 'cancelSchedule'])->name('live.schedules.cancel');
        });

        Route::get('/customers', [CustomerController::class, 'index'])->name('customers.index');
        Route::post('/customers/recalculate-rfm', [CustomerController::class, 'recalculateRfm'])->middleware('throttle:10,1')->name('customers.recalculate-rfm');
        Route::get('/customers/{customer}', [CustomerController::class, 'show'])->name('customers.show');
        Route::post('/customers/{customer}/ai-insight', [CustomerController::class, 'aiInsight'])->middleware('throttle:10,1')->name('customers.ai-insight');
    });
});
