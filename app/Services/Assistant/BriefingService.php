<?php

namespace App\Services\Assistant;

use App\Enums\RfmSegment;
use App\Enums\TaskStatus;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\AffiliateSubmission;
use App\Models\AffiliateTrackingLink;
use App\Models\AssistantBriefing;
use App\Models\Channel;
use App\Models\ContentPost;
use App\Models\CrmCustomer;
use App\Models\DailyTask;
use App\Models\LiveSession;
use App\Models\LoginAuditLog;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\SyncLog;
use App\Models\SystemAlert;
use App\Models\User;
use App\Services\CrmSettingsService;
use App\Services\ErpReportService;
use App\Services\LiveContentHealthService;
use App\Services\TokenMonitorService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Laporan, Analisis, & Strategi Otomatis Harian (1 laporan per peran per hari,
 * tersimpan permanen di `assistant_briefings` untuk arsip riwayat).
 *
 * - Dijalankan otomatis tiap pagi oleh `crm:assistant-briefing` (default 07:00 WIB)
 *   dan bisa diperbarui kapan saja lewat tombol "Perbarui Laporan Hari Ini".
 * - Semua angka dihitung 100% di PHP/SQL (hemat token ~400 input token per peran),
 *   lalu Gemini/OpenAI merangkai analisis & strategi bisnis tajam.
 * - RBAC ketat: Owner (+rupiah & strategi bisnis), Karyawan (operasional 0 rupiah),
 *   Administrator (kesehatan sistem, API, token, & keamanan).
 */
class BriefingService
{
    private const TZ = 'Asia/Jakarta';

    public function __construct(
        private readonly CrmSettingsService $settings,
        private readonly GeminiAssistant $ai,
        private readonly ?LiveContentHealthService $liveHealth = null,
        private readonly ?TokenMonitorService $tokens = null,
    ) {}

    public function briefingTime(): string
    {
        $t = (string) $this->settings->get('assistant_briefing_time');

        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t) ? $t : '07:00';
    }

    /** Tanggal update yang berlaku sekarang (sebelum jamnya: update kemarin). */
    public function currentDate(): Carbon
    {
        $now = now(self::TZ);
        [$h, $m] = array_map('intval', explode(':', $this->briefingTime()));
        $release = $now->copy()->setTime($h, $m);

        return ($now->lt($release) ? $now->copy()->subDay() : $now)->startOfDay();
    }

    public function forUser(User $user): ?AssistantBriefing
    {
        if (! Schema::hasTable('assistant_briefings')) {
            return null;
        }

        $role = $user->userRole();
        $date = $this->currentDate();

        return AssistantBriefing::query()
            ->where('role', $role->value)
            ->whereDate('briefing_date', $date->toDateString())
            ->first()
            ?? $this->generate($role, $date);
    }

    /**
     * Perbarui laporan harian hari ini dengan data terbaru dari database.
     */
    public function refreshForUser(User $user): ?AssistantBriefing
    {
        if (! Schema::hasTable('assistant_briefings')) {
            return null;
        }

        return $this->generate($user->userRole(), $this->currentDate(), true);
    }

    /**
     * Arsip laporan harian terakhir (maks 7 hari) untuk peran pengguna.
     *
     * @return list<array<string, mixed>>
     */
    public function historyForUser(User $user, int $limit = 7): array
    {
        if (! Schema::hasTable('assistant_briefings')) {
            return [];
        }

        return AssistantBriefing::query()
            ->where('role', $user->userRole()->value)
            ->orderByDesc('briefing_date')
            ->limit(max(1, min(30, $limit)))
            ->get()
            ->map(fn (AssistantBriefing $b): array => $this->present($b))
            ->values()
            ->all();
    }

    public function generate(UserRole $role, Carbon $date, bool $force = false): AssistantBriefing
    {
        $existing = AssistantBriefing::query()
            ->where('role', $role->value)
            ->whereDate('briefing_date', $date->toDateString())
            ->first();

        if ($existing !== null && ! $force) {
            return $existing;
        }

        $data = $role === UserRole::Administrator
            ? $this->adminBriefing($date)
            : $this->businessBriefing($date, $role === UserRole::Owner);

        $narrative = $this->ai->write($this->aiPrompt($role, $data['facts']), 'assistant.briefing', 1100);
        if ($narrative !== null && $role !== UserRole::Owner) {
            $narrative = (string) preg_replace('/Rp\s?-?[\d.,]+(\s?(jt|juta|rb|ribu|miliar|m)\b)?/iu', '(disembunyikan)', $narrative);
        }

        $payload = [
            'reply' => $narrative ?? $data['reply'],
            'blocks' => $data['blocks'],
            'suggestions' => $data['suggestions'],
            'engine' => $narrative !== null ? $this->ai->provider() : 'rules',
        ];

        if ($existing !== null) {
            $existing->update($payload);

            return $existing->refresh();
        }

        return AssistantBriefing::query()->create([
            'role' => $role->value,
            'briefing_date' => $date->toDateString(),
            ...$payload,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(AssistantBriefing $b): array
    {
        return [
            'id' => $b->role.'-'.$b->briefing_date->toDateString().'-'.$b->updated_at?->timestamp,
            'date' => $b->briefing_date->toDateString(),
            'date_label' => $b->briefing_date->locale('id')->translatedFormat('l, j F Y'),
            'reply' => $b->reply,
            'blocks' => $b->blocks ?? [],
            'suggestions' => $b->suggestions ?? [],
            'engine' => $b->engine,
            'updated_at' => $b->updated_at?->toIso8601String(),
        ];
    }

    // ---------------------------------------------------------------------
    // Business Briefing (Owner & Karyawan)
    // ---------------------------------------------------------------------

    /**
     * @return array{reply: string, blocks: list<array<string, mixed>>, suggestions: list<string>, facts: array<string, mixed>}
     */
    private function businessBriefing(Carbon $date, bool $owner): array
    {
        $yStart = $date->copy()->subDay();
        $yEnd = $date->copy();
        $y = $this->daySales($yStart, $yEnd);
        $prev = $this->daySales($yStart->copy()->subDay(), $yStart);
        $week7 = $this->daySales($date->copy()->subDays(7), $date);
        $prevWeek7 = $this->daySales($date->copy()->subDays(14), $date->copy()->subDays(7));
        $mtd = $this->daySales($date->copy()->startOfMonth(), $date->copy()->addDay());

        // Tren 7 hari (pcs per hari, WIB).
        $points = [];
        for ($i = 7; $i >= 1; $i--) {
            $s = $date->copy()->subDays($i);
            $points[] = ['label' => $s->locale('id')->translatedFormat('j M'), 'value' => $this->daySales($s, $s->copy()->addDay())['units']];
        }

        // Breakdown kanal 7 hari terakhir.
        $channel7 = $this->channelBreakdown($date->copy()->subDays(7), $date, $owner);

        $toShip = OmnichannelOrder::query()->whereIn('status_unified', [UnifiedOrderStatus::ReadyToShip->value, UnifiedOrderStatus::Processing->value])->count();
        $unpaid = OmnichannelOrder::query()->where('status_unified', UnifiedOrderStatus::Unpaid->value)->count();

        $lowAll = MasterSku::query()
            ->with('bundleItems.component')
            ->where('is_active', true)
            ->get()
            ->filter(fn (MasterSku $sku): bool => $sku->isLowStock())
            ->sortBy(fn (MasterSku $sku): int => $sku->effectiveStock())
            ->values();
        $low = $lowAll->take(5)->map(fn (MasterSku $sku) => (object) [
            'sku' => $sku->sku,
            'name' => $sku->product_name ?: $sku->name,
            'stock_on_hand' => $sku->effectiveStock(),
        ]);

        // Top produk 7 hari.
        $topSkus7 = $this->topSkus($date->copy()->subDays(7), $date, 3);

        $activeTasks = DailyTask::query()->whereIn('status', [TaskStatus::Pending->value, TaskStatus::InProgress->value, TaskStatus::Revision->value])->count();
        $toReview = DailyTask::query()->where('status', TaskStatus::Submitted->value)->count();

        // LIVE & Konten (termasuk video organik Display API & Shopee).
        $liveY = Schema::hasTable('live_sessions')
            ? LiveSession::query()->official()->where('started_at', '>=', $yStart->copy()->utc())->where('started_at', '<', $yEnd->copy()->utc())->get()
            : collect();
        $liveViewsY = (int) $liveY->sum(fn (LiveSession $s): int => (int) ($s->views_total > 0 ? $s->views_total : $s->viewers_total));
        $liveUnitsY = (int) $liveY->sum('units_sold');

        $live7 = Schema::hasTable('live_sessions')
            ? LiveSession::query()->official()->where('started_at', '>=', $date->copy()->subDays(7)->utc())->where('started_at', '<', $date->copy()->utc())->get()
            : collect();
        $liveViews7 = (int) $live7->sum(fn (LiveSession $s): int => (int) ($s->views_total > 0 ? $s->views_total : $s->viewers_total));

        $contentY = Schema::hasTable('content_posts')
            ? ContentPost::query()->official()->where('posted_at', '>=', $yStart->copy()->utc())->where('posted_at', '<', $yEnd->copy()->utc())->count()
            : 0;
        $organicTotal = Schema::hasTable('content_posts')
            ? ContentPost::query()->where('platform', 'tiktok')->where('from_tiktok_content', true)->count()
            : 0;
        $organicViews = Schema::hasTable('content_posts')
            ? (int) ContentPost::query()->where('platform', 'tiktok')->where('from_tiktok_content', true)->sum('views')
            : 0;

        // Affiliate & Pelanggan CRM.
        $affVerified = Schema::hasTable('affiliate_submissions')
            ? AffiliateSubmission::query()->where('tiktok_verify_status', 'verified')->count()
            : 0;
        $affClicks = Schema::hasTable('affiliate_tracking_links')
            ? (int) AffiliateTrackingLink::query()->sum('clicks_total')
            : 0;
        $atRiskCustomers = Schema::hasTable('crm_customers')
            ? CrmCustomer::query()->whereIn('rfm_segment', [RfmSegment::AtRisk->value, RfmSegment::Hibernating->value])->count()
            : 0;
        $skinClubActive = Schema::hasTable('crm_customers')
            ? CrmCustomer::query()->where('membership_status', 'active')->count()
            : 0;
        $openAlerts = Schema::hasTable('system_alerts') && $owner
            ? SystemAlert::query()->open()->count()
            : 0;

        $lastPaid = OmnichannelOrder::query()->whereIn('status_unified', ErpReportService::PAID_STATUSES)->max('ordered_at');
        $yLabel = $yStart->locale('id')->translatedFormat('l, j F');
        $weekGrowth = $prevWeek7['units'] > 0 ? (int) round(($week7['units'] - $prevWeek7['units']) / $prevWeek7['units'] * 100) : null;

        // Narasi & Strategi otomatis (dipakai saat mode lokal / fallback).
        $lines = [];
        if ($y['orders'] > 0) {
            $diff = $prev['units'] > 0 ? (int) round(($y['units'] - $prev['units']) / $prev['units'] * 100) : null;
            $lines[] = "📊 **Laporan Harian ({$yLabel}):** Terjual **{$y['units']} pcs** dari **{$y['orders']} pesanan lunas**"
                .($owner ? ', omzet **'.$this->rp($y['gross']).'** (net payout **'.$this->rp($y['net']).'**)' : '')
                .($diff !== null ? ' ('.($diff >= 0 ? 'naik' : 'turun').' '.abs($diff).'% vs hari sebelumnya).' : '.');
        } else {
            $lines[] = "📊 **Laporan Harian ({$yLabel}):** Belum ada pesanan lunas kemarin."
                .($lastPaid ? ' Pesanan lunas terakhir: **'.Carbon::parse($lastPaid)->timezone(self::TZ)->locale('id')->translatedFormat('j F Y').'**.' : '');
        }

        if ($week7['units'] > 0) {
            $lines[] = "📈 **Tren 7 Hari:** **{$week7['units']} pcs** ({$week7['orders']} order"
                .($owner ? ', omzet **'.$this->rp($week7['gross']).'**' : '').')'
                .($weekGrowth !== null ? ' — '.($weekGrowth >= 0 ? "naik **+{$weekGrowth}%**" : "turun **{$weekGrowth}%**").' dibanding 7 hari sebelumnya.' : '.')
                .($topSkus7 !== [] ? ' Produk teratas: **'.$topSkus7[0]['name']."** ({$topSkus7[0]['units']} pcs)." : '');
        }

        if ($live7->count() > 0 || $organicTotal > 0) {
            $lines[] = '🎬 **LIVE & Konten:** 7 hari terakhir ada **'.$live7->count().' sesi LIVE** (**'.number_format($liveViews7, 0, ',', '.').' views**)'
                .($organicTotal > 0 ? " dan **{$organicTotal} video organik TikTok** (total **".number_format($organicViews, 0, ',', '.').' views**).' : '.');
        }

        $strategies = [];
        if ($toShip > 0) {
            $strategies[] = ['text' => "Prioritas Operasional: Kemas & kirim {$toShip} pesanan siap kirim hari ini agar SLA toko tetap hijau.", 'tone' => 'warning'];
        }
        if ($low->isNotEmpty()) {
            $names = $low->take(3)->map(fn ($s) => "{$s->name} ({$s->stock_on_hand} pcs)")->implode(', ');
            $strategies[] = ['text' => "Strategi Stok: Segera restok / buat PO untuk {$names} sebelum stok habis lintas kanal.", 'tone' => 'danger'];
        }
        if ($owner && $atRiskCustomers > 0) {
            $strategies[] = ['text' => "Strategi Retensi CRM: Follow-up {$atRiskCustomers} pelanggan segmen At Risk/Hibernating dengan penawaran repeat order & poin Skin Club ({$skinClubActive} member aktif).", 'tone' => 'info'];
        }
        if ($liveY->isEmpty() && $contentY === 0) {
            $strategies[] = ['text' => 'Strategi Trafik & Konten: Kemarin belum ada sesi LIVE maupun konten baru — jadwalkan minimal 1 sesi LIVE di jam ramai & 1 video edukasi/review hari ini.', 'tone' => 'warning'];
        }
        if ($owner && $affVerified > 0) {
            $strategies[] = ['text' => "Strategi Affiliate: Dorong {$affVerified} kreator terverifikasi membuat konten bundling & bagikan tracking link ({$affClicks} klik tercatat).", 'tone' => 'positive'];
        }
        if ($owner && $toReview > 0) {
            $strategies[] = ['text' => "Delegasi Tim: Ada {$toReview} tugas NOT menunggu ACC/review Anda.", 'tone' => 'warning'];
        }
        if ($owner && $openAlerts > 0) {
            $strategies[] = ['text' => "Kesehatan Sistem: Terdapat {$openAlerts} alert gangguan API aktif — koordinasikan dengan Administrator.", 'tone' => 'danger'];
        }
        if ($activeTasks > 0 && ! $owner) {
            $strategies[] = ['text' => "Fokus Tugas: Selesaikan {$activeTasks} tugas NOT aktif hari ini.", 'tone' => null];
        }
        if ($unpaid > 0) {
            $strategies[] = ['text' => "Follow-up Bayar: Pantau {$unpaid} pesanan belum bayar agar tidak batal otomatis.", 'tone' => null];
        }

        $lines[] = $strategies === []
            ? '🎯 **Strategi Hari Ini:** Operasional aman — fokus tingkatkan frekuensi LIVE & konten review produk unggulan.'
            : '🎯 **Strategi & Fokus Prioritas Hari Ini** sudah disusun di daftar bawah.';

        $stats = [
            ['label' => 'Pcs terjual kemarin', 'value' => "{$y['units']} pcs"],
            ['label' => 'Pesanan lunas', 'value' => (string) $y['orders']],
            ['label' => 'Siap dikirim', 'value' => (string) $toShip, 'tone' => $toShip > 0 ? 'warning' : null],
            ['label' => 'Stok minimum', 'value' => $lowAll->count().' item', 'tone' => $lowAll->count() > 0 ? 'danger' : null],
        ];
        if ($owner) {
            array_splice($stats, 2, 0, [['label' => 'Omzet kemarin', 'value' => $this->rp($y['gross'])]]);
        }

        $blocks = [['type' => 'stats', 'items' => $stats]];
        if (array_sum(array_column($points, 'value')) > 0) {
            $blocks[] = ['type' => 'line', 'title' => 'Pcs terjual 7 hari terakhir', 'unit' => 'pcs', 'points' => $points];
        }
        if ($strategies !== []) {
            $blocks[] = ['type' => 'list', 'title' => 'Strategi & fokus hari ini', 'items' => array_slice($strategies, 0, 6)];
        }

        return [
            'reply' => implode("\n\n", $lines),
            'blocks' => $blocks,
            'suggestions' => $owner
                ? ['Analisis performa 7 hari & strategi', 'Evaluasi LIVE & 152 video organik', 'Stok kritis & saran restok', 'Performa kreator affiliate']
                : ['Pesanan siap kirim hari ini', 'Stok yang hampir habis', 'Performa LIVE 7 hari', 'Tugas NOT saya hari ini'],
            'facts' => [
                'tanggal_laporan' => $date->toDateString(),
                'kemarin' => ['tanggal' => $yStart->toDateString(), 'pesanan_lunas' => $y['orders'], 'pcs' => $y['units']] + ($owner ? ['omzet_rp' => $y['gross'], 'fee_rp' => $y['fee'], 'net_payout_rp' => $y['net']] : []),
                'hari_sebelumnya' => ['pesanan_lunas' => $prev['orders'], 'pcs' => $prev['units']],
                'tujuh_hari' => ['pesanan_lunas' => $week7['orders'], 'pcs' => $week7['units'], 'pertumbuhan_pcs_pct' => $weekGrowth] + ($owner ? ['omzet_rp' => $week7['gross'], 'net_payout_rp' => $week7['net']] : []),
                'bulan_berjalan' => ['pesanan_lunas' => $mtd['orders'], 'pcs' => $mtd['units']] + ($owner ? ['omzet_rp' => $mtd['gross']] : []),
                'per_kanal_7_hari' => $channel7,
                'top_produk_7_hari' => $topSkus7,
                'pesanan_siap_kirim' => $toShip,
                'pesanan_belum_bayar' => $unpaid,
                'stok_menipis' => $low->map(fn ($s) => ['sku' => $s->sku, 'produk' => $s->name, 'stok' => $s->stock_on_hand])->all(),
                'live_kemarin' => ['sesi' => $liveY->count(), 'views' => $liveViewsY, 'pcs' => $liveUnitsY],
                'live_7_hari' => ['sesi' => $live7->count(), 'views' => $liveViews7],
                'konten' => ['baru_kemarin' => $contentY, 'tiktok_organik_total' => $organicTotal, 'tiktok_organik_views' => $organicViews],
                'affiliate' => ['kreator_verified' => $affVerified, 'total_klik_link' => $affClicks],
                'pelanggan' => ['skin_club_aktif' => $skinClubActive, 'perlu_winback_at_risk' => $atRiskCustomers],
                'tugas_aktif' => $activeTasks,
                'tugas_menunggu_acc' => $owner ? $toReview : null,
                'alert_api_aktif' => $owner ? $openAlerts : null,
                'pesanan_lunas_terakhir' => $lastPaid ? Carbon::parse($lastPaid)->timezone(self::TZ)->toDateString() : null,
            ],
        ];
    }

    // ---------------------------------------------------------------------
    // Administrator Daily System & API Health Briefing
    // ---------------------------------------------------------------------

    /**
     * @return array{reply: string, blocks: list<array<string, mixed>>, suggestions: list<string>, facts: array<string, mixed>}
     */
    private function adminBriefing(Carbon $date): array
    {
        $since = $date->copy()->subDay()->utc();
        $until = $date->copy()->utc();

        $ok = SyncLog::query()->where('status', 'success')->whereBetween('created_at', [$since, $until])->count();
        $failed = SyncLog::query()->where('status', 'failed')->whereBetween('created_at', [$since, $until])->count();
        $badLogins = LoginAuditLog::query()->whereIn('event', ['captcha_failed', 'login_failed', 'locked_out'])->whereBetween('created_at', [$since, $until])->count();
        $channels = Channel::query()->get(['name', 'code', 'is_active', 'last_synced_at', 'token_expires_at']);
        $inactiveUsers = User::query()->where('is_active', false)->count();
        $openAlerts = Schema::hasTable('system_alerts') ? SystemAlert::query()->open()->get(['severity', 'title', 'code']) : collect();

        $liveConnections = $this->liveHealth ? $this->liveHealth->snapshot(true) : [];
        $aiBudget = $this->tokens ? $this->tokens->budgetStatus() : [];

        $todo = [];
        if ($openAlerts->isNotEmpty()) {
            $todo[] = ['text' => $openAlerts->count().' alert gangguan API aktif: '.$openAlerts->pluck('title')->take(2)->implode('; ').'.', 'tone' => 'danger'];
        }
        if ($failed > 0) {
            $todo[] = ['text' => "{$failed} sinkronisasi gagal kemarin. Periksa Log Sinkron.", 'tone' => 'danger'];
        }
        if ($badLogins > 0) {
            $todo[] = ['text' => "{$badLogins} percobaan login gagal kemarin. Periksa Audit Login.", 'tone' => 'warning'];
        }
        foreach ($channels as $c) {
            if (! $c->is_active) {
                $todo[] = ['text' => "Toko {$c->name} belum aktif.", 'tone' => null];
            } elseif ($c->token_expires_at !== null && $c->token_expires_at->lte(now()->addDays(2))) {
                $todo[] = ['text' => "Token {$c->name} segera kedaluwarsa (".$c->token_expires_at->timezone(self::TZ)->format('d M H:i').' WIB).', 'tone' => 'warning'];
            }
        }
        if (in_array($aiBudget['daily_status'] ?? 'ok', ['warning', 'exceeded'], true)) {
            $todo[] = ['text' => 'Pemakaian token AI harian mencapai '.($aiBudget['daily_pct'] ?? 0).'% dari kuota.', 'tone' => 'warning'];
        }

        return [
            'reply' => "🛡️ **Laporan Sistem Harian:** Kemarin tercatat **{$ok} sinkronisasi berhasil**, **{$failed} gagal**, **{$openAlerts->count()} alert aktif**, dan **{$badLogins} login gagal**."
                ."\n\n".($todo === [] ? 'Semua sambungan API & keamanan sistem berjalan normal.' : 'Prioritas pengecekan sistem hari ini:'),
            'blocks' => array_values(array_filter([
                ['type' => 'stats', 'items' => [
                    ['label' => 'Sinkron berhasil', 'value' => (string) $ok],
                    ['label' => 'Sinkron gagal', 'value' => (string) $failed, 'tone' => $failed > 0 ? 'danger' : null],
                    ['label' => 'Alert API aktif', 'value' => (string) $openAlerts->count(), 'tone' => $openAlerts->isNotEmpty() ? 'danger' : null],
                    ['label' => 'Login gagal', 'value' => (string) $badLogins, 'tone' => $badLogins > 0 ? 'warning' : null],
                ]],
                $todo !== [] ? ['type' => 'list', 'title' => 'Fokus sistem hari ini', 'items' => $todo] : null,
            ])),
            'suggestions' => ['Status koneksi semua API', 'Pemakaian token AI hari ini', 'Login gagal 24 jam', 'Jumlah akun tim'],
            'facts' => [
                'tanggal_laporan' => $date->toDateString(),
                'sinkron_berhasil' => $ok,
                'sinkron_gagal' => $failed,
                'alert_aktif' => $openAlerts->map(fn ($a) => ['severity' => $a->severity, 'title' => $a->title])->all(),
                'login_gagal' => $badLogins,
                'akun_nonaktif' => $inactiveUsers,
                'koneksi_api' => array_map(fn ($c) => ['nama' => $c['label'], 'status' => $c['status'], 'detail' => $c['detail']], $liveConnections),
                'anggaran_token_ai' => $aiBudget,
            ],
        ];
    }

    // ---------------------------------------------------------------------
    // Compact SQL Helpers
    // ---------------------------------------------------------------------

    /**
     * @return array{orders: int, units: int, gross: int, fee: int, net: int}
     */
    private function daySales(Carbon $startWib, Carbon $endWib): array
    {
        $orders = OmnichannelOrder::query()
            ->whereIn('status_unified', ErpReportService::PAID_STATUSES)
            ->where('is_sample', false)
            ->where('ordered_at', '>=', $startWib->copy()->utc())
            ->where('ordered_at', '<', $endWib->copy()->utc());

        $ids = (clone $orders)->pluck('id');

        return [
            'orders' => $ids->count(),
            'units' => $ids->isEmpty() ? 0 : (int) DB::table('omnichannel_order_items')->whereIn('omnichannel_order_id', $ids)->sum('qty'),
            'gross' => (int) (clone $orders)->sum('gross_amount'),
            'fee' => (int) (clone $orders)->sum('platform_fee'),
            'net' => (int) (clone $orders)->sum('net_payout'),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function channelBreakdown(Carbon $startWib, Carbon $endWib, bool $owner): array
    {
        return DB::table('omnichannel_orders')
            ->join('channels', 'channels.id', '=', 'omnichannel_orders.channel_id')
            ->whereIn('omnichannel_orders.status_unified', ErpReportService::PAID_STATUSES)
            ->where('omnichannel_orders.is_sample', false)
            ->where('omnichannel_orders.ordered_at', '>=', $startWib->copy()->utc())
            ->where('omnichannel_orders.ordered_at', '<', $endWib->copy()->utc())
            ->groupBy('channels.name')
            ->selectRaw('channels.name as kanal, COUNT(*) as order_count, COALESCE(SUM(omnichannel_orders.gross_amount),0) as omzet, COALESCE(SUM(omnichannel_orders.net_payout),0) as net')
            ->get()
            ->map(fn ($r): array => array_filter([
                'kanal' => (string) $r->kanal,
                'order' => (int) $r->order_count,
                'omzet_rp' => $owner ? (int) $r->omzet : null,
                'net_rp' => $owner ? (int) $r->net : null,
            ], fn ($v) => $v !== null))->all();
    }

    /**
     * @return list<array{sku: string, name: string, units: int}>
     */
    private function topSkus(Carbon $startWib, Carbon $endWib, int $limit = 3): array
    {
        return DB::table('omnichannel_order_items')
            ->join('omnichannel_orders', 'omnichannel_orders.id', '=', 'omnichannel_order_items.omnichannel_order_id')
            ->whereIn('omnichannel_orders.status_unified', ErpReportService::PAID_STATUSES)
            ->where('omnichannel_orders.is_sample', false)
            ->where('omnichannel_orders.ordered_at', '>=', $startWib->copy()->utc())
            ->where('omnichannel_orders.ordered_at', '<', $endWib->copy()->utc())
            ->groupBy('omnichannel_order_items.sku', 'omnichannel_order_items.product_name')
            ->selectRaw('omnichannel_order_items.sku, omnichannel_order_items.product_name, SUM(omnichannel_order_items.qty) as units')
            ->orderByDesc('units')
            ->limit($limit)
            ->get()
            ->map(fn ($r): array => [
                'sku' => (string) $r->sku,
                'name' => (string) $r->product_name,
                'units' => (int) $r->units,
            ])->all();
    }

    /**
     * Prompt laporan & strategi harian kelas eksekutif (padat, hemat token, 100% berbasis fakta JSON).
     *
     * @param  array<string, mixed>  $facts
     */
    private function aiPrompt(UserRole $role, array $facts): string
    {
        $name = (string) $this->settings->get('assistant_name') ?: 'Asisten Junso';

        $instruction = match ($role) {
            UserRole::Owner => 'Pembaca adalah OWNER Junso Skincare. Tulis Laporan & Strategi Harian Eksekutif (3 paragraf pendek / max 7 kalimat, bahasa Indonesia tajam & profesional): '
                .'(1) Evaluasi penjualan kemarin, tren 7 hari & kanal terkuat beserta omzet/net payout; '
                .'(2) Sorotan stok kritis, performa LIVE/konten organik/affiliate, dan retensi pelanggan; '
                .'(3) 2–3 rekomendasi strategi paling berdampak untuk dieksekusi hari ini.',
            UserRole::Karyawan => 'Pembaca adalah KARYAWAN operasional. DILARANG menyebut rupiah, omzet, laba, harga, atau biaya! '
                .'Tulis Brief Operasional Harian (3–5 kalimat, bahasa Indonesia jelas & menyemangati): '
                .'ringkas jumlah pcs terjual kemarin, antrean siap kirim, stok kritis yang perlu dicek, aktivitas LIVE/konten, dan fokus kerja tim hari ini.',
            UserRole::Administrator => 'Pembaca adalah ADMINISTRATOR IT sistem. Bahas HANYA kesehatan sinkronisasi, status koneksi API (junso.id, TikTok, Shopee), alert gangguan aktif, keamanan login, dan kuota token AI (3–5 kalimat). Wajib menyebut kata "sinkronisasi".',
        };

        return "Kamu adalah {$name}, analis bisnis & sistem internal Junso Indonesia. {$instruction} "
            .'Gunakan **tebal** pada angka penting. JANGAN mengarang angka di luar JSON. Bila penjualan kemarin 0, sebutkan jujur apa adanya. Jangan ulangi daftar poin panjang karena daftar fokus tampil terpisah di bawah.'
            ."\n\nDATA RIIL HARIAN:\n".json_encode($facts, JSON_UNESCAPED_UNICODE);
    }

    private function rp(int $v): string
    {
        return 'Rp '.number_format($v, 0, ',', '.');
    }
}
