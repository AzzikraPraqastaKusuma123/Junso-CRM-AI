<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UserRole;
use App\Models\AdSpendRecord;
use App\Models\Channel;
use App\Models\CrmSetting;
use App\Models\ErpExpense;
use App\Models\User;
use App\Services\CrmSettingsService;
use App\Services\ErpReportService;
use App\Services\MetaAdsSyncService;
use App\Services\TikTokAdsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdSpendFinanceTest extends TestCase
{
    use RefreshDatabase;

    private function connectMeta(): void
    {
        app(CrmSettingsService::class)->update([
            'meta_app_id' => '123456789012345',
            'meta_app_secret' => 'meta_secret_super',
            'meta_ad_account_id' => '9876543210',
        ]);

        CrmSetting::set('meta_connection', Crypt::encryptString((string) json_encode([
            'user_token' => 'user_meta_token_live',
            'user_token_expires_at' => now()->addDays(40)->toIso8601String(),
            'pages' => [],
            'selected_page_id' => '',
        ])));
    }

    public function test_meta_ads_spend_is_saved_per_campaign_per_day_across_pages(): void
    {
        $this->connectMeta();
        $day = now('Asia/Jakarta')->toDateString();

        Http::fake([
            'https://graph.facebook.com/*act_9876543210/insights?after=HAL2*' => Http::response(['data' => [
                ['campaign_id' => 'C2', 'campaign_name' => 'Promo Serum', 'date_start' => $day, 'spend' => '50000', 'impressions' => '900', 'clicks' => '30', 'account_currency' => 'IDR'],
            ]]),
            'https://graph.facebook.com/*act_9876543210/insights*' => Http::response([
                'data' => [[
                    'campaign_id' => 'C1', 'campaign_name' => 'Awareness Toner', 'date_start' => $day,
                    'spend' => '125000.40', 'impressions' => '4000', 'clicks' => '120', 'account_currency' => 'IDR',
                    'actions' => [['action_type' => 'purchase', 'value' => '3'], ['action_type' => 'omni_purchase', 'value' => '3']],
                    'action_values' => [['action_type' => 'purchase', 'value' => '450000'], ['action_type' => 'omni_purchase', 'value' => '450000']],
                ]],
                'paging' => ['next' => 'https://graph.facebook.com/v27.0/act_9876543210/insights?after=HAL2'],
            ]),
        ]);

        $res = app(MetaAdsSyncService::class)->syncAdSpend(7);

        $this->assertTrue($res['ok'], $res['message']);
        $this->assertSame(2, $res['synced']);
        $c1 = AdSpendRecord::query()->where('platform', 'meta_ads')->where('campaign_id', 'C1')->firstOrFail();
        $this->assertSame(125000, $c1->spend);
        $this->assertSame(3, $c1->conversions);
        $this->assertSame(450000, $c1->attributed_gmv);
        $this->assertSame(3.6, $c1->roas);
        $this->assertDatabaseHas('ad_spend_records', ['platform' => 'meta_ads', 'campaign_id' => 'C2', 'spend' => 50000]);
    }

    public function test_meta_ads_in_foreign_currency_is_not_saved(): void
    {
        $this->connectMeta();

        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['data' => [
                ['campaign_id' => 'C1', 'date_start' => now()->toDateString(), 'spend' => '12.5', 'account_currency' => 'USD'],
            ]]),
        ]);

        $res = app(MetaAdsSyncService::class)->syncAdSpend(7);

        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('USD', $res['message']);
        $this->assertSame(0, AdSpendRecord::query()->count());
    }

    public function test_tiktok_ads_report_reads_every_page(): void
    {
        app(CrmSettingsService::class)->update([
            'tiktok_ads_advertiser_id' => '7000001',
            'tiktok_ads_access_token' => 'ads_token_live',
        ]);
        $day = now('Asia/Jakarta')->toDateString();

        Http::fake(function (Request $req) use ($day) {
            $page = (int) ($req->data()['page'] ?? 1);

            return Http::response(['code' => 0, 'message' => 'OK', 'data' => [
                'page_info' => ['page' => $page, 'total_page' => 2],
                'list' => [[
                    'dimensions' => ['campaign_id' => 'TT'.$page, 'stat_time_day' => $day.' 00:00:00'],
                    'metrics' => ['campaign_name' => 'GMV Max '.$page, 'spend' => '20000', 'complete_payment_roas' => '4'],
                ]],
            ]]);
        });

        $res = app(TikTokAdsService::class)->syncCampaignMetrics(7);

        $this->assertTrue($res['ok'], $res['message']);
        $this->assertSame(2, $res['synced']);
        $this->assertDatabaseHas('ad_spend_records', ['platform' => 'tiktok_ads', 'campaign_id' => 'TT2', 'spend' => 20000]);
    }

    public function test_finance_profit_subtracts_ad_spend_without_double_counting_manual_entries(): void
    {
        $owner = User::query()->create([
            'name' => 'Owner Uji', 'email' => 'owner-iklan@junso.id', 'role' => UserRole::Owner,
            'password' => 'Rahasia1234', 'is_active' => true,
        ]);
        $tiktok = Channel::query()->create([
            'code' => ChannelCode::TikTok->value, 'name' => 'TikTok Shop', 'mode' => 'live', 'is_active' => true,
        ]);
        $today = now('Asia/Jakarta')->toDateString();
        $yesterday = now('Asia/Jakarta')->subDay()->toDateString();

        AdSpendRecord::query()->create(['platform' => 'tiktok_ads', 'campaign_id' => 'TT1', 'campaign_name' => 'GMV Max', 'stat_date' => $today, 'spend' => 200000]);
        AdSpendRecord::query()->create(['platform' => 'meta_ads', 'campaign_id' => 'M1', 'campaign_name' => 'Awareness', 'stat_date' => $today, 'spend' => 100000]);

        // Catatan manual iklan TikTok di hari yang sama dengan data API: tidak dihitung lagi.
        ErpExpense::query()->create(['expense_date' => $today, 'category' => 'ads_tiktok', 'title' => 'Iklan TikTok manual', 'amount' => 200000, 'created_by' => $owner->id]);
        // Catatan manual iklan TikTok di hari tanpa data API, dan biaya lain: tetap dihitung.
        ErpExpense::query()->create(['expense_date' => $yesterday, 'category' => 'ads_tiktok', 'title' => 'Iklan TikTok kemarin', 'amount' => 75000, 'created_by' => $owner->id]);
        ErpExpense::query()->create(['expense_date' => $today, 'category' => 'operational', 'title' => 'Gaji', 'amount' => 50000, 'created_by' => $owner->id]);

        $summary = app(ErpReportService::class)->buildSummary();

        $this->assertSame(300000, $summary['kpis']['ad_spend_total']);
        $this->assertSame(425000, $summary['kpis']['expenses_total']);
        $this->assertSame(-425000, $summary['kpis']['net_profit']);

        $breakdown = collect($summary['expenseBreakdown'])->pluck('total', 'category');
        $this->assertSame(275000, $breakdown['ads_tiktok']);
        $this->assertSame(100000, $breakdown['ads_meta']);

        $tiktokRow = collect($summary['channelProfitability'])->firstWhere('channel_id', $tiktok->id);
        $this->assertSame(200000, $tiktokRow['direct_expenses']);
    }
}
