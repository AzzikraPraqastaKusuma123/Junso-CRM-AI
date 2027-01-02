<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Enums\Permission;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\AffiliateSubmission;
use App\Models\Channel;
use App\Models\ContentPlannerItem;
use App\Models\CrmSetting;
use App\Models\DailyTask;
use App\Models\MasterSku;
use App\Models\QcComplaint;
use App\Models\SyncLog;
use App\Models\SystemAlert;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Pemantau alur kerja yang macet tanpa ada yang sadar: rencana konten terlewat, laporan NOT
 * yang belum disetujui, pendaftar affiliate yang menumpuk, HPP kosong, keluhan QC yang lama
 * terbuka, sinkron yang sukses tetapi tidak membawa data baru, dan alarm yang tidak punya
 * penerima di luar CRM. Setiap pengingat dikirim paling banyak sekali sehari lewat lonceng
 * dan notifikasi HP yang sudah ada. Tidak mengubah data kerja apa pun.
 */
class FlowWatchService
{
    private const TZ = 'Asia/Jakarta';

    private const SENT_KEY = 'flow_watch_sent';

    public const TASK_REVIEW_DAYS = 2;

    public const AFFILIATE_BACKLOG_DAYS = 3;

    public const QC_OPEN_DAYS = 7;

    public const ORDERS_STALE_DAYS = 14;

    public const PLANNER_LOOKBACK_DAYS = 30;

    /** @var array<string, string> */
    private array $sent = [];

    public function __construct(
        private readonly ActivityService $activity,
        private readonly SystemAlertService $alerts,
        private readonly CrmSettingsService $settings,
    ) {}

    /** @return array<string, int> jumlah pengingat per jenis */
    public function run(): array
    {
        $this->sent = $this->loadSent();
        $result = [];

        foreach ([
            'planner_overdue' => fn (): int => $this->plannerOverdue(),
            'tasks_review' => fn (): int => $this->tasksAwaitingReview(),
            'affiliate_backlog' => fn (): int => $this->affiliateBacklog(),
            'hpp_missing' => fn (): int => $this->hppMissing(),
            'qc_open' => fn (): int => $this->qcOpen(),
            'orders_stale' => fn (): int => $this->ordersStale(),
            'alert_recipients' => fn (): int => $this->alertRecipients(),
        ] as $name => $check) {
            try {
                $result[$name] = $check();
            } catch (Throwable $e) {
                report($e);
                $result[$name] = 0;
            }
        }

        CrmSetting::set(self::SENT_KEY, json_encode($this->sent));

        return $result;
    }

    /** Rencana konten yang tanggal tayangnya lewat tetapi belum tayang dan belum dijadwalkan posting. */
    public function plannerOverdue(): int
    {
        $today = $this->today();
        $rows = ContentPlannerItem::query()
            ->whereIn('status', ['SCHEDULED', 'BUTUH DIREVISI', 'SUDAH DIREVISI'])
            ->whereNotNull('post_date')
            ->where('post_date', '<', $today->toDateString())
            ->where('post_date', '>=', $today->subDays(self::PLANNER_LOOKBACK_DAYS)->toDateString())
            ->get(['id', 'created_by', 'post_date']);

        $sent = 0;
        foreach ($rows->groupBy(fn ($r) => (int) ($r->created_by ?? 0)) as $userId => $items) {
            $oldest = CarbonImmutable::parse($items->min('post_date'))->translatedFormat('j M');
            $message = "{$items->count()} rencana konten sudah lewat tanggal tayang, paling lama sejak {$oldest}, tetapi belum ditandai Sudah tayang atau dijadwalkan posting. Perbarui statusnya atau atur ulang tanggalnya.";
            $user = $userId > 0 ? User::query()->where('is_active', true)->find($userId) : null;
            // Rencana tanpa pembuat diingatkan ke Owner, karena halaman NOT hanya untuk Owner dan Karyawan.
            if ($this->once('planner:'.($user?->id ?? 'owner'))) {
                $this->activity->record(null, 'Rencana Konten', $message, $message, '/tasks?mode=content', $user, $user === null ? UserRole::Owner : null, 'flow.planner_overdue');
                $sent++;
            }
        }

        return $sent;
    }

    /** Laporan selesai NOT yang belum disetujui. Hanya Owner yang bisa menyetujui laporan NOT. */
    public function tasksAwaitingReview(): int
    {
        $query = DailyTask::query()
            ->where('status', TaskStatus::Submitted->value)
            ->where('submitted_at', '<', now()->subDays(self::TASK_REVIEW_DAYS));
        $count = (clone $query)->count();
        if ($count === 0 || ! $this->once('tasks_review')) {
            return 0;
        }
        $oldest = CarbonImmutable::parse((clone $query)->min('submitted_at'))->timezone(self::TZ)->translatedFormat('j M');
        $message = "{$count} laporan NOT sudah diserahkan karyawan lebih dari ".self::TASK_REVIEW_DAYS." hari, paling lama sejak {$oldest}, dan belum disetujui. Periksa lalu setujui atau minta revisi supaya karyawan tahu hasilnya.";
        $this->activity->record(null, 'Peringatan', $message, $message, '/tasks', null, UserRole::Owner, 'flow.tasks_review');

        return 1;
    }

    /** Pendaftar affiliate yang masih berstatus baru terlalu lama. */
    public function affiliateBacklog(): int
    {
        $query = AffiliateSubmission::query()
            ->where('status', 'baru')
            ->where('submitted_at', '<', now()->subDays(self::AFFILIATE_BACKLOG_DAYS));
        $count = (clone $query)->count();
        if ($count === 0 || ! $this->once('affiliate_backlog')) {
            return 0;
        }
        $oldest = CarbonImmutable::parse((clone $query)->min('submitted_at'))->timezone(self::TZ)->translatedFormat('j M');
        $message = "{$count} pendaftar affiliate masih berstatus baru lebih dari ".self::AFFILIATE_BACKLOG_DAYS." hari, paling lama sejak {$oldest}. Buka hasil penyaringan AI, lalu undang ke grup WhatsApp atau tolak supaya kreator tidak menunggu.";

        $handlers = User::query()->where('is_active', true)->get()
            ->filter(fn (User $u): bool => $u->userRole() === UserRole::Administrator || $u->hasPermission(Permission::AffiliateFormsEdit));
        foreach ($handlers as $user) {
            $this->activity->record(null, 'Affiliate', $message, $message, '/affiliates', $user, null, 'flow.affiliate_backlog');
        }

        return $handlers->isEmpty() ? 0 : 1;
    }

    /** SKU aktif tanpa HPP membuat laporan laba keliru. Hanya untuk Owner, seminggu sekali. */
    public function hppMissing(): int
    {
        $total = MasterSku::query()->where('is_active', true)->count();
        $missing = MasterSku::query()->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('cost_price')->orWhere('cost_price', '<=', 0))
            ->count();
        if ($missing === 0 || ! $this->once('hpp_missing', weekly: true)) {
            return 0;
        }
        $message = "{$missing} dari {$total} SKU aktif belum punya HPP, jadi laba, margin, dan nilai stok di Keuangan belum akurat. Isi HPP di Produk dan Stok.";
        $this->activity->record(null, 'Peringatan', $message, $message, '/inventory', null, UserRole::Owner, 'flow.hpp_missing');

        return 1;
    }

    /** Keluhan QC yang terbuka lebih dari seminggu. */
    public function qcOpen(): int
    {
        $rows = QcComplaint::query()
            ->where('status', 'terbuka')
            ->where('is_dummy', false)
            ->where('reported_on', '<', $this->today()->subDays(self::QC_OPEN_DAYS)->toDateString())
            ->get(['id', 'pic_user_id', 'reported_on']);

        $sent = 0;
        foreach ($rows->groupBy(fn ($r) => (int) ($r->pic_user_id ?? 0)) as $userId => $items) {
            $oldest = CarbonImmutable::parse($items->min('reported_on'))->translatedFormat('j M');
            $message = "{$items->count()} keluhan QC masih terbuka lebih dari ".self::QC_OPEN_DAYS." hari, paling lama sejak {$oldest}. Catat tindak lanjut lalu tutup keluhannya.";
            $user = $userId > 0 ? User::query()->where('is_active', true)->find($userId) : null;
            if ($this->once('qc:'.($user?->id ?? 'admin'))) {
                $this->activity->record(null, 'QC dan Komplain', $message, $message, '/agen/qc', $user, $user === null ? UserRole::Administrator : null, 'flow.qc_open');
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * Sinkron pesanan yang terus sukses tetapi berhari-hari tidak membawa pesanan baru.
     * Bisa berarti memang belum ada penjualan, atau ada izin API yang kurang.
     */
    public function ordersStale(): int
    {
        if (! Schema::hasTable('omnichannel_orders')) {
            return 0;
        }
        $flagged = 0;
        $channels = Channel::query()->where('is_active', true)
            ->whereIn('code', [ChannelCode::WebJunso->value, ChannelCode::TikTok->value, ChannelCode::Shopee->value])
            ->get();

        foreach ($channels as $channel) {
            $code = 'data.stale_orders.'.$channel->code->value;
            $syncing = SyncLog::query()
                ->where('channel_id', $channel->id)
                ->where('topic', 'orders.sync')
                ->where('status', 'success')
                ->where('created_at', '>=', now()->subDay())
                ->exists();
            $last = DB::table('omnichannel_orders')->where('channel_id', $channel->id)->max('ordered_at');

            if (! $syncing || $last === null || CarbonImmutable::parse($last)->greaterThan(now()->subDays(self::ORDERS_STALE_DAYS))) {
                $this->alerts->resolveByCode($code, $channel, 'Pesanan baru kembali masuk atau sinkron tidak berjalan.');

                continue;
            }

            $since = CarbonImmutable::parse($last)->timezone(self::TZ)->translatedFormat('j M Y');
            $days = (int) CarbonImmutable::parse($last)->diffInDays(now(), true);
            $this->alerts->report(
                code: $code,
                title: 'Tidak ada pesanan baru dari '.$channel->name.' selama '.$days.' hari',
                message: 'Sinkron pesanan '.$channel->name.' terus berhasil, tetapi pesanan terakhir yang masuk ke CRM tertanggal '.$since.'. Pastikan memang belum ada penjualan. Bila di toko ada pesanan baru, berarti izin API pesanan kurang atau toko yang tersambung bukan toko yang benar.',
                channel: $channel,
                severity: SystemAlert::SEVERITY_WARNING,
                actionHint: 'Bandingkan dengan daftar pesanan di dashboard toko, lalu cek izin pesanan di Setelan API.',
                actionUrl: '/channels',
                notifyExternal: false,
            );
            $flagged++;
        }

        return $flagged;
    }

    /** Alarm penting hanya terlihat di CRM bila email dan Telegram peringatan belum diisi. */
    public function alertRecipients(): int
    {
        $emailOn = (bool) $this->settings->get('alert_email_enabled') && trim((string) $this->settings->get('alert_email_recipients')) !== '';
        $telegramOn = trim((string) $this->settings->get('alert_telegram_bot_token')) !== '' && trim((string) $this->settings->get('alert_telegram_chat_id')) !== '';
        if ($emailOn || $telegramOn) {
            $this->alerts->resolveByCode('alerts.no_recipient', null, 'Penerima peringatan sudah diisi.');

            return 0;
        }

        $this->alerts->report(
            code: 'alerts.no_recipient',
            title: 'Peringatan penting belum punya penerima di luar CRM',
            message: 'Email dan Telegram peringatan belum diisi, jadi alarm seperti token kedaluwarsa, Cron Job berhenti, stok habis, dan posting gagal hanya terlihat bila ada yang membuka CRM.',
            severity: SystemAlert::SEVERITY_WARNING,
            actionHint: 'Buka Setelan API, tab Notifikasi, lalu isi email penerima atau bot Telegram.',
            actionUrl: '/settings?tab=notifikasi',
            notifyExternal: false,
        );

        return 1;
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TZ)->startOfDay();
    }

    /** true bila pengingat ini belum dikirim hari ini, atau minggu ini bila weekly. */
    private function once(string $key, bool $weekly = false): bool
    {
        $stamp = $weekly ? $this->today()->format('o-\WW') : $this->today()->toDateString();
        if (($this->sent[$key] ?? null) === $stamp) {
            return false;
        }
        $this->sent[$key] = $stamp;

        return true;
    }

    /** @return array<string, string> */
    private function loadSent(): array
    {
        $decoded = json_decode((string) CrmSetting::get(self::SENT_KEY, '[]'), true);

        return is_array($decoded) ? array_filter($decoded, 'is_string') : [];
    }
}
