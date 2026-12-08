<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\CrmSetting;
use App\Services\Channels\TikTokShopAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TikTokVideoDetailTest extends TestCase
{
    use RefreshDatabase;

    private function channel(): Channel
    {
        CrmSetting::set('tiktok_app_key', 'k_test');
        CrmSetting::set('tiktok_app_secret', 's_test');

        return Channel::query()->create([
            'code' => ChannelCode::TikTok->value,
            'name' => 'TikTok Shop',
            'external_shop_id' => '749001122',
            'mode' => 'live',
            'credentials' => ['shop_cipher' => 'CIPHER'],
            'access_token' => 'tok',
            'token_expires_at' => now()->addDays(5),
            'is_active' => true,
        ]);
    }

    public function test_video_detail_uses_batch_endpoint_with_real_title_url_and_product_units(): void
    {
        $channel = $this->channel();

        Http::fake([
            '*/analytics/202609/shop_videos/batch_performance*' => Http::response(['code' => 0, 'data' => ['videos' => [[
                'performance' => ['intervals' => [[
                    'traffic' => ['views' => 900, 'likes' => 40, 'comments' => 6, 'shares' => 2],
                    'sales' => ['overall' => ['product_clicks' => 33, 'items_sold' => 4, 'gmv' => ['amount' => '396000.00', 'currency' => 'IDR']]],
                ]]],
                'video' => ['id' => '7712051368801946898', 'title' => 'Rutinitas pagi JUNSO', 'username' => 'junsoofficial'],
            ]]]]),
            '*/analytics/202509/shop_videos/7712051368801946898/products/performance*' => Http::response(['code' => 0, 'data' => ['products' => [
                ['id' => '1729000000001', 'name' => 'Facial Wash', 'units_sold' => 4],
                ['id' => '1729000000002', 'name' => 'Toner', 'units_sold' => 0],
            ]]]),
        ]);

        $detail = app(TikTokShopAdapter::class)->fetchVideoDetail($channel, '7712051368801946898');

        $this->assertTrue($detail['ok']);
        $this->assertSame(900, $detail['views']);
        $this->assertSame(40, $detail['likes']);
        $this->assertSame(33, $detail['product_clicks']);
        $this->assertSame(4, $detail['units_sold']);
        $this->assertSame(396000, $detail['gmv']);
        $this->assertSame('Rutinitas pagi JUNSO', $detail['title']);
        $this->assertSame('https://www.tiktok.com/@junsoofficial/video/7712051368801946898', $detail['url']);
        $this->assertSame([['sku' => '', 'external_product_id' => '1729000000001', 'units' => 4]], $detail['products']);

        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'batch_performance')
            && str_contains(urldecode($r->url()), 'video_ids=[7712051368801946898]'));
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), '/analytics/202509/shop_videos/7712051368801946898/performance'));
    }

    public function test_video_detail_reports_not_ok_for_unknown_video(): void
    {
        $channel = $this->channel();

        Http::fake([
            '*/analytics/202609/shop_videos/batch_performance*' => Http::response(['code' => 0, 'data' => ['videos' => [[
                'error' => ['code' => 'VIDEO_NOT_FOUND', 'message' => 'video not found'],
                'video_id' => '7643783137553550612',
            ]]]]),
        ]);

        $detail = app(TikTokShopAdapter::class)->fetchVideoDetail($channel, '7643783137553550612');
        $this->assertFalse($detail['ok']);
        Http::assertSentCount(1);
    }
}
