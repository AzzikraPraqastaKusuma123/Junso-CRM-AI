<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Models\AdSpendRecord;
use App\Models\Channel;
use App\Services\Channels\ShopeeAdapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Menyimpan biaya iklan Shopee Ads tingkat toko per hari ke tabel ad_spend_records,
 * sama seperti TikTok Ads dan Meta Ads, agar ikut dihitung di Keuangan dan bisa dibaca Asisten AI.
 *
 * Endpoint: v2.ads.get_all_cpc_ads_daily_performance. Shopee hanya memberi angka per toko per hari,
 * jadi semua iklan CPC toko disimpan sebagai satu baris "kampanye" per tanggal.
 *
 * Catatan: nama data diambil dari kode sumber terbuka yang memakai endpoint ini, belum dari toko
 * Junso sendiri. Data mentahnya ikut disimpan di raw_payload untuk dicocokkan saat Shopee tersambung.
 */
class ShopeeAdsSyncService
{
    public const PLATFORM = 'shopee_ads';

    public const CAMPAIGN_ID = 'shop_cpc';

    /** Shopee menolak rentang lebih dari 30 hari per panggilan. */
    private const MAX_DAYS_PER_CALL = 30;

    public function __construct(
        private readonly ShopeeAdapter $shopee,
    ) {}

    public function channel(): ?Channel
    {
        return Schema::hasTable('channels')
            ? Channel::query()->where('code', ChannelCode::Shopee->value)->first()
            : null;
    }

    public function isConfigured(): bool
    {
        $channel = $this->channel();

        return $channel !== null && $this->shopee->isConfigured($channel);
    }

    /**
     * @return array{ok: bool, synced: int, total_spend: int, message: string}
     */
    public function syncAdSpend(int $days = 7): array
    {
        $channel = $this->channel();
        if ($channel === null || ! $this->shopee->isConfigured($channel)) {
            return ['ok' => false, 'synced' => 0, 'total_spend' => 0, 'message' => 'Toko Shopee belum tersambung. Isi Partner ID dan Partner Key di Setelan API, lalu izinkan toko di menu Toko Online.'];
        }

        // Shopee menolak tanggal awal dan akhir yang sama, jadi minimal 2 hari.
        $days = max(2, min(90, $days));
        $end = Carbon::now('Asia/Jakarta')->startOfDay();
        $start = $end->copy()->subDays($days - 1);

        $synced = 0;
        $totalSpend = 0;

        try {
            for ($chunkStart = $start->copy(); $chunkStart->lte($end); $chunkStart->addDays(self::MAX_DAYS_PER_CALL)) {
                $chunkEnd = $chunkStart->copy()->addDays(self::MAX_DAYS_PER_CALL - 1)->min($end);
                if ($chunkEnd->equalTo($chunkStart)) {
                    $chunkStart = $chunkStart->copy()->subDay();
                }

                $res = $this->shopee->fetchAdsDailyPerformance($channel, $chunkStart, $chunkEnd);
                if (! $res['ok']) {
                    return ['ok' => false, 'synced' => $synced, 'total_spend' => $totalSpend, 'message' => 'Gagal menarik Shopee Ads: '.$res['message']];
                }

                foreach ($res['rows'] as $row) {
                    $date = $this->rowDate($row['date'] ?? null);
                    if ($date === null) {
                        continue;
                    }

                    $spend = $this->money($row['expense'] ?? 0);
                    $gmv = $this->money($row['broad_gmv'] ?? 0);

                    AdSpendRecord::query()->updateOrCreate(
                        ['platform' => self::PLATFORM, 'campaign_id' => self::CAMPAIGN_ID, 'stat_date' => $date],
                        [
                            'campaign_name' => 'Iklan CPC toko Shopee',
                            'spend' => $spend,
                            'impressions' => max(0, (int) ($row['impression'] ?? 0)),
                            'clicks' => max(0, (int) ($row['clicks'] ?? 0)),
                            'conversions' => max(0, (int) ($row['broad_order'] ?? 0)),
                            'attributed_gmv' => $gmv,
                            'roas' => $spend > 0 ? round($gmv / $spend, 2) : 0.0,
                            'raw_payload' => $row,
                        ],
                    );
                    $synced++;
                    $totalSpend += $spend;
                }
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'synced' => $synced, 'total_spend' => $totalSpend, 'message' => 'Gagal menarik Shopee Ads: '.$e->getMessage()];
        }

        return ['ok' => true, 'synced' => $synced, 'total_spend' => $totalSpend, 'message' => "Shopee Ads: {$synced} hari tersimpan untuk {$days} hari terakhir."];
    }

    /** Tanggal baris dari Shopee: DD-MM-YYYY atau YYYY-MM-DD. */
    private function rowDate(mixed $value): ?Carbon
    {
        $raw = trim((string) $value);
        foreach (['d-m-Y', 'Y-m-d'] as $format) {
            if (preg_match('/^\d{2}-\d{2}-\d{4}$/', $raw) === 1 && $format === 'd-m-Y'
                || preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1 && $format === 'Y-m-d') {
                try {
                    return Carbon::createFromFormat($format, $raw, 'Asia/Jakarta')->startOfDay();
                } catch (Throwable) {
                    return null;
                }
            }
        }

        return null;
    }

    private function money(mixed $value): int
    {
        return is_numeric($value) ? max(0, (int) round((float) $value)) : 0;
    }
}
