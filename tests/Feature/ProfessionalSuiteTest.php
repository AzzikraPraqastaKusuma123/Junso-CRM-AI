<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\CrmCustomer;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\OmnichannelOrderItem;
use App\Models\SkuBundleItem;
use App\Models\SystemAlert;
use App\Models\User;
use App\Services\CrmSettingsService;
use App\Services\DatabaseBackupService;
use App\Services\RestockForecastService;
use App\Services\TokenMonitorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProfessionalSuiteTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(UserRole $role, array $permissions = []): User
    {
        $user = User::factory()->create([
            'role' => $role->value,
            'is_active' => true,
        ]);
        foreach ($permissions as $perm) {
            $user->permissions()->firstOrCreate(['permission' => $perm]);
        }

        return $user;
    }

    public function test_admin_diagnostics_runs_and_enforces_rbac(): void
    {
        $admin = $this->makeUser(UserRole::Administrator);
        $owner = $this->makeUser(UserRole::Owner);
        $staff = $this->makeUser(UserRole::Karyawan);

        $this->actingAs($owner)->post('/admin/tokens/diagnostics')->assertForbidden();
        $this->actingAs($staff)->post('/admin/tokens/diagnostics')->assertForbidden();

        $this->actingAs($admin)
            ->post('/admin/tokens/diagnostics')
            ->assertRedirect();

        $this->actingAs($admin)
            ->get('/admin/tokens')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/tokens')
                ->where('diagnostics.summary.total', 12)
                ->has('diagnostics.checks', 12)
            );
    }

    public function test_ai_token_budget_cap_triggers_warning_and_critical_alerts(): void
    {
        $settings = app(CrmSettingsService::class);
        $settings->update([
            'ai_daily_token_limit' => 1000,
            'ai_monthly_token_limit' => 5000,
        ]);

        $monitor = app(TokenMonitorService::class);

        // 850 / 1000 = 85% -> warning alert.
        $monitor->recordAiUsage('gemini', 'gemini-2.5-flash', 'assistant.chat', 'success', 500, 350, 0, 850, 200, 200);
        $warn = SystemAlert::query()->where('code', 'ai.token_budget_daily')->where('status', SystemAlert::STATUS_OPEN)->first();
        $this->assertNotNull($warn);
        $this->assertSame(SystemAlert::SEVERITY_WARNING, $warn->severity);

        // +250 = 1100 / 1000 = 110% -> escalates to critical.
        $monitor->recordAiUsage('gemini', 'gemini-2.5-flash', 'assistant.chat', 'success', 150, 100, 0, 250, 180, 200);
        $warn->refresh();
        $this->assertSame(SystemAlert::SEVERITY_CRITICAL, $warn->severity);

        $budget = $monitor->budgetStatus();
        $this->assertSame(1100, $budget['daily_used']);
        $this->assertSame('exceeded', $budget['daily_status']);
    }

    public function test_database_backup_create_download_delete_and_blocks_traversal(): void
    {
        $admin = $this->makeUser(UserRole::Administrator);
        $backups = app(DatabaseBackupService::class);

        $before = collect($backups->listBackups())->pluck('filename')->all();

        $this->actingAs($admin)
            ->post('/admin/tokens/backup')
            ->assertRedirect()
            ->assertSessionHas('success');

        $after = collect($backups->listBackups())->pluck('filename')->all();
        $created = array_values(array_diff($after, $before));
        $this->assertNotEmpty($created);
        $filename = $created[0];

        $this->actingAs($admin)
            ->get('/admin/tokens/backups/'.$filename)
            ->assertOk()
            ->assertHeader('content-type', 'application/gzip');

        // Path traversal / invalid filename blocked.
        $this->actingAs($admin)
            ->get('/admin/tokens/backups/..env')
            ->assertNotFound();

        $this->actingAs($admin)
            ->delete('/admin/tokens/backups/'.$filename)
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertNull($backups->resolveBackupPath($filename));
    }

    public function test_tiktok_finance_reconciliation_updates_real_fees_and_payout(): void
    {
        $owner = $this->makeUser(UserRole::Owner, ['finance.manage']);
        $staff = $this->makeUser(UserRole::Karyawan);

        $this->actingAs($staff)->post('/finance/reconcile-tiktok')->assertForbidden();

        app(CrmSettingsService::class)->update([
            'tiktok_app_key' => 'test_app_key',
            'tiktok_app_secret' => 'test_app_secret',
        ]);

        $tiktok = Channel::query()->create([
            'code' => ChannelCode::TikTok->value,
            'name' => 'TikTok Shop',
            'mode' => 'live',
            'is_active' => true,
            'external_shop_id' => '7494241213238052647',
            'access_token' => 'live_token',
            'token_expires_at' => now()->addDays(5),
            'credentials' => ['shop_cipher' => 'ROW_TEST'],
        ]);

        $order = OmnichannelOrder::query()->create([
            'channel_id' => $tiktok->id,
            'external_order_id' => '581000123456',
            'order_number' => 'TT-581000123456',
            'status_unified' => UnifiedOrderStatus::Completed->value,
            'status_raw' => 'COMPLETED',
            'buyer_name' => 'Alya',
            'subtotal' => 200000,
            'discount_amount' => 0,
            'platform_fee' => 16000,
            'shipping_cost' => 0,
            'gross_amount' => 200000,
            'net_payout' => 184000,
            'ordered_at' => now()->subDays(2),
        ]);

        Http::fake([
            '*finance/202507/orders/unsettled*' => Http::response([
                'code' => 0,
                'message' => 'Success',
                'data' => ['transactions' => [], 'next_page_token' => ''],
            ], 200),
            '*finance/202501/orders/581000123456/statement_transactions*' => Http::response([
                'code' => 0,
                'message' => 'Success',
                'data' => [
                    'order_id' => '581000123456',
                    'currency' => 'IDR',
                    'revenue_amount' => '200000',
                    'fee_and_tax_amount' => '-15000',
                    'shipping_cost_amount' => '-6500',
                    'settlement_amount' => '178500',
                    'sku_transactions' => [['sku_id' => '1', 'settlement_amount' => '178500']],
                ],
            ], 200),
        ]);

        $this->actingAs($owner)
            ->post('/finance/reconcile-tiktok')
            ->assertRedirect()
            ->assertSessionHas('success');

        $order->refresh();
        $this->assertSame(21500, $order->platform_fee);
        $this->assertSame(178500, $order->net_payout);
        $this->assertSame('tiktok_settled', $order->fee_source);
        $this->assertNotNull($order->fee_synced_at);
    }

    public function test_restock_forecast_computes_velocity_including_bundles_and_respects_rbac(): void
    {
        $owner = $this->makeUser(UserRole::Owner);
        $staff = $this->makeUser(UserRole::Karyawan);

        $web = Channel::query()->create([
            'code' => ChannelCode::WebJunso->value,
            'name' => 'Website junso.id',
            'mode' => 'live',
            'is_active' => true,
        ]);

        $serum = MasterSku::query()->create([
            'sku' => 'JUNSO-SRM',
            'name' => 'Junso Serum',
            'product_name' => 'Junso Serum',
            'price' => 150000,
            'cost_price' => 50000,
            'packaging_cost' => 5000,
            'stock_on_hand' => 10,
            'safety_buffer' => 5,
            'is_bundle' => false,
            'is_sellable' => true,
            'is_active' => true,
        ]);

        $bundle = MasterSku::query()->create([
            'sku' => 'JUNSO-PAKET',
            'name' => 'Paket 2x Serum',
            'product_name' => 'Paket 2x Serum',
            'price' => 280000,
            'stock_on_hand' => 0,
            'safety_buffer' => 2,
            'is_bundle' => true,
            'is_sellable' => true,
            'is_active' => true,
        ]);

        SkuBundleItem::query()->create([
            'bundle_sku_id' => $bundle->id,
            'component_sku_id' => $serum->id,
            'qty' => 2,
        ]);

        $order = OmnichannelOrder::query()->create([
            'channel_id' => $web->id,
            'external_order_id' => 'ORD-1',
            'order_number' => 'JNS-001',
            'status_unified' => UnifiedOrderStatus::Completed->value,
            'status_raw' => 'completed',
            'buyer_name' => 'Dina',
            'subtotal' => 710000,
            'gross_amount' => 710000,
            'net_payout' => 710000,
            'ordered_at' => now()->subDays(5),
        ]);

        // 10 direct + 10 bundles * 2 = 30 pcs in 30 days -> 1.0/day -> 10 days of inventory (critical <= 14).
        OmnichannelOrderItem::query()->create([
            'omnichannel_order_id' => $order->id,
            'master_sku_id' => $serum->id,
            'sku' => $serum->sku,
            'product_name' => $serum->name,
            'qty' => 10,
            'unit_price' => 150000,
            'line_total' => 1500000,
        ]);
        OmnichannelOrderItem::query()->create([
            'omnichannel_order_id' => $order->id,
            'master_sku_id' => $bundle->id,
            'sku' => $bundle->sku,
            'product_name' => $bundle->name,
            'qty' => 10,
            'unit_price' => 280000,
            'line_total' => 2800000,
        ]);

        $map = app(RestockForecastService::class)->forecastMap(true);
        $this->assertSame(30, $map[$serum->id]['sold_30d']);
        $this->assertSame(10, $map[$serum->id]['days_of_inventory']);
        $this->assertSame('critical', $map[$serum->id]['urgency']);
        $this->assertGreaterThan(0, $map[$serum->id]['suggested_po_qty']);

        // Karyawan sees restock forecast on /warehouse WITHOUT cost_price.
        $this->actingAs($staff)
            ->get('/warehouse')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('warehouse/index')
                ->where('restockRecommendations.0.sku', 'JUNSO-SRM')
                ->where('restockRecommendations.0.cost_price', null)
            );

        // Owner sees Executive Print Report; Karyawan & Admin blocked.
        $this->actingAs($owner)->get('/reports/executive-print?period=30d')->assertOk();
        $this->actingAs($staff)->get('/reports/executive-print')->assertForbidden();
        $this->actingAs($this->makeUser(UserRole::Administrator))->get('/reports/executive-print')->assertForbidden();
    }

    public function test_visual_sku_listing_remap_moves_listing_and_relinks_orders(): void
    {
        $owner = $this->makeUser(UserRole::Owner, ['products.edit']);
        $tiktok = Channel::query()->create([
            'code' => ChannelCode::TikTok->value,
            'name' => 'TikTok Shop',
            'mode' => 'live',
            'is_active' => true,
        ]);

        $placeholder = MasterSku::query()->create([
            'sku' => 'TIKTOK-999-111',
            'name' => 'Auto Placeholder',
            'product_name' => 'Auto Placeholder',
            'price' => 100000,
            'stock_on_hand' => 0,
            'safety_buffer' => 0,
            'is_bundle' => false,
            'is_sellable' => true,
            'is_active' => true,
        ]);

        $realSku = MasterSku::query()->create([
            'sku' => 'JUNSOAC',
            'name' => 'Junso Acne Cream',
            'product_name' => 'Junso Acne Cream',
            'price' => 100000,
            'stock_on_hand' => 25,
            'safety_buffer' => 5,
            'is_bundle' => false,
            'is_sellable' => true,
            'is_active' => true,
        ]);

        $listing = ChannelListing::query()->create([
            'channel_id' => $tiktok->id,
            'master_sku_id' => $placeholder->id,
            'external_product_id' => '999',
            'external_variant_id' => '111',
            'external_sku' => 'TIKTOK-999-111',
            'external_name' => 'Junso Acne Cream TikTok',
            'channel_price' => 100000,
            'sync_stock' => false,
        ]);

        $order = OmnichannelOrder::query()->create([
            'channel_id' => $tiktok->id,
            'external_order_id' => 'TT-99',
            'order_number' => 'TT-99',
            'status_unified' => UnifiedOrderStatus::ReadyToShip->value,
            'status_raw' => 'AWAITING_SHIPMENT',
            'buyer_name' => 'Rani',
            'subtotal' => 100000,
            'gross_amount' => 100000,
            'net_payout' => 92000,
            'ordered_at' => now(),
        ]);

        $item = OmnichannelOrderItem::query()->create([
            'omnichannel_order_id' => $order->id,
            'master_sku_id' => $placeholder->id,
            'sku' => 'TIKTOK-999-111',
            'product_name' => 'Junso Acne Cream TikTok',
            'qty' => 2,
            'unit_price' => 100000,
            'line_total' => 200000,
        ]);

        $this->actingAs($owner)
            ->patch("/inventory/listings/{$listing->id}/remap", [
                'master_sku_id' => $realSku->id,
                'relink_orders' => true,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $listing->refresh();
        $item->refresh();
        $this->assertSame($realSku->id, $listing->master_sku_id);
        $this->assertSame($realSku->id, $item->master_sku_id);
    }

    public function test_packing_slip_and_skincare_wa_followup_hide_financials_for_karyawan(): void
    {
        $staff = $this->makeUser(UserRole::Karyawan);
        $admin = $this->makeUser(UserRole::Administrator);

        $web = Channel::query()->create([
            'code' => ChannelCode::WebJunso->value,
            'name' => 'Website junso.id',
            'mode' => 'live',
            'is_active' => true,
        ]);

        $customer = CrmCustomer::query()->create([
            'name' => 'Siti Rahma',
            'phone_normalized' => '081234567890',
            'city' => 'Bandung',
            'orders_count' => 2,
            'total_spent' => 450000,
            'last_order_at' => now()->subDays(45),
        ]);

        $order = OmnichannelOrder::query()->create([
            'channel_id' => $web->id,
            'crm_customer_id' => $customer->id,
            'external_order_id' => 'W-77',
            'order_number' => 'JNS-77',
            'status_unified' => UnifiedOrderStatus::ReadyToShip->value,
            'status_raw' => 'paid',
            'buyer_name' => 'Siti Rahma',
            'shipping_city' => 'Bandung',
            'subtotal' => 225000,
            'gross_amount' => 225000,
            'net_payout' => 225000,
            'ordered_at' => now()->subDays(45),
        ]);

        OmnichannelOrderItem::query()->create([
            'omnichannel_order_id' => $order->id,
            'sku' => 'JUNSOFW',
            'product_name' => 'Junso Facial Wash',
            'qty' => 3,
            'unit_price' => 75000,
            'line_total' => 225000,
        ]);

        // Packing slip: accessible to Karyawan, blocked for Admin, no Rupiah fields.
        $this->actingAs($admin)->get('/orders/packing-slip')->assertForbidden();
        $this->actingAs($staff)
            ->get('/orders/packing-slip?status=ready_to_ship')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('orders/packing-slip')
                ->where('orders.0.order_number', 'JNS-77')
                ->missing('orders.0.gross_amount')
                ->where('pickList.0.sku', 'JUNSOFW')
                ->where('pickList.0.total_qty', 3)
            );

        // Skincare Repeat-Order WA queue: detects 45-day customer with wa.me link, hides total_spent from Karyawan.
        $this->actingAs($staff)
            ->get('/customers?segment=repeat_due')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('customers/index')
                ->where('repeatDueCount', 1)
                ->where('repeatOrderQueue.0.name', 'Siti Rahma')
                ->where('repeatOrderQueue.0.last_product', 'Junso Facial Wash')
                ->where('customers.data.0.total_spent', null)
                ->where('repeatOrderQueue.0.wa_url', fn (string $u) => str_starts_with($u, 'https://wa.me/6281234567890?text='))
            );
    }
}
