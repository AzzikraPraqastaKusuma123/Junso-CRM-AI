<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\CrmSetting;
use App\Models\LiveSession;
use App\Models\LiveSessionSnapshot;
use App\Models\User;
use App\Services\CrmSettingsService;
use App\Services\OmnichannelSyncService;
use App\Services\ShopeeContentLiveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Menguji penarikan metrik resmi TikTok Shop LIVE (202609, 202612 traffic_performance,
 * 202512 products_performance, 202510 performance_per_minutes), Shopee Open Platform v2
 * (get_session_detail, get_session_metric, get_session_item_metric), serta endpoint
 * detail sesi + analisis AI pemasaran per sesi dengan isolasi RBAC ketat.
 */
class OfficialLiveInsightUpgradeTest extends TestCase
{
    use RefreshDatabase;

    public function test_tiktok_live_sync_pulls_official_funnel_traffic_products_and_fixes_usd_currency_to_idr(): void
    {
        CrmSetting::set('tiktok_app_key', 'k_live_test');
        CrmSetting::set('tiktok_app_secret', 's_live_test');

        $channel = Channel::query()->create([
            'code' => ChannelCode::TikTok->value,
            'name' => 'TikTok Shop',
            'external_shop_id' => '749001122',
            'mode' => 'live',
            'credentials' => ['shop_cipher' => 'CIPHER_ID'],
            'access_token' => 'tok_live',
            'token_expires_at' => now()->addDays(5),
            'is_active' => true,
        ]);

        $started = now('Asia/Jakarta')->subHours(4);
        $ended = $started->copy()->addHours(2);

        Http::fake([
            '*/analytics/202609/shop_lives/performance*' => Http::response([
                'code' => 0,
                'data' => [
                    'live_stream_sessions' => [[
                        'id' => '7720520543862033172',
                        'title' => 'PRECISION SKINCARE FOR MEN',
                        'start_time' => $started->format('Y-m-d H:i:s'),
                        'end_time' => $ended->format('Y-m-d H:i:s'),
                        'creator' => [
                            'nick_name' => 'JUNSO STORE',
                            'user_name' => 'junsoofficial',
                        ],
                        'traffic' => [
                            'impressions' => 1336,
                            'tap_through_rate' => '0.2088',
                            'viewers' => 229,
                            'acu' => 3,
                            'pcu' => 8,
                            'avg_viewing_duration' => 96,
                            'over_1m_views' => 31,
                            'over_1m_live_viewing_rate' => '0.1111',
                            'product_impressions' => 389,
                            'product_clicks' => 13,
                            'products_added' => 10,
                            'live_ctr' => '0.0466',
                            'ctor' => '0.1538',
                            'ctor_sku_order' => '0.2308',
                            'order_rate_sku_orders' => '0.0108',
                        ],
                        'interaction_performance' => [
                            'likes' => 14898,
                            'comments' => 26,
                            'comment_rate' => '0.1044',
                            'shares' => 49,
                            'new_followers' => 1,
                        ],
                        // Simulasi perilaku nyata TikTok 202609 yang mengembalikan USD meski currency=LOCAL
                        'sales_performance' => [
                            'live_gmv' => ['amount' => '66.00', 'currency' => 'USD'],
                            'live_attributed_gmv' => ['amount' => '66.00', 'currency' => 'USD'],
                            'live_attributed_orders' => 2,
                            'created_sku_orders' => 3,
                            'live_attributed_sku_orders' => 3,
                            'live_attributed_items_sold' => 3,
                            'attributed_customers' => 1,
                            'payment_rate' => '1.0000',
                        ],
                    ]],
                    'next_page_token' => '',
                ],
            ]),
            '*/analytics/202512/shop/7720520543862033172/products_performance*' => Http::response([
                'code' => 0,
                'data' => [
                    'products' => [
                        [
                            'id' => '1738755737885968167',
                            'name' => 'Junso - Christmas Packages',
                            'sales' => [
                                'direct_gmv' => ['amount' => '548430.00', 'currency' => 'IDR'],
                                'avg_price' => ['amount' => '548430.00', 'currency' => 'IDR'],
                                'main_orders' => 1,
                                'sku_orders' => 1,
                                'created_sku_orders' => 1,
                                'items_sold' => 1,
                                'customers' => 1,
                                'payment_rate' => '1.00',
                            ],
                            'traffic' => [
                                'product_impressions' => 164,
                                'produt_clicks' => 4, // typo resmi API TikTok
                                'add_to_cart_count' => 1,
                                'ctr' => '0.02',
                                'click_to_order_rate' => ['main_order_ctor' => '0.25', 'sku_order_ctor' => '0.25'],
                                'gpm' => ['watch_gpm' => '1965698'],
                            ],
                        ],
                        [
                            'id' => '1734839973084890919',
                            'name' => 'Junso Sun Shield Spray 50ml',
                            'sales' => [
                                'direct_gmv' => ['amount' => '663000.00', 'currency' => 'IDR'],
                                'avg_price' => ['amount' => '331500.00', 'currency' => 'IDR'],
                                'main_orders' => 1,
                                'sku_orders' => 2,
                                'created_sku_orders' => 2,
                                'items_sold' => 2,
                                'customers' => 1,
                                'payment_rate' => '1.00',
                            ],
                            'traffic' => [
                                'product_impressions' => 74,
                                'produt_clicks' => 9,
                                'add_to_cart_count' => 2,
                                'ctr' => '0.12',
                                'click_to_order_rate' => ['main_order_ctor' => '0.50', 'sku_order_ctor' => '0.50'],
                                'gpm' => ['watch_gpm' => '2376344'],
                            ],
                        ],
                    ],
                ],
            ]),
            '*/analytics/202612/shop_lives/7720520543862033172/traffic_performance*' => Http::response([
                'code' => 0,
                'data' => [
                    'summary_sources' => [
                        [
                            'traffic_source_code' => 'FOR_YOU_FEED',
                            'traffic_source_name' => 'For You Feed',
                            'impressions' => 1054,
                            'views' => 166,
                            'enter_room_rate' => '0.1575',
                            'product_click_rate' => '0.0201',
                            'ctor_sku_order' => '0.0000',
                            'live_attributed_gmv' => ['amount' => '0', 'currency' => 'USD'],
                        ],
                        [
                            'traffic_source_code' => 'LIVE_FEED',
                            'traffic_source_name' => 'LIVE feed',
                            'impressions' => 44,
                            'views' => 36,
                            'enter_room_rate' => '0.8182',
                            'product_click_rate' => '0.0811',
                            'ctor_sku_order' => '1.0000',
                            'live_attributed_gmv' => ['amount' => '66.00', 'currency' => 'USD'],
                        ],
                    ],
                ],
            ]),
            '*/analytics/202510/shop_lives/7720520543862033172/performance_per_minutes*' => Http::response([
                'code' => 0,
                'data' => [
                    'performance' => [
                        'overall' => [
                            'gmv' => ['amount' => '1211430.00', 'currency' => 'IDR'],
                            'impressions' => 279,
                            'unique_viewers' => 229,
                            'items_sold' => 3,
                        ],
                        'intervals' => [
                            [
                                'start_time' => $started->timestamp,
                                'traffic' => ['impressions' => 21, 'views' => 5, 'viewers' => 4, 'product_clicks' => 2],
                                'interactions' => ['likes' => 150, 'comments' => 3, 'shares' => 1],
                                'sales' => ['gmv' => ['amount' => '548430', 'currency' => 'IDR'], 'sku_orders' => 1, 'items_sold' => 1],
                            ],
                        ],
                    ],
                    'next_page_token' => '',
                ],
            ]),
            '*/analytics/202605/shop_videos/performance*' => Http::response(['code' => 0, 'data' => ['videos' => []]]),
        ]);

        $res = app(OmnichannelSyncService::class)->syncTikTokAnalytics($channel, 7);
        $this->assertSame(1, $res['live_synced']);

        $session = LiveSession::query()->where('platform', 'tiktok')->where('external_id', '7720520543862033172')->first();
        $this->assertNotNull($session);
        $this->assertSame('JUNSO STORE', $session->host_name);
        $this->assertSame('https://www.tiktok.com/@junsoofficial/live', $session->live_url);
        $this->assertSame(1336, (int) $session->live_impressions);
        $this->assertSame(20.88, (float) $session->enter_room_rate_pct);
        $this->assertSame(279, (int) $session->views_total);
        $this->assertSame(31, (int) $session->engaged_viewers);
        $this->assertSame(3, (int) $session->add_to_cart_count);
        $this->assertSame(1, (int) $session->buyers_count);
        $this->assertSame(2, (int) $session->main_orders_count);
        $this->assertSame(3, (int) $session->created_sku_orders_count);
        // Harus memakai IDR asli (Rp 1.211.430), BUKAN $66!
        $this->assertSame(1211430, (int) $session->gmv);
        $this->assertGreaterThan(4000000, (int) $session->watch_gpm);
        $this->assertCount(2, (array) $session->traffic_sources_json);
        $this->assertCount(2, (array) $session->pinned_products_json);
        // Pastikan traffic_sources GMV juga direkonsiliasi ke IDR
        $liveFeed = collect($session->traffic_sources_json)->firstWhere('code', 'LIVE_FEED');
        $this->assertSame(1211430, (int) ($liveFeed['gmv_idr'] ?? 0));

        // Pastikan snapshot per menit menyimpan impressions & comments
        $snap = LiveSessionSnapshot::query()->where('live_session_id', $session->id)->first();
        $this->assertNotNull($snap);
        $this->assertSame(21, (int) $snap->impressions);
        $this->assertSame(3, (int) $snap->comments_count);
    }

    public function test_shopee_live_sync_pulls_full_insight_metrics_and_item_metrics(): void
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
                    'session_id' => 184217910,
                    'status' => 2,
                    'title' => 'Shopee Live Skincare Pria',
                    'host_name' => 'junsoofficialshop',
                    'start_time' => now()->subHours(2)->timestamp * 1000, // ms timestamp
                    'end_time' => now()->subMinutes(10)->timestamp * 1000,
                    'share_url' => 'https://live.shopee.co.id/share?session=184217910',
                ],
            ]),
            'partner.shopeemobile.com/api/v2/livestream/get_session_metric*' => Http::response([
                'error' => '',
                'response' => [
                    'confirmed_gmv' => 2169123,
                    'engage_ccu_1m' => 145,
                    'comments' => 52,
                    'atc' => 219,
                    'views' => 1730,
                    'viewers' => 1464,
                    'avg_viewing_duration' => 41,
                    'peak_ccu' => 22,
                    'ccu' => 12,
                    'ctr' => 0.28,
                    'co' => 0.08,
                    'confirmed_orders' => 39,
                    'confirmed_buyers' => 36,
                    'items_sold' => 96,
                    'gpm' => 1253828,
                    'abs' => 55619,
                ],
            ]),
            'partner.shopeemobile.com/api/v2/livestream/get_recent_item_list*' => Http::response([
                'error' => '',
                'response' => ['list' => [['item_id' => 9001, 'name' => 'Junso Daily Face Cleanser']]],
            ]),
            'partner.shopeemobile.com/api/v2/livestream/get_session_item_metric*' => Http::response([
                'error' => '',
                'response' => [
                    'list' => [[
                        'item_id' => 9001,
                        'item_name' => 'Junso Daily Face Cleanser',
                        'click_count' => 140,
                        'add_to_cart_count' => 88,
                        'order_count' => 20,
                        'items_sold' => 45,
                        'gmv' => 1150000,
                        'ctr' => 0.29,
                        'co' => 0.14,
                    ]],
                ],
            ]),
        ]);

        $res = app(ShopeeContentLiveService::class)->syncLiveSession(184217910, true);
        $this->assertTrue($res['ok']);

        $session = LiveSession::query()->where('platform', 'shopee')->where('external_id', '184217910')->first();
        $this->assertNotNull($session);
        $this->assertSame(2169123, (int) $session->gmv);
        $this->assertSame(145, (int) $session->engaged_viewers);
        $this->assertSame(219, (int) $session->add_to_cart_count);
        $this->assertSame(1730, (int) $session->views_total);
        $this->assertSame(1464, (int) $session->unique_viewers);
        $this->assertSame(41, (int) $session->avg_watch_seconds);
        $this->assertSame(22, (int) $session->peak_viewers);
        $this->assertSame(28.0, (float) $session->ctr_pct);
        $this->assertSame(8.0, (float) $session->click_to_order_pct);
        $this->assertSame(39, (int) $session->orders_count);
        $this->assertSame(36, (int) $session->buyers_count);
        $this->assertSame(96, (int) $session->units_sold);
        $this->assertSame(1253828, (int) $session->watch_gpm);
        $this->assertSame(55619, (int) $session->aov);
        $this->assertCount(1, (array) $session->pinned_products_json);
    }

    public function test_session_detail_and_ai_marketing_analysis_enforce_strict_rbac(): void
    {
        $owner = User::query()->create(['name' => 'Owner', 'email' => 'owner-live@example.test', 'role' => UserRole::Owner, 'password' => 'Rahasia1234']);
        $staff = User::query()->create(['name' => 'Karyawan', 'email' => 'staff-live@example.test', 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234']);

        $session = LiveSession::query()->create([
            'platform' => 'shopee',
            'external_id' => '184217910',
            'host_name' => 'junsoofficialshop',
            'title' => 'Shopee Live Malam',
            'started_at' => Carbon::now()->subHours(3),
            'ended_at' => Carbon::now()->subHours(1),
            'is_live' => false,
            'views_total' => 1730,
            'unique_viewers' => 1464,
            'engaged_viewers' => 145,
            'peak_viewers' => 22,
            'avg_watch_seconds' => 41,
            'comments_count' => 52,
            'comment_rate_pct' => 3.01,
            'add_to_cart_count' => 219,
            'ctr_pct' => 28.0,
            'click_to_order_pct' => 8.0,
            'orders_count' => 39,
            'buyers_count' => 36,
            'units_sold' => 96,
            'gmv' => 2169123,
            'watch_gpm' => 1253828,
            'aov' => 55619,
            'pinned_products_json' => [[
                'product_id' => '9001',
                'name' => 'Junso Daily Face Cleanser',
                'clicks' => 140,
                'atc' => 88,
                'items_sold' => 45,
                'sku_orders' => 20,
                'direct_gmv' => 1150000,
                'ctr_pct' => 29.0,
                'ctor_sku_pct' => 14.0,
            ]],
            'source' => 'shopee',
        ]);

        // Owner melihat penuh GMV, Watch GPM, ABS/AOV, dan direct_gmv produk
        $this->actingAs($owner)->getJson("/live/sessions/{$session->id}")
            ->assertOk()
            ->assertJsonPath('gmv', 2169123)
            ->assertJsonPath('watch_gpm', 1253828)
            ->assertJsonPath('aov', 55619)
            ->assertJsonPath('engaged_viewers', 145)
            ->assertJsonPath('add_to_cart_count', 219)
            ->assertJsonPath('pinned_products.0.direct_gmv', 1150000);

        // Karyawan melihat seluruh metrik operasional, tetapi SEMUA field uang wajib null
        $this->actingAs($staff)->getJson("/live/sessions/{$session->id}")
            ->assertOk()
            ->assertJsonPath('gmv', null)
            ->assertJsonPath('watch_gpm', null)
            ->assertJsonPath('aov', null)
            ->assertJsonPath('engaged_viewers', 145)
            ->assertJsonPath('add_to_cart_count', 219)
            ->assertJsonPath('pinned_products.0.direct_gmv', null);

        // Analisis AI per sesi untuk Karyawan: tidak boleh membocorkan "Rp"
        $staffAi = $this->actingAs($staff)->getJson("/live/sessions/{$session->id}/analysis")
            ->assertOk()
            ->assertJsonCount(4, 'funnel_stages');
        $this->assertStringNotContainsString('Rp ', (string) $staffAi->json('summary'));
        $this->assertNotEmpty($staffAi->json('actions'));

        // Analisis AI per sesi untuk Owner: menyertakan angka omzet
        $ownerAi = $this->actingAs($owner)->getJson("/live/sessions/{$session->id}/analysis")
            ->assertOk();
        $this->assertStringContainsString('2.169.123', (string) $ownerAi->json('summary'));
    }
}
