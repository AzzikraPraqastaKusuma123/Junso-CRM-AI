<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\Permission;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\InventoryMovement;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\SkuBundleItem;
use App\Models\StockCheckout;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\MarketplaceOrderImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class StockCheckoutTest extends TestCase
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
            'price' => 90000,
            'stock_on_hand' => $stock,
            'safety_buffer' => 0,
            'is_bundle' => $bundle,
            'is_sellable' => true,
            'is_active' => true,
        ]);
    }

    private function checkout(User $user, Warehouse $warehouse, array $items, string $buyer = 'Ibu Rina')
    {
        return $this->actingAs($user)
            ->from('/warehouse')
            ->post('/warehouse/checkouts', [
                'warehouse_id' => $warehouse->id,
                'buyer_name' => $buyer,
                'buyer_phone' => '0812',
                'items' => $items,
            ]);
    }

    public function test_checkout_holds_stock_from_chosen_warehouse_and_records_buyer(): void
    {
        $staff = $this->user(UserRole::Karyawan, [Permission::WarehouseManage->value]);
        $fw = $this->sku('FW', 100);

        $this->checkout($staff, Warehouse::online(), [
            ['master_sku_id' => $fw->id, 'qty' => 3, 'unit_price' => 85000],
        ])->assertSessionHas('success');

        $checkout = StockCheckout::query()->with('items')->sole();
        $this->assertSame('Ibu Rina', $checkout->buyer_name);
        $this->assertSame(Warehouse::online()->id, $checkout->warehouse_id);
        $this->assertSame(StockCheckout::WAITING, $checkout->status);
        $this->assertSame(3, $checkout->total_qty);
        $this->assertSame(255000, $checkout->total_amount);
        $this->assertStringStartsWith('CKO-', $checkout->checkout_number);
        $this->assertSame(97, $fw->fresh()->stock_on_hand);
    }

    public function test_checkout_from_event_warehouse_uses_event_stock(): void
    {
        $owner = $this->user(UserRole::Owner);
        $fw = $this->sku('FW', 100);
        Warehouse::event()->stocks()->create(['master_sku_id' => $fw->id, 'qty' => 10]);

        $this->checkout($owner, Warehouse::event(), [['master_sku_id' => $fw->id, 'qty' => 4]])
            ->assertSessionHas('success');

        $this->assertSame(6, Warehouse::event()->qtyFor($fw));
        $this->assertSame(100, $fw->fresh()->stock_on_hand);
        // Harga kosong memakai harga jual barang.
        $this->assertSame(360000, StockCheckout::query()->sole()->total_amount);
    }

    public function test_checkout_rejected_when_warehouse_stock_short(): void
    {
        $owner = $this->user(UserRole::Owner);
        $fw = $this->sku('FW', 100);

        $this->checkout($owner, Warehouse::event(), [['master_sku_id' => $fw->id, 'qty' => 1]])
            ->assertSessionHasErrors('items');

        $this->assertSame(0, StockCheckout::query()->count());
        $this->assertSame(0, InventoryMovement::query()->count());
    }

    public function test_bundle_checkout_holds_component_stock(): void
    {
        $owner = $this->user(UserRole::Owner);
        $fw = $this->sku('FW', 20);
        $hc = $this->sku('HC', 20);
        $pack = $this->sku('PACK', 0, bundle: true);
        SkuBundleItem::query()->create(['bundle_sku_id' => $pack->id, 'component_sku_id' => $fw->id, 'qty' => 1]);
        SkuBundleItem::query()->create(['bundle_sku_id' => $pack->id, 'component_sku_id' => $hc->id, 'qty' => 2]);

        $this->checkout($owner, Warehouse::online(), [['master_sku_id' => $pack->id, 'qty' => 3]])
            ->assertSessionHas('success');

        $this->assertSame(17, $fw->fresh()->stock_on_hand);
        $this->assertSame(14, $hc->fresh()->stock_on_hand);
    }

    public function test_warehouse_staff_marks_done_and_name_is_recorded(): void
    {
        $owner = $this->user(UserRole::Owner);
        $gudang = $this->user(UserRole::Karyawan, [Permission::WarehouseManage->value]);
        $fw = $this->sku('FW', 50);
        $this->checkout($owner, Warehouse::online(), [['master_sku_id' => $fw->id, 'qty' => 2]]);
        $checkout = StockCheckout::query()->sole();

        $this->actingAs($gudang)
            ->post("/warehouse/checkouts/{$checkout->id}/complete")
            ->assertSessionHas('success');

        $checkout->refresh();
        $this->assertSame(StockCheckout::DONE, $checkout->status);
        $this->assertSame($gudang->id, $checkout->completed_by);
        $this->assertNotNull($checkout->completed_at);
        // Selesai tidak memotong stok lagi.
        $this->assertSame(48, $fw->fresh()->stock_on_hand);

        // Yang sudah selesai tidak bisa dibatalkan.
        $this->actingAs($gudang)
            ->from('/warehouse')
            ->post("/warehouse/checkouts/{$checkout->id}/cancel")
            ->assertSessionHasErrors('checkout');
        $this->assertSame(48, $fw->fresh()->stock_on_hand);
    }

    public function test_cancel_returns_stock_to_its_warehouse(): void
    {
        $owner = $this->user(UserRole::Owner);
        $fw = $this->sku('FW', 50);
        Warehouse::event()->stocks()->create(['master_sku_id' => $fw->id, 'qty' => 8]);
        $this->checkout($owner, Warehouse::event(), [['master_sku_id' => $fw->id, 'qty' => 5]]);
        $checkout = StockCheckout::query()->sole();
        $this->assertSame(3, Warehouse::event()->qtyFor($fw));

        $this->actingAs($owner)
            ->post("/warehouse/checkouts/{$checkout->id}/cancel")
            ->assertSessionHas('success');

        $this->assertSame(StockCheckout::CANCELLED, $checkout->fresh()->status);
        $this->assertSame(8, Warehouse::event()->qtyFor($fw));
        $this->assertSame(50, $fw->fresh()->stock_on_hand);

        // Batal dua kali tidak menambah stok lagi.
        $this->actingAs($owner)->from('/warehouse')->post("/warehouse/checkouts/{$checkout->id}/cancel");
        $this->assertSame(8, Warehouse::event()->qtyFor($fw));
    }

    public function test_staff_without_warehouse_permission_cannot_checkout_or_complete(): void
    {
        $owner = $this->user(UserRole::Owner);
        $staff = $this->user(UserRole::Karyawan, [Permission::OrdersManage->value]);
        $staff->permissions()->where('permission', Permission::WarehouseManage->value)->delete();
        $fw = $this->sku('FW', 50);

        $this->checkout($staff, Warehouse::online(), [['master_sku_id' => $fw->id, 'qty' => 1]])
            ->assertSessionHas('access_required', 'warehouse.manage');
        $this->assertSame(50, $fw->fresh()->stock_on_hand);

        $this->checkout($owner, Warehouse::online(), [['master_sku_id' => $fw->id, 'qty' => 1]]);
        $checkout = StockCheckout::query()->sole();

        $this->actingAs($staff)
            ->post("/warehouse/checkouts/{$checkout->id}/complete")
            ->assertSessionHas('access_required', 'warehouse.manage');
        $this->assertSame(StockCheckout::WAITING, $checkout->fresh()->status);
    }

    public function test_checkout_becomes_order_for_omzet_without_double_stock_cut(): void
    {
        $owner = $this->user(UserRole::Owner);
        $gudang = $this->user(UserRole::Karyawan, [Permission::WarehouseManage->value]);
        $fw = $this->sku('FW', 40);

        $this->checkout($owner, Warehouse::online(), [
            ['master_sku_id' => $fw->id, 'qty' => 2, 'unit_price' => 85000],
        ], 'Pak Budi')->assertSessionHas('success');

        $checkout = StockCheckout::query()->sole();
        $order = OmnichannelOrder::query()->with(['items', 'channel'])->sole();
        $this->assertSame($order->id, $checkout->omnichannel_order_id);
        $this->assertSame($checkout->checkout_number, $order->order_number);
        $this->assertSame(ChannelCode::OfflineEvent, $order->channel->code);
        $this->assertSame('Pak Budi', $order->buyer_name);
        $this->assertSame(170000, $order->gross_amount);
        $this->assertSame(UnifiedOrderStatus::Processing, $order->status_unified);
        $this->assertSame('stock_checkout', $order->raw_payload['source'] ?? null);
        $this->assertCount(1, $order->items);
        // Stok hanya terpotong sekali oleh checkout.
        $this->assertSame(38, $fw->fresh()->stock_on_hand);
        $this->assertSame(1, InventoryMovement::query()->count());

        // Pesanan checkout tidak bisa diedit dari halaman Pesanan.
        $this->assertFalse(app(MarketplaceOrderImportService::class)->canEditOrder($order));

        $this->actingAs($gudang)->post("/warehouse/checkouts/{$checkout->id}/complete");
        $this->assertSame(UnifiedOrderStatus::Completed, $order->fresh()->status_unified);
        $this->assertSame(38, $fw->fresh()->stock_on_hand);
    }

    public function test_cancelled_checkout_cancels_its_order(): void
    {
        $owner = $this->user(UserRole::Owner);
        $fw = $this->sku('FW', 40);
        $this->checkout($owner, Warehouse::online(), [['master_sku_id' => $fw->id, 'qty' => 5]]);
        $checkout = StockCheckout::query()->sole();

        $this->actingAs($owner)->post("/warehouse/checkouts/{$checkout->id}/cancel");

        $this->assertSame(UnifiedOrderStatus::Cancelled, OmnichannelOrder::query()->sole()->status_unified);
        $this->assertSame(40, $fw->fresh()->stock_on_hand);
    }

    public function test_warehouse_page_lists_checkouts_with_buyer_and_warehouse(): void
    {
        $owner = $this->user(UserRole::Owner);
        $fw = $this->sku('FW', 30);
        $this->checkout($owner, Warehouse::online(), [['master_sku_id' => $fw->id, 'qty' => 2]], 'Pak Budi');

        $this->actingAs($owner)
            ->get('/warehouse')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canCheckout', true)
                ->where('checkoutData.counts.menunggu', 1)
                ->where('checkoutData.checkouts.0.buyer_name', 'Pak Budi')
                ->where('checkoutData.checkouts.0.warehouse', 'Gudang Online Shop')
                ->where('checkoutData.checkouts.0.status_label', 'Menunggu gudang')
                ->where('checkoutData.skus.0.stock.online', 28)
            );
    }
}
