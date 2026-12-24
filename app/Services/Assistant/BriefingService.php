<?php

namespace App\Services\Assistant;

use App\Enums\ChannelCode;
use App\Enums\RfmSegment;
use App\Enums\TaskStatus;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\AffiliateSubmission;
use App\Models\AffiliateTrackingLink;
use App\Models\AssistantBriefing;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\ContentPost;
use App\Models\CrmCustomer;
use App\Models\DailyTask;
use App\Models\LiveSession;
use App\Models\LoginAuditLog;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\SyncLog;
use App\Models\SystemAlert;
use App\Models\TikTokAffiliateOrder;
use App\Models\User;
use App\Services\ActivityService;
use App\Services\CrmSettingsService;
use App\Services\DatabaseBackupService;
use App\Services\ErpReportService;
use App\Services\LiveContentHealthService;
use App\Services\TokenMonitorService;
use App\Support\CleanText;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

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

        $existing = AssistantBriefing::query()
            ->where('role', $role->value)
            ->whereDate('briefing_date', $date->toDateString())
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $created = $this->generate($role, $date);

        // Jika sudah masuk/lewat jam rilis hari ini (mis. 07:00 WIB), pastikan notifikasi
        // harian terkirim sekali meski cron scheduler lokal tidak berjalan tepat waktu.
        if ($date->isSameDay(now(self::TZ))) {
            $this->notifyRole($created, 'morning');
        }

        return $created;
    }

    /**
     * Kirim notifikasi lonceng & toast untuk seluruh user dengan peran tertentu
     * ketika jadwal laporan harian (default 07:00 WIB) tiba. Idempoten per peran+tanggal+slot.
     */
    public function notifyRole(AssistantBriefing $briefing, string $slot = 'morning'): bool
    {
        if (! Schema::hasTable('activity_events')) {
            return false;
        }

        $role = UserRole::tryFrom((string) $briefing->role);
        if ($role === null) {
            return false;
        }

        $actionKey = "assistant.briefing.{$slot}.".$briefing->briefing_date->toDateString();
        $alreadySent = ActivityEvent::query()
            ->where('action', $actionKey)
            ->where('target_role', $role->value)
            ->exists();

        if ($alreadySent) {
            return false;
        }

        $timeLabel = $slot === 'evening' ? '17:00 WIB' : $this->briefingTime().' WIB';
        $message = match ($role) {
            UserRole::Owner => "Laporan dan Strategi Bisnis ({$timeLabel}) sudah siap — lihat penjelasan data, analisis, proyeksi ke depan dan strategi prioritas.",
            UserRole::Karyawan => "Briefing dan Strategi Marketing ({$timeLabel}) sudah siap — cek analisis LIVE, konten, affiliate dan rencana campaign hari ini.",
            UserRole::Administrator => "Laporan Kesehatan Sistem dan API ({$timeLabel}) sudah siap — cek status sinkronisasi, token OAuth/AI dan keamanan.",
        };

        $event = app(ActivityService::class)->record(
            actor: null,
            module: 'Asisten AI',
            message: $message,
            publicMessage: $message,
            link: '#open-assistant-briefing',
            targetUser: null,
            targetRole: $role,
            action: $actionKey,
        );

        return $event !== null;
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

        $prompt = $this->aiPrompt($role, $data['facts']);
        $narrative = $this->ai->write($prompt, 'assistant.briefing', 1600);
        // Keluaran model kadang memuat huruf rusak (aksara asing di tengah kata): tulis ulang sekali.
        if ($narrative !== null && CleanText::hasForeignGlyphs($narrative)) {
            $narrative = $this->ai->write($prompt, 'assistant.briefing', 1600) ?? $narrative;
        }
        if ($narrative !== null && $role !== UserRole::Owner) {
            $narrative = (string) preg_replace('/Rp\s?-?[\d.,]+(\s?(jt|juta|rb|ribu|miliar|m)\b)?/iu', 'nilai rupiah tidak ditampilkan', $narrative);
        }

        $payload = [
            'reply' => CleanText::polish((string) ($narrative ?? $data['reply'])),
            'blocks' => self::polishBlocks($data['blocks']),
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
        $schedule = $this->briefingTime();
        [$h, $m] = array_map('intval', explode(':', $schedule));
        $releasedAt = $b->briefing_date->copy()->timezone(self::TZ)->setTime($h, $m)->toIso8601String();

        return [
            'id' => $b->role.'-'.$b->briefing_date->toDateString().'-'.$b->updated_at?->timestamp,
            'role' => $b->role,
            'date' => $b->briefing_date->toDateString(),
            'date_label' => $b->briefing_date->locale('id')->translatedFormat('l, j F Y'),
            'schedule_time' => $schedule,
            'released_at' => $releasedAt,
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
            ? LiveSession::query()->official()->where('started_at', '>=', $yStart->copy()->utc())->where('started_at', '<', $yEnd->copy()->utc())->orderByDesc('started_at')->get()
            : collect();
        $liveViewsY = (int) $liveY->sum(fn (LiveSession $s): int => (int) ($s->views_total > 0 ? $s->views_total : $s->viewers_total));
        $liveLikesY = (int) $liveY->sum('likes_count');
        $liveCommentsY = (int) $liveY->sum('comments_count');
        $liveOrdersY = (int) $liveY->sum('orders_count');
        $liveUnitsY = (int) $liveY->sum('units_sold');
        $liveGmvY = $owner ? (int) $liveY->sum('gmv') : 0;
        $liveMinutesY = (int) $liveY->sum(fn (LiveSession $s): int => $s->durationMinutes());

        $liveToday = Schema::hasTable('live_sessions')
            ? LiveSession::query()->official()->where('started_at', '>=', $date->copy()->utc())->where('started_at', '<', $date->copy()->addDay()->utc())->orderByDesc('started_at')->get()
            : collect();
        $liveViewsToday = (int) $liveToday->sum(fn (LiveSession $s): int => (int) ($s->views_total > 0 ? $s->views_total : $s->viewers_total));
        $liveLikesToday = (int) $liveToday->sum('likes_count');
        $liveMinutesToday = (int) $liveToday->sum(fn (LiveSession $s): int => $s->durationMinutes());

        $live7 = Schema::hasTable('live_sessions')
            ? LiveSession::query()->official()->where('started_at', '>=', $date->copy()->subDays(7)->utc())->where('started_at', '<', $date->copy()->addDay()->utc())->orderByDesc('started_at')->get()
            : collect();
        $liveViews7 = (int) $live7->sum(fn (LiveSession $s): int => (int) ($s->views_total > 0 ? $s->views_total : $s->viewers_total));
        $liveLikes7 = (int) $live7->sum('likes_count');
        $liveOrders7 = (int) $live7->sum('orders_count');
        $liveUnits7 = (int) $live7->sum('units_sold');

        // Grafik harian views LIVE 7 hari terakhir (ikut hari ini jika sudah ada LIVE, atau 7 hari hingga kemarin saat jam 07:00 WIB).
        $liveEndOffset = $liveToday->isNotEmpty() ? 0 : 1;
        $liveChartPoints = [];
        for ($i = 6 + $liveEndOffset; $i >= $liveEndOffset; $i--) {
            $dStart = $date->copy()->subDays($i)->startOfDay();
            $dEnd = $dStart->copy()->addDay();
            $daySessions = $live7->filter(function (LiveSession $s) use ($dStart, $dEnd): bool {
                if (! $s->started_at) {
                    return false;
                }
                $st = $s->started_at->copy()->timezone(self::TZ);

                return $st->gte($dStart) && $st->lt($dEnd);
            });
            $dayViews = (int) $daySessions->sum(fn (LiveSession $s): int => (int) ($s->views_total > 0 ? $s->views_total : $s->viewers_total));
            $liveChartPoints[] = [
                'label' => $dStart->locale('id')->translatedFormat('j M'),
                'value' => $dayViews,
            ];
        }

        // Daftar sesi LIVE terbaru untuk tabel laporan LIVE harian (prioritas kemarin & 7 hari, fallback 5 sesi terakhir).
        $recentLives = $live7->isNotEmpty()
            ? $live7->take(6)
            : (Schema::hasTable('live_sessions')
                ? LiveSession::query()->official()->orderByDesc('started_at')->limit(5)->get()
                : collect());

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

        // Data intelijen marketing & proyeksi ke depan (jam LIVE terbaik, produk lambat, video ramai minim order).
        $bestLiveHours = $this->bestLiveHours($date);
        $slowMovers = $this->slowMoverSkus($date, 14, 4);
        $ctaOpportunities = $this->highViewLowOrderVideos(3);
        $projected7dUnits = $week7['units'];
        $projected7dGross = $owner ? $week7['gross'] : 0;
        $bestHourText = $bestLiveHours !== [] ? $bestLiveHours[0]['slot'] : 'jam prime-time (data jam LIVE belum cukup)';

        // Narasi terstruktur 4 bagian (Penjelasan, Analisis, Proyeksi Ke Depannya, Strategi) untuk mode lokal/fallback.
        $lines = [];
        if ($owner) {
            $lines[] = '## Penjelasan dan Ringkasan Harian';
            if ($y['orders'] > 0) {
                $diff = $prev['units'] > 0 ? (int) round(($y['units'] - $prev['units']) / $prev['units'] * 100) : null;
                $lines[] = "📊 **Kemarin ({$yLabel}):** Terjual **{$y['units']} pcs** dari **{$y['orders']} pesanan lunas**, omzet **".$this->rp($y['gross']).'** (net payout **'.$this->rp($y['net']).'**)'
                    .($diff !== null ? ' — '.($diff >= 0 ? 'naik' : 'turun').' **'.abs($diff).'%** dibanding hari sebelumnya.' : '.');
            } else {
                $lines[] = "📊 **Kemarin ({$yLabel}):** Belum ada pesanan lunas kemarin."
                    .($lastPaid ? ' Pesanan lunas terakhir tercatat pada **'.Carbon::parse($lastPaid)->timezone(self::TZ)->locale('id')->translatedFormat('j F Y').'**.' : '');
            }

            $lines[] = '## Analisis Performa dan Titik Kritis';
            $analysisPts = [];
            if ($week7['units'] > 0) {
                $analysisPts[] = "**Tren 7 Hari:** **{$week7['units']} pcs** ({$week7['orders']} order, omzet **".$this->rp($week7['gross']).'**)'
                    .($weekGrowth !== null ? ' — '.($weekGrowth >= 0 ? "tumbuh **+{$weekGrowth}%**" : "terkoreksi **{$weekGrowth}%**").' vs 7 hari sebelumnya' : '')
                    .($topSkus7 !== [] ? '. Kontributor utama: **'.$topSkus7[0]['name']."** ({$topSkus7[0]['units']} pcs)." : '.');
            }
            if ($liveY->isNotEmpty()) {
                $analysisPts[] = "**LIVE Kemarin:** **{$liveY->count()} sesi** (".$this->formatDuration($liveMinutesY).'), **'.number_format($liveViewsY, 0, ',', '.').' views**, **'.$liveOrdersY.' order**'
                    .($liveGmvY > 0 ? ' (GMV **'.$this->rp($liveGmvY).'**).' : '.');
            } elseif ($live7->isNotEmpty() || $organicTotal > 0) {
                $analysisPts[] = '**LIVE dan Konten:** 7 hari terakhir ada **'.$live7->count().' sesi LIVE** (**'.number_format($liveViews7, 0, ',', '.').' views**)'
                    .($organicTotal > 0 ? " dan **{$organicTotal} video organik TikTok** (**".number_format($organicViews, 0, ',', '.').' views**).' : '.');
            }
            if ($lowAll->isNotEmpty()) {
                $analysisPts[] = '**Risiko Stok:** **'.$lowAll->count().' SKU** berada di bawah batas minimum (terkritis: **'.$low->first()->name.'** sisa **'.$low->first()->stock_on_hand.' pcs**).';
            }
            if ($analysisPts !== []) {
                $lines[] = implode("\n", array_map(fn (string $p): string => '- '.$p, $analysisPts));
            }

            $lines[] = '## Proyeksi dan Arah Ke Depannya';
            $forecastPts = [
                $projected7dUnits > 0
                    ? "Dengan laju saat ini, proyeksi 7 hari ke depan berada di kisaran **{$projected7dUnits} pcs** (estimasi omzet **".$this->rp($projected7dGross).'**); optimasi bundling dan jam LIVE **'.$bestHourText.'** berpeluang mendorong kenaikan konversi.'
                    : "Fokus 7 hari ke depan adalah mengaktifkan kembali trafik organik dan LIVE di jam potensial **{$bestHourText}** agar pipeline penjualan kembali bergerak.",
                $atRiskCustomers > 0
                    ? "Ada **{$atRiskCustomers} pelanggan At Risk/Hibernating** dan **{$skinClubActive} member Skin Club aktif** yang bisa dikonversi menjadi repeat order bulan ini."
                    : "Basis **{$skinClubActive} member Skin Club aktif** siap digarap untuk program bundling rutin bulanan.",
            ];
            $lines[] = implode("\n", array_map(fn (string $p): string => '- '.$p, $forecastPts));

            $lines[] = '## Strategi Eksekutif Prioritas';
            $lines[] = '🎯 **Rencana Aksi dan Strategi Hari Ini** disusun terurut berdasarkan dampak terbesar pada daftar di samping/bawah.';
        } else {
            // KARYAWAN — FOKUS UTAMA MARKETING (0 RUPIAH!)
            $lines[] = '## Penjelasan Performa Marketing dan Konten';
            if ($liveY->isNotEmpty()) {
                $lines[] = "🎬 **Performa LIVE Kemarin ({$yLabel}):** **{$liveY->count()} sesi** (durasi **".$this->formatDuration($liveMinutesY).'**) mencatat **'
                    .number_format($liveViewsY, 0, ',', '.').' views**, **'.number_format($liveLikesY, 0, ',', '.').' likes**, **'
                    .number_format($liveCommentsY, 0, ',', '.')." komentar**, dan **{$liveOrdersY} order ({$liveUnitsY} pcs)**.";
            } elseif ($liveToday->isNotEmpty()) {
                $lines[] = "🎬 **Performa LIVE Hari Ini:** Sudah tercatat **{$liveToday->count()} sesi LIVE** (durasi **"
                    .$this->formatDuration($liveMinutesToday).'**, **'.number_format($liveViewsToday, 0, ',', '.').' views**, **'
                    .number_format($liveLikesToday, 0, ',', '.').' likes**) · total 7 hari **'.$live7->count().' sesi** (**'.number_format($liveViews7, 0, ',', '.').' views**).';
            } else {
                $lines[] = "🎬 **Trafik LIVE dan Video:** 7 hari terakhir tercatat **{$live7->count()} sesi LIVE** (**"
                    .number_format($liveViews7, 0, ',', '.')." views**, **{$liveOrders7} order**) dan **{$organicTotal} video organik TikTok** (**"
                    .number_format($organicViews, 0, ',', '.').' total views**).';
            }
            $lines[] = "📊 **Dampak Penjualan dan Operasional:** Kemarin terjual **{$y['units']} pcs** ({$y['orders']} order lunas) · tren 7 hari **{$week7['units']} pcs**"
                .($weekGrowth !== null ? ' ('.($weekGrowth >= 0 ? "+{$weekGrowth}%" : "{$weekGrowth}%").' vs minggu lalu)' : '')
                ." · antrean siap kirim **{$toShip} paket**.";

            $lines[] = '## Analisis Marketing Mendalam';
            $mPts = [];
            $mPts[] = "**Jam Prime-Time LIVE:** Pola performa terbaik berada di slot **{$bestHourText}** — cocok untuk sesi hero product dan flash bundling.";
            if ($topSkus7 !== []) {
                $mPts[] = '**Produk Paling Diminati (7 hari):** **'.$topSkus7[0]['name']."** ({$topSkus7[0]['units']} pcs) — jadikan hook utama di 3 detik pertama video dan pin keranjang #1.";
            }
            if ($slowMovers !== []) {
                $slowNames = implode(', ', array_map(fn (array $s): string => $s['name'], array_slice($slowMovers, 0, 2)));
                $mPts[] = "**Produk Butuh Dorongan Konten:** **{$slowNames}** belum bergerak 14 hari terakhir padahal stok tersedia — buat konten edukasi *problem-solution* dan perbandingan manfaat.";
            }
            if ($ctaOpportunities !== []) {
                $mPts[] = '**Celah Konversi Video:** Video **"'.$ctaOpportunities[0]['title'].'"** ramai (**'.number_format($ctaOpportunities[0]['views'], 0, ',', '.').' views**) namun belum pecah order — perkuat CTA ke keranjang kuning dan komentar tersemat.';
            }
            $lines[] = implode("\n", array_map(fn (string $p): string => '- '.$p, $mPts));

            $lines[] = '## Rencana dan Arah Marketing Ke Depannya';
            $planPts = [
                "**Agenda 7 Hari Ke Depan:** Targetkan jadwal LIVE rutin di **{$bestHourText}** dengan fokus demo pemakaian nyata skincare pria Junso + paket bundling agar rasio konversi meningkat.",
                $affVerified > 0
                    ? "**Aktivasi Affiliate:** Dorong **{$affVerified} kreator terverifikasi** (saat ini **".number_format($affClicks, 0, ',', '.').' klik link**) dengan brief hook produk unggulan dan tautan tracking aktif.'
                    : '**Ekspansi Konten dan Affiliate:** Perbanyak video review jujur, *before-after* pemakaian, dan rekrut kreator baru lewat form affiliate resmi.',
            ];
            $lines[] = implode("\n", array_map(fn (string $p): string => '- '.$p, $planPts));

            $lines[] = '## Strategi Eksekusi Marketing dan Operasional Hari Ini';
            $lines[] = '🎯 **Checklist Strategi Marketing dan Fokus Tim Hari Ini** sudah disusun siap praktik di bawah.';
        }

        $strategies = [];
        if (! $owner) {
            // Prioritaskan strategi marketing di urutan teratas untuk Karyawan (0 Rupiah)
            if ($liveY->isEmpty() && $contentY === 0) {
                $strategies[] = ['text' => "Strategi Konten dan LIVE: Jadwalkan minimal 1 sesi LIVE di jam prime-time ({$bestHourText}) + 1 video pendek edukasi/review skincare pria dengan hook kuat di 3 detik awal.", 'tone' => 'warning'];
            } else {
                $strategies[] = ['text' => "Optimasi Jam LIVE: Pertahankan jadwal LIVE di slot {$bestHourText}, pin produk terlaris di keranjang #1, dan arahkan penonton ke paket bundling.", 'tone' => 'positive'];
            }
            if ($ctaOpportunities !== []) {
                $strategies[] = ['text' => 'Optimasi CTA Video: Tindak lanjuti video ramai "'.$ctaOpportunities[0]['title'].'" ('.number_format($ctaOpportunities[0]['views'], 0, ',', '.').' views) dengan reply komentar video + pin keranjang produk terkait.', 'tone' => 'info'];
            }
            if ($slowMovers !== []) {
                $strategies[] = ['text' => 'Dorong Produk Lambat: Angkat '.$slowMovers[0]['name'].' (stok '.$slowMovers[0]['stock'].' pcs) menjadi tema konten problem-solution dan bundling minggu ini.', 'tone' => 'info'];
            }
            if ($affVerified > 0) {
                $strategies[] = ['text' => "Follow-Up Kreator Affiliate: Kirim brief ide konten mingguan dan tracking link ke {$affVerified} kreator terverifikasi ({$affClicks} klik tercatat).", 'tone' => 'positive'];
            }
            if ($atRiskCustomers > 0) {
                $strategies[] = ['text' => "Campaign Repeat Order WA: Sapa {$atRiskCustomers} pelanggan lama (segmen At Risk/Hibernating) dengan tips pemakaian dan pengingat restok produk harian.", 'tone' => 'info'];
            }
            if ($toShip > 0) {
                $strategies[] = ['text' => "Dukungan Operasional: Kemas dan kirim {$toShip} paket siap kirim hari ini agar rating toko dan pengiriman tetap maksimal.", 'tone' => 'warning'];
            }
            if ($low->isNotEmpty()) {
                $names = $low->take(2)->map(fn ($s) => "{$s->name} ({$s->stock_on_hand} pcs)")->implode(', ');
                $strategies[] = ['text' => "Cek Stok Promo: Koordinasikan stok menipis ({$names}) sebelum dijadikan hero campaign/LIVE.", 'tone' => 'danger'];
            }
            if ($activeTasks > 0) {
                $strategies[] = ['text' => "Fokus Tugas NOT: Selesaikan {$activeTasks} tugas aktif dan kirim bukti kerja di kolom NOT.", 'tone' => null];
            }
        } else {
            if ($toShip > 0) {
                $strategies[] = ['text' => "Prioritas Operasional: Kemas dan kirim {$toShip} pesanan siap kirim hari ini agar SLA toko tetap hijau.", 'tone' => 'warning'];
            }
            if ($low->isNotEmpty()) {
                $names = $low->take(3)->map(fn ($s) => "{$s->name} ({$s->stock_on_hand} pcs)")->implode(', ');
                $strategies[] = ['text' => "Strategi Stok dan PO: Segera restok / buat PO untuk {$names} sebelum stok habis lintas kanal.", 'tone' => 'danger'];
            }
            if ($atRiskCustomers > 0) {
                $strategies[] = ['text' => "Strategi Retensi CRM: Follow-up {$atRiskCustomers} pelanggan segmen At Risk/Hibernating dengan penawaran repeat order dan poin Skin Club ({$skinClubActive} member aktif).", 'tone' => 'info'];
            }
            if ($liveY->isEmpty() && $contentY === 0) {
                $strategies[] = ['text' => "Strategi Trafik dan LIVE: Jadwalkan minimal 1 sesi LIVE di jam ramai ({$bestHourText}) dan dorong konten review produk unggulan hari ini.", 'tone' => 'warning'];
            }
            if ($affVerified > 0) {
                $strategies[] = ['text' => "Strategi Skala Affiliate: Dorong {$affVerified} kreator terverifikasi membuat konten bundling dan bagikan tracking link ({$affClicks} klik tercatat).", 'tone' => 'positive'];
            }
            if ($toReview > 0) {
                $strategies[] = ['text' => "Delegasi Tim: Ada {$toReview} tugas NOT menunggu ACC/review Anda.", 'tone' => 'warning'];
            }
            if ($openAlerts > 0) {
                $strategies[] = ['text' => "Kesehatan Sistem: Terdapat {$openAlerts} alert gangguan API aktif — koordinasikan dengan Administrator.", 'tone' => 'danger'];
            }
            if ($unpaid > 0) {
                $strategies[] = ['text' => "Follow-up Bayar: Pantau {$unpaid} pesanan belum bayar agar tidak batal otomatis.", 'tone' => null];
            }
        }

        // Total keseluruhan lintas platform (semua waktu, 100% data real database).
        $platformTotals = $this->allPlatformTotals($owner);
        $grandOrders = array_sum(array_column($platformTotals, 'paid_orders'));
        $grandAllOrders = array_sum(array_column($platformTotals, 'all_orders'));
        $grandUnits = array_sum(array_column($platformTotals, 'units'));
        $grandGross = array_sum(array_column($platformTotals, 'gross'));
        $totalVideosAll = Schema::hasTable('content_posts') ? ContentPost::query()->count() : 0;
        $totalVideoViewsAll = Schema::hasTable('content_posts') ? (int) ContentPost::query()->sum('views') : 0;
        $totalLiveAll = Schema::hasTable('live_sessions') ? LiveSession::query()->count() : 0;
        $totalLiveViewsAll = Schema::hasTable('live_sessions')
            ? (int) LiveSession::query()->get(['views_total', 'viewers_total'])->sum(fn (LiveSession $s): int => (int) ($s->views_total > 0 ? $s->views_total : $s->viewers_total))
            : 0;
        $affTotalCreators = Schema::hasTable('affiliate_submissions') ? AffiliateSubmission::query()->count() : 0;
        $affOrdersTotal = Schema::hasTable('tiktok_affiliate_orders') ? TikTokAffiliateOrder::query()->count() : 0;
        $totalCustomers = Schema::hasTable('crm_customers') ? CrmCustomer::query()->count() : 0;

        // Grafik tren: 7 hari terakhir jika ada penjualan, atau 6 bulan terakhir agar grafik selalu informatif.
        $hasWeekSales = array_sum(array_column($points, 'value')) > 0;
        $trendBlock = $hasWeekSales
            ? [
                'type' => 'line',
                'title' => 'Tren penjualan 7 hari terakhir',
                'unit' => 'pcs',
                'points' => $points,
            ]
            : $this->monthlyTrendBlock($date, $owner);

        // Grafik batang perbandingan total tiap platform (Website junso.id, TikTok Shop, Shopee, Offline).
        $platformColors = [
            ChannelCode::WebJunso->value => '#09103a',
            ChannelCode::TikTok->value => '#111827',
            ChannelCode::Shopee->value => '#ee4d2d',
            ChannelCode::OfflineEvent->value => '#64748b',
        ];
        $platformBarItems = array_map(
            fn (array $p): array => [
                'label' => $p['name'],
                'value' => $owner ? $p['gross'] : $p['units'],
                'color' => $platformColors[$p['code']] ?? '#1e2a63',
            ],
            $platformTotals,
        );
        $platformBarBlock = [
            'type' => 'bar',
            'title' => $owner
                ? 'Total omzet per platform (semua waktu)'
                : 'Total unit terjual per platform (semua waktu)',
            'unit' => $owner ? 'rp' : 'pcs',
            'items' => $platformBarItems,
        ];

        // Tabel ringkasan total data setiap platform (Marketplace + Web + Konten/LIVE + Affiliate).
        $platformTableRows = [];
        foreach ($platformTotals as $p) {
            if ($owner) {
                $platformTableRows[] = [
                    $p['name'],
                    number_format($p['all_orders'], 0, ',', '.').' ('.$p['paid_orders'].' lunas)',
                    number_format($p['units'], 0, ',', '.').' pcs',
                    $this->rp($p['gross']),
                    $p['listings'].' produk'.($p['code'] === ChannelCode::WebJunso->value ? " · {$totalCustomers} pelanggan" : ''),
                ];
            } else {
                $platformTableRows[] = [
                    $p['name'],
                    number_format($p['all_orders'], 0, ',', '.').' ('.$p['paid_orders'].' lunas)',
                    number_format($p['units'], 0, ',', '.').' pcs',
                    $p['ready_to_ship'].' paket',
                    $p['listings'].' produk'.($p['code'] === ChannelCode::WebJunso->value ? " · {$totalCustomers} pelanggan" : ''),
                ];
            }
        }
        $platformTableRows[] = $owner
            ? [
                'Konten & LIVE (TikTok, IG, FB, Meta)',
                number_format($totalLiveAll, 0, ',', '.').' sesi LIVE',
                number_format($totalVideosAll, 0, ',', '.').' konten',
                '—',
                number_format($totalVideoViewsAll + $totalLiveViewsAll, 0, ',', '.').' total views',
            ]
            : [
                'Konten & LIVE (TikTok, IG, FB, Meta)',
                number_format($totalLiveAll, 0, ',', '.').' sesi LIVE',
                number_format($totalVideosAll, 0, ',', '.').' konten',
                '—',
                number_format($totalVideoViewsAll + $totalLiveViewsAll, 0, ',', '.').' total views',
            ];
        $platformTableRows[] = [
            'Affiliate dan CRM',
            number_format($affTotalCreators, 0, ',', '.').' kreator ('.$affVerified.' verified)',
            number_format($affOrdersTotal, 0, ',', '.').' order aff',
            $owner ? '—' : number_format($skinClubActive, 0, ',', '.').' VIP',
            number_format($affClicks, 0, ',', '.').' klik link · '.$totalCustomers.' pelanggan',
        ];

        $platformTableBlock = [
            'type' => 'table',
            'title' => 'Total data setiap platform',
            'columns' => $owner
                ? ['Platform', 'Total Order / Sesi', 'Unit / Konten', 'Total Omzet', 'Katalog dan Aktivitas']
                : ['Platform', 'Total Order / Sesi', 'Unit / Konten', 'Siap Kirim / VIP', 'Katalog dan Aktivitas'],
            'rows' => $platformTableRows,
        ];

        // Blok khusus Laporan Data LIVE (Grafik 7 hari + Tabel rincian sesi LIVE kemarin & terbaru).
        $liveTrendBlock = [
            'type' => 'line',
            'title' => 'Tren views LIVE 7 hari terakhir',
            'unit' => 'views',
            'points' => $liveChartPoints,
        ];

        $liveTableRows = $recentLives->map(function (LiveSession $s) use ($owner): array {
            $when = $s->started_at
                ? $s->started_at->copy()->timezone(self::TZ)->locale('id')->translatedFormat('j M H:i')
                : '—';
            $host = trim((string) ($s->host_name ?: 'Host'));
            $plat = strtolower((string) $s->platform) === 'shopee' ? 'Shopee' : 'TikTok';
            $views = (int) ($s->views_total > 0 ? $s->views_total : $s->viewers_total);
            $peak = (int) $s->peak_viewers;
            $viewsCol = number_format($views, 0, ',', '.').($peak > 0 ? " (peak {$peak})" : '');
            $engageCol = number_format((int) $s->likes_count, 0, ',', '.').' like · '.number_format((int) $s->comments_count, 0, ',', '.').' komen';
            $salesCol = $owner
                ? "{$s->orders_count} ord · ".$this->rp((int) $s->gmv)
                : "{$s->orders_count} ord · {$s->units_sold} pcs";

            return [
                "{$when} · {$host}",
                $plat,
                $this->formatDuration($s->durationMinutes()),
                $viewsCol,
                $engageCol,
                $salesCol,
            ];
        })->values()->all();

        $liveTableBlock = [
            'type' => 'table',
            'title' => $liveY->isNotEmpty()
                ? "Laporan sesi LIVE ({$yLabel} & 7 hari terakhir)"
                : 'Laporan sesi LIVE terbaru (otomatis rekap tiap '.$this->briefingTime().' WIB)',
            'columns' => $owner
                ? ['Waktu dan Host', 'Platform', 'Durasi', 'Views / Peak', 'Likes / Komen', 'Order / GMV']
                : ['Waktu dan Host', 'Platform', 'Durasi', 'Views / Peak', 'Likes / Komen', 'Order / Unit'],
            'rows' => $liveTableRows !== []
                ? $liveTableRows
                : [['Belum ada sesi LIVE tercatat', '—', '—', '0', '—', $owner ? '0 ord · Rp 0' : '0 ord · 0 pcs']],
        ];

        // Blok khusus Analisis Konten lintas semua platform (TikTok, Instagram, Facebook, Threads, Shopee).
        $content30Posts = Schema::hasTable('content_posts')
            ? ContentPost::query()->official()->where('posted_at', '>=', $date->copy()->subDays(29)->utc())->get()
            : collect();
        $platLabelMap = [
            'tiktok' => 'TikTok',
            'instagram' => 'Instagram (Meta)',
            'facebook' => 'Facebook (Meta)',
            'threads' => 'Threads (Meta)',
            'shopee' => 'Shopee Video',
        ];
        $contentByPlatformFacts = [];
        $contentTableRows = [];
        foreach ($platLabelMap as $platKey => $platName) {
            $group = $content30Posts->filter(fn (ContentPost $p): bool => strtolower((string) $p->platform) === $platKey);
            if ($group->isEmpty()) {
                continue;
            }
            $viewsSum = (int) $group->sum('views');
            $likesSum = (int) $group->sum('likes');
            $commentsSum = (int) $group->sum('comments');
            $sharesSum = (int) $group->sum('shares');
            $er = $viewsSum > 0 ? round(($likesSum + $commentsSum + $sharesSum) / $viewsSum * 100, 1) : 0.0;
            $topItem = $group->sortByDesc('views')->first();
            $contentByPlatformFacts[$platKey] = [
                'platform' => $platName,
                'konten_30h' => $group->count(),
                'views' => $viewsSum,
                'likes' => $likesSum,
                'komentar' => $commentsSum,
                'share' => $sharesSum,
                'er_pct' => $er,
                'order' => (int) $group->sum('orders_count'),
            ];
            $contentTableRows[] = [
                $platName,
                number_format($group->count(), 0, ',', '.').' konten',
                number_format($viewsSum, 0, ',', '.').' view',
                number_format($likesSum, 0, ',', '.').' like · '.number_format($commentsSum, 0, ',', '.').' komen (ER '.number_format($er, 1, ',', '.').'%)',
                $topItem ? Str::limit((string) $topItem->title, 36) : '—',
            ];
        }
        $contentTableBlock = [
            'type' => 'table',
            'title' => 'Analisis konten semua platform 30 hari (TikTok, IG, FB, Threads, Shopee)',
            'columns' => ['Platform', 'Jumlah Konten', 'Total Views', 'Interaksi dan ER', 'Konten Teratas'],
            'rows' => $contentTableRows !== []
                ? $contentTableRows
                : [['Semua Platform', '0 konten', '0 view', '—', 'Belum ada konten 30 hari terakhir']],
        ];

        $liveKpiHint = $liveY->isNotEmpty()
            ? "Kemarin: {$liveY->count()} sesi · ".number_format($liveViewsY, 0, ',', '.').' view'
            : ($liveToday->isNotEmpty()
                ? "Hari ini: {$liveToday->count()} sesi · ".number_format($liveViewsToday, 0, ',', '.').' view'
                : 'Kemarin: 0 sesi · '.number_format($liveLikes7, 0, ',', '.').' like');

        $stats = $owner
            ? [
                ['label' => 'Total omzet semua kanal', 'value' => $this->rp($grandGross), 'hint' => "{$grandOrders} lunas · {$grandUnits} pcs", 'tone' => 'info'],
                ['label' => 'Omzet kemarin', 'value' => $this->rp($y['gross']), 'hint' => "{$y['units']} pcs · {$y['orders']} order"],
                ['label' => 'Data LIVE (7 hari)', 'value' => $live7->count().' sesi · '.number_format($liveViews7, 0, ',', '.').' view', 'hint' => $liveKpiHint, 'tone' => $liveViews7 > 0 ? 'info' : null],
                ['label' => 'Siap dikirim', 'value' => "{$toShip} paket", 'hint' => "{$unpaid} belum dibayar", 'tone' => $toShip > 0 ? 'warning' : 'positive'],
                ['label' => 'Stok minimum', 'value' => $lowAll->count().' item', 'hint' => 'Perlu cek restok', 'tone' => $lowAll->count() > 0 ? 'danger' : 'positive'],
            ]
            : [
                ['label' => 'Total unit semua kanal', 'value' => number_format($grandUnits, 0, ',', '.').' pcs', 'hint' => "{$grandAllOrders} total order ({$grandOrders} lunas)", 'tone' => 'info'],
                ['label' => 'Terjual kemarin', 'value' => "{$y['units']} pcs", 'hint' => "{$y['orders']} pesanan lunas"],
                ['label' => 'Data LIVE (7 hari)', 'value' => $live7->count().' sesi · '.number_format($liveViews7, 0, ',', '.').' view', 'hint' => $liveKpiHint, 'tone' => $liveViews7 > 0 ? 'info' : null],
                ['label' => 'Siap dikirim', 'value' => "{$toShip} paket", 'hint' => "{$activeTasks} tugas NOT aktif", 'tone' => $toShip > 0 ? 'warning' : 'positive'],
                ['label' => 'Stok minimum', 'value' => $lowAll->count().' item', 'hint' => "{$totalVideosAll} video · {$totalLiveAll} LIVE", 'tone' => $lowAll->count() > 0 ? 'danger' : 'positive'],
            ];

        $blocks = [
            ['type' => 'stats', 'items' => $stats],
            $platformBarBlock,
            $trendBlock,
            $liveTrendBlock,
            $liveTableBlock,
            $contentTableBlock,
            $platformTableBlock,
        ];
        if ($strategies !== []) {
            $blocks[] = [
                'type' => 'list',
                'title' => $owner ? 'Strategi eksekutif dan fokus hari ini' : 'Strategi marketing dan fokus hari ini',
                'items' => array_slice($strategies, 0, 6),
            ];
        }

        return [
            'reply' => implode("\n\n", $lines),
            'blocks' => $blocks,
            'suggestions' => $owner
                ? ['Analisis performa 7 hari, proyeksi dan strategi ke depan', 'Bandingkan semua platform, margin dan konten', 'Proyeksi stok kritis dan saran restok', 'Evaluasi kreator affiliate dan strategi skala']
                : ['Strategi marketing, konten dan LIVE minggu ini', 'Ide hook dan angle konten untuk produk lambat', 'Analisis jam LIVE terbaik dan optimasi konversi', 'Performa kreator affiliate dan klik tracking link'],
            'facts' => [
                'tanggal_laporan' => $date->toDateString(),
                'jadwal_rutin' => $this->briefingTime().' WIB setiap hari',
                'catatan_periode' => 'akumulasi_sepanjang_waktu_per_platform = total sejak toko berdiri, BUKAN penjualan kemarin/hari ini. Penjualan kemarin hanya dari kunci "kemarin", mingguan dari "tujuh_hari".',
                'akumulasi_sepanjang_waktu_per_platform' => $platformTotals,
                'kemarin' => ['tanggal' => $yStart->toDateString(), 'pesanan_lunas' => $y['orders'], 'pcs' => $y['units']] + ($owner ? ['omzet_rp' => $y['gross'], 'fee_rp' => $y['fee'], 'net_payout_rp' => $y['net']] : []),
                'hari_sebelumnya' => ['pesanan_lunas' => $prev['orders'], 'pcs' => $prev['units']],
                'tujuh_hari' => ['pesanan_lunas' => $week7['orders'], 'pcs' => $week7['units'], 'pertumbuhan_pcs_pct' => $weekGrowth] + ($owner ? ['omzet_rp' => $week7['gross'], 'net_payout_rp' => $week7['net']] : []),
                'proyeksi_7_hari_ke_depan' => ['estimasi_pcs' => $projected7dUnits] + ($owner ? ['estimasi_omzet_rp' => $projected7dGross] : []),
                'bulan_berjalan' => ['pesanan_lunas' => $mtd['orders'], 'pcs' => $mtd['units']] + ($owner ? ['omzet_rp' => $mtd['gross']] : []),
                'per_kanal_7_hari' => $channel7,
                'top_produk_7_hari' => $topSkus7,
                'produk_lambat_14_hari' => $slowMovers,
                'jam_live_terbaik_30_hari' => $bestLiveHours,
                'video_ramai_belum_pecah_order' => $ctaOpportunities,
                'pesanan_siap_kirim' => $toShip,
                'pesanan_belum_bayar' => $unpaid,
                'stok_menipis' => $low->map(fn ($s) => ['sku' => $s->sku, 'produk' => $s->name, 'stok' => $s->stock_on_hand])->all(),
                'live_kemarin' => ['sesi' => $liveY->count(), 'durasi_menit' => $liveMinutesY, 'views' => $liveViewsY, 'likes' => $liveLikesY, 'komentar' => $liveCommentsY, 'order' => $liveOrdersY, 'pcs' => $liveUnitsY] + ($owner ? ['gmv_rp' => $liveGmvY] : []),
                'live_hari_ini' => ['sesi' => $liveToday->count(), 'durasi_menit' => $liveMinutesToday, 'views' => $liveViewsToday, 'likes' => $liveLikesToday],
                'live_7_hari' => ['sesi' => $live7->count(), 'views' => $liveViews7, 'likes' => $liveLikes7, 'order' => $liveOrders7, 'pcs' => $liveUnits7],
                'konten' => [
                    'baru_kemarin' => $contentY,
                    'total_video' => $totalVideosAll,
                    'tiktok_organik_total' => $organicTotal,
                    'tiktok_organik_views' => $organicViews,
                    'per_platform_30_hari' => array_values($contentByPlatformFacts),
                ],
                'affiliate' => ['total_kreator' => $affTotalCreators, 'kreator_verified' => $affVerified, 'total_klik_link' => $affClicks],
                'pelanggan' => ['total' => $totalCustomers, 'skin_club_aktif' => $skinClubActive, 'perlu_winback_at_risk' => $atRiskCustomers],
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
        $channels = Channel::query()->get(['id', 'name', 'code', 'is_active', 'last_synced_at', 'token_expires_at']);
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

        // Grafik & tabel kesehatan per platform untuk Administrator
        $syncPoints = [];
        for ($i = 6; $i >= 0; $i--) {
            $dStart = $date->copy()->subDays($i)->startOfDay()->utc();
            $dEnd = $date->copy()->subDays($i)->endOfDay()->utc();
            $cnt = SyncLog::query()->where('status', 'success')->whereBetween('created_at', [$dStart, $dEnd])->count();
            $syncPoints[] = [
                'label' => $date->copy()->subDays($i)->locale('id')->translatedFormat('j M'),
                'value' => $cnt,
            ];
        }

        $platformTotals = $this->allPlatformTotals(false);
        $adminPlatformBar = [
            'type' => 'bar',
            'title' => 'Total sinkronisasi berhasil per kanal (7 hari)',
            'unit' => 'sync',
            'items' => $channels->map(function (Channel $c) use ($date): array {
                $cnt = SyncLog::query()
                    ->where('channel_id', $c->id)
                    ->where('status', 'success')
                    ->where('created_at', '>=', $date->copy()->subDays(7)->utc())
                    ->count();

                return ['label' => $c->name, 'value' => $cnt];
            })->all(),
        ];

        $adminPlatformTable = [
            'type' => 'table',
            'title' => 'Total data dan status API setiap platform',
            'columns' => ['Platform', 'Status', 'Listing', 'Total Order', 'Sync Terakhir'],
            'rows' => array_map(function (array $p) use ($channels): array {
                $ch = $channels->first(fn (Channel $c) => $c->code->value === $p['code']);
                $syncAt = $ch?->last_synced_at
                    ? $ch->last_synced_at->timezone(self::TZ)->format('d M H:i').' WIB'
                    : 'Belum sinkron';

                return [
                    $p['name'],
                    ($ch && $ch->is_active) ? 'Aktif' : 'Nonaktif',
                    number_format($p['listings'], 0, ',', '.').' produk',
                    number_format($p['all_orders'], 0, ',', '.').' order',
                    $syncAt,
                ];
            }, $platformTotals),
        ];

        return [
            'reply' => "## Penjelasan Status Sistem\n🛡️ Kemarin tercatat **{$ok} sinkronisasi berhasil**, **{$failed} gagal**, **{$openAlerts->count()} alert API aktif**, dan **{$badLogins} percobaan login gagal**.\n\n"
                ."## Analisis dan Antisipasi Ke Depannya\n"
                .($todo === []
                    ? '- Seluruh sambungan API, token OAuth, kuota AI, dan keamanan akses terpantau stabil. Tetap pantau jadwal pembaruan token otomatis tiap 30 menit.'
                    : '- Terdapat **'.count($todo).' temuan teknis** yang perlu ditindaklanjuti lebih awal agar sinkronisasi stok, order, dan data LIVE tidak terputus ke depannya.'),
            'blocks' => array_values(array_filter([
                ['type' => 'stats', 'items' => [
                    ['label' => 'Sinkron berhasil (24j)', 'value' => (string) $ok, 'hint' => 'Lancar otomatis', 'tone' => 'positive'],
                    ['label' => 'Sinkron gagal', 'value' => (string) $failed, 'hint' => $failed > 0 ? 'Perlu cek log' : 'Nol error', 'tone' => $failed > 0 ? 'danger' : 'positive'],
                    ['label' => 'Alert API aktif', 'value' => (string) $openAlerts->count(), 'hint' => $openAlerts->isNotEmpty() ? 'Butuh tindakan' : 'Semua aman', 'tone' => $openAlerts->isNotEmpty() ? 'danger' : 'positive'],
                    ['label' => 'Login gagal', 'value' => (string) $badLogins, 'hint' => 'Audit 24 jam', 'tone' => $badLogins > 0 ? 'warning' : null],
                ]],
                $adminPlatformBar,
                ['type' => 'line', 'title' => 'Tren sinkronisasi berhasil 7 hari', 'unit' => 'sync', 'points' => $syncPoints],
                $adminPlatformTable,
                $todo !== [] ? ['type' => 'list', 'title' => 'Strategi pencegahan dan fokus sistem', 'items' => $todo] : null,
            ])),
            'suggestions' => ['Status koneksi dan antisipasi gangguan API', 'Analisis pemakaian token AI dan proyeksi kuota', 'Audit keamanan dan login gagal 24 jam', 'Jumlah akun tim'],
            'facts' => [
                'tanggal_laporan' => $date->toDateString(),
                'sinkron_berhasil' => $ok,
                'sinkron_gagal' => $failed,
                'alert_aktif' => $openAlerts->map(fn ($a) => ['severity' => $a->severity, 'title' => $a->title])->all(),
                'login_gagal' => $badLogins,
                'akun_nonaktif' => $inactiveUsers,
                'koneksi_api' => array_map(fn ($c) => ['nama' => $c['label'], 'status' => $c['status'], 'detail' => $c['detail']], $liveConnections),
                'anggaran_token_ai' => $aiBudget,
                ...$this->systemFacts($channels),
            ],
        ];
    }

    /**
     * Data tambahan khusus dasbor sistem Administrator: backup, scheduler, job, token kanal, disk, akun.
     *
     * @param  Collection<int, Channel>  $channels
     * @return array<string, mixed>
     */
    /** Waktu ramah baca dalam WIB, misalnya "9 Des 2026 09.33 WIB". */
    private function wibTime(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            $at = $value instanceof \DateTimeInterface
                ? Carbon::instance($value)
                : Carbon::parse((string) $value, 'UTC');
        } catch (\Throwable) {
            return null;
        }

        return $at->timezone(self::TZ)->locale('id')->translatedFormat('j M Y H.i').' WIB';
    }

    /**
     * Nilai teks fakta dibersihkan dari tanda kurung dan garis miring sebelum
     * dikirim ke AI, supaya nama seperti "Event / Acara (Offline)" tidak
     * disalin mentah ke narasi.
     */
    private static function plainFacts(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::plainFacts(...), $value);
        }
        if (! is_string($value)) {
            return $value;
        }
        $value = preg_replace('/\s*\(([^()]*)\)/u', ' $1', $value) ?? $value;
        $value = str_replace([' / ', ' & '], [' atau ', ' dan '], $value);

        return trim(preg_replace('/\s{2,}/u', ' ', $value) ?? $value);
    }

    private function systemFacts($channels): array
    {
        $backups = app(DatabaseBackupService::class)->listBackups();
        $lastBackup = $backups[0] ?? null;
        $freeBytes = @disk_free_space(base_path());

        return [
            'backup_terakhir' => $lastBackup === null ? 'BELUM ADA BACKUP' : [
                'waktu' => $this->wibTime($lastBackup['created_at']),
                'ukuran' => $lastBackup['size_bytes'] >= 1048576
                    ? round($lastBackup['size_bytes'] / 1048576, 1).' MB'
                    : max(1, (int) round($lastBackup['size_bytes'] / 1024)).' KB',
                'jumlah_file_backup' => count($backups),
            ],
            'scheduler_terakhir_jalan' => $this->wibTime(SyncLog::query()->max('created_at')),
            'job_antrian_gagal' => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0,
            'kanal' => $channels->map(fn ($c): array => [
                'nama' => $c->name,
                'aktif' => (bool) $c->is_active,
                'sinkron_terakhir' => $this->wibTime($c->last_synced_at),
                'token_berakhir' => $this->wibTime($c->token_expires_at),
            ])->values()->all(),
            'ruang_disk_bebas_gb' => $freeBytes !== false ? round($freeBytes / 1073741824, 1) : null,
            'akun_belum_pernah_ganti_sandi' => Schema::hasColumn('users', 'password_changed_at') ? User::query()->whereNull('password_changed_at')->count() : null,
            'jumlah_akun' => User::query()->count(),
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
            UserRole::Owner => "Pembaca adalah OWNER (Eksekutif) brand skincare pria Junso Indonesia. Susun Laporan, Analisis, Proyeksi dan Strategi Harian yang lengkap, tajam, dan mudah dipindai menggunakan TEPAT 4 heading markdown ini:\n"
                ."## Penjelasan dan Ringkasan Harian\n(Jelaskan kinerja kemarin dan 7 hari terakhir dengan omzet/net payout/unit serta perbandingan antar kanal)\n"
                ."## Analisis Performa dan Titik Kritis\n(Bedah penyebab kenaikan/penurunan, produk terlaris vs lambat, efektivitas LIVE/konten/affiliate, serta risiko stok kritis)\n"
                ."## Proyeksi dan Arah Ke Depannya\n(Berikan proyeksi 7–30 hari ke depan: tren penjualan, potensi repeat order Skin Club/At Risk, peluang pertumbuhan terbesar dan risiko yang perlu diantisipasi)\n"
                ."## Strategi Eksekutif Prioritas\n(Tulis 3 keputusan/langkah strategis konkret untuk hari ini dan minggu ini yang siap dieksekusi atau didelegasikan via NOT).",
            UserRole::Karyawan => "Pembaca adalah KARYAWAN dengan FOKUS UTAMA MARKETING (Konten Video, LIVE Streaming, Affiliate dan Konversi Produk) + dukungan operasional. DILARANG KERAS menyebut rupiah, omzet, laba, harga, HPP, GMV, komisi, atau biaya!\n"
                ."Susun Briefing dan Strategi Marketing Harian yang aplikatif dan memotivasi menggunakan TEPAT 4 heading markdown ini:\n"
                ."## Penjelasan Performa Marketing dan Konten\n(Jelaskan data LIVE, views/likes video organik dan TikTok Shop, unit terjual dalam pcs, klik affiliate, serta antrean paket siap kirim)\n"
                ."## Analisis LIVE, Video dan Konversi Produk\n(Soroti jam LIVE terbaik, produk yang sedang diminati vs produk lambat 14 hari yang butuh dorongan konten, dan video ramai views yang belum pecah order)\n"
                ."## Rencana dan Arah Marketing Ke Depannya\n(Susun arah tema campaign 7 hari ke depan: jadwal LIVE prime-time, produk hero/bundling yang wajib diangkat, aktivasi kreator affiliate, dan antisipasi stok produk promo)\n"
                ."## Strategi Eksekusi Marketing Hari Ini\n(Tulis 3 langkah marketing konkret hari ini: ide hook/angle konten spesifik produk Junso, teknik optimasi LIVE dan keranjang kuning, serta follow-up repeat-order pelanggan tanpa menyebut uang).",
            UserRole::Administrator => "Pembaca adalah ADMINISTRATOR IT. Ini laporan DASBOR SISTEM: bahas HANYA sinkronisasi, koneksi API tiap kanal dan masa berlaku tokennya, alert gangguan, keamanan login dan akun, backup database, scheduler, job gagal, ruang disk, serta kuota token AI. DILARANG membahas penjualan, pesanan, omzet, LIVE, konten, atau affiliate. Wajib menyebut kata \"sinkronisasi\". Susun dengan TEPAT 4 heading markdown ini:\n"
                ."## Status Sistem Hari Ini\n(Ringkas sinkronisasi berhasil dan gagal, koneksi API, scheduler, backup terakhir)\n"
                ."## Keamanan dan Akun\n(Login gagal, akun nonaktif, akun yang belum pernah ganti sandi)\n"
                ."## Risiko dan Antisipasi\n(Token yang segera berakhir, backup yang terlambat, ruang disk, kuota AI)\n"
                ."## Tindakan Admin Hari Ini\n(3 langkah konkret, berurutan dari yang paling penting)",
        };

        $core = $role === UserRole::Administrator
            ? ''
            : JunsoMarketingBrain::platformCore('daily_briefing', $role === UserRole::Owner)."\n\n";

        return $core."Kamu adalah {$name}, analis bisnis, marketing dan sistem senior Junso Indonesia.\n{$instruction}\n\n"
            .'Aturan wajib: Bahasa Indonesia natural, ringkas, jelas, dan dewasa seperti Head of Marketing manusia — kesimpulan duluan, hindari jargon kosong atau motivasi generik. Gunakan **tebal** hanya pada angka kunci, tanggal penting, dan nama kanal atau produk, paling banyak dua kali per poin; jangan menebalkan kata umum seperti sinkronisasi, token, backup, atau job. Gunakan poin "- " yang rapi dan kalimat yang langsung ke inti tanpa basa-basi. Jangan memakai huruf miring, jangan memakai simbol & (tulis "dan"), jangan menulis penjelasan di dalam tanda kurung (masukkan ke kalimat biasa), dan jangan membuka dengan sapaan waktu (pagi/siang/malam) karena laporan bisa diperbarui kapan saja. Bedakan tegas periode data (kemarin, 7 hari, bulan berjalan, akumulasi sepanjang waktu) dan sebutkan periodenya setiap kali menulis angka; akumulasi sepanjang waktu TIDAK BOLEH disebut sebagai penjualan kemarin/hari ini. JANGAN mengarang angka di luar JSON.'
            .($role === UserRole::Administrator
                ? ' Bila semua normal, katakan singkat bahwa sistem sehat lalu fokus pada pencegahan.'
                : ' Bila penjualan/LIVE kemarin 0, sampaikan jujur dan langsung arahkan ke analisis dan strategi ke depan.')
            ."\n\nDATA RIIL HARIAN:\n".json_encode(self::plainFacts($facts), JSON_UNESCAPED_UNICODE);
    }

    /**
     * Jam tayang LIVE terbaik dalam 30 hari terakhir (WIB, berdasarkan rata-rata views & order).
     *
     * @return list<array{slot: string, sessions: int, avg_views: int, orders: int}>
     */
    private function bestLiveHours(Carbon $date): array
    {
        if (! Schema::hasTable('live_sessions')) {
            return [];
        }

        $sessions = LiveSession::query()
            ->official()
            ->where('started_at', '>=', $date->copy()->subDays(30)->utc())
            ->get(['started_at', 'views_total', 'viewers_total', 'orders_count']);

        if ($sessions->isEmpty()) {
            return [];
        }

        $buckets = [];
        foreach ($sessions as $s) {
            if (! $s->started_at) {
                continue;
            }
            $h = (int) $s->started_at->copy()->timezone(self::TZ)->format('G');
            $slotStart = intdiv($h, 2) * 2;
            $label = sprintf('%02d:00–%02d:00 WIB', $slotStart, ($slotStart + 2) % 24);
            $buckets[$label] ??= ['slot' => $label, 'sessions' => 0, 'views' => 0, 'orders' => 0];
            $buckets[$label]['sessions']++;
            $buckets[$label]['views'] += (int) ($s->views_total > 0 ? $s->views_total : $s->viewers_total);
            $buckets[$label]['orders'] += (int) $s->orders_count;
        }

        // Urutkan dari order terbanyak, lalu rata-rata views per sesi (bukan total, agar slot yang sering dipakai tidak otomatis menang).
        usort($buckets, fn (array $a, array $b): int => ($b['orders'] <=> $a['orders']) ?: ($b['views'] / max(1, $b['sessions']) <=> $a['views'] / max(1, $a['sessions'])));

        return array_map(fn (array $b): array => [
            'slot' => $b['slot'],
            'sessions' => $b['sessions'],
            'avg_views' => (int) round($b['views'] / max(1, $b['sessions'])),
            'orders' => $b['orders'],
        ], array_slice($buckets, 0, 3));
    }

    /**
     * Produk jual (non-bundle) yang stoknya tersedia tetapi 0 terjual dalam N hari terakhir.
     *
     * @return list<array{sku: string, name: string, stock: int}>
     */
    private function slowMoverSkus(Carbon $date, int $days = 14, int $limit = 4): array
    {
        $soldSkuIds = DB::table('omnichannel_order_items')
            ->join('omnichannel_orders', 'omnichannel_orders.id', '=', 'omnichannel_order_items.omnichannel_order_id')
            ->whereIn('omnichannel_orders.status_unified', ErpReportService::PAID_STATUSES)
            ->where('omnichannel_orders.is_sample', false)
            ->where('omnichannel_orders.ordered_at', '>=', $date->copy()->subDays($days)->utc())
            ->whereNotNull('omnichannel_order_items.master_sku_id')
            ->distinct()
            ->pluck('omnichannel_order_items.master_sku_id')
            ->all();

        return MasterSku::query()
            ->where('is_active', true)
            ->where('is_sellable', true)
            ->where('is_bundle', false)
            ->where('stock_on_hand', '>', 0)
            ->when($soldSkuIds !== [], fn ($q) => $q->whereNotIn('id', $soldSkuIds))
            ->orderByDesc('stock_on_hand')
            ->limit($limit)
            ->get(['sku', 'name', 'product_name', 'stock_on_hand'])
            ->map(fn (MasterSku $s): array => [
                'sku' => $s->sku,
                'name' => $s->product_name ?: $s->name,
                'stock' => (int) $s->stock_on_hand,
            ])
            ->all();
    }

    /**
     * Video resmi dengan views tinggi tetapi belum menghasilkan order (peluang perbaikan hook/CTA).
     *
     * @return list<array{title: string, views: int, likes: int, platform: string}>
     */
    private function highViewLowOrderVideos(int $limit = 3): array
    {
        if (! Schema::hasTable('content_posts')) {
            return [];
        }

        return ContentPost::query()
            ->official()
            ->where('views', '>=', 200)
            ->where('orders_count', 0)
            ->orderByDesc('views')
            ->limit($limit)
            ->get(['title', 'views', 'likes', 'platform'])
            ->map(fn (ContentPost $p): array => [
                'title' => (string) ($p->title ?: 'Video Tanpa Judul'),
                'views' => (int) $p->views,
                'likes' => (int) $p->likes,
                'platform' => (string) $p->platform,
            ])
            ->all();
    }

    /**
     * Ringkasan total data setiap platform (Website junso.id, TikTok Shop, Shopee, Offline).
     *
     * @return list<array{code: string, name: string, all_orders: int, paid_orders: int, ready_to_ship: int, units: int, gross: int, net: int, listings: int}>
     */
    private function allPlatformTotals(bool $owner): array
    {
        $channels = Channel::query()->orderBy('id')->get();
        $rows = [];

        foreach ($channels as $channel) {
            $base = OmnichannelOrder::query()
                ->where('channel_id', $channel->id)
                ->where('is_sample', false);

            $allOrders = (clone $base)->count();
            $paidQuery = (clone $base)->whereIn('status_unified', ErpReportService::PAID_STATUSES);
            $paidIds = (clone $paidQuery)->pluck('id');
            $readyCount = (clone $base)
                ->whereIn('status_unified', [UnifiedOrderStatus::ReadyToShip->value, UnifiedOrderStatus::Processing->value])
                ->count();
            $units = $paidIds->isEmpty()
                ? 0
                : (int) DB::table('omnichannel_order_items')->whereIn('omnichannel_order_id', $paidIds)->sum('qty');
            $listings = Schema::hasTable('channel_listings')
                ? ChannelListing::query()->where('channel_id', $channel->id)->count()
                : 0;

            $rows[] = [
                'code' => $channel->code->value,
                'name' => $channel->name,
                'all_orders' => $allOrders,
                'paid_orders' => $paidIds->count(),
                'ready_to_ship' => $readyCount,
                'units' => $units,
                'gross' => $owner ? (int) (clone $paidQuery)->sum('gross_amount') : 0,
                'net' => $owner ? (int) (clone $paidQuery)->sum('net_payout') : 0,
                'listings' => $listings,
            ];
        }

        return $rows;
    }

    /**
     * Grafik garis 6 bulan terakhir (fallback saat 7 hari terakhir belum ada penjualan).
     *
     * @return array<string, mixed>
     */
    private function monthlyTrendBlock(Carbon $date, bool $owner): array
    {
        $points = [];
        for ($i = 5; $i >= 0; $i--) {
            $mStart = $date->copy()->startOfMonth()->subMonths($i);
            $mEnd = $mStart->copy()->addMonth();
            $sales = $this->daySales($mStart, $mEnd);
            $points[] = [
                'label' => $mStart->locale('id')->translatedFormat('M Y'),
                'value' => $owner ? $sales['gross'] : $sales['units'],
            ];
        }

        // Jika 6 bulan terakhir belum ada order sama sekali, tampilkan tren video konten 6 bulan terakhir.
        if (array_sum(array_column($points, 'value')) === 0 && Schema::hasTable('content_posts')) {
            $videoPoints = [];
            for ($i = 5; $i >= 0; $i--) {
                $mStart = $date->copy()->startOfMonth()->subMonths($i);
                $mEnd = $mStart->copy()->addMonth();
                $views = (int) ContentPost::query()
                    ->where('posted_at', '>=', $mStart->copy()->utc())
                    ->where('posted_at', '<', $mEnd->copy()->utc())
                    ->sum('views');
                $videoPoints[] = [
                    'label' => $mStart->locale('id')->translatedFormat('M Y'),
                    'value' => $views,
                ];
            }

            if (array_sum(array_column($videoPoints, 'value')) > 0) {
                return [
                    'type' => 'line',
                    'title' => 'Tren views konten 6 bulan terakhir',
                    'unit' => 'views',
                    'points' => $videoPoints,
                ];
            }
        }

        return [
            'type' => 'line',
            'title' => $owner
                ? 'Tren omzet 6 bulan terakhir'
                : 'Tren unit terjual 6 bulan terakhir',
            'unit' => $owner ? 'rp' : 'pcs',
            'points' => $points,
        ];
    }

    private function formatDuration(int $minutes): string
    {
        if ($minutes <= 0) {
            return '0 mnt';
        }
        $hours = intdiv($minutes, 60);
        $mins = $minutes % 60;

        return $hours > 0
            ? ($mins > 0 ? "{$hours}j {$mins}m" : "{$hours} jam")
            : "{$mins} mnt";
    }

    private function rp(int $v): string
    {
        return 'Rp '.number_format($v, 0, ',', '.');
    }

    /**
     * Rapikan teks naratif di blok (judul, poin strategi) tanpa mengubah angka/data tabel.
     *
     * @param  array<int|string, mixed>  $blocks
     * @return array<int|string, mixed>
     */
    private static function polishBlocks(array $blocks): array
    {
        foreach ($blocks as $k => $v) {
            if (is_array($v)) {
                $blocks[$k] = self::polishBlocks($v);
            } elseif (is_string($v) && in_array($k, ['title', 'text', 'subtitle', 'note', 'caption'], true)) {
                $blocks[$k] = CleanText::polish($v);
            }
        }

        return $blocks;
    }
}
