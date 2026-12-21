<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ErpExpense;
use App\Models\MasterSku;
use App\Models\RecordHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Riwayat per data: siapa membuat, mengubah, dan menghapus. */
class RecordHistoryTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner;

    private User $staff;

    private MasterSku $sku;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::query()->create(['name' => 'Admin Junso', 'email' => 'admin@example.test', 'role' => UserRole::Administrator, 'password' => 'Rahasia1234']);
        $this->owner = User::query()->create(['name' => 'Owner Junso', 'email' => 'owner@example.test', 'role' => UserRole::Owner, 'password' => 'Rahasia1234']);
        $this->staff = User::query()->create(['name' => 'Budi Staf', 'email' => 'staf@example.test', 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234']);
        $this->sku = MasterSku::query()->create(['sku' => 'JUNSOSS', 'name' => 'Sun Shield', 'product_name' => 'Sun Shield', 'price' => 100000, 'cost_price' => 40000, 'stock_on_hand' => 10, 'safety_buffer' => 2, 'is_sellable' => true, 'is_active' => true]);
    }

    public function test_changes_outside_input_routes_are_not_recorded(): void
    {
        // Dibuat tanpa permintaan input, misalnya dari sinkron otomatis.
        $this->sku->update(['price' => 110000]);

        $this->assertSame(0, RecordHistory::query()->count());
    }

    public function test_edit_records_who_and_old_new_values_with_cost_masked_for_staff(): void
    {
        $this->actingAs($this->owner)->put("/inventory/skus/{$this->sku->id}", [
            'name' => 'Sun Shield', 'price' => 125000, 'cost_price' => 50000, 'safety_buffer' => 2, 'is_active' => true,
        ])->assertSessionHasNoErrors();

        $history = RecordHistory::query()->where('auditable_type', 'produk')->sole();
        $this->assertSame('updated', $history->event);
        $this->assertSame('Owner Junso', $history->actor_name);
        $this->assertSame(['old' => 100000, 'new' => 125000], $history->changes['price']);

        $ownerView = $this->actingAs($this->owner)->getJson("/riwayat-data/produk/{$this->sku->id}")->assertOk()->json('items.0.fields');
        $ownerCost = collect($ownerView)->firstWhere('field', 'HPP');
        $this->assertSame('50000', $ownerCost['new']);

        $staffView = $this->actingAs($this->staff)->getJson("/riwayat-data/produk/{$this->sku->id}")->assertOk()->json('items.0.fields');
        $this->assertSame('125000', collect($staffView)->firstWhere('field', 'Harga jual')['new']);
        $this->assertSame('disembunyikan', collect($staffView)->firstWhere('field', 'HPP')['new']);
    }

    public function test_delete_records_who_removed_the_data(): void
    {
        $this->actingAs($this->owner)->post('/finance/expenses', [
            'title' => 'Iklan Meta', 'category' => 'ads_meta', 'amount' => 500000, 'expense_date' => now()->toDateString(),
        ])->assertSessionHasNoErrors();
        $expense = ErpExpense::query()->sole();

        $this->actingAs($this->owner)->delete("/finance/expenses/{$expense->id}")->assertSessionHasNoErrors();

        $this->assertNull(ErpExpense::query()->find($expense->id));
        $deleted = RecordHistory::query()->where('auditable_type', 'biaya')->where('event', 'deleted')->sole();
        $this->assertSame('Owner Junso', $deleted->actor_name);
        $this->assertSame('Iklan Meta', $deleted->label);

        // Tab Riwayat Data menampilkannya ke Admin.
        $this->actingAs($this->admin)->get('/riwayat-aktivitas?tab=data&event=deleted')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('activity/index')
                ->where('tab', 'data')
                ->where('records.data.0.event', 'deleted')
                ->where('records.data.0.actor', 'Owner Junso'));
    }

    public function test_account_history_is_admin_only(): void
    {
        $this->actingAs($this->staff)->getJson("/riwayat-data/akun/{$this->owner->id}")->assertNotFound();
        $this->actingAs($this->admin)->getJson("/riwayat-data/akun/{$this->owner->id}")->assertOk();
        $this->actingAs($this->staff)->getJson('/riwayat-data/tidak-ada/1')->assertNotFound();
    }
}
