<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\Channels\WebsiteJunsoAdapter;
use App\Services\CrmSettingsService;
use App\Services\TikTokAffiliateSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RealDataGuardsTest extends TestCase
{
    use RefreshDatabase;

    private function tiktokChannel(): Channel
    {
        app(CrmSettingsService::class)->update([
            'tiktok_app_key' => 'test_app_key',
            'tiktok_app_secret' => 'test_app_secret',
        ]);

        return Channel::query()->create([
            'code' => ChannelCode::TikTok->value,
            'name' => 'TikTok Shop',
            'mode' => 'live',
            'is_active' => true,
            'external_shop_id' => '7494241213238052647',
            'access_token' => 'live_token',
            'token_expires_at' => now()->addDays(5),
            'credentials' => ['shop_cipher' => 'ROW_TEST'],
        ]);
    }

    public function test_cancelled_website_orders_have_no_payout(): void
    {
        $adapter = app(WebsiteJunsoAdapter::class);
        $base = ['id' => 9, 'order_number' => 'JNS-1', 'total' => 287500, 'customer' => ['name' => 'A']];

        $this->assertSame(0, $adapter->normalizeOrder($base + ['status' => 'dibatalkan'])['net_payout']);
        $this->assertSame(287500, $adapter->normalizeOrder($base + ['status' => 'selesai'])['net_payout']);
    }

    public function test_tiktok_product_weight_comes_from_official_package_weight(): void
    {
        $this->assertSame(350, TikTokShopAdapter::weightToGrams(['value' => '0.35', 'unit' => 'KILOGRAM']));
        $this->assertSame(120, TikTokShopAdapter::weightToGrams(['value' => '120', 'unit' => 'GRAM']));
        $this->assertSame(0, TikTokShopAdapter::weightToGrams([]));

        $channel = $this->tiktokChannel();
        Http::fake([
            '*/product/202309/products/search*' => Http::response(['code' => 0, 'data' => ['products' => [
                ['id' => 'P1', 'title' => 'Paket', 'status' => 'ACTIVATE', 'skus' => [['id' => 'S1', 'seller_sku' => 'PK1', 'price' => ['tax_exclusive_price' => '100000'], 'inventory' => [['quantity' => 3]]]]],
            ], 'next_page_token' => '']]),
            '*/product/202309/products/P1*' => Http::response(['code' => 0, 'data' => ['package_weight' => ['value' => '0.35', 'unit' => 'KILOGRAM']]]),
        ]);

        $items = app(TikTokShopAdapter::class)->fetchProducts($channel);
        $this->assertSame(350, $items[0]['weight_grams']);
    }

    public function test_unknown_tiktok_weight_is_zero_not_a_guess(): void
    {
        $channel = $this->tiktokChannel();
        Http::fake(['*' => Http::response(['code' => 106001, 'message' => 'error'])]);

        $this->assertSame(0, app(TikTokShopAdapter::class)->productPackageWeightGrams($channel, 'P9'));
    }

    public function test_missing_affiliate_scope_is_logged_once_not_every_check(): void
    {
        $this->tiktokChannel();
        Http::fake(['*' => Http::response(['code' => 105005, 'message' => 'Access denied: scope not granted'])]);

        $service = app(TikTokAffiliateSyncService::class);
        $this->assertFalse($service->sync(30, true)['ok']);
        Cache::forget('junso.tiktok_affiliate.recent');
        $this->assertFalse($service->sync(30, true)['ok']);

        $this->assertDatabaseCount('sync_logs', 1);
    }
}
