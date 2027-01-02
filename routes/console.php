<?php

use App\Enums\ChannelCode;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\CrmSetting;
use App\Models\SyncLog;
use App\Models\SystemAlert;
use App\Services\ApiConnectionMonitorService;
use App\Services\Assistant\BriefingService;
use App\Services\StockAlertService;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\CrmSettingsService;
use App\Services\DatabaseBackupService;
use App\Services\DataRetentionService;
use App\Services\LiveMonitorService;
use App\Services\OmnichannelSyncService;
use App\Services\RetentionAndLoyaltyService;
use App\Services\ReturnInspectionService;
use App\Services\RfmAnalyzerService;
use App\Services\ShopeeContentLiveService;
use App\Services\ShopeeFinanceSyncService;
use App\Services\ShopeeHealthMonitorService;
use App\Services\SystemAlertService;
use App\Services\Social\MetaConversionsService;
use App\Services\Social\MetaPlatformSuiteService;
use App\Services\TikTokAdsService;
use App\Services\TikTokAffiliateSyncService;
use App\Services\TikTokContentService;
use App\Services\TikTokFinanceSyncService;
use App\Services\TikTokStoreIntelligenceService;
use App\Services\WeeklyRecapService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('crm:sync-all', function (
    OmnichannelSyncService $sync,
    ShopeeAdapter $shopee,
    TikTokShopAdapter $tiktok,
    CrmSettingsService $settings,
    SystemAlertService $alerts,
    TikTokAffiliateSyncService $affiliateSync,
): void {
    if (\App\Support\PlatformCallGuard::active()) {
        $this->info(\App\Support\PlatformCallGuard::message());

        return;
    }

    $sync->ensureDefaultChannels();

    foreach (Channel::query()->where('is_active', true)->get() as $channel) {
        if (! $channel->code->isOnlineApi()) {
            continue;
        }
        $alerts->checkTokenHealth($channel);

        $shouldSyncProducts = match ($channel->code) {
            ChannelCode::WebJunso => true,
            ChannelCode::Shopee => $shopee->isConfigured($channel),
            ChannelCode::TikTok => $tiktok->isConfigured($channel),
            ChannelCode::OfflineEvent => false,
        };

        // Marketplace yang belum disambungkan tidak "disinkron": jangan catat sukses 0 pesanan.
        if (! $shouldSyncProducts) {
            $this->info("[{$channel->code->value}] dilewati: belum terhubung ke API.");

            continue;
        }

        try {
            if ($shouldSyncProducts) {
                $sync->syncProducts($channel);
            }
            if ($channel->code === ChannelCode::WebJunso) {
                $sync->syncCustomersFromWeb($channel);
            }
            $since = $sync->ordersSince($channel);
            $res = $sync->syncOrders($channel, $since);
            $mode = $since === null ? 'penuh' : 'sejak '.$since->toIso8601String();
            $this->info("[{$channel->code->value}] synced {$res['synced']} orders ({$mode}).");
        } catch (Throwable $e) {
            $this->warn("[{$channel->code->value}] failed: {$e->getMessage()}");
        }
    }
})->purpose('Tarik produk, pelanggan, dan pesanan dari seluruh kanal aktif');

Artisan::command('crm:sync-tiktok-analytics {--days=7 : Rentang hari ke belakang}', function (
    OmnichannelSyncService $sync,
    TikTokShopAdapter $tiktok,
): void {
    $sync->ensureDefaultChannels();
    $channel = Channel::query()->where('code', ChannelCode::TikTok->value)->where('is_active', true)->first();
    if ($channel === null || ! $tiktok->isConfigured($channel)) {
        $this->info('[tiktok.analytics] dilewati (TikTok Shop belum terhubung ke Live API).');

        return;
    }

    try {
        $days = max(1, (int) $this->option('days'));
        $res = $sync->syncTikTokAnalytics($channel, $days);
        $this->info("[tiktok.analytics] synced {$res['live_synced']} live & {$res['video_synced']} video ({$days} hari).");
        try {
            $notified = app(\App\Services\Not\NotReportService::class)->dailyLiveFeed();
            if ($notified > 0) {
                $this->info("[asisten.junso] {$notified} kabar LIVE/konten dikirim.");
            }
        } catch (Throwable) {
        }
    } catch (Throwable $e) {
        $this->warn("[tiktok.analytics] failed: {$e->getMessage()}");
    }
})->purpose('Tarik performa TikTok LIVE dan Konten Video otomatis via TikTok Shop Analytics API');

Artisan::command('crm:recalculate-rfm', function (RfmAnalyzerService $rfm): void {
    $count = $rfm->recalculateAll();
    $this->info("RFM recalculated for {$count} customers.");
})->purpose('Hitung ulang metrik dan segmen RFM seluruh pelanggan CRM');

Artisan::command('crm:refresh-marketplace-tokens', function (
    ShopeeAdapter $shopee,
    TikTokShopAdapter $tiktok,
    TikTokContentService $tiktokContent,
    ShopeeContentLiveService $shopeeMedia,
    SystemAlertService $alerts,
): void {
    if (\App\Support\PlatformCallGuard::active()) {
        $this->info(\App\Support\PlatformCallGuard::message());

        return;
    }

    $channels = Channel::query()
        ->whereIn('code', [ChannelCode::Shopee->value, ChannelCode::TikTok->value])
        ->where('is_active', true)
        ->get();

    foreach ($channels as $channel) {
        $alerts->checkTokenHealth($channel);

        if ((string) $channel->refresh_token === '') {
            continue;
        }

        $res = $channel->code === ChannelCode::Shopee
            ? $shopee->ensureFreshToken($channel)
            : $tiktok->ensureFreshToken($channel);

        $channel->refresh();

        if ($res !== null) {
            SyncLog::query()->create([
                'channel_id' => $channel->id,
                'direction' => 'outbound',
                'topic' => 'channel.token_refresh',
                'external_id' => $channel->code->value,
                'status' => $res['ok'] ? 'success' : 'failed',
                'message' => $res['message'],
                'payload' => null,
                'created_at' => now(),
            ]);

            $prefix = $channel->code->value;
            if ($res['ok']) {
                $alerts->resolveByCode("{$prefix}.token_refresh_failed", $channel);
                $alerts->checkTokenHealth($channel);
            } else {
                $alerts->report(
                    code: "{$prefix}.token_refresh_failed",
                    title: "Gagal memperbarui token otomatis {$channel->name}",
                    message: $res['message'],
                    channel: $channel,
                    severity: SystemAlert::SEVERITY_CRITICAL,
                    actionHint: "Buka Toko Online lalu klik Sambungkan Ulang Akun {$channel->name}.",
                    actionUrl: '/channels',
                );
                $this->warn("[{$channel->code->value}] refresh failed: {$res['message']}");

                continue;
            }
        }

        $this->info("[{$channel->code->value}] token berlaku sampai {$channel->token_expires_at}");
    }

    $tiktokContent->checkTokenHealth();
    $shopeeMedia->checkTokenHealth();
})->purpose('Perbarui access token Shopee & TikTok Shop sebelum kedaluwarsa serta laporkan error ke Administrator');

Artisan::command('crm:sync-tiktok-affiliates {--days=30 : Rentang hari ke belakang}', function (
    TikTokAffiliateSyncService $affiliateSync,
): void {
    $days = max(1, (int) $this->option('days'));
    $res = $affiliateSync->sync($days, true);
    $ver = $affiliateSync->verifyPendingSubmissions(15, false);
    $this->info('[tiktok.affiliate] ok='.($res['ok'] ? 'true' : 'false')." synced={$res['synced']} matched={$res['matched']} verified={$ver['verified']}/{$ver['checked']} — {$res['message']}");
})->purpose('Tarik order affiliate otomatis & verifikasi followers/viewers akun kreator dari TikTok Shop API');

Artisan::command('crm:sync-tiktok-affiliate-history {--days=360 : Rentang hari ke belakang dalam potongan 29 hari}', function (
    OmnichannelSyncService $sync,
    TikTokShopAdapter $tiktok,
): void {
    $sync->ensureDefaultChannels();
    $channel = Channel::query()->where('code', ChannelCode::TikTok->value)->where('is_active', true)->first();
    if ($channel === null || ! $tiktok->isConfigured($channel)) {
        $this->info('[tiktok.affiliate_history] dilewati (TikTok Shop belum terhubung ke Live API).');

        return;
    }

    $days = max(29, (int) $this->option('days'));
    $res = $sync->syncTikTokAffiliateHistory($channel, $days);
    $this->info("[tiktok.affiliate_history] chunks={$res['chunks_scanned']} videos={$res['videos_synced']} lives={$res['lives_synced']} oldest=".($res['oldest_date'] ?? '-').($res['stop_reason'] ? " stop={$res['stop_reason']}" : ''));
})->purpose('Sapu mundur riwayat Video & LIVE kreator affiliate TikTok (potongan 29 hari hingga 12 bulan)');

Artisan::command('crm:sync-tiktok-official-history {--days=360 : Rentang hari ke belakang dalam potongan 29 hari}', function (
    OmnichannelSyncService $sync,
    TikTokShopAdapter $tiktok,
): void {
    $sync->ensureDefaultChannels();
    $channel = Channel::query()->where('code', ChannelCode::TikTok->value)->where('is_active', true)->first();
    if ($channel === null || ! $tiktok->isConfigured($channel)) {
        $this->info('[tiktok.official_history] dilewati (TikTok Shop belum terhubung ke Live API).');

        return;
    }

    $days = max(29, (int) $this->option('days'));
    $res = $sync->syncTikTokOfficialHistory($channel, $days);
    $this->info("[tiktok.official_history] chunks={$res['chunks_scanned']} videos={$res['videos_synced']} lives={$res['lives_synced']} oldest=".($res['oldest_date'] ?? '-').($res['stop_reason'] ? " stop={$res['stop_reason']}" : ''));
})->purpose('Sapu mundur riwayat Video & LIVE resmi akun @junsoofficial (180 hari + akumulasi detail non-overlapping)');

Artisan::command('crm:sync-tiktok-finance {--days=60 : Rentang hari pesanan ke belakang} {--limit=100 : Maksimal pesanan per putaran}', function (
    TikTokFinanceSyncService $finance,
): void {
    $res = $finance->sync(max(1, (int) $this->option('days')), max(1, (int) $this->option('limit')));
    $this->info('[tiktok.finance] '.$res['message']);
})->purpose('Isi potongan & dana cair pesanan TikTok dengan angka resmi Finance API (bukan estimasi persen)');

Artisan::command('crm:sync-shopee-finance {--days=90 : Rentang hari pesanan ke belakang} {--limit=100 : Maksimal pesanan per putaran}', function (
    ShopeeFinanceSyncService $finance,
): void {
    $res = $finance->sync(max(1, (int) $this->option('days')), max(1, (int) $this->option('limit')));
    $this->info('[shopee.finance] '.$res['message']);
})->purpose('Isi potongan & dana cair pesanan Shopee dengan angka resmi Escrow API (v2.payment.get_escrow_detail)');

Artisan::command('crm:sync-shopee-orders-history {--days=90 : Rentang hari ke belakang (otomatis dipotong per 14 hari)}', function (
    OmnichannelSyncService $sync,
    ShopeeAdapter $shopee,
    ShopeeFinanceSyncService $finance,
): void {
    $sync->ensureDefaultChannels();
    $channel = Channel::query()->where('code', ChannelCode::Shopee->value)->where('is_active', true)->first();
    if ($channel === null || ! $shopee->isConfigured($channel)) {
        $this->info('[shopee.orders_history] dilewati: Shopee belum terhubung ke Production API.');

        return;
    }

    $days = max(1, min(180, (int) $this->option('days')));
    $res = $sync->syncOrders($channel, now()->subDays($days));
    $fin = $finance->sync($days, 200);
    $this->info("[shopee.orders_history] synced={$res['synced']} orders ({$days} hari) · {$fin['message']}");
})->purpose('Tarik riwayat pesanan Shopee hingga 180 hari (chunk 14 hari) beserta potongan escrow resminya');

Artisan::command('crm:sync-shopee-health', function (
    ShopeeHealthMonitorService $health,
): void {
    $res = $health->sync();
    $this->info('[shopee.health] '.$res['message']);
})->purpose('Periksa kesehatan akun toko Shopee & daftar pengajuan retur aktif');

Artisan::command('crm:sync-shopee-media', function (
    ShopeeContentLiveService $media,
): void {
    $media->checkTokenHealth();

    if ($media->isVideoConnected()) {
        $vRes = $media->syncVideos(15);
        $this->info('[shopee.video] '.$vRes['message']);
    } else {
        $this->info('[shopee.video] dilewati: Shopee Video API belum disambungkan.');
    }

    $activeSessionId = (int) (CrmSetting::get('shopee_live_active_session_id') ?? 0);
    if ($media->isLiveConnected() && $activeSessionId > 0) {
        $lRes = $media->syncLiveSession($activeSessionId, true);
        $this->info('[shopee.live] '.$lRes['message']);
    }

    try {
        $notified = app(\App\Services\Not\NotReportService::class)->dailyLiveFeed();
        if ($notified > 0) {
            $this->info("[asisten.junso] {$notified} kabar Shopee LIVE/video dikirim.");
        }
    } catch (Throwable) {
    }
})->purpose('Tarik konten Shopee Video & pantau sesi Shopee Live aktif via Shopee Open Platform v2');

Artisan::command('crm:tiktok-webhooks {--register : Daftarkan semua topik ke alamat --url} {--url= : Alamat HTTPS publik /webhooks/tiktok}', function (
    TikTokShopAdapter $tiktok,
): int {
    $channel = Channel::query()->where('code', ChannelCode::TikTok->value)->first();
    if ($channel === null || ! $tiktok->isConfigured($channel)) {
        $this->error('TikTok Shop belum terhubung.');

        return 1;
    }

    if ($this->option('register')) {
        $url = (string) ($this->option('url') ?: url('/webhooks/tiktok'));
        if (! str_starts_with($url, 'https://')) {
            $this->error("Alamat webhook harus HTTPS publik dengan domain tetap: {$url}");

            return 1;
        }
        foreach (TikTokShopAdapter::WEBHOOK_EVENT_TYPES as $eventType) {
            $res = $tiktok->registerWebhook($channel, $eventType, $url);
            $this->line(($res['ok'] ? '[OK] ' : '[GAGAL] ').$eventType.($res['ok'] ? '' : " ({$res['code']}: {$res['message']})"));
        }
    }

    $list = $tiktok->listWebhooks($channel);
    if (! $list['ok']) {
        $this->error("Gagal membaca webhook TikTok: {$list['message']}");

        return 1;
    }
    $registered = collect($list['webhooks'])->pluck('event_type')->all();
    foreach (TikTokShopAdapter::WEBHOOK_EVENT_TYPES as $eventType) {
        $hook = collect($list['webhooks'])->firstWhere('event_type', $eventType);
        $this->line(str_pad($eventType, 36).($hook ? $hook['address'] : '— belum terdaftar'));
    }
    $missing = array_diff(TikTokShopAdapter::WEBHOOK_EVENT_TYPES, $registered);
    $this->info($missing === [] ? 'Semua topik webhook sudah terdaftar.' : count($missing).' topik belum terdaftar (data tetap masuk lewat sinkron terjadwal tiap 5 menit).');

    return 0;
})->purpose('Lihat (atau daftarkan dengan --register) webhook TikTok Shop untuk toko yang terhubung');

Artisan::command('crm:sync-tiktok-content', function (TikTokContentService $content, SystemAlertService $alerts): void {
    if (! $content->isConnected()) {
        if ($content->isConfigured()) {
            $alerts->report(
                code: 'tiktok_content.not_connected',
                title: 'TikTok Display API (Video Organik) belum di-authorize',
                message: 'Client Key & Secret sudah diisi, tetapi akun TikTok resmi (@junsoofficial) belum disambungkan.',
                severity: SystemAlert::SEVERITY_WARNING,
                actionHint: 'Buka Setelan API (/settings) → kartu Konten TikTok lalu klik tombol Sambungkan Akun TikTok.',
                actionUrl: '/settings',
            );
        }
        $this->info('[tiktok.content] dilewati: akun TikTok (konten) belum disambungkan.');

        return;
    }
    $res = $content->sync();
    $this->info('[tiktok.content] '.$res['message']);
    try {
        $notified = app(\App\Services\Not\NotReportService::class)->dailyLiveFeed();
        if ($notified > 0) {
            $this->info("[asisten.junso] {$notified} kabar video TikTok dikirim.");
        }
    } catch (Throwable) {
    }
})->purpose('Tarik semua video akun TikTok (Display API video.list) dan gabungkan dengan konten TikTok Shop');

// Catat detak scheduler tiap menit agar Admin/Owner tahu sinkron latar belakang aktif real-time.
Schedule::call(function (): void {
    $previous = CrmSetting::get('scheduler_last_heartbeat_at');
    CrmSetting::set('scheduler_last_heartbeat_at', now()->toIso8601String());
    try {
        \App\Support\ScheduleCatchup::recordHeartbeat();
    } catch (Throwable) {
    }

    // Cron yang sempat mati lalu hidup lagi dilaporkan ke Administrator, termasuk cron yang
    // hanya berjalan pada jam tertentu karena kolom jam di hPanel bukan bintang.
    try {
        if (is_string($previous) && $previous !== '') {
            $last = \Illuminate\Support\Carbon::parse($previous);
            $gap = (int) $last->diffInMinutes(now(), true);
            if ($gap >= 15) {
                $wib = fn ($t) => $t->copy()->timezone('Asia/Jakarta')->format('d M H.i');
                $long = $gap >= 120 ? round($gap / 60, 1).' jam' : $gap.' menit';
                app(\App\Services\SystemAlertService::class)->report(
                    code: 'scheduler.gap',
                    title: 'Cron Job sempat berhenti '.$long,
                    message: 'Tugas otomatis tidak berjalan dari '.$wib($last).' sampai '.$wib(now()).' WIB. Posting terjadwal, sinkron toko, cek token, dan laporan pada rentang itu tertunda. Bila ini terulang setiap hari pada jam yang sama, kolom jam di Cron Job hPanel kemungkinan bukan bintang: ubah kelima kolom waktu menjadi bintang supaya berjalan setiap menit.',
                    severity: $gap >= 120 ? \App\Models\SystemAlert::SEVERITY_CRITICAL : \App\Models\SystemAlert::SEVERITY_WARNING,
                    actionHint: 'Buka hPanel, Tingkat lanjut, Cron Job, lalu pastikan cron Laravel berjalan setiap menit.',
                    actionUrl: '/admin/run-logs',
                    context: ['from' => $last->toIso8601String(), 'to' => now()->toIso8601String(), 'minutes' => $gap],
                );
            }
        }
    } catch (Throwable) {
        // Detak tetap tercatat walau alarm gagal dibuat.
    }
})->everyMinute()->name('crm:scheduler-heartbeat');

// Seluruh jadwal diberi batas withoutOverlapping pendek (5-30 menit, bukan default 24 jam)
// dan digeser menitnya (stagger) agar Hostinger shared hosting tidak menumpuk 30+ proses di menit :00.
Schedule::command('crm:sync-tiktok-content')->cron('2-59/5 * * * *')->withoutOverlapping(8);
// Posting video Content Planner tepat pada jamnya. Hanya bekerja bila SOCIAL_PUBLISH_ENABLED=true (server hosting).
Schedule::command('crm:social-publish')->everyMinute()->withoutOverlapping(20);
// Tiap jam (menit :11): cek token Meta agar masalah ketahuan sebelum jam posting, lalu hapus file video lama.
Schedule::command('crm:social-maintenance')->hourlyAt(11)->withoutOverlapping(15);
Schedule::command('crm:social-insights')->hourlyAt(23)->withoutOverlapping(20);
Schedule::command('crm:refresh-marketplace-tokens')->cron('4,34 * * * *')->withoutOverlapping(10);
// Sinkron LIVE/konten TikTok adaptif: tiap 1 menit saat LIVE berlangsung, tiap 5 menit (menit 1,6,11,...) saat idle.
Schedule::command('crm:sync-tiktok-analytics --days=3')
    ->everyMinute()
    ->when(fn (): bool => \App\Models\LiveSession::query()->where('is_live', true)->exists() || (now()->minute % 5 === 1))
    ->withoutOverlapping(6);
Schedule::command('crm:sync-tiktok-analytics --days=29')->cron('6,21,36,51 * * * *')->withoutOverlapping(12);
Schedule::command('crm:sync-tiktok-affiliates --days=30')->cron('8-59/10 * * * *')->withoutOverlapping(10);
Schedule::command('crm:sync-tiktok-official-history --days=360')->cron('17 */6 * * *')->withoutOverlapping(25);
Schedule::command('crm:sync-tiktok-affiliate-history --days=360')->cron('37 */6 * * *')->withoutOverlapping(25);
Schedule::command('crm:sync-all')->cron('0-59/5 * * * *')->withoutOverlapping(8);
Schedule::command('crm:sync-tiktok-finance')->cron('9,24,39,54 * * * *')->withoutOverlapping(12);
Schedule::command('crm:sync-shopee-finance')->cron('12,27,42,57 * * * *')->withoutOverlapping(12);
Schedule::command('crm:sync-shopee-health')->cron('19,49 * * * *')->withoutOverlapping(10);
// Sinkron Shopee Video & LIVE adaptif: tiap 1 menit saat LIVE aktif, tiap 5 menit (menit 3,8,13,...) saat idle.
Schedule::command('crm:sync-shopee-media')
    ->everyMinute()
    ->when(fn (): bool => (int) (CrmSetting::get('shopee_live_active_session_id') ?? 0) > 0 || (now()->minute % 5 === 3))
    ->withoutOverlapping(6);
Schedule::command('crm:recalculate-rfm')->timezone('Asia/Jakarta')->dailyAt('02:00')->withoutOverlapping(30);
// Tim AI Marketing tetap berjalan walau halamannya ditutup (dibatasi 15 detik/putaran agar tidak menunda cron lain).
Schedule::command('crm:ai-marketing-run --seconds=15')->everyMinute()->withoutOverlapping(5);
// Analisis Link konten video tetap berjalan walau halamannya ditutup.
Schedule::command('crm:content-link-analyze')->everyMinute()->withoutOverlapping(5);
// Jadwal Konten NOT: link postingan terisi sendiri dan konten dianalisis AI 24 jam setelah tayang.
Schedule::command('crm:content-planner-links')->everyFifteenMinutes()->withoutOverlapping(10);

// Pemantauan otomatis stok habis/menipis & status koneksi semua API.
Artisan::command('crm:check-stock-alerts {--push : Kirim push notifikasi HP untuk stok yang baru menipis/habis}', function (StockAlertService $stockAlerts): void {
    $res = $stockAlerts->evaluateAll((bool) $this->option('push'));
    $this->info("Stok diperiksa: {$res['out_of_stock']} habis, {$res['low_stock']} mau habis, {$res['resolved']} pulih.");
})->purpose('Periksa stok produk habis atau mau habis dan kirim pemberitahuan otomatis');

Artisan::command('crm:check-api-connections {--silent : Hanya perbarui Alert Sistem tanpa kirim notifikasi lonceng/push}', function (ApiConnectionMonitorService $monitor): void {
    $snap = $monitor->syncAlerts(! (bool) $this->option('silent'));
    $this->info("Koneksi API: {$snap['connected_count']}/{$snap['total']} terhubung".($snap['disconnected_count'] > 0 ? ' (belum: '.implode(', ', $snap['disconnected_names']).')' : ' (semua terhubung)').'.');
})->purpose('Periksa kelengkapan seluruh koneksi API dan kirim pemberitahuan bila ada yang belum terhubung');

Schedule::command('crm:check-stock-alerts --push')->cron('7,22,37,52 * * * *')->withoutOverlapping(10);
Schedule::command('crm:check-api-connections')->cron('14,44 * * * *')->withoutOverlapping(10);

Artisan::command('crm:assistant-briefing {--force : Buat ulang walau sudah ada} {--notify : Kirim notifikasi ke seluruh user sesuai perannya} {--slot=morning : Penanda jadwal notifikasi (morning/evening)}', function (BriefingService $briefings): void {
    $date = $briefings->currentDate();
    $shouldNotify = (bool) $this->option('notify');
    $slot = (string) ($this->option('slot') ?: 'morning');
    foreach (UserRole::cases() as $role) {
        $b = $briefings->generate($role, $date, (bool) $this->option('force'));
        $sent = $shouldNotify ? $briefings->notifyRole($b, $slot) : false;
        $this->info("[{$role->value}] update {$date->toDateString()} siap ({$b->engine})".($sent ? ' + notif terkirim' : '').'.');
    }
})->purpose('Buat update harian asisten & kirim notifikasi untuk setiap peran');

// Jam update harian diatur Administrator di Setelan API (default 07:00 WIB) + notifikasi otomatis ke seluruh user.
try {
    $briefingTime = app(BriefingService::class)->briefingTime();
} catch (Throwable) {
    $briefingTime = '07:00';
}
Schedule::command('crm:assistant-briefing --force --notify --slot=morning')->timezone('Asia/Jakarta')->dailyAt($briefingTime)->withoutOverlapping(15);
Schedule::command('crm:assistant-briefing --force --notify --slot=evening')->timezone('Asia/Jakarta')->dailyAt('17:00')->withoutOverlapping(15);

// Pembersihan log & catatan sementara (pesanan, stok, keuangan, NOT tidak disentuh).
Artisan::command('crm:prune-logs {--dry-run : Hanya hitung, tidak menghapus}', function (DataRetentionService $retention): void {
    $dry = (bool) $this->option('dry-run');
    $total = 0;
    foreach ($retention->prune($dry) as $row) {
        $total += $row['count'];
        $this->line(sprintf('%-45s simpan %3d hari  %s %d baris', $row['label'], $row['days'], $dry ? 'akan dihapus' : 'dihapus', $row['count']));
    }
    $this->info(($dry ? 'Simulasi: ' : '')."Total {$total} baris lama dibersihkan.");
})->purpose('Bersihkan log sinkron, notifikasi, dan audit lama agar database tetap ringan');

Schedule::command('crm:prune-logs')->timezone('Asia/Jakarta')->dailyAt('03:00')->withoutOverlapping(20);

// Ringkasan mingguan NOT & chat untuk minggu lalu (Senin–Minggu WIB), disimpan permanen.
Artisan::command('crm:weekly-recap {--force : Buat ulang walau sudah ada} {--week= : Tanggal mana pun di minggu yang diinginkan (YYYY-MM-DD)}', function (WeeklyRecapService $recaps): void {
    $week = $this->option('week') ? Carbon::parse((string) $this->option('week'), WeeklyRecapService::TZ) : null;
    $recap = $recaps->generate($week, (bool) $this->option('force'));
    $this->info("Ringkasan {$recap->label()} siap ({$recap->engine}).");
})->purpose('Buat ringkasan mingguan NOT & chat (selesai, tertunda, keputusan penting)');

Schedule::command('crm:weekly-recap')->timezone('Asia/Jakarta')->weeklyOn(1, '07:30')->withoutOverlapping(20);

// Tutup sesi LIVE yang sudah tidak terlihat di TikTok atau lupa diakhiri manual.
Artisan::command('crm:live-watch', function (LiveMonitorService $monitor): void {
    $monitor->remindSchedules();
    $closed = $monitor->closeStale();
    if ($closed > 0) {
        $this->info("{$closed} sesi LIVE ditutup otomatis.");
    }
})->purpose('Pengingat jadwal LIVE & rapikan status LIVE yang sudah selesai');

Schedule::command('crm:live-watch')->everyMinute()->withoutOverlapping(5);

// Backup harian database terkompresi (.sql.gz) jam 02:30 WIB, retensi otomatis 14 hari.
Artisan::command('crm:backup-database', function (DatabaseBackupService $backups): void {
    $res = $backups->createBackup();
    $kb = number_format($res['size_bytes'] / 1024, 1, ',', '.');
    $this->info("Backup {$res['filename']} selesai ({$res['tables_count']} tabel, {$res['rows_count']} baris, {$kb} KB).");
})->purpose('Buat backup harian database SQL terkompresi (.sql.gz) dengan retensi otomatis 14 hari');

Schedule::command('crm:backup-database')->timezone('Asia/Jakarta')->dailyAt('02:30')->withoutOverlapping(30);

// Bot grup WhatsApp: kirim pengumuman terjadwal tiap menit, dan rangkuman 7 hari tiap Senin pagi.
Schedule::command('crm:wa-group-community announcements')->everyMinute()->withoutOverlapping(10);
Schedule::command('crm:wa-group-community followup')->everyTwoMinutes()->withoutOverlapping(10);
Schedule::command('crm:wa-group-community weekly')->timezone('Asia/Jakarta')->weeklyOn(1, '08:00')->withoutOverlapping(15);
// Peringatan proaktif AI asisten tiap 15 menit (menit 13,28,43,58), jam 07.00 sampai 22.00 WIB.
Schedule::command('crm:assistant-watch')->timezone('Asia/Jakarta')->cron('13,28,43,58 7-22 * * *')->withoutOverlapping(12);
// Peringatan QC Pesanan tiap 10 menit (menit 6,16,...): menjelang cutoff, serah-terima, dan komplain berulang.
Schedule::command('crm:qc-watch')->cron('6-59/10 * * * *')->withoutOverlapping(8);
// Jadwal AI tiap menit: draf video, pengumuman LIVE, status, dan lonceng posting. Posting foto, carousel, teks, dan LIVE hanya di hosting.
Schedule::command('crm:jadwal-ai-sync')->everyMinute()->withoutOverlapping(10);
Schedule::command('crm:broadcast-publish')->everyMinute()->withoutOverlapping(20);
// Grup NOT otomatis: tiap menit video baru, link konten, LIVE & aktivitas ke Asisten Harian; Laporan Harian 08.00 & rekap sore 18.00 WIB. (Grup Masalah Teknis khusus chat Admin/Staf IT, Owner & Karyawan tanpa bot).
Schedule::command('crm:not-groups')->everyMinute()->withoutOverlapping(10);
Schedule::command('crm:not-groups --daily')->timezone('Asia/Jakarta')->dailyAt('08:00')->withoutOverlapping(10);
Schedule::command('crm:not-groups --evening')->timezone('Asia/Jakarta')->dailyAt('18:00')->withoutOverlapping(10);

// Google Sheets jadwal konten: tab Meta dan TikTok diisi ulang dari CRM. Diam bila kunci akun layanan belum dipasang.
Schedule::command('crm:jadwal-sheet')->cron('9-59/10 * * * *')->withoutOverlapping(10);
Schedule::command('crm:affiliate-screen')->cron('4-59/10 * * * *')->withoutOverlapping(8);

// Sinkron retur/pembatalan TikTok Shop ke QC & Komplain otomatis tiap jam (menit :43).
Artisan::command('crm:tiktok-returns-sync {--days=30 : Rentang hari ke belakang}', function (TikTokStoreIntelligenceService $suite): void {
    $res = $suite->syncReturnsToQc((int) $this->option('days'));
    $this->info($res['message']);
})->purpose('Tarik retur dan pembatalan TikTok Shop ke modul QC dan Komplain');

Schedule::command('crm:tiktok-returns-sync')->hourlyAt(43)->withoutOverlapping(10);

// Pengingat harian pukul 10.00 WIB ke grup Asisten Junso untuk kreator sampel yang belum upload video.
Artisan::command('crm:tiktok-sample-reminders {--force : Kirim ulang walaupun hari ini sudah terkirim}', function (TikTokStoreIntelligenceService $suite): void {
    $res = $suite->notifyPendingSampleCreators(null, (bool) $this->option('force'));
    $this->info($res['message']);
})->purpose('Kirim pengingat sampel kreator TikTok belum upload video ke grup Asisten Junso');

Schedule::command('crm:tiktok-sample-reminders')->timezone('Asia/Jakarta')->dailyAt('10:00')->withoutOverlapping(10);

// Sinkron feed organik Meta (IG, FB, Threads) tiap 10 menit agar konten baru langsung masuk notifikasi Asisten Junso, dan kirim event konversi Meta CAPI tiap 30 menit.
Artisan::command('crm:meta-sync-feeds', function (MetaPlatformSuiteService $meta): void {
    $res = $meta->syncOrganicFeeds();
    $this->info($res['message']);
    try {
        $notified = app(\App\Services\Not\NotReportService::class)->dailyLiveFeed();
        if ($notified > 0) {
            $this->info("[asisten.junso] {$notified} kabar konten Meta/IG/FB dikirim.");
        }
    } catch (Throwable) {
    }
})->purpose('Sinkronkan postingan organik dan video terbaru dari Instagram, Facebook Page, dan Threads');

Schedule::command('crm:meta-sync-feeds')->cron('3,18,33,48 * * * *')->withoutOverlapping(10);

Artisan::command('crm:meta-capi-sync', function (MetaConversionsService $capi): void {
    $res = $capi->syncRecentPaidOrders(7);
    $this->info($res['message']);
})->purpose('Kirim event Purchase pesanan lunas website junso.id ke Meta Pixel CAPI');

Schedule::command('crm:meta-capi-sync')->cron('16,46 * * * *')->withoutOverlapping(10);

// Sinkron retur Shopee ke modul QC dan antrean inspeksi gudang tiap jam (menit :47).
Artisan::command('crm:shopee-returns-sync {--days=30 : Rentang hari ke belakang}', function (ReturnInspectionService $returns): void {
    $res = $returns->syncShopeeReturns((int) $this->option('days'));
    $this->info($res['message']);
})->purpose('Tarik pengajuan retur Shopee ke modul QC dan inspeksi fisik gudang');

Schedule::command('crm:shopee-returns-sync')->hourlyAt(47)->withoutOverlapping(10);

// Sinkron metrik biaya iklan dan GMV TikTok Ads (GMV Max) tiap jam (menit :29) bila kredensial aktif.
Artisan::command('crm:tiktok-ads-sync {--days=7 : Rentang hari ke belakang}', function (TikTokAdsService $ads): void {
    if (! $ads->isConfigured()) {
        $this->info('[tiktok.ads] dilewati: kredensial TikTok Ads API belum diisi.');

        return;
    }
    $res = $ads->syncCampaignMetrics((int) $this->option('days'));
    $this->info('[tiktok.ads] '.$res['message']);
})->purpose('Tarik metrik biaya iklan dan ROAS TikTok Ads / GMV Max');

Schedule::command('crm:tiktok-ads-sync')->hourlyAt(29)->withoutOverlapping(10);

// Sinkron biaya iklan Meta Ads per kampanye per hari tiap jam bila Ad Account dan akun Meta tersambung.
Artisan::command('crm:meta-ads-sync {--days=7 : Rentang hari ke belakang}', function (App\Services\MetaAdsSyncService $metaAds): void {
    if (! $metaAds->isConfigured()) {
        $this->info('[meta.ads] dilewati: Ad Account ID atau akun Meta belum tersambung.');

        return;
    }
    $res = $metaAds->syncAdSpend((int) $this->option('days'));
    $this->info('[meta.ads] '.$res['message']);
})->purpose('Tarik biaya iklan Meta Ads per kampanye per hari untuk Keuangan dan Blended ROAS');

Schedule::command('crm:meta-ads-sync')->hourlyAt(35)->withoutOverlapping(10);

Artisan::command('crm:shopee-ads-sync {--days=7 : Rentang hari ke belakang}', function (App\Services\ShopeeAdsSyncService $shopeeAds): void {
    if (! $shopeeAds->isConfigured()) {
        $this->info('[shopee.ads] dilewati: toko Shopee belum tersambung.');

        return;
    }
    $res = $shopeeAds->syncAdSpend((int) $this->option('days'));
    $this->info('[shopee.ads] '.$res['message']);
})->purpose('Tarik biaya iklan CPC toko Shopee per hari untuk Keuangan dan Asisten AI');

Schedule::command('crm:shopee-ads-sync')->hourlyAt(40)->withoutOverlapping(10);

Artisan::command('crm:tiktok-daily-stats {--days=3 : Jumlah hari ke belakang}', function (App\Services\TikTokShopDailyStatsService $stats): void {
    if (! $stats->isConfigured()) {
        $this->info('[tiktok.daily] dilewati: TikTok Shop belum tersambung.');

        return;
    }
    $res = $stats->sync((int) $this->option('days'));
    $this->info('[tiktok.daily] '.$res['message']);
})->purpose('Simpan ringkasan harian analitik TikTok Shop agar Asisten AI membaca tren tanpa menunggu API');

Schedule::command('crm:tiktok-daily-stats')->timezone('Asia/Jakarta')->dailyAt('06:40')->withoutOverlapping(30);

// Jalankan automasi retensi pelanggan aktif setiap hari pukul 10.30 WIB (deduplikasi 30 hari per kampanye).
Artisan::command('crm:retention-run {--dry-run : Simulasi tanpa mengirim pesan}', function (RetentionAndLoyaltyService $retention): void {
    $res = $retention->runAllActive((bool) $this->option('dry-run'));
    $this->info("Automasi retensi: {$res['campaigns_run']} kampanye, {$res['sent']} pesan diproses.");
})->purpose('Jalankan seluruh kampanye automasi retensi pelanggan (RFM win-back dan repeat order)');

Schedule::command('crm:retention-run')->timezone('Asia/Jakarta')->dailyAt('10:30')->withoutOverlapping(15);

// Mesin Auto-Chat Outreach dan AI Auto-Reply Inbox Kreator TikTok (berjalan hanya bila saklar diaktifkan Admin/Owner).
Artisan::command('crm:affiliate-auto-chat-tick', function (\App\Services\AffiliateAutoChatService $autoChat): void {
    $qRes = $autoChat->processQueue(maxPerRun: 5, manualTrigger: false);
    $rRes = $autoChat->scanAndAutoReplyInbox(manualTrigger: false);
    $this->info('[affiliate.auto_chat] '.$qRes['message'].' | '.$rRes['message']);
})->purpose('Proses antrean Auto-Chat Outreach dan pindai AI Auto-Reply Inbox Kreator TikTok');

Schedule::command('crm:affiliate-auto-chat-tick')->everyFiveMinutes()->withoutOverlapping(4);

// Absensi: pengingat absen masuk dan pulang, rekap harian untuk Owner dan Admin, dan penutupan Alpha 23.55 WIB.
// Jamnya diatur Administrator di Kontrol Absensi; tiap jenis hanya terkirim sekali sehari.
Artisan::command('crm:attendance-tick', function (App\Services\Attendance\AttendanceService $attendance): void {
    $done = $attendance->tick();
    if ($done !== []) {
        $this->info('[absensi] '.json_encode($done));
    }
})->purpose('Kirim pengingat dan rekap absensi sesuai jam di Kontrol Absensi, lalu tandai Alpha di akhir hari');

Schedule::command('crm:attendance-tick')->everyMinute()->withoutOverlapping(5);

// Pengingat alur macet: rencana konten terlewat, laporan NOT belum disetujui, pendaftar affiliate menumpuk,
// HPP kosong, keluhan QC lama, pesanan tidak bertambah, dan alarm tanpa penerima. Tiap jenis maksimal sekali sehari.
Artisan::command('crm:flow-watch', function (App\Services\FlowWatchService $watch): void {
    $this->info('[alur] '.json_encode($watch->run()));
})->purpose('Kirim pengingat untuk alur kerja yang macet tanpa ada yang sadar');

Schedule::command('crm:flow-watch')->hourlyAt(41)->withoutOverlapping(10);

// Jadwal susulan: tugas harian dan mingguan yang terlewat karena Cron Job mati atau hanya hidup
// pada jam tertentu dijalankan satu per satu begitu cron hidup lagi. Harus tetap di baris paling akhir.
Artisan::command('crm:schedule-catchup', function (Illuminate\Console\Scheduling\Schedule $schedule): void {
    $ran = \App\Support\ScheduleCatchup::runDue($schedule);
    if ($ran !== null) {
        $this->info('[jadwal.susulan] '.$ran);
    }
})->purpose('Jalankan tugas harian atau mingguan yang terlewat karena Cron Job sempat mati');

Schedule::command('crm:schedule-catchup')->everyMinute()->withoutOverlapping(60);

\App\Support\ScheduleCatchup::register(app(Illuminate\Console\Scheduling\Schedule::class));
