<?php

namespace App\Services;

use App\Enums\UnifiedOrderStatus;
use App\Models\AdSpendRecord;
use App\Models\ErpExpense;
use App\Models\OmnichannelOrder;
use App\Models\User;
use App\Services\Social\MetaPlatformSuiteService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * TikTok Ads API (Business API v1.3 / GMV Max) dan Laporan Blended ROAS Gabungan (Meta Ads + TikTok Ads + Shopee Ads).
 * Seluruh data nominal keuangan dan ROAS bersifat khusus Owner (`canViewFinancialReports()`).
 */
class TikTokAdsService
{
    private const API_BASE = 'https://business-api.tiktok.com/open_api/v1.3';

    private const REPORT_PAGE_SIZE = 1000;

    private const MAX_REPORT_PAGES = 20;

    public function __construct(
        private readonly CrmSettingsService $settings,
        private readonly ActivityService $activity,
        private readonly ?MetaPlatformSuiteService $meta = null,
    ) {}

    public function isConfigured(): bool
    {
        return trim((string) $this->settings->get('tiktok_ads_advertiser_id')) !== ''
            && trim((string) $this->settings->get('tiktok_ads_access_token')) !== '';
    }

    /**
     * Tarik laporan kampanye TikTok Ads / GMV Max (`GET /open_api/v1.3/report/integrated/get/`)
     * dan simpan ke tabel `ad_spend_records`.
     *
     * @return array{ok: bool, synced: int, total_spend: int, message: string}
     */
    public function syncCampaignMetrics(int $days = 30, ?User $actor = null): array
    {
        $advertiserId = trim((string) $this->settings->get('tiktok_ads_advertiser_id'));
        $token = trim((string) $this->settings->get('tiktok_ads_access_token'));

        if ($advertiserId === '' || $token === '') {
            return [
                'ok' => false,
                'synced' => 0,
                'total_spend' => 0,
                'message' => 'Advertiser ID dan Access Token TikTok Ads belum diisi di Setelan API.',
            ];
        }

        $days = max(1, min(90, $days));
        $startDate = now('Asia/Jakarta')->subDays($days - 1)->toDateString();
        $endDate = now('Asia/Jakarta')->toDateString();

        // Laporan dibaca semua halamannya; satu halaman paling banyak 1.000 baris.
        $rows = [];
        $page = 1;
        do {
            try {
                $response = Http::timeout(20)
                    ->withHeaders(['Access-Token' => $token])
                    ->get(self::API_BASE.'/report/integrated/get/', [
                        'advertiser_id' => $advertiserId,
                        'report_type' => 'BASIC',
                        'data_level' => 'AUCTION_CAMPAIGN',
                        'dimensions' => json_encode(['campaign_id', 'stat_time_day']),
                        'metrics' => json_encode(['campaign_name', 'spend', 'impressions', 'clicks', 'conversion', 'total_complete_payment_rate', 'complete_payment_roas']),
                        'start_date' => $startDate,
                        'end_date' => $endDate,
                        'page' => $page,
                        'page_size' => self::REPORT_PAGE_SIZE,
                    ]);
                $json = $response->json();
            } catch (Throwable $e) {
                return ['ok' => false, 'synced' => 0, 'total_spend' => 0, 'message' => 'Gagal menghubungi TikTok Ads API: '.$e->getMessage()];
            }

            if (! is_array($json) || (int) ($json['code'] ?? -1) !== 0) {
                return [
                    'ok' => false,
                    'synced' => 0,
                    'total_spend' => 0,
                    'message' => 'TikTok Ads API: '.(string) ($json['message'] ?? 'Respon tidak valid.'),
                ];
            }

            array_push($rows, ...array_values((array) ($json['data']['list'] ?? [])));
            $totalPages = max(1, (int) ($json['data']['page_info']['total_page'] ?? 1));
            $page++;
        } while ($page <= min($totalPages, self::MAX_REPORT_PAGES));

        $synced = 0;
        $totalSpend = 0;

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $dim = is_array($row['dimensions'] ?? null) ? $row['dimensions'] : [];
            $met = is_array($row['metrics'] ?? null) ? $row['metrics'] : [];

            $campaignId = trim((string) ($dim['campaign_id'] ?? ''));
            $statDay = substr(trim((string) ($dim['stat_time_day'] ?? $endDate)), 0, 10);
            if ($campaignId === '' || $statDay === '') {
                continue;
            }

            $spend = max(0, (int) round((float) ($met['spend'] ?? 0)));
            $roas = max(0.0, (float) ($met['complete_payment_roas'] ?? $met['roas'] ?? 0));
            $attrGmv = isset($met['total_purchase_value'])
                ? max(0, (int) round((float) $met['total_purchase_value']))
                : (int) round($spend * $roas);

            AdSpendRecord::query()->updateOrCreate(
                [
                    'platform' => 'tiktok_ads',
                    'campaign_id' => $campaignId,
                    'stat_date' => $statDay,
                ],
                [
                    'campaign_name' => mb_substr(trim((string) ($met['campaign_name'] ?? 'Campaign #'.$campaignId)), 0, 200),
                    'spend' => $spend,
                    'impressions' => max(0, (int) ($met['impressions'] ?? 0)),
                    'clicks' => max(0, (int) ($met['clicks'] ?? 0)),
                    'conversions' => max(0, (int) ($met['conversion'] ?? 0)),
                    'attributed_gmv' => $attrGmv,
                    'roas' => round($roas, 2),
                    'raw_payload' => $row,
                ],
            );
            $synced++;
            $totalSpend += $spend;
        }

        if ($actor !== null) {
            $this->activity->record(
                actor: $actor,
                module: 'Keuangan dan Iklan',
                message: "Menyinkronkan {$synced} baris laporan TikTok Ads ({$days} hari terakhir)",
                publicMessage: 'Menyinkronkan laporan TikTok Ads',
                link: '/finance',
                action: 'finance.tiktok_ads.sync',
            );
        }

        return [
            'ok' => true,
            'synced' => $synced,
            'total_spend' => $totalSpend,
            'message' => "{$synced} baris data TikTok Ads berhasil disinkronkan.",
        ];
    }

    /**
     * Hitung Blended ROAS, MER, dan Laba Bersih Gabungan (Meta Ads + TikTok Ads + Shopee Ads + biaya iklan manual).
     *
     * @return array<string, mixed>
     */
    public function blendedRoasSummary(int $days = 30): array
    {
        $days = max(7, min(90, $days));
        $since = now()->subDays($days)->startOfDay();
        $sinceDate = $since->toDateString();

        // 1. Total Omzet dan Net Payout dari pesanan lunas semua kanal
        $orders = OmnichannelOrder::query()
            ->where('ordered_at', '>=', $since)
            ->whereNotIn('status_unified', [
                UnifiedOrderStatus::Unpaid->value,
                UnifiedOrderStatus::Cancelled->value,
            ])
            ->get(['gross_amount', 'net_payout']);

        $totalGrossRevenue = (int) $orders->sum('gross_amount');
        $totalNetPayout = (int) $orders->sum('net_payout');

        // 2. Biaya iklan dari tabel `ad_spend_records` (TikTok Ads, Meta Ads, Shopee Ads)
        $tiktokSpend = 0;
        $tiktokAttrGmv = 0;
        $metaSpend = 0;
        $metaAttrGmv = 0;
        $shopeeAdsSpend = 0;
        $campaigns = [];

        if (Schema::hasTable('ad_spend_records')) {
            $records = AdSpendRecord::query()
                ->where('stat_date', '>=', $sinceDate)
                ->orderByDesc('stat_date')
                ->get();

            $grouped = [];
            foreach ($records as $r) {
                if ($r->platform === 'tiktok_ads') {
                    $tiktokSpend += (int) $r->spend;
                    $tiktokAttrGmv += (int) $r->attributed_gmv;
                } elseif ($r->platform === 'meta_ads') {
                    $metaSpend += (int) $r->spend;
                    $metaAttrGmv += (int) $r->attributed_gmv;
                } elseif ($r->platform === 'shopee_ads') {
                    $shopeeAdsSpend += (int) $r->spend;
                }

                $key = $r->platform.':'.$r->campaign_id;
                if (! isset($grouped[$key])) {
                    $grouped[$key] = [
                        'platform' => $r->platform,
                        'campaign_id' => $r->campaign_id,
                        'campaign_name' => $r->campaign_name,
                        'spend' => 0,
                        'impressions' => 0,
                        'clicks' => 0,
                        'conversions' => 0,
                        'attributed_gmv' => 0,
                    ];
                }
                $grouped[$key]['spend'] += (int) $r->spend;
                $grouped[$key]['impressions'] += (int) $r->impressions;
                $grouped[$key]['clicks'] += (int) $r->clicks;
                $grouped[$key]['conversions'] += (int) $r->conversions;
                $grouped[$key]['attributed_gmv'] += (int) $r->attributed_gmv;
            }

            foreach ($grouped as $g) {
                $g['roas'] = $g['spend'] > 0 ? round($g['attributed_gmv'] / $g['spend'], 2) : 0.0;
                $campaigns[] = $g;
            }
            usort($campaigns, static fn (array $a, array $b): int => $b['spend'] <=> $a['spend']);
        }

        // 3. Jika belum ada Meta di `ad_spend_records`, tarik ringkasan ringan dari Meta Ads jika aktif
        if ($metaSpend === 0 && $this->meta !== null) {
            try {
                $metaRes = $this->meta->adsOverview($days, true);
                if (($metaRes['ok'] ?? false) && is_array($metaRes['summary'] ?? null)) {
                    $metaSpend = max(0, (int) ($metaRes['summary']['spend'] ?? 0));
                    $metaAttrGmv = max(0, (int) ($metaRes['summary']['purchase_value'] ?? 0));
                }
            } catch (Throwable) {
                // Abaikan bila Meta Ads belum dikonfigurasi.
            }
        }

        // 4. Biaya iklan manual di ErpExpense (category = ads) bila ada yang tidak tercatat di API
        $manualAdsExpense = Schema::hasTable('erp_expenses')
            ? (int) ErpExpense::query()
                ->where('expense_date', '>=', $sinceDate)
                ->whereIn('category', ['ads', 'ads_meta', 'ads_tiktok', 'ads_shopee', 'marketing'])
                ->sum('amount')
            : 0;

        $apiAdsTotal = $tiktokSpend + $metaSpend + $shopeeAdsSpend;
        $totalAdSpend = $apiAdsTotal > 0 ? $apiAdsTotal : $manualAdsExpense;
        $blendedRoas = $totalAdSpend > 0 ? round($totalGrossRevenue / $totalAdSpend, 2) : 0.0;
        $adCostRatioPct = $totalGrossRevenue > 0 ? round(($totalAdSpend / $totalGrossRevenue) * 100, 1) : 0.0;

        return [
            'ok' => true,
            'days' => $days,
            'tiktok_ads_configured' => $this->isConfigured(),
            'meta_ads_configured' => $this->metaAdsConfigured(),
            'summary' => [
                'total_gross_revenue' => $totalGrossRevenue,
                'total_net_payout' => $totalNetPayout,
                'total_ad_spend' => $totalAdSpend,
                'tiktok_ads_spend' => $tiktokSpend,
                'tiktok_ads_roas' => $tiktokSpend > 0 ? round($tiktokAttrGmv / $tiktokSpend, 2) : 0.0,
                'meta_ads_spend' => $metaSpend,
                'meta_ads_roas' => $metaSpend > 0 ? round($metaAttrGmv / $metaSpend, 2) : 0.0,
                'shopee_ads_spend' => $shopeeAdsSpend,
                'manual_ads_expense' => $manualAdsExpense,
                'blended_roas' => $blendedRoas,
                'ad_cost_ratio_pct' => $adCostRatioPct,
                'net_after_ads' => $totalNetPayout - $totalAdSpend,
            ],
            'campaigns' => array_slice($campaigns, 0, 30),
        ];
    }

    private function metaAdsConfigured(): bool
    {
        try {
            return app(MetaAdsSyncService::class)->isConfigured();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Input manual catatan iklan TikTok/Shopee/Meta (berguna bila Advertiser API belum diaktifkan).
     *
     * @param  array<string, mixed>  $data
     */
    public function storeManualRecord(array $data): AdSpendRecord
    {
        $spend = max(0, (int) ($data['spend'] ?? 0));
        $gmv = max(0, (int) ($data['attributed_gmv'] ?? 0));

        return AdSpendRecord::query()->updateOrCreate(
            [
                'platform' => (string) $data['platform'],
                'campaign_id' => trim((string) ($data['campaign_id'] ?? ('manual-'.md5((string) $data['campaign_name'])))),
                'stat_date' => (string) $data['stat_date'],
            ],
            [
                'campaign_name' => mb_substr(trim((string) $data['campaign_name']), 0, 200),
                'spend' => $spend,
                'impressions' => max(0, (int) ($data['impressions'] ?? 0)),
                'clicks' => max(0, (int) ($data['clicks'] ?? 0)),
                'conversions' => max(0, (int) ($data['conversions'] ?? 0)),
                'attributed_gmv' => $gmv,
                'roas' => $spend > 0 ? round($gmv / $spend, 2) : 0.0,
            ],
        );
    }
}
