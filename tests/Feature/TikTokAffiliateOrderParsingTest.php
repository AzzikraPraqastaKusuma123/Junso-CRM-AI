<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\CrmSetting;
use App\Services\Channels\TikTokShopAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TikTokAffiliateOrderParsingTest extends TestCase
{
    use RefreshDatabase;

    public function test_affiliate_orders_use_sku_settlement_status_and_hundredths_of_percent_rates(): void
    {
        CrmSetting::set('tiktok_app_key', 'k_test');
        CrmSetting::set('tiktok_app_secret', 's_test');
        $channel = Channel::query()->create([
            'code' => ChannelCode::TikTok->value,
            'name' => 'TikTok Shop',
            'external_shop_id' => '749001122',
            'mode' => 'live',
            'credentials' => ['shop_cipher' => 'CIPHER'],
            'access_token' => 'tok',
            'token_expires_at' => now()->addDays(5),
            'is_active' => true,
        ]);

        Http::fake([
            '*/affiliate_seller/202410/orders/search*' => Http::response(['code' => 0, 'data' => [
                'orders' => [[
                    'id' => '579125529499110202',
                    'create_time' => now()->subDay()->getTimestamp(),
                    'skus' => [
                        [
                            'sku_id' => 'SKU-A',
                            'settlement_status' => 'To-SETTLE',
                            'creator_username' => 'zelin1611',
                            'content_type' => 'VIDEO',
                            'commission_rate' => '1550',
                            'estimated_commission_base' => ['amount' => '100000', 'currency' => 'IDR'],
                            'estimated_paid_commission' => ['amount' => '15500', 'currency' => 'IDR'],
                        ],
                        [
                            'sku_id' => 'SKU-B',
                            'settlement_status' => 'INELIGIBLE',
                            'creator_username' => 'zelin1611',
                            'commission_rate' => '10',
                            'estimated_commission_base' => ['amount' => '50000', 'currency' => 'IDR'],
                        ],
                    ],
                ]],
                'next_page_token' => '',
            ]]),
        ]);

        $res = app(TikTokShopAdapter::class)->fetchAffiliateOrders($channel, now()->subDays(7));

        $this->assertTrue($res['ok']);
        $rows = collect($res['orders'])->keyBy('external_line_id');
        $this->assertSame('TO_SETTLE', $rows['SKU-A']['order_status']);
        $this->assertSame(1550, $rows['SKU-A']['commission_rate_bps']);
        $this->assertSame(15500, $rows['SKU-A']['estimated_commission']);
        $this->assertSame('INELIGIBLE', $rows['SKU-B']['order_status']);
        // "10" = 0,10% (bukan 10%).
        $this->assertSame(10, $rows['SKU-B']['commission_rate_bps']);
    }
}
