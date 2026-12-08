<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\OmnichannelOrder;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\CrmSettingsService;
use App\Services\ErpReportService;
use App\Services\OmnichannelSyncService;
use App\Services\TikTokFinanceSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class TikTokFinanceSyncTest extends TestCase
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

    /**
     * @return array<string, mixed>
     */
    private function apiOrder(string $id, string $status = 'COMPLETED', array $extra = []): array
    {
        return array_merge([
            'id' => $id,
            'status' => $status,
            'create_time' => now()->subDays(3)->getTimestamp(),
            'payment' => [
                'total_amount' => '200000',
                'shipping_fee' => '10000',
                'seller_discount' => '5000',
                'platform_discount' => '3000',
            ],
            'recipient_address' => [
                'name' => 'Alya',
                'phone_number' => '(+62)81234567890',
                'district_info' => [
                    ['address_level' => 'L0', 'address_name' => 'Indonesia'],
                    ['address_level' => 'L1', 'address_name' => 'Jawa Barat'],
                    ['address_level' => 'L2', 'address_name' => 'Kota Bandung'],
                    ['address_level' => 'L3', 'address_name' => 'Coblong'],
                ],
            ],
            'line_items' => [
                ['seller_sku' => 'JNS-01', 'product_name' => 'Kaos', 'sale_price' => '198000', 'quantity' => 1],
            ],
        ], $extra);
    }

    public function test_tiktok_order_normalization_does_not_guess_fees(): void
    {
        $adapter = app(TikTokShopAdapter::class);

        $row = $adapter->normalizeOrder($this->apiOrder('1001'));
        $this->assertSame(0, $row['platform_fee']);
        $this->assertSame(200000, $row['net_payout']);
        $this->assertSame('pending', $row['fee_source']);
        $this->assertSame(8000, $row['discount_amount']);
        $this->assertSame('Kota Bandung', $row['shipping_city']);
        $this->assertFalse($row['is_sample']);

        $cancelled = $adapter->normalizeOrder($this->apiOrder('1002', 'CANCELLED'));
        $this->assertSame(0, $cancelled['net_payout']);
        $this->assertSame('none', $cancelled['fee_source']);

        $sample = $adapter->normalizeOrder($this->apiOrder('1003', 'COMPLETED', ['is_sample_order' => true]));
        $this->assertTrue($sample['is_sample']);
    }

    public function test_finance_sync_uses_official_settlement_estimate_and_keeps_them_on_resync(): void
    {
        $channel = $this->tiktokChannel();
        $sync = app(OmnichannelSyncService::class);
        $adapter = app(TikTokShopAdapter::class);

        foreach (['A1' => 'COMPLETED', 'B2' => 'AWAITING_SHIPMENT', 'C3' => 'CANCELLED', 'S4' => 'COMPLETED'] as $id => $status) {
            $sync->upsertNormalizedOrder($channel, $adapter->normalizeOrder($this->apiOrder($id, $status)), false);
        }
        OmnichannelOrder::query()->where('external_order_id', 'C3')->update(['fee_source' => null]);

        Http::fake([
            '*finance/202507/orders/unsettled*' => Http::response([
                'code' => 0,
                'data' => [
                    'next_page_token' => '',
                    'transactions' => [
                        ['type' => 'ORDER', 'order_id' => 'B2', 'est_settlement_amount' => '170000', 'est_revenue_amount' => '195000', 'est_fee_tax_amount' => '-20000', 'est_shipping_cost_amount' => '-5000'],
                        ['type' => 'ADJUSTMENT', 'order_id' => 'B2', 'est_settlement_amount' => '-1000', 'est_revenue_amount' => '0', 'est_fee_tax_amount' => '-1000', 'est_shipping_cost_amount' => '0'],
                    ],
                ],
            ]),
            '*finance/202501/orders/A1/statement_transactions*' => Http::response([
                'code' => 0,
                'data' => [
                    'revenue_amount' => '195000',
                    'fee_and_tax_amount' => '-25000',
                    'shipping_cost_amount' => '-10000',
                    'settlement_amount' => '160000',
                    'sku_transactions' => [['sku_id' => '1']],
                ],
            ]),
            // Sampel gratis: penjual menanggung ongkir, dana cair minus.
            '*finance/202501/orders/S4/statement_transactions*' => Http::response([
                'code' => 0,
                'data' => [
                    'revenue_amount' => '0',
                    'fee_and_tax_amount' => '0',
                    'shipping_cost_amount' => '-53040',
                    'settlement_amount' => '-53040',
                    'sku_transactions' => [['sku_id' => '1']],
                ],
            ]),
        ]);

        $res = app(TikTokFinanceSyncService::class)->sync();
        $this->assertTrue($res['ok']);
        $this->assertSame(2, $res['settled']);
        $this->assertSame(1, $res['estimated']);

        $a = OmnichannelOrder::query()->where('external_order_id', 'A1')->firstOrFail();
        $this->assertSame(35000, $a->platform_fee);
        $this->assertSame(160000, $a->net_payout);
        $this->assertSame('tiktok_settled', $a->fee_source);

        $b = OmnichannelOrder::query()->where('external_order_id', 'B2')->firstOrFail();
        $this->assertSame(26000, $b->platform_fee);
        $this->assertSame(169000, $b->net_payout);
        $this->assertSame('tiktok_estimate', $b->fee_source);

        $c = OmnichannelOrder::query()->where('external_order_id', 'C3')->firstOrFail();
        $this->assertSame(0, $c->net_payout);
        $this->assertSame('none', $c->fee_source);

        $s = OmnichannelOrder::query()->where('external_order_id', 'S4')->firstOrFail();
        $this->assertSame(-53040, $s->net_payout);

        // Sinkron pesanan berikutnya tidak boleh menimpa angka resmi.
        $sync->upsertNormalizedOrder($channel, $adapter->normalizeOrder($this->apiOrder('A1')), false);
        $a->refresh();
        $this->assertSame(35000, $a->platform_fee);
        $this->assertSame(160000, $a->net_payout);
        $this->assertSame('tiktok_settled', $a->fee_source);

        // ... kecuali pesanan itu kemudian dibatalkan.
        $sync->upsertNormalizedOrder($channel, $adapter->normalizeOrder($this->apiOrder('B2', 'CANCELLED')), false);
        $b->refresh();
        $this->assertSame(0, $b->net_payout);
        $this->assertSame('none', $b->fee_source);
    }

    public function test_finance_sync_reports_missing_scope_honestly(): void
    {
        $channel = $this->tiktokChannel();
        app(OmnichannelSyncService::class)->upsertNormalizedOrder(
            $channel,
            app(TikTokShopAdapter::class)->normalizeOrder($this->apiOrder('X9')),
            false
        );

        Http::fake([
            '*finance/*' => Http::response(['code' => 105005, 'message' => 'Access denied: scope not granted']),
        ]);

        $res = app(TikTokFinanceSyncService::class)->sync();
        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('seller.finance.info', $res['message']);
        $this->assertDatabaseHas('sync_logs', ['topic' => 'finance.fees', 'status' => 'failed']);
        $this->assertSame('pending', OmnichannelOrder::query()->where('external_order_id', 'X9')->value('fee_source'));
    }

    public function test_api_calls_retry_with_backoff_when_rate_limited(): void
    {
        Sleep::fake();
        $channel = $this->tiktokChannel();

        $calls = 0;
        Http::fake(function (Request $request) use (&$calls) {
            if (! str_contains($request->url(), 'statement_transactions')) {
                return Http::response(['code' => 0, 'data' => []]);
            }
            $calls++;

            return $calls === 1
                ? Http::response(['code' => 36009002, 'message' => 'Too many requests'], 429)
                : Http::response(['code' => 0, 'data' => [
                    'revenue_amount' => '100',
                    'fee_and_tax_amount' => '-10',
                    'shipping_cost_amount' => '0',
                    'settlement_amount' => '90',
                    'sku_transactions' => [['sku_id' => '1']],
                ]]);
        });

        $res = app(TikTokShopAdapter::class)->fetchOrderStatementTransactions($channel, 'R1');

        $this->assertSame(2, $calls);
        $this->assertTrue($res['ok']);
        $this->assertSame(90, $res['settlement_amount']);
        Sleep::assertSleptTimes(1);
    }

    public function test_partially_shipping_maps_to_shipped(): void
    {
        $row = app(TikTokShopAdapter::class)->normalizeOrder($this->apiOrder('P1', 'PARTIALLY_SHIPPING'));
        $this->assertSame(UnifiedOrderStatus::Shipped, $row['status_unified']);
    }

    public function test_free_sample_orders_are_not_counted_as_sales_but_their_cost_stays(): void
    {
        $channel = $this->tiktokChannel();
        $sync = app(OmnichannelSyncService::class);
        $adapter = app(TikTokShopAdapter::class);

        $sync->upsertNormalizedOrder($channel, $adapter->normalizeOrder($this->apiOrder('SALE1')), false);
        $sync->upsertNormalizedOrder($channel, $adapter->normalizeOrder($this->apiOrder('SAMPLE1', 'COMPLETED', [
            'is_sample_order' => true,
            'payment' => ['total_amount' => '0'],
        ])), false);
        OmnichannelOrder::query()->where('external_order_id', 'SAMPLE1')->update([
            'net_payout' => -53040,
            'platform_fee' => 53040,
            'fee_source' => 'tiktok_settled',
        ]);

        $summary = app(ErpReportService::class)->buildSummary();

        $this->assertSame(1, $summary['kpis']['orders_count']);
        $this->assertSame(1, $summary['kpis']['sample_orders_count']);
        // Ongkir sampel yang ditanggung penjual tetap mengurangi dana cair.
        $this->assertSame(200000 - 53040, $summary['kpis']['net_payout']);
    }
}
