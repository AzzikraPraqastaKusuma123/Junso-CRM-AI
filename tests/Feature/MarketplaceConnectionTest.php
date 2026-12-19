<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\User;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\CrmSettingsService;
use App\Services\OmnichannelSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MarketplaceConnectionTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::query()->create([
            'name' => 'Admin',
            'email' => 'admin-mkt@junso.id',
            'role' => UserRole::Administrator,
            'password' => 'Admin1234',
        ]);
    }

    private function configure(): void
    {
        app(CrmSettingsService::class)->update([
            'shopee_partner_id' => '998877',
            'shopee_partner_key' => 'shopee-key',
            'shopee_env' => 'sandbox',
            'tiktok_app_key' => 'tt-key',
            'tiktok_app_secret' => 'tt-secret',
            'tiktok_env' => 'sandbox',
            'auto_sync_stock' => false,
        ]);
        app(OmnichannelSyncService::class)->ensureDefaultChannels();
    }

    private function channel(ChannelCode $code): Channel
    {
        return Channel::query()->where('code', $code->value)->firstOrFail();
    }

    public function test_shopee_token_is_refreshed_automatically_before_api_call(): void
    {
        $this->configure();
        $shopee = $this->channel(ChannelCode::Shopee);
        $shopee->update([
            'external_shop_id' => '556677',
            'access_token' => 'old-access',
            'refresh_token' => 'old-refresh',
            'token_expires_at' => now()->subMinute(),
        ]);

        Http::fake([
            '*auth/access_token/get*' => Http::response([
                'access_token' => 'new-access',
                'refresh_token' => 'new-refresh',
                'expire_in' => 14400,
            ]),
            '*shop/get_shop_info*' => Http::response(['error' => '', 'shop_name' => 'Junso Shopee']),
        ]);

        $result = app(ShopeeAdapter::class)->testConnection($shopee);

        $this->assertTrue($result['ok']);
        $shopee->refresh();
        $this->assertSame('new-access', $shopee->access_token);
        $this->assertSame('new-refresh', $shopee->refresh_token);
        $this->assertTrue($shopee->token_expires_at->isFuture());
        Http::assertSent(fn ($req) => str_contains($req->url(), 'get_shop_info') && str_contains($req->url(), 'access_token=new-access'));
    }

    public function test_shopee_orders_are_fetched_across_all_pages(): void
    {
        $this->configure();
        $shopee = $this->channel(ChannelCode::Shopee);
        $shopee->update([
            'external_shop_id' => '556677',
            'access_token' => 'acc',
            'refresh_token' => 'ref',
            'token_expires_at' => now()->addHours(3),
        ]);

        Http::fake([
            '*order/get_order_list*' => Http::sequence()
                ->push(['error' => '', 'response' => ['order_list' => [['order_sn' => 'SN1']], 'more' => true, 'next_cursor' => 'c2']])
                ->push(['error' => '', 'response' => ['order_list' => [['order_sn' => 'SN2']], 'more' => false]]),
            '*order/get_order_detail*' => Http::response(['error' => '', 'response' => ['order_list' => [
                ['order_sn' => 'SN1', 'order_status' => 'READY_TO_SHIP', 'total_amount' => 100000, 'item_list' => []],
                ['order_sn' => 'SN2', 'order_status' => 'COMPLETED', 'total_amount' => 50000, 'item_list' => []],
            ]]]),
        ]);

        $orders = app(ShopeeAdapter::class)->fetchOrders($shopee);

        $this->assertCount(2, $orders);
        Http::assertSent(fn ($req) => str_contains($req->url(), 'get_order_list') && str_contains($req->url(), 'cursor=c2'));
    }

    public function test_shopee_api_error_is_raised_instead_of_silently_returning_nothing(): void
    {
        $this->configure();
        $shopee = $this->channel(ChannelCode::Shopee);
        $shopee->update(['external_shop_id' => '1', 'access_token' => 'acc']);

        Http::fake(['*order/get_order_list*' => Http::response(['error' => 'invalid_access_token', 'message' => 'Invalid access_token.'])]);

        $this->expectException(\RuntimeException::class);
        app(ShopeeAdapter::class)->fetchOrders($shopee);
    }

    public function test_tiktok_products_follow_next_page_token_and_refresh_token(): void
    {
        $this->configure();
        $tiktok = $this->channel(ChannelCode::TikTok);
        $tiktok->update([
            'external_shop_id' => 'TT-1',
            'access_token' => 'old',
            'refresh_token' => 'ref',
            'token_expires_at' => now()->addMinutes(5),
            'credentials' => ['shop_cipher' => 'cipher'],
        ]);

        $product = fn (string $id) => ['id' => $id, 'title' => "P{$id}", 'status' => 'ACTIVATE', 'skus' => [['id' => "S{$id}", 'seller_sku' => "SKU{$id}", 'price' => ['tax_exclusive_price' => '1000'], 'inventory' => [['quantity' => 3]]]]];

        Http::fake([
            '*api/v2/token/refresh*' => Http::response(['code' => 0, 'data' => [
                'access_token' => 'fresh', 'refresh_token' => 'ref2', 'access_token_expire_in' => time() + 604800,
            ]]),
            '*products/search*' => Http::sequence()
                ->push(['code' => 0, 'data' => ['products' => [$product('1')], 'next_page_token' => 'p2']])
                ->push(['code' => 0, 'data' => ['products' => [$product('2')], 'next_page_token' => '']]),
        ]);

        $items = app(TikTokShopAdapter::class)->fetchProducts($tiktok);

        $this->assertCount(2, $items);
        $this->assertSame('fresh', $tiktok->refresh()->access_token);
        Http::assertSent(fn ($req) => str_contains($req->url(), 'products/search') && str_contains($req->url(), 'page_token=p2'));
    }

    public function test_tiktok_callback_rejects_missing_or_wrong_state(): void
    {
        $this->configure();
        Http::fake();

        $this->actingAs($this->admin())
            ->withSession(['tiktok_oauth_state' => 'expected'])
            ->get('/channels/tiktok/callback?code=abc&state=forged')
            ->assertRedirect('/channels')
            ->assertSessionHas('error');

        $this->assertSame('', (string) $this->channel(ChannelCode::TikTok)->access_token);
        Http::assertNothingSent();
    }

    public function test_tiktok_authorization_url_uses_service_id_when_configured(): void
    {
        $this->configure();
        app(CrmSettingsService::class)->update(['tiktok_service_id' => '7300000000000000001']);

        $url = app(TikTokShopAdapter::class)->authorizationUrl('st');

        $this->assertStringStartsWith('https://services.tiktokshop.com/open/authorize?', (string) $url);
        $this->assertStringContainsString('service_id=7300000000000000001', (string) $url);
    }

    public function test_settings_page_never_exposes_secrets_and_blank_secret_keeps_old_value(): void
    {
        $this->configure();
        $admin = $this->admin();

        $this->actingAs($admin)
            ->get('/settings')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('settings.shopee_partner_key', '')
                ->where('settings.tiktok_app_secret', '')
                ->where('settings.shopee_partner_id', '998877')
                ->where('secretsSet.shopee_partner_key', true));

        $this->actingAs($admin)->put('/settings', [
            'shopee_partner_id' => '998877',
            'shopee_partner_key' => '',
            'shopee_env' => 'sandbox',
            'tiktok_app_key' => 'tt-key',
            'tiktok_app_secret' => '',
            'tiktok_env' => 'sandbox',
            'tiktok_service_id' => '123',
            'ai_provider' => 'local',
            'auto_sync_stock' => true,
            'clear_secrets' => ['tiktok_app_secret'],
        ])->assertRedirect();

        $settings = app(CrmSettingsService::class);
        $this->assertSame('shopee-key', $settings->get('shopee_partner_key'));
        $this->assertSame('', $settings->get('tiktok_app_secret'));
        $this->assertSame('123', $settings->get('tiktok_service_id'));
    }

    public function test_manual_refresh_token_endpoint(): void
    {
        $this->configure();
        $shopee = $this->channel(ChannelCode::Shopee);
        $shopee->update(['external_shop_id' => '556677', 'access_token' => 'a', 'refresh_token' => 'r']);

        Http::fake(['*auth/access_token/get*' => Http::response(['access_token' => 'b', 'refresh_token' => 'r2', 'expire_in' => 14400])]);

        $this->actingAs($this->admin())
            ->post("/channels/{$shopee->id}/refresh-token")
            ->assertSessionHas('success');

        $this->assertSame('b', $shopee->refresh()->access_token);
    }

    public function test_marketplace_warehouse_api_keys_fetch_and_stock_push_use_warehouse_and_location_ids(): void
    {
        $this->configure();
        $admin = $this->admin();

        $this->actingAs($admin)->put('/settings', [
            'shopee_partner_id' => '998877',
            'shopee_env' => 'production',
            'shopee_warehouse_partner_id' => '887766',
            'shopee_warehouse_partner_key' => 'wh-shopee-secret',
            'shopee_warehouse_location_id' => 'IDZ',
            'tiktok_app_key' => 'tt-key',
            'tiktok_env' => 'production',
            'tiktok_warehouse_app_key' => 'tt-wh-key',
            'tiktok_warehouse_app_secret' => 'wh-tiktok-secret',
            'tiktok_warehouse_service_id' => '730011223344',
            'tiktok_warehouse_id' => '7068517275539719942',
            'ai_provider' => 'local',
            'auto_sync_stock' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($admin)->get('/settings')->assertOk()->assertInertia(fn ($page) => $page
            ->where('settings.tiktok_warehouse_app_key', 'tt-wh-key')
            ->where('settings.tiktok_warehouse_app_secret', '')
            ->where('settings.tiktok_warehouse_id', '7068517275539719942')
            ->where('settings.shopee_warehouse_partner_id', '887766')
            ->where('settings.shopee_warehouse_partner_key', '')
            ->where('settings.shopee_warehouse_location_id', 'IDZ')
            ->where('secretsSet.tiktok_warehouse_app_secret', true)
            ->where('secretsSet.shopee_warehouse_partner_key', true));

        $tiktok = $this->channel(ChannelCode::TikTok);
        $tiktok->update([
            'external_shop_id' => '749999888777',
            'access_token' => 'tt-token',
            'refresh_token' => 'tt-refresh',
            'token_expires_at' => now()->addHours(4),
            'credentials' => ['shop_cipher' => 'CIPHER_WH'],
        ]);

        $shopee = $this->channel(ChannelCode::Shopee);
        $shopee->update([
            'external_shop_id' => '556677',
            'access_token' => 'sp-token',
            'refresh_token' => 'sp-refresh',
            'token_expires_at' => now()->addHours(4),
        ]);

        Http::fake([
            '*logistics/202309/warehouses*' => Http::response([
                'code' => 0,
                'message' => 'Success',
                'data' => [
                    'warehouses' => [[
                        'id' => '7068517275539719942',
                        'name' => 'Gudang Utama Junso',
                        'type' => 'SALES_WAREHOUSE',
                        'effect_status' => 'ENABLED',
                        'is_default' => true,
                    ]],
                ],
            ]),
            '*shop/get_warehouse_detail*' => Http::response([
                'error' => '',
                'response' => [[
                    'warehouse_id' => 9001,
                    'location_id' => 'IDZ',
                    'warehouse_name' => 'Gudang Shopee Jakarta',
                    'address' => 'Jakarta Barat',
                ]],
            ]),
            '*product/202309/products/172999/inventory/update*' => Http::response(['code' => 0, 'message' => 'Success']),
            '*product/update_stock*' => Http::response(['error' => '', 'message' => '']),
        ]);

        $this->actingAs($admin)
            ->postJson('/settings/marketplace-warehouse/tiktok/check')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('warehouses.0.id', '7068517275539719942');

        $this->actingAs($admin)
            ->postJson('/settings/marketplace-warehouse/shopee/check')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('warehouses.0.location_id', 'IDZ');

        $ttListing = new \App\Models\ChannelListing([
            'external_product_id' => '172999',
            'external_variant_id' => '172999001',
        ]);
        $spListing = new \App\Models\ChannelListing([
            'external_product_id' => '888111',
            'external_variant_id' => '88811101',
        ]);

        $this->assertTrue(app(\App\Services\Channels\TikTokShopAdapter::class)->pushStock($tiktok, $ttListing, 42));
        $this->assertTrue(app(\App\Services\Channels\ShopeeAdapter::class)->pushStock($shopee, $spListing, 42));

        Http::assertSent(function (\Illuminate\Http\Client\Request $req): bool {
            if (str_contains($req->url(), 'inventory/update')) {
                $inv = $req->data()['skus'][0]['inventory'][0] ?? [];

                return ($inv['warehouse_id'] ?? null) === '7068517275539719942'
                    && ($inv['quantity'] ?? null) === 42;
            }
            if (str_contains($req->url(), 'update_stock')) {
                $seller = $req->data()['stock_list'][0]['seller_stock'][0] ?? [];

                return ($seller['location_id'] ?? null) === 'IDZ'
                    && ($seller['stock'] ?? null) === 42;
            }

            return true;
        });
    }
}
