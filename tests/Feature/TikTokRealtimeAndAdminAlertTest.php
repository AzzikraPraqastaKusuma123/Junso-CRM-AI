<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\ContentPost;
use App\Models\CrmSetting;
use App\Models\LiveSession;
use App\Models\MasterSku;
use App\Models\SystemAlert;
use App\Models\User;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\InventoryService;
use App\Services\OmnichannelSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TikTokRealtimeAndAdminAlertTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(UserRole $role, string $email): User
    {
        return User::query()->create([
            'name' => ucfirst($role->value).' Test',
            'email' => $email,
            'role' => $role,
            'password' => 'Rahasia1234',
            'is_active' => true,
        ]);
    }

    private function configureLiveTikTok(): Channel
    {
        CrmSetting::set('tiktok_app_key', 'app_key_live');
        CrmSetting::set('tiktok_app_secret', 'app_secret_live');
        CrmSetting::set('tiktok_env', 'production');
        CrmSetting::set('tiktok_auto_sync_analytics', '1');

        return Channel::query()->create([
            'code' => ChannelCode::TikTok->value,
            'name' => 'TikTok Shop',
            'shop_name' => 'Junso Official TikTok',
            'external_shop_id' => '749001122',
            'mode' => 'live',
            'credentials' => ['shop_cipher' => 'CIPHER_JUNSO_01'],
            'access_token' => 'tts_access_valid',
            'refresh_token' => 'tts_refresh_valid',
            'token_expires_at' => now()->addDays(5),
            'is_active' => true,
        ]);
    }

    public function test_tiktok_analytics_api_syncs_live_and_video_idempotently_with_sku_links(): void
    {
        $admin = $this->createUser(UserRole::Administrator, 'admin@junso.id');
        $tiktok = $this->configureLiveTikTok();
        $sku = MasterSku::query()->create([
            'sku' => 'JUNSOSS',
            'name' => 'Sun Shield',
            'product_name' => 'Sun Shield',
            'price' => 100000,
            'stock_on_hand' => 50,
            'safety_buffer' => 2,
            'is_active' => true,
        ]);

        Http::fake([
            'https://open-api.tiktokglobalshop.com/analytics/202609/shop_lives/performance*' => Http::response([
                'code' => 0,
                'message' => 'Success',
                'data' => [
                    'live_stream_sessions' => [[
                        'id' => 'live-room-101',
                        'host_name' => 'Host Rina',
                        'title' => 'Flash Sale Sun Shield',
                        'start_time' => now()->subHours(4)->timestamp,
                        'end_time' => now()->subHours(2)->timestamp,
                        'views' => 6800,
                        'unique_visitors' => 4200,
                        'max_concurrent_viewers' => 310,
                        'avg_watch_duration' => 95,
                        'new_followers' => 84,
                        'likes' => 2300,
                        'comments' => 195,
                        'shares' => 42,
                        'product_clicks' => 280,
                        'sku_orders' => 24,
                        'buyers' => 22,
                        'units_sold' => 32,
                        'gmv' => ['amount' => '3200000', 'currency' => 'IDR'],
                        'ad_spend' => ['amount' => '250000', 'currency' => 'IDR'],
                    ]],
                    'next_page_token' => '',
                ],
            ]),
            // Sub-endpoint rincian produk per ruang Live dipanggil otomatis ketika payload utama tidak memuat products.
            'https://open-api.tiktokglobalshop.com/analytics/202512/shop/*/products_performance*' => Http::response([
                'code' => 0,
                'message' => 'Success',
                'data' => [
                    'products' => [[
                        'seller_sku' => 'JUNSOSS',
                        'sales' => ['items_sold' => 32],
                    ]],
                ],
            ]),
            'https://open-api.tiktokglobalshop.com/analytics/202605/shop_videos/performance*' => Http::response([
                'code' => 0,
                'message' => 'Success',
                'data' => [
                    'videos' => [[
                        'video_id' => 'vid-202',
                        'title' => 'Cara Pakai Sun Shield Tanpa Whitecast',
                        'video_url' => 'https://www.tiktok.com/@junso/video/202',
                        'video_post_time' => now()->subDay()->timestamp,
                        'views' => 18500,
                        'likes' => 940,
                        'comments' => 62,
                        'shares' => 48,
                        'product_clicks' => 410,
                        'sku_orders' => 19,
                        'units_sold' => 21,
                        'gmv' => '2100000',
                        'products' => [[
                            'seller_sku' => 'JUNSOSS',
                            'units_sold' => 21,
                        ]],
                    ]],
                    'next_page_token' => '',
                ],
            ]),
        ]);

        // Sinkron pertama kali.
        $this->actingAs($admin)
            ->post("/channels/{$tiktok->id}/sync-analytics")
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(1, LiveSession::query()->where('external_id', 'live-room-101')->count());
        $this->assertSame(1, ContentPost::query()->where('external_id', 'vid-202')->count());

        $session = LiveSession::query()->with('products')->where('external_id', 'live-room-101')->firstOrFail();
        $this->assertSame('api', $session->source);
        $this->assertSame('Host Rina', $session->host_name);
        $this->assertSame(6800, $session->views_total);
        $this->assertSame(4200, $session->unique_viewers);
        $this->assertSame(4200, $session->viewers_total);
        $this->assertSame(310, $session->peak_viewers);
        $this->assertSame(22, $session->buyers_count);
        $this->assertSame(84, $session->new_followers);
        $this->assertSame(2300, $session->likes_count);
        $this->assertSame(195, $session->comments_count);
        $this->assertSame(42, $session->shares_count);
        $this->assertSame(3200000, $session->gmv);
        $this->assertSame($sku->id, $session->products->first()?->id);
        $this->assertSame(32, (int) $session->products->first()?->pivot->units_sold);

        $post = ContentPost::query()->with('products')->where('external_id', 'vid-202')->firstOrFail();
        $this->assertSame('api', $post->source);
        $this->assertSame(18500, $post->views);
        $this->assertSame(2100000, $post->gmv);
        $this->assertSame($sku->id, $post->products->first()?->id);

        // Sinkron kedua tidak boleh membuat duplikat.
        $this->actingAs($admin)
            ->post("/channels/{$tiktok->id}/sync-analytics")
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(1, LiveSession::query()->count());
        $this->assertSame(1, ContentPost::query()->count());

        // Owner melihat semua metrik lengkap (views, UV, buyers, likes, GPM, produk) di /sales-analytics.
        $owner = $this->createUser(UserRole::Owner, 'owner-live@junso.id');
        $this->actingAs($owner)
            ->get('/sales-analytics?tab=live')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('realtimeStatus.tiktok_connected', true)
                ->where('live.summary.views_total', 6800)
                ->where('live.summary.unique_viewers', 4200)
                ->where('live.summary.buyers', 22)
                ->where('live.summary.likes', 2300)
                ->where('live.summary.new_followers', 84)
                ->where('live.sessions.0.gpm', 470588)
            );
    }

    public function test_analytics_failure_creates_admin_alert_and_telegram_dispatch_then_auto_resolves(): void
    {
        $admin = $this->createUser(UserRole::Administrator, 'admin2@junso.id');
        $tiktok = $this->configureLiveTikTok();
        CrmSetting::set('alert_telegram_bot_token', 'bot_test_token');
        CrmSetting::set('alert_telegram_chat_id', '99887766');

        Http::fake([
            'https://open-api.tiktokglobalshop.com/analytics/202609/shop_lives/performance*' => Http::sequence()
                ->push(['code' => 105002, 'message' => 'Missing scope data.shop_analytics.public.read'])
                ->push(['code' => 0, 'data' => ['live_stream_sessions' => [], 'next_page_token' => '']]),
            'https://open-api.tiktokglobalshop.com/analytics/202605/shop_videos/performance*' => Http::sequence()
                ->push(['code' => 105002, 'message' => 'Missing scope data.shop_analytics.public.read'])
                ->push(['code' => 0, 'data' => ['videos' => [], 'next_page_token' => '']]),
            'https://api.telegram.org/botbot_test_token/sendMessage' => Http::response(['ok' => true]),
        ]);

        $this->actingAs($admin)
            ->post("/channels/{$tiktok->id}/sync-analytics")
            ->assertRedirect()
            ->assertSessionHas('error');

        $alert = SystemAlert::query()->where('code', 'tiktok.sync_analytics_failed')->first();
        $this->assertNotNull($alert);
        $this->assertSame(SystemAlert::STATUS_OPEN, $alert->status);
        $this->assertStringContainsString('data.shop_analytics.public.read', $alert->message);
        $this->assertNotNull($alert->notified_at);

        Http::assertSent(fn ($req) => str_contains($req->url(), 'api.telegram.org/botbot_test_token/sendMessage')
            && $req['chat_id'] === '99887766');

        // Saat API kembali normal (response urutan ke-2), alert otomatis terselesaikan.
        $this->actingAs($admin)
            ->post("/channels/{$tiktok->id}/sync-analytics")
            ->assertRedirect()
            ->assertSessionHas('success');

        $alert->refresh();
        $this->assertSame(SystemAlert::STATUS_RESOLVED, $alert->status);
    }

    public function test_tiktok_webhook_handles_invalid_signature_deauth_and_product_event_realtime(): void
    {
        $tiktok = $this->configureLiveTikTok();

        // 1. Signature tidak valid -> 401 + alert kritis untuk Administrator.
        $this->postJson('/webhooks/tiktok', ['type' => 1, 'data' => ['order_id' => 'ORD-99']], [
            'X-TikTok-Signature' => 'invalid-signature',
        ])->assertStatus(401);

        $this->assertDatabaseHas('system_alerts', [
            'code' => 'tiktok.webhook_invalid_signature',
            'status' => SystemAlert::STATUS_OPEN,
            'severity' => SystemAlert::SEVERITY_CRITICAL,
        ]);

        // 2. Event 6 (Deauthorization) dengan signature valid -> 200 + alert kritis otorisasi dicabut.
        $deauthBody = json_encode(['type' => 6, 'data' => ['shop_id' => '749001122']], JSON_UNESCAPED_SLASHES);
        $deauthSig = hash_hmac('sha256', 'app_key_live'.$deauthBody, 'app_secret_live');

        $this->call('POST', '/webhooks/tiktok', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_TIKTOK_SIGNATURE' => $deauthSig,
        ], $deauthBody)->assertOk();

        $this->assertDatabaseHas('system_alerts', [
            'code' => 'tiktok.authorization_alert',
            'status' => SystemAlert::STATUS_OPEN,
            'severity' => SystemAlert::SEVERITY_CRITICAL,
        ]);
        // Signature valid otomatis memulihkan alert invalid signature.
        $this->assertDatabaseHas('system_alerts', [
            'code' => 'tiktok.webhook_invalid_signature',
            'status' => SystemAlert::STATUS_RESOLVED,
        ]);

        // 3. Event 15 (Perubahan produk/stok) -> langsung tarik produk dari TikTok API.
        Http::fake([
            'https://open-api.tiktokglobalshop.com/product/202309/products/search*' => Http::response([
                'code' => 0,
                'data' => [
                    'products' => [[
                        'id' => 'prod-77',
                        'title' => 'Junso Facial Wash',
                        'status' => 'ACTIVATE',
                        'skus' => [[
                            'id' => 'sku-77',
                            'seller_sku' => 'JUNSOFW',
                            'price' => ['tax_exclusive_price' => '89000'],
                            'inventory' => [['quantity' => 45]],
                        ]],
                    ]],
                    'next_page_token' => '',
                ],
            ]),
        ]);

        $prodBody = json_encode(['type' => 15, 'data' => ['product_id' => 'prod-77']], JSON_UNESCAPED_SLASHES);
        $prodSig = hash_hmac('sha256', 'app_key_live'.$prodBody, 'app_secret_live');

        $this->call('POST', '/webhooks/tiktok', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_TIKTOK_SIGNATURE' => $prodSig,
        ], $prodBody)->assertOk();

        $this->assertDatabaseHas('master_skus', ['sku' => 'JUNSOFW']);
        $this->assertDatabaseHas('channel_listings', [
            'channel_id' => $tiktok->id,
            'external_product_id' => 'prod-77',
            'external_sku' => 'JUNSOFW',
        ]);
    }

    public function test_token_refresh_failure_alerts_administrator_and_rbac_protects_alert_routes(): void
    {
        $admin = $this->createUser(UserRole::Administrator, 'admin3@junso.id');
        $owner = $this->createUser(UserRole::Owner, 'owner3@junso.id');
        $karyawan = $this->createUser(UserRole::Karyawan, 'staff3@junso.id');

        $tiktok = $this->configureLiveTikTok();
        $tiktok->update(['token_expires_at' => now()->subMinutes(5)]);

        Http::fake([
            'https://auth.tiktok-shops.com/api/v2/token/refresh*' => Http::response([
                'code' => 36004004,
                'message' => 'Refresh token expired',
            ]),
        ]);

        Artisan::call('crm:refresh-marketplace-tokens');

        $this->assertDatabaseHas('system_alerts', [
            'code' => 'tiktok.token_expired',
            'status' => SystemAlert::STATUS_OPEN,
        ]);
        $this->assertDatabaseHas('system_alerts', [
            'code' => 'tiktok.token_refresh_failed',
            'status' => SystemAlert::STATUS_OPEN,
            'severity' => SystemAlert::SEVERITY_CRITICAL,
        ]);
        $this->assertDatabaseHas('sync_logs', [
            'channel_id' => $tiktok->id,
            'topic' => 'channel.token_refresh',
            'status' => 'failed',
        ]);

        // Owner & Karyawan tidak boleh mengakses endpoint alert Administrator.
        $this->actingAs($owner)->get('/admin/alerts')->assertForbidden();
        $this->actingAs($owner)->getJson('/admin/alerts/live')->assertForbidden();
        $this->actingAs($karyawan)->get('/admin/alerts')->assertForbidden();

        // Administrator menerima ringkasan real-time & dapat menandai selesai.
        $this->actingAs($admin)
            ->getJson('/admin/alerts/live')
            ->assertOk()
            ->assertJsonPath('open_count', 2)
            ->assertJsonPath('critical_count', 2);

        $this->actingAs($admin)
            ->post('/admin/alerts/resolve-all')
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(0, SystemAlert::query()->open()->count());
    }

    public function test_tiktok_shops_check_omits_shop_cipher_nested_live_metrics_parse_and_dummy_listings_purge(): void
    {
        $tiktok = $this->configureLiveTikTok();
        $sku = MasterSku::query()->create([
            'sku' => 'JUNSOFW',
            'name' => 'Face Cleanser',
            'product_name' => 'Face Cleanser',
            'price' => 279000,
            'stock_on_hand' => 20,
            'safety_buffer' => 2,
            'is_active' => true,
        ]);

        // Listing placeholder dummy lama (TIKTOK-1 tanpa external_variant_id) tidak boleh dipush ke API asli.
        ChannelListing::query()->create([
            'channel_id' => $tiktok->id,
            'master_sku_id' => $sku->id,
            'external_product_id' => 'TIKTOK-1',
            'external_variant_id' => '',
            'external_sku' => 'JUNSOFW',
            'external_name' => 'Face Cleanser',
            'channel_price' => 279000,
            'sync_stock' => true,
        ]);

        Http::fake([
            'https://open-api.tiktokglobalshop.com/authorization/202309/shops*' => Http::response([
                'code' => 0,
                'data' => ['shops' => [['id' => '749001122', 'name' => 'JUNSO STORE']]],
            ]),
            'https://open-api.tiktokglobalshop.com/product/202309/products/search*' => Http::response([
                'code' => 0,
                'data' => [
                    'products' => [[
                        'id' => '1735597353541928743',
                        'title' => 'Junso Daily Face Cleanser',
                        'status' => 'ACTIVATE',
                        'skus' => [[
                            'id' => '1735597455099856679',
                            'seller_sku' => 'JUNSOFW',
                            'price' => ['tax_exclusive_price' => '279000'],
                            'inventory' => [['quantity' => 18]],
                        ]],
                    ]],
                    'next_page_token' => '',
                ],
            ]),
        ]);

        // 1. Cek koneksi tidak boleh menyertakan shop_cipher pada /authorization/202309/shops.
        $adapter = app(TikTokShopAdapter::class);
        $conn = $adapter->testConnection($tiktok);
        $this->assertTrue($conn['ok']);
        Http::assertSent(fn ($req) => str_contains($req->url(), '/authorization/202309/shops')
            && ! str_contains($req->url(), 'shop_cipher='));

        // 2. Push stok melewati listing dummy TIKTOK-1 (tidak memicu gagal/alert).
        $pushRes = app(InventoryService::class)->pushSkuToChannels($sku, onlyChannel: $tiktok);
        $this->assertSame(['pushed' => 0, 'failed' => 0], $pushRes);
        $this->assertSame(0, SystemAlert::query()->open()->count());

        // 3. Sinkron produk live otomatis menghapus listing placeholder TIKTOK-1 lama.
        app(OmnichannelSyncService::class)->syncProducts($tiktok);
        $this->assertDatabaseMissing('channel_listings', ['external_product_id' => 'TIKTOK-1']);
        $this->assertDatabaseHas('channel_listings', [
            'channel_id' => $tiktok->id,
            'external_product_id' => '1735597353541928743',
            'external_variant_id' => '1735597455099856679',
        ]);

        // 4. Payload nested 202509 (sales_performance + interaction_performance) terpetakan penuh.
        $parsed = $adapter->normalizeLiveSession([
            'id' => '7716016186005130002',
            'username' => 'junsoofficial',
            'start_time' => now()->subHours(3)->timestamp,
            'end_time' => now()->subHour()->timestamp,
            'sales_performance' => [
                'gmv' => ['amount' => '1850000', 'currency' => 'IDR'],
                'items_sold' => 9,
                'sku_orders' => 7,
                'customers' => 6,
                'product_clicks' => 145,
            ],
            'interaction_performance' => [
                'views' => 2400,
                'unique_visitors' => 1650,
                'peak_viewers' => 98,
                'likes' => 820,
                'comments' => 64,
                'shares' => 19,
                'new_followers' => 31,
            ],
        ]);

        $this->assertNotNull($parsed);
        $this->assertSame('junsoofficial', $parsed['host_name']);
        $this->assertSame(2400, $parsed['views_total']);
        $this->assertSame(1650, $parsed['unique_viewers']);
        $this->assertSame(98, $parsed['peak_viewers']);
        $this->assertSame(145, $parsed['product_clicks']);
        $this->assertSame(7, $parsed['orders_count']);
        $this->assertSame(6, $parsed['buyers_count']);
        $this->assertSame(9, $parsed['units_sold']);
        $this->assertSame(1850000, $parsed['gmv']);
        $this->assertSame(820, $parsed['likes_count']);
        $this->assertSame(31, $parsed['new_followers']);
    }

    public function test_tiktok_full_order_sync_queries_all_history_and_maps_missing_seller_sku(): void
    {
        $tiktok = $this->configureLiveTikTok();
        $autoSku = MasterSku::query()->create([
            'sku' => 'TIKTOK-1735597353541928743-1735597455099856679',
            'name' => 'Junso Daily Face Cleanser',
            'product_name' => 'Junso Daily Face Cleanser',
            'price' => 279000,
            'stock_on_hand' => 100,
            'safety_buffer' => 2,
            'is_active' => true,
        ]);

        Http::fake([
            'https://open-api.tiktokglobalshop.com/order/202309/orders/search*' => Http::response([
                'code' => 0,
                'message' => 'Success',
                'data' => [
                    'orders' => [[
                        'id' => '577901234567890123',
                        'status' => 'COMPLETED',
                        'create_time' => now()->subDays(95)->timestamp,
                        'payment' => ['total_amount' => '279000', 'shipping_fee' => '12000'],
                        'recipient_address' => ['name' => 'Andi Pembeli', 'phone_number' => '08123456789'],
                        'line_items' => [[
                            'product_id' => '1735597353541928743',
                            'sku_id' => '1735597455099856679',
                            'seller_sku' => '',
                            'product_name' => 'Junso Daily Face Cleanser',
                            'sale_price' => '279000',
                            'quantity' => 1,
                        ]],
                    ]],
                    'next_page_token' => '',
                ],
            ]),
        ]);

        $res = app(OmnichannelSyncService::class)->syncOrders($tiktok);
        $this->assertSame(1, $res['synced']);

        // Pastikan full sync tidak mengirim update_time_ge sehingga pesanan >30 hari ikut tertarik.
        Http::assertSent(function ($req): bool {
            if (! str_contains($req->url(), '/order/202309/orders/search')) {
                return false;
            }
            $payload = json_decode($req->body(), true);

            return is_array($payload) && isset($payload['update_time_lt']) && ! isset($payload['update_time_ge']);
        });

        $this->assertDatabaseHas('omnichannel_orders', [
            'channel_id' => $tiktok->id,
            'external_order_id' => '577901234567890123',
            'buyer_name' => 'Andi Pembeli',
            'gross_amount' => 279000,
        ]);
        $this->assertDatabaseHas('omnichannel_order_items', [
            'master_sku_id' => $autoSku->id,
            'sku' => 'TIKTOK-1735597353541928743-1735597455099856679',
        ]);
        // Order historis lama (>1 hari, COMPLETED) tidak memotong stok gudang secara retroaktif.
        $this->assertSame(100, $autoSku->fresh()->stock_on_hand);
    }
}
