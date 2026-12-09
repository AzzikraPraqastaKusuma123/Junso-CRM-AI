<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\ContentPost;
use App\Models\CrmSetting;
use App\Models\LiveSession;
use App\Models\LiveSessionSnapshot;
use App\Models\OmnichannelOrder;
use App\Models\SyncLog;
use App\Models\SystemAlert;
use App\Models\User;
use App\Services\Channels\ShopeeAdapter;
use App\Services\CrmSettingsService;
use App\Services\ShopeeContentLiveService;
use App\Services\ShopeeFinanceSyncService;
use App\Services\ShopeeHealthMonitorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ShopeeFullIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function createConfiguredShopeeChannel(): Channel
    {
        app(CrmSettingsService::class)->update([
            'shopee_partner_id' => '2001234',
            'shopee_partner_key' => 'shpk_test_secret_key',
        ]);

        return Channel::query()->create([
            'code' => ChannelCode::Shopee->value,
            'name' => 'Shopee',
            'mode' => 'live',
            'is_active' => true,
            'external_shop_id' => '99887766',
            'access_token' => 'shopee_live_access_token',
            'refresh_token' => 'shopee_live_refresh_token',
            'token_expires_at' => now()->addHours(3),
        ]);
    }

    public function test_shopee_finance_sync_pulls_official_escrow_fees_and_handles_cancelled_orders(): void
    {
        $channel = $this->createConfiguredShopeeChannel();

        $paid = OmnichannelOrder::query()->create([
            'channel_id' => $channel->id,
            'external_order_id' => '261208ABC111',
            'order_number' => '261208ABC111',
            'buyer_name' => 'Alya Shopee',
            'status_unified' => UnifiedOrderStatus::Completed,
            'status_raw' => 'COMPLETED',
            'subtotal' => 250000,
            'gross_amount' => 250000,
            'platform_fee' => 0,
            'net_payout' => 250000,
            'fee_source' => 'pending',
            'ordered_at' => now()->subDays(2),
        ]);

        $cancelled = OmnichannelOrder::query()->create([
            'channel_id' => $channel->id,
            'external_order_id' => '261208CANCEL2',
            'order_number' => '261208CANCEL2',
            'buyer_name' => 'Budi Shopee',
            'status_unified' => UnifiedOrderStatus::Cancelled,
            'status_raw' => 'CANCELLED',
            'subtotal' => 150000,
            'gross_amount' => 150000,
            'platform_fee' => 0,
            'net_payout' => 0,
            'fee_source' => 'pending',
            'ordered_at' => now()->subDays(1),
        ]);

        Http::fake([
            'partner.shopeemobile.com/api/v2/payment/get_escrow_detail_batch*' => Http::response([
                'error' => '',
                'response' => [[
                    'escrow_detail' => [
                        'order_sn' => '261208ABC111',
                        'order_income' => [
                            'escrow_amount' => 218500,
                            'commission_fee' => 15000,
                            'service_fee' => 12500,
                            'seller_transaction_fee' => 4000,
                            'order_ams_commission_fee' => 0,
                        ],
                    ],
                ]],
            ]),
        ]);

        $res = app(ShopeeFinanceSyncService::class)->sync(90, 50);

        $this->assertTrue($res['ok']);
        $this->assertSame(1, $res['settled']);
        $this->assertSame(0, $res['errors']);

        $paid->refresh();
        $cancelled->refresh();

        $this->assertSame('shopee_escrow', $paid->fee_source);
        $this->assertSame(31500, $paid->platform_fee);
        $this->assertSame(218500, $paid->net_payout);
        $this->assertSame('none', $cancelled->fee_source);
        $this->assertSame(0, $cancelled->net_payout);

        $log = SyncLog::query()->where('topic', 'finance.shopee_escrow')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame('inbound', $log->direction);
        $this->assertSame('success', $log->status);
        $this->assertNotNull($log->created_at);
    }

    public function test_shopee_health_monitor_reports_open_returns_and_resolves_when_clear(): void
    {
        $channel = $this->createConfiguredShopeeChannel();

        Http::fake([
            'partner.shopeemobile.com/api/v2/account_health/get_shop_performance*' => Http::sequence()
                ->push([
                    'error' => '',
                    'response' => [
                        'overall_performance' => ['rating' => 2],
                        'metric_list' => [
                            ['metric_id' => 1, 'metric_name' => 'Late Shipment Rate', 'current_period' => 6.5, 'target' => 5.0, 'unit' => '%'],
                        ],
                    ],
                ])
                ->push([
                    'error' => '',
                    'response' => [
                        'overall_performance' => ['rating' => 4],
                        'metric_list' => [],
                    ],
                ]),
            'partner.shopeemobile.com/api/v2/returns/get_return_list*' => Http::sequence()
                ->push([
                    'error' => '',
                    'response' => [
                        'more' => false,
                        'return' => [[
                            'return_sn' => 'RET9001',
                            'order_sn' => '261208ABC111',
                            'status' => 'REQUESTED',
                            'reason' => 'DAMAGED_ITEM',
                            'refund_amount' => 120000,
                            'create_time' => now()->subHours(2)->timestamp,
                        ]],
                    ],
                ])
                ->push([
                    'error' => '',
                    'response' => ['more' => false, 'return' => []],
                ]),
        ]);

        $svc = app(ShopeeHealthMonitorService::class);
        $first = $svc->sync($channel);

        $this->assertTrue($first['ok']);
        $this->assertSame(2, $first['rating']);
        $this->assertSame(1, $first['open_returns_count']);
        $this->assertSame(1, SystemAlert::query()->open()->where('code', 'shopee.returns_pending')->count());
        $this->assertSame(1, SystemAlert::query()->open()->where('code', 'shopee.account_health_warning')->count());

        // Saat kedua masalah beres, kedua alert otomatis pulih.
        $second = $svc->sync($channel->fresh());
        $this->assertTrue($second['ok']);
        $this->assertSame(4, $second['rating']);
        $this->assertSame(0, $second['open_returns_count']);
        $this->assertSame(0, SystemAlert::query()->open()->where('code', 'shopee.returns_pending')->count());
        $this->assertSame(0, SystemAlert::query()->open()->where('code', 'shopee.account_health_warning')->count());
    }

    public function test_shopee_video_sync_upserts_real_videos_into_content_posts(): void
    {
        app(CrmSettingsService::class)->update([
            'shopee_video_partner_id' => '3001111',
            'shopee_video_partner_key' => 'shpk_video_secret',
        ]);
        CrmSetting::set('shopee_video_tokens', Crypt::encryptString((string) json_encode([
            'access_token' => 'vid_access_tok',
            'refresh_token' => 'vid_refresh_tok',
            'shop_id' => '99887766',
            'expires_at' => now()->addHours(2)->toIso8601String(),
            'refresh_expires_at' => now()->addDays(25)->toIso8601String(),
        ])));

        Http::fake([
            'partner.shopeemobile.com/api/v2/video/get_video_list*' => Http::response([
                'error' => '',
                'response' => [
                    'has_more' => false,
                    'video_list' => [[
                        'video_id' => 'SHPVID8801',
                        'title' => 'Review Serum Junso Ceramide',
                        'share_url' => 'https://id.shp.ee/v/8801',
                        'post_time' => now()->subDay()->timestamp,
                        'duration' => 35,
                        'views' => 4200,
                        'likes' => 195,
                        'comments' => 12,
                        'shares' => 28,
                        'orders' => 9,
                        'gmv' => 1350000,
                    ]],
                ],
            ]),
        ]);

        $res = app(ShopeeContentLiveService::class)->syncVideos();
        $this->assertTrue($res['ok']);
        $this->assertSame(1, $res['synced']);
        $this->assertSame(1, $res['created']);

        $post = ContentPost::query()->where('platform', 'shopee')->where('external_id', 'SHPVID8801')->first();
        $this->assertNotNull($post);
        $this->assertSame(4200, $post->views);
        $this->assertSame(195, $post->likes);
        $this->assertSame(9, $post->orders_count);
        $this->assertSame(1350000, $post->gmv);
        $this->assertSame('shopee', $post->source);
    }

    public function test_shopee_live_sync_uses_user_type_hmac_and_saves_session_and_snapshot(): void
    {
        app(CrmSettingsService::class)->update([
            'shopee_live_partner_id' => '4002222',
            'shopee_live_partner_key' => 'shpk_live_secret',
        ]);
        CrmSetting::set('shopee_live_tokens', Crypt::encryptString((string) json_encode([
            'access_token' => 'live_user_tok',
            'refresh_token' => 'live_user_refresh',
            'user_id' => '55443322',
            'expires_at' => now()->addHours(2)->toIso8601String(),
            'refresh_expires_at' => now()->addDays(25)->toIso8601String(),
        ])));

        Http::fake([
            'partner.shopeemobile.com/api/v2/livestream/get_session_detail*' => Http::response([
                'error' => '',
                'response' => [
                    'session_id' => 778899,
                    'status' => 1,
                    'title' => 'Flash Sale Skincare Junso Malam',
                    'host_name' => 'Host Junso',
                    'start_time' => now()->subMinutes(20)->timestamp,
                    'share_url' => 'https://live.shopee.co.id/share?session=778899',
                ],
            ]),
            'partner.shopeemobile.com/api/v2/livestream/get_session_metric*' => Http::response([
                'error' => '',
                'response' => [
                    'ccu' => 84,
                    'pcu' => 142,
                    'views' => 2150,
                    'likes' => 630,
                    'comments' => 45,
                    'shares' => 18,
                    'placed_order' => 12,
                    'placed_gmv' => 1920000,
                ],
            ]),
            'partner.shopeemobile.com/api/v2/livestream/get_recent_item_list*' => Http::response([
                'error' => '',
                'response' => ['list' => [['item_id' => 1], ['item_id' => 2]]],
            ]),
        ]);

        $res = app(ShopeeContentLiveService::class)->syncLiveSession(778899, true);

        $this->assertTrue($res['ok']);
        $this->assertTrue($res['is_live']);
        $this->assertSame(84, $res['viewers']);
        $this->assertSame(2150, $res['views']);

        // Pastikan parameter query memakai user_id (User-type API) dan signature HMAC sesuai dokumentasi Shopee.
        Http::assertSent(function (Request $req): bool {
            if (! str_contains($req->url(), '/api/v2/livestream/get_session_metric')) {
                return false;
            }
            parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);
            $expectedSign = hash_hmac(
                'sha256',
                '4002222/api/v2/livestream/get_session_metric'.($q['timestamp'] ?? '').'live_user_tok55443322',
                'shpk_live_secret'
            );

            return ($q['user_id'] ?? '') === '55443322'
                && ! isset($q['shop_id'])
                && hash_equals($expectedSign, (string) ($q['sign'] ?? ''));
        });

        $session = LiveSession::query()->where('platform', 'shopee')->where('external_id', '778899')->first();
        $this->assertNotNull($session);
        $this->assertTrue($session->is_live);
        $this->assertSame(84, $session->current_viewers);
        $this->assertSame(2, $session->products_pinned);
        $this->assertSame(1, LiveSessionSnapshot::query()->where('live_session_id', $session->id)->count());
        $this->assertSame('778899', CrmSetting::get('shopee_live_active_session_id'));
    }

    public function test_live_content_connection_health_check_enforces_strict_rbac(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Administrator->value, 'is_active' => true]);
        $owner = User::factory()->create(['role' => UserRole::Owner->value, 'is_active' => true]);
        $karyawan = User::factory()->create(['role' => UserRole::Karyawan->value, 'is_active' => true]);

        // Administrator: 200 OK & menerima action_url perbaikan.
        $adminResp = $this->actingAs($admin)->postJson('/live/check-connections');
        $adminResp->assertOk()->assertJsonPath('ok', true);
        $adminConnections = $adminResp->json('connections');
        $this->assertCount(5, $adminConnections);
        $this->assertNotNull(collect($adminConnections)->firstWhere('key', 'shopee_shop')['action_url']);

        // Owner: 200 OK tetapi seluruh action_url khusus Admin wajib null (defense-in-depth RBAC).
        $ownerResp = $this->actingAs($owner)->postJson('/live/check-connections');
        $ownerResp->assertOk();
        foreach ($ownerResp->json('connections') as $item) {
            $this->assertNull($item['action_url']);
        }

        // Karyawan: dilarang (403 Forbidden).
        $this->actingAs($karyawan)->postJson('/live/check-connections')->assertForbidden();
        $this->actingAs($karyawan)->post('/live/shopee-session', ['session_id' => 123])->assertForbidden();
    }

    public function test_shopee_settings_saves_video_and_live_partner_keys_securely(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Administrator->value, 'is_active' => true]);

        $this->actingAs($admin)->put('/settings', [
            'shopee_partner_id' => '2001234',
            'shopee_partner_key' => 'shpk_shop_key',
            'shopee_env' => 'production',
            'shopee_video_partner_id' => '3001111',
            'shopee_video_partner_key' => 'shpk_video_key',
            'shopee_live_partner_id' => '4002222',
            'shopee_live_partner_key' => 'shpk_live_key',
            'tiktok_env' => 'production',
            'ai_provider' => 'local',
            'auto_sync_stock' => true,
        ])->assertRedirect();

        $display = app(CrmSettingsService::class)->forDisplay();
        $this->assertSame('3001111', $display['settings']['shopee_video_partner_id']);
        $this->assertSame('4002222', $display['settings']['shopee_live_partner_id']);
        // Rahasia tidak pernah dikirim kembali ke browser.
        $this->assertSame('', $display['settings']['shopee_video_partner_key']);
        $this->assertSame('', $display['settings']['shopee_live_partner_key']);
        $this->assertTrue($display['secrets_set']['shopee_video_partner_key']);
        $this->assertTrue($display['secrets_set']['shopee_live_partner_key']);

        $media = app(ShopeeContentLiveService::class);
        $this->assertTrue($media->isVideoConfigured());
        $this->assertTrue($media->isLiveConfigured());
        $this->assertFalse($media->isVideoConnected());
        $this->assertFalse($media->isLiveConnected());
    }

    public function test_shopee_orders_backfill_chunks_ranges_over_14_days(): void
    {
        $channel = $this->createConfiguredShopeeChannel();

        Http::fake([
            'partner.shopeemobile.com/api/v2/order/get_order_list*' => Http::sequence()
                ->push(['error' => '', 'response' => ['order_list' => [['order_sn' => 'W1_ORD']], 'more' => false]])
                ->push(['error' => '', 'response' => ['order_list' => [['order_sn' => 'W2_ORD']], 'more' => false]])
                ->push(['error' => '', 'response' => ['order_list' => [], 'more' => false]]),
            'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
                'error' => '',
                'response' => [
                    'order_list' => [
                        ['order_sn' => 'W1_ORD', 'order_status' => 'COMPLETED', 'total_amount' => 110000, 'item_list' => []],
                        ['order_sn' => 'W2_ORD', 'order_status' => 'COMPLETED', 'total_amount' => 220000, 'item_list' => []],
                    ],
                ],
            ]),
        ]);

        $orders = app(ShopeeAdapter::class)->fetchOrders($channel, now()->subDays(30));

        $this->assertCount(2, $orders);
        $this->assertSame(['W1_ORD', 'W2_ORD'], array_column($orders, 'external_order_id'));
    }
}
