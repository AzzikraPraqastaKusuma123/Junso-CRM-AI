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
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Services\InventoryService;
use App\Services\OmnichannelSyncService;
use App\Services\StockOutflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class StockOutflowAndEventInputTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(UserRole $role, array $permissions = []): User
    {
        $user = User::factory()->create(['role' => $role->value, 'is_active' => true]);
        foreach ($permissions as $perm) {
            $user->permissions()->firstOrCreate(['permission' => $perm]);
        }

        return $user;
    }

    private function sku(string $code, int $stock, int $price = 100000): MasterSku
    {
        return MasterSku::query()->create([
            'sku' => $code,
            'name' => 'Produk '.$code,
            'product_name' => 'Produk '.$code,
            'price' => $price,
            'stock_on_hand' => $stock,
            'safety_buffer' => 0,
            'is_bundle' => false,
            'is_sellable' => true,
            'is_active' => true,
        ]);
    }

    private function eventQty(MasterSku $sku, ?int $set = null): int
    {
        $event = Warehouse::event();
        if ($set !== null) {
            WarehouseStock::query()->updateOrCreate(
                ['warehouse_id' => $event->id, 'master_sku_id' => $sku->id],
                ['qty' => $set],
            );
        }

        return $event->qtyFor($sku);
    }

    private function channel(ChannelCode $code): Channel
    {
        app(OmnichannelSyncService::class)->ensureDefaultChannels();

        return Channel::query()->where('code', $code->value)->firstOrFail();
    }

    /** Buat pesanan kanal online lewat jalur sinkron yang sama dengan API. */
    private function onlineOrder(ChannelCode $code, string $number, MasterSku $sku, int $qty, UnifiedOrderStatus $status): OmnichannelOrder
    {
        $channel = $this->channel($code);
        $order = OmnichannelOrder::query()->create([
            'channel_id' => $channel->id,
            'external_order_id' => $number,
            'order_number' => $number,
            'status_unified' => $status->value,
            'status_raw' => $status->value,
            'subtotal' => $sku->price * $qty,
            'gross_amount' => $sku->price * $qty,
            'net_payout' => $sku->price * $qty,
            'buyer_name' => 'Pembeli '.$number,
            'ordered_at' => now(),
        ]);
        $order->items()->create([
            'master_sku_id' => $sku->id,
            'sku' => $sku->sku,
            'product_name' => $sku->name,
            'qty' => $qty,
            'unit_price' => $sku->price,
            'line_total' => $sku->price * $qty,
        ]);

        return $order->fresh(['items', 'channel']);
    }

    public function test_karyawan_with_permission_records_event_sale_and_stock_is_deducted_once(): void
    {
        $staff = $this->makeUser(UserRole::Karyawan, [Permission::OrdersEventInput->value]);
        $event = $this->channel(ChannelCode::OfflineEvent);
        $tiktok = $this->channel(ChannelCode::TikTok);
        $serum = $this->sku('SERUM', 30, 150000);
        $this->eventQty($serum, 5);

        $this->actingAs($staff)
            ->post('/orders/event', [
                // Kanal lain dari klien diabaikan: selalu Event.
                'channel_id' => $tiktok->id,
                'event_name' => 'Bazaar Kemang',
                'sale_date' => now('Asia/Jakarta')->toDateString(),
                'payment_method' => 'QRIS',
                'buyer_name' => '',
                'notes' => 'Booth A12',
                'items' => [
                    ['master_sku_id' => $serum->id, 'qty' => 3, 'unit_price' => 140000, 'discount_amount' => 0],
                ],
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $order = OmnichannelOrder::query()->with('items')->sole();
        $this->assertSame($event->id, $order->channel_id);
        $this->assertSame(UnifiedOrderStatus::Completed, $order->status_unified);
        $this->assertSame(420000, $order->gross_amount);
        $this->assertSame('Pembeli booth', $order->buyer_name);
        $this->assertSame('Bazaar Kemang', $order->raw_payload['event_name'] ?? null);
        // Penjualan event memotong Gudang Event, stok Online Shop tetap.
        $this->assertSame(2, $this->eventQty($serum));
        $this->assertSame(30, $serum->fresh()->stock_on_hand);

        // Sinkron ulang pesanan yang sama tidak memotong stok lagi.
        app(InventoryService::class)->deductForOrder($order->fresh());
        $this->assertSame(2, $this->eventQty($serum));
        $this->assertSame(1, InventoryMovement::query()->where('source', 'order_offline_event')->count());
    }

    public function test_karyawan_without_permission_cannot_record_event_sale(): void
    {
        $staff = $this->makeUser(UserRole::Karyawan, [Permission::OrdersManage->value]);
        $this->channel(ChannelCode::OfflineEvent);
        $serum = $this->sku('SERUM', 30);

        $this->actingAs($staff)
            ->post('/orders/event', [
                'event_name' => 'Bazaar',
                'sale_date' => now('Asia/Jakarta')->toDateString(),
                'payment_method' => 'Tunai',
                'items' => [['master_sku_id' => $serum->id, 'qty' => 1, 'unit_price' => 100000]],
            ])
            ->assertRedirect()
            ->assertSessionHas('access_required', 'orders.event_input');

        $this->assertSame(0, OmnichannelOrder::query()->count());
        $this->assertSame(30, $serum->fresh()->stock_on_hand);
    }

    public function test_owner_can_record_event_sale_without_explicit_permission(): void
    {
        $owner = $this->makeUser(UserRole::Owner);
        $this->channel(ChannelCode::OfflineEvent);
        $serum = $this->sku('SERUM', 10);
        $this->eventQty($serum, 4);

        $this->actingAs($owner)
            ->post('/orders/event', [
                'event_name' => 'Pop up store',
                'sale_date' => now('Asia/Jakarta')->toDateString(),
                'payment_method' => 'Tunai',
                'buyer_name' => 'Rina',
                'items' => [['master_sku_id' => $serum->id, 'qty' => 2, 'unit_price' => 100000]],
            ])
            ->assertSessionHas('success');

        $this->assertSame(2, $this->eventQty($serum));
        $this->assertSame(10, $serum->fresh()->stock_on_hand);
    }

    public function test_event_sale_requires_event_name_and_rejects_duplicate_product_rows(): void
    {
        $staff = $this->makeUser(UserRole::Karyawan, [Permission::OrdersEventInput->value]);
        $this->channel(ChannelCode::OfflineEvent);
        $serum = $this->sku('SERUM', 10);

        $this->actingAs($staff)
            ->from('/orders')
            ->post('/orders/event', [
                'event_name' => '',
                'sale_date' => now('Asia/Jakarta')->toDateString(),
                'payment_method' => 'Tunai',
                'items' => [
                    ['master_sku_id' => $serum->id, 'qty' => 1, 'unit_price' => 100000],
                    ['master_sku_id' => $serum->id, 'qty' => 2, 'unit_price' => 100000],
                ],
            ])
            ->assertSessionHasErrors(['event_name', 'items.0.master_sku_id']);

        $this->assertSame(10, $serum->fresh()->stock_on_hand);
    }

    public function test_outflow_counts_stock_out_per_channel_and_nets_cancellations(): void
    {
        $inventory = app(InventoryService::class);
        $serum = $this->sku('SERUM', 50);

        $tiktokOrder = $this->onlineOrder(ChannelCode::TikTok, 'TT-1', $serum, 4, UnifiedOrderStatus::Completed);
        $inventory->deductForOrder($tiktokOrder);
        $shopeeOrder = $this->onlineOrder(ChannelCode::Shopee, 'SP-1', $serum, 2, UnifiedOrderStatus::Completed);
        $inventory->deductForOrder($shopeeOrder);
        $webOrder = $this->onlineOrder(ChannelCode::WebJunso, 'WEB-1', $serum, 5, UnifiedOrderStatus::Completed);
        $inventory->deductForOrder($webOrder);

        // Pesanan web dibatalkan: stok kembali dan stok keluar web jadi nol.
        $webOrder->update(['status_unified' => UnifiedOrderStatus::Cancelled->value]);
        $inventory->restoreForCancelledOrder($webOrder->fresh(['items', 'channel']));

        $this->assertSame(44, $serum->fresh()->stock_on_hand);

        $summary = app(StockOutflowService::class)->summary();
        $byCode = collect($summary['channels'])->keyBy('code');

        $this->assertSame(4, $byCode['tiktok']['pcs_30d']);
        $this->assertSame(1, $byCode['tiktok']['orders_30d']);
        $this->assertSame(2, $byCode['shopee']['pcs_30d']);
        $this->assertSame(0, $byCode['web_junso']['pcs_30d']);
        $this->assertSame(6, $summary['totals']['out_30d']);

        // Membaca ringkasan tidak mengubah stok.
        app(StockOutflowService::class)->summary();
        $this->assertSame(44, $serum->fresh()->stock_on_hand);
    }

    public function test_waiting_orders_show_physical_reserved_and_sellable_stock(): void
    {
        $inventory = app(InventoryService::class);
        $serum = $this->sku('SERUM', 20);

        // Pesanan siap kirim: stok sudah dipotong saat masuk.
        $ready = $this->onlineOrder(ChannelCode::TikTok, 'TT-READY', $serum, 3, UnifiedOrderStatus::ReadyToShip);
        $inventory->deductForOrder($ready);
        $this->assertSame(17, $serum->fresh()->stock_on_hand);

        // Pesanan lama yang belum pernah memotong stok.
        $this->onlineOrder(ChannelCode::Shopee, 'SP-OLD', $serum, 2, UnifiedOrderStatus::Processing);

        $summary = app(StockOutflowService::class)->summary();

        $this->assertSame(2, $summary['totals']['waiting_orders']);
        $this->assertSame(5, $summary['totals']['waiting_pcs']);

        $waiting = collect($summary['waiting'])->keyBy('order_number');
        $this->assertTrue($waiting['TT-READY']['stock_deducted']);
        $this->assertFalse($waiting['SP-OLD']['stock_deducted']);

        $product = collect($summary['products'])->firstWhere('sku', 'SERUM');
        $this->assertSame(17, $product['on_hand']);
        $this->assertSame(5, $product['waiting']);
        $this->assertSame(20, $product['physical']);
        $this->assertSame(15, $product['sellable']);

        // Pesanan lama tetap tidak dipotong ulang.
        $this->assertSame(17, $serum->fresh()->stock_on_hand);
    }

    public function test_inventory_page_shows_outflow_for_karyawan(): void
    {
        $staff = $this->makeUser(UserRole::Karyawan);
        $this->channel(ChannelCode::OfflineEvent);
        $this->sku('SERUM', 5);

        $this->actingAs($staff)
            ->get('/inventory')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory/index')
                ->has('outflow.channels', 4)
                ->has('outflow.totals')
                ->has('eventSkus', 1));
    }

    public function test_event_permission_is_only_for_karyawan_and_guessed_from_text(): void
    {
        $this->assertSame([UserRole::Karyawan], Permission::OrdersEventInput->eligibleRoles());
        $this->assertSame(Permission::OrdersEventInput, Permission::guess('minta akses input penjualan event booth'));
        $this->assertSame(Permission::OrdersManage, Permission::guess('kirim paket pesanan'));
    }

    public function test_event_sale_requires_date_and_converts_selling_unit_to_base_stock(): void
    {
        $staff = $this->makeUser(UserRole::Karyawan, [Permission::OrdersEventInput->value]);
        $this->channel(ChannelCode::OfflineEvent);
        $serum = $this->sku('SERUM', 30, 150000);
        $this->eventQty($serum, 10);
        $base = [
            'event_name' => 'Bazaar Kemang',
            'payment_method' => 'Tunai',
            'items' => [['master_sku_id' => $serum->id, 'qty' => 2, 'unit_price' => 280000, 'unit' => 'dus', 'unit_size' => 2]],
        ];

        $this->actingAs($staff)->post('/orders/event', $base)->assertSessionHasErrors('sale_date');
        $this->actingAs($staff)->post('/orders/event', [...$base, 'sale_date' => now('Asia/Jakarta')->addDay()->toDateString()])
            ->assertSessionHasErrors('sale_date');
        $this->assertSame(0, OmnichannelOrder::query()->count());

        $day = now('Asia/Jakarta')->subDays(3)->toDateString();
        $this->actingAs($staff)->post('/orders/event', [...$base, 'sale_date' => $day])->assertSessionHas('success');

        $order = OmnichannelOrder::query()->with('items')->sole();
        // 2 DUS isi 2 = 4 PCS dipotong dari gudang Acara Event, total tetap 2 x 280.000.
        $this->assertSame(6, $this->eventQty($serum));
        $this->assertSame(560000, $order->gross_amount);
        $this->assertSame(4, (int) $order->items->sum('qty'));
        $this->assertSame($day, $order->ordered_at->timezone('Asia/Jakarta')->toDateString());
        $this->assertStringContainsString('2 DUS isi 2', (string) ($order->raw_payload['notes'] ?? ''));
    }
}
