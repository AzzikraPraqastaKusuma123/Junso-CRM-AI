<?php

namespace App\Services\Not;

use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\AffiliateScreening;
use App\Models\AffiliateSubmission;
use App\Models\Channel;
use App\Models\ContentPlannerItem;
use App\Models\ContentPlannerVideo;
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
     | Laporan Konten dan Live (digabungkan ke ruang Asisten Junso)
     * ------------------------------------------------------------------- */

    /**
     * Seluruh kabar LIVE, konten baru tayang, draf TikTok, gagal tayang, dan konten video baru
     * kini digabungkan langsung ke ruang Asisten Junso (DAILY) agar tidak terpecah menjadi banyak grup.
     */
    public function contentFeed(): int
    {
        return $this->dailyLiveFeed();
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
                $fromDraft = NotVideoImport::query()->where('content_planner_item_id', $p->content_planner_item_id)->exists()
                    ? ' (video dari draf NOT)'
                    : '';
                $lines = [
                    "Konten Baru Tayang · {$p->label()}".$this->at($p->published_at),
                    '"'.$title.'"'.$fromDraft,
                    "Analisis Konten: Konten baru tayang di {$p->label()} — 2 jam pertama sangat menentukan keluasan distribusi organik awal.",
                    "Saran Aksi: Sematkan komentar pemancing diskusi, pantau klik profil, dan balas komentar penonton maksimal dalam 15 menit.",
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
                    'Analisis Konten: '.ucfirst($b->format)." baru tayang di {$b->label()} — pantau lonjakan interaksi pada 2 jam pertama.",
                    'Saran Aksi: Balas komentar penonton dengan cepat dan sematkan ajakan diskusi singkat di kolom komentar.',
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

        // 4b. Upload / jadwal konten gagal tayang (digabungkan dari Laporan Konten dan Live).
        $failedPosts = SocialPost::query()->with('item:id,title')->where('status', SocialPost::FAILED)
            ->where('updated_at', '>=', $since)->limit(self::FEED_BATCH)->get();
        foreach ($failedPosts as $p) {
            if ($this->mark('h_video_fail', $p->id, 'gagal-'.(int) $p->attempts)) {
                $title = (string) ($p->item?->title ?? 'Konten');
                $msg = $this->groups->post($room, $this->failedText($p->label(), $title, $p->last_error));
                $this->notifyAssistant(
                    $room,
                    $msg,
                    'not.assistant.content',
                    "Gagal tayang di {$p->label()}: \"".Str::limit($title, 80).'"',
                );
                $sent++;
            }
        }
        $failedBroadcasts = SocialBroadcast::query()->where('status', SocialBroadcast::FAILED)->where('kind', SocialBroadcast::KIND_CONTENT)
            ->where('updated_at', '>=', $since)->limit(self::FEED_BATCH)->get();
        foreach ($failedBroadcasts as $b) {
            if ($this->mark('h_siaran_fail', $b->id, 'gagal-'.(int) $b->attempts)) {
                $title = (string) ($b->title ?: 'Konten');
                $msg = $this->groups->post($room, $this->failedText($b->label(), $title, $b->last_error));
                $this->notifyAssistant(
                    $room,
                    $msg,
                    'not.assistant.content',
                    "Gagal tayang di {$b->label()}: \"".Str::limit($title, 80).'"',
                );
                $sent++;
            }
        }

        // 4c. Konten video baru yang diunggah di Content Planner / Upload Konten (digabungkan dari Konten Video Baru).
        if (Schema::hasTable('content_planner_videos')) {
            $importedItemIds = Schema::hasTable('not_video_imports')
                ? NotVideoImport::query()->whereNotNull('content_planner_item_id')->pluck('content_planner_item_id')->all()
                : [];
            $newVideos = ContentPlannerVideo::query()
                ->with('item:id,title,creator_name')
                ->where('created_at', '>=', $since)
                ->when($importedItemIds !== [], fn ($q) => $q->whereNotIn('content_planner_item_id', $importedItemIds))
                ->orderBy('created_at')
                ->limit(self::FEED_BATCH)
                ->get();
            foreach ($newVideos as $vid) {
                if ($this->mark('h_planner_video', $vid->id, 'baru')) {
                    $title = Str::limit((string) ($vid->item?->title ?: $vid->original_name ?: 'Konten Video Baru'), 120);
                    $uploader = $vid->uploaded_by
                        ? (string) (User::query()->whereKey($vid->uploaded_by)->value('name') ?: $vid->item?->creator_name ?: 'Tim')
                        : (string) ($vid->item?->creator_name ?: 'Tim');
                    $fileName = Str::limit((string) ($vid->original_name ?: basename((string) $vid->path)), 80);
                    $lines = [
                        'Konten Video Baru · Content Planner'.$this->at($vid->created_at),
                        '"'.$title.'"',
                        "File: {$fileName} (diunggah oleh {$uploader})",
                        'Status: Draf video baru siap dicek dan dijadwalkan di menu Jadwal Konten atau Upload Konten.',
                    ];
                    $msg = $this->groups->post($room, implode("\n", $lines));
                    $this->notifyAssistant(
                        $room,
                        $msg,
                        'not.assistant.content',
                        "Konten video baru diunggah ({$uploader}): \"".Str::limit($title, 80).'"',
                    );
                    $sent++;
                }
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
        $watchRows30 = $sessions30->filter(fn (LiveSession $s): bool => (int) $s->avg_watch_seconds > 0);
        $enterRows30 = $sessions30->filter(fn (LiveSession $s): bool => (float) $s->enter_room_rate_pct > 0);
        $ctrRows30 = $sessions30->filter(fn (LiveSession $s): bool => (float) $s->ctr_pct > 0);
        $ctorRows30 = $sessions30->filter(fn (LiveSession $s): bool => (float) $s->click_to_order_pct > 0 || (float) $s->ctor_sku_pct > 0);
        $avgWatchSec30 = $watchRows30->isNotEmpty() ? (int) round((float) $watchRows30->avg('avg_watch_seconds')) : null;
        $avgEnterRate30 = $enterRows30->isNotEmpty() ? round((float) $enterRows30->avg('enter_room_rate_pct'), 1) : null;
        $avgLiveCtr30 = $ctrRows30->isNotEmpty() ? round((float) $ctrRows30->avg('ctr_pct'), 1) : null;
        $avgLiveCtor30 = $ctorRows30->isNotEmpty() ? round((float) $ctorRows30->avg(fn (LiveSession $s): float => max((float) $s->click_to_order_pct, (float) $s->ctor_sku_pct)), 1) : null;
        $liveAtc7 = (int) $sessions7->sum('add_to_cart_count');
        $liveClicks7 = (int) $sessions7->sum('product_clicks');
        $tiktokLive30 = $sessions30->filter(fn (LiveSession $s): bool => strtolower((string) $s->platform) !== 'shopee')->count();
        $shopeeLive30 = $sessions30->filter(fn (LiveSession $s): bool => strtolower((string) $s->platform) === 'shopee')->count();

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
            'avg_watch_seconds' => (int) $latestLive->avg_watch_seconds,
            'enter_room_rate_pct' => $latestLive->enter_room_rate_pct !== null ? round((float) $latestLive->enter_room_rate_pct, 1) : null,
            'ctr_pct' => $latestLive->ctr_pct !== null ? round((float) $latestLive->ctr_pct, 1) : null,
            'atc' => (int) $latestLive->add_to_cart_count,
            'clicks' => (int) $latestLive->product_clicks,
        ] : null;

        $liveAnalysisNote = match (true) {
            $liveNow !== [] => 'Sesi LIVE sedang berlangsung — jaga tempo interaksi komentar tiap 2 menit, lakukan demo tekstur produk yang nyata, dan sematkan produk unggulan bergantian.',
            $sessions30->isEmpty() => 'Belum ada sesi LIVE selesai dalam 30 hari terakhir. Jadwalkan LIVE rutin minimal 3 kali seminggu di jam istirahat atau malam agar trafik keranjang terbentuk.',
            $avgEnterRate30 !== null && $avgEnterRate30 < 3.0 && $sessions30->count() >= 2 => 'Rata-rata Enter Room Rate masih '.number_format($avgEnterRate30, 1, ',', '.').'% — banyak calon penonton melewati sampul LIVE. Rapikan tampilan visual depan, teks penawaran yang jelas di frame, dan pembukaan host yang langsung menunjuk masalah kulit atau rambut pria.',
            $avgWatchSec30 !== null && $avgWatchSec30 < 40 && $sessions30->count() >= 2 => 'Penonton cepat keluar (rata-rata tonton '.$avgWatchSec30.' dtk). Ubah 10 menit pembuka dengan demo langsung hasil pemakaian yang wajar dan ajukan pertanyaan singkat ke penonton baru.',
            $ordersPer1k !== null && $ordersPer1k < 2.0 && $avgLiveViews30 >= 200 => 'Trafik LIVE sudah masuk (rata-rata '.$this->num($avgLiveViews30).' view/sesi), namun konversi masih '.number_format($ordersPer1k, 1, ',', '.').' order per 1.000 view. Fokus perbaiki cara host mengarahkan ke keranjang (bandingkan masalah vs solusi produk, cek stok varian favorit, dan sebutkan promo aktif tiap 5 menit).',
            $bestHostGroup !== null && $bestHourGroup !== null => "Jam paling produktif ada di {$bestHourGroup['slot']} bersama host {$bestHostGroup['host']} (rata-rata ".$this->num($bestHostGroup['avg_views']).' view/sesi'
                .($avgLiveCtr30 !== null ? ', CTR '.number_format($avgLiveCtr30, 1, ',', '.').'%' : '')
                .'). Kunci jadwal utama di slot ini dan ulangi urutan pin produk yang paling banyak dipesan.',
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
        $contentClicks7 = (int) $posts7->sum('product_clicks');
        $contentClicks30 = (int) $posts30->sum('product_clicks');
        $commerceViews30 = (int) $posts30->filter(fn (ContentPost $c): bool => in_array(strtolower((string) $c->platform), ['tiktok', 'shopee'], true))->sum('views');
        $avgContentCtr30 = $commerceViews30 > 0 && $contentClicks30 > 0
            ? round($contentClicks30 / $commerceViews30 * 100, 2)
            : null;
        $ramaiSepiCount = $posts30->filter(function (ContentPost $c) use ($avgContentViews30): bool {
            $plat = strtolower((string) $c->platform);

            return in_array($plat, ['tiktok', 'shopee'], true)
                && (int) $c->views >= max(500, $avgContentViews30)
                && (int) $c->orders_count === 0;
        })->count();

        $platformBreakdown = $posts30
            ->groupBy(fn (ContentPost $c): string => strtolower((string) ($c->platform ?: 'tiktok')))
            ->map(function ($g, string $platKey): array {
                $v = (int) $g->sum('views');
                $e = (int) $g->sum('likes') + (int) $g->sum('comments') + (int) $g->sum('shares');

                return [
                    'key' => $platKey,
                    'platform' => $this->platform($platKey),
                    'posts' => $g->count(),
                    'views' => $v,
                    'er_pct' => $v > 0 ? round($e / $v * 100, 1) : 0.0,
                    'orders' => (int) $g->sum('orders_count'),
                ];
            })
            ->sortByDesc('views')
            ->values()
            ->all();

        $bestPillar = $posts30->groupBy(fn (ContentPost $c): string => (string) ($c->pillar ?: 'lainnya'))
            ->map(fn ($g, string $p): array => [
                'pillar' => ContentPost::pillarLabel($p),
                'posts' => $g->count(),
                'avg_views' => (int) round((float) $g->avg('views')),
                'orders' => (int) $g->sum('orders_count'),
            ])->sortByDesc('avg_views')->first();

        /** @var ContentPost|null $topPost */
        $topPost = $posts30->sortByDesc('views')->first();
        $mapPost = function (ContentPost $c) use ($avgContentViews30): array {
            $v = (int) $c->views;
            $eng = (int) $c->likes + (int) $c->comments + (int) $c->shares;
            $er = $v > 0 ? round($eng / $v * 100, 1) : 0.0;
            $clicks = (int) $c->product_clicks;
            $ctr = $c->ctr_pct !== null && (float) $c->ctr_pct > 0
                ? round((float) $c->ctr_pct, 1)
                : ($v > 0 && $clicks > 0 ? round($clicks / $v * 100, 1) : null);
            $status = $this->classifyContentStatus($c, $avgContentViews30, $er);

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
                'er_pct' => $er,
                'clicks' => $clicks,
                'ctr_pct' => $ctr,
                'orders' => (int) $c->orders_count,
                'status_label' => $status['label'],
                'posted_label' => $c->posted_at?->copy()->timezone(self::TZ)->locale('id')->translatedFormat('j M · H.i').' WIB',
            ];
        };

        $contentAnalysisNote = match (true) {
            $posts30->isEmpty() => 'Belum ada data konten resmi dalam 30 hari terakhir. Unggah konten rutin agar pola hook, pilar pemenang, dan konversi keranjang bisa dibaca.',
            $ramaiSepiCount >= 2 && $contentOrders7 === 0 => "Ada {$ramaiSepiCount} konten dengan jangkauan di atas rata-rata tetapi belum menghasilkan pesanan — hook awal sudah menarik perhatian, namun jembatan ke produk dan ajakan cek keranjang belum tegas. Perkuat demo pemakaian dan pin komentar etalase.",
            $erPct30 >= 4.0 && $bestPillar !== null => "Respon audiens sehat (ER ".number_format($erPct30, 1, ',', '.')."%). Pilar {$bestPillar['pillar']} paling menarik perhatian (rata-rata ".$this->num($bestPillar['avg_views']).' view) — buat 2 variasi hook baru dari sudut pandang masalah kulit/rambut yang sama dan balas komentar teratas dengan video lanjutan.',
            $contentViews30 > 0 && $erPct30 < 2.0 => "Rata-rata {$this->num($avgContentViews30)} view/video namun interaksi masih tipis (ER ".number_format($erPct30, 1, ',', '.').'%). Ganti 3 detik pembuka agar langsung menunjukkan situasi nyata pria sehari-hari, lalu tutup dengan satu pertanyaan sederhana untuk memancing komentar.',
            $bestPillar !== null => "Pilar terkuat 30 hari adalah {$bestPillar['pillar']} (rata-rata ".$this->num($bestPillar['avg_views']).' view, ER '.number_format($erPct30, 1, ',', '.').'%). Jaga ritme upload lintas TikTok dan Meta sambil uji ulang angle yang paling banyak dikomentari.',
            default => "Tercatat {$posts7->count()} konten baru di 7 hari terakhir dengan total ".$this->num($contentViews7).' view.',
        };

        return [
            'updated_label' => $nowWib->format('H.i').' WIB',
            'live_now' => $liveNow,
            'live' => [
                'sessions_7d' => $sessions7->count(),
                'sessions_30d' => $sessions30->count(),
                'tiktok_sessions_30d' => $tiktokLive30,
                'shopee_sessions_30d' => $shopeeLive30,
                'total_views_7d' => $liveViews7,
                'avg_views_30d' => $avgLiveViews30,
                'peak_max_30d' => (int) ($sessions30->max('peak_viewers') ?? 0),
                'avg_enter_room_rate_pct' => $avgEnterRate30,
                'avg_watch_seconds' => $avgWatchSec30,
                'avg_ctr_pct' => $avgLiveCtr30,
                'avg_ctor_pct' => $avgLiveCtor30,
                'total_clicks_7d' => $liveClicks7,
                'total_atc_7d' => $liveAtc7,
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
                'clicks_7d' => $contentClicks7,
                'avg_ctr_pct' => $avgContentCtr30,
                'orders_7d' => $contentOrders7,
                'units_7d' => $contentUnits7,
                'ramai_sepi_count' => $ramaiSepiCount,
                'best_pillar' => $bestPillar['pillar'] ?? null,
                'platform_breakdown' => $platformBreakdown,
                'top_post' => $topPost !== null ? $mapPost($topPost) : null,
                'recent_posts' => $posts30->take(3)->map($mapPost)->values()->all(),
                'analysis_note' => $contentAnalysisNote,
            ],
        ];
    }

    /**
     * Klasifikasi kualitas satu konten ala Head of Marketing JUNSO (membedakan platform commerce vs Meta).
     *
     * @return array{code: string, label: string}
     */
    private function classifyContentStatus(ContentPost $c, int $avg30, float $er): array
    {
        $plat = strtolower((string) $c->platform);
        $isCommerce = in_array($plat, ['tiktok', 'shopee'], true);
        $views = (int) $c->views;
        $orders = (int) $c->orders_count;
        $clicks = (int) $c->product_clicks;
        $comments = (int) $c->comments;
        $shares = (int) $c->shares;
        $eng = (int) $c->likes + $comments + $shares;

        if ($views === 0 && $eng === 0) {
            return ['code' => 'new', 'label' => 'Baru Tayang'];
        }

        $aboveAvg = $avg30 > 0 ? $views >= (int) round($avg30 * 1.2) : $views >= 1000;
        $belowAvg = $avg30 > 0 ? $views <= (int) round($avg30 * 0.75) : false;

        if ($isCommerce && $orders > 0 && ($aboveAvg || $orders >= 3)) {
            return ['code' => 'star', 'label' => 'Konten Bintang'];
        }
        if ($isCommerce && $orders > 0) {
            return ['code' => 'converting', 'label' => 'Konversi Efisien'];
        }
        if ($isCommerce && $orders === 0 && ($aboveAvg || $clicks >= 15) && $views >= 500) {
            return ['code' => 'viral_no_buy', 'label' => 'Ramai Tapi Sepi Beli'];
        }
        if ($er >= 4.0 || ($comments + $shares) >= 15) {
            return ['code' => 'warm', 'label' => 'Interaksi Hangat'];
        }
        if ($aboveAvg) {
            return ['code' => 'reach', 'label' => 'Jangkauan Luas'];
        }
        if ($belowAvg && $er < 2.5) {
            return ['code' => 'weak_hook', 'label' => 'Perlu Uji Hook Baru'];
        }

        return ['code' => 'steady', 'label' => 'Performa Stabil'];
    }

    /**
     * Susun baris data metrik, klasifikasi, diagnosis manusiawi, dan saran aksi untuk satu konten video (tanpa rupiah/omzet).
     *
     * @return list<string>
     */
    private function buildContentAnalysisLines(ContentPost $c, bool $includeBaselineAlways = false): array
    {
        $platKey = strtolower((string) $c->platform);
        $platLabel = $this->platform($platKey);
        $isCommerce = in_array($platKey, ['tiktok', 'shopee'], true);
        $pillar = ContentPost::pillarLabel((string) ($c->pillar ?: 'lainnya'));
        $views = (int) $c->views;
        $likes = (int) $c->likes;
        $comments = (int) $c->comments;
        $shares = (int) $c->shares;
        $orders = (int) $c->orders_count;
        $units = (int) $c->units_sold;
        $clicks = (int) $c->product_clicks;
        $durationSec = (int) $c->duration_seconds;
        $eng = $likes + $comments + $shares;
        $er = $views > 0 ? round($eng / $views * 100, 1) : 0.0;
        $ctr = $c->ctr_pct !== null && (float) $c->ctr_pct > 0
            ? round((float) $c->ctr_pct, 1)
            : ($views > 0 && $clicks > 0 ? round($clicks / $views * 100, 1) : null);
        $clickCvr = $clicks > 0 && $orders > 0 ? round($orders / $clicks * 100, 1) : null;

        $avgPlatformQuery = ContentPost::query()
            ->official()
            ->whereKeyNot($c->id)
            ->where('platform', $platKey)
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

        $status = $this->classifyContentStatus($c, $avg30, $er);

        $metaParts = ["Pilar: {$pillar}"];
        if ($durationSec > 0) {
            $metaParts[] = 'Durasi: '.($durationSec >= 60 ? intdiv($durationSec, 60).' mnt '.($durationSec % 60).' dtk' : $durationSec.' dtk');
        }
        $metaParts[] = "Status: {$status['label']}";

        $lines = [implode(' · ', $metaParts)];

        if ($views > 0 || $eng > 0 || $includeBaselineAlways) {
            $diffPct = ($avg30 > 0 && $views > 0) ? (int) round(($views - $avg30) / $avg30 * 100) : null;
            $cmpShort = $diffPct !== null
                ? ($diffPct >= 0 ? " (+{$diffPct}% vs rata-rata)" : " ({$diffPct}% vs rata-rata)")
                : '';

            $statParts = [
                $this->num($views)." view{$cmpShort}",
                $this->num($likes).' like',
                $this->num($comments).' komen',
                $this->num($shares).' share',
                'ER '.number_format($er, 1, ',', '.').'%',
            ];
            if ($clicks > 0) {
                $statParts[] = $this->num($clicks).' klik produk'.($ctr !== null ? ' (CTR '.number_format($ctr, 1, ',', '.').'%)' : '');
            }
            if ($orders > 0 || $units > 0) {
                $orderChunk = $this->num($orders).' pesanan ('.$this->num($units).' pcs)';
                if ($clickCvr !== null) {
                    $orderChunk .= ' · CVR klik '.number_format($clickCvr, 1, ',', '.').'%';
                }
                $statParts[] = $orderChunk;
            }
            $lines[] = 'Data Konten: '.implode(' · ', $statParts);

            $cmpFull = $diffPct !== null
                ? ($diffPct >= 0
                    ? "+{$diffPct}% di atas rata-rata 30 hari ({$this->num($avg30)} view)"
                    : "{$diffPct}% di bawah rata-rata 30 hari ({$this->num($avg30)} view)")
                : null;

            // Diagnosis manusiawi berbasis posisi funnel konten & karakter platform.
            [$diagnosis, $action] = match ($status['code']) {
                'star' => [
                    'Kombinasi hook dan penyampaian produk bekerja sangat baik'.($cmpFull ? " ({$cmpFull})" : '').' — konten ini bukan cuma ramai ditonton, tetapi langsung mendorong '.$this->num($orders).' pesanan ('.$this->num($units).' pcs)'
                        .($clickCvr !== null ? ' dengan CVR klik '.number_format($clickCvr, 1, ',', '.').'%' : '').'.',
                    'Buat 2 variasi lanjutan memakai sudut pandang pembuka yang sama (ubah adegan 3 detik awal saja), lalu balas komentar pembeli teratas memakai video balasan agar jangkauan terus bergulir.',
                ],
                'converting' => [
                    'Konversi efisien: meski jangkauan '.($cmpFull ?? 'masih bertumbuh').', audiens yang menonton langsung percaya dan menghasilkan '.$this->num($orders).' pesanan ('.$this->num($units).' pcs). Pesan produk sudah tepat sasaran.',
                    'Pertahankan struktur penjelasan produk di tengah video, lalu uji 2 hook pembuka lebih tajam untuk menarik penonton lebih luas atau pertimbangkan dorongan promosi bila stok SKU aman.',
                ],
                'viral_no_buy' => [
                    'Konten ramai ditonton'.($cmpFull ? " ({$cmpFull})" : '').($clicks > 0 ? " dan menghasilkan {$this->num($clicks)} klik produk" : '').', namun belum berubah menjadi pesanan. Pembukaan video sudah menarik, tetapi penonton belum cukup yakin saat melihat produk atau penawarannya.',
                    $clicks > 0
                        ? 'Cek ulasan, stok varian, dan kejelasan cara pakai di halaman produk, lalu sematkan komentar yang menjawab keraguan utama pembeli (misalnya jenis kulit yang cocok dan urutan pakai).'
                        : 'Tambahkan demo pemakaian nyata di pertengahan video (bukan hanya di akhir), pastikan tautan keranjang aktif, dan akhiri dengan ajakan jelas untuk mengecek varian sesuai kondisi kulit/rambut.',
                ],
                'warm' => [
                    ($isCommerce
                        ? 'Penonton menyukai topik ini (ER '.number_format($er, 1, ',', '.').'%'.($cmpFull ? ", jangkauan {$cmpFull}" : '').')'
                            .($comments === 0 && $shares === 0 ? ', tetapi komentar dan share masih 0 sehingga dorongan organik tertahan.' : '.')
                        : "Respon audiens {$platLabel} hangat (ER ".number_format($er, 1, ',', '.').'%'.($cmpFull ? ", {$cmpFull}" : '').', '.$this->num($comments).' komentar dan '.$this->num($shares).' share) — sangat sehat untuk membangun kedekatan merek dan edukasi.'),
                    $comments > 0
                        ? 'Balas seluruh komentar dalam 2 jam pertama dengan bahasa santai dan pakai pertanyaan paling sering muncul sebagai ide konten berikutnya.'
                        : 'Sematkan satu komentar pemancing diskusi (misalnya menanyakan rutinitas atau keluhan kulit penonton) untuk menggerakkan kolom komentar dan memperpanjang distribusi organik.',
                ],
                'reach' => [
                    'Jangkauan melampaui rata-rata'.($cmpFull ? " ({$cmpFull})" : '').', namun interaksi masih '.number_format($er, 1, ',', '.').'% — penonton sempat berhenti menonton tapi belum terdorong menekan like, komentar, atau share.',
                    'Evaluasi bagian tengah sampai akhir video: percepat tempo potongan gambar tiap 2–3 detik dan selipkan satu alasan konkret kenapa video ini layak disimpan atau dibagikan.',
                ],
                'weak_hook' => [
                    'Jangkauan '.($cmpFull ?? 'masih rendah').' dengan ER '.number_format($er, 1, ',', '.').'% — sebagian besar penonton kemungkinan langsung menggeser layar di 3 detik pembuka sebelum pesan inti tersampaikan.',
                    'Ulangi topik yang sama minggu depan dengan 3 detik awal yang langsung memperlihatkan masalah harian pria (kulit berminyak, jerawat, atau rambut cepat lepek) disertai teks layar besar yang mudah terbaca tanpa suara.',
                ],
                default => [
                    $views > 0
                        ? 'Performa berjalan stabil'.($cmpFull ? " ({$cmpFull})" : '').' dengan ER '.number_format($er, 1, ',', '.').'%'
                            .($comments === 0 ? '; komentar masih kosong sehingga sinyal diskusi belum terbentuk.' : '.')
                        : 'Sudah mencatat '.$this->num($eng).' interaksi awal ('.$this->num($likes).' like, '.$this->num($comments).' komen, '.$this->num($shares).' share).',
                    $isCommerce
                        ? 'Pantau kenaikan view di 24 jam pertama, balas komentar yang masuk cepat, dan pastikan produk yang tampil di video sudah disematkan di keranjang.'
                        : "Balas komentar awal di {$platLabel} dan dorong interaksi lewat pertanyaan singkat di caption agar distribusi organik makin panjang.",
                ],
            };

            $lines[] = 'Analisis Konten: '.$diagnosis;
            $lines[] = 'Saran Aksi: '.$action;
        } else {
            $lines[] = "Analisis Konten: Video baru tayang di {$platLabel} — 2 jam pertama sangat menentukan apakah distribusi awal meluas.";
            $lines[] = $isCommerce
                ? 'Saran Aksi: Pastikan keranjang produk sudah terpasang rapi, sematkan komentar pemancing pertanyaan, dan balas setiap komentar baru maksimal dalam 15 menit.'
                : "Saran Aksi: Sematkan komentar pertama di {$platLabel} untuk memancing diskusi dan pantau respon 2 jam awal.";
        }

        return $lines;
    }

    /**
     * Susun baris data funnel resmi, sumber trafik, produk pin, diagnosis manusiawi, dan saran aksi untuk sesi LIVE selesai (tanpa rupiah/omzet).
     *
     * @return list<string>
     */
    private function buildLiveAnalysisLines(LiveSession $l): array
    {
        $views = (int) ($l->views_total > 0 ? $l->views_total : $l->viewers_total);
        $impressions = (int) $l->live_impressions;
        $enterRate = $l->enter_room_rate_pct !== null && (float) $l->enter_room_rate_pct > 0 ? round((float) $l->enter_room_rate_pct, 1) : null;
        $avgWatch = (int) $l->avg_watch_seconds;
        $engaged = (int) $l->engaged_viewers;
        $over1m = $l->over_1m_view_rate_pct !== null && (float) $l->over_1m_view_rate_pct > 0 ? round((float) $l->over_1m_view_rate_pct, 1) : null;
        $comments = (int) $l->comments_count;
        $clicks = (int) $l->product_clicks;
        $ctr = $l->ctr_pct !== null && (float) $l->ctr_pct > 0
            ? round((float) $l->ctr_pct, 1)
            : ($views > 0 && $clicks > 0 ? round($clicks / $views * 100, 1) : null);
        $atc = (int) $l->add_to_cart_count;
        $orders = (int) $l->orders_count;
        $units = (int) $l->units_sold;
        $ctor = max((float) ($l->click_to_order_pct ?? 0), (float) ($l->ctor_sku_pct ?? 0));
        if ($ctor <= 0 && $clicks > 0 && $orders > 0) {
            $ctor = round($orders / $clicks * 100, 1);
        }
        $per1k = $views > 0 ? round($orders / $views * 1000, 1) : null;
        $durationMin = max(1, $l->durationMinutes());
        $ordersPerHour = $orders > 0 ? round($orders / ($durationMin / 60), 1) : 0.0;

        $extras = [];
        if ($impressions > 0) {
            $extras[] = 'Impresi '.$this->num($impressions).($enterRate !== null ? ' (Enter '.number_format($enterRate, 1, ',', '.').'%)' : '');
        } elseif ($enterRate !== null) {
            $extras[] = 'Enter Rate '.number_format($enterRate, 1, ',', '.').'%';
        }
        if ($avgWatch > 0) {
            $extras[] = 'Tonton '.($avgWatch >= 60 ? intdiv($avgWatch, 60).' mnt '.($avgWatch % 60).' dtk' : $avgWatch.' dtk')
                .($over1m !== null ? ' (>1 mnt '.number_format($over1m, 1, ',', '.').'%)' : '');
        }
        if ($engaged > 0) {
            $extras[] = 'Engaged '.$this->num($engaged);
        }
        if ($comments > 0) {
            $extras[] = 'Komen '.$this->num($comments);
        }
        if ($clicks > 0) {
            $extras[] = 'Klik produk '.$this->num($clicks).($ctr !== null ? ' (CTR '.number_format($ctr, 1, ',', '.').'%)' : '');
        }
        if ($atc > 0) {
            $extras[] = 'ATC '.$this->num($atc);
        }
        if ($orders > 0 || $units > 0) {
            $orderText = 'Pesanan '.$this->num($orders).' ('.$this->num($units).' pcs)';
            if ($ctor > 0) {
                $orderText .= ' · CTOR '.number_format($ctor, 1, ',', '.').'%';
            }
            if ($per1k !== null) {
                $orderText .= ' · '.number_format($per1k, 1, ',', '.').' order/1.000 view';
            }
            $extras[] = $orderText;
        }

        $lines = [];
        if ($extras !== []) {
            $lines[] = 'Data LIVE: '.implode(' · ', $extras);
        }

        // Sumber trafik terkuat (tanpa angka rupiah).
        $sources = is_array($l->traffic_sources_json) ? $l->traffic_sources_json : [];
        if ($sources !== []) {
            usort($sources, fn ($a, $b) => (float) ($b['views_pct'] ?? $b['views'] ?? 0) <=> (float) ($a['views_pct'] ?? $a['views'] ?? 0));
            $topSrc = $sources[0] ?? null;
            if (is_array($topSrc) && ! empty($topSrc['channel'])) {
                $srcName = (string) $topSrc['channel'];
                $vPct = isset($topSrc['views_pct']) && (float) $topSrc['views_pct'] > 0
                    ? number_format((float) $topSrc['views_pct'], 1, ',', '.').'% penonton'
                    : (isset($topSrc['views']) && (int) $topSrc['views'] > 0 ? $this->num((int) $topSrc['views']).' view' : '');
                $srcSummary = trim($srcName.($vPct !== '' ? " ({$vPct})" : ''));
                // Deteksi kanal dengan impresi tinggi tetapi sedikit yang masuk ruang LIVE.
                $leakSrc = collect($sources)->first(fn ($s): bool => is_array($s)
                    && (float) ($s['impressions_pct'] ?? 0) >= 25.0
                    && (float) ($s['views_pct'] ?? 0) > 0
                    && (float) ($s['views_pct'] ?? 0) <= 10.0);
                if (is_array($leakSrc) && ! empty($leakSrc['channel']) && $leakSrc['channel'] !== $srcName) {
                    $srcSummary .= ' · Peluang besar di '.$leakSrc['channel'].' (impresi '.number_format((float) $leakSrc['impressions_pct'], 0, ',', '.').'%, masuk baru '.number_format((float) $leakSrc['views_pct'], 1, ',', '.').'%)';
                }
                $lines[] = 'Sumber Trafik: '.$srcSummary;
            }
        }

        // Ringkasan Produk Pin: pemenang order vs diklik tapi belum beli (tanpa angka rupiah).
        $pinned = is_array($l->pinned_products_json) ? $l->pinned_products_json : [];
        if ($pinned !== []) {
            $byOrder = $pinned;
            usort($byOrder, fn ($a, $b) => (int) ($b['orders'] ?? $b['units'] ?? 0) <=> (int) ($a['orders'] ?? $a['units'] ?? 0));
            $bestProd = $byOrder[0] ?? null;
            $prodNotes = [];
            if (is_array($bestProd) && ! empty($bestProd['name']) && (int) ($bestProd['orders'] ?? $bestProd['units'] ?? 0) > 0) {
                $pName = Str::limit((string) $bestProd['name'], 42);
                $pOrd = (int) ($bestProd['orders'] ?? 0);
                $pUnits = (int) ($bestProd['units'] ?? $pOrd);
                $pCtr = isset($bestProd['ctr_pct']) && (float) $bestProd['ctr_pct'] > 0
                    ? ', CTR '.number_format((float) $bestProd['ctr_pct'], 1, ',', '.').'%'
                    : '';
                $prodNotes[] = "Terlaris: {$pName} ({$this->num($pOrd)} order / {$this->num($pUnits)} pcs{$pCtr})";
            }
            $clickedNoBuy = collect($pinned)->first(fn ($p): bool => is_array($p)
                && (int) ($p['clicks'] ?? 0) >= 5
                && (int) ($p['orders'] ?? 0) === 0);
            if (is_array($clickedNoBuy) && ! empty($clickedNoBuy['name'])) {
                $prodNotes[] = 'Diklik tapi belum beli: '.Str::limit((string) $clickedNoBuy['name'], 38).' ('.$this->num((int) $clickedNoBuy['clicks']).' klik, 0 order)';
            }
            if ($prodNotes !== []) {
                $lines[] = 'Produk Pin: '.implode(' · ', $prodNotes);
            }
        }

        $avg30 = (int) round((float) LiveSession::query()
            ->official()
            ->whereKeyNot($l->id)
            ->where('is_live', false)
            ->where('started_at', '>=', now()->subDays(30))
            ->avg(DB::raw('CASE WHEN views_total > 0 THEN views_total ELSE viewers_total END')));

        $diffPct = ($avg30 > 0 && $views > 0) ? (int) round(($views - $avg30) / $avg30 * 100) : null;
        $cmp = $diffPct !== null
            ? ($diffPct >= 0 ? "+{$diffPct}% di atas rata-rata 30 hari ({$this->num($avg30)} view)" : "{$diffPct}% di bawah rata-rata 30 hari ({$this->num($avg30)} view)")
            : null;

        // Diagnosis kebocoran funnel LIVE ala Live Commerce Lead manusia.
        [$diagnosis, $action] = match (true) {
            $enterRate !== null && $enterRate < 3.0 && $impressions >= 1000 => [
                ($cmp ? "Jangkauan {$cmp}. " : '').'Kebocoran terbesar ada di pintu masuk: Enter Room Rate baru '.number_format($enterRate, 1, ',', '.').'% dari '.$this->num($impressions).' impresi — banyak orang melihat cuplikan LIVE tapi belum tertarik masuk.',
                'Perjelas visual meja produk dan banner promo singkat di layar, lalu mulai tiap 3 menit dengan kalimat pembuka yang langsung menyapa masalah kulit/rambut penonton yang baru lewat.',
            ],
            $avgWatch > 0 && $avgWatch < 40 && $views >= 200 => [
                ($cmp ? "Jangkauan {$cmp}. " : '').'Penonton sudah mau masuk tapi cepat pergi (rata-rata tonton '.$avgWatch.' dtk). Tempo awal kurang menahan perhatian sebelum produk sempat dijelaskan.',
                'Lakukan demo langsung di kamera (tekstur atau cara pakai nyata) setiap 5 menit dan panggil penonton yang baru bergabung untuk mengetik keluhan kulit mereka di kolom komentar.',
            ],
            ($clicks >= 15 || $atc >= 10) && ($orders === 0 || ($ctor > 0 && $ctor < 4.0)) => [
                ($cmp ? "Jangkauan {$cmp}. " : '').'Minat klik sudah ada ('.$this->num($clicks).' klik produk'.($atc > 0 ? ", {$this->num($atc)} ATC" : '').'), tetapi konversi ke pesanan masih tipis ('.$this->num($orders).' order). Penonton tertarik tapi ragu saat akan checkout.',
                'Jelaskan ulang kecocokan produk untuk kulit berminyak/berjerawat secara wajar, cek kelengkapan varian stok dan voucher aktif, lalu buat penawaran paket hemat yang jelas sebelum timer berakhir.',
            ],
            $views >= 300 && $orders === 0 => [
                ($cmp ? "Jangkauan {$cmp}. " : '').'Trafik masuk ('.$this->num($views).' penonton) namun belum menghasilkan pesanan — jembatan dari obrolan host ke etalase produk masih terlalu halus.',
                'Sematkan satu produk utama sejak menit ke-5, tunjukkan kemasan dekat kamera, dan arahkan jelas nomor etalase tiap 5 menit dengan penjelasan manfaat yang mudah dipahami.',
            ],
            $orders > 0 && (($diffPct !== null && $diffPct >= 15) || ($per1k !== null && $per1k >= 4.0)) => [
                ($cmp ? "Sesi kuat ({$cmp}). " : 'Sesi berjalan kuat. ').'Menghasilkan '.$this->num($orders).' pesanan ('.$this->num($units).' pcs, sekitar '.number_format($ordersPerHour, 1, ',', '.').' order/jam)'.($ctor > 0 ? ' dengan CTOR '.number_format($ctor, 1, ',', '.').'%' : '').'.',
                'Catat jam siaran, urutan produk pin, dan kalimat demo host pada sesi ini untuk dijadikan standar jadwal LIVE berikutnya.',
            ],
            $views > 0 => [
                ($cmp ? "Jangkauan {$cmp}. " : 'Sesi menjangkau '.$this->num($views).' penonton. ')
                    .($orders > 0
                        ? 'Menghasilkan '.$this->num($orders).' pesanan ('.$this->num($units).' pcs).'
                        : 'Dorong interaksi komentar lebih awal agar sinyal ruang LIVE naik dan audiens mau cek keranjang.'),
                'Evaluasi 10 menit pembuka sesi ini, jaga konsistensi interaksi host dengan komentar, dan siapkan 1 produk pancingan utama di etalase nomor 1.',
            ],
            default => [
                'Data metrik sesi LIVE masih menunggu pembaruan penuh dari platform.',
                'Tunggu sinkron otomatis berikutnya atau cek detail lengkapnya di menu LIVE dan Konten.',
            ],
        };

        $lines[] = 'Analisis LIVE: '.$diagnosis;
        $lines[] = 'Saran Aksi: '.$action;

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
