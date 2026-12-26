<?php

namespace App\Services\Assistant;

use App\Enums\UserRole;
use App\Models\AffiliateScreening;
use App\Models\AiScheduleSlot;
use App\Models\ContentPlannerItem;
use App\Models\QcPackage;
use App\Models\User;
use App\Models\WebChatSession;
use App\Services\Agents\AffiliateOpsService;
use App\Services\Agents\QcService;
use App\Services\LiveHostRecapService;
use App\Services\LiveInsightService;
use App\Services\RestockForecastService;
use App\Services\SalesTargetService;
use App\Services\Social\WeeklyContentReportService;
use App\Services\TikTokShopDailyStatsService;
use App\Services\TikTokStoreIntelligenceService;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Throwable;

/**
 * Satu pintu Asisten AI ke hasil semua AI dan modul lain di CRM.
 *
 * Hanya MEMBACA hasil yang sudah ada. Tidak menjalankan ulang AI lain dan tidak mengubah data,
 * sehingga hemat token dan aman. Karyawan tidak pernah menerima angka uang.
 */
final class AiResultsReader
{
    public const SOURCES = [
        'live_insight' => 'Live Insight: pola LIVE 14 hari, jam terbaik, perbandingan minggu ini dan minggu lalu.',
        'rekap_host' => 'Rekap Host LIVE: performa tiap host sesuai jadwal.',
        'penyaring_affiliate' => 'Penyaring Affiliate AI: skor, putusan, dan alasan calon kreator terbaru.',
        'operasional_affiliate' => 'Operasional Affiliate: kontak, balasan, sampel, dan tindak lanjut kreator.',
        'qc_komplain' => 'QC dan Packing: paket tertahan, paket mendekati batas kirim, dan status QC hari ini.',
        'jadwal_ai' => 'Jadwal AI: slot posting yang akan tayang dan hasil views slot yang sudah tayang.',
        'rencana_konten' => 'Content Planner: rencana konten 14 hari ke depan dan statusnya.',
        'laporan_konten_mingguan' => 'Laporan Konten Mingguan: total dan konten terbaik serta terlemah per platform minggu ini.',
        'prediksi_restock' => 'Prediksi Restock: SKU yang perlu dipesan ulang dan perkiraan hari stok habis.',
        'target_penjualan' => 'Target Penjualan bulan ini: capaian terhadap target.',
        'analitik_tiktok_shop' => 'Analitik resmi TikTok Shop langsung dari API: performa toko dan produk 7 sampai 30 hari, butuh sekitar 5 detik.',
        'ringkasan_harian_tiktok_shop' => 'Tren harian TikTok Shop dari tabel ringkasan: GMV, pesanan, tayangan, kunjungan, dan perbandingan dengan periode sebelumnya. Cepat, pakai ini dulu untuk pertanyaan tren.',
        'biaya_iklan' => 'Biaya dan hasil iklan TikTok Ads, Meta Ads, dan Shopee Ads: biaya, GMV dari iklan, ROAS, tayangan, klik, dan konversi.',
        'chat_pelanggan' => 'Web Chat pelanggan: sesi yang menunggu admin dan ringkasan 7 hari.',
    ];

    /** Kunci yang berisi angka uang: dibuang untuk peran selain Owner. */
    private const MONEY_KEY = '/(gmv|omzet|revenue|rupiah|price|harga|cost|hpp|margin|komisi|commission|spend|biaya|profit|laba|payout|aov|gpm|amount|_idr|income|fee|nilai|value_rp|budget|anggaran)/i';

    public function read(User $user, string $source, int $days = 14): array
    {
        if ($user->userRole() === UserRole::Administrator) {
            throw new InvalidArgumentException('Hasil AI bisnis tidak tersedia untuk akun Administrator.');
        }
        if (! array_key_exists($source, self::SOURCES)) {
            throw new InvalidArgumentException('Sumber tidak dikenal. Pilih salah satu: '.implode(', ', array_keys(self::SOURCES)).'.');
        }

        $financial = $user->userRole() === UserRole::Owner;
        $days = max(7, min(30, $days));

        try {
            $data = match ($source) {
                'live_insight' => app(LiveInsightService::class)->facts($financial),
                'rekap_host' => app(LiveHostRecapService::class)->recap(
                    now('Asia/Jakarta')->subDays($days - 1)->toDateString(),
                    now('Asia/Jakarta')->toDateString(),
                    $financial,
                ),
                'penyaring_affiliate' => $this->affiliateScreenings(),
                'operasional_affiliate' => app(AffiliateOpsService::class)->report(
                    now('Asia/Jakarta')->subDays($days - 1)->toDateString(),
                    now('Asia/Jakarta')->toDateString(),
                ),
                'qc_komplain' => $this->qc(),
                'jadwal_ai' => $this->schedule(),
                'rencana_konten' => $this->planner(),
                'laporan_konten_mingguan' => $this->weeklyContent(),
                'prediksi_restock' => app(RestockForecastService::class)->restockRecommendations($financial, 12),
                'target_penjualan' => app(SalesTargetService::class)->dashboard(now('Asia/Jakarta')->format('Y-m'), $financial),
                'analitik_tiktok_shop' => app(TikTokStoreIntelligenceService::class)->analyticsOverview($days, $financial),
                'ringkasan_harian_tiktok_shop' => app(TikTokShopDailyStatsService::class)->summary($days),
                'biaya_iklan' => TikTokShopDailyStatsService::adSummary($days),
                'chat_pelanggan' => $this->webChat(),
            };
        } catch (Throwable $e) {
            report($e);

            return ['sumber' => $source, 'tersedia' => false, 'pesan' => 'Data dari modul ini belum bisa dibaca saat ini. Sampaikan apa adanya.'];
        }

        if (! $financial) {
            $data = $this->withoutMoney($data);
        }

        return [
            'sumber' => $source,
            'keterangan' => self::SOURCES[$source],
            'tersedia' => true,
            'data' => $this->trim($data),
        ];
    }

    /** @return array<string, mixed> */
    private function affiliateScreenings(): array
    {
        $rows = AffiliateScreening::query()->with('submission')->latest('screened_at')->limit(12)->get();

        return [
            'jumlah_per_putusan_30_hari' => AffiliateScreening::query()
                ->where('screened_at', '>=', now()->subDays(30))
                ->selectRaw('verdict, count(*) as total')->groupBy('verdict')->pluck('total', 'verdict')->all(),
            'terbaru' => $rows->map(fn (AffiliateScreening $s): array => [
                'kreator' => $s->username_read ?: ($s->submission->tiktok_username ?? 'Tanpa username'),
                'skor_persen' => $s->total_percent,
                'putusan_ai' => $s->verdict,
                'keputusan_tim' => $s->decision ?? 'belum diputuskan',
                'pengikut' => $s->followers,
                'terjual_30_hari' => $s->items_sold_30d,
                'video_30_hari' => $s->videos_30d,
                'alasan' => is_array($s->reasons) ? array_slice($s->reasons, 0, 3) : $s->reasons,
            ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function qc(): array
    {
        $today = now('Asia/Jakarta')->startOfDay()->utc();
        $alerts = array_slice(app(QcService::class)->alerts(), 0, 10);

        return [
            'paket_terbuka_per_status' => QcPackage::query()->where('is_dummy', false)
                ->whereIn('status', QcPackage::OPEN_STATUSES)
                ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all(),
            'lolos_qc_hari_ini' => QcPackage::query()->where('is_dummy', false)->where('passed_at', '>=', $today)->count(),
            'diserahkan_hari_ini' => QcPackage::query()->where('is_dummy', false)->where('handover_at', '>=', $today)->count(),
            'alasan_tahan_terbanyak_30_hari' => QcPackage::query()->where('is_dummy', false)
                ->whereNotNull('hold_reason')->where('created_at', '>=', now()->subDays(30))
                ->selectRaw('hold_reason, count(*) as total')->groupBy('hold_reason')->orderByDesc('total')->limit(5)
                ->pluck('total', 'hold_reason')->all(),
            'peringatan_batas_kirim' => $alerts,
        ];
    }

    /** @return array<string, mixed> */
    private function schedule(): array
    {
        $upcoming = AiScheduleSlot::query()->with('plan:id,title')
            ->where('scheduled_at', '>=', now())->orderBy('scheduled_at')->limit(12)->get();
        $done = AiScheduleSlot::query()->with('plan:id,title')
            ->where('scheduled_at', '<', now())->where('scheduled_at', '>=', now()->subDays(14))
            ->whereNotNull('views')->orderByDesc('views')->limit(10)->get();

        $map = fn (AiScheduleSlot $s): array => [
            'judul' => $s->plan->title ?? '',
            'platform' => $s->platform,
            'format' => $s->format,
            'waktu_wib' => $s->scheduled_at?->timezone('Asia/Jakarta')->format('d-m-Y H:i'),
            'status' => $s->status,
            'views' => $s->views,
            'likes' => $s->likes,
            'komentar' => $s->comments,
        ];

        return [
            'akan_tayang' => $upcoming->map($map)->all(),
            'sudah_tayang_14_hari_views_tertinggi' => $done->map($map)->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function planner(): array
    {
        $from = now('Asia/Jakarta')->toDateString();
        $to = now('Asia/Jakarta')->addDays(14)->toDateString();
        $items = ContentPlannerItem::query()->whereBetween('post_date', [$from, $to])->orderBy('post_date')->limit(20)->get();

        return [
            'jumlah_per_status' => ContentPlannerItem::query()->whereBetween('post_date', [$from, $to])
                ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all(),
            'rencana' => $items->map(fn (ContentPlannerItem $i): array => [
                'tanggal' => (string) $i->post_date,
                'judul' => $i->title,
                'kreator' => $i->creator_name,
                'platform' => $i->platforms,
                'pilar' => $i->content_pillars,
                'hook' => $i->hook,
                'status' => $i->status,
                'persetujuan' => $i->approval_status,
            ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function weeklyContent(): array
    {
        $service = app(WeeklyContentReportService::class);
        $report = $service->report($service->weekStart(CarbonImmutable::now('Asia/Jakarta')->toDateString()));
        unset($report['posts']);

        return $report;
    }

    /** @return array<string, mixed> */
    private function webChat(): array
    {
        return [
            'menunggu_admin' => WebChatSession::query()->where('needs_admin', true)->count(),
            'sesi_7_hari' => WebChatSession::query()->where('created_at', '>=', now()->subDays(7))->count(),
            'alasan_dialihkan_7_hari' => WebChatSession::query()->where('created_at', '>=', now()->subDays(7))
                ->whereNotNull('handoff_reason')->selectRaw('handoff_reason, count(*) as total')
                ->groupBy('handoff_reason')->orderByDesc('total')->limit(5)->pluck('total', 'handoff_reason')->all(),
        ];
    }

    private function withoutMoney(mixed $data): mixed
    {
        if (! is_array($data)) {
            return $data;
        }
        $clean = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::MONEY_KEY, $key) === 1) {
                continue;
            }
            $clean[$key] = $this->withoutMoney($value);
        }

        return $clean;
    }

    /** Batasi ukuran hasil agar hemat token: daftar paling banyak 12 baris, teks paling panjang 300 huruf. */
    private function trim(mixed $data, int $depth = 0): mixed
    {
        if (is_string($data)) {
            return mb_strlen($data) > 300 ? mb_substr($data, 0, 300).'...' : $data;
        }
        if (! is_array($data) || $depth > 6) {
            return $data;
        }
        if (array_is_list($data)) {
            $data = array_slice($data, 0, 12);
        }

        return array_map(fn ($v) => $this->trim($v, $depth + 1), $data);
    }
}
