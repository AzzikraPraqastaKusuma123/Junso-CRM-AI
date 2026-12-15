<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\Permission;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\InventoryMovement;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\SkuBundleItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryService;
use App\Services\OmnichannelSyncService;
use App\Services\WarehouseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WarehouseStockTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role, array $permissions = []): User
    {
        $user = User::factory()->create(['role' => $role->value, 'is_active' => true]);
        foreach ($permissions as $perm) {
            $user->permissions()->firstOrCreate(['permission' => $perm]);
        }

        return $user;
    }

    private function sku(string $code, int $stock, bool $bundle = false): MasterSku
    {
        return MasterSku::query()->create([
            'sku' => $code,
            'name' => 'Produk '.$code,
            'product_name' => 'Produk '.$code,
            'price' => 100000,
            'cost_price' => 40000,
            'stock_on_hand' => $stock,
            'safety_buffer' => 0,
            'is_bundle' => $bundle,
            'is_sellable' => true,
            'is_active' => true,
        ]);
    }

    private function eventChannel(): Channel
    {
        app(OmnichannelSyncService::class)->ensureDefaultChannels();

        return Channel::query()->where('code', ChannelCode::OfflineEvent->value)->firstOrFail();
    }

    public function test_two_warehouses_exist_and_existing_stock_stays_in_online_shop(): void
    {
        $fw = $this->sku('FW', 937);

        $this->assertSame(['online', 'event'], Warehouse::query()->orderBy('sort_order')->pluck('code')->all());
        $this->assertSame(937, Warehouse::online()->qtyFor($fw));
        $this->assertSame(0, Warehouse::event()->qtyFor($fw));
    }

    public function test_transfer_moves_stock_between_warehouses_and_is_logged(): void
    {
        $admin = $this->user(UserRole::Karyawan, [Permission::StockManage->value]);
        $fw = $this->sku('FW', 100);
        $online = Warehouse::online();
        $event = Warehouse::event();

        $this->actingAs($admin)
            ->post('/warehouse/stock/transfer', [
                'from_warehouse_id' => $online->id,
                'to_warehouse_id' => $event->id,
                'note' => 'Bazar',
                'items' => [['master_sku_id' => $fw->id, 'qty' => 30]],
            ])
            ->assertSessionHas('success');

        $this->assertSame(70, $fw->fresh()->stock_on_hand);
        $this->assertSame(30, $event->qtyFor($fw));
        $this->assertSame(2, InventoryMovement::query()->where('source', 'warehouse_transfer')->count());

        // Pindah balik sebagian.
        $this->actingAs($admin)
            ->post('/warehouse/stock/transfer', [
                'from_warehouse_id' => $event->id,
                'to_warehouse_id' => $online->id,
                'items' => [['master_sku_id' => $fw->id, 'qty' => 10]],
            ])
            ->assertSessionHas('success');

        $this->assertSame(80, $fw->fresh()->stock_on_hand);
        $this->assertSame(20, $event->qtyFor($fw));
    }

    public function test_transfer_rejects_more_than_available(): void
    {
        $admin = $this->user(UserRole::Owner);
        $fw = $this->sku('FW', 5);

        $this->actingAs($admin)
            ->from('/warehouse')
            ->post('/warehouse/stock/transfer', [
                'from_warehouse_id' => Warehouse::online()->id,
                'to_warehouse_id' => Warehouse::event()->id,
                'items' => [['master_sku_id' => $fw->id, 'qty' => 6]],
            ])
            ->assertSessionHasErrors('items.0.qty');

        $this->assertSame(5, $fw->fresh()->stock_on_hand);
        $this->assertSame(0, Warehouse::event()->qtyFor($fw));
    }

    public function test_transfer_needs_stock_permission(): void
    {
        // Karyawan yang izin stock.manage-nya dicabut.
        $staff = $this->user(UserRole::Karyawan, [Permission::OrdersManage->value]);
        $fw = $this->sku('FW', 50);
        $staff->permissions()->where('permission', Permission::StockManage->value)->delete();

        $this->actingAs($staff)
            ->post('/warehouse/stock/transfer', [
                'from_warehouse_id' => Warehouse::online()->id,
                'to_warehouse_id' => Warehouse::event()->id,
                'items' => [['master_sku_id' => $fw->id, 'qty' => 1]],
            ])
            ->assertSessionHas('access_required', 'stock.manage');

        $this->assertSame(50, $fw->fresh()->stock_on_hand);
    }

    public function test_input_sets_exact_counts_and_skips_unchanged_rows(): void
    {
        $owner = $this->user(UserRole::Owner);
        $fw = $this->sku('FW', 940);
        $hc = $this->sku('HC', 226);

        $this->actingAs($owner)
            ->post('/warehouse/stock/input', [
                'warehouse_id' => Warehouse::online()->id,
                'items' => [
                    ['master_sku_id' => $fw->id, 'qty' => 937],
                    ['master_sku_id' => $hc->id, 'qty' => 226],
                ],
            ])
            ->assertSessionHas('success');

        $this->assertSame(937, $fw->fresh()->stock_on_hand);
        $this->assertSame(226, $hc->fresh()->stock_on_hand);
        $this->assertSame(1, InventoryMovement::query()->where('source', 'warehouse_input')->count());

        $this->actingAs($owner)
            ->post('/warehouse/stock/input', [
                'warehouse_id' => Warehouse::event()->id,
                'items' => [['master_sku_id' => $hc->id, 'qty' => 23]],
            ])
            ->assertSessionHas('success');

        $this->assertSame(23, Warehouse::event()->qtyFor($hc));
        $this->assertSame(226, $hc->fresh()->stock_on_hand);
    }

    public function test_only_owner_can_input_stock_even_with_stock_permission(): void
    {
        $staff = $this->user(UserRole::Karyawan, [Permission::StockManage->value]);
        $fw = $this->sku('FW', 940);

        $this->actingAs($staff)
            ->post('/warehouse/stock/input', [
                'warehouse_id' => Warehouse::online()->id,
                'items' => [['master_sku_id' => $fw->id, 'qty' => 1]],
            ])
            ->assertForbidden();

        $this->assertSame(940, $fw->fresh()->stock_on_hand);

        // Karyawan tetap melihat tabel dan boleh pindah stok, tetapi tombol input disembunyikan.
        $this->actingAs($staff)
            ->get('/warehouse')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canManageStock', true)
                ->where('canInputStock', false)
            );
    }

    public function test_owner_input_with_total_cost_sets_hpp_like_accurate(): void
    {
        $owner = $this->user(UserRole::Owner);
        $spot = $this->sku('JUNSOAS', 226);
        $spot->update(['cost_price' => 0]);

        // Angka dari PDF Accurate: 232 pcs, Total Biaya 11.452.429,44.
        $this->actingAs($owner)
            ->post('/warehouse/stock/input', [
                'warehouse_id' => Warehouse::online()->id,
                'items' => [['master_sku_id' => $spot->id, 'qty' => 232, 'total_cost' => 11452429.44]],
            ])
            ->assertSessionHas('success');

        $spot->refresh();
        $this->assertSame(232, $spot->stock_on_hand);
        $this->assertSame(49364, $spot->cost_price);

        // HPP saja yang berubah, kuantitas sama: tetap tersimpan tanpa mutasi stok baru.
        $this->actingAs($owner)
            ->post('/warehouse/stock/input', [
                'warehouse_id' => Warehouse::online()->id,
                'items' => [['master_sku_id' => $spot->id, 'qty' => 232, 'total_cost' => 232 * 50000]],
            ])
            ->assertSessionHas('success');

        $this->assertSame(50000, $spot->fresh()->cost_price);
        $this->assertSame(1, InventoryMovement::query()->where('source', 'warehouse_input')->count());
    }

    public function test_owner_registers_new_packaging_item_and_staff_cannot(): void
    {
        $owner = $this->user(UserRole::Owner);
        $staff = $this->user(UserRole::Karyawan, [Permission::StockManage->value]);

        $this->actingAs($staff)
            ->post('/warehouse/stock/items', ['name' => 'junso facewash bottle'])
            ->assertForbidden();

        $this->actingAs($owner)
            ->post('/warehouse/stock/items', ['name' => 'junso facewash bottle', 'accurate_code' => '100040', 'unit' => 'PCS'])
            ->assertSessionHas('success');

        $bottle = MasterSku::query()->where('sku', '100040')->sole();
        $this->assertSame('junso facewash bottle', $bottle->name);
        $this->assertFalse($bottle->is_sellable);
        $this->assertFalse($bottle->is_bundle);
        $this->assertSame(0, $bottle->stock_on_hand);

        $this->actingAs($owner)
            ->from('/warehouse')
            ->post('/warehouse/stock/items', ['name' => 'Duplikat', 'accurate_code' => '100040'])
            ->assertSessionHasErrors('accurate_code');
    }

    public function test_hpp_and_total_cost_hidden_from_staff(): void
    {
        $staff = $this->user(UserRole::Karyawan, [Permission::StockManage->value]);
        $fw = $this->sku('FW', 12);

        $this->actingAs($staff)
            ->get('/warehouse')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('warehouseStock.total_value', null)
                ->where('warehouseStock.warehouses.0.total_value', null)
                ->where('warehouseStock.rows.0.cost_price', null)
            );
    }

    public function test_stock_page_shows_event_stock(): void
    {
        $owner = $this->user(UserRole::Owner);
        $fw = $this->sku('FW', 12);
        Warehouse::event()->stocks()->create(['master_sku_id' => $fw->id, 'qty' => 7]);

        $this->actingAs($owner)
            ->get('/inventory')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('skus.0.event_stock', 7)
                ->where('skus.0.effective_stock', 12)
            );
    }

    public function test_event_sale_uses_event_stock_and_cancel_returns_it(): void
    {
        $owner = $this->user(UserRole::Owner);
        $this->eventChannel();
        $fw = $this->sku('FW', 100);
        app(WarehouseService::class)->setCounts(Warehouse::event(), [['master_sku_id' => $fw->id, 'qty' => 10]], $owner);

        $this->actingAs($owner)
            ->post('/orders/event', [
                'event_name' => 'Bazar',
                'sale_date' => now('Asia/Jakarta')->toDateString(),
                'payment_method' => 'Tunai',
                'items' => [['master_sku_id' => $fw->id, 'qty' => 4, 'unit_price' => 100000]],
            ])
            ->assertSessionHas('success');

        $this->assertSame(6, Warehouse::event()->qtyFor($fw));
        $this->assertSame(100, $fw->fresh()->stock_on_hand);

        $order = OmnichannelOrder::query()->sole();
        $order->update(['status_unified' => UnifiedOrderStatus::Cancelled->value]);
        app(InventoryService::class)->restoreForCancelledOrder($order->fresh());

        $this->assertSame(10, Warehouse::event()->qtyFor($fw));
        $this->assertSame(100, $fw->fresh()->stock_on_hand);
    }

    public function test_event_sale_is_blocked_when_event_stock_is_short(): void
    {
        $owner = $this->user(UserRole::Owner);
        $this->eventChannel();
        $fw = $this->sku('FW', 100);

        $this->actingAs($owner)
            ->from('/orders')
            ->post('/orders/event', [
                'event_name' => 'Bazar',
                'sale_date' => now('Asia/Jakarta')->toDateString(),
                'payment_method' => 'Tunai',
                'items' => [['master_sku_id' => $fw->id, 'qty' => 1, 'unit_price' => 100000]],
            ])
            ->assertSessionHasErrors('items');

        $this->assertSame(0, OmnichannelOrder::query()->count());
        $this->assertSame(100, $fw->fresh()->stock_on_hand);
    }

    public function test_event_bundle_sale_deducts_components_from_event_stock(): void
    {
        $owner = $this->user(UserRole::Owner);
        $this->eventChannel();
        $fw = $this->sku('FW', 50);
        $hc = $this->sku('HC', 50);
        $pack = $this->sku('PACK', 0, bundle: true);
        SkuBundleItem::query()->create(['bundle_sku_id' => $pack->id, 'component_sku_id' => $fw->id, 'qty' => 1]);
        SkuBundleItem::query()->create(['bundle_sku_id' => $pack->id, 'component_sku_id' => $hc->id, 'qty' => 1]);
        app(WarehouseService::class)->setCounts(Warehouse::event(), [
            ['master_sku_id' => $fw->id, 'qty' => 5],
            ['master_sku_id' => $hc->id, 'qty' => 3],
        ], $owner);

        $this->assertSame(3, Warehouse::event()->availableFor($pack->fresh()));

        $this->actingAs($owner)
            ->post('/orders/event', [
                'event_name' => 'Bazar',
                'sale_date' => now('Asia/Jakarta')->toDateString(),
                'payment_method' => 'Tunai',
                'items' => [['master_sku_id' => $pack->id, 'qty' => 2, 'unit_price' => 180000]],
            ])
            ->assertSessionHas('success');

        $this->assertSame(3, Warehouse::event()->qtyFor($fw));
        $this->assertSame(1, Warehouse::event()->qtyFor($hc));
        $this->assertSame(50, $fw->fresh()->stock_on_hand);
    }

    public function test_marketplace_orders_still_use_online_shop_stock(): void
    {
        app(OmnichannelSyncService::class)->ensureDefaultChannels();
        $tiktok = Channel::query()->where('code', ChannelCode::TikTok->value)->firstOrFail();
        $fw = $this->sku('FW', 40);
        Warehouse::event()->stocks()->create(['master_sku_id' => $fw->id, 'qty' => 9]);

        $order = OmnichannelOrder::query()->create([
            'channel_id' => $tiktok->id,
            'external_order_id' => 'TT-9',
            'order_number' => 'TT-9',
            'status_unified' => UnifiedOrderStatus::Completed->value,
            'status_raw' => 'COMPLETED',
            'subtotal' => 200000,
            'gross_amount' => 200000,
            'net_payout' => 200000,
            'buyer_name' => 'Pembeli',
            'ordered_at' => now(),
        ]);
        $order->items()->create([
            'master_sku_id' => $fw->id, 'sku' => 'FW', 'product_name' => 'FW', 'qty' => 2,
            'unit_price' => 100000, 'line_total' => 200000,
        ]);

        app(InventoryService::class)->deductForOrder($order->fresh(['items', 'channel']));

        $this->assertSame(38, $fw->fresh()->stock_on_hand);
        $this->assertSame(9, Warehouse::event()->qtyFor($fw));
        $this->assertSame(Warehouse::online()->id, InventoryMovement::query()->where('source', 'order_tiktok')->value('warehouse_id'));
    }

    public function test_legacy_event_order_restores_to_online_shop(): void
    {
        $event = $this->eventChannel();
        $fw = $this->sku('FW', 20);
        $order = OmnichannelOrder::query()->create([
            'channel_id' => $event->id,
            'external_order_id' => 'EVT-OLD',
            'order_number' => 'EVT-OLD',
            'status_unified' => UnifiedOrderStatus::Cancelled->value,
            'status_raw' => 'cancelled',
            'subtotal' => 100000,
            'gross_amount' => 100000,
            'net_payout' => 100000,
            'buyer_name' => 'Pembeli',
            'ordered_at' => now(),
        ]);
        $order->items()->create([
            'master_sku_id' => $fw->id, 'sku' => 'FW', 'product_name' => 'FW', 'qty' => 1,
            'unit_price' => 100000, 'line_total' => 100000,
        ]);
        // Potongan lama sebelum ada gudang: warehouse_id kosong, stok online sudah turun.
        InventoryMovement::query()->create([
            'master_sku_id' => $fw->id, 'warehouse_id' => null, 'delta' => -1, 'stock_after' => 20,
            'source' => 'order_offline_event', 'reference_id' => 'EVT-OLD:sku:FW', 'created_at' => now(),
        ]);

        app(InventoryService::class)->restoreForCancelledOrder($order->fresh(['items', 'channel']));

        $this->assertSame(21, $fw->fresh()->stock_on_hand);
        $this->assertSame(0, Warehouse::event()->qtyFor($fw));
    }

    public function test_warehouse_page_shows_stock_per_warehouse(): void
    {
        $owner = $this->user(UserRole::Owner);
        $fw = $this->sku('FW', 12);
        Warehouse::event()->stocks()->create(['master_sku_id' => $fw->id, 'qty' => 3]);

        $this->actingAs($owner)
            ->get('/warehouse')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('warehouseStock.warehouses.0.name', 'Toko Online')
                ->where('warehouseStock.warehouses.0.total_qty', 12)
                ->where('warehouseStock.warehouses.1.name', 'Acara Event')
                ->where('warehouseStock.warehouses.1.total_qty', 3)
                ->where('warehouseStock.rows.0.qty.event', 3)
                ->where('warehouseStock.total_qty', 15)
                ->where('warehouseStock.total_value', 15 * 40000)
                ->where('canManageStock', true)
                ->where('canInputStock', true)
            );
    }
}
