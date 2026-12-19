<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\ChannelPromotion;
use App\Models\CrmSetting;
use App\Models\MasterSku;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class StorefrontControlTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRole(UserRole $role, array $permissions = []): User
    {
        $user = User::factory()->create([
            'role' => $role->value,
        ]);
        $user->syncPermissions($permissions);

        return $user;
    }

    /**
     * @return array{tiktok: Channel, shopee: Channel, web: Channel, sku: MasterSku, listings: array<string, ChannelListing>}
     */
    private function seedConnectedStorefront(): array
    {
        foreach ([
            'tiktok_app_key' => 'tt_key_test',
            'tiktok_app_secret' => 'tt_secret_test',
            'shopee_partner_id' => '2001234',
            'shopee_partner_key' => 'sp_key_test',
            'shopee_env' => 'live',
            'junso_web_base_url' => 'https://junso.id',
            'junso_bridge_secret' => 'web_secret_test',
        ] as $k => $v) {
            CrmSetting::set($k, $v);
        }

        $tiktok = Channel::query()->create([
            'code' => ChannelCode::TikTok->value,
            'name' => 'TikTok Shop',
            'shop_name' => 'Junso TikTok Shop',
            'external_shop_id' => '7495111222',
            'access_token' => 'tt_token_ok',
            'credentials' => ['shop_cipher' => 'TTP_CIPHER_123', 'warehouse_id' => '7001'],
            'mode' => 'live',
            'is_active' => true,
        ]);

        $shopee = Channel::query()->create([
            'code' => ChannelCode::Shopee->value,
            'name' => 'Shopee',
            'shop_name' => 'Junso Official Shopee',
            'external_shop_id' => '99887766',
            'access_token' => 'sp_token_ok',
            'mode' => 'live',
            'is_active' => true,
        ]);

        $web = Channel::query()->create([
            'code' => ChannelCode::WebJunso->value,
            'name' => 'Website junso.id',
            'shop_name' => 'Junso Official Store',
            'mode' => 'live',
            'is_active' => true,
        ]);

        $sku = MasterSku::query()->create([
            'sku' => 'JNS-CLN-100',
            'name' => 'Junso Facial Cleanser 100ml',
            'product_name' => 'Junso Facial Cleanser',
            'price' => 100000,
            'stock_on_hand' => 80,
            'safety_buffer' => 5,
            'is_sellable' => true,
            'is_active' => true,
        ]);

        $ttListing = ChannelListing::query()->create([
            'channel_id' => $tiktok->id,
            'master_sku_id' => $sku->id,
            'external_product_id' => '1729111222333',
            'external_variant_id' => '1729444555666',
            'external_sku' => 'JNS-CLN-100',
            'external_name' => 'Junso Facial Cleanser 100ml',
            'channel_price' => 100000,
            'sync_stock' => true,
            'is_active' => true,
            'last_synced_stock' => 50,
        ]);

        $spListing = ChannelListing::query()->create([
            'channel_id' => $shopee->id,
            'master_sku_id' => $sku->id,
            'external_product_id' => '234567890',
            'external_variant_id' => '11223344',
            'external_sku' => 'JNS-CLN-100',
            'external_name' => 'Junso Facial Cleanser 100ml',
            'channel_price' => 105000,
            'sync_stock' => true,
            'is_active' => true,
            'last_synced_stock' => 45,
        ]);

        $webListing = ChannelListing::query()->create([
            'channel_id' => $web->id,
            'master_sku_id' => $sku->id,
            'external_product_id' => '12',
            'external_variant_id' => '34',
            'external_sku' => 'JNS-CLN-100',
            'external_name' => 'Junso Facial Cleanser 100ml',
            'channel_price' => 99000,
            'sync_stock' => true,
            'is_active' => true,
            'last_synced_stock' => 60,
        ]);

        return [
            'tiktok' => $tiktok,
            'shopee' => $shopee,
            'web' => $web,
            'sku' => $sku,
            'listings' => [
                'tiktok' => $ttListing,
                'shopee' => $spListing,
                'web_junso' => $webListing,
            ],
        ];
    }

    public function test_inventory_page_includes_storefront_overview_with_all_three_channels(): void
    {
        $owner = $this->createUserWithRole(UserRole::Owner, [Permission::ProductsEdit, Permission::StockManage]);
        $this->seedConnectedStorefront();

        $res = $this->actingAs($owner)->get('/inventory?tab=toko');
        $res->assertOk();
        $res->assertInertia(fn ($page) => $page
            ->component('inventory/index')
            ->has('storefront.channels', 3)
            ->has('storefront.listings', 3)
            ->where('storefront.channels.0.code', 'tiktok')
            ->where('storefront.channels.1.code', 'shopee')
            ->where('storefront.channels.2.code', 'web_junso')
        );
    }

    public function test_owner_can_push_listing_stock_and_price_to_tiktok_shopee_and_website(): void
    {
        $owner = $this->createUserWithRole(UserRole::Owner, [Permission::ProductsEdit, Permission::StockManage]);
        $seed = $this->seedConnectedStorefront();

        Http::fake([
            'https://open-api.tiktokglobalshop.com/product/202309/products/*/inventory/update*' => Http::response(['code' => 0, 'message' => 'Success'], 200),
            'https://open-api.tiktokglobalshop.com/product/202309/products/*/prices/update*' => Http::response(['code' => 0, 'message' => 'Success'], 200),
            'https://partner.shopeemobile.com/api/v2/product/update_stock*' => Http::response(['error' => '', 'message' => ''], 200),
            'https://partner.shopeemobile.com/api/v2/product/update_price*' => Http::response(['error' => '', 'message' => ''], 200),
            'https://junso.id/api/bridge/variants/*/stock*' => Http::response(['status' => 'ok', 'stock' => 70], 200),
            'https://junso.id/api/bridge/variants/*/price*' => Http::response(['status' => 'ok', 'price' => 92000], 200),
        ]);

        // 1. Push Stock ke 3 toko
        $this->actingAs($owner)
            ->post("/inventory/storefront/listings/{$seed['listings']['tiktok']->id}/stock", ['stock' => 72])
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->assertSame(72, $seed['listings']['tiktok']->fresh()->last_synced_stock);

        $this->actingAs($owner)
            ->post("/inventory/storefront/listings/{$seed['listings']['shopee']->id}/stock", ['stock' => 68])
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->assertSame(68, $seed['listings']['shopee']->fresh()->last_synced_stock);

        $this->actingAs($owner)
            ->post("/inventory/storefront/listings/{$seed['listings']['web_junso']->id}/stock", ['stock' => 70])
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->assertSame(70, $seed['listings']['web_junso']->fresh()->last_synced_stock);

        // 2. Push Harga ke 3 toko
        $this->actingAs($owner)
            ->post("/inventory/storefront/listings/{$seed['listings']['tiktok']->id}/price", ['price' => 95000, 'is_active' => true])
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->assertSame(95000, $seed['listings']['tiktok']->fresh()->channel_price);

        $this->actingAs($owner)
            ->post("/inventory/storefront/listings/{$seed['listings']['shopee']->id}/price", ['price' => 97000, 'is_active' => true])
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->assertSame(97000, $seed['listings']['shopee']->fresh()->channel_price);

        $this->actingAs($owner)
            ->post("/inventory/storefront/listings/{$seed['listings']['web_junso']->id}/price", ['price' => 92000, 'is_active' => false])
            ->assertRedirect()
            ->assertSessionHas('success');
        $webFresh = $seed['listings']['web_junso']->fresh();
        $this->assertSame(92000, $webFresh->channel_price);
        $this->assertFalse($webFresh->is_active);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/product/202309/products/1729111222333/prices/update'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/api/v2/product/update_price'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/api/bridge/variants/JNS-CLN-100/price'));
    }

    public function test_owner_can_create_push_and_end_promotions_across_all_three_stores(): void
    {
        $owner = $this->createUserWithRole(UserRole::Owner, [Permission::ProductsEdit, Permission::StockManage]);
        $seed = $this->seedConnectedStorefront();

        Http::fake([
            'https://open-api.tiktokglobalshop.com/promotion/202309/activities*' => function (Request $req) {
                if (str_contains($req->url(), '/deactivate')) {
                    return Http::response(['code' => 0, 'message' => 'Success'], 200);
                }
                if (str_contains($req->url(), '/products')) {
                    return Http::response(['code' => 0, 'message' => 'Success'], 200);
                }

                return Http::response(['code' => 0, 'data' => ['activity_id' => 'TT_ACT_9001']], 200);
            },
            'https://partner.shopeemobile.com/api/v2/discount/add_discount*' => Http::response([
                'error' => '',
                'response' => ['discount_id' => 8812345],
            ], 200),
            'https://partner.shopeemobile.com/api/v2/discount/add_discount_item*' => Http::response([
                'error' => '',
                'response' => ['discount_id' => 8812345],
            ], 200),
            'https://partner.shopeemobile.com/api/v2/discount/end_discount*' => Http::response([
                'error' => '',
                'response' => ['discount_id' => 8812345],
            ], 200),
            'https://junso.id/api/bridge/promotions/apply*' => Http::response([
                'status' => 'ok',
                'batch_id' => 'web-promo-01',
                'updated_count' => 1,
            ], 200),
        ]);

        $startsAt = now('Asia/Jakarta')->subMinutes(5)->format('Y-m-d\TH:i');
        $endsAt = now('Asia/Jakarta')->addDays(3)->format('Y-m-d\TH:i');

        $this->actingAs($owner)
            ->post('/inventory/storefront/promotions', [
                'title' => 'Promo Payday 20%',
                'channel_codes' => ['tiktok', 'shopee', 'web_junso'],
                'promo_type' => ChannelPromotion::TYPE_PERCENTAGE,
                'discount_percent' => 20,
                'purchase_limit' => 2,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'push_now' => true,
                'items' => [
                    ['master_sku_id' => $seed['sku']->id, 'quantity_limit' => 25],
                ],
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $promos = ChannelPromotion::query()->with('channel')->get()->keyBy(fn ($p) => $p->channel->code->value);
        $this->assertCount(3, $promos);

        $this->assertSame('TT_ACT_9001', $promos['tiktok']->external_promo_id);
        $this->assertSame(ChannelPromotion::STATUS_ACTIVE, $promos['tiktok']->status);
        $this->assertSame(80000, $seed['listings']['tiktok']->fresh()->promo_price);

        $this->assertSame('8812345', $promos['shopee']->external_promo_id);
        $this->assertSame(84000, $seed['listings']['shopee']->fresh()->promo_price);

        $this->assertSame('web-promo-01', $promos['web_junso']->external_promo_id);
        $this->assertSame(79200, $seed['listings']['web_junso']->fresh()->promo_price);

        // Akhiri promo di semua 3 toko
        foreach ($promos as $promo) {
            $this->actingAs($owner)
                ->post("/inventory/storefront/promotions/{$promo->id}/end")
                ->assertRedirect()
                ->assertSessionHas('success');
            $this->assertSame(ChannelPromotion::STATUS_ENDED, $promo->fresh()->status);
        }

        $this->assertNull($seed['listings']['tiktok']->fresh()->promo_price);
        $this->assertNull($seed['listings']['shopee']->fresh()->promo_price);
        $this->assertNull($seed['listings']['web_junso']->fresh()->promo_price);
    }

    public function test_unconfigured_channel_saves_promotion_gracefully_as_draft(): void
    {
        $owner = $this->createUserWithRole(UserRole::Owner, [Permission::ProductsEdit]);

        $shopee = Channel::query()->create([
            'code' => ChannelCode::Shopee->value,
            'name' => 'Shopee',
            'mode' => 'live',
            'is_active' => true,
        ]);
        $sku = MasterSku::query()->create([
            'sku' => 'JNS-SER-30',
            'name' => 'Junso Serum 30ml',
            'product_name' => 'Junso Serum',
            'price' => 150000,
            'stock_on_hand' => 40,
            'is_sellable' => true,
            'is_active' => true,
        ]);
        ChannelListing::query()->create([
            'channel_id' => $shopee->id,
            'master_sku_id' => $sku->id,
            'external_product_id' => '123456',
            'external_variant_id' => '0',
            'external_sku' => 'JNS-SER-30',
            'channel_price' => 150000,
        ]);

        $this->actingAs($owner)
            ->post('/inventory/storefront/promotions', [
                'title' => 'Draf Promo Shopee',
                'channel_codes' => ['shopee'],
                'promo_type' => ChannelPromotion::TYPE_FIXED_PRICE,
                'starts_at' => now('Asia/Jakarta')->addHours(2)->format('Y-m-d\TH:i'),
                'ends_at' => now('Asia/Jakarta')->addDays(2)->format('Y-m-d\TH:i'),
                'push_now' => false,
                'items' => [
                    ['master_sku_id' => $sku->id, 'promo_price' => 129000],
                ],
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $promo = ChannelPromotion::query()->firstOrFail();
        $this->assertSame(ChannelPromotion::STATUS_DRAFT, $promo->status);
        $this->assertSame(129000, $promo->items_json[0]['promo_price']);
    }

    public function test_karyawan_without_permissions_cannot_mutate_storefront_stock_price_or_promos(): void
    {
        $karyawan = $this->createUserWithRole(UserRole::Karyawan);
        $seed = $this->seedConnectedStorefront();
        $listing = $seed['listings']['tiktok'];

        $this->actingAs($karyawan)
            ->postJson("/inventory/storefront/listings/{$listing->id}/stock", ['stock' => 99])
            ->assertForbidden();

        $this->actingAs($karyawan)
            ->postJson("/inventory/storefront/listings/{$listing->id}/price", ['price' => 88000])
            ->assertForbidden();

        $this->actingAs($karyawan)
            ->postJson('/inventory/storefront/promotions', [
                'title' => 'Unauthorized Promo',
                'channel_codes' => ['tiktok'],
                'promo_type' => ChannelPromotion::TYPE_PERCENTAGE,
                'discount_percent' => 10,
                'starts_at' => now('Asia/Jakarta')->addHour()->format('Y-m-d\TH:i'),
                'ends_at' => now('Asia/Jakarta')->addDay()->format('Y-m-d\TH:i'),
                'items' => [['master_sku_id' => $seed['sku']->id]],
            ])
            ->assertForbidden();
    }
}
