<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\RfmSegment;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\CrmCustomer;
use App\Models\InventoryMovement;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\SkuBundleItem;
use App\Models\User;
use App\Services\CrmSettingsService;
use App\Services\InventoryService;
use App\Services\OmnichannelSyncService;
use App\Services\RfmAnalyzerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OmnichannelHubTest extends TestCase
{
    use RefreshDatabase;

    public function test_junso_webhook_verifies_hmac_and_prevents_duplicate_stock_deduction(): void
    {
        app(CrmSettingsService::class)->update([
            'junso_web_base_url' => 'http://127.0.0.1:8000',
            'junso_bridge_secret' => 'test-secret-123',
            'auto_sync_stock' => true,
        ]);

        app(OmnichannelSyncService::class)->ensureDefaultChannels();

        $sku = MasterSku::query()->create([
            'sku' => 'JUNSOFW',
            'name' => 'Daily Face Cleanser',
            'product_name' => 'Daily Face Cleanser',
            'price' => 279000,
            'weight_grams' => 100,
            'stock_on_hand' => 20,
            'safety_buffer' => 2,
        ]);

        Http::fake([
            '127.0.0.1:8000/api/bridge/orders*' => Http::response([
                'data' => [[
                    'id' => 77,
                    'order_number' => 'JNS-20261201-0077',
                    'status' => 'diproses',
                    'subtotal' => 558000,
                    'member_discount' => 0,
                    'voucher_discount' => 0,
                    'shipping_cost' => 0,
                    'total' => 558000,
                    'customer' => [
                        'user_id' => 12,
                        'name' => 'Rafi Ahmad',
                        'email' => 'rafi@example.com',
                        'phone' => '081211223344',
                        'city' => 'Jakarta',
                    ],
                    'items' => [[
                        'product_variant_id' => 1,
                        'product_name' => 'Daily Face Cleanser',
                        'sku' => 'JUNSOFW',
                        'price' => 279000,
                        'qty' => 2,
                        'line_total' => 558000,
                    ]],
                    'created_at' => now()->toIso8601String(),
                ]],
                'meta' => ['current_page' => 1, 'last_page' => 1, 'total' => 1],
            ], 200),
        ]);

        $body = json_encode([
            'event' => 'order.paid',
            'data' => ['order_id' => 77, 'order_number' => 'JNS-20261201-0077'],
        ], JSON_UNESCAPED_SLASHES) ?: '{}';

        $timestamp = (string) time();
        $signature = hash_hmac('sha256', $timestamp.'.POST./webhooks/junso.'.$body, 'test-secret-123');

        // Reject invalid signature
        $this->withHeaders([
            'X-Bridge-Timestamp' => $timestamp,
            'X-Bridge-Signature' => 'invalid-signature',
            'X-Bridge-Event' => 'order.paid',
        ])->postJson('/webhooks/junso', json_decode($body, true))->assertStatus(401);

        // Send valid webhook twice — idempotent deduction!
        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_BRIDGE_TIMESTAMP' => $timestamp,
            'HTTP_X_BRIDGE_SIGNATURE' => $signature,
            'HTTP_X_BRIDGE_EVENT' => 'order.paid',
        ];

        $this->call('POST', '/webhooks/junso', [], [], [], $headers, $body)
            ->assertOk()
            ->assertJson(['ok' => true]);

        $this->call('POST', '/webhooks/junso', [], [], [], $headers, $body)
            ->assertOk()
            ->assertJson(['ok' => true]);

        $sku->refresh();
        $this->assertSame(18, $sku->stock_on_hand);
        $this->assertSame(1, InventoryMovement::query()->where('master_sku_id', $sku->id)->count());

        $customer = CrmCustomer::query()->where('phone_normalized', '6281211223344')->first();
        $this->assertNotNull($customer);
        $this->assertSame(1, $customer->orders_count);
        $this->assertSame(558000, $customer->total_spent);
    }

    public function test_bundle_stock_calculation_deduction_and_cancellation_restore(): void
    {
        $sync = app(OmnichannelSyncService::class);
        $sync->ensureDefaultChannels();

        $cleanser = MasterSku::query()->create([
            'sku' => 'JUNSOFW',
            'name' => 'Cleanser',
            'product_name' => 'Cleanser',
            'price' => 279000,
            'stock_on_hand' => 10,
            'safety_buffer' => 2,
        ]);
        $serum = MasterSku::query()->create([
            'sku' => 'JUNSOTS',
            'name' => 'Serum',
            'product_name' => 'Serum',
            'price' => 398000,
            'stock_on_hand' => 6,
            'safety_buffer' => 1,
        ]);
        $bundle = MasterSku::query()->create([
            'sku' => 'KIT-DUO',
            'name' => 'Acne Duo Kit',
            'product_name' => 'Acne Duo Kit',
            'price' => 620000,
            'stock_on_hand' => 0,
            'safety_buffer' => 1,
            'is_bundle' => true,
        ]);

        SkuBundleItem::query()->create(['bundle_sku_id' => $bundle->id, 'component_sku_id' => $cleanser->id, 'qty' => 1]);
        SkuBundleItem::query()->create(['bundle_sku_id' => $bundle->id, 'component_sku_id' => $serum->id, 'qty' => 2]);

        // min(10/1, 6/2) = 3
        $this->assertSame(3, $bundle->effectiveStock());

        $shopee = Channel::query()->where('code', ChannelCode::Shopee->value)->firstOrFail();

        $order = $sync->upsertNormalizedOrder($shopee, [
            'external_order_id' => 'SHP-BUNDLE-1',
            'order_number' => 'SHP-BUNDLE-1',
            'status_unified' => UnifiedOrderStatus::ReadyToShip,
            'status_raw' => 'READY_TO_SHIP',
            'subtotal' => 620000,
            'gross_amount' => 620000,
            'net_payout' => 580000,
            'buyer_name' => 'Budi',
            'buyer_phone' => '081199887766',
            'ordered_at' => now()->toIso8601String(),
            'items' => [[
                'sku' => 'KIT-DUO',
                'product_name' => 'Acne Duo Kit',
                'qty' => 1,
                'unit_price' => 620000,
                'line_total' => 620000,
            ]],
        ]);

        $this->assertSame(9, $cleanser->fresh()->stock_on_hand);
        $this->assertSame(4, $serum->fresh()->stock_on_hand);
        $this->assertSame(2, $bundle->fresh()->effectiveStock());

        // Cancel order restores component stocks cleanly
        $sync->upsertNormalizedOrder($shopee, [
            'external_order_id' => 'SHP-BUNDLE-1',
            'order_number' => 'SHP-BUNDLE-1',
            'status_unified' => UnifiedOrderStatus::Cancelled,
            'status_raw' => 'CANCELLED',
            'subtotal' => 620000,
            'gross_amount' => 620000,
            'net_payout' => 0,
            'buyer_name' => 'Budi',
            'buyer_phone' => '081199887766',
            'ordered_at' => $order->ordered_at->toIso8601String(),
        ]);

        $this->assertSame(10, $cleanser->fresh()->stock_on_hand);
        $this->assertSame(6, $serum->fresh()->stock_on_hand);
    }

    public function test_rfm_classification_and_ai_insight_and_sandbox_shipping(): void
    {
        $user = User::factory()->create();
        $sync = app(OmnichannelSyncService::class);
        $sync->ensureDefaultChannels();

        $shopee = Channel::query()->where('code', ChannelCode::Shopee->value)->firstOrFail();

        $customer = CrmCustomer::query()->create([
            'name' => 'Fajar Setiawan',
            'phone_normalized' => CrmCustomer::normalizePhone('0812-3344-5566'),
            'skin_type' => 'Berminyak & Berjerawat',
            'goals' => ['Mengurangi Jerawat'],
        ]);

        for ($i = 1; $i <= 4; $i++) {
            OmnichannelOrder::query()->create([
                'channel_id' => $shopee->id,
                'crm_customer_id' => $customer->id,
                'external_order_id' => 'SHP-'.$i,
                'order_number' => 'SHP-'.$i,
                'status_unified' => $i === 4 ? UnifiedOrderStatus::ReadyToShip : UnifiedOrderStatus::Completed,
                'status_raw' => 'READY_TO_SHIP',
                'subtotal' => 450000,
                'gross_amount' => 450000,
                'net_payout' => 420750,
                'buyer_name' => 'Fajar Setiawan',
                'ordered_at' => now()->subDays(5),
            ]);
        }

        $updated = app(RfmAnalyzerService::class)->recalculate($customer);
        $this->assertSame(RfmSegment::Champions, $updated->rfm_segment);
        $this->assertSame(1800000, $updated->total_spent);

        $this->actingAs($user)
            ->postJson("/customers/{$customer->id}/ai-insight")
            ->assertOk()
            ->assertJsonStructure([
                'provider',
                'model',
                'summary',
                'next_best_action',
                'product_recommendations',
                'whatsapp_script',
            ]);

        $this->assertNotNull($customer->fresh()->ai_notes);

        $readyOrder = OmnichannelOrder::query()->where('order_number', 'SHP-4')->firstOrFail();
        $this->actingAs($user)
            ->post("/orders/{$readyOrder->id}/ship")
            ->assertRedirect();

        $readyOrder->refresh();
        $this->assertSame(UnifiedOrderStatus::Shipped, $readyOrder->status_unified);
        $this->assertStringStartsWith('SHP-JNS-', (string) $readyOrder->airwaybill_number);
    }

    public function test_manual_stock_adjustment_pushes_effective_stock_minus_buffer_to_web_bridge(): void
    {
        $user = User::factory()->create();
        app(CrmSettingsService::class)->update([
            'junso_web_base_url' => 'http://127.0.0.1:8000',
            'junso_bridge_secret' => 'bridge-secret-xyz',
            'auto_sync_stock' => true,
        ]);

        app(OmnichannelSyncService::class)->ensureDefaultChannels();
        $web = Channel::query()->where('code', ChannelCode::WebJunso->value)->firstOrFail();

        $sku = MasterSku::query()->create([
            'sku' => 'JUNSOSS',
            'name' => 'Sun Shield Spray',
            'product_name' => 'Sun Shield Spray',
            'price' => 389000,
            'stock_on_hand' => 10,
            'safety_buffer' => 2,
        ]);

        $listing = ChannelListing::query()->create([
            'channel_id' => $web->id,
            'master_sku_id' => $sku->id,
            'external_product_id' => '2',
            'external_variant_id' => '2',
            'external_sku' => 'JUNSOSS',
            'sync_stock' => true,
        ]);

        Http::fake([
            '127.0.0.1:8000/api/bridge/variants/JUNSOSS/stock' => Http::response([
                'sku' => 'JUNSOSS',
                'stock' => 13,
            ], 200),
        ]);

        $this->actingAs($user)
            ->post("/inventory/skus/{$sku->id}/adjust", [
                'delta' => 5,
                'note' => 'Restock gudang',
            ])
            ->assertRedirect();

        $this->assertSame(15, $sku->fresh()->stock_on_hand);
        // 15 stock - 2 buffer = 13 pushed
        $this->assertSame(13, $listing->fresh()->last_synced_stock);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/api/bridge/variants/JUNSOSS/stock')
            && $request['stock'] === 13);
    }
}
