<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\Permission;
use App\Enums\RfmSegment;
use App\Enums\TaskStatus;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\CrmCustomer;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\InventoryMovement;
use App\Models\LoginAuditLog;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\PurchaseOrder;
use App\Models\SkuBundleItem;
use App\Models\StockBatch;
use App\Models\StockOpname;
use App\Models\SyncLog;
use App\Models\User;
use App\Services\CaptchaService;
use App\Services\Channels\WebsiteJunsoAdapter;
use App\Services\CrmSettingsService;
use App\Services\OmnichannelSyncService;
use App\Services\RfmAnalyzerService;
use App\Support\SpreadsheetReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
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
                'data' => [
                    [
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
                        'items' => [
                            [
                                'product_variant_id' => 1,
                                'product_name' => 'Daily Face Cleanser',
                                'sku' => 'JUNSOFW',
                                'price' => 279000,
                                'qty' => 2,
                                'line_total' => 558000,
                            ],
                        ],
                        'created_at' => now()->toIso8601String(),
                    ],
                ],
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
            'items' => [
                [
                    'sku' => 'KIT-DUO',
                    'product_name' => 'Acne Duo Kit',
                    'qty' => 1,
                    'unit_price' => 620000,
                    'line_total' => 620000,
                ],
            ],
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
        $user = User::factory()->create(['role' => UserRole::Karyawan]);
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

        // Tanpa koneksi API resmi Shopee, pengiriman harus ditolak jujur (tidak boleh membuat resi sandbox palsu).
        $this->actingAs($user)
            ->post("/orders/{$readyOrder->id}/ship")
            ->assertRedirect()
            ->assertSessionHas('error');

        $readyOrder->refresh();
        $this->assertSame(UnifiedOrderStatus::ReadyToShip, $readyOrder->status_unified);
        $this->assertNull($readyOrder->airwaybill_number);

        // Setelah kredensial API resmi terpasang, pengiriman memakai API Shopee Production dan menyimpan resi asli.
        app(CrmSettingsService::class)->update([
            'shopee_partner_id' => '998877',
            'shopee_partner_key' => 'shopee-live-secret',
            'shopee_env' => 'production',
        ]);
        $shopee->update([
            'external_shop_id' => '556677',
            'access_token' => 'live-access-token',
            'token_expires_at' => now()->addHours(3),
        ]);

        Http::fake([
            'https://partner.shopeemobile.com/api/v2/logistics/ship_order*' => Http::response(['error' => '']),
            'https://partner.shopeemobile.com/api/v2/logistics/get_tracking_number*' => Http::response([
                'error' => '',
                'response' => ['tracking_number' => 'SPXID0699887766'],
            ]),
        ]);

        $this->actingAs($user)
            ->post("/orders/{$readyOrder->id}/ship")
            ->assertRedirect()
            ->assertSessionHas('success');

        $readyOrder->refresh();
        $this->assertSame(UnifiedOrderStatus::Shipped, $readyOrder->status_unified);
        $this->assertSame('SPXID0699887766', $readyOrder->airwaybill_number);
    }

    public function test_manual_stock_adjustment_pushes_effective_stock_minus_buffer_to_web_bridge(): void
    {
        $user = User::factory()->create(['role' => UserRole::Karyawan]);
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

    public function test_dashboard_excludes_unpaid_and_cancelled_from_revenue_and_exports_csv(): void
    {
        $user = User::factory()->create(['role' => UserRole::Owner]);
        $sync = app(OmnichannelSyncService::class);
        $sync->ensureDefaultChannels();

        $web = Channel::query()->where('code', ChannelCode::WebJunso->value)->firstOrFail();
        $shopee = Channel::query()->where('code', ChannelCode::Shopee->value)->firstOrFail();

        $sync->upsertNormalizedOrder($web, [
            'external_order_id' => '101',
            'order_number' => 'JNS-PAID-1',
            'status_unified' => UnifiedOrderStatus::Completed,
            'status_raw' => 'selesai',
            'subtotal' => 279000,
            'gross_amount' => 279000,
            'net_payout' => 279000,
            'buyer_name' => 'Pembeli Lunas',
            'ordered_at' => now()->toIso8601String(),
            'items' => [['sku' => 'JUNSOFW', 'product_name' => 'Daily Face Cleanser', 'qty' => 2, 'unit_price' => 279000, 'line_total' => 558000]],
        ], affectStock: false);

        $sync->upsertNormalizedOrder($shopee, [
            'external_order_id' => '102',
            'order_number' => 'SHP-CANCEL-1',
            'status_unified' => UnifiedOrderStatus::Cancelled,
            'status_raw' => 'CANCELLED',
            'subtotal' => 389000,
            'gross_amount' => 389000,
            'net_payout' => 0,
            'buyer_name' => 'Pembeli Batal',
            'ordered_at' => now()->toIso8601String(),
            'items' => [['sku' => 'JUNSOSS', 'product_name' => 'Sun Shield', 'qty' => 1, 'unit_price' => 389000, 'line_total' => 389000]],
        ], affectStock: false);

        $sync->upsertNormalizedOrder($shopee, [
            'external_order_id' => '103',
            'order_number' => 'SHP-UNPAID-1',
            'status_unified' => UnifiedOrderStatus::Unpaid,
            'status_raw' => 'UNPAID',
            'subtotal' => 398000,
            'gross_amount' => 398000,
            'net_payout' => 0,
            'buyer_name' => 'Pembeli Unpaid',
            'ordered_at' => now()->toIso8601String(),
        ], affectStock: false);

        $this->actingAs($user)
            ->get('/owner')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('owner/dashboard')
                ->where('kpis.gross_revenue', 279000)
                ->where('kpis.total_orders', 1)
                ->where('kpis.cancelled_count', 1)
                ->where('kpis.unpaid_count', 1)
                ->where('bestSellers.0.sku', 'JUNSOFW')
                ->where('bestSellers.0.qty', 2));

        $csv = $this->actingAs($user)->get('/reports/export');
        $csv->assertOk();
        $content = $this->xlsxText($csv);
        $this->assertStringContainsString('JNS-PAID-1', $content);
        $this->assertStringNotContainsString('SHP-CANCEL-1', $content);
        $this->assertStringNotContainsString('SHP-UNPAID-1', $content);
    }

    public function test_historical_web_sync_reconciles_stock_without_double_deducting_past_orders(): void
    {
        app(CrmSettingsService::class)->update([
            'junso_web_base_url' => 'http://127.0.0.1:8000',
            'junso_bridge_secret' => 'sec-123',
        ]);

        $sync = app(OmnichannelSyncService::class);
        $sync->ensureDefaultChannels();
        $web = Channel::query()->where('code', ChannelCode::WebJunso->value)->firstOrFail();

        Http::fake([
            '127.0.0.1:8000/api/bridge/products' => Http::response([
                'data' => [
                    [
                        'id' => 1,
                        'name' => 'Junso Daily Face Cleanser',
                        'slug' => 'face-cleanser',
                        'is_active' => true,
                        'category' => 'Cleanser',
                        'variants' => [
                            [
                                'id' => 1,
                                'name' => '100 ml',
                                'sku' => 'JUNSOFW',
                                'price' => 279000,
                                'weight_grams' => 100,
                                'stock' => 85,
                                'is_active' => true,
                            ],
                        ],
                    ],
                ],
            ], 200),
            '127.0.0.1:8000/api/bridge/orders*' => Http::response([
                'data' => [
                    [
                        'id' => 5,
                        'order_number' => 'JNS-20260805-0001',
                        'status' => 'selesai',
                        'subtotal' => 1395000,
                        'member_discount' => 139500,
                        'voucher_discount' => 0,
                        'shipping_cost' => 8500,
                        'total' => 1264000,
                        'customer' => ['user_id' => 5, 'name' => 'Samuel'],
                        'items' => [
                            [
                                'product_variant_id' => 1,
                                'product_name' => 'Junso Daily Face Cleanser',
                                'sku' => 'JUNSOFW',
                                'price' => 279000,
                                'qty' => 5,
                                'line_total' => 1395000,
                            ],
                        ],
                        'created_at' => now()->subMonths(3)->toIso8601String(),
                    ],
                ],
                'meta' => ['current_page' => 1, 'last_page' => 1, 'total' => 1],
            ], 200),
        ]);

        $sync->syncProducts($web);
        $sync->syncOrders($web);

        // Stok website 85 tidak boleh terpotong ulang oleh order historis 3 bulan lalu
        $this->assertSame(85, MasterSku::query()->where('sku', 'JUNSOFW')->value('stock_on_hand'));
    }

    public function test_dashboard_aggregates_daily_monthly_yearly_reports_and_exports_period_csv(): void
    {
        $user = User::query()->create([
            'name' => 'Owner Test',
            'email' => 'owner-report@junso.id',
            'role' => UserRole::Owner,
            'password' => bcrypt('password'),
        ]);

        $sync = app(OmnichannelSyncService::class);
        $sync->ensureDefaultChannels();

        $web = Channel::query()->where('code', ChannelCode::WebJunso->value)->firstOrFail();
        $shopee = Channel::query()->where('code', ChannelCode::Shopee->value)->firstOrFail();

        $sync->upsertNormalizedOrder($web, [
            'external_order_id' => '201',
            'order_number' => 'JNS-2025-1',
            'status_unified' => UnifiedOrderStatus::Completed,
            'status_raw' => 'selesai',
            'subtotal' => 200000,
            'gross_amount' => 200000,
            'net_payout' => 200000,
            'buyer_name' => 'Buyer 2025',
            'ordered_at' => '2025-11-10T05:00:00Z',
            'items' => [['sku' => 'JUNSOFW', 'product_name' => 'Cleanser', 'qty' => 1, 'unit_price' => 200000, 'line_total' => 200000]],
        ], affectStock: false);

        $sync->upsertNormalizedOrder($web, [
            'external_order_id' => '202',
            'order_number' => 'JNS-2026-07',
            'status_unified' => UnifiedOrderStatus::Completed,
            'status_raw' => 'selesai',
            'subtotal' => 300000,
            'gross_amount' => 300000,
            'net_payout' => 300000,
            'buyer_name' => 'Buyer Jul 2026',
            'ordered_at' => '2026-07-02T05:00:00Z',
            'items' => [['sku' => 'JUNSOFW', 'product_name' => 'Cleanser', 'qty' => 1, 'unit_price' => 300000, 'line_total' => 300000]],
        ], affectStock: false);

        $sync->upsertNormalizedOrder($shopee, [
            'external_order_id' => '203',
            'order_number' => 'SHP-2026-08',
            'status_unified' => UnifiedOrderStatus::Completed,
            'status_raw' => 'COMPLETED',
            'subtotal' => 450000,
            'platform_fee' => 25000,
            'gross_amount' => 450000,
            'net_payout' => 425000,
            'buyer_name' => 'Buyer Agu 2026',
            'ordered_at' => '2026-08-05T05:00:00Z',
            'items' => [['sku' => 'JUNSOSS', 'product_name' => 'Sunscreen', 'qty' => 2, 'unit_price' => 225000, 'line_total' => 450000]],
        ], affectStock: false);

        $this->actingAs($user)
            ->get('/owner')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('owner/dashboard')
                ->has('reports.daily', 3)
                ->has('reports.monthly', 3)
                ->has('reports.yearly', 2)
                ->where('reports.yearly.0.key', '2025')
                ->where('reports.yearly.0.gross_amount', 200000)
                ->where('reports.yearly.1.key', '2026')
                ->where('reports.yearly.1.gross_amount', 750000)
                ->where('reports.yearly.1.channels.web_junso.gross', 300000)
                ->where('reports.yearly.1.channels.shopee.gross', 450000)
                ->where('reports.monthly.2.growth_pct', 50));

        $monthlyCsv = $this->actingAs($user)->get('/reports/export?mode=monthly');
        $monthlyCsv->assertOk();
        $this->assertStringContainsString('Agu 2026', $this->xlsxText($monthlyCsv));

        $yearlyCsv = $this->actingAs($user)->get('/reports/export?mode=yearly');
        $yearlyCsv->assertOk();
        $this->assertStringContainsString('2026,2,3,300000,450000,0,750000', $this->xlsxText($yearlyCsv));
    }

    public function test_login_requires_valid_captcha_blocks_brute_force_and_logs_audit(): void
    {
        $user = User::query()->create([
            'name' => 'Owner Aman',
            'email' => 'owner-safe@junso.id',
            'role' => UserRole::Owner,
            'is_active' => true,
            'password' => 'Aman12345',
        ]);

        // Endpoint gambar CAPTCHA harus menghasilkan PNG & headers keamanan
        $captchaResp = $this->get('/auth/captcha');
        $captchaResp->assertOk();
        $this->assertSame('image/png', $captchaResp->headers->get('Content-Type'));
        $this->assertSame('SAMEORIGIN', $captchaResp->headers->get('X-Frame-Options'));
        $this->assertSame('nosniff', $captchaResp->headers->get('X-Content-Type-Options'));

        // CAPTCHA salah ditolak & tercatat di audit log
        $this->post('/login', [
            'email' => 'owner-safe@junso.id',
            'password' => 'Aman12345',
            'captcha' => 'SALAH',
        ])->assertSessionHasErrors('captcha');
        $this->assertGuest();
        $this->assertSame(1, LoginAuditLog::query()->where('event', 'captcha_failed')->count());

        // Uji CAPTCHA valid sekali pakai + cek email tidak terdaftar vs kata sandi salah + brute-force 5x gagal
        $captchaService = app(CaptchaService::class);
        $missingCode = $captchaService->issue($this->app['session.store']);
        $this->post('/login', [
            'email' => 'tidak-ada@junso.id',
            'password' => 'Aman12345',
            'captcha' => $missingCode,
        ])->assertSessionHasErrors('email');

        for ($i = 0; $i < 4; $i++) {
            $code = $captchaService->issue($this->app['session.store']);
            $this->post('/login', [
                'email' => 'owner-safe@junso.id',
                'password' => 'WrongPass123',
                'captcha' => $code,
            ])->assertSessionHasErrors('password');
        }

        // Percobaan ke-6 harus terkunci oleh RateLimiter walaupun CAPTCHA valid
        $code6 = $captchaService->issue($this->app['session.store']);
        $this->post('/login', [
            'email' => 'owner-safe@junso.id',
            'password' => 'Aman12345',
            'captcha' => $code6,
        ])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertSame(1, LoginAuditLog::query()->where('event', 'locked_out')->count());

        // Email baru dengan CAPTCHA valid & akun aktif berhasil masuk
        $activeCode = $captchaService->issue($this->app['session.store']);
        $this->post('/login', [
            'email' => 'owner-safe@junso.id',
            'password' => 'Aman12345',
            'captcha' => $activeCode,
        ], ['REMOTE_ADDR' => '10.10.0.55'])->assertRedirect('/owner');

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->last_login_at);
        $this->assertSame(1, LoginAuditLog::query()->where('event', 'login_success')->count());

        // Akun yang dinonaktifkan ditolak di tengah sesi
        $user->update(['is_active' => false]);
        $this->get('/')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_role_permissions_restrict_karyawan_from_financial_reports_settings_and_users(): void
    {
        $admin = User::query()->create([
            'name' => 'Admin Utama',
            'email' => 'admin-rbac@junso.id',
            'role' => UserRole::Administrator,
            'password' => 'Admin1234',
        ]);
        $owner = User::query()->create([
            'name' => 'Owner Bisnis',
            'email' => 'owner-rbac@junso.id',
            'role' => UserRole::Owner,
            'password' => 'Owner1234',
        ]);
        $karyawan = User::query()->create([
            'name' => 'Staf Packing',
            'email' => 'staff-rbac@junso.id',
            'role' => UserRole::Karyawan,
            'password' => 'Staff1234',
        ]);

        $sync = app(OmnichannelSyncService::class);
        $sync->ensureDefaultChannels();
        $web = Channel::query()->where('code', ChannelCode::WebJunso->value)->firstOrFail();

        $sync->upsertNormalizedOrder($web, [
            'external_order_id' => '900',
            'order_number' => 'JNS-RBAC-1',
            'status_unified' => UnifiedOrderStatus::ReadyToShip,
            'status_raw' => 'dibayar',
            'subtotal' => 279000,
            'platform_fee' => 10000,
            'gross_amount' => 279000,
            'net_payout' => 269000,
            'buyer_name' => 'Pembeli Uji',
            'ordered_at' => now()->toIso8601String(),
            'items' => [['sku' => 'JUNSOFW', 'product_name' => 'Cleanser', 'qty' => 1, 'unit_price' => 279000, 'line_total' => 279000]],
        ], affectStock: false);

        // Karyawan: masuk ruang kerja /karyawan, terisolasi dari halaman Admin & Owner
        $this->actingAs($karyawan)->get('/')->assertRedirect('/karyawan');
        $this->actingAs($karyawan)
            ->get('/karyawan')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('karyawan/dashboard')
                ->where('opsKpis.ready_to_ship', 1));

        $this->actingAs($karyawan)
            ->get('/orders')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('orders.data.0.gross_amount', null)
                ->where('orders.data.0.net_payout', null));

        $this->actingAs($karyawan)->get('/owner')->assertForbidden();
        $this->actingAs($karyawan)->get('/admin')->assertForbidden();
        $this->actingAs($karyawan)->get('/owner/audit')->assertForbidden();
        $this->actingAs($karyawan)->get('/reports/export')->assertForbidden();
        $this->actingAs($karyawan)->post('/ai-summary')->assertForbidden();
        $this->actingAs($karyawan)->get('/settings')->assertForbidden();
        $this->actingAs($karyawan)->get('/users')->assertForbidden();
        $this->actingAs($karyawan)->get('/channels')->assertForbidden();
        $this->actingAs($karyawan)->get('/sync-logs')->assertForbidden();

        // Karyawan tidak melihat harga jual SKU dan tidak boleh mengubah katalog/harga/listing kanal
        $skuRbac = MasterSku::query()->create([
            'sku' => 'JUNSO-RBAC',
            'name' => 'Cleanser RBAC',
            'product_name' => 'Cleanser RBAC',
            'price' => 279000,
            'stock_on_hand' => 15,
            'safety_buffer' => 2,
            'is_bundle' => false,
            'is_active' => true,
        ]);

        $this->actingAs($karyawan)
            ->get('/inventory')
            ->assertOk()
            // Harga jual boleh dilihat karyawan; modal tetap khusus Owner.
            ->assertInertia(fn ($page) => $page->where('skus.0.price', 279000)->where('skus.0.cost_price', null));

        $this->actingAs($karyawan)->post('/inventory/skus', [
            'sku' => 'BARU-ILEGAL',
            'name' => 'Ilegal',
            'price' => 100000,
            'stock_on_hand' => 5,
            'safety_buffer' => 2,
            'is_bundle' => false,
        ])->assertRedirect()->assertSessionHas('access_required', 'products.edit');
        $this->assertDatabaseMissing('master_skus', ['sku' => 'BARU-ILEGAL']);

        $this->actingAs($karyawan)->put("/inventory/skus/{$skuRbac->id}", [
            'name' => 'Ubah Ilegal',
            'price' => 1,
            'safety_buffer' => 1,
            'is_active' => true,
        ])->assertRedirect()->assertSessionHas('access_required', 'products.edit');
        $this->assertDatabaseMissing('master_skus', ['name' => 'Ubah Ilegal']);

        // Karyawan masih boleh menyesuaikan stok gudang
        $this->actingAs($karyawan)->post("/inventory/skus/{$skuRbac->id}/adjust", [
            'delta' => 5,
            'note' => 'Barang masuk gudang',
        ])->assertRedirect();

        // AI Insight untuk Karyawan tidak membocorkan total belanja (Rp), sedangkan Owner melihat penuh
        app(CrmSettingsService::class)->update(['ai_provider' => 'local']);
        $customerRbac = CrmCustomer::query()->firstOrFail();
        $aiStaffRes = $this->actingAs($karyawan)
            ->postJson("/customers/{$customerRbac->id}/ai-insight")
            ->assertOk();
        $this->assertStringNotContainsString('total Rp', (string) $aiStaffRes->json('summary'));

        $aiOwnerRes = $this->actingAs($owner)
            ->postJson("/customers/{$customerRbac->id}/ai-insight")
            ->assertOk();
        $this->assertStringContainsString('total Rp', (string) $aiOwnerRes->json('summary'));

        $this->actingAs($karyawan)
            ->get("/customers/{$customerRbac->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('customer.total_spent', null)
                ->where('customer.ai_notes', fn ($notes) => ! str_contains((string) $notes, 'total Rp')));

        // Karyawan boleh ganti sandi sendiri
        $this->actingAs($karyawan)->get('/account/security')->assertOk();
        $this->actingAs($karyawan)->put('/account/password', [
            'current_password' => 'Staff1234',
            'password' => 'BaruStaff99',
            'password_confirmation' => 'BaruStaff99',
        ])->assertRedirect();
        $this->assertTrue(Hash::check('BaruStaff99', (string) $karyawan->fresh()->password));

        // Owner: masuk ruang kerja /owner, lihat penuh laporan & /owner/audit, dibatasi dari /admin, /karyawan & setelan sistem
        $this->actingAs($owner)->get('/')->assertRedirect('/owner');
        $this->actingAs($owner)
            ->get('/owner')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('owner/dashboard')
                ->where('kpis.gross_revenue', 279000));
        $this->actingAs($owner)->get('/reports/export?mode=monthly')->assertOk();
        $this->actingAs($owner)
            ->get('/owner/audit')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('owner/audit'));
        $this->actingAs($owner)->get('/admin')->assertForbidden();
        $this->actingAs($owner)->get('/karyawan')->assertForbidden();
        $this->actingAs($owner)->get('/users')->assertForbidden();
        $this->actingAs($owner)->post('/users', [
            'name' => 'Ilegal',
            'email' => 'x@junso.id',
            'role' => 'karyawan',
            'password' => 'Pass1234',
            'password_confirmation' => 'Pass1234',
        ])->assertForbidden();
        $this->actingAs($owner)->get('/settings')->assertForbidden();
        $this->actingAs($owner)->get('/channels')->assertForbidden();
        $this->actingAs($owner)->get('/sync-logs')->assertForbidden();

        // Administrator: masuk /admin, penuh kelola sistem, settings & user, dibatasi dari halaman bisnis/lapangan Owner & Karyawan
        $this->actingAs($admin)->get('/')->assertRedirect('/admin');
        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('admin/dashboard'));
        $this->actingAs($admin)->get('/settings')->assertOk();
        $this->actingAs($admin)->get('/users')->assertOk();
        $this->actingAs($admin)->get('/channels')->assertOk();
        $this->actingAs($admin)->get('/sync-logs')->assertOk();
        $this->actingAs($admin)->get('/owner')->assertForbidden();
        $this->actingAs($admin)->get('/karyawan')->assertForbidden();
        $this->actingAs($admin)->get('/owner/audit')->assertForbidden();
        $this->actingAs($admin)->get('/reports/export')->assertForbidden();
        $this->actingAs($admin)->get('/tasks')->assertForbidden();
        $this->actingAs($admin)->get('/orders')->assertForbidden();
        // Produk & harga jual boleh dilihat Administrator (mengubah butuh izin).
        $this->actingAs($admin)->get('/inventory')->assertOk();
        $this->actingAs($admin)->get('/customers')->assertForbidden();
        $this->actingAs($admin)->post('/users', [
            'name' => 'CS Baru',
            'email' => 'cs-baru@junso.id',
            'role' => 'karyawan',
            'password' => 'AmanCS2026',
            'password_confirmation' => 'AmanCS2026',
        ])->assertRedirect();

        $created = User::query()->where('email', 'cs-baru@junso.id')->firstOrFail();
        $this->assertSame(UserRole::Karyawan, $created->userRole());
    }

    public function test_owner_creates_daily_task_and_karyawan_updates_status_with_two_way_feedback(): void
    {
        $owner = User::query()->create([
            'name' => 'Owner Tugas',
            'email' => 'owner-task@junso.id',
            'role' => UserRole::Owner,
            'password' => 'Owner1234',
        ]);
        $karyawanA = User::query()->create([
            'name' => 'Karyawan A',
            'email' => 'karyawan-a@junso.id',
            'role' => UserRole::Karyawan,
            'password' => 'StaffA123',
        ]);
        $karyawanB = User::query()->create([
            'name' => 'Karyawan B',
            'email' => 'karyawan-b@junso.id',
            'role' => UserRole::Karyawan,
            'password' => 'StaffB123',
        ]);

        // Karyawan dapat mengirim Note tim -> langsung masuk ke Chat Semua Orang · Update Terbaru tanpa membuat grup baru
        $this->actingAs($karyawanA)->post('/tasks', [
            'title' => 'Koordinasi stok bubble wrap',
            'category' => 'operasional',
            'priority' => 'normal',
            'task_date' => '2026-12-02',
            'is_pinned_note' => true,
        ])->assertRedirect();

        $globalRoom = DailyTask::ensureGlobalRoom();
        $this->assertNotNull($globalRoom);
        $this->assertSame(0, DailyTask::query()->regular()->count());
        $this->assertDatabaseHas('daily_task_messages', [
            'daily_task_id' => $globalRoom->id,
            'message' => 'Koordinasi stok bubble wrap',
            'is_daily_note' => true,
        ]);

        // Owner membuat tugas harian untuk Karyawan A
        $this->actingAs($owner)->post('/tasks', [
            'title' => 'Cek stok rak & packing order pagi',
            'description' => 'Pastikan bubble wrap cukup sebelum jam 15:00.',
            'assigned_to' => $karyawanA->id,
            'category' => 'packing_order',
            'priority' => 'urgent',
            'task_date' => '2026-12-02',
            'due_time' => '15:00',
        ])->assertRedirect();

        $task = DailyTask::query()->regular()->firstOrFail();
        $this->assertSame(TaskStatus::Pending, $task->status);

        // Tugas untuk Karyawan A bersifat pribadi: Karyawan B tidak bisa melihat, mengubah, atau ikut chat.
        $this->actingAs($karyawanB)
            ->patch("/tasks/{$task->id}/status", ['status' => 'in_progress'])
            ->assertNotFound();
        $this->actingAs($karyawanB)
            ->post("/tasks/{$task->id}/messages", ['message' => 'Siap bantu cek stok bubble wrap juga'])
            ->assertNotFound();
        $this->actingAs($karyawanB)->get('/tasks')
            ->assertInertia(fn ($page) => $page->has('tasks', 0));

        // Karyawan A melihat tugas (termasuk deep-link ?task=id untuk UI chat) & mengirim feedback
        $this->actingAs($karyawanA)
            ->get("/tasks?task={$task->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('tasks/index')
                ->where('selectedTaskId', $task->id)
                ->has('tasks', 1)
                ->where('tasks.0.id', $task->id));

        $this->actingAs($karyawanA)
            ->post("/tasks/{$task->id}/messages", [
                'message' => 'Siap Owner, sedang dicek. Bubble wrap sisa 1 roll.',
            ])->assertRedirect();

        // Karyawan A tidak boleh langsung approve 'completed' sendiri
        $this->actingAs($karyawanA)
            ->patch("/tasks/{$task->id}/status", ['status' => 'completed'])
            ->assertForbidden();

        // Karyawan A melaporkan selesai beserta catatan laporan
        $this->actingAs($karyawanA)
            ->patch("/tasks/{$task->id}/status", [
                'status' => 'submitted',
                'note' => 'Semua 5 paket sudah terpacking & resi dicetak.',
            ])->assertRedirect();

        $task->refresh();
        $this->assertSame(TaskStatus::Submitted, $task->status);
        $this->assertNotNull($task->submitted_at);

        // Owner membalas pesan & menyetujui selesai
        $this->actingAs($owner)
            ->post("/tasks/{$task->id}/messages", [
                'message' => 'Bagus, besok saya kirim stok bubble wrap tambahan.',
            ])->assertRedirect();

        $this->actingAs($owner)
            ->patch("/tasks/{$task->id}/status", ['status' => 'completed'])
            ->assertRedirect();

        $task->refresh();
        $this->assertSame(TaskStatus::Completed, $task->status);
        $this->assertNotNull($task->completed_at);
        $this->assertSame(3, DailyTaskMessage::query()->where('daily_task_id', $task->id)->count());
    }

    public function test_owner_pins_page_note_with_source_context_visible_across_karyawan_pages(): void
    {
        $owner = User::query()->create([
            'name' => 'Owner Note',
            'email' => 'owner-note@junso.id',
            'role' => UserRole::Owner,
            'password' => 'Owner1234',
        ]);
        $karyawanA = User::query()->create([
            'name' => 'Karyawan Note A',
            'email' => 'staff-note-a@junso.id',
            'role' => UserRole::Karyawan,
            'password' => 'StaffA123',
        ]);
        $karyawanB = User::query()->create([
            'name' => 'Karyawan Note B',
            'email' => 'staff-note-b@junso.id',
            'role' => UserRole::Karyawan,
            'password' => 'StaffB123',
        ]);
        $admin = User::query()->create([
            'name' => 'Admin Note',
            'email' => 'admin-note@junso.id',
            'role' => UserRole::Administrator,
            'password' => 'Admin1234',
        ]);

        // Owner menerima daftar target karyawan beserta email akun di setiap halaman (mis. /inventory)
        $this->actingAs($owner)
            ->get('/inventory')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('quickTaskAssignees', 2)
                ->where('quickTaskAssignees', fn ($list) => collect($list)
                    ->pluck('email')
                    ->contains($karyawanA->email)));

        // Owner membuat note tertempel dari halaman /inventory untuk Karyawan A
        $this->actingAs($owner)->post('/tasks', [
            'title' => 'Cek selisih stok fisik rak B',
            'description' => 'Cocokkan kartu stok sebelum pengiriman sore.',
            'assigned_to' => $karyawanA->id,
            'category' => 'cek_stok',
            'priority' => 'high',
            'task_date' => '2026-12-02',
            'is_pinned_note' => true,
            'source_path' => '/inventory',
            'source_label' => 'Inventori & SKU',
        ])->assertRedirect();

        // Owner dilarang membuat grup baru (> 1 orang), jadi untuk seluruh tim pakai pinned NOT tim langsung.
        $this->actingAs($owner)->post('/tasks', [
            'title' => 'Prioritaskan paket ekspres hari ini',
            'recipient_ids' => [$karyawanA->id, $karyawanB->id],
        ])->assertForbidden();

        $teamNote = DailyTask::query()->create([
            'created_by' => $owner->id,
            'assigned_to' => null,
            'title' => 'Prioritaskan paket ekspres hari ini',
            'category' => 'packing_order',
            'priority' => 'urgent',
            'status' => TaskStatus::Pending,
            'task_date' => '2026-12-02',
            'is_pinned_note' => true,
            'source_path' => null,
            'source_label' => 'Laporan & Omzet',
        ]);

        $personalNote = DailyTask::query()->where('assigned_to', $karyawanA->id)->firstOrFail();

        $this->assertTrue($personalNote->is_pinned_note);
        $this->assertSame('/inventory', $personalNote->source_path);
        $this->assertNull($teamNote->source_path);

        // Karyawan A melihat kedua note di semua halaman kerjanya (/karyawan & /orders)
        $this->actingAs($karyawanA)
            ->get('/karyawan')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('pinnedNotes', 2)
                ->where('pinnedNotes.0.id', $teamNote->id));

        $this->actingAs($karyawanA)
            ->get('/orders')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('pinnedNotes', 2));

        // Karyawan B hanya melihat note tim (bukan note khusus Karyawan A)
        $this->actingAs($karyawanB)
            ->get('/orders')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('pinnedNotes', 1)
                ->where('pinnedNotes.0.id', $teamNote->id));

        // Admin tidak melihat note tugas karyawan dan diblokir mengubah pin
        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('pinnedNotes', 0));
        $this->actingAs($admin)->patch("/tasks/{$teamNote->id}/pin")->assertForbidden();
        $this->actingAs($karyawanA)->patch("/tasks/{$personalNote->id}/pin")->assertForbidden();

        // Owner bisa melepas pin note -> langsung hilang dari pinnedNotes Karyawan
        $this->actingAs($owner)->patch("/tasks/{$personalNote->id}/pin")->assertRedirect();
        $this->assertFalse($personalNote->fresh()->is_pinned_note);

        $this->actingAs($karyawanA)
            ->get('/karyawan')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('pinnedNotes', 1)
                ->where('pinnedNotes.0.id', $teamNote->id));
    }

    public function test_daily_task_chat_supports_proof_file_upload_daily_notes_and_repeat_today(): void
    {
        Storage::fake('local');

        $owner = User::query()->create([
            'name' => 'Owner Bukti',
            'email' => 'owner-proof@junso.id',
            'role' => UserRole::Owner,
            'password' => 'Owner1234',
        ]);
        $karyawanA = User::query()->create([
            'name' => 'Karyawan Bukti A',
            'email' => 'staff-proof-a@junso.id',
            'role' => UserRole::Karyawan,
            'password' => 'StaffA123',
        ]);
        $karyawanB = User::query()->create([
            'name' => 'Karyawan Bukti B',
            'email' => 'staff-proof-b@junso.id',
            'role' => UserRole::Karyawan,
            'password' => 'StaffB123',
        ]);
        $admin = User::query()->create([
            'name' => 'Admin Bukti',
            'email' => 'admin-proof@junso.id',
            'role' => UserRole::Administrator,
            'password' => 'Admin1234',
        ]);

        $task = DailyTask::query()->create([
            'created_by' => $owner->id,
            'assigned_to' => $karyawanA->id,
            'title' => 'Cek stok rak & kirim bukti foto',
            'category' => 'cek_stok',
            'priority' => 'high',
            'status' => TaskStatus::Pending,
            'task_date' => '2026-12-01',
            'due_time' => '16:00',
            'is_pinned_note' => true,
        ]);

        // Program dan skrip berbahaya harus ditolak
        $badFile = UploadedFile::fake()->create('backdoor.php', 10, 'text/x-php');
        $this->actingAs($karyawanA)->post("/tasks/{$task->id}/messages", [
            'message' => 'Coba upload skrip',
            'attachment' => $badFile,
        ])->assertSessionHasErrors('attachment');

        // Owner mengirim arahan Note Harian + lampiran PDF panduan
        $guidePdf = UploadedFile::fake()->create('panduan-rak.pdf', 80, 'application/pdf');
        $this->actingAs($owner)->post("/tasks/{$task->id}/messages", [
            'message' => 'Ikuti urutan rak sesuai PDF ini ya.',
            'attachment' => $guidePdf,
            'is_daily_note' => true,
        ])->assertRedirect();

        $ownerMsg = DailyTaskMessage::query()->where('user_id', $owner->id)->firstOrFail();
        $this->assertTrue($ownerMsg->is_daily_note);
        $this->assertNotNull($ownerMsg->attachment_path);
        Storage::disk('local')->assertExists($ownerMsg->attachment_path);

        // Karyawan A menyelesaikan tugas sekaligus mengirim bukti foto (via POST + _method=patch seperti FormData browser)
        $proofImg = UploadedFile::fake()->image('bukti-rak.png', 240, 240);
        $this->actingAs($karyawanA)->post("/tasks/{$task->id}/status", [
            '_method' => 'patch',
            'status' => 'submitted',
            'note' => 'Sudah dicek dan foto rak terlampir.',
            'attachment' => $proofImg,
        ])->assertRedirect();

        $task->refresh();
        $this->assertSame(TaskStatus::Submitted, $task->status);

        $proofMsg = DailyTaskMessage::query()
            ->where('user_id', $karyawanA->id)
            ->where('message_type', 'status_update')
            ->firstOrFail();
        $this->assertTrue($proofMsg->is_proof);
        $this->assertNotNull($proofMsg->attachment_path);
        Storage::disk('local')->assertExists($proofMsg->attachment_path);

        // Hak akses lampiran NOT pribadi: hanya pembuat dan penerima. Karyawan lain 404, Admin ditolak 403.
        $attachUrl = "/tasks/{$task->id}/messages/{$proofMsg->id}/attachment";
        $this->actingAs($owner)->get($attachUrl)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($karyawanA)->get($attachUrl)->assertOk();
        $this->actingAs($karyawanB)->get($attachUrl)->assertNotFound();
        $this->actingAs($admin)->get($attachUrl)->assertForbidden();

        // Karyawan B tidak melihat NOT pribadi milik A sama sekali.
        $this->actingAs($karyawanB)
            ->get('/tasks')
            ->assertInertia(fn ($page) => $page
                ->where('tasks', fn ($tasks) => ! collect($tasks)->contains(fn ($t) => $t['id'] === $task->id)));
        $this->actingAs($karyawanB)->post("/tasks/{$task->id}/messages", ['message' => 'ikut balas'])->assertNotFound();
        $this->actingAs($karyawanB)->patch("/tasks/{$task->id}/status", ['status' => 'in_progress'])->assertNotFound();
        $this->actingAs($karyawanA)
            ->get('/tasks?assignee=mine')
            ->assertInertia(fn ($page) => $page->where('tasks', fn ($tasks) => collect($tasks)->contains(fn ($t) => $t['id'] === $task->id && $t['can_act'] === true)));

        // Owner & Karyawan melihat properti bukti dan lampiran pada halaman chat /tasks
        $this->actingAs($owner)
            ->get("/tasks?task={$task->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('tasks/index')
                ->where('tasks.0.attachments_count', 2)
                ->where('tasks.0.proof_count', 1));

        // Owner dapat mengulang tugas harian untuk hari ini; Karyawan dilarang (403)
        $this->actingAs($karyawanA)->post("/tasks/{$task->id}/repeat-today")->assertForbidden();
        $this->actingAs($owner)
            ->post("/tasks/{$task->id}/repeat-today")
            ->assertRedirect();

        $repeated = DailyTask::query()->regular()->where('id', '!=', $task->id)->firstOrFail();
        $this->assertSame(now('Asia/Jakarta')->toDateString(), $repeated->task_date->toDateString());
        $this->assertSame(TaskStatus::Pending, $repeated->status);
        $this->assertSame($task->title, $repeated->title);

        // Owner juga dapat membuat Note + lampiran dokumen langsung lewat POST /tasks
        $checklist = UploadedFile::fake()->create('checklist-sore.txt', 12, 'text/plain');
        $this->actingAs($owner)->post('/tasks', [
            'title' => 'Note Sore: Cek stok promo',
            'description' => 'Unduh checklist terlampir lalu kirim foto bukti.',
            'assigned_to' => $karyawanA->id,
            'category' => 'cek_stok',
            'priority' => 'high',
            'task_date' => '2026-12-02',
            'is_pinned_note' => true,
            'source_path' => '/inventory',
            'source_label' => 'Stok Gudang',
            'attachment' => $checklist,
        ])->assertRedirect();

        $createdNote = DailyTask::query()->where('title', 'Note Sore: Cek stok promo')->firstOrFail();
        $noteOpeningMsg = DailyTaskMessage::query()->where('daily_task_id', $createdNote->id)->firstOrFail();
        $this->assertTrue($noteOpeningMsg->is_daily_note);
        $this->assertSame('checklist-sore.txt', $noteOpeningMsg->attachment_name);
        Storage::disk('local')->assertExists($noteOpeningMsg->attachment_path);

        // Owner dapat membuat Pinned Note langsung beserta lampiran file panduan
        $guideFile = UploadedFile::fake()->create('checklist-harian.txt', 12, 'text/plain');

        $this->actingAs($owner)
            ->post('/tasks', [
                'title' => 'Note Packing & Foto Resi Harian',
                'assigned_to' => $karyawanA->id,
                'category' => 'packing_order',
                'priority' => 'high',
                'task_date' => '2026-12-02',
                'is_pinned_note' => true,
                'source_path' => '/orders',
                'source_label' => 'Pesanan Masuk',
                'description' => 'Ikuti checklist harian sebelum cetak resi.',
                'attachment' => $guideFile,
            ])
            ->assertRedirect();

        /** @var DailyTask $pinnedWithFile */
        $pinnedWithFile = DailyTask::query()
            ->where('title', 'Note Packing & Foto Resi Harian')
            ->firstOrFail();

        $this->assertTrue($pinnedWithFile->is_pinned_note);

        /** @var DailyTaskMessage $openingMessage */
        $openingMessage = $pinnedWithFile->messages()->firstOrFail();
        $this->assertTrue($openingMessage->is_daily_note);
        $this->assertSame('checklist-harian.txt', $openingMessage->attachment_name);
        Storage::disk('local')->assertExists((string) $openingMessage->attachment_path);

        // Karyawan A dapat langsung melihat & mengunduh lampiran Note dari banner global
        $this->actingAs($karyawanA)
            ->get('/karyawan')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('pinnedNotes', function ($notes) use ($karyawanA) {
                    $found = collect($notes)->firstWhere('title', 'Note Packing & Foto Resi Harian');

                    return $found !== null
                        && ($found['assignee_email'] ?? null) === $karyawanA->email
                        && ($found['unread_count'] ?? -1) === 1
                        && is_string($found['latest_message_preview'] ?? null)
                        && ($found['latest_attachment_name'] ?? null) === 'checklist-harian.txt'
                        && str_contains((string) ($found['latest_attachment_url'] ?? ''), '/attachment');
                }),
            );

        $this->actingAs($karyawanA)
            ->get("/tasks/{$pinnedWithFile->id}/messages/{$openingMessage->id}/attachment")
            ->assertOk();

        // Verifikasi badge notif chat masuk:
        // 1) Owner baru saja mengirim Note+lampiran -> Owner TIDAK melihat unread_count pada note itu
        $this->actingAs($owner)
            ->get('/tasks')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('tasks', function ($items) use ($pinnedWithFile) {
                    $row = collect($items)->firstWhere('id', $pinnedWithFile->id);

                    return $row !== null && ($row['unread_count'] ?? -1) === 0;
                }));

        // 2) Karyawan A belum membuka chat tersebut -> Karyawan A melihat unread_count = 1
        $this->actingAs($karyawanA)
            ->get('/tasks')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('tasks', function ($items) use ($pinnedWithFile) {
                    $row = collect($items)->firstWhere('id', $pinnedWithFile->id);

                    return $row !== null && ($row['unread_count'] ?? -1) === 1;
                }));

        // 3) Setelah Karyawan A membuka chat (POST /read), unread_count menjadi 0
        $this->actingAs($karyawanA)
            ->post("/tasks/{$pinnedWithFile->id}/read")
            ->assertRedirect();

        $this->actingAs($karyawanA)
            ->get('/tasks')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('tasks', function ($items) use ($pinnedWithFile) {
                    $row = collect($items)->firstWhere('id', $pinnedWithFile->id);

                    return $row !== null && ($row['unread_count'] ?? -1) === 0;
                }));

        // 4) Ketika Karyawan A membalas chat, barulah Owner mendapat unread_count = 1 dan navStats.pendingTasks bertambah
        //    Sekaligus chat tersebut otomatis NAIK KE ATAS (tasks.0 & pinnedNotes.0)
        $this->actingAs($karyawanA)
            ->post("/tasks/{$task->id}/messages", [
                'message' => 'Siap Owner, tugas lama ini kami balas sekarang agar naik ke atas.',
            ])
            ->assertRedirect();

        $this->actingAs($owner)
            ->get('/tasks')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('tasks.0.id', $task->id)
                ->where('pinnedNotes.0.id', $task->id));

        $this->actingAs($karyawanA)
            ->post("/tasks/{$pinnedWithFile->id}/messages", [
                'message' => 'Siap Owner, panduan sudah kami baca.',
            ])
            ->assertRedirect();

        $this->actingAs($owner)
            ->get('/tasks')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('navStats.pendingTasks', fn ($n) => (int) $n >= 1)
                ->where('tasks.0.id', $pinnedWithFile->id)
                ->where('tasks', function ($items) use ($pinnedWithFile) {
                    $row = collect($items)->firstWhere('id', $pinnedWithFile->id);

                    return $row !== null && ($row['unread_count'] ?? -1) === 1;
                }));

        // 5) Ketika Owner balas di $task (yang sempat turun), $task naik lagi ke paling atas bagi Karyawan & Owner
        $this->actingAs($owner)
            ->post("/tasks/{$task->id}/messages", [
                'message' => 'Sip, lanjutkan cek stok di rak sebelah.',
            ])
            ->assertRedirect();

        $this->actingAs($karyawanA)
            ->get('/tasks')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('tasks.0.id', $task->id)
                ->where('pinnedNotes.0.id', $task->id));

        // Owner dapat mengirim Note cepat Semua Tim -> langsung masuk ke Chat Semua Orang tanpa membuat grup baru
        $this->actingAs($owner)
            ->post('/tasks', [
                'description' => 'Cek stok kemasan botol toner sebelum packing sore.',
                'is_pinned_note' => true,
            ])
            ->assertRedirect();

        $globalRoom = DailyTask::ensureGlobalRoom();
        $this->assertNotNull($globalRoom);
        $this->assertDatabaseHas('daily_task_messages', [
            'daily_task_id' => $globalRoom->id,
            'message' => 'Cek stok kemasan botol toner sebelum packing sore.',
            'is_daily_note' => true,
        ]);
        $this->assertNull(
            DailyTask::query()->where('title', 'Cek stok kemasan botol toner sebelum packing sore.')->first()
        );

        // Menghapus tugas membersihkan file lampiran dari disk
        $savedPath = $proofMsg->attachment_path;
        $this->actingAs($owner)->delete("/tasks/{$task->id}")->assertRedirect();
        Storage::disk('local')->assertMissing($savedPath);

        $guideSavedPath = $openingMessage->attachment_path;
        $this->actingAs($owner)->delete("/tasks/{$pinnedWithFile->id}")->assertRedirect();
        Storage::disk('local')->assertMissing($guideSavedPath);
    }

    public function test_loopback_proxy_bypass_sync_logging_and_cross_page_metrics_stay_synchronized(): void
    {
        $admin = User::query()->create([
            'name' => 'Admin Sync Audit',
            'email' => 'admin-sync-audit@junso.id',
            'role' => UserRole::Administrator,
            'password' => 'Admin1234',
        ]);
        $owner = User::query()->create([
            'name' => 'Owner Sync Audit',
            'email' => 'owner-sync-audit@junso.id',
            'role' => UserRole::Owner,
            'password' => 'Owner1234',
        ]);
        $karyawan = User::query()->create([
            'name' => 'Karyawan Sync Audit',
            'email' => 'staff-sync-audit@junso.id',
            'role' => UserRole::Karyawan,
            'password' => 'Staff1234',
        ]);

        /** @var CrmSettingsService $settings */
        $settings = app(CrmSettingsService::class);
        $settings->update([
            'junso_web_base_url' => 'http://127.0.0.1:8000',
            'junso_bridge_secret' => 'loopback-secret',
            'auto_sync_stock' => true,
        ]);

        Http::fake([
            'http://127.0.0.1:8000/api/bridge/products' => Http::response([
                'data' => [
                    [
                        'id' => 1,
                        'name' => 'Junso Cleanser',
                        'category' => 'Cleanser',
                        'is_active' => true,
                        'variants' => [
                            [
                                'id' => 11,
                                'sku' => 'JUNSOCLS',
                                'name' => '100ml',
                                'price' => 150000,
                                'weight_grams' => 120,
                                'stock' => 2,
                                'is_active' => true,
                            ],
                        ],
                    ],
                ],
            ], 200),
            'http://127.0.0.1:8000/api/bridge/customers*' => Http::response([
                'data' => [],
                'meta' => ['last_page' => 1],
            ], 200),
            'http://127.0.0.1:8000/api/bridge/orders*' => Http::response([
                'data' => [],
                'meta' => ['last_page' => 1],
            ], 500),
        ]);

        /** @var OmnichannelSyncService $sync */
        $sync = app(OmnichannelSyncService::class);
        $sync->ensureDefaultChannels();

        $web = Channel::query()->where('code', ChannelCode::WebJunso->value)->firstOrFail();
        $shopee = Channel::query()->where('code', ChannelCode::Shopee->value)->firstOrFail();

        // /orders/sync-all tetap mencatat kegagalan ke SyncLog agar halaman Admin Log Sinkron sinkron
        $this->actingAs($owner)
            ->post('/orders/sync-all')
            ->assertRedirect();

        $this->assertTrue(
            SyncLog::query()
                ->where('channel_id', $web->id)
                ->where('topic', 'orders.sync_all')
                ->where('status', 'failed')
                ->exists()
        );

        // URL loopback otomatis bypass proxy Guzzle agar tidak terkena cURL error 28 saat env memakai HTTP_PROXY
        $this->assertTrue(WebsiteJunsoAdapter::isLoopbackUrl('http://127.0.0.1:8000/api/bridge/products'));
        $this->assertTrue(WebsiteJunsoAdapter::isLoopbackUrl('http://localhost:8000/api/bridge/products'));
        $this->assertFalse(WebsiteJunsoAdapter::isLoopbackUrl('https://junso.id/api/bridge/products'));

        Http::assertSent(fn ($request): bool => str_starts_with(
            $request->url(),
            'http://127.0.0.1:8000/api/bridge/products'
        ) && $request->hasHeader('X-Bridge-Signature'));

        // SKU JUNSOCLS punya stok 2 dan safety_buffer 2 -> terhitung low stock secara konsisten di semua halaman
        MasterSku::query()->create([
            'sku' => 'JUNSOAMAN',
            'name' => 'Junso Toner',
            'product_name' => 'Junso Toner',
            'price' => 120000,
            'stock_on_hand' => 6,
            'safety_buffer' => 2,
            'is_bundle' => false,
            'is_active' => true,
        ]);

        $this->actingAs($karyawan)
            ->get('/karyawan')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('navStats.lowStock', 1)
                ->where('opsKpis.low_stock_count', 1));

        $this->actingAs($owner)
            ->get('/owner')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('kpis.low_stock_count', 1));

        $this->actingAs($karyawan)
            ->get('/inventory?filter=low_stock')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('skus', 1)
                ->where('summaryCounts.all', 2)
                ->where('summaryCounts.low_stock', 1));

        // Update SKU via PUT /inventory/skus/{id}
        $toner = MasterSku::query()->where('sku', 'JUNSOAMAN')->firstOrFail();
        $this->actingAs($owner)
            ->put("/inventory/skus/{$toner->id}", [
                'name' => 'Junso Toner Updated',
                'price' => 135000,
                'safety_buffer' => 6,
                'is_active' => true,
            ])
            ->assertRedirect();

        $toner->refresh();
        $this->assertSame('Junso Toner Updated', $toner->name);
        $this->assertSame(135000, $toner->price);
        $this->assertSame(6, $toner->safety_buffer);

        // Status counts di /orders mengikuti filter channel aktif + search Admin di /sync-logs bekerja
        $sync->upsertNormalizedOrder($web, [
            'external_order_id' => 'W-1',
            'order_number' => 'JNS-WEB-901',
            'status_unified' => UnifiedOrderStatus::ReadyToShip,
            'status_raw' => 'diproses',
            'gross_amount' => 150000,
            'net_payout' => 150000,
            'buyer_name' => 'Pembeli Web',
            'ordered_at' => now()->toIso8601String(),
            'items' => [],
        ], affectStock: false);

        $sync->upsertNormalizedOrder($shopee, [
            'external_order_id' => 'S-1',
            'order_number' => 'SHP-ORD-901',
            'status_unified' => UnifiedOrderStatus::Completed,
            'status_raw' => 'COMPLETED',
            'gross_amount' => 150000,
            'net_payout' => 140000,
            'buyer_name' => 'Pembeli Shopee',
            'ordered_at' => now()->toIso8601String(),
            'items' => [],
        ], affectStock: false);

        $this->actingAs($owner)
            ->get('/orders?channel=shopee')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('statuses', function ($list) {
                    $ready = collect($list)->firstWhere('value', 'ready_to_ship');
                    $completed = collect($list)->firstWhere('value', 'completed');

                    return ($ready['count'] ?? -1) === 0 && ($completed['count'] ?? -1) === 1;
                }));

        $this->actingAs($admin)
            ->get('/sync-logs?search=orders.sync_all')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.search', 'orders.sync_all')
                ->has('logs.data', 1));
    }

    public function test_erp_finance_warehouse_bom_and_three_channel_oauth_sync(): void
    {
        $admin = User::query()->create([
            'name' => 'Admin ERP',
            'email' => 'admin-erp@junso.id',
            'role' => UserRole::Administrator,
            'password' => 'Admin1234',
        ]);
        $owner = User::query()->create([
            'name' => 'Owner ERP',
            'email' => 'owner-erp@junso.id',
            'role' => UserRole::Owner,
            'password' => 'Owner1234',
        ]);
        $karyawan = User::query()->create([
            'name' => 'Karyawan ERP',
            'email' => 'staff-erp@junso.id',
            'role' => UserRole::Karyawan,
            'password' => 'Staff1234',
        ]);

        /** @var CrmSettingsService $settings */
        $settings = app(CrmSettingsService::class);
        $settings->update([
            'junso_web_base_url' => 'https://junso.id',
            'junso_bridge_secret' => 'erp-secret',
            'shopee_partner_id' => '998877',
            'shopee_partner_key' => 'shopee-key-erp',
            'shopee_env' => 'sandbox',
            'tiktok_app_key' => 'tt-app-key',
            'tiktok_app_secret' => 'tt-app-secret',
            'tiktok_env' => 'sandbox',
            'auto_sync_stock' => true,
        ]);

        Http::fake([
            '*auth/token/get*' => Http::response([
                'access_token' => 'shp-access-123',
                'refresh_token' => 'shp-refresh-456',
                'expire_in' => 14400,
            ], 200),
            '*api/v2/token/get*' => Http::response([
                'code' => 0,
                'data' => [
                    'access_token' => 'tt-access-789',
                    'refresh_token' => 'tt-refresh-012',
                    'access_token_expire_in' => time() + 3600,
                ],
            ], 200),
            '*authorization/202309/shops*' => Http::response([
                'code' => 0,
                'data' => [
                    'shops' => [[
                        'id' => 'TT-SHOP-1',
                        'name' => 'Junso Official TikTok',
                        'cipher' => 'cipher-123',
                    ]],
                ],
            ], 200),
            'https://junso.id/api/bridge/variants/*/stock' => Http::response(['ok' => true], 200),
            '*product/update_stock*' => Http::response(['error' => ''], 200),
            '*inventory/update*' => Http::response(['code' => 0], 200),
        ]);

        /** @var OmnichannelSyncService $sync */
        $sync = app(OmnichannelSyncService::class);
        $sync->ensureDefaultChannels();

        // 1. OAuth Callback Shopee & TikTok Shop menghubungkan kedua kanal marketplace ke mode live
        $this->actingAs($admin)
            ->get('/channels/shopee/callback?code=auth-code-shp&shop_id=556677')
            ->assertRedirect('/channels');

        $this->actingAs($admin)
            ->withSession(['tiktok_oauth_state' => 'state-erp-test'])
            ->get('/channels/tiktok/callback?code=auth-code-tt&state=state-erp-test')
            ->assertRedirect('/channels');

        $shopee = Channel::query()->where('code', ChannelCode::Shopee->value)->firstOrFail();
        $tiktok = Channel::query()->where('code', ChannelCode::TikTok->value)->firstOrFail();

        $this->assertSame('556677', $shopee->external_shop_id);
        $this->assertSame('live', $shopee->mode);
        $this->assertSame('TT-SHOP-1', $tiktok->external_shop_id);
        $this->assertSame('cipher-123', $tiktok->credentials['shop_cipher'] ?? null);

        // 2. Owner kelola SKU, HPP modal, kemasan, BOM bundle, & tautkan listing ke Shopee & TikTok
        $fw = MasterSku::query()->create([
            'sku' => 'JUNSOFW',
            'name' => 'Daily Face Cleanser',
            'product_name' => 'Daily Face Cleanser',
            'price' => 279000,
            'cost_price' => 85000,
            'packaging_cost' => 5000,
            'stock_on_hand' => 10,
            'safety_buffer' => 2,
            'is_bundle' => false,
            'is_active' => true,
        ]);

        $bundle = MasterSku::query()->create([
            'sku' => 'JUNSO-BUNDLE',
            'name' => 'Paket Hemat Pagi',
            'product_name' => 'Paket Hemat Pagi',
            'price' => 500000,
            'stock_on_hand' => 0,
            'safety_buffer' => 1,
            'is_bundle' => false,
            'is_active' => true,
        ]);

        $this->actingAs($owner)
            ->put("/inventory/skus/{$bundle->id}", [
                'name' => 'Paket Hemat Pagi (2x Cleanser)',
                'price' => 500000,
                'packaging_cost' => 8000,
                'safety_buffer' => 1,
                'is_active' => true,
                'is_bundle' => true,
                'bundle_items' => [
                    ['component_sku_id' => $fw->id, 'qty' => 2],
                ],
            ])
            ->assertRedirect();

        $bundle->refresh();
        $this->assertTrue($bundle->is_bundle);
        $this->assertSame(5, $bundle->effectiveStock()); // 10 / 2 = 5
        $this->assertSame(170000, $bundle->effectiveCostPrice()); // 85000 * 2

        $this->actingAs($owner)
            ->post("/inventory/skus/{$fw->id}/listings", [
                'channel_id' => $shopee->id,
                'external_product_id' => '9001',
                'external_variant_id' => '9002',
                'external_sku' => 'JUNSOFW',
                'sync_stock' => true,
            ])
            ->assertRedirect();

        $this->actingAs($admin)
            ->post("/channels/{$shopee->id}/push-stock")
            ->assertRedirect();

        // 3. Warehouse ERP: PO Maklon + Batch/Expired + Stock Opname lintas Owner & Karyawan
        $this->actingAs($karyawan)->post('/warehouse/purchase-orders', [
            'supplier_name' => 'Ilegal Staff',
            'items' => [['master_sku_id' => $fw->id, 'qty_ordered' => 10]],
        ])->assertForbidden();

        $this->actingAs($owner)->post('/warehouse/purchase-orders', [
            'supplier_name' => 'PT Maklon Skincare',
            'items' => [['master_sku_id' => $fw->id, 'qty_ordered' => 20, 'unit_cost' => 85000]],
        ])->assertRedirect();

        $po = PurchaseOrder::query()->firstOrFail();
        $poItem = $po->items()->firstOrFail();

        // Karyawan membuka /warehouse: nominal biaya PO harus tersensor (null), Admin ditolak 403
        $this->actingAs($admin)->get('/warehouse')->assertForbidden();
        $this->actingAs($karyawan)
            ->get('/warehouse')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('canManageErp', false)
                ->where('purchaseOrders.0.total_cost', null));

        // Karyawan menerima barang PO beserta Batch BPOM & Expired -> stok bertambah (10 + 20 = 30)
        $this->actingAs($karyawan)->post("/warehouse/purchase-orders/{$po->id}/receive", [
            'items' => [[
                'id' => $poItem->id,
                'qty_received' => 20,
                'batch_code' => 'BPOM-FW-2612',
                'expired_at' => '2028-12-31',
            ]],
        ])->assertRedirect();

        $this->assertSame(30, $fw->fresh()->stock_on_hand);
        $this->assertTrue(StockBatch::query()->where('batch_code', 'BPOM-FW-2612')->where('qty_remaining', 20)->exists());

        // Stock Opname: Owner buat sesi -> Karyawan input hitung fisik -> Owner approve -> stok berubah (30 -> 28)
        $this->actingAs($owner)->post('/warehouse/opnames', ['note' => 'Opname bulanan'])->assertRedirect();
        $opname = StockOpname::query()->firstOrFail();
        $opItem = $opname->items()->where('master_sku_id', $fw->id)->firstOrFail();

        $this->actingAs($karyawan)->post("/warehouse/opnames/{$opname->id}/submit", [
            'items' => [['id' => $opItem->id, 'physical_qty' => 28, 'reason' => '2 botol sample']],
        ])->assertRedirect();

        $this->actingAs($karyawan)->post("/warehouse/opnames/{$opname->id}/approve")->assertForbidden();
        $this->actingAs($owner)->post("/warehouse/opnames/{$opname->id}/approve")->assertRedirect();

        $this->assertSame(28, $fw->fresh()->stock_on_hand);

        // 4. Finance ERP: Laba bersih dihitung akurat & terblokir untuk Karyawan & Admin
        $sync->upsertNormalizedOrder($tiktok, [
            'external_order_id' => 'TT-ERP-1',
            'order_number' => 'TT-ERP-1',
            'status_unified' => UnifiedOrderStatus::Completed,
            'status_raw' => 'COMPLETED',
            'gross_amount' => 279000,
            'platform_fee' => 22000,
            'net_payout' => 257000,
            'buyer_name' => 'Pembeli TikTok',
            'ordered_at' => now()->toIso8601String(),
            'items' => [[
                'sku' => 'JUNSOFW',
                'product_name' => 'Daily Face Cleanser',
                'qty' => 1,
                'unit_price' => 279000,
                'line_total' => 279000,
            ]],
        ], affectStock: false);

        $this->actingAs($karyawan)->get('/finance')->assertForbidden();
        $this->actingAs($admin)->get('/finance')->assertForbidden();

        $this->actingAs($owner)->post('/finance/expenses', [
            'expense_date' => now('Asia/Jakarta')->toDateString(),
            'category' => 'ads_tiktok',
            'channel_id' => $tiktok->id,
            'title' => 'TikTok Live Ads',
            'amount' => 50000,
        ])->assertRedirect();

        // Net payout 257.000 - HPP 85.000 - Packaging 5.000 - Ads 50.000 = 117.000
        $this->actingAs($owner)
            ->get('/finance?period=all')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('kpis.net_payout', 257000)
                ->where('kpis.cogs_total', 85000)
                ->where('kpis.packaging_total', 5000)
                ->where('kpis.expenses_total', 50000)
                ->where('kpis.net_profit', 117000));
    }

    public function test_users_can_edit_profile_name_avatar_preset_and_upload_photo_synced_to_notes_and_chat(): void
    {
        Storage::fake('local');

        $owner = User::factory()->create([
            'name' => 'Owner Awal',
            'role' => UserRole::Owner,
        ]);
        $karyawan = User::factory()->create([
            'name' => 'Staf Awal',
            'role' => UserRole::Karyawan,
        ]);

        // Default avatar preset: Owner otomatis perempuan, Karyawan casual
        $this->assertSame('owner_female', $owner->resolvedAvatarPreset());
        $this->assertSame('staff_casual', $karyawan->resolvedAvatarPreset());

        // Owner edit nama, preset hijab, dan upload foto profil PNG
        $photo = UploadedFile::fake()->image('owner-avatar.png', 200, 200);
        $this->actingAs($owner)
            ->post('/account/profile', [
                'name' => 'Ibu Rina Junso',
                'avatar_preset' => 'owner_hijab',
                'avatar' => $photo,
            ])
            ->assertRedirect();

        $owner->refresh();
        $this->assertSame('Ibu Rina Junso', $owner->name);
        $this->assertSame('owner_hijab', $owner->resolvedAvatarPreset());
        $this->assertNotNull($owner->avatar_path);
        Storage::disk('local')->assertExists($owner->avatar_path);

        // Karyawan juga memilih karakter avatar bebas
        $this->actingAs($karyawan)
            ->post('/account/profile', [
                'name' => 'Rafi Packing',
                'avatar_preset' => 'staff_cap',
            ])
            ->assertRedirect();

        $karyawan->refresh();
        $this->assertSame('Rafi Packing', $karyawan->name);
        $this->assertSame('staff_cap', $karyawan->resolvedAvatarPreset());

        // Endpoint private avatar owner bisa diakses pengguna login dengan header nosniff
        $avatarResponse = $this->actingAs($karyawan)->get("/users/{$owner->id}/avatar");
        $avatarResponse->assertOk();
        $avatarResponse->assertHeader('X-Content-Type-Options', 'nosniff');

        // Buat Note aktif -> harus langsung tersinkron di Banner pinnedNotes & halaman NOT (/tasks) + Dashboard Karyawan
        $this->actingAs($owner)->post('/tasks', [
            'title' => 'Cek Paket Shopee Jam 15:00',
            'description' => 'Pastikan label & bubble wrap aman.',
            'assigned_to' => $karyawan->id,
            'priority' => 'urgent',
            'is_pinned_note' => true,
        ])->assertRedirect();

        $task = DailyTask::query()->firstOrFail();

        $this->actingAs($karyawan)
            ->post("/tasks/{$task->id}/messages", [
                'message' => 'Siap Bu, sedang kami packing.',
            ])
            ->assertRedirect();

        $this->actingAs($owner)
            ->get('/tasks')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('quickTaskAssignees.0.name', 'Rafi Packing')
                ->where('quickTaskAssignees.0.avatar_preset', 'staff_cap')
                ->where('employees.0.name', 'Rafi Packing')
                ->where('employees.0.avatar_preset', 'staff_cap'));

        $this->actingAs($karyawan)
            ->get('/tasks')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('auth.user.avatar_preset', 'staff_cap')
                ->where('pinnedNotes.0.creator_name', 'Ibu Rina Junso')
                ->where('pinnedNotes.0.creator_avatar_preset', 'owner_hijab')
                ->where('pinnedNotes.0.creator_avatar_url', $owner->avatarUrl())
                ->where('tasks.0.creator_avatar_url', $owner->avatarUrl())
                ->where('tasks.0.assignee_avatar_preset', 'staff_cap')
                ->where('tasks.0.messages.0.sender_avatar_preset', 'staff_cap'));

        $this->actingAs($karyawan)
            ->get('/karyawan')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('myTasks.0.creator_avatar_url', $owner->avatarUrl())
                ->where('myTasks.0.creator_avatar_preset', 'owner_hijab'));

        // Owner menghapus foto custom -> kembali ke karakter avatar yang dipilih
        $oldPath = $owner->avatar_path;
        $this->actingAs($owner)
            ->post('/account/profile', [
                'name' => 'Ibu Rina Junso',
                'avatar_preset' => 'owner_female',
                'remove_avatar' => true,
            ])
            ->assertRedirect();

        $owner->refresh();
        $this->assertNull($owner->avatar_path);
        $this->assertNull($owner->avatarUrl());
        $this->assertSame('owner_female', $owner->resolvedAvatarPreset());
        Storage::disk('local')->assertMissing($oldPath);
    }

    public function test_accurate_csv_import_deduplicates_rows_syncs_catalog_and_exports_template(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $karyawan = User::factory()->create(['role' => UserRole::Karyawan]);

        MasterSku::query()->create([
            'sku' => 'JUNSOFW',
            'name' => 'Junso Daily Face Cleanser',
            'product_name' => 'Junso Daily Face Cleanser',
            'price' => 279000,
            'stock_on_hand' => 80,
            'safety_buffer' => 2,
            'is_sellable' => true,
            'is_active' => true,
        ]);

        MasterSku::query()->create([
            'sku' => 'JUNSOAC',
            'name' => 'Junso Acne Care Package',
            'product_name' => 'Junso Acne Care Package',
            'price' => 799000,
            'stock_on_hand' => 49,
            'safety_buffer' => 2,
            'is_sellable' => true,
            'is_active' => true,
        ]);

        // Karyawan tidak boleh ekspor/impor master CSV Accurate
        $this->actingAs($karyawan)->get('/inventory/export-accurate')->assertForbidden();

        // Impor CSV ekspor Accurate yang berisi baris ganda (seperti daftar-barang.xlsx) + paket kode 100037 + bahan kemas 100022
        $csvContent = implode("\n", [
            'No.,Kategori Barang,Kode Barang,Nama Barang,Jenis Barang,Satuan,Def. Hrg. Jual Satuan #1,Kts (Semua Gdng),Stok dapat dijual,Barang Terkirim,Pembelian Belum Tertagih,Penjualan,Diskon Penjualan,Retur Penjualan,Retur Pembelian,Non Aktif,Bundling,SKU_CRM_Junso',
            '1,Skincare,JUNSOFW,JUNSO FACEWASH,INV,PCS,279.000,945,945,110402,210203,400001,400004,400003,110401,TIDAK,TIDAK,JUNSOFW',
            '2,Skincare,JUNSOFW,JUNSO FACEWASH,INV,PCS,279.000,945,945,110402,210203,400001,400004,400003,110401,TIDAK,TIDAK,JUNSOFW',
            '3,Bundling Package,100037,ACNE CARE,INV,Paket,799.000,49,49,110402,210203,400001,400004,400003,110401,TIDAK,TIDAK,JUNSOAC',
            '4,Umum,100022,Box Acne Calming Toner Serum,INV,PCS,0,7,7,110402,210203,400001,400004,400003,110401,TIDAK,TIDAK,',
        ]);

        $csvFile = UploadedFile::fake()->createWithContent('daftar-barang.csv', $csvContent);

        $this->actingAs($owner)
            ->post('/inventory/import-accurate', ['csv_file' => $csvFile])
            ->assertRedirect();

        $fw = MasterSku::query()->where('sku', 'JUNSOFW')->firstOrFail();
        $this->assertSame(945, $fw->stock_on_hand);
        $this->assertSame('Skincare', $fw->category_name);
        $this->assertSame('110402', $fw->resolvedAccountingCodes()['barang_terkirim']);

        $acneCare = MasterSku::query()->where('sku', 'JUNSOAC')->firstOrFail();
        $this->assertSame('100037', $acneCare->accurate_code);
        $this->assertSame('Paket', $acneCare->unit);

        $box = MasterSku::query()->where('sku', '100022')->firstOrFail();
        $this->assertSame(7, $box->stock_on_hand);
        $this->assertFalse($box->is_sellable);
        $this->assertSame('Umum', $box->category_name);

        // Pastikan baris ganda JUNSOFW hanya diproses 1x (hanya 1 movement accurate_import untuk JUNSOFW)
        $this->assertSame(
            1,
            InventoryMovement::query()
                ->where('master_sku_id', $fw->id)
                ->where('source', 'accurate_import')
                ->count()
        );

        // Ekspor CSV kembali menghasilkan header standar Accurate Online
        $exportResponse = $this->actingAs($owner)->get('/inventory/export-accurate');
        $exportResponse->assertOk();
        $exported = $this->xlsxText($exportResponse);
        $this->assertStringContainsString('Kode Barang', $exported);
        $this->assertStringContainsString('100037', $exported);
        $this->assertStringContainsString('100022', $exported);

        // Owner Dashboard langsung menampilkan ringkasan katalog, ERP Laba/Rugi, & Barang Stok Minimum
        $this->actingAs($owner)
            ->get('/owner')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('catalogSummary.total_items', 3)
                ->where('catalogSummary.sellable_items', 2)
                ->where('catalogSummary.material_items', 1)
                ->where('lowStockItems.0.accurate_code', '100022')
                ->has('erpOverview.kpis.net_profit')
                ->has('erpOverview.kpis.unpaid_sales_amount'));
    }

    public function test_owner_can_record_manual_and_csv_shopee_tiktok_orders_with_channel_totals(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $karyawan = User::factory()->create(['role' => UserRole::Karyawan]);

        app(OmnichannelSyncService::class)->ensureDefaultChannels();
        $shopee = Channel::query()->where('code', ChannelCode::Shopee->value)->firstOrFail();
        $tiktok = Channel::query()->where('code', ChannelCode::TikTok->value)->firstOrFail();

        $fw = MasterSku::query()->create([
            'sku' => 'JUNSOFW',
            'accurate_code' => 'JUNSOFW',
            'name' => 'JUNSO FACEWASH',
            'product_name' => 'JUNSO FACEWASH',
            'variant_name' => '100ml',
            'category_name' => 'Skincare',
            'unit' => 'PCS',
            'is_sellable' => true,
            'price' => 279000,
            'hpp_cost' => 95000,
            'stock_on_hand' => 50,
            'safety_buffer' => 10,
            'is_active' => true,
        ]);

        // Karyawan tanpa izin orders.manage diarahkan ke "Minta akses", dan tetap dilarang menautkan SKU toko.
        $karyawan->syncPermissions([]);
        $this->actingAs($karyawan)
            ->post('/orders/manual', [
                'channel_id' => $shopee->id,
                'master_sku_id' => $fw->id,
                'qty' => 1,
                'status' => UnifiedOrderStatus::ReadyToShip->value,
                'buyer_name' => 'Unauthorized',
            ])
            ->assertRedirect()
            ->assertSessionHas('access_required', Permission::OrdersManage->value);
        $this->assertSame(0, OmnichannelOrder::query()->count());
        $this->actingAs($karyawan)
            ->post("/orders/channels/{$shopee->id}/link-skus")
            ->assertForbidden();

        // Owner menautkan semua SKU jual ke kanal Shopee & TikTok Shop
        $this->actingAs($owner)
            ->post("/orders/channels/{$shopee->id}/link-skus")
            ->assertRedirect();
        $this->actingAs($owner)
            ->post("/orders/channels/{$tiktok->id}/link-skus")
            ->assertRedirect();

        $this->assertSame(1, ChannelListing::query()->where('channel_id', $shopee->id)->count());
        $this->assertSame(1, ChannelListing::query()->where('channel_id', $tiktok->id)->count());

        // Owner mencatat 1 order Shopee secara manual (2 pcs) -> fee default 6.5% & stok berkurang
        $this->actingAs($owner)
            ->post('/orders/manual', [
                'channel_id' => $shopee->id,
                'master_sku_id' => $fw->id,
                'qty' => 2,
                'status' => UnifiedOrderStatus::ReadyToShip->value,
                'buyer_name' => 'Alya Shopee',
                'shipping_city' => 'Bandung',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $shopeeOrder = OmnichannelOrder::query()->where('channel_id', $shopee->id)->firstOrFail();
        $this->assertSame(558000, $shopeeOrder->gross_amount);
        // Tanpa angka potongan resmi, potongan tidak ditebak: 0 dan ditandai menunggu data.
        $this->assertSame(0, $shopeeOrder->platform_fee);
        $this->assertSame('pending', $shopeeOrder->fee_source);
        $this->assertSame(UnifiedOrderStatus::ReadyToShip, $shopeeOrder->status_unified);

        // Owner mengimpor CSV TikTok Shop Seller Center (3 pcs dalam 1 pesanan)
        $tiktokCsv = implode("\n", [
            'Order ID,Order Status,Seller SKU,Product Name,Quantity,SKU Unit Original Price,Order Amount,Buyer Username,City,Tracking ID,Created Time',
            'TTS-CSV-8801,Awaiting Shipment,JUNSOFW,JUNSO FACEWASH,3,279000,837000,Rina TikTok,Surabaya,JT998877,2026-12-04 10:15:00',
        ]);
        $file = UploadedFile::fake()->createWithContent('tiktok_orders.csv', $tiktokCsv);

        $this->actingAs($owner)
            ->post('/orders/import-csv', [
                'channel_id' => $tiktok->id,
                'csv_file' => $file,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $tiktokOrder = OmnichannelOrder::query()->where('order_number', 'TTS-CSV-8801')->firstOrFail();
        $this->assertSame(837000, $tiktokOrder->gross_amount);
        $this->assertSame(UnifiedOrderStatus::ReadyToShip, $tiktokOrder->status_unified);

        // Unduh contoh template CSV marketplace berhasil
        $tplRes = $this->actingAs($owner)->get('/orders/template-csv');
        $tplRes->assertOk();
        $tplCsv = $this->xlsxText($tplRes);
        $this->assertStringContainsString('order_number,sku,nama_produk', $tplCsv);
        $this->assertStringContainsString('SHP-20261204-001', $tplCsv);

        // Halaman /orders Owner menampilkan ringkasan jumlah per toko + omzet
        $this->actingAs($owner)
            ->get('/orders')
            ->assertOk()
            ->assertInertia(function ($page) {
                $summary = collect($page->toArray()['props']['channelSummary'])->keyBy('code');
                $this->assertSame(1, $summary['shopee']['orders_count']);
                $this->assertSame(2, $summary['shopee']['units_count']);
                $this->assertSame(1, $summary['shopee']['ready_count']);
                $this->assertSame(558000, $summary['shopee']['gross_amount']);
                $this->assertSame(1, $summary['tiktok']['orders_count']);
                $this->assertSame(3, $summary['tiktok']['units_count']);
                $this->assertSame(1, $summary['tiktok']['ready_count']);
                $this->assertSame(837000, $summary['tiktok']['gross_amount']);
            });

        // Karyawan melihat jumlah order/pcs/siap kemas di /orders & /karyawan TANPA data omzet rupiah
        $this->actingAs($karyawan)
            ->get('/orders')
            ->assertOk()
            ->assertInertia(function ($page) {
                $summary = collect($page->toArray()['props']['channelSummary'])->keyBy('code');
                $this->assertSame(2, $summary['shopee']['units_count']);
                $this->assertNull($summary['shopee']['gross_amount']);
                $this->assertSame(3, $summary['tiktok']['units_count']);
                $this->assertNull($summary['tiktok']['gross_amount']);
            });

        $this->actingAs($karyawan)
            ->get('/karyawan')
            ->assertOk()
            ->assertInertia(function ($page) {
                $ops = collect($page->toArray()['props']['channelOpsSummary'])->keyBy('code');
                $this->assertSame(1, $ops['shopee']['ready_count']);
                $this->assertSame(2, $ops['shopee']['units_count']);
                $this->assertSame(1, $ops['tiktok']['ready_count']);
                $this->assertSame(3, $ops['tiktok']['units_count']);
            });

        // Owner dashboard menyertakan ready_count per toko pada channelBreakdown
        $this->actingAs($owner)
            ->get('/owner')
            ->assertOk()
            ->assertInertia(function ($page) {
                $breakdown = collect($page->toArray()['props']['channelBreakdown'])->keyBy('code');
                $this->assertSame(1, $breakdown['shopee']['ready_count']);
                $this->assertSame(1, $breakdown['tiktok']['ready_count']);
            });
    }

    public function test_web_bridge_overview_syncs_duplicate_phone_customers_and_preserves_accurate_baseline(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Owner]);

        app(CrmSettingsService::class)->update([
            'junso_web_base_url' => 'https://junso.id',
            'junso_bridge_secret' => 'prod-secret',
        ]);

        $sync = app(OmnichannelSyncService::class);
        $sync->ensureDefaultChannels();
        $web = Channel::query()->where('code', ChannelCode::WebJunso->value)->firstOrFail();

        // SKU sudah memiliki baseline gudang Accurate (945 pcs), sedangkan web stok 80 pcs
        $fw = MasterSku::query()->create([
            'sku' => 'JUNSOFW',
            'accurate_code' => 'JUNSOFW',
            'name' => 'Junso Daily Face Cleanser',
            'product_name' => 'Junso Daily Face Cleanser',
            'price' => 279000,
            'stock_on_hand' => 945,
            'safety_buffer' => 2,
            'is_sellable' => true,
            'is_active' => true,
        ]);
        InventoryMovement::query()->create([
            'master_sku_id' => $fw->id,
            'delta' => 945,
            'stock_after' => 945,
            'source' => 'accurate_import',
            'reference_id' => 'ACC-TEST',
            'note' => 'Baseline Accurate',
            'created_at' => now(),
        ]);

        Http::fake([
            'https://junso.id/api/bridge/products' => Http::response([
                'data' => [[
                    'id' => 1,
                    'name' => 'Junso Daily Face Cleanser',
                    'slug' => 'face-cleanser',
                    'is_active' => true,
                    'category' => 'Cleanser',
                    'variants' => [[
                        'id' => 1,
                        'name' => '100 ml',
                        'sku' => 'JUNSOFW',
                        'price' => 279000,
                        'weight_grams' => 100,
                        'stock' => 80,
                        'is_active' => true,
                    ]],
                ]],
            ], 200),
            'https://junso.id/api/bridge/health' => Http::sequence()
                ->push([
                    'status' => 'ok',
                    'store' => 'Junso',
                    'counts' => [
                        'products' => 8,
                        'active_variants' => 8,
                        'variants' => 8,
                        'total_stock' => 623,
                        'orders' => 8,
                        'paid_orders' => 2,
                        'cancelled_orders' => 6,
                        'units_total' => 12,
                        'units_sold' => 6,
                        'customers' => 25,
                        'active_memberships' => 6,
                        'points_total' => 327,
                    ],
                ], 200)
                ->push([
                    'status' => 'ok',
                    'store' => 'Junso',
                    'counts' => [
                        'products' => 8,
                        'active_variants' => 8,
                        'variants' => 8,
                        'total_stock' => 943,
                        'orders' => 8,
                        'paid_orders' => 2,
                        'cancelled_orders' => 6,
                        'units_total' => 12,
                        'units_sold' => 6,
                        'customers' => 25,
                        'active_memberships' => 6,
                        'points_total' => 327,
                    ],
                ], 200),
            'https://junso.id/api/bridge/variants/JUNSOFW/stock' => Http::response([
                'sku' => 'JUNSOFW',
                'stock' => 943,
            ], 200),
            'https://junso.id/api/bridge/customers*' => Http::response([
                'data' => [
                    [
                        'id' => 5,
                        'name' => 'Erik',
                        'email' => 'cs.junso@gmail.com',
                        'phone' => '082276731453',
                        'points_balance' => 10,
                        'membership' => ['member_no' => '454795938626', 'status' => 'active'],
                    ],
                    [
                        'id' => 6,
                        'name' => 'rikjen',
                        'email' => 'rikjensihotang@gmail.com',
                        'phone' => '082276731453',
                        'points_balance' => 20,
                        'membership' => ['member_no' => '953643761498', 'status' => 'rejected'],
                    ],
                ],
                'meta' => ['current_page' => 1, 'last_page' => 1, 'total' => 2],
            ], 200),
        ]);

        $sync->syncProducts($web);
        $sync->syncCustomersFromWeb($web);

        // Baseline Accurate (945) TIDAK tertimpa oleh stok web (80), tetapi listing web mencatat 80
        $this->assertSame(945, $fw->fresh()->stock_on_hand);
        $this->assertSame(80, ChannelListing::query()->where('master_sku_id', $fw->id)->value('last_synced_stock'));

        // Kedua pelanggan berbeda akun (id 5 & 6) tetap tersimpan terpisah walau no HP sama
        $this->assertSame(2, CrmCustomer::query()->whereIn('junso_user_id', [5, 6])->count());
        $this->assertSame('cs.junso@gmail.com', CrmCustomer::query()->where('junso_user_id', 5)->value('email'));
        $this->assertSame('rikjensihotang@gmail.com', CrmCustomer::query()->where('junso_user_id', 6)->value('email'));

        // Owner dashboard, admin dashboard, karyawan dashboard, dan inventory menerima data web terhubung sesuai RBAC
        $admin = User::factory()->create(['role' => UserRole::Administrator]);
        $karyawan = User::factory()->create(['role' => UserRole::Karyawan]);

        $this->actingAs($owner)
            ->get('/owner')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('webOverview.source_url', 'https://junso.id')
                ->where('webOverview.web_stock_total', 623)
                ->where('webOverview.warehouse_sellable_stock', 945)
                ->where('webOverview.customers_count', 25)
                ->where('webOverview.active_members', 6)
                ->where('webOverview.points_total', 327)
                ->where('webOverview.products_breakdown.0.sku', 'JUNSOFW')
                ->where('webOverview.products_breakdown.0.web_stock', 80));

        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('webOverview.web_stock_total', 623)
                ->where('webOverview.customers_count', 25));

        $this->actingAs($karyawan)
            ->get('/karyawan')
            ->assertOk()
            ->assertInertia(function ($page) {
                $ops = $page->toArray()['props']['webOpsOverview'];
                $this->assertSame(623, $ops['web_stock_total']);
                $this->assertSame('JUNSOFW', $ops['products_breakdown'][0]['sku']);
                $this->assertArrayNotHasKey('price', $ops['products_breakdown'][0]);
            });

        $this->actingAs($owner)
            ->get('/inventory')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('summaryCounts.web_stock_total', 623)
                ->where('summaryCounts.warehouse_sellable_stock', 945));

        $this->actingAs($owner)
            ->get('/customers')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('customerSummary.web_customers', 2)
                ->where('customerSummary.active_members', 6)
                ->where('customerSummary.points_total', 327));

        $this->actingAs($owner)
            ->get('/warehouse')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('webOverview.web_stock_total', 623)
                ->where('webOverview.warehouse_sellable_stock', 945));

        $this->actingAs($admin)
            ->get('/settings')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('webOverview.source_url', 'https://junso.id')
                ->where('webOverview.web_stock_total', 623));

        $this->actingAs($admin)
            ->get('/sync-logs')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('syncSummary.web_source_url', 'https://junso.id'));

        // Owner bisa dorong seluruh stok jual gudang ke Website via POST /inventory/push-all-web
        // Karyawan ditolak 403 Forbidden
        $this->actingAs($karyawan)
            ->post('/inventory/push-all-web')
            ->assertForbidden();

        $this->actingAs($owner)
            ->post('/inventory/push-all-web')
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(943, ChannelListing::query()->where('master_sku_id', $fw->id)->value('last_synced_stock'));

        // Log gagal dari kanal lain (mis. TikTok Affiliate) tidak boleh mencemari indikator error Website junso.id.
        $tiktok = Channel::query()->where('code', ChannelCode::TikTok->value)->first();
        if ($tiktok !== null) {
            SyncLog::query()->create([
                'channel_id' => $tiktok->id,
                'direction' => 'inbound',
                'topic' => 'affiliate.orders_sync',
                'status' => 'failed',
                'message' => 'Scope belum aktif di TikTok.',
            ]);
        }

        $this->actingAs($owner)
            ->get('/warehouse')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('webOverview.connection_ok', true)
                ->where('webOverview.failed_logs_24h', 0)
                ->where('webOverview.web_stock_total', 943));
    }

    /** Isi unduhan Excel sebagai teks: sel dipisah koma, baris dipisah baris baru. */
    private function xlsxText(TestResponse $response): string
    {
        $path = $response->baseResponse->getFile()->getPathname();

        return implode("\n", array_map(
            fn (array $row): string => implode(',', $row),
            SpreadsheetReader::xlsxRows($path),
        ));
    }
}
