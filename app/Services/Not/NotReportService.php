<?php

namespace App\Services\Not;

use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\AffiliateScreening;
use App\Models\AffiliateSubmission;
use App\Models\Channel;
use App\Models\ContentPlannerItem;
use App\Models\ContentPost;
use App\Models\CrmSetting;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\LiveSchedule;
use App\Models\LiveSession;
use App\Models\NotVideoImport;
use App\Models\OmnichannelOrder;
use App\Models\QcComplaint;
use App\Models\QcPackage;
use App\Models\SocialBroadcast;
use App\Models\SocialPost;
use App\Models\SyncLog;
use App\Models\SystemAlert;
use App\Models\User;
use App\Services\ActivityService;
use App\Services\DatabaseBackupService;
use App\Services\ErpReportService;
use App\Services\Social\ThreadsConnectionService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Isi otomatis grup NOT: Laporan Harian Junso, Laporan Konten dan Live, dan grup Masalah Teknis (real-time + rekap mingguan).
 * Semua angka diambil langsung dari data sistem tanpa AI. Tidak ada data pembeli, HPP, atau isi log.
 */
class NotReportService
{
    public const TZ = 'Asia/Jakarta';

    /** Paling banyak pesan per jenis tiap menit, agar grup tidak banjir saat sinkron mengejar data lama. */
    private const FEED_BATCH = 10;

    public function __construct(
        private readonly NotGroupService $groups,
        private readonly DatabaseBackupService $backups,
        private readonly ThreadsConnectionService $threads,
    ) {}

    /* ---------------------------------------------------------------------
     | Laporan Konten dan Live
     * ------------------------------------------------------------------- */

    /**
     * Kirim link konten yang baru tayang dan kabar LIVE ke grup Laporan Konten dan Live.
     * Hanya kejadian setelah grup dibuat, dan tiap kejadian hanya sekali.
     */
    public function contentFeed(): int
    {
        $room = $this->groups->room(NotGroupService::CONTENT);
        if ($room === null) {
            return 0;
        }
        $since = Carbon::parse($room->created_at)->max(now()->subDays(2));
        $sent = 0;

        // TikTok dari sinkron Konten TikTok: mencakup video yang diposting dari HP maupun dari Jadwal AI.
        $tiktok = ContentPost::query()->where('platform', 'tiktok')->whereNotNull('url')
            ->where('posted_at', '>=', $since)->orderBy('posted_at')->limit(self::FEED_BATCH)->get();
        foreach ($tiktok as $c) {
            if ($this->mark('k_tiktok', $c->id, 'tayang')) {
                $this->groups->post($room, 'Konten baru tayang di TikTok'.$this->at($c->posted_at).': "'.Str::limit((string) $c->title, 120).'". '.$c->url);
                $sent++;
            }
        }

        // Instagram, Facebook, dan Threads dari mesin posting. TikTok dilewati karena sudah masuk dari sinkron di atas.
        $posts = SocialPost::query()->with('item:id,title')->where('status', SocialPost::PUBLISHED)
            ->where('platform', '!=', SocialPost::TIKTOK)->where('updated_at', '>=', $since)->limit(self::FEED_BATCH)->get();
        foreach ($posts as $p) {
            if ($this->mark('k_video', $p->id, 'tayang')) {
                $fromGroup = NotVideoImport::query()->where('content_planner_item_id', $p->content_planner_item_id)->exists() ? ' Video dari grup Konten Video Baru.' : '';
                $this->groups->post($room, "Konten baru tayang di {$p->label()}".$this->at($p->published_at).': "'.Str::limit((string) ($p->item?->title ?? 'Konten'), 120).'".'.($p->post_url ? ' '.$p->post_url : '').$fromGroup);
                $sent++;
            }
        }
        $broadcasts = SocialBroadcast::query()->where('status', SocialBroadcast::PUBLISHED)->where('kind', SocialBroadcast::KIND_CONTENT)
            ->where('platform', '!=', SocialPost::TIKTOK)->where('updated_at', '>=', $since)->limit(self::FEED_BATCH)->get();
        foreach ($broadcasts as $b) {
            if ($this->mark('k_siaran', $b->id, 'tayang')) {
                $this->groups->post($room, ucfirst($b->format)." baru tayang di {$b->label()}".$this->at($b->published_at).': "'.Str::limit((string) $b->title, 120).'".'.($b->post_url ? ' '.$b->post_url : ''));
                $sent++;
            }
        }

        // Draf dari Upload Konten yang sudah masuk kotak draf aplikasi TikTok: host yang memposting.
        $drafts = SocialBroadcast::query()->where('status', SocialBroadcast::PUBLISHED)->where('platform', SocialPost::TIKTOK)
            ->where('format', SocialBroadcast::DRAF)->where('updated_at', '>=', $since)->limit(self::FEED_BATCH)->get();
        foreach ($drafts as $b) {
            if ($this->mark('k_siaran', $b->id, 'draf')) {
                $this->groups->post($room, 'Draf baru masuk kotak draf TikTok'.$this->at($b->published_at).': "'.Str::limit((string) ($b->title ?: 'Konten'), 120).'". Host tinggal menambah musik lalu memposting dari aplikasi TikTok.');
                $sent++;
            }
        }

        // Upload yang gagal tayang. Tiap percobaan yang gagal dikabarkan sekali.
        $failedPosts = SocialPost::query()->with('item:id,title')->where('status', SocialPost::FAILED)
            ->where('updated_at', '>=', $since)->limit(self::FEED_BATCH)->get();
        foreach ($failedPosts as $p) {
            if ($this->mark('k_video', $p->id, 'gagal-'.(int) $p->attempts)) {
                $this->groups->post($room, $this->failedText($p->label(), (string) ($p->item?->title ?? 'Konten'), $p->last_error));
                $sent++;
            }
        }
        $failedBroadcasts = SocialBroadcast::query()->where('status', SocialBroadcast::FAILED)->where('kind', SocialBroadcast::KIND_CONTENT)
            ->where('updated_at', '>=', $since)->limit(self::FEED_BATCH)->get();
        foreach ($failedBroadcasts as $b) {
            if ($this->mark('k_siaran', $b->id, 'gagal-'.(int) $b->attempts)) {
                $this->groups->post($room, $this->failedText($b->label(), (string) ($b->title ?: 'Konten'), $b->last_error));
                $sent++;
            }
        }

        // LIVE yang sedang berjalan.
        $started = LiveSession::query()->where('is_live', true)->where('started_at', '>=', $since)->orderBy('started_at')->limit(self::FEED_BATCH)->get();
        foreach ($started as $l) {
            if ($this->mark('k_live', $l->id, 'mulai')) {
                $this->groups->post($room, "LIVE dimulai di {$this->platform($l->platform)}".$this->at($l->started_at).": {$l->host_name}".($l->title ? ', "'.Str::limit((string) $l->title, 100).'"' : '').'.'.($l->live_url ? ' '.$l->live_url : ''));
                $sent++;
            }
        }

        // LIVE yang sudah selesai: ringkasan angka.
        $ended = LiveSession::query()->where('is_live', false)->whereNotNull('ended_at')->where('ended_at', '>=', $since)
            ->orderBy('ended_at')->limit(self::FEED_BATCH)->get();
        foreach ($ended as $l) {
            if ($this->mark('k_live', $l->id, 'selesai')) {
                $minutes = max(0, (int) round($l->started_at->diffInMinutes($l->ended_at)));
                $this->groups->post($room, "LIVE selesai di {$this->platform($l->platform)}: {$l->host_name}".($l->title ? ', "'.Str::limit((string) $l->title, 100).'"' : '').'. '
                    .'Durasi '.$this->duration($minutes).', penonton '.$this->num((int) $l->viewers_total).((int) $l->peak_viewers > 0 ? ', puncak '.$this->num((int) $l->peak_viewers) : '')
                    .', like '.$this->num((int) $l->likes_count).', follower baru '.$this->num((int) $l->new_followers).'.'.($l->live_url ? ' '.$l->live_url : ''));
                $sent++;
            }
        }

        return $sent;
    }

    /* ---------------------------------------------------------------------
     | Bot Harian JUNSO (Room Laporan Harian Junso)
     | - Real-time: LIVE dimulai/selesai (+ link), Konten baru tayang (+ link),
     |   dan Aktivitas operasional penting (stok kritis, affiliate, QC, approval).
     | - Terjadwal: Ringkasan pagi (08.00 WIB) & Rekap aktivitas sore (18.00 WIB).
     * ------------------------------------------------------------------- */

    /**
     * Kirim update real-time LIVE (+ link), konten baru (+ link), dan aktivitas penting
     * langsung ke room "Laporan Harian Junso". Anti-duplikat per kejadian.
     */
    public function dailyLiveFeed(): int
    {
        $room = $this->groups->room(NotGroupService::DAILY);
        if ($room === null) {
            return 0;
        }
        $since = Carbon::parse($room->created_at)->max(now()->subDays(2));
        $sent = 0;

        // 1. LIVE dimulai (TikTok / Shopee) + link langsung klik.
        $started = LiveSession::query()->where('is_live', true)->where('started_at', '>=', $since)->orderBy('started_at')->limit(self::FEED_BATCH)->get();
        foreach ($started as $l) {
            if ($this->mark('h_live', $l->id, 'mulai')) {
                $plat = $this->platform($l->platform);
                $lines = [
                    "LIVE Dimulai · {$plat}".$this->at($l->started_at),
                    "Host: {$l->host_name}".($l->title ? ' — "'.Str::limit((string) $l->title, 100).'"' : ''),
                ];
                if ($l->live_url) {
                    $lines[] = "Link LIVE: {$l->live_url}";
                }
                $msg = $this->groups->post($room, implode("\n", $lines));
                $this->notifyAssistant(
                    $room,
                    $msg,
                    'not.assistant.live_start',
                    "LIVE dimulai di {$plat} — Host {$l->host_name}".($l->title ? ': "'.Str::limit((string) $l->title, 80).'"' : ''),
                );
                $sent++;
            }
        }

        // 2. LIVE selesai: ringkasan durasi, penonton, like, follower baru + link.
        $ended = LiveSession::query()->where('is_live', false)->whereNotNull('ended_at')->where('ended_at', '>=', $since)
            ->orderBy('ended_at')->limit(self::FEED_BATCH)->get();
        foreach ($ended as $l) {
            if ($this->mark('h_live', $l->id, 'selesai')) {
                $plat = $this->platform($l->platform);
                $minutes = max(0, (int) round($l->started_at->diffInMinutes($l->ended_at)));
                $lines = [
                    "LIVE Selesai · {$plat}",
                    "Host: {$l->host_name}".($l->title ? ' — "'.Str::limit((string) $l->title, 100).'"' : ''),
                    'Durasi '.$this->duration($minutes).' · Penonton '.$this->num((int) $l->viewers_total)
                        .((int) $l->peak_viewers > 0 ? ' (puncak '.$this->num((int) $l->peak_viewers).')' : '')
                        .' · Like '.$this->num((int) $l->likes_count).' · Follower baru +'.$this->num((int) $l->new_followers),
                ];
                if ($l->live_url) {
                    $lines[] = "Link LIVE: {$l->live_url}";
                }
                $msg = $this->groups->post($room, implode("\n", $lines));
                $this->notifyAssistant(
                    $room,
                    $msg,
                    'not.assistant.live_end',
                    "LIVE selesai di {$plat} ({$l->host_name}) — durasi {$this->duration($minutes)}, penonton {$this->num((int) $l->viewers_total)}.",
                );
                $sent++;
            }
        }

        // 3. Konten video baru tayang (TikTok, Shopee Video, Instagram, Facebook, dll) + link konten bila tersedia.
        $contentPosts = ContentPost::query()
            ->where('posted_at', '>=', $since)
            ->orderBy('posted_at')
            ->limit(self::FEED_BATCH * 2)
            ->get();
        foreach ($contentPosts as $c) {
            $platKey = strtolower((string) $c->platform);
            $markKind = $platKey === 'tiktok' ? 'h_tiktok' : 'h_content';
            if ($this->mark($markKind, $c->id, 'tayang')) {
                $plat = $this->platform((string) $c->platform);
                $title = Str::limit((string) ($c->title ?: "Video {$plat} JUNSO"), 120);
                $lines = [
                    "Konten Baru Tayang · {$plat}".$this->at($c->posted_at),
                    '"'.$title.'"',
                ];
                if ($c->url) {
                    $lines[] = "Link Konten: {$c->url}";
                }
                $msg = $this->groups->post($room, implode("\n", $lines));
                $this->notifyAssistant(
                    $room,
                    $msg,
                    'not.assistant.content',
                    "Konten video baru tayang di {$plat}: \"".Str::limit($title, 90).'"',
                );
                $sent++;
            }
        }

        // 4. Konten baru tayang di Instagram, Facebook, dan Threads via mesin posting CRM + link konten.
        $posts = SocialPost::query()->with('item:id,title')->where('status', SocialPost::PUBLISHED)
            ->where('platform', '!=', SocialPost::TIKTOK)->where('updated_at', '>=', $since)->limit(self::FEED_BATCH)->get();
        foreach ($posts as $p) {
            if ($this->mark('h_video', $p->id, 'tayang')) {
                $title = Str::limit((string) ($p->item?->title ?? 'Konten JUNSO'), 120);
                $lines = [
                    "Konten Baru Tayang · {$p->label()}".$this->at($p->published_at),
                    '"'.$title.'"',
                ];
                if ($p->post_url) {
                    $lines[] = "Link Konten: {$p->post_url}";
                }
                $msg = $this->groups->post($room, implode("\n", $lines));
                $this->notifyAssistant(
                    $room,
                    $msg,
                    'not.assistant.content',
                    "Konten video baru tayang di {$p->label()}: \"".Str::limit($title, 90).'"',
                );
                $sent++;
            }
        }

        $broadcasts = SocialBroadcast::query()->where('status', SocialBroadcast::PUBLISHED)->where('kind', SocialBroadcast::KIND_CONTENT)
            ->where('platform', '!=', SocialPost::TIKTOK)->where('updated_at', '>=', $since)->limit(self::FEED_BATCH)->get();
        foreach ($broadcasts as $b) {
            if ($this->mark('h_siaran', $b->id, 'tayang')) {
                $title = Str::limit((string) ($b->title ?: 'Konten JUNSO'), 120);
                $lines = [
                    ucfirst($b->format)." Baru Tayang · {$b->label()}".$this->at($b->published_at),
                    '"'.$title.'"',
                ];
                if ($b->post_url) {
                    $lines[] = "Link Konten: {$b->post_url}";
                }
                $msg = $this->groups->post($room, implode("\n", $lines));
                $this->notifyAssistant(
                    $room,
                    $msg,
                    'not.assistant.content',
                    ucfirst($b->format)." baru tayang di {$b->label()}: \"".Str::limit($title, 90).'"',
                );
                $sent++;
            }
        }

        // Draf TikTok siap posting oleh host.
        $drafts = SocialBroadcast::query()->where('status', SocialBroadcast::PUBLISHED)->where('platform', SocialPost::TIKTOK)
            ->where('format', SocialBroadcast::DRAF)->where('updated_at', '>=', $since)->limit(self::FEED_BATCH)->get();
        foreach ($drafts as $b) {
            if ($this->mark('h_siaran', $b->id, 'draf')) {
                $title = Str::limit((string) ($b->title ?: 'Konten'), 120);
                $msg = $this->groups->post($room, 'Draf Konten Siap di TikTok'.$this->at($b->published_at)."\n\"{$title}\"\nHost tinggal tambah musik dan posting dari aplikasi TikTok.");
                $this->notifyAssistant(
                    $room,
                    $msg,
                    'not.assistant.content',
                    "Draf video siap posting di TikTok: \"".Str::limit($title, 90).'"',
                );
                $sent++;
            }
        }

        // 5. Aktivitas operasional penting real-time (maksimal 5 per jenis agar tidak banjir):
        // 5a. Peringatan stok kritis / habis.
        if (Schema::hasTable('system_alerts')) {
            $stockAlerts = SystemAlert::query()
                ->where('status', SystemAlert::STATUS_OPEN)
                ->where('code', 'like', 'stock.%')
                ->where('created_at', '>=', $since)
                ->orderBy('created_at')
                ->limit(5)
                ->get();
            foreach ($stockAlerts as $al) {
                if ($this->mark('h_stock', $al->id, 'open')) {
                    $msg = $this->groups->post($room, "Aktivitas Stok Kritis\n".Str::limit((string) $al->title, 140)."\nSegera cek persediaan di menu Stok Gudang.");
                    $this->notifyAssistant($room, $msg, 'not.assistant.activity', 'Stok kritis: '.Str::limit((string) $al->title, 120));
                    $sent++;
                }
            }
        }

        // 5b. Pendaftar affiliate baru.
        if (Schema::hasTable('affiliate_submissions')) {
            $affiliates = AffiliateSubmission::query()
                ->where('created_at', '>=', $since)
                ->orderBy('created_at')
                ->limit(5)
                ->get();
            foreach ($affiliates as $aff) {
                if ($this->mark('h_aff', $aff->id, 'new')) {
                    $handle = trim((string) ($aff->tiktok_username ?? ''));
                    $summary = "{$aff->full_name}".($handle !== '' ? " ({$handle})" : '').' baru mendaftar Program Affiliate JUNSO.';
                    $msg = $this->groups->post($room, "Aktivitas Affiliate Baru\n{$summary}");
                    $this->notifyAssistant($room, $msg, 'not.assistant.activity', "Affiliate baru: {$summary}");
                    $sent++;
                }
            }
        }

        // 5c. Komplain QC baru.
        if (Schema::hasTable('qc_complaints')) {
            $complaints = QcComplaint::query()
                ->where('is_dummy', false)
                ->where('created_at', '>=', $since)
                ->orderBy('created_at')
                ->limit(5)
                ->get();
            foreach ($complaints as $comp) {
                if ($this->mark('h_qc', $comp->id, 'new')) {
                    $label = trim((string) ($comp->product_name ?: $comp->sku ?: 'Pesanan'));
                    $desc = Str::limit(trim((string) ($comp->description ?: $comp->category ?: 'Perlu pengecekan QC')), 140);
                    $msg = $this->groups->post($room, "Aktivitas QC · Komplain Baru\n{$label}".($comp->channel ? " ({$comp->channel})" : '')."\n{$desc}");
                    $this->notifyAssistant($room, $msg, 'not.assistant.activity', "Komplain QC baru: {$label} — {$desc}");
                    $sent++;
                }
            }
        }

        // 5d. Konten baru disetujui (APPROVED) di Content Planner.
        if (Schema::hasTable('content_planner_items')) {
            $approved = ContentPlannerItem::query()
                ->where('approval_status', 'APPROVED')
                ->whereNotNull('approved_at')
                ->where('approved_at', '>=', $since)
                ->orderBy('approved_at')
                ->limit(5)
                ->get();
            foreach ($approved as $item) {
                if ($this->mark('h_approve', $item->id, 'approved')) {
                    $pic = $item->creator_name ? " (PIC: {$item->creator_name})" : '';
                    $title = Str::limit((string) $item->title, 120);
                    $msg = $this->groups->post($room, "Aktivitas Konten · Disetujui\n\"{$title}\"{$pic} telah disetujui dan siap dijadwalkan tayang.");
                    $this->notifyAssistant($room, $msg, 'not.assistant.content', "Konten disetujui: \"{$title}\"{$pic}");
                    $sent++;
                }
            }
        }

        // 5e. Paket berisiko macet / RTS (> 3 hari berstatus Dikirim belum selesai).
        if (Schema::hasTable('omnichannel_orders')) {
            $stuckOrders = OmnichannelOrder::query()
                ->with('channel:id,name')
                ->where('status_unified', 'shipped')
                ->whereRaw('COALESCE(shipped_at, ordered_at) <= ?', [now()->subDays(3)])
                ->whereRaw('COALESCE(shipped_at, ordered_at) >= ?', [now()->subDays(21)])
                ->orderBy('ordered_at')
                ->limit(5)
                ->get();
            foreach ($stuckOrders as $ord) {
                if ($this->mark('h_stuck', $ord->id, 'warn')) {
                    $refAt = $ord->shipped_at ?? $ord->ordered_at;
                    $days = max(3, (int) ($refAt?->diffInDays(now()) ?? 3));
                    $chName = $ord->channel?->name ?? 'Toko';
                    $resi = $ord->airwaybill_number ? " · Resi {$ord->airwaybill_number}" : '';
                    $city = $ord->shipping_city ? " ({$ord->shipping_city})" : '';
                    $msg = $this->groups->post(
                        $room,
                        "Peringatan Paket Macet · {$days} Hari Belum Selesai\n"
                        ."#{$ord->order_number} · {$chName}{$city}{$resi}\n"
                        .'Segera cek status kurir atau konfirmasi pembeli untuk mencegah retur (RTS).'
                    );
                    $this->notifyAssistant($room, $msg, 'not.assistant.activity', "Paket macet {$days} hari: #{$ord->order_number} ({$chName})");
                    $sent++;
                }
            }
        }

        return $sent;
    }

    /** Kirim notifikasi lonceng Web CRM, popup toast, dan poller Android APK untuk kabar Asisten Junso. */
    private function notifyAssistant(DailyTask $room, DailyTaskMessage $msg, string $action, string $summary): void
    {
        app(ActivityService::class)->record(
            actor: null,
            module: 'NOT',
            message: $summary,
            link: "/tasks?task={$room->id}&msg={$msg->id}",
            action: $action,
        );
    }

    /** Kirim rekap aktivitas harian sore (18.00 WIB) sekali per hari kecuali dipaksa. */
    public function sendEvening(bool $force = false): bool
    {
        $room = $this->groups->room(NotGroupService::DAILY);
        $today = now(self::TZ)->toDateString();
        if ($room === null || (! $force && CrmSetting::get('not_group_evening_report_date') === $today)) {
            return false;
        }
        $msg = $this->groups->post($room, $this->evening($room));
        $this->notifyAssistant($room, $msg, 'not.assistant.daily', 'Rekap aktivitas sore dari Asisten Junso sudah masuk.');
        CrmSetting::set('not_group_evening_report_date', $today);

        return true;
    }

    /** Rekap aktivitas hari ini (00.00 WIB sampai sekarang) untuk room Laporan Harian Junso. */
    public function evening(DailyTask $room): string
    {
        $todayStart = CarbonImmutable::now(self::TZ)->startOfDay();
        $nowWib = CarbonImmutable::now(self::TZ);
        [$from, $to] = [$todayStart->utc(), $nowWib->utc()];
        $withRevenue = $this->ownersOnly($room);

        $lines = [
            'Rekap Aktivitas Hari Ini · '.$todayStart->translatedFormat('l, j F Y').' (update pukul '.$nowWib->format('H.i').' WIB)',
            '',
        ];

        // 1. Pesanan hari ini.
        $orders = OmnichannelOrder::query()
            ->whereIn('status_unified', ErpReportService::PAID_STATUSES)
            ->where('is_sample', false)
            ->whereBetween('ordered_at', [$from, $to]);
        $orderIds = (clone $orders)->pluck('id');
        $units = $orderIds->isEmpty() ? 0 : (int) DB::table('omnichannel_order_items')->whereIn('omnichannel_order_id', $orderIds)->sum('qty');
        $lines[] = '1. Pesanan hari ini: '.$orderIds->count().' pesanan lunas, '.$this->num($units).' pcs.'
            .($withRevenue ? ' Omzet '.$this->rp((int) (clone $orders)->sum('gross_amount')).'.' : '');

        // 2. LIVE hari ini (+ link).
        $lives = LiveSession::query()->whereBetween('started_at', [$from, $to])->orderBy('started_at')->get();
        if ($lives->isEmpty()) {
            $lines[] = '2. LIVE hari ini: belum ada sesi LIVE.';
        } else {
            $liveSummary = $lives->map(function (LiveSession $l): string {
                $status = $l->is_live ? 'Sedang LIVE' : $this->num((int) $l->viewers_total).' penonton';

                return "{$l->host_name} ({$this->platform($l->platform)}, {$status})".($l->live_url ? " {$l->live_url}" : '');
            })->take(4)->implode('; ');
            $lines[] = '2. LIVE hari ini: '.$lives->count().' sesi — '.$liveSummary.'.';
        }

        // 3. Konten tayang hari ini (+ link).
        $tiktokToday = ContentPost::query()->where('platform', 'tiktok')->whereBetween('posted_at', [$from, $to])->orderByDesc('posted_at')->get(['title', 'url']);
        $metaToday = SocialPost::query()->with('item:id,title')->where('status', SocialPost::PUBLISHED)->where('platform', '!=', SocialPost::TIKTOK)->whereBetween('published_at', [$from, $to])->get();
        $broadcastToday = SocialBroadcast::query()->where('status', SocialBroadcast::PUBLISHED)->where('kind', SocialBroadcast::KIND_CONTENT)->where('platform', '!=', SocialPost::TIKTOK)->whereBetween('published_at', [$from, $to])->get();
        $totalContent = $tiktokToday->count() + $metaToday->count() + $broadcastToday->count();
        if ($totalContent === 0) {
            $lines[] = '3. Konten tayang hari ini: belum ada konten baru tayang.';
        } else {
            $links = collect()
                ->merge($tiktokToday->map(fn ($c) => Str::limit((string) $c->title, 45).($c->url ? ' '.$c->url : '')))
                ->merge($metaToday->map(fn ($p) => Str::limit((string) ($p->item?->title ?? 'Konten'), 45).($p->post_url ? ' '.$p->post_url : '')))
                ->merge($broadcastToday->map(fn ($b) => Str::limit((string) $b->title, 45).($b->post_url ? ' '.$b->post_url : '')))
                ->take(4)
                ->implode('; ');
            $lines[] = "3. Konten tayang hari ini: {$totalContent} konten — {$links}.";
        }

        // 4. Stok, QC, dan Affiliate hari ini.
        $stockCount = Schema::hasTable('system_alerts')
            ? SystemAlert::query()->where('status', SystemAlert::STATUS_OPEN)->where('code', 'like', 'stock.%')->count()
            : 0;
        $qcDone = Schema::hasTable('qc_packages')
            ? QcPackage::query()->where('is_dummy', false)->whereBetween('updated_at', [$from, $to])->whereIn('status', ['lolos_qc', 'diserahkan'])->count()
            : 0;
        $newAff = Schema::hasTable('affiliate_submissions')
            ? AffiliateSubmission::query()->whereBetween('created_at', [$from, $to])->count()
            : 0;
        $lines[] = "4. Operasional hari ini: {$qcDone} paket QC diproses, {$newAff} pendaftar affiliate baru, {$stockCount} peringatan stok aktif.";

        // 5. Ringkasan aktivitas tim hari ini (tanpa pesan pribadi / sensitif).
        $activities = Schema::hasTable('activity_events')
            ? ActivityEvent::query()
                ->whereNull('target_user_id')
                ->whereNull('target_role')
                ->whereBetween('created_at', [$from, $to])
                ->whereIn('module', ['Pesanan', 'Stok', 'Produk', 'Live dan Konten', 'Live & Konten', 'Pelanggan', 'Acara Offline'])
                ->latest('created_at')
                ->limit(4)
                ->get(['module', 'message', 'public_message'])
            : collect();
        if ($activities->isNotEmpty()) {
            $lines[] = '5. Aktivitas tim hari ini:';
            foreach ($activities as $ev) {
                $msg = Str::limit((string) ($ev->public_message ?: $ev->message), 110);
                $lines[] = "   • [{$ev->module}] {$msg}";
            }
        } else {
            $lines[] = '5. Aktivitas tim hari ini: tidak ada catatan perubahan operasional tambahan.';
        }

        return implode("\n", $lines);
    }

    /* ---------------------------------------------------------------------
     | Laporan Harian Junso (Pagi 08.00 WIB)
     * ------------------------------------------------------------------- */

    /** Kirim laporan harian sekali per hari kecuali dipaksa. */
    public function sendDaily(bool $force = false): bool
    {
        $room = $this->groups->room(NotGroupService::DAILY);
        $today = now(self::TZ)->toDateString();
        if ($room === null || (! $force && CrmSetting::get('not_group_daily_report_date') === $today)) {
            return false;
        }
        $msg = $this->groups->post($room, $this->daily($room));
        $this->notifyAssistant($room, $msg, 'not.assistant.daily', 'Laporan Harian pagi dari Asisten Junso sudah masuk.');
        CrmSetting::set('not_group_daily_report_date', $today);

        return true;
    }

    /** Isi laporan harian untuk kemarin WIB. Omzet hanya bila semua anggota grup adalah Owner. */
    public function daily(DailyTask $room): string
    {
        $today = CarbonImmutable::now(self::TZ)->startOfDay();
        $start = $today->subDay();
        [$from, $to] = [$start->utc(), $today->utc()];
        $withRevenue = $this->ownersOnly($room);
        $lines = ['Laporan Harian Junso, '.$start->translatedFormat('l, j F Y'), ''];

        // 1. Penjualan per toko.
        $orders = OmnichannelOrder::query()->whereIn('status_unified', ErpReportService::PAID_STATUSES)->where('is_sample', false)
            ->where('ordered_at', '>=', $from)->where('ordered_at', '<', $to);
        $ids = (clone $orders)->pluck('id');
        $units = $ids->isEmpty() ? 0 : (int) DB::table('omnichannel_order_items')->whereIn('omnichannel_order_id', $ids)->sum('qty');
        $perChannel = DB::table('omnichannel_orders')->join('channels', 'channels.id', '=', 'omnichannel_orders.channel_id')
            ->whereIn('omnichannel_orders.id', $ids)->groupBy('channels.name')
            ->selectRaw('channels.name as kanal, COUNT(*) as n')->orderByDesc('n')->get()
            ->map(fn ($r) => "{$r->kanal} {$r->n}")->implode(', ');
        $lines[] = '1. Penjualan: '.$ids->count().' pesanan lunas, '.$this->num($units).' pcs.'.($perChannel !== '' ? ' Per toko: '.$perChannel.'.' : '')
            .($withRevenue ? ' Omzet '.$this->rp((int) (clone $orders)->sum('gross_amount')).'.' : '');

        // 2. Produk terlaris.
        $top = $ids->isEmpty() ? collect() : DB::table('omnichannel_order_items')->whereIn('omnichannel_order_id', $ids)
            ->groupBy('product_name')->selectRaw('product_name, SUM(qty) as units')->orderByDesc('units')->limit(3)->get();
        $lines[] = '2. Terlaris: '.($top->isEmpty() ? 'belum ada penjualan.' : $top->map(fn ($r) => Str::limit((string) $r->product_name, 40).' '.$this->num((int) $r->units).' pcs')->implode('; ').'.');

        // 3. Stok dari peringatan stok yang masih terbuka.
        $stock = Schema::hasTable('system_alerts') ? SystemAlert::query()->where('status', SystemAlert::STATUS_OPEN)->where('code', 'like', 'stock.%')->get(['code', 'title']) : collect();
        $out = $stock->filter(fn ($a) => str_starts_with((string) $a->code, 'stock.out'))->count();
        $lines[] = '3. Stok: '.($stock->isEmpty() ? 'aman, tidak ada peringatan.' : "{$out} produk habis, ".($stock->count() - $out).' hampir habis. '.$stock->take(3)->pluck('title')->map(fn ($t) => Str::limit((string) $t, 60))->implode('; ').'.');

        // 4. LIVE kemarin.
        $lives = LiveSession::query()->where('started_at', '>=', $from)->where('started_at', '<', $to)->get();
        $minutes = (int) $lives->sum(fn (LiveSession $l) => $l->ended_at ? max(0, $l->started_at->diffInMinutes($l->ended_at)) : 0);
        $lines[] = '4. LIVE: '.($lives->isEmpty() ? 'tidak ada sesi.' : $lives->count().' sesi, total '.$this->duration((int) round($minutes)).', penonton '.$this->num((int) $lives->sum('viewers_total')).((int) $lives->max('peak_viewers') > 0 ? ', puncak tertinggi '.$this->num((int) $lives->max('peak_viewers')) : '').'.');

        // 5. Konten kemarin.
        $content = ContentPost::query()->where('posted_at', '>=', $from)->where('posted_at', '<', $to)->get(['title', 'views', 'platform']);
        $other = SocialPost::query()->where('status', SocialPost::PUBLISHED)->where('platform', '!=', SocialPost::TIKTOK)->whereBetween('published_at', [$from, $to])->count()
            + SocialBroadcast::query()->where('status', SocialBroadcast::PUBLISHED)->where('kind', SocialBroadcast::KIND_CONTENT)->whereBetween('published_at', [$from, $to])->count();
        $best = $content->sortByDesc('views')->first();
        $lines[] = '5. Konten: '.$content->count().' tayang di TikTok'.($other > 0 ? ", {$other} di platform lain" : '').'.'
            .($best ? ' Views tertinggi '.$this->num((int) $best->views).': "'.Str::limit((string) $best->title, 60).'".' : '');

        // 6. QC.
        $late = Schema::hasTable('qc_packages') ? QcPackage::query()->where('is_dummy', false)->whereNotNull('courier_cutoff_at')
            ->where('courier_cutoff_at', '<', now())->whereIn('status', [...QcPackage::OPEN_STATUSES, 'lolos_qc'])->count() : 0;
        $complaints = Schema::hasTable('qc_complaints') ? QcComplaint::query()->where('is_dummy', false)->whereDate('reported_on', $start->toDateString())->count() : 0;
        $lines[] = "6. QC: {$late} paket lewat cutoff dan belum diserahkan, {$complaints} komplain baru.";

        // 7. Affiliate.
        $newAff = AffiliateSubmission::query()->where('created_at', '>=', $from)->where('created_at', '<', $to)->count();
        $priority = Schema::hasTable('affiliate_screenings') ? AffiliateScreening::query()->where('verdict', 'prioritas')->whereNull('decision')->count() : 0;
        $lines[] = "7. Affiliate: {$newAff} pendaftar baru, {$priority} Prioritas menunggu keputusan.";

        // 8. Tugas NOT terlambat.
        $overdue = DailyTask::query()->where('is_system_room', false)->where('room_kind', DailyTask::KIND_TASK)
            ->whereNotNull('end_date')->where('end_date', '<', $today->toDateString())
            ->whereNotIn('status', [TaskStatus::Completed->value])->count();
        $lines[] = "8. Tugas NOT terlambat: {$overdue}.";

        // 9. Jadwal hari ini.
        [$tFrom, $tTo] = [$today->utc(), $today->addDay()->utc()];
        $liveToday = LiveSchedule::query()->where('status', 'scheduled')->whereBetween('scheduled_at', [$tFrom, $tTo])->orderBy('scheduled_at')->get();
        $postToday = SocialPost::query()->whereIn('status', SocialPost::PENDING)->whereBetween('scheduled_at', [$tFrom, $tTo])->count()
            + SocialBroadcast::query()->whereIn('status', [SocialBroadcast::SCHEDULED, SocialBroadcast::WAITING_LIVE])->whereBetween('scheduled_at', [$tFrom, $tTo])->count();
        $lines[] = '9. Hari ini: '.($liveToday->isEmpty() ? 'belum ada jadwal LIVE' : $liveToday->count().' LIVE, '.$liveToday->map(fn ($s) => $s->scheduled_at->copy()->timezone(self::TZ)->format('H.i').' '.$s->host_name)->implode(', '))
            .", {$postToday} posting terjadwal.";

        if (! $withRevenue) {
            $lines[] = '';
            $lines[] = 'Omzet tidak ditampilkan karena grup ini juga berisi Karyawan. Owner melihatnya di Beranda.';
        }

        return implode("\n", $lines);
    }

    /* ---------------------------------------------------------------------
     | Grup Masalah Teknis (Khusus Chat Admin/Staf IT, Owner & Karyawan)
     * ------------------------------------------------------------------- */

    /**
     * Grup "Masalah Teknis" khusus chat manusia (Admin/Staf IT, Owner, Karyawan)
     * tanpa kiriman bot otomatis agar tidak mengganggu laporan kendala tim.
     */
    public function technicalFeed(): int
    {
        return 0;
    }

    /** Tidak mengirim bot laporan mingguan ke grup chat Masalah Teknis. */
    public function sendWeeklyIt(bool $force = false): bool
    {
        return false;
    }

    public function weeklyIt(): string
    {
        $now = now();
        $from = $now->copy()->subDays(7);
        $prev = $now->copy()->subDays(14);
        $issues = 0;
        $lines = ['Laporan Masalah Teknis Mingguan, '.$from->copy()->timezone(self::TZ)->translatedFormat('j M').' sampai '.$now->copy()->timezone(self::TZ)->translatedFormat('j M Y'), ''];

        // 1. Backup tiap hari.
        try {
            $days = collect($this->backups->listBackups())
                ->map(fn ($b) => Carbon::parse($b['created_at']))->filter(fn ($d) => $d->gte($from))
                ->map(fn ($d) => $d->copy()->timezone(self::TZ)->toDateString())->unique()->count();
        } catch (Throwable) {
            $days = 0;
        }
        $issues += $days < 7 ? 1 : 0;
        $lines[] = "1. Backup: ada di {$days} dari 7 hari.".($days < 7 ? ' Ada hari tanpa backup, perlu dicek.' : ' Aman.');

        // 2. Sinkron gagal dibanding minggu lalu.
        $now7 = SyncLog::query()->where('status', 'failed')->where('created_at', '>=', $from)->count();
        $last7 = SyncLog::query()->where('status', 'failed')->whereBetween('created_at', [$prev, $from])->count();
        $topics = SyncLog::query()->where('status', 'failed')->where('created_at', '>=', $from)
            ->select('topic', DB::raw('COUNT(*) as total'))->groupBy('topic')->orderByDesc('total')->limit(3)->get();
        $trend = $now7 === $last7 ? 'sama dengan' : ($now7 > $last7 ? 'naik dari' : 'turun dari');
        $issues += $now7 > $last7 ? 1 : 0;
        $lines[] = "2. Sinkron gagal: {$now7}, {$trend} {$last7} minggu lalu.".($topics->isNotEmpty() ? ' Paling banyak: '.$topics->map(fn ($t) => "{$t->topic} {$t->total}x")->implode(', ').'.' : '');

        // 3. Posting gagal.
        $postFailed = SocialPost::query()->where('status', SocialPost::FAILED)->where('updated_at', '>=', $from)->count()
            + SocialBroadcast::query()->where('status', SocialBroadcast::FAILED)->where('updated_at', '>=', $from)->count();
        $issues += $postFailed > 0 ? 1 : 0;
        $lines[] = "3. Posting gagal: {$postFailed}.".($postFailed > 0 ? ' Cek di Jadwal AI atau Content Planner.' : ' Aman.');

        // 4. Antrean gagal.
        $jobs = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->where('failed_at', '>=', $from)->count() : 0;
        $issues += $jobs > 0 ? 1 : 0;
        $lines[] = "4. Antrean gagal: {$jobs}.".($jobs > 0 ? ' Perlu dicek.' : ' Aman.');

        // 5. Error di log 7 hari.
        $errors = $this->logErrorsSince($from);
        $issues += ($errors ?? 0) > 0 ? 1 : 0;
        $lines[] = '5. Error di log: '.($errors === null ? 'log tidak bisa dibaca.' : $errors.'.'.($errors > 0 ? ' Perlu dicek.' : ' Aman.'));

        // 6. Ruang disk dibanding minggu lalu.
        $free = @disk_free_space(storage_path());
        $total = @disk_total_space(storage_path());
        if ($free !== false && $total !== false && $total > 0) {
            $gb = $free / 1073741824;
            $pct = (int) round($free / $total * 100);
            $lastGb = (float) CrmSetting::get('not_group_it_disk_gb', '0');
            CrmSetting::set('not_group_it_disk_gb', (string) round($gb, 2));
            $low = $pct < 10 || $gb < 2;
            $issues += $low ? 1 : 0;
            $change = $lastGb > 0 ? ', minggu lalu '.number_format($lastGb, 1, ',', '.').' GB' : '';
            $lines[] = '6. Ruang disk: sisa '.number_format($gb, 1, ',', '.')." GB, {$pct} persen".$change.'.'.($low ? ' Hampir penuh, perlu dicek.' : ' Aman.');
        } else {
            $lines[] = '6. Ruang disk: tidak bisa dibaca di server ini.';
        }

        // 7. Token koneksi.
        $tokenNotes = [];
        $expired = Channel::query()->whereNotNull('token_expires_at')->where('token_expires_at', '<', $now)->pluck('name')->all();
        if ($expired !== []) {
            $tokenNotes[] = 'token kedaluwarsa dan belum diperbarui: '.implode(', ', $expired);
        }
        try {
            $threads = $this->threads->status();
            if ($threads['connected'] && $threads['expires_at'] && Carbon::parse($threads['expires_at'])->lt($now->copy()->addDays(7))) {
                $tokenNotes[] = 'token Threads habis '.Carbon::parse($threads['expires_at'])->timezone(self::TZ)->translatedFormat('j M');
            }
        } catch (Throwable) {
            // Threads belum disambungkan.
        }
        $issues += $tokenNotes === [] ? 0 : 1;
        $lines[] = '7. Token koneksi: '.($tokenNotes === [] ? 'aman.' : implode('; ', $tokenNotes).'. Perlu disambungkan ulang.');

        // 8. Gangguan sistem yang masih terbuka, di luar peringatan stok.
        $alerts = Schema::hasTable('system_alerts') ? SystemAlert::query()->where('status', SystemAlert::STATUS_OPEN)->where('code', 'not like', 'stock.%')->count() : 0;
        $issues += $alerts > 0 ? 1 : 0;
        $lines[] = "8. Gangguan sistem terbuka: {$alerts}.".($alerts > 0 ? ' Lihat rinciannya di laporan harian.' : ' Aman.');

        $lines[] = '';
        $lines[] = $issues === 0 ? 'Kesimpulan: minggu ini aman.' : "Kesimpulan: {$issues} hal perlu ditangani minggu ini.";

        return implode("\n", $lines);
    }

    /** Hitung baris ERROR di log sejak tanggal tertentu dari 8 MB terakhir tiap file, tanpa membaca isi pesan. */
    private function logErrorsSince(Carbon $from): ?int
    {
        $files = glob(storage_path('logs').'/laravel*.log') ?: [];
        if ($files === []) {
            return 0;
        }
        $dates = collect(range(0, 7))->map(fn (int $i) => now()->subDays($i)->toDateString())->filter(fn ($d) => $d >= $from->toDateString())->implode('|');
        $total = 0;
        foreach ($files as $file) {
            if (filemtime($file) < $from->getTimestamp()) {
                continue;
            }
            $handle = @fopen($file, 'rb');
            if ($handle === false) {
                return null;
            }
            $size = (int) filesize($file);
            $read = min($size, 8 * 1048576);
            fseek($handle, $size - $read);
            $chunk = (string) fread($handle, $read);
            fclose($handle);
            $total += preg_match_all('/^\[('.$dates.')[^\]]*\] \w+\.(ERROR|CRITICAL|ALERT|EMERGENCY):/m', $chunk);
        }

        return $total;
    }

    /* ---------------------------------------------------------------------
     | Bantuan
     * ------------------------------------------------------------------- */

    /** True bila semua anggota grup, termasuk pembuatnya, adalah Owner. */
    private function ownersOnly(DailyTask $room): bool
    {
        $ids = $room->recipients()->pluck('users.id')->push($room->created_by)->unique();

        return User::query()->whereIn('id', $ids)->get()->every(fn (User $u): bool => $u->userRole() === UserRole::Owner);
    }

    private function mark(string $source, int $refId, string $event): bool
    {
        return DB::table('posting_bells')->insertOrIgnore([
            'source' => $source, 'ref_id' => $refId, 'event' => $event, 'created_at' => now(),
        ]) === 1;
    }

    private function failedText(string $platform, string $title, ?string $error): string
    {
        return "Gagal tayang di {$platform}: \"".Str::limit($title, 120).'".'
            .($error ? ' Alasan: '.Str::limit($error, 200).'.' : '')
            .' Cek dan coba lagi di menu Upload Konten.';
    }

    private function at(mixed $time): string
    {
        return $time ? ' pukul '.Carbon::parse($time)->timezone(self::TZ)->format('H.i').' WIB' : '';
    }

    private function platform(?string $p): string
    {
        return match (strtolower((string) $p)) {
            'shopee' => 'Shopee',
            'instagram' => 'Instagram',
            'facebook' => 'Facebook',
            default => 'TikTok',
        };
    }

    private function duration(int $minutes): string
    {
        return $minutes >= 60 ? intdiv($minutes, 60).' jam '.($minutes % 60).' menit' : $minutes.' menit';
    }

    private function num(int $n): string
    {
        return number_format($n, 0, ',', '.');
    }

    private function rp(int $n): string
    {
        return 'Rp'.number_format($n, 0, ',', '.');
    }
}
