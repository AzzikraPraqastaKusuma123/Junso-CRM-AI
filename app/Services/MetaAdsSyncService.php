<?php

namespace App\Services;

use App\Models\AdSpendRecord;
use App\Models\User;
use App\Services\Social\MetaConnectionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Menyimpan biaya iklan Meta Ads per kampanye per hari ke tabel ad_spend_records,
 * sama seperti TikTok Ads, agar ikut dihitung di Blended ROAS dan Laba Bersih halaman Keuangan.
 * Endpoint: GET /{ad_account_id}/insights dengan level campaign dan time_increment 1.
 */
class MetaAdsSyncService
{
    private const MAX_PAGES = 20;

    /** Jenis aksi pembelian di Meta yang dihitung sebagai konversi. */
    private const PURCHASE_ACTIONS = ['purchase', 'omni_purchase', 'offsite_conversion.fb_pixel_purchase'];

    public function __construct(
        private readonly MetaConnectionService $meta,
        private readonly ActivityService $activity,
    ) {}

    public function isConfigured(): bool
    {
        return $this->meta->adAccountId() !== '' && $this->token() !== null;
    }

    /**
     * @return array{ok: bool, synced: int, total_spend: int, message: string}
     */
    public function syncAdSpend(int $days = 7, ?User $actor = null): array
    {
        $adAccountId = $this->meta->adAccountId();
        $token = $this->token();

        if ($adAccountId === '') {
            return ['ok' => false, 'synced' => 0, 'total_spend' => 0, 'message' => 'Meta Ad Account ID belum diisi di Setelan API.'];
        }
        if ($token === null) {
            return ['ok' => false, 'synced' => 0, 'total_spend' => 0, 'message' => 'Akun Meta belum disambungkan di Setelan API, atau belum memberi izin ads_read.'];
        }

        $days = max(1, min(90, $days));
        $since = now('Asia/Jakarta')->subDays($days - 1)->toDateString();
        $until = now('Asia/Jakarta')->toDateString();

        $url = $this->meta->graphUrl($adAccountId.'/insights');
        $params = [
            'level' => 'campaign',
            'time_increment' => 1,
            'time_range' => json_encode(['since' => $since, 'until' => $until]),
            'fields' => 'campaign_id,campaign_name,spend,impressions,clicks,actions,action_values,account_currency',
            'limit' => 500,
            'access_token' => $token,
        ];

        $synced = 0;
        $totalSpend = 0;

        try {
            for ($page = 0; $page < self::MAX_PAGES && $url !== ''; $page++) {
                $json = $this->meta->json(Http::timeout(30)->get($url, $params));

                foreach ((array) ($json['data'] ?? []) as $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    $currency = strtoupper(trim((string) ($row['account_currency'] ?? 'IDR')));
                    if ($currency !== '' && $currency !== 'IDR') {
                        return [
                            'ok' => false,
                            'synced' => $synced,
                            'total_spend' => $totalSpend,
                            'message' => "Mata uang akun iklan Meta adalah {$currency}, bukan IDR. Biaya tidak disimpan agar laba di Keuangan tidak salah hitung.",
                        ];
                    }

                    $campaignId = trim((string) ($row['campaign_id'] ?? ''));
                    $statDate = substr(trim((string) ($row['date_start'] ?? '')), 0, 10);
                    if ($campaignId === '' || $statDate === '') {
                        continue;
                    }

                    $spend = max(0, (int) round((float) ($row['spend'] ?? 0)));
                    $purchaseValue = $this->actionTotal((array) ($row['action_values'] ?? []));

                    AdSpendRecord::query()->updateOrCreate(
                        ['platform' => 'meta_ads', 'campaign_id' => $campaignId, 'stat_date' => Carbon::parse($statDate)->startOfDay()],
                        [
                            'campaign_name' => mb_substr(trim((string) ($row['campaign_name'] ?? 'Kampanye Meta #'.$campaignId)), 0, 200),
                            'spend' => $spend,
                            'impressions' => max(0, (int) ($row['impressions'] ?? 0)),
                            'clicks' => max(0, (int) ($row['clicks'] ?? 0)),
                            'conversions' => $this->actionTotal((array) ($row['actions'] ?? [])),
                            'attributed_gmv' => $purchaseValue,
                            'roas' => $spend > 0 ? round($purchaseValue / $spend, 2) : 0.0,
                            'raw_payload' => $row,
                        ],
                    );
                    $synced++;
                    $totalSpend += $spend;
                }

                // Halaman berikutnya: URL "next" dari Meta sudah memuat semua parameter.
                // Jangan kirim daftar parameter kosong, karena itu menghapus parameter di URL.
                $url = (string) ($json['paging']['next'] ?? '');
                $params = null;
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'synced' => $synced, 'total_spend' => $totalSpend, 'message' => 'Gagal menarik Meta Ads: '.$e->getMessage()];
        }

        if ($actor !== null) {
            $this->activity->record(
                actor: $actor,
                module: 'Keuangan dan Iklan',
                message: "Menyinkronkan {$synced} baris laporan Meta Ads ({$days} hari terakhir)",
                publicMessage: 'Menyinkronkan laporan Meta Ads',
                link: '/finance',
                action: 'finance.meta_ads.sync',
            );
        }

        return [
            'ok' => true,
            'synced' => $synced,
            'total_spend' => $totalSpend,
            'message' => "{$synced} baris data Meta Ads berhasil disinkronkan.",
        ];
    }

    private function token(): ?string
    {
        return $this->meta->userToken() ?? ($this->meta->page()['token'] ?? null);
    }

    /**
     * Jumlahkan nilai aksi pembelian dari daftar actions atau action_values Meta.
     *
     * @param  array<int, mixed>  $actions
     */
    private function actionTotal(array $actions): int
    {
        $total = 0.0;
        $seen = [];
        foreach (self::PURCHASE_ACTIONS as $type) {
            foreach ($actions as $action) {
                if (is_array($action) && ($action['action_type'] ?? null) === $type) {
                    $seen[$type] = (float) ($action['value'] ?? 0);
                }
            }
        }

        // Meta sering mengirim purchase dan omni_purchase untuk pembelian yang sama, jadi ambil satu saja.
        foreach (self::PURCHASE_ACTIONS as $type) {
            if (isset($seen[$type])) {
                $total = $seen[$type];
                break;
            }
        }

        return max(0, (int) round($total));
    }
}
