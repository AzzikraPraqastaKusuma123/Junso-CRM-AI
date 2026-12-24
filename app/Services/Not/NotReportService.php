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

        // 1. LIVE dimulai (TikTok / Shopee) + link langsung klik + target acuan 30 hari.
        $started = LiveSession::query()->where('is_live', true)->where('started_at', '>=', $since)->orderBy('started_at')->limit(self::FEED_BATCH)->get();
        foreach ($started as $l) {
            if ($this->mark('h_live', $l->id, 'mulai')) {
                $plat = $this->platform($l->platform);
                $lines = [
                    "LIVE Dimulai · {$plat}".$this->at($l->started_at),
                    "Host: {$l->host_name}".($l->title ? ' — "'.Str::limit((string) $l->title, 100).'"' : ''),
                ];
                if ((int) $l->current_viewers > 0) {
                    $lines[] = 'Penonton aktif saat ini: '.$this->num((int) $l->current_viewers).' orang.';
                }
                if ($l->live_url) {
                    $lines[] = "Link LIVE: {$l->live_url}";
                }
                $avgPeak30 = (int) round((float) LiveSession::query()
                    ->official()
                    ->where('is_live', false)
                    ->where('started_at', '>=', now()->subDays(30))
                    ->avg('peak_viewers'));
                if ($avgPeak30 > 0) {
                    $lines[] = 'Target acuan: lampaui rata-rata puncak 30 hari ('.$this->num($avgPeak30).' penonton) dan sematkan keranjang produk unggulan di 15 menit awal.';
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

        // 2. LIVE selesai: ringkasan durasi, penonton, like, follower baru, metrik produk, dan analisis LIVE + link.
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
                    ...$this->buildLiveAnalysisLines($l),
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

        // 3. Konten video baru tayang (TikTok, Shopee Video, Instagram, Facebook, dll) + link + data dan analisis konten.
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
                    ...$this->buildContentAnalysisLines($c),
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

        // 3b. Evaluasi performa konten lintas semua platform (TikTok, Instagram, Facebook, Threads, Shopee):
        // kirim 1x setelah konten berumur >= 2 jam dan sudah memiliki angka view atau interaksi nyata.
        $evaluablePosts = ContentPost::query()
            ->official()
            ->where('posted_at', '>=', $since)
            ->where('posted_at', '<=', now()->subHours(2))
            ->where(function ($q): void {
                $q->where('views', '>', 0)
                    ->orWhere('likes', '>', 0)
                    ->orWhere('comments', '>', 0)
                    ->orWhere('shares', '>', 0);
            })
            ->orderByDesc('posted_at')
            ->limit(8)
            ->get();
        foreach ($evaluablePosts as $c) {
            if ($this->mark('h_content_eval', $c->id, 'analisa')) {
                $plat = $this->platform((string) $c->platform);
                $title = Str::limit((string) ($c->title ?: "Konten {$plat} JUNSO"), 120);
                $lines = [
                    "Analisis Konten · {$plat}".$this->at($c->posted_at),
                    '"'.$title.'"',
                    ...$this->buildContentAnalysisLines($c, includeBaselineAlways: true),
                ];
                if ($c->url) {
                    $lines[] = "Link Konten: {$c->url}";
                }
                $msg = $this->groups->post($room, implode("\n", $lines));
                $summaryMetric = (int) $c->views > 0
                    ? $this->num((int) $c->views).' view'
                    : $this->num((int) $c->likes + (int) $c->comments + (int) $c->shares).' interaksi';
                $this->notifyAssistant(
                    $room,
                    $msg,
                    'not.assistant.content',
                    "Analisis konten {$plat}: \"".Str::limit($title, 80)."\" ({$summaryMetric})",
                );
                $sent++;
            }
        }

        // 4. Konten baru tayang di Instagram, Facebook, dan Threads via mesin posting CRM + link konten + analisis awal.
        $posts = SocialPost::query()->with('item:id,title')->where('status', SocialPost::PUBLISHED)
            ->where('platform', '!=', SocialPost::TIKTOK)->where('updated_at', '>=', $since)->limit(self::FEED_BATCH)->get();
        foreach ($posts as $p) {
            if ($p->post_url && ContentPost::query()->where('url', $p->post_url)->exists()) {
                continue;
            }
            if ($this->mark('h_video', $p->id, 'tayang')) {
                $title = Str::limit((string) ($p->item?->title ?? 'Konten JUNSO'), 120);
                $lines = [
                    "Konten Baru Tayang · {$p->label()}".$this->at($p->published_at),
                    '"'.$title.'"',
                    "Analisis Konten: Konten baru tayang di {$p->label()} — pantau jangkauan, komentar awal, dan klik profil dalam 2 jam pertama.",
                ];
                if ($p->post_url) {
                    $lines[] = "Link Konten: {$p->post_url}";
                }
                $msg = $this->groups->post($room, implode("\n", $lines));
                $this->notifyAssistant(
                    $room,
                    $msg,
                    'not.assistant.content',
                    "Konten baru tayang di {$p->label()}: \"".Str::limit($title, 90).'"',
                );
                $sent++;
            }
        }

        $broadcasts = SocialBroadcast::query()->where('status', SocialBroadcast::PUBLISHED)->where('kind', SocialBroadcast::KIND_CONTENT)
            ->where('platform', '!=', SocialPost::TIKTOK)->where('updated_at', '>=', $since)->limit(self::FEED_BATCH)->get();
        foreach ($broadcasts as $b) {
            if ($b->post_url && ContentPost::query()->where('url', $b->post_url)->exists()) {
                continue;
            }
            if ($this->mark('h_siaran', $b->id, 'tayang')) {
                $title = Str::limit((string) ($b->title ?: 'Konten JUNSO'), 120);
                $lines = [
                    ucfirst($b->format)." Baru Tayang · {$b->label()}".$this->at($b->published_at),
                    '"'.$title.'"',
                    "Analisis Konten: ".ucfirst($b->format)." baru tayang di {$b->label()} — pantau respon penonton dan balas komentar awal.",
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

        // 2. LIVE hari ini (+ link + ringkasan pesanan).
        $lives = LiveSession::query()->whereBetween('started_at', [$from, $to])->orderBy('started_at')->get();
        if ($lives->isEmpty()) {
            $lines[] = '2. LIVE hari ini: belum ada sesi LIVE.';
        } else {
            $liveOrders = (int) $lives->sum('orders_count');
            $liveUnits = (int) $lives->sum('units_sold');
            $liveSummary = $lives->map(function (LiveSession $l): string {
                $status = $l->is_live ? 'Sedang LIVE' : $this->num((int) $l->viewers_total).' penonton';

                return "{$l->host_name} ({$this->platform($l->platform)}, {$status})".($l->live_url ? " {$l->live_url}" : '');
            })->take(4)->implode('; ');
            $orderSuffix = $liveOrders > 0 ? " · {$this->num($liveOrders)} pesanan ({$this->num($liveUnits)} pcs)" : '';
            $lines[] = '2. LIVE hari ini: '.$lives->count().' sesi — '.$liveSummary.$orderSuffix.'.';
        }

        // 3. Konten tayang hari ini di semua platform (TikTok, Instagram, Facebook, Threads, Shopee) + link + data engagement.
        $allPostsToday = ContentPost::query()->official()->whereBetween('posted_at', [$from, $to])->orderByDesc('posted_at')->get(['platform', 'title', 'url', 'views', 'likes', 'comments', 'shares', 'orders_count']);
        $knownUrlsToday = $allPostsToday->pluck('url')->filter()->all();
        $metaToday = SocialPost::query()->with('item:id,title')->where('status', SocialPost::PUBLISHED)->where('platform', '!=', SocialPost::TIKTOK)->whereBetween('published_at', [$from, $to])->get()
            ->reject(fn ($p) => $p->post_url && in_array($p->post_url, $knownUrlsToday, true));
        $broadcastToday = SocialBroadcast::query()->where('status', SocialBroadcast::PUBLISHED)->where('kind', SocialBroadcast::KIND_CONTENT)->where('platform', '!=', SocialPost::TIKTOK)->whereBetween('published_at', [$from, $to])->get()
            ->reject(fn ($b) => $b->post_url && in_array($b->post_url, $knownUrlsToday, true));
        $totalContent = $allPostsToday->count() + $metaToday->count() + $broadcastToday->count();
        if ($totalContent === 0) {
            $lines[] = '3. Konten tayang hari ini: belum ada konten baru tayang.';
        } else {
            $todayViews = (int) $allPostsToday->sum('views');
            $todayEng = (int) $allPostsToday->sum('likes') + (int) $allPostsToday->sum('comments') + (int) $allPostsToday->sum('shares');
            $erText = $todayViews > 0 ? ', ER '.number_format($todayEng / $todayViews * 100, 1, ',', '.').'%' : '';
            $metricNote = $todayViews > 0 ? " (total {$this->num($todayViews)} view{$erText})" : '';
            $links = collect()
                ->merge($allPostsToday->map(fn ($c) => '['.$this->platform((string) $c->platform).'] '.Str::limit((string) $c->title, 42).((int) $c->views > 0 ? ' ('.$this->num((int) $c->views).' view)' : '').($c->url ? ' '.$c->url : '')))
                ->merge($metaToday->map(fn ($p) => '['.$p->label().'] '.Str::limit((string) ($p->item?->title ?? 'Konten'), 42).($p->post_url ? ' '.$p->post_url : '')))
                ->merge($broadcastToday->map(fn ($b) => '['.$b->label().'] '.Str::limit((string) $b->title, 42).($b->post_url ? ' '.$b->post_url : '')))
                ->take(5)
                ->implode('; ');
            $lines[] = "3. Konten tayang hari ini: {$totalContent} konten{$metricNote} — {$links}.";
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

        // 4. LIVE kemarin (+ konversi pesanan & pcs tanpa omzet di grup bersama).
        $lives = LiveSession::query()->where('started_at', '>=', $from)->where('started_at', '<', $to)->get();
        $minutes = (int) $lives->sum(fn (LiveSession $l) => $l->ended_at ? max(0, $l->started_at->diffInMinutes($l->ended_at)) : 0);
        $liveOrders = (int) $lives->sum('orders_count');
        $liveUnits = (int) $lives->sum('units_sold');
        $lines[] = '4. LIVE: '.($lives->isEmpty() ? 'tidak ada sesi.' : $lives->count().' sesi, total '.$this->duration((int) round($minutes)).', penonton '.$this->num((int) $lives->sum('viewers_total'))
            .((int) $lives->max('peak_viewers') > 0 ? ', puncak tertinggi '.$this->num((int) $lives->max('peak_viewers')) : '')
            .($liveOrders > 0 ? ', '.$this->num($liveOrders).' pesanan ('.$this->num($liveUnits).' pcs)' : '').'.');

        // 5. Konten kemarin lintas semua platform (TikTok, Instagram, Facebook, Threads, Shopee) + engagement.
        $content = ContentPost::query()->official()->where('posted_at', '>=', $from)->where('posted_at', '<', $to)->get(['title', 'views', 'likes', 'comments', 'shares', 'orders_count', 'platform']);
        $tiktokCount = $content->filter(fn (ContentPost $c): bool => strtolower((string) $c->platform) === 'tiktok')->count();
        $metaSyncedCount = $content->count() - $tiktokCount;
        $other = $metaSyncedCount
            + SocialPost::query()->where('status', SocialPost::PUBLISHED)->where('platform', '!=', SocialPost::TIKTOK)->whereBetween('published_at', [$from, $to])->count()
            + SocialBroadcast::query()->where('status', SocialBroadcast::PUBLISHED)->where('kind', SocialBroadcast::KIND_CONTENT)->whereBetween('published_at', [$from, $to])->count();
        $best = $content->sortByDesc('views')->first();
        $totViews = (int) $content->sum('views');
        $totEng = (int) $content->sum('likes') + (int) $content->sum('comments') + (int) $content->sum('shares');
        $erPart = $totViews > 0 ? ' Total '.$this->num($totViews).' view, ER '.number_format($totEng / $totViews * 100, 1, ',', '.').'%.' : '';
        $platBreakdown = $content->groupBy(fn (ContentPost $c): string => $this->platform((string) $c->platform))
            ->map(fn ($g, string $p): string => "{$p} {$g->count()}")
            ->implode(', ');
        $lines[] = '5. Konten: '.$tiktokCount.' tayang di TikTok'.($other > 0 ? ", {$other} di platform lain (IG/FB/Meta/Shopee)" : '').'.'
            .($platBreakdown !== '' && $metaSyncedCount > 0 ? " Rincian: {$platBreakdown}." : '')
            .$erPart
            .($best ? ' Views tertinggi '.$this->num((int) $best->views).' ('.$this->platform((string) $best->platform).'): "'.Str::limit((string) $best->title, 60).'".' : '');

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
     | Data & Analisis Konten + LIVE untuk Ruang Bot Asisten Junso
     * ------------------------------------------------------------------- */

    /**
     * Ringkasan data & analisis LIVE serta Konten (7 & 30 hari) untuk panel atas ruang Asisten Junso.
     * Tidak menyertakan angka rupiah/omzet karena ruang ini beranggotakan Owner, Admin, dan Karyawan.
     *
     * @return array<string, mixed>
     */
    public function assistantContentLiveSnapshot(): array
    {
        $nowWib = CarbonImmutable::now(self::TZ);
        $from7 = $nowWib->startOfDay()->subDays(6)->utc();
        $from30 = $nowWib->startOfDay()->subDays(29)->utc();

        $liveNow = Schema::hasTable('live_sessions')
            ? LiveSession::query()
                ->official()
                ->where('is_live', true)
                ->where('started_at', '>=', now()->subHours(12))
                ->orderByDesc('started_at')
                ->limit(3)
                ->get()
                ->map(fn (LiveSession $s): array => [
                    'id' => $s->id,
                    'host_name' => $s->host_name,
                    'title' => $s->title,
                    'platform' => $this->platform($s->platform),
                    'live_url' => $s->live_url,
                    'current_viewers' => (int) $s->current_viewers,
                    'views' => (int) ($s->views_total > 0 ? $s->views_total : $s->viewers_total),
                    'peak_viewers' => (int) $s->peak_viewers,
                    'orders_count' => (int) $s->orders_count,
                    'minutes' => max(0, (int) round($s->started_at->diffInMinutes(now()))),
                ])
                ->values()
                ->all()
            : [];

        $sessions30 = Schema::hasTable('live_sessions')
            ? LiveSession::query()
                ->official()
                ->where('is_live', false)
                ->where('started_at', '>=', $from30)
                ->orderByDesc('started_at')
                ->get()
            : collect();

        $viewsOf = fn (LiveSession $s): int => (int) ($s->views_total > 0 ? $s->views_total : $s->viewers_total);
        $sessions7 = $sessions30->filter(fn (LiveSession $s): bool => $s->started_at->gte($from7));
        $liveViews7 = (int) $sessions7->sum($viewsOf);
        $liveOrders7 = (int) $sessions7->sum('orders_count');
        $liveUnits7 = (int) $sessions7->sum('units_sold');
        $liveViews30 = (int) $sessions30->sum($viewsOf);
        $liveOrders30 = (int) $sessions30->sum('orders_count');
        $avgLiveViews30 = $sessions30->count() > 0 ? (int) round($liveViews30 / $sessions30->count()) : 0;
        $ordersPer1k = $liveViews30 > 0 ? round($liveOrders30 / $liveViews30 * 1000, 1) : null;

        $bestHostGroup = $sessions30->groupBy('host_name')->map(fn ($g, string $host): array => [
            'host' => $host,
            'sessions' => $g->count(),
            'avg_views' => (int) round($g->avg($viewsOf)),
            'orders' => (int) $g->sum('orders_count'),
        ])->sortByDesc('avg_views')->first();

        $bestHourGroup = $sessions30->groupBy(fn (LiveSession $s): int => (int) $s->started_at->copy()->timezone(self::TZ)->format('G'))
            ->map(fn ($g, int $h): array => [
                'slot' => sprintf('%02d.00–%02d.00 WIB', $h, ($h + 1) % 24),
                'avg_views' => (int) round($g->avg($viewsOf)),
            ])->sortByDesc('avg_views')->first();

        /** @var LiveSession|null $latestLive */
        $latestLive = $sessions30->first();
        $latestLiveData = $latestLive !== null ? [
            'id' => $latestLive->id,
            'host_name' => $latestLive->host_name,
            'title' => $latestLive->title,
            'platform' => $this->platform($latestLive->platform),
            'live_url' => $latestLive->live_url,
            'date_label' => $latestLive->started_at->copy()->timezone(self::TZ)->locale('id')->translatedFormat('D, j M · H.i').' WIB',
            'duration_label' => $this->duration($latestLive->durationMinutes()),
            'views' => $viewsOf($latestLive),
            'peak_viewers' => (int) $latestLive->peak_viewers,
            'likes' => (int) $latestLive->likes_count,
            'orders' => (int) $latestLive->orders_count,
            'units' => (int) $latestLive->units_sold,
        ] : null;

        $liveAnalysisNote = match (true) {
            $liveNow !== [] => 'Sesi LIVE sedang berlangsung — pantau puncak penonton, dorong interaksi komentar, dan sematkan produk terlaris berkala.',
            $sessions30->isEmpty() => 'Belum ada sesi LIVE selesai dalam 30 hari terakhir. Jadwalkan LIVE rutin agar trafik dan konversi keranjang meningkat.',
            $ordersPer1k !== null && $ordersPer1k < 2.0 && $avgLiveViews30 >= 200 => 'Trafik LIVE sudah masuk (rata-rata '.$this->num($avgLiveViews30).' view/sesi), namun konversi masih '.$ordersPer1k.' order per 1.000 view. Perkuat demo produk, promo bundling, dan CTA keranjang tiap 5 menit.',
            $bestHostGroup !== null && $bestHourGroup !== null => "Jam terkuat {$bestHourGroup['slot']} dengan host teratas {$bestHostGroup['host']} (rata-rata ".$this->num($bestHostGroup['avg_views']).' view/sesi). Pertahankan jadwal di jam ramai ini.',
            default => 'Rata-rata '.$this->num($avgLiveViews30).' view per sesi LIVE dalam 30 hari terakhir ('.$sessions7->count().' sesi di 7 hari terakhir).',
        };

        $posts30 = Schema::hasTable('content_posts')
            ? ContentPost::query()
                ->official()
                ->where('posted_at', '>=', $from30)
                ->orderByDesc('posted_at')
                ->get()
            : collect();
        $posts7 = $posts30->filter(fn (ContentPost $c): bool => $c->posted_at !== null && $c->posted_at->gte($from7));

        $contentViews7 = (int) $posts7->sum('views');
        $contentViews30 = (int) $posts30->sum('views');
        $avgContentViews30 = $posts30->count() > 0 ? (int) round($contentViews30 / $posts30->count()) : 0;
        $likes7 = (int) $posts7->sum('likes');
        $comments7 = (int) $posts7->sum('comments');
        $shares7 = (int) $posts7->sum('shares');
        $eng30 = (int) $posts30->sum('likes') + (int) $posts30->sum('comments') + (int) $posts30->sum('shares');
        $erPct30 = $contentViews30 > 0 ? round($eng30 / $contentViews30 * 100, 1) : 0.0;
        $contentOrders7 = (int) $posts7->sum('orders_count');
        $contentUnits7 = (int) $posts7->sum('units_sold');

        $bestPillar = $posts30->groupBy(fn (ContentPost $c): string => (string) ($c->pillar ?: 'lainnya'))
            ->map(fn ($g, string $p): array => [
                'pillar' => ContentPost::pillarLabel($p),
                'posts' => $g->count(),
                'avg_views' => (int) round((float) $g->avg('views')),
            ])->sortByDesc('avg_views')->first();

        /** @var ContentPost|null $topPost */
        $topPost = $posts30->sortByDesc('views')->first();
        $mapPost = function (ContentPost $c): array {
            $v = (int) $c->views;
            $eng = (int) $c->likes + (int) $c->comments + (int) $c->shares;

            return [
                'id' => $c->id,
                'title' => Str::limit((string) ($c->title ?: 'Video JUNSO'), 95),
                'platform' => $this->platform($c->platform),
                'pillar' => ContentPost::pillarLabel((string) ($c->pillar ?: 'lainnya')),
                'url' => $c->url,
                'views' => $v,
                'likes' => (int) $c->likes,
                'comments' => (int) $c->comments,
                'shares' => (int) $c->shares,
                'er_pct' => $v > 0 ? round($eng / $v * 100, 1) : 0.0,
                'orders' => (int) $c->orders_count,
                'posted_label' => $c->posted_at?->copy()->timezone(self::TZ)->locale('id')->translatedFormat('j M · H.i').' WIB',
            ];
        };

        $contentAnalysisNote = match (true) {
            $posts30->isEmpty() => 'Belum ada data konten resmi dalam 30 hari terakhir. Unggah konten konsisten agar analisis hook dan pilar dapat dibaca.',
            $erPct30 >= 4.0 && $bestPillar !== null => "Interaksi konten sehat (ER {$erPct30}%). Pilar terkuat adalah {$bestPillar['pillar']} (rata-rata ".$this->num($bestPillar['avg_views']).' view) — perbanyak variasi hook dari pilar ini.',
            $contentViews30 > 0 && $erPct30 < 2.0 => "Rata-rata {$this->num($avgContentViews30)} view/video namun engagement masih rendah (ER {$erPct30}%). Perkuat hook 3 detik pertama, pertanyaan di akhir video, dan balasan komentar awal.",
            $bestPillar !== null => "Pilar terbaik 30 hari adalah {$bestPillar['pillar']} (rata-rata ".$this->num($bestPillar['avg_views'])." view, ER {$erPct30}%). Tingkatkan frekuensi upload konsisten.",
            default => "Tercatat {$posts7->count()} konten baru di 7 hari terakhir dengan total ".$this->num($contentViews7).' view.',
        };

        return [
            'updated_label' => $nowWib->format('H.i').' WIB',
            'live_now' => $liveNow,
            'live' => [
                'sessions_7d' => $sessions7->count(),
                'sessions_30d' => $sessions30->count(),
                'total_views_7d' => $liveViews7,
                'avg_views_30d' => $avgLiveViews30,
                'peak_max_30d' => (int) ($sessions30->max('peak_viewers') ?? 0),
                'orders_7d' => $liveOrders7,
                'units_7d' => $liveUnits7,
                'orders_per_1000' => $ordersPer1k,
                'best_host' => $bestHostGroup['host'] ?? null,
                'best_hour' => $bestHourGroup['slot'] ?? null,
                'latest_session' => $latestLiveData,
                'analysis_note' => $liveAnalysisNote,
            ],
            'content' => [
                'posts_7d' => $posts7->count(),
                'posts_30d' => $posts30->count(),
                'total_views_7d' => $contentViews7,
                'total_views_30d' => $contentViews30,
                'avg_views_30d' => $avgContentViews30,
                'total_likes_7d' => $likes7,
                'total_comments_7d' => $comments7,
                'total_shares_7d' => $shares7,
                'engagement_rate_pct' => $erPct30,
                'orders_7d' => $contentOrders7,
                'units_7d' => $contentUnits7,
                'best_pillar' => $bestPillar['pillar'] ?? null,
                'top_post' => $topPost !== null ? $mapPost($topPost) : null,
                'recent_posts' => $posts30->take(3)->map($mapPost)->values()->all(),
                'analysis_note' => $contentAnalysisNote,
            ],
        ];
    }

    /**
     * Susun baris data metrik dan analisis singkat untuk satu konten video (tanpa angka rupiah/omzet).
     *
     * @return list<string>
     */
    private function buildContentAnalysisLines(ContentPost $c, bool $includeBaselineAlways = false): array
    {
        $pillar = ContentPost::pillarLabel((string) ($c->pillar ?: 'lainnya'));
        $views = (int) $c->views;
        $likes = (int) $c->likes;
        $comments = (int) $c->comments;
        $shares = (int) $c->shares;
        $orders = (int) $c->orders_count;
        $units = (int) $c->units_sold;
        $clicks = (int) $c->product_clicks;
        $durationSec = (int) $c->duration_seconds;

        $metaParts = ["Pilar: {$pillar}"];
        if ($durationSec > 0) {
            $metaParts[] = 'Durasi: '.($durationSec >= 60 ? intdiv($durationSec, 60).' mnt '.($durationSec % 60).' dtk' : $durationSec.' dtk');
        }

        $lines = [implode(' · ', $metaParts)];

        if ($views > 0 || $likes > 0 || $comments > 0 || $shares > 0 || $includeBaselineAlways) {
            $eng = $likes + $comments + $shares;
            $er = $views > 0 ? round($eng / $views * 100, 1) : 0.0;
            $statLine = 'Data Konten: '.$this->num($views).' view · '.$this->num($likes).' like · '.$this->num($comments).' komen · '.$this->num($shares).' share (ER '.number_format($er, 1, ',', '.').'%)';
            if ($clicks > 0 || $orders > 0) {
                $statLine .= ' · '.($clicks > 0 ? $this->num($clicks).' klik produk, ' : '').$this->num($orders).' pesanan ('.$this->num($units).' pcs)';
            }
            $lines[] = $statLine;

            $avgPlatformQuery = ContentPost::query()
                ->official()
                ->whereKeyNot($c->id)
                ->where('platform', strtolower((string) $c->platform))
                ->where('posted_at', '>=', now()->subDays(30))
                ->where('views', '>', 0);
            $avg30 = (clone $avgPlatformQuery)->count() >= 2
                ? (int) round((float) $avgPlatformQuery->avg('views'))
                : (int) round((float) ContentPost::query()
                    ->official()
                    ->whereKeyNot($c->id)
                    ->where('posted_at', '>=', now()->subDays(30))
                    ->where('views', '>', 0)
                    ->avg('views'));

            if ($avg30 > 0 && $views > 0) {
                $diffPct = (int) round(($views - $avg30) / $avg30 * 100);
                $cmp = $diffPct >= 0 ? "+{$diffPct}% di atas rata-rata 30 hari ({$this->num($avg30)} view)" : "{$diffPct}% di bawah rata-rata 30 hari ({$this->num($avg30)} view)";
                $note = $diffPct >= 20
                    ? "Analisis Konten: Performa kuat ({$cmp}) dengan ER ".number_format($er, 1, ',', '.').'%. Balas komentar aktif dan siapkan konten turunan dari hook ini.'
                    : ($er >= 4.0
                        ? "Analisis Konten: Interaksi bagus (ER ".number_format($er, 1, ',', '.')."%), jangkauan {$cmp}. Dorong share/komentar atau uji ulang jam tayang."
                        : "Analisis Konten: Jangkauan {$cmp}, ER ".number_format($er, 1, ',', '.').'%. Evaluasi 3 detik pembuka (hook), caption, dan CTA komentar.');
                $lines[] = $note;
            } elseif ($views > 0) {
                $lines[] = $er >= 4.0
                    ? 'Analisis Konten: Respon awal positif (ER '.number_format($er, 1, ',', '.').'%). Pertahankan tempo dan balas komentar penonton.'
                    : 'Analisis Konten: Konten sudah ditonton '.$this->num($views).' kali (ER '.number_format($er, 1, ',', '.').'%). Dorong interaksi komentar dan pantau klik profil/keranjang.';
            } elseif ($eng > 0) {
                $lines[] = 'Analisis Konten: Sudah mencatat '.$this->num($eng).' interaksi awal ('.$this->num($likes).' like, '.$this->num($comments).' komen, '.$this->num($shares).' share). Balas komentar aktif untuk memperluas jangkauan organik.';
            }
        } else {
            $lines[] = 'Analisis Konten: Video baru tayang — pantau lonjakan 2 jam pertama, pin komentar ajakan diskusi, dan pastikan keranjang produk terpasang.';
        }

        return $lines;
    }

    /**
     * Susun baris data konversi dan analisis singkat untuk sesi LIVE selesai (tanpa rupiah/omzet).
     *
     * @return list<string>
     */
    private function buildLiveAnalysisLines(LiveSession $l): array
    {
        $views = (int) ($l->views_total > 0 ? $l->views_total : $l->viewers_total);
        $orders = (int) $l->orders_count;
        $units = (int) $l->units_sold;
        $clicks = (int) $l->product_clicks;
        $avgWatch = (int) $l->avg_watch_seconds;
        $per1k = $views > 0 ? round($orders / $views * 1000, 1) : null;

        $extras = [];
        if ($avgWatch > 0) {
            $extras[] = 'Rata-rata tonton '.($avgWatch >= 60 ? intdiv($avgWatch, 60).' mnt '.($avgWatch % 60).' dtk' : $avgWatch.' dtk');
        }
        if ($clicks > 0) {
            $extras[] = 'Klik produk '.$this->num($clicks).($l->ctr_pct ? ' (CTR '.number_format((float) $l->ctr_pct, 1, ',', '.').'%)' : '');
        }
        if ($orders > 0 || $units > 0) {
            $extras[] = 'Pesanan '.$this->num($orders).' ('.$this->num($units).' pcs)'.($per1k !== null ? ' · '.number_format($per1k, 1, ',', '.').' order/1.000 view' : '');
        }

        $lines = [];
        if ($extras !== []) {
            $lines[] = 'Data LIVE: '.implode(' · ', $extras);
        }

        $avg30 = (int) round((float) LiveSession::query()
            ->official()
            ->whereKeyNot($l->id)
            ->where('is_live', false)
            ->where('started_at', '>=', now()->subDays(30))
            ->avg(DB::raw('CASE WHEN views_total > 0 THEN views_total ELSE viewers_total END')));

        if ($avg30 > 0 && $views > 0) {
            $diffPct = (int) round(($views - $avg30) / $avg30 * 100);
            $cmp = $diffPct >= 0 ? "+{$diffPct}% di atas rata-rata 30 hari ({$this->num($avg30)} view)" : "{$diffPct}% di bawah rata-rata 30 hari ({$this->num($avg30)} view)";
            $advice = $orders === 0 && $views >= 300
                ? 'Trafik masuk tetapi belum ada konversi order — evaluasi promo flash, demo pemakaian, dan pengingat keranjang kuning.'
                : ($diffPct >= 15
                    ? 'Sesi di atas rata-rata — catat jam tayang dan susunan produk sesi ini sebagai pola siaran berikutnya.'
                    : 'Evaluasi hook pembuka 10 menit pertama dan konsistensi interaksi host dengan komentar penonton.');
            $lines[] = "Analisis LIVE: {$cmp}. {$advice}";
        } elseif ($views > 0) {
            $lines[] = $orders > 0
                ? 'Analisis LIVE: Sesi menghasilkan '.$this->num($orders).' pesanan dari '.$this->num($views).' penonton. Catat produk yang paling sering ditanyakan penonton.'
                : 'Analisis LIVE: Sesi menjangkau '.$this->num($views).' penonton. Dorong CTA keranjang dan promo terbatas di sesi berikutnya untuk konversi.';
        }

        return $lines;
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

    /**
     * Ambil feed pesan LIVE dan Analisis Konten terbaru dari ruang Asisten Junso
     * untuk ditampilkan juga di AI Asisten luar grup (floating AssistantWidget).
     *
     * @return list<array{id: int, kind: string, label: string, title: string, body: string, created_at: string|null, time_label: string|null}>
     */
    public function recentLiveContentFeed(int $limit = 6): array
    {
        $room = $this->groups->room(NotGroupService::DAILY);
        if ($room === null) {
            return [];
        }

        return DailyTaskMessage::query()
            ->where('daily_task_id', $room->id)
            ->where('message_type', 'status_update')
            ->where('created_at', '>=', now()->subDays(7))
            ->latest('id')
            ->limit(25)
            ->get(['id', 'message', 'created_at'])
            ->map(function (DailyTaskMessage $m): array {
                $meta = NotGroupService::classifyAssistantMessage((string) $m->message);

                return [
                    'id' => (int) $m->id,
                    'kind' => $meta['kind'],
                    'label' => $meta['label'],
                    'title' => $meta['title'],
                    'body' => (string) $m->message,
                    'created_at' => $m->created_at?->toIso8601String(),
                    'time_label' => $m->created_at?->copy()->timezone(self::TZ)->locale('id')->translatedFormat('j M · H.i').' WIB',
                ];
            })
            ->filter(fn (array $item): bool => in_array($item['kind'], ['live', 'content'], true))
            ->take($limit)
            ->values()
            ->all();
    }

    private function platform(?string $p): string
    {
        return match (strtolower((string) $p)) {
            'shopee' => 'Shopee',
            'instagram' => 'Instagram',
            'facebook' => 'Facebook',
            'threads' => 'Threads',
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
