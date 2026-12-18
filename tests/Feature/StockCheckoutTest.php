<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\Permission;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\BoothEvent;
use App\Models\InventoryMovement;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\SkuBundleItem;
use App\Models\StockCheckout;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\BoothEventService;
use App\Services\ErpReportService;
use App\Services\MarketplaceOrderImportService;
use App\Services\OmnichannelSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Alur acara: Owner buat acara, input stok acara, mulai acara, checkout COD di booth,
 * gudang Konfirmasi COD sehingga pesanan Selesai dan masuk omzet, lalu acara ditutup.
 */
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

    private function sku(string $code, int $stock = 0, bool $bundle = false): MasterSku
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

    private function eventWarehouse(MasterSku $sku, int $qty): void
    {
        Warehouse::event()->stocks()->updateOrCreate(['master_sku_id' => $sku->id], ['qty' => $qty]);
    }

    /**
     * @param  list<array{0: MasterSku, 1: int}>  $stock
     */
    private function acara(User $owner, array $stock, bool $start = true, string $name = 'Bazar Kemang'): BoothEvent
    {
        $this->actingAs($owner)->from('/warehouse')->post('/warehouse/events', [
            'name' => $name,
            'location' => 'Kemang',
            'starts_on' => '2026-12-12',
        ])->assertSessionHas('success');
        $event = BoothEvent::query()->latest('id')->firstOrFail();

        if ($stock !== []) {
            $this->actingAs($owner)->from('/warehouse')->post("/warehouse/events/{$event->id}/stock", [
                'items' => array_map(fn (array $s): array => ['master_sku_id' => $s[0]->id, 'qty' => $s[1]], $stock),
            ])->assertSessionHas('success');
        }
        if ($start) {
            $this->actingAs($owner)->from('/warehouse')->post("/warehouse/events/{$event->id}/start")->assertSessionHas('success');
        }

        return $event->fresh();
    }

    private function checkout(User $user, BoothEvent $event, array $items, string $buyer = 'Ibu Rina')
    {
        return $this->actingAs($user)
            ->from('/warehouse')
            ->post('/warehouse/checkouts', [
                'booth_event_id' => $event->id,
                'buyer_name' => $buyer,
                'buyer_phone' => '0812',
                'items' => $items,
            ]);
    }

    public function test_full_acara_flow_from_stock_input_to_cod_confirmation_and_close(): void
    {
        $owner = $this->user(UserRole::Owner);
        $gudang = $this->user(UserRole::Karyawan, [Permission::WarehouseManage->value]);
        $fw = $this->sku('FW', 100);
        $this->eventWarehouse($fw, 50);

        $event = $this->acara($owner, [[$fw, 40]]);
        $this->assertSame($owner->id, $event->created_by);
        $this->assertSame($owner->id, $event->started_by);
        $this->assertSame(BoothEvent::RUNNING, $event->status);
        $this->assertSame($owner->id, $event->stockLogs()->sole()->user_id);

        $this->checkout($gudang, $event, [['master_sku_id' => $fw->id, 'qty' => 3, 'unit_price' => 85000]])
            ->assertSessionHas('success');

        $checkout = StockCheckout::query()->sole();
        $this->assertSame($event->id, $checkout->booth_event_id);
        $this->assertSame('cod', $checkout->payment_method);
        $this->assertSame(Warehouse::event()->id, $checkout->warehouse_id);
        $this->assertSame($gudang->id, $checkout->created_by);
        $this->assertSame(47, Warehouse::event()->qtyFor($fw));
        $this->assertSame(100, $fw->fresh()->stock_on_hand);

        // Belum dikonfirmasi: pesanan Belum dibayar, belum masuk omzet.
        $order = OmnichannelOrder::query()->with('channel')->sole();
        $this->assertSame(ChannelCode::OfflineEvent, $order->channel->code);
        $this->assertSame(UnifiedOrderStatus::Unpaid, $order->status_unified);
        $this->assertNotContains($order->status_unified->value, ErpReportService::PAID_STATUSES);
        $this->assertSame('COD', $order->raw_payload['payment_method'] ?? null);

        $this->actingAs($gudang)->post("/warehouse/checkouts/{$checkout->id}/complete")->assertSessionHas('success');
        $this->assertSame(StockCheckout::DONE, $checkout->fresh()->status);
        $this->assertSame($gudang->id, $checkout->fresh()->completed_by);
        $this->assertSame(UnifiedOrderStatus::Completed, $order->fresh()->status_unified);
        $this->assertContains(UnifiedOrderStatus::Completed->value, ErpReportService::PAID_STATUSES);
        $this->assertSame(47, Warehouse::event()->qtyFor($fw));

        $this->actingAs($owner)->post("/warehouse/events/{$event->id}/close")->assertSessionHas('success');
        $event->refresh();
        $this->assertSame(BoothEvent::CLOSED, $event->status);
        $this->assertSame($owner->id, $event->closed_by);
        $item = $event->items()->sole();
        $this->assertSame(3, $item->qty_sold);
        $this->assertSame(37, $item->qty_returned);
        // Sisa kembali bebas di gudang Acara Event.
        $this->assertSame(47, Warehouse::event()->qtyFor($fw));
        $this->assertSame([], array_filter(app(BoothEventService::class)->reserved()));
    }

    public function test_acara_cannot_start_before_stock_is_input(): void
    {
        $owner = $this->user(UserRole::Owner);
        $event = $this->acara($owner, [], start: false);

        $this->actingAs($owner)->from('/warehouse')->post("/warehouse/events/{$event->id}/start")
            ->assertSessionHasErrors('event');
        $this->assertSame(BoothEvent::PREPARING, $event->fresh()->status);
    }

    public function test_checkout_needs_running_acara_and_its_stock(): void
    {
        $owner = $this->user(UserRole::Owner);
        $fw = $this->sku('FW');
        $hc = $this->sku('HC');
        $this->eventWarehouse($fw, 20);
        $this->eventWarehouse($hc, 20);

        $preparing = $this->acara($owner, [[$fw, 5]], start: false);
        $this->checkout($owner, $preparing, [['master_sku_id' => $fw->id, 'qty' => 1]])
            ->assertSessionHasErrors('booth_event_id');

        $running = $this->acara($owner, [[$fw, 5]], name: 'Pop up');
        // Produk yang tidak diinput ke acara ditolak.
        $this->checkout($owner, $running, [['master_sku_id' => $hc->id, 'qty' => 1]])
            ->assertSessionHasErrors('items');
        // Melebihi sisa stok acara ditolak walau gudang masih punya.
        $this->checkout($owner, $running, [['master_sku_id' => $fw->id, 'qty' => 6]])
            ->assertSessionHasErrors('items');

        $this->assertSame(0, StockCheckout::query()->count());
        $this->assertSame(0, InventoryMovement::query()->count());
    }

    public function test_acara_stock_cannot_exceed_free_event_warehouse_stock(): void
    {
        $owner = $this->user(UserRole::Owner);
        $fw = $this->sku('FW', 100);
        $this->eventWarehouse($fw, 10);

        $this->acara($owner, [[$fw, 7]]);
        $second = $this->acara($owner, [], start: false, name: 'Acara kedua');

        $this->actingAs($owner)->from('/warehouse')->post("/warehouse/events/{$second->id}/stock", [
            'items' => [['master_sku_id' => $fw->id, 'qty' => 4]],
        ])->assertSessionHasErrors('items.0.qty');

        $this->actingAs($owner)->from('/warehouse')->post("/warehouse/events/{$second->id}/stock", [
            'items' => [['master_sku_id' => $fw->id, 'qty' => 3]],
        ])->assertSessionHas('success');
    }

    public function test_reserved_acara_stock_cannot_be_moved_or_sold_outside_the_acara(): void
    {
        $owner = $this->user(UserRole::Owner);
        $fw = $this->sku('FW', 100);
        $this->eventWarehouse($fw, 10);
        $this->acara($owner, [[$fw, 8]]);

        $this->actingAs($owner)->from('/warehouse')->post('/warehouse/stock/transfer', [
            'from_warehouse_id' => Warehouse::event()->id,
            'to_warehouse_id' => Warehouse::online()->id,
            'items' => [['master_sku_id' => $fw->id, 'qty' => 3]],
        ])->assertSessionHasErrors('items.0.qty');
        $this->assertSame(10, Warehouse::event()->qtyFor($fw));

        app(OmnichannelSyncService::class)->ensureDefaultChannels();
        $this->actingAs($owner)->from('/orders')->post('/orders/event', [
            'event_name' => 'Jualan lain',
            'sale_date' => now('Asia/Jakarta')->toDateString(),
            'payment_method' => 'Tunai',
            'items' => [['master_sku_id' => $fw->id, 'qty' => 3, 'unit_price' => 90000]],
        ])->assertSessionHasErrors('items');
        $this->assertSame(10, Warehouse::event()->qtyFor($fw));
    }

    public function test_bundle_is_rejected_from_acara_stock(): void
    {
        $owner = $this->user(UserRole::Owner);
        $fw = $this->sku('FW');
        $pack = $this->sku('PACK', 0, bundle: true);
        SkuBundleItem::query()->create(['bundle_sku_id' => $pack->id, 'component_sku_id' => $fw->id, 'qty' => 1]);
        $this->eventWarehouse($fw, 10);
        $event = $this->acara($owner, [], start: false);

        $this->actingAs($owner)->from('/warehouse')->post("/warehouse/events/{$event->id}/stock", [
            'items' => [['master_sku_id' => $pack->id, 'qty' => 1]],
        ])->assertSessionHasErrors('items.0.master_sku_id');
    }

    public function test_close_blocked_while_checkout_waiting_and_cancel_returns_stock_to_acara(): void
    {
        $owner = $this->user(UserRole::Owner);
        $fw = $this->sku('FW');
        $this->eventWarehouse($fw, 10);
        $event = $this->acara($owner, [[$fw, 6]]);
        $this->checkout($owner, $event, [['master_sku_id' => $fw->id, 'qty' => 5]]);
        $checkout = StockCheckout::query()->sole();
        $this->assertSame(5, Warehouse::event()->qtyFor($fw));

        $this->actingAs($owner)->from('/warehouse')->post("/warehouse/events/{$event->id}/close")
            ->assertSessionHasErrors('event');

        $this->actingAs($owner)->post("/warehouse/checkouts/{$checkout->id}/cancel")->assertSessionHas('success');
        $this->assertSame(StockCheckout::CANCELLED, $checkout->fresh()->status);
        $this->assertSame(UnifiedOrderStatus::Cancelled, OmnichannelOrder::query()->sole()->status_unified);
        $this->assertSame(10, Warehouse::event()->qtyFor($fw));
        $this->assertSame([$fw->id => 6], app(BoothEventService::class)->remaining($event));

        // Batal dua kali tidak menambah stok lagi.
        $this->actingAs($owner)->from('/warehouse')->post("/warehouse/checkouts/{$checkout->id}/cancel");
        $this->assertSame(10, Warehouse::event()->qtyFor($fw));

        $this->actingAs($owner)->post("/warehouse/events/{$event->id}/close")->assertSessionHas('success');
        $this->assertSame(6, $event->items()->sole()->qty_returned);
    }

    public function test_confirmed_checkout_cannot_be_cancelled(): void
    {
        $owner = $this->user(UserRole::Owner);
        $fw = $this->sku('FW');
        $this->eventWarehouse($fw, 10);
        $event = $this->acara($owner, [[$fw, 10]]);
        $this->checkout($owner, $event, [['master_sku_id' => $fw->id, 'qty' => 2]]);
        $checkout = StockCheckout::query()->sole();
        $this->actingAs($owner)->post("/warehouse/checkouts/{$checkout->id}/complete");

        $this->actingAs($owner)->from('/warehouse')->post("/warehouse/checkouts/{$checkout->id}/cancel")
            ->assertSessionHasErrors('checkout');
        $this->assertSame(8, Warehouse::event()->qtyFor($fw));
    }

    public function test_only_owner_manages_acara(): void
    {
        $owner = $this->user(UserRole::Owner);
        $gudang = $this->user(UserRole::Karyawan, [Permission::WarehouseManage->value]);
        $fw = $this->sku('FW');
        $this->eventWarehouse($fw, 10);
        $event = $this->acara($owner, [], start: false);

        $this->actingAs($gudang)->post('/warehouse/events', ['name' => 'X', 'starts_on' => '2026-12-12'])->assertForbidden();
        $this->actingAs($gudang)->post("/warehouse/events/{$event->id}/stock", ['items' => [['master_sku_id' => $fw->id, 'qty' => 1]]])->assertForbidden();
        $this->actingAs($gudang)->post("/warehouse/events/{$event->id}/start")->assertForbidden();
        $this->actingAs($gudang)->post("/warehouse/events/{$event->id}/close")->assertForbidden();
        $this->assertSame(1, BoothEvent::query()->count());
        $this->assertSame(0, $event->items()->count());
    }

    public function test_staff_without_warehouse_permission_cannot_checkout_or_confirm(): void
    {
        $owner = $this->user(UserRole::Owner);
        $staff = $this->user(UserRole::Karyawan, [Permission::OrdersManage->value]);
        $staff->permissions()->where('permission', Permission::WarehouseManage->value)->delete();
        $fw = $this->sku('FW');
        $this->eventWarehouse($fw, 10);
        $event = $this->acara($owner, [[$fw, 10]]);

        $this->checkout($staff, $event, [['master_sku_id' => $fw->id, 'qty' => 1]])
            ->assertSessionHas('access_required', 'warehouse.manage');
        $this->assertSame(10, Warehouse::event()->qtyFor($fw));

        $this->checkout($owner, $event, [['master_sku_id' => $fw->id, 'qty' => 1]]);
        $checkout = StockCheckout::query()->sole();
        $this->actingAs($staff)->post("/warehouse/checkouts/{$checkout->id}/complete")
            ->assertSessionHas('access_required', 'warehouse.manage');
        $this->assertSame(StockCheckout::WAITING, $checkout->fresh()->status);
    }

    public function test_checkout_order_is_not_editable_and_stock_cut_once(): void
    {
        $owner = $this->user(UserRole::Owner);
        $fw = $this->sku('FW', 40);
        $this->eventWarehouse($fw, 10);
        $event = $this->acara($owner, [[$fw, 10]]);

        $this->checkout($owner, $event, [['master_sku_id' => $fw->id, 'qty' => 2, 'unit_price' => 85000]], 'Pak Budi');

        $order = OmnichannelOrder::query()->sole();
        $this->assertSame('Pak Budi', $order->buyer_name);
        $this->assertSame(170000, $order->gross_amount);
        $this->assertSame('stock_checkout', $order->raw_payload['source'] ?? null);
        $this->assertSame(StockCheckout::query()->sole()->checkout_number, $order->order_number);
        $this->assertFalse(app(MarketplaceOrderImportService::class)->canEditOrder($order));
        $this->assertSame(1, InventoryMovement::query()->count());
        $this->assertSame(40, $fw->fresh()->stock_on_hand);
        $this->assertSame(8, Warehouse::event()->qtyFor($fw));
    }

    public function test_warehouse_page_shows_acara_counts_and_checkout_list(): void
    {
        $owner = $this->user(UserRole::Owner);
        $fw = $this->sku('FW');
        $this->eventWarehouse($fw, 30);
        $event = $this->acara($owner, [[$fw, 20]]);
        $this->checkout($owner, $event, [['master_sku_id' => $fw->id, 'qty' => 2]], 'Pak Budi');
        $this->checkout($owner, $event, [['master_sku_id' => $fw->id, 'qty' => 3]], 'Bu Sari');
        $this->actingAs($owner)->post('/warehouse/checkouts/'.StockCheckout::query()->where('buyer_name', 'Bu Sari')->value('id').'/complete');

        $this->actingAs($owner)
            ->get('/warehouse')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canManageEvents', true)
                ->where('eventData.warehouse', 'Gudang Acara')
                ->where('eventData.events.0.name', 'Bazar Kemang')
                ->where('eventData.events.0.created_by', $owner->name)
                ->where('eventData.events.0.items.0.allocated', 20)
                ->where('eventData.events.0.items.0.sold', 3)
                ->where('eventData.events.0.items.0.waiting', 2)
                ->where('eventData.events.0.items.0.remaining', 15)
                ->where('eventData.events.0.totals.buyers', 1)
                ->where('eventData.events.0.totals.cod_total', 270000)
                ->where('eventData.events.0.logs.0.by', $owner->name)
                ->where('eventData.skus.0.free', 10)
                ->where('checkoutData.counts.menunggu', 1)
                ->where('checkoutData.checkouts.0.buyer_name', 'Pak Budi')
                ->where('checkoutData.checkouts.0.event', 'Bazar Kemang')
                ->where('checkoutData.checkouts.0.payment_method', 'cod')
                ->where('checkoutData.checkouts.0.status_label', 'Menunggu konfirmasi')
                ->where('checkoutData.checkouts.0.created_by', $owner->name)
            );
    }
}
