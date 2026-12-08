<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\CrmSetting;
use App\Models\LiveSession;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\LiveMonitorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TikTokLiveMinuteTest extends TestCase
{
    use RefreshDatabase;

    public function test_minute_story_reads_likes_from_interactions_group_and_sums_them(): void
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

        $start = now()->subHours(3)->startOfMinute();
        Http::fake([
            '*/analytics/202510/shop_lives/7714213814921333522/performance_per_minutes*' => Http::response(['code' => 0, 'data' => [
                'performance' => ['intervals' => [
                    [
                        'start_time' => $start->getTimestamp(),
                        'sales' => ['gmv' => ['amount' => '0'], 'items_sold' => 0, 'sku_orders' => 0],
                        'traffic' => ['viewers' => 12, 'views' => 30],
                        'interactions' => ['likes' => 120],
                        'conversion' => ['product_clicks' => 3],
                    ],
                    [
                        'start_time' => $start->copy()->addMinute()->getTimestamp(),
                        'sales' => ['gmv' => ['amount' => '99000'], 'items_sold' => 1, 'sku_orders' => 1],
                        'traffic' => ['viewers' => 18, 'views' => 25],
                        'interactions' => ['likes' => 80],
                        'conversion' => ['product_clicks' => 5],
                    ],
                ]],
                'next_page_token' => '',
            ]]),
        ]);

        $rows = app(TikTokShopAdapter::class)->fetchLiveMinutePerformance($channel, '7714213814921333522');

        $this->assertCount(2, $rows);
        $this->assertSame([120, 80], array_column($rows, 'likes_count'));
        $this->assertSame([12, 18], array_column($rows, 'current_viewers'));

        $session = LiveSession::query()->create([
            'platform' => 'tiktok',
            'external_id' => '7714213814921333522',
            'host_name' => 'junsoofficial',
            'started_at' => $start,
            'ended_at' => $start->copy()->addHour(),
            'is_live' => false,
            'source' => 'api',
            'likes_count' => 0,
        ]);

        app(LiveMonitorService::class)->storeStory($session, $rows);
        $session->refresh();

        $this->assertSame(200, (int) $session->likes_count);
        $this->assertSame(18, (int) $session->peak_viewers);
    }
}
