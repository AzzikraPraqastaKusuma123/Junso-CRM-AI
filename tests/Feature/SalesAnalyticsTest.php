<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\DailyTask;
use App\Models\LiveSession;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\SkuBundleItem;
use App\Models\User;
use App\Services\CrmSettingsService;
use App\Services\ErpReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SalesAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role, string $email): User
    {
        return User::query()->create([
            'name' => ucfirst($role->value).' '.$email,
            'email' => $email,
            'role' => $role,
            'password' => 'Rahasia1234',
        ]);
    }

    /**
     * @return array{ss: MasterSku, fw: MasterSku, box: MasterSku, tiktok: Channel}
     */
    private function seedSales(): array
    {
        $ss = MasterSku::query()->create(['sku' => 'JUNSOSS', 'name' => 'Sun Shield', 'product_name' => 'Sun Shield', 'price' => 100000, 'cost_price' => 40000, 'stock_on_hand' => 70, 'safety_buffer' => 2, 'is_sellable' => true, 'is_active' => true]);
        $fw = MasterSku::query()->create(['sku' => 'JUNSOFW', 'name' => 'Face Wash', 'product_name' => 'Face Wash', 'price' => 80000, 'cost_price' => 0, 'stock_on_hand' => 50, 'safety_buffer' => 2, 'is_sellable' => true, 'is_active' => true]);
        $box = MasterSku::query()->create(['sku' => 'BOXSS', 'name' => 'Box Sun Shield', 'product_name' => 'Box Sun Shield', 'price' => 180000, 'cost_price' => 0, 'stock_on_hand' => 0, 'is_bundle' => true, 'is_sellable' => true, 'is_active' => true]);
        SkuBundleItem::query()->create(['bundle_sku_id' => $box->id, 'component_sku_id' => $ss->id, 'qty' => 2]);

        $tiktok = Channel::query()->create(['code' => ChannelCode::TikTok->value, 'name' => 'TikTok Shop', 'mode' => 'sandbox', 'is_active' => true]);

        $order = OmnichannelOrder::query()->create([
            'channel_id' => $tiktok->id,
            'external_order_id' => 'TT-1',
            'order_number' => 'TT-1',
            'status_unified' => UnifiedOrderStatus::Completed,
            'status_raw' => 'COMPLETED',
            'subtotal' => 480000,
            'gross_amount' => 480000,
            'net_payout' => 441600,
            'buyer_name' => 'Pembeli',
            'ordered_at' => now()->subDays(2),
        ]);
        // 1 item tertaut via master_sku_id walau kode SKU kanal berbeda.
        $order->items()->create(['master_sku_id' => $ss->id, 'sku' => 'TT-SS-001', 'product_name' => 'Sun Shield', 'qty' => 3, 'unit_price' => 100000, 'line_total' => 300000]);
        $order->items()->create(['master_sku_id' => $box->id, 'sku' => 'BOXSS', 'product_name' => 'Box Sun Shield', 'qty' => 1, 'unit_price' => 180000, 'line_total' => 180000]);

        // Pesanan belum dibayar tidak boleh dihitung.
        OmnichannelOrder::query()->create([
            'channel_id' => $tiktok->id,
            'external_order_id' => 'TT-2',
            'order_number' => 'TT-2',
            'status_unified' => UnifiedOrderStatus::Unpaid,
            'status_raw' => 'UNPAID',
            'gross_amount' => 999000,
            'net_payout' => 0,
            'buyer_name' => 'Belum Bayar',
            'ordered_at' => now()->subDay(),
        ])->items()->create(['master_sku_id' => $ss->id, 'sku' => 'JUNSOSS', 'product_name' => 'Sun Shield', 'qty' => 50, 'unit_price' => 1, 'line_total' => 50]);

        return compact('ss', 'fw', 'box', 'tiktok');
    }

    public function test_owner_sees_product_sales_with_financials_and_bundle_explosion(): void
    {
        $seed = $this->seedSales();
        $owner = $this->user(UserRole::Owner, 'owner@junso.id');

        $this->actingAs($owner)
            ->get('/sales-analytics?period=30d')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('sales-analytics/index')
                ->where('canViewFinancials', true)
                ->where('summary.total_units', 4)
                ->where('summary.orders_count', 1)
                ->where('summary.revenue', 480000)
                ->where('summary.channel_units.tiktok', 4)
                ->where('products.0.sku', 'JUNSOSS')
                ->where('products.0.units', 3)
                ->where('products.0.via_bundle', 2)
                ->where('products.0.total_out', 5)
                ->where('products.0.channels.tiktok', 3)
                ->where('products.0.revenue', 300000)
                ->where('products.0.gross_profit', 300000 - 3 * 40000)
                ->etc());

        $this->assertNotNull($seed['ss']);
    }

    public function test_karyawan_sees_units_but_no_rupiah(): void
    {
        $this->seedSales();
        $staff = $this->user(UserRole::Karyawan, 'staff@junso.id');

        $this->actingAs($staff)
            ->get('/sales-analytics')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canViewFinancials', false)
                ->where('canCreateTask', false)
                ->where('summary.total_units', 4)
                ->where('summary.revenue', null)
                ->where('summary.gross_profit', null)
                ->where('products.0.revenue', null)
                ->where('products.0.gross_profit', null)
                ->where('live.summary.gmv', null)
                ->where('assignees', [])
                ->etc());
    }

    public function test_dashboards_show_seven_day_product_snapshot_without_rupiah(): void
    {
        $this->seedSales();
        $staff = $this->user(UserRole::Karyawan, 'staff@junso.id');

        $this->actingAs($staff)
            ->get('/karyawan')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('salesSnapshot.total_units', 4)
                ->where('salesSnapshot.top.0.sku', 'JUNSOSS')
                ->where('salesSnapshot.top.0.total_out', 5)
                ->missing('salesSnapshot.top.0.revenue')
                ->etc());
    }

    public function test_administrator_cannot_open_sales_analytics(): void
    {
        $admin = $this->user(UserRole::Administrator, 'admin@junso.id');

        $this->actingAs($admin)->get('/sales-analytics')->assertForbidden();
    }

    public function test_karyawan_live_input_ignores_money_and_cannot_edit_others(): void
    {
        $seed = $this->seedSales();
        $staff = $this->user(UserRole::Karyawan, 'staff@junso.id');
        $other = $this->user(UserRole::Karyawan, 'staff2@junso.id');

        $payload = [
            'host_name' => 'Rina',
            'started_at' => now('Asia/Jakarta')->subHours(3)->format('Y-m-d\TH:i'),
            'ended_at' => now('Asia/Jakarta')->subHour()->format('Y-m-d\TH:i'),
            'viewers_total' => 1000,
            'product_clicks' => 100,
            'orders_count' => 10,
            'gmv' => 9999999,
            'ad_spend' => 500000,
            'products' => [['id' => $seed['ss']->id, 'units' => 12]],
        ];

        $this->actingAs($staff)->post('/sales-analytics/live', $payload)->assertRedirect();

        $session = LiveSession::query()->firstOrFail();
        $this->assertSame(0, $session->gmv);
        $this->assertSame(0, $session->ad_spend);
        $this->assertSame(12, $session->units_sold, 'unit terjual diambil dari jumlah pcs per produk');
        $this->assertSame($staff->id, $session->created_by);

        $this->actingAs($other)->put("/sales-analytics/live/{$session->id}", $payload)->assertForbidden();
        $this->actingAs($other)->delete("/sales-analytics/live/{$session->id}")->assertForbidden();

        $owner = $this->user(UserRole::Owner, 'owner@junso.id');
        $this->actingAs($owner)->put("/sales-analytics/live/{$session->id}", $payload)->assertRedirect();
        $this->assertSame(9999999, $session->refresh()->gmv);

        // Karyawan mengedit lagi: nilai rupiah yang sudah diisi Owner tetap utuh.
        $this->actingAs($staff)->put("/sales-analytics/live/{$session->id}", [...$payload, 'gmv' => 1])->assertRedirect();
        $this->assertSame(9999999, $session->refresh()->gmv);
    }

    public function test_only_owner_can_turn_insight_into_task(): void
    {
        $staff = $this->user(UserRole::Karyawan, 'staff@junso.id');
        $owner = $this->user(UserRole::Owner, 'owner@junso.id');

        $this->actingAs($staff)->post('/sales-analytics/tasks', ['title' => 'x'])->assertForbidden();

        $this->actingAs($owner)->post('/sales-analytics/tasks', [
            'title' => 'Stok Sun Shield cukup ±5 hari',
            'description' => 'Siapkan restock.',
            'assigned_to' => $staff->id,
            'area' => 'stok',
        ])->assertRedirect();

        $task = DailyTask::query()->firstOrFail();
        $this->assertSame('cek_stok', $task->category);
        $this->assertSame($staff->id, $task->assigned_to);
    }

    public function test_csv_import_maps_seller_center_columns(): void
    {
        $seed = $this->seedSales();
        $owner = $this->user(UserRole::Owner, 'owner@junso.id');

        $csv = "Nama Host;Waktu Mulai;Durasi;Penonton;Klik Produk;Pesanan;Items sold;GMV (Rp);SKU\n"
            ."Rina;04/12/2026 19:00;02:00:00;3.200;410;38;45;Rp4.500.000;JUNSOSS:30,JUNSOFW:15\n"
            ."Rina;04/12/2026 19:00;02:00:00;3.200;410;38;45;Rp4.500.000;JUNSOSS:30\n";

        $file = UploadedFile::fake()->createWithContent('live.csv', $csv);

        $this->actingAs($owner)
            ->post('/sales-analytics/import', ['type' => 'live', 'file' => $file])
            ->assertSessionHas('success');

        $this->assertSame(1, LiveSession::query()->count(), 'baris duplikat dilewati');
        $s = LiveSession::query()->with('products')->firstOrFail();
        $this->assertSame(120, $s->durationMinutes());
        $this->assertSame(3200, $s->viewers_total);
        $this->assertSame(45, $s->units_sold);
        $this->assertSame(4500000, $s->gmv);
        $this->assertSame(30, (int) $s->products->firstWhere('id', $seed['ss']->id)->pivot->units_sold);
    }

    public function test_finance_channel_profit_includes_website_and_explains_empty_period(): void
    {
        $web = Channel::query()->create(['code' => ChannelCode::WebJunso->value, 'name' => 'Website junso.id', 'mode' => 'live', 'is_active' => true, 'last_synced_at' => now()]);
        OmnichannelOrder::query()->create([
            'channel_id' => $web->id,
            'external_order_id' => 'JNS-1',
            'order_number' => 'JNS-1',
            'status_unified' => UnifiedOrderStatus::Completed,
            'status_raw' => 'selesai',
            'gross_amount' => 250000,
            'net_payout' => 250000,
            'buyer_name' => 'Pembeli Web',
            'ordered_at' => now()->subDays(60),
        ]);
        $owner = $this->user(UserRole::Owner, 'owner@junso.id');

        // Periode bawaan 30 hari: kosong, tapi tetap terhubung + tanggal terakhir dikirim.
        $this->actingAs($owner)->get('/finance')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('channelProfitability.0.channel_code', 'web_junso')
                ->where('channelProfitability.0.orders_count', 0)
                ->where('channelProfitability.0.connected', true)
                ->whereNot('channelProfitability.0.last_paid_at', null)
                ->whereNot('lastPaidOrderAt', null)
                ->etc());

        $this->actingAs($owner)->get('/finance?period=all')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('channelProfitability.0.orders_count', 1)
                ->where('channelProfitability.0.gross_revenue', 250000)
                ->etc());
    }

    public function test_finance_sku_stats_count_items_linked_by_master_sku_id(): void
    {
        $this->seedSales();

        $summary = app(ErpReportService::class)->buildSummary();
        $ss = collect($summary['skuProfitability'])->firstWhere('sku', 'JUNSOSS');

        $this->assertSame(3, $ss['units_sold'], 'item dengan kode SKU kanal berbeda tetap terhitung');
    }

    public function test_sales_analytics_tracks_offline_event_channel_and_web_realtime_status(): void
    {
        $seed = $this->seedSales();
        $owner = $this->user(UserRole::Owner, 'owner@junso.id');

        app(CrmSettingsService::class)->update([
            'junso_web_base_url' => 'https://junso.id',
            'junso_bridge_secret' => 'prod-bridge-secret',
        ]);
        Channel::query()->create([
            'code' => ChannelCode::WebJunso->value,
            'name' => 'Website junso.id',
            'mode' => 'live',
            'is_active' => true,
            'last_synced_at' => now(),
        ]);

        $offline = Channel::query()->create([
            'code' => ChannelCode::OfflineEvent->value,
            'name' => 'Event / Acara (Offline)',
            'mode' => 'manual',
            'is_active' => true,
        ]);
        $evtOrder = OmnichannelOrder::query()->create([
            'channel_id' => $offline->id,
            'external_order_id' => 'EVT-1',
            'order_number' => 'EVT-1',
            'status_unified' => UnifiedOrderStatus::Completed,
            'status_raw' => 'selesai',
            'gross_amount' => 160000,
            'net_payout' => 160000,
            'buyer_name' => 'Pengunjung Event',
            'ordered_at' => now()->subDay(),
        ]);
        $evtOrder->items()->create([
            'master_sku_id' => $seed['fw']->id,
            'sku' => 'JUNSOFW',
            'product_name' => 'Face Wash',
            'qty' => 2,
            'unit_price' => 80000,
            'line_total' => 160000,
        ]);

        $this->actingAs($owner)
            ->get('/sales-analytics?period=30d')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('realtimeStatus.web_connected', true)
                ->where('realtimeStatus.web_source_url', 'https://junso.id')
                ->where('summary.channel_units.offline_event', 2)
                ->where('summary.total_units', 6)
                ->etc());
    }
}
