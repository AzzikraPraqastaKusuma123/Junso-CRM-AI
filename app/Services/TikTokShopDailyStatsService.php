<?php

namespace App\Services;

use App\Models\AdSpendRecord;
use App\Models\TikTokShopDailyStat;
use App\Services\Channels\TikTokShopAdapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Ringkasan harian analitik resmi TikTok Shop, disimpan per tanggal.
 * Satu panggilan API per hari; penjadwal mengisi 3 hari terakhir tiap pagi,
 * dan 30 hari sekaligus saat tabel masih kosong.
 */
class TikTokShopDailyStatsService
{
    /** Jumlah hari yang diisi saat tabel masih kosong. */
    public const BACKFILL_DAYS = 30;

    public function __construct(
        private readonly TikTokStoreIntelligenceService $store,
        private readonly TikTokShopAdapter $tiktok,
    ) {}

    public function isConfigured(): bool
    {
        $channel = $this->store->activeChannel();

        return $channel !== null && $this->tiktok->isConfigured($channel);
    }

    /**
     * @return array{ok: bool, saved: int, message: string}
     */
    public function sync(int $days = 3): array
    {
        $channel = $this->store->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'saved' => 0, 'message' => 'TikTok Shop belum terhubung.'];
        }

        if (! TikTokShopDailyStat::query()->exists()) {
            $days = max($days, self::BACKFILL_DAYS);
        }
        $days = max(1, min(60, $days));

        $saved = 0;
        $lastError = null;
        // Data TikTok tersedia sampai kemarin, jadi mulai dari kemarin ke belakang.
        $yesterday = Carbon::now('Asia/Jakarta')->subDay()->startOfDay();
        for ($i = 0; $i < $days; $i++) {
            $day = $yesterday->copy()->subDays($i);
            $res = $this->tiktok->fetchShopPerformance($channel, $day, $day->copy()->addDay());
            if (! ($res['ok'] ?? false) || ! is_array($res['current'] ?? null)) {
                $lastError = (string) ($res['message'] ?? 'Respon analitik kosong.');
                if (! empty($res['scope_missing'])) {
                    break;
                }

                continue;
            }

            $c = $res['current'];
            // Cari per tanggal dengan whereDate, karena format simpanan tanggal berbeda antar database.
            $stat = TikTokShopDailyStat::query()->whereDate('stat_date', $day->toDateString())->first()
                ?? new TikTokShopDailyStat(['stat_date' => $day->toDateString()]);
            $stat->fill([
                'impressions' => (int) ($c['impressions'] ?? 0),
                'page_views' => (int) ($c['page_views'] ?? 0),
                'visitors' => (int) ($c['avg_daily_visitors'] ?? 0),
                'buyers' => (int) ($c['buyers'] ?? 0),
                'orders' => (int) ($c['orders'] ?? 0),
                'units_sold' => (int) ($c['units_sold'] ?? 0),
                'gmv' => (int) ($c['gmv'] ?? 0),
                'gmv_live' => (int) ($c['gmv_by_source']['LIVE'] ?? 0),
                'gmv_video' => (int) ($c['gmv_by_source']['VIDEO'] ?? 0),
                'gmv_product_card' => (int) ($c['gmv_by_source']['PRODUCT_CARD'] ?? 0),
                'views_live' => (int) ($c['views_by_source']['LIVE'] ?? 0),
                'views_video' => (int) ($c['views_by_source']['VIDEO'] ?? 0),
                'views_product_card' => (int) ($c['views_by_source']['PRODUCT_CARD'] ?? 0),
                'refund_amount' => (int) ($c['refunds_amount'] ?? 0),
                'cancellations_and_returns' => (int) ($c['cancellations_and_returns'] ?? 0),
                'ctr_pct' => (float) ($c['ctr_pct'] ?? 0),
                'conversion_pct' => (float) ($c['conversion_pct'] ?? 0),
                'synced_at' => now(),
            ],
            )->save();
            $saved++;
        }

        if ($saved === 0 && $lastError !== null) {
            return ['ok' => false, 'saved' => 0, 'message' => 'Ringkasan harian TikTok Shop gagal: '.$lastError];
        }

        return ['ok' => true, 'saved' => $saved, 'message' => "Ringkasan harian TikTok Shop: {$saved} hari tersimpan."];
    }

    /**
     * Tren harian untuk Asisten AI: per hari, total periode, dan perbandingan dengan periode sebelumnya.
     *
     * @return array<string, mixed>
     */
    public function summary(int $days = 14): array
    {
        if (! Schema::hasTable('tiktok_shop_daily_stats')) {
            return ['tersedia' => false, 'pesan' => 'Tabel ringkasan harian belum ada.'];
        }

        $days = max(7, min(30, $days));
        $end = Carbon::now('Asia/Jakarta')->subDay()->startOfDay();
        $start = $end->copy()->subDays($days - 1);
        $prevStart = $start->copy()->subDays($days);

        $rows = TikTokShopDailyStat::query()
            ->whereDate('stat_date', '>=', $prevStart->toDateString())
            ->whereDate('stat_date', '<=', $end->toDateString())
            ->orderBy('stat_date')
            ->get();
        if ($rows->isEmpty()) {
            return ['tersedia' => false, 'pesan' => 'Ringkasan harian TikTok Shop belum terisi. Penjadwal mengisinya tiap pagi setelah TikTok Shop tersambung.'];
        }

        $current = $rows->filter(fn (TikTokShopDailyStat $r): bool => $r->stat_date->gte($start));
        $previous = $rows->filter(fn (TikTokShopDailyStat $r): bool => $r->stat_date->lt($start));

        $total = fn ($set): array => [
            'hari_terisi' => $set->count(),
            'gmv' => (int) $set->sum('gmv'),
            'gmv_live' => (int) $set->sum('gmv_live'),
            'gmv_video' => (int) $set->sum('gmv_video'),
            'gmv_kartu_produk' => (int) $set->sum('gmv_product_card'),
            'pesanan' => (int) $set->sum('orders'),
            'unit_terjual' => (int) $set->sum('units_sold'),
            'pembeli' => (int) $set->sum('buyers'),
            'tayangan_produk' => (int) $set->sum('impressions'),
            'kunjungan_halaman' => (int) $set->sum('page_views'),
            'kunjungan_dari_live' => (int) $set->sum('views_live'),
            'kunjungan_dari_video' => (int) $set->sum('views_video'),
            'batal_dan_retur' => (int) $set->sum('cancellations_and_returns'),
        ];
        $now = $total($current);
        $before = $total($previous);
        $change = fn (int $a, int $b): ?float => $b > 0 ? round((($a - $b) / $b) * 100, 1) : null;

        return [
            'periode' => $start->toDateString().' sampai '.$end->toDateString(),
            'total' => $now,
            'periode_sebelumnya' => $before,
            'perubahan_persen' => [
                'gmv' => $change($now['gmv'], $before['gmv']),
                'pesanan' => $change($now['pesanan'], $before['pesanan']),
                'tayangan_produk' => $change($now['tayangan_produk'], $before['tayangan_produk']),
                'kunjungan_halaman' => $change($now['kunjungan_halaman'], $before['kunjungan_halaman']),
            ],
            'per_hari' => $current->values()->map(fn (TikTokShopDailyStat $r): array => [
                'tanggal' => $r->stat_date->toDateString(),
                'gmv' => (int) $r->gmv,
                'pesanan' => (int) $r->orders,
                'unit_terjual' => (int) $r->units_sold,
                'tayangan_produk' => (int) $r->impressions,
                'kunjungan_halaman' => (int) $r->page_views,
                'ctr_persen' => (float) $r->ctr_pct,
                'konversi_persen' => (float) $r->conversion_pct,
            ])->all(),
            'terakhir_diperbarui' => optional($rows->max('synced_at'))->toIso8601String(),
        ];
    }

    /**
     * Biaya dan hasil iklan per platform dari tabel ad_spend_records, untuk Asisten AI.
     *
     * @return array<string, mixed>
     */
    public static function adSummary(int $days = 14): array
    {
        if (! Schema::hasTable('ad_spend_records')) {
            return ['tersedia' => false, 'pesan' => 'Tabel biaya iklan belum ada.'];
        }

        $days = max(7, min(30, $days));
        $since = Carbon::now('Asia/Jakarta')->subDays($days - 1)->toDateString();
        $labels = ['tiktok_ads' => 'TikTok Ads', 'meta_ads' => 'Meta Ads', 'shopee_ads' => 'Shopee Ads'];

        $out = [];
        foreach ($labels as $platform => $label) {
            $rows = AdSpendRecord::query()->where('platform', $platform)->where('stat_date', '>=', $since)->get();
            $spend = (int) $rows->sum('spend');
            $gmv = (int) $rows->sum('attributed_gmv');
            $clicks = (int) $rows->sum('clicks');
            $impressions = (int) $rows->sum('impressions');
            $out[] = [
                'platform' => $label,
                'tersambung_dan_ada_data' => $rows->isNotEmpty(),
                'hari_terisi' => $rows->pluck('stat_date')->unique()->count(),
                'biaya_iklan' => $spend,
                'gmv_dari_iklan' => $gmv,
                'roas' => $spend > 0 ? round($gmv / $spend, 2) : null,
                'tayangan' => $impressions,
                'klik' => $clicks,
                'ctr_persen' => $impressions > 0 ? round($clicks / $impressions * 100, 2) : null,
                'konversi' => (int) $rows->sum('conversions'),
            ];
        }

        return ['periode_hari' => $days, 'per_platform' => $out, 'catatan' => 'Platform tanpa data berarti kunci iklannya belum diisi di Setelan API atau belum tersinkron.'];
    }
}
