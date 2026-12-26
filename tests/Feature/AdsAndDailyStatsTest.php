<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UserRole;
use App\Models\AdSpendRecord;
use App\Models\Channel;
use App\Models\CrmSetting;
use App\Models\TikTokShopDailyStat;
use App\Models\User;
use App\Services\Assistant\AiResultsReader;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\ShopeeAdsSyncService;
use App\Services\TikTokShopDailyStatsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Data iklan Shopee masuk ke tabel biaya iklan, ringkasan harian TikTok Shop tersimpan,
 * dan keduanya bisa dibaca Asisten AI tanpa angka uang untuk Karyawan.
 */
class AdsAndDailyStatsTest extends TestCase
{
    use RefreshDatabase;

    private function shopeeChannel(): Channel
    {
        CrmSetting::set('shopee_partner_id', '2001234');
        CrmSetting::set('shopee_partner_key', 'sp_secret');

        return Channel::query()->create([
            'code' => ChannelCode::Shopee->value,
            'name' => 'Shopee',
            'external_shop_id' => '998877',
            'access_token' => 'sp_tok',
            'token_expires_at' => now()->addDays(3),
            'mode' => 'live',
            'is_active' => true,
        ]);
    }

    public function test_iklan_shopee_tersimpan_per_hari_dengan_format_tanggal_shopee(): void
    {
        $this->shopeeChannel();
        Http::fake(['*/api/v2/ads/get_all_cpc_ads_daily_performance*' => Http::response([
            'error' => '',
            'message' => '',
            'response' => [
                ['date' => '23-12-2026', 'impression' => 1200, 'clicks' => 60, 'expense' => 50000, 'broad_gmv' => 200000, 'broad_order' => 4, 'direct_gmv' => 150000],
                ['date' => '24-12-2026', 'impression' => 800, 'clicks' => 20, 'expense' => 0, 'broad_gmv' => 0, 'broad_order' => 0],
            ],
        ])]);

        $res = app(ShopeeAdsSyncService::class)->syncAdSpend(7);

        $this->assertTrue($res['ok'], $res['message']);
        $this->assertSame(2, AdSpendRecord::query()->where('platform', 'shopee_ads')->count());
        $row = AdSpendRecord::query()->where('platform', 'shopee_ads')->whereDate('stat_date', '2026-12-23')->first();
        $this->assertSame(50000, $row->spend);
        $this->assertSame(200000, $row->attributed_gmv);
        $this->assertSame(4.0, $row->roas);
        Http::assertSent(fn ($req) => str_contains($req->url(), 'start_date=') && preg_match('/end_date=\d{2}-\d{2}-\d{4}/', $req->url()) === 1);
    }

    public function test_iklan_shopee_dilewati_bila_toko_belum_tersambung_dan_error_tidak_dianggap_nol(): void
    {
        $this->assertFalse(app(ShopeeAdsSyncService::class)->syncAdSpend()['ok']);

        $this->shopeeChannel();
        Http::fake(['*/api/v2/ads/*' => Http::response(['error' => 'ads.permission_denied', 'message' => 'no permission'])]);
        $res = app(ShopeeAdsSyncService::class)->syncAdSpend();
        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('no permission', $res['message']);
        $this->assertSame(0, AdSpendRecord::query()->count());
    }

    public function test_rentang_panjang_dipecah_maksimal_30_hari(): void
    {
        $this->shopeeChannel();
        Http::fake(['*/api/v2/ads/*' => Http::response(['error' => '', 'response' => []])]);

        app(ShopeeAdsSyncService::class)->syncAdSpend(61);

        Http::assertSentCount(3);
    }

    public function test_ringkasan_harian_tiktok_mengisi_30_hari_saat_kosong_lalu_3_hari(): void
    {
        $channel = Channel::query()->create(['code' => ChannelCode::TikTok->value, 'name' => 'TikTok Shop', 'external_shop_id' => '1', 'access_token' => 't', 'mode' => 'live', 'is_active' => true]);
        $this->mock(TikTokShopAdapter::class, function ($mock): void {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('fetchShopPerformance')->andReturn([
                'ok' => true,
                'current' => [
                    'impressions' => 1000, 'page_views' => 50, 'avg_daily_visitors' => 30, 'buyers' => 2, 'orders' => 2, 'units_sold' => 3,
                    'gmv' => 150000, 'refunds_amount' => 0, 'cancellations_and_returns' => 0, 'ctr_pct' => 5.0, 'conversion_pct' => 4.0,
                    'gmv_by_source' => ['LIVE' => 100000, 'VIDEO' => 50000, 'PRODUCT_CARD' => 0],
                    'views_by_source' => ['LIVE' => 20, 'VIDEO' => 30, 'PRODUCT_CARD' => 0],
                ],
            ]);
        });

        $service = app(TikTokShopDailyStatsService::class);
        $this->assertSame(30, $service->sync(3)['saved']);
        $this->assertSame(3, $service->sync(3)['saved']);
        $this->assertSame(30, TikTokShopDailyStat::query()->count());
        $this->assertSame(100000, (int) TikTokShopDailyStat::query()->first()->gmv_live);

        $summary = $service->summary(14);
        $this->assertSame(14, $summary['total']['hari_terisi']);
        $this->assertSame(28, $summary['total']['pesanan']);
        $this->assertSame(0.0, $summary['perubahan_persen']['pesanan']);
        $this->assertNotNull($channel);
    }

    public function test_asisten_membaca_ringkasan_harian_dan_biaya_iklan_tanpa_uang_untuk_karyawan(): void
    {
        TikTokShopDailyStat::query()->create(['stat_date' => now('Asia/Jakarta')->subDays(2)->toDateString(), 'orders' => 5, 'gmv' => 500000, 'gmv_live' => 300000]);
        AdSpendRecord::query()->create(['platform' => 'shopee_ads', 'campaign_id' => 'shop_cpc', 'campaign_name' => 'x', 'stat_date' => now('Asia/Jakarta')->subDay()->toDateString(), 'spend' => 40000, 'attributed_gmv' => 120000, 'clicks' => 10, 'impressions' => 400]);

        $owner = User::factory()->create(['role' => UserRole::Owner->value]);
        $karyawan = User::factory()->create(['role' => UserRole::Karyawan->value]);
        $reader = app(AiResultsReader::class);

        $o = $reader->read($owner, 'ringkasan_harian_tiktok_shop', 14);
        $this->assertTrue($o['tersedia']);
        $this->assertSame(500000, $o['data']['total']['gmv']);
        $ads = $reader->read($owner, 'biaya_iklan', 14);
        $shopee = collect($ads['data']['per_platform'])->firstWhere('platform', 'Shopee Ads');
        $this->assertSame(40000, $shopee['biaya_iklan']);
        $this->assertSame(3.0, $shopee['roas']);

        foreach (['ringkasan_harian_tiktok_shop', 'biaya_iklan'] as $source) {
            $k = $reader->read($karyawan, $source, 14);
            $keys = implode(',', array_keys(Arr::dot($k['data'])));
            $this->assertDoesNotMatchRegularExpression('/gmv|biaya/i', $keys, $source);
        }
        $this->assertSame(5, $reader->read($karyawan, 'ringkasan_harian_tiktok_shop', 14)['data']['total']['pesanan']);
    }
}
