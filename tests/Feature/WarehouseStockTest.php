<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\Permission;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\CrmSetting;
use App\Services\CrmSettingsService;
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
use Illuminate\Http\UploadedFile;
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

    private function warehouse(string $code): Warehouse
    {
        return Warehouse::query()->where('code', $code)->firstOrFail();
    }

    private function seedWhStock(Warehouse $wh, MasterSku $sku, int $qty): void
    {
        $wh->stocks()->updateOrCreate(['master_sku_id' => $sku->id], ['qty' => $qty]);
    }

    public function test_seven_internal_warehouses_exist_and_stay_isolated_from_ecommerce(): void
    {
        $fw = $this->sku('FW', 940);

        $this->assertSame(
            ['junso_lt2', 'junso_lt3', 'junso_lt4', 'junso_lt5', 'pusat', 'online', 'event'],
            Warehouse::query()->orderBy('sort_order')->pluck('code')->all()
        );
        $this->assertSame(0, Warehouse::query()->where('is_primary', true)->count());

        // Stok e-commerce (stock_on_hand = 940) tidak otomatis masuk ke gudang fisik.
        foreach (Warehouse::all() as $wh) {
            $this->assertSame(0, $wh->qtyFor($fw));
        }
    }

    public function test_transfer_moves_stock_between_warehouses_without_touching_ecommerce(): void
    {
        app(CrmSettingsService::class)->update(['auto_sync_stock' => true]);
        $staff = $this->user(UserRole::Karyawan, [Permission::StockManage->value]);
        $fw = $this->sku('FW', 940);
        $lt2 = $this->warehouse(Warehouse::LT2);
        $onlineShop = Warehouse::online();
        $event = Warehouse::event();

        $this->seedWhStock($lt2, $fw, 200);

        $this->actingAs($staff)
            ->post('/warehouse/stock/transfer', [
                'from_warehouse_id' => $lt2->id,
                'to_warehouse_id' => $onlineShop->id,
                'note' => 'Siapkan packing online',
                'items' => [['master_sku_id' => $fw->id, 'qty' => 80]],
            ])
            ->assertSessionHas('success');

        $this->assertSame(120, $lt2->qtyFor($fw));
        $this->assertSame(80, $onlineShop->qtyFor($fw));
        $this->assertSame(940, $fw->fresh()->stock_on_hand);
        $this->assertSame(2, InventoryMovement::query()->where('source', 'warehouse_transfer')->count());

        // Pindah dari Gudang Online Shop ke Gudang Acara.
        $this->actingAs($staff)
            ->post('/warehouse/stock/transfer', [
                'from_warehouse_id' => $onlineShop->id,
                'to_warehouse_id' => $event->id,
                'note' => 'Stok bazar',
                'items' => [['master_sku_id' => $fw->id, 'qty' => 25]],
            ])
            ->assertSessionHas('success');

        $this->assertSame(55, $onlineShop->qtyFor($fw));
        $this->assertSame(25, $event->qtyFor($fw));
        $this->assertSame(940, $fw->fresh()->stock_on_hand);
    }

    public function test_transfer_rejects_more_than_available(): void
    {
        $owner = $this->user(UserRole::Owner);
        $fw = $this->sku('FW', 100);
        $lt2 = $this->warehouse(Warehouse::LT2);
        $this->seedWhStock($lt2, $fw, 5);

        $this->actingAs($owner)
            ->from('/warehouse')
            ->post('/warehouse/stock/transfer', [
                'from_warehouse_id' => $lt2->id,
                'to_warehouse_id' => Warehouse::event()->id,
                'items' => [['master_sku_id' => $fw->id, 'qty' => 6]],
            ])
            ->assertSessionHasErrors('items.0.qty');

        $this->assertSame(5, $lt2->qtyFor($fw));
        $this->assertSame(0, Warehouse::event()->qtyFor($fw));
        $this->assertSame(100, $fw->fresh()->stock_on_hand);
    }

    public function test_transfer_and_input_need_stock_permission(): void
    {
        $staff = $this->user(UserRole::Karyawan, [Permission::OrdersManage->value]);
        $staff->permissions()->where('permission', Permission::StockManage->value)->delete();
        $fw = $this->sku('FW', 50);
        $lt2 = $this->warehouse(Warehouse::LT2);
        $this->seedWhStock($lt2, $fw, 50);

        $this->actingAs($staff)
            ->post('/warehouse/stock/transfer', [
                'from_warehouse_id' => $lt2->id,
                'to_warehouse_id' => Warehouse::event()->id,
                'items' => [['master_sku_id' => $fw->id, 'qty' => 1]],
            ])
            ->assertSessionHas('access_required', 'stock.manage');

        $this->actingAs($staff)
            ->post('/warehouse/stock/input', [
                'warehouse_id' => $lt2->id,
                'items' => [['master_sku_id' => $fw->id, 'qty' => 99]],
            ])
            ->assertSessionHas('access_required', 'stock.manage');

        $this->actingAs($staff)
            ->post('/warehouse/stock/items', ['name' => 'Botol Test'])
            ->assertSessionHas('access_required', 'stock.manage');

        $this->assertSame(50, $lt2->qtyFor($fw));
    }

    public function test_input_sets_exact_counts_without_touching_ecommerce(): void
    {
        app(CrmSettingsService::class)->update(['auto_sync_stock' => true]);
        $owner = $this->user(UserRole::Owner);
        $fw = $this->sku('FW', 940);
        $hc = $this->sku('HC', 226);
        $lt2 = $this->warehouse(Warehouse::LT2);
        $this->seedWhStock($lt2, $fw, 900);
        $this->seedWhStock($lt2, $hc, 196);

        $this->actingAs($owner)
            ->post('/warehouse/stock/input', [
                'warehouse_id' => $lt2->id,
                'items' => [
                    ['master_sku_id' => $fw->id, 'qty' => 897],
                    ['master_sku_id' => $hc->id, 'qty' => 196],
                ],
            ])
            ->assertSessionHas('success');

        $this->assertSame(897, $lt2->qtyFor($fw));
        $this->assertSame(196, $lt2->qtyFor($hc));
        // Stok e-commerce Website/TikTok/Shopee tidak berubah sama sekali.
        $this->assertSame(940, $fw->fresh()->stock_on_hand);
        $this->assertSame(226, $hc->fresh()->stock_on_hand);
        $this->assertSame(1, InventoryMovement::query()->where('source', 'warehouse_input')->count());
    }

    public function test_staff_with_stock_permission_can_input_items_and_stock_without_hpp(): void
    {
        $zikra = $this->user(UserRole::Karyawan, [Permission::StockManage->value]);
        $fw = $this->sku('FW', 940);
        $fw->update(['cost_price' => 42735]);
        $lt2 = $this->warehouse(Warehouse::LT2);
        $lt4 = $this->warehouse(Warehouse::LT4);

        // Zikra boleh input stok fisik, tetapi payload total_cost diabaikan oleh backend.
        $this->actingAs($zikra)
            ->post('/warehouse/stock/input', [
                'warehouse_id' => $lt2->id,
                'items' => [['master_sku_id' => $fw->id, 'qty' => 897, 'total_cost' => 1000000]],
            ])
            ->assertSessionHas('success');

        $this->assertSame(897, $lt2->qtyFor($fw));
        $this->assertSame(42735, $fw->fresh()->cost_price);
        $this->assertSame(940, $fw->fresh()->stock_on_hand);

        // Zikra boleh input barang baru sekaligus stok awal di Lt.4; HPP tetap 0.
        $this->actingAs($zikra)
            ->post('/warehouse/stock/items', [
                'name' => 'junso facewash bottle',
                'accurate_code' => 'BOT-FW',
                'category_name' => 'Kemasan',
                'unit' => 'PCS',
                'is_sellable' => false,
                'warehouse_id' => $lt4->id,
                'initial_qty' => 2999,
                'total_cost' => 15834720,
            ])
            ->assertSessionHas('success');

        $bottle = MasterSku::query()->where('sku', 'BOT-FW')->sole();
        $this->assertSame('Kemasan', $bottle->category_name);
        $this->assertFalse($bottle->is_sellable);
        $this->assertSame(0, $bottle->stock_on_hand);
        $this->assertSame(0, $bottle->cost_price);
        $this->assertSame(2999, $lt4->qtyFor($bottle));

        // Di halaman /warehouse, Zikra melihat tombol input, tapi nilai rupiah & HPP tetap null.
        $this->actingAs($zikra)
            ->get('/warehouse')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canManageStock', true)
                ->where('canInputStock', true)
                ->where('warehouseStock.total_value', null)
                ->where('warehouseStock.warehouses.0.total_value', null)
                ->where('warehouseStock.rows.0.cost_price', null)
            );
    }

    public function test_owner_input_with_total_cost_sets_hpp_like_accurate(): void
    {
        $owner = $this->user(UserRole::Owner);
        $spot = $this->sku('JUNSOAS', 226);
        $spot->update(['cost_price' => 0]);
        $lt2 = $this->warehouse(Warehouse::LT2);

        $this->actingAs($owner)
            ->post('/warehouse/stock/input', [
                'warehouse_id' => $lt2->id,
                'items' => [['master_sku_id' => $spot->id, 'qty' => 232, 'total_cost' => 11452429.44]],
            ])
            ->assertSessionHas('success');

        $spot->refresh();
        $this->assertSame(232, $lt2->qtyFor($spot));
        $this->assertSame(226, $spot->stock_on_hand);
        $this->assertSame(49364, $spot->cost_price);

        // HPP saja yang berubah, kuantitas sama: tetap tersimpan tanpa mutasi stok baru.
        $this->actingAs($owner)
            ->post('/warehouse/stock/input', [
                'warehouse_id' => $lt2->id,
                'items' => [['master_sku_id' => $spot->id, 'qty' => 232, 'total_cost' => 232 * 50000]],
            ])
            ->assertSessionHas('success');

        $this->assertSame(50000, $spot->fresh()->cost_price);
        $this->assertSame(1, InventoryMovement::query()->where('source', 'warehouse_input')->count());
    }

    public function test_owner_registers_new_item_with_initial_stock_and_rejects_duplicate_code(): void
    {
        $owner = $this->user(UserRole::Owner);
        $lt5 = $this->warehouse(Warehouse::LT5);

        $this->actingAs($owner)
            ->post('/warehouse/stock/items', [
                'name' => 'junso hair cream bottle',
                'accurate_code' => '100040',
                'category_name' => 'Kemasan',
                'unit' => 'PCS',
                'warehouse_id' => $lt5->id,
                'initial_qty' => 2999,
                'total_cost' => 15834720,
            ])
            ->assertSessionHas('success');

        $bottle = MasterSku::query()->where('sku', '100040')->sole();
        $this->assertSame('junso hair cream bottle', $bottle->name);
        $this->assertFalse($bottle->is_sellable);
        $this->assertFalse($bottle->is_bundle);
        $this->assertSame(0, $bottle->stock_on_hand);
        $this->assertSame(5280, $bottle->cost_price);
        $this->assertSame(2999, $lt5->qtyFor($bottle));

        $this->actingAs($owner)
            ->from('/warehouse')
            ->post('/warehouse/stock/items', ['name' => 'Duplikat', 'accurate_code' => '100040'])
            ->assertSessionHasErrors('accurate_code');
    }

    public function test_accurate_sku_modal_stores_six_warehouse_stocks_without_touching_ecommerce(): void
    {
        $zikra = $this->user(UserRole::Karyawan, [Permission::ProductsEdit->value, Permission::StockManage->value]);
        $lt2 = $this->warehouse(Warehouse::LT2);
        $lt4 = $this->warehouse(Warehouse::LT4);
        $onlineShop = Warehouse::online();
        $acara = Warehouse::event();

        $this->actingAs($zikra)
            ->post('/inventory/skus', [
                'sku' => 'BOT-TEST',
                'accurate_code' => 'BOT-TEST',
                'name' => 'Botol Sample 6 Gudang',
                'category_name' => 'Kemasan',
                'item_type' => 'INV',
                'unit' => 'PCS',
                'price' => 0,
                'stock_on_hand' => 0,
                'safety_buffer' => 0,
                'is_bundle' => false,
                'is_sellable' => false,
                'is_active' => true,
                'warehouse_stocks' => [
                    $lt2->id => 120,
                    $lt4->id => 500,
                    $onlineShop->id => 30,
                    $acara->id => 10,
                ],
            ])
            ->assertSessionHas('success');

        $sku = MasterSku::query()->where('sku', 'BOT-TEST')->sole();
        $this->assertSame(0, $sku->stock_on_hand);
        $this->assertSame(120, $lt2->qtyFor($sku));
        $this->assertSame(500, $lt4->qtyFor($sku));
        $this->assertSame(30, $onlineShop->qtyFor($sku));
        $this->assertSame(10, $acara->qtyFor($sku));
    }

    public function test_import_accurate_kuantitas_per_gudang_csv_fills_warehouses_and_preserves_ecommerce(): void
    {
        $owner = $this->user(UserRole::Owner);
        $fw = $this->sku('JUNSOFW', 940);
        $fw->update(['cost_price' => 0, 'name' => 'JUNSO FACEWASH']);

        $csv = implode("\n", [
            'Pt Prima Indah Esthera',
            'Kuantitas Barang per Gudang',
            'Nama Barang,Junso Lt.2,,Junso Lt.3,,Junso Lt.4,,Junso Lt.5,,Total Nama Gudang,',
            ',Kuantitas,Total Biaya,Kuantitas,Total Biaya,Kuantitas,Total Biaya,Kuantitas,Total Biaya,Kuantitas,Total Biaya',
            '"JUNSO FACEWASH","897","38.333.295","40","1.709.400","0","0","0","0","937","40.042.695"',
            '"junso facewash bottle","0","0","0","0","2.999,","15.834.720","0","0","2.999,","15.834.720"',
            '"Total Nama Gudang","897","38.333.295","40","1.709.400","2.999","15.834.720","0","0","3.936","55.877.415"',
        ]);

        $file = UploadedFile::fake()->createWithContent('kuantitas-gudang.csv', $csv);

        $this->actingAs($owner)
            ->post('/warehouse/stock/import-accurate', ['file' => $file])
            ->assertSessionHas('success');

        $lt2 = $this->warehouse(Warehouse::LT2);
        $lt3 = $this->warehouse(Warehouse::LT3);
        $lt4 = $this->warehouse(Warehouse::LT4);
        $bottle = MasterSku::query()->where('name', 'junso facewash bottle')->sole();

        $this->assertSame(897, $lt2->qtyFor($fw));
        $this->assertSame(40, $lt3->qtyFor($fw));
        $this->assertSame(42735, $fw->fresh()->cost_price);
        // Stok e-commerce JUNSOFW tetap 940, tidak berubah oleh impor gudang.
        $this->assertSame(940, $fw->fresh()->stock_on_hand);

        $this->assertSame(2999, $lt4->qtyFor($bottle));
        $this->assertSame(5280, $bottle->cost_price);
        $this->assertFalse($bottle->is_sellable);
        $this->assertSame(0, $bottle->stock_on_hand);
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

    public function test_marketplace_orders_only_touch_ecommerce_stock_not_physical_warehouses(): void
    {
        app(OmnichannelSyncService::class)->ensureDefaultChannels();
        $tiktok = Channel::query()->where('code', ChannelCode::TikTok->value)->firstOrFail();
        $fw = $this->sku('FW', 40);
        $this->seedWhStock(Warehouse::online(), $fw, 15);
        $this->seedWhStock(Warehouse::event(), $fw, 9);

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
        // Gudang fisik Online Shop dan Gudang Acara tidak tersentuh oleh pesanan TikTok.
        $this->assertSame(15, Warehouse::online()->qtyFor($fw));
        $this->assertSame(9, Warehouse::event()->qtyFor($fw));
        $this->assertNull(InventoryMovement::query()->where('source', 'order_tiktok')->value('warehouse_id'));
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
        InventoryMovement::query()->create([
            'master_sku_id' => $fw->id, 'warehouse_id' => null, 'delta' => -1, 'stock_after' => 20,
            'source' => 'order_offline_event', 'reference_id' => 'EVT-OLD:sku:FW', 'created_at' => now(),
        ]);

        app(InventoryService::class)->restoreForCancelledOrder($order->fresh(['items', 'channel']));

        $this->assertSame(21, $fw->fresh()->stock_on_hand);
        $this->assertSame(0, Warehouse::event()->qtyFor($fw));
    }

    public function test_warehouse_page_shows_stock_across_all_seven_warehouses(): void
    {
        $owner = $this->user(UserRole::Owner);
        $fw = $this->sku('FW', 940);
        $this->seedWhStock($this->warehouse(Warehouse::LT2), $fw, 12);
        $this->seedWhStock($this->warehouse(Warehouse::PUSAT), $fw, 8);
        $this->seedWhStock(Warehouse::online(), $fw, 5);
        $this->seedWhStock(Warehouse::event(), $fw, 3);

        $this->actingAs($owner)
            ->get('/warehouse')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('warehouseStock.warehouses.0.name', 'Junso Lt.2')
                ->where('warehouseStock.warehouses.0.total_qty', 12)
                ->where('warehouseStock.warehouses.4.name', 'Gudang Pusat / Kemasan')
                ->where('warehouseStock.warehouses.4.total_qty', 8)
                ->where('warehouseStock.warehouses.5.name', 'Gudang Online Shop')
                ->where('warehouseStock.warehouses.5.total_qty', 5)
                ->where('warehouseStock.warehouses.6.name', 'Gudang Acara')
                ->where('warehouseStock.warehouses.6.total_qty', 3)
                ->where('warehouseStock.rows.0.qty.event', 3)
                ->where('warehouseStock.total_qty', 28)
                ->where('warehouseStock.total_value', 28 * 40000)
                ->where('canManageStock', true)
                ->where('canInputStock', true)
            );
    }

    public function test_opening_stock_and_nilai_persediaan_valuation_report(): void
    {
        $owner = $this->user(UserRole::Owner);
        $zikra = $this->user(UserRole::Karyawan, [Permission::StockManage->value]);
        $fw = $this->sku('JUNSOFW', 940);
        $fw->update(['cost_price' => 0]);
        $pusat = $this->warehouse(Warehouse::PUSAT);
        $lt2 = $this->warehouse(Warehouse::LT2);

        $today = now('Asia/Jakarta')->toDateString();

        // Owner mengisi Persediaan Gudang Awal (Saldo Awal = 100 pcs @ Rp 42.735).
        $this->actingAs($owner)
            ->post('/warehouse/stock/opening', [
                'warehouse_id' => $pusat->id,
                'opening_date' => $today,
                'note' => 'Saldo awal Accurate',
                'items' => [
                    ['master_sku_id' => $fw->id, 'qty' => 100, 'total_cost' => 4273500],
                ],
            ])
            ->assertSessionHas('success');

        // Masuk tambahan 20 pcs via input biasa dan pindah keluar 15 pcs ke Lt.2.
        $this->actingAs($zikra)->post('/warehouse/stock/input', [
            'warehouse_id' => $pusat->id,
            'items' => [['master_sku_id' => $fw->id, 'qty' => 120]],
        ])->assertSessionHas('success');

        $this->actingAs($zikra)->post('/warehouse/stock/transfer', [
            'from_warehouse_id' => $pusat->id,
            'to_warehouse_id' => $lt2->id,
            'items' => [['master_sku_id' => $fw->id, 'qty' => 15]],
        ])->assertSessionHas('success');

        // Stok e-commerce tetap 940!
        $this->assertSame(940, $fw->fresh()->stock_on_hand);
        $this->assertSame(42735, $fw->fresh()->cost_price);
        $this->assertSame(105, $pusat->qtyFor($fw));
        $this->assertSame(15, $lt2->qtyFor($fw));

        // Cek laporan Nilai Persediaan khusus Gudang Pusat pada Owner.
        $this->actingAs($owner)
            ->get("/inventory?val_wh={$pusat->id}&val_from={$today}&val_to={$today}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('valuationReport.rows.0.opening_qty', 100)
                ->where('valuationReport.rows.0.in_qty', 20)
                ->where('valuationReport.rows.0.out_qty', 15)
                ->where('valuationReport.rows.0.closing_qty', 105)
                ->where('valuationReport.rows.0.closing_value', 105 * 42735)
            );

        // Zikra melihat kuantitas yang sama, namun nilai rupiah harus null.
        $this->actingAs($zikra)
            ->get("/inventory?val_wh={$pusat->id}&val_from={$today}&val_to={$today}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('valuationReport.rows.0.closing_qty', 105)
                ->where('valuationReport.rows.0.closing_value', null)
                ->where('valuationReport.totals.closing_value', null)
            );
    }

    public function test_import_accurate_nilai_persediaan_fills_pusat_warehouse_without_touching_ecommerce(): void
    {
        $owner = $this->user(UserRole::Owner);
        $pusat = $this->warehouse(Warehouse::PUSAT);

        $csv = implode("\n", [
            'Pt Prima Indah Esthera',
            'Nilai Persediaan',
            'Dari 01 Jan 2026 s/d 16 Des 2026',
            'Nama Barang,Kode Barang,Saldo Awal,,Masuk,,Keluar,,Saldo Akhir,',
            ',,Kuantitas,Nilai,Kuantitas,Nilai,Kuantitas,Nilai,Kuantitas,Nilai',
            '"Paperbag Junso - Kecil","100031","0","0","1.000","5.500.000","1","5.500","999","5.494.500"',
            '"Stiker Junso - Bening","100030","0","0","1.035","17.077.500","0","0","1.035","17.077.500"',
            '"Total Nama Barang","","0","0","2.035","22.577.500","1","5.500","2.034","22.572.000"',
        ]);

        $file = UploadedFile::fake()->createWithContent('nilai-persediaan.csv', $csv);

        $this->actingAs($owner)
            ->post('/warehouse/stock/import-accurate', [
                'file' => $file,
                'warehouse_id' => $pusat->id,
            ])
            ->assertSessionHas('success');

        $pb = MasterSku::query()->where('sku', '100031')->sole();
        $st = MasterSku::query()->where('sku', '100030')->sole();

        $this->assertSame(999, $pusat->qtyFor($pb));
        $this->assertSame(5500, $pb->cost_price);
        $this->assertSame(0, $pb->stock_on_hand);

        $this->assertSame(1035, $pusat->qtyFor($st));
        $this->assertSame(16500, $st->cost_price);
        $this->assertSame(0, $st->stock_on_hand);
    }
}
