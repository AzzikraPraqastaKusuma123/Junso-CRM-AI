<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\AccessRequest;
use App\Models\ActivityEvent;
use App\Models\MasterSku;
use App\Models\User;
use App\Services\ActivityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Izin ubah data dari Administrator, minta akses, dan notifikasi perubahan
 * untuk semua pengguna.
 */
class PermissionAndActivityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner;

    private User $staff;

    private MasterSku $sku;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->user(UserRole::Administrator, 'admin@example.test', 'Admin Junso');
        $this->owner = $this->user(UserRole::Owner, 'owner@example.test', 'Owner Junso');
        $this->staff = $this->user(UserRole::Karyawan, 'staf@example.test', 'Budi Staf');
        $this->sku = MasterSku::query()->create(['sku' => 'JUNSOSS', 'name' => 'Sun Shield', 'product_name' => 'Sun Shield', 'price' => 100000, 'cost_price' => 40000, 'stock_on_hand' => 10, 'safety_buffer' => 2, 'is_sellable' => true, 'is_active' => true]);
    }

    private function user(UserRole $role, string $email, string $name): User
    {
        return User::query()->create(['name' => $name, 'email' => $email, 'role' => $role, 'password' => 'Rahasia1234']);
    }

    /** @return array<string, mixed> */
    private function skuPayload(array $overrides = []): array
    {
        return [...['name' => 'Sun Shield', 'price' => 100000, 'safety_buffer' => 2, 'is_active' => true], ...$overrides];
    }

    public function test_owner_also_needs_permission_to_change_products(): void
    {
        $this->owner->syncPermissions([]);

        $this->actingAs($this->owner)->put("/inventory/skus/{$this->sku->id}", $this->skuPayload(['price' => 120000]))
            ->assertRedirect()
            ->assertSessionHas('access_required', Permission::ProductsEdit->value);

        $this->assertSame(100000, $this->sku->fresh()->price);
    }

    public function test_karyawan_with_granted_permission_can_change_price_but_not_cost(): void
    {
        $this->staff->grantPermission(Permission::ProductsEdit, $this->admin);

        $this->actingAs($this->staff)->put("/inventory/skus/{$this->sku->id}", $this->skuPayload(['price' => 120000, 'cost_price' => 1]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertSame(120000, $this->sku->fresh()->price);
        $this->assertSame(40000, $this->sku->fresh()->cost_price);
    }

    public function test_access_request_flow_from_request_to_admin_approval(): void
    {
        $this->actingAs($this->staff)->post('/access-requests', ['permission' => 'products.edit', 'reason' => 'Update harga promo'])
            ->assertSessionHas('success');

        $request = AccessRequest::query()->sole();
        $this->assertSame('pending', $request->status);

        // Admin melihat permintaan + badge.
        $this->actingAs($this->admin)->get('/users')
            ->assertInertia(fn (Assert $page) => $page
                ->where('accessRequests.0.permission', 'products.edit')
                ->where('navStats.accessRequests', 1));

        // Admin mendapat notifikasi permintaan; Owner tidak.
        $this->assertStringContainsString('Meminta akses', app(ActivityService::class)->feedFor($this->admin)['items'][0]['message']);
        $this->assertSame(0, app(ActivityService::class)->feedFor($this->owner)['unread']);

        $this->actingAs($this->admin)->post("/access-requests/{$request->id}/decide", ['decision' => 'approve', 'note' => 'Silakan'])
            ->assertSessionHas('success');

        $this->assertTrue($this->staff->fresh()->hasPermission(Permission::ProductsEdit));
        $feed = app(ActivityService::class)->feedFor($this->staff->fresh());
        $this->assertStringContainsString('Menyetujui akses', $feed['items'][0]['message']);

        // Sekarang karyawan bisa mengubah harga.
        $this->actingAs($this->staff->fresh())->put("/inventory/skus/{$this->sku->id}", $this->skuPayload(['price' => 99000]))
            ->assertSessionHas('success');
        $this->assertSame(99000, $this->sku->fresh()->price);
    }

    public function test_only_admin_manages_permissions(): void
    {
        $this->actingAs($this->owner)->put("/users/{$this->staff->id}/permissions", ['permissions' => ['products.edit']])->assertForbidden();

        $this->actingAs($this->admin)->put("/users/{$this->staff->id}/permissions", ['permissions' => ['products.edit', 'finance.manage']])
            ->assertSessionHas('success');

        // Keuangan tidak tersedia untuk karyawan, jadi diabaikan.
        $this->assertSame(['products.edit'], array_map(fn ($p) => $p->value, $this->staff->fresh()->grantedPermissions()));

        $feed = app(ActivityService::class)->feedFor($this->staff->fresh());
        $this->assertStringContainsString('mencabut izin', mb_strtolower($feed['items'][0]['message']));
    }

    public function test_changes_notify_everyone_else_with_details(): void
    {
        $this->actingAs($this->owner)->put("/inventory/skus/{$this->sku->id}", $this->skuPayload(['price' => 125000, 'cost_price' => 50000]));

        $event = ActivityEvent::query()->sole();
        $this->assertSame($this->owner->id, $event->actor_id);

        $staffFeed = app(ActivityService::class)->feedFor($this->staff);
        $this->assertSame(1, $staffFeed['unread']);
        $this->assertStringContainsString('harga jual Rp 100.000 → Rp 125.000', $staffFeed['items'][0]['message']);
        // Modal tidak ikut ke karyawan; Owner sendiri tidak dapat notifikasi atas perubahannya;
        // Administrator tidak dibanjiri notifikasi rutin katalog/operasional.
        $this->assertStringNotContainsString('modal', $staffFeed['items'][0]['message']);
        $this->assertSame(0, app(ActivityService::class)->feedFor($this->admin)['unread']);
        $this->assertSame(0, app(ActivityService::class)->feedFor($this->owner)['unread']);

        // Data dibagikan ke halaman karyawan lewat props sebelum dibaca.
        $this->actingAs($this->staff)->get('/karyawan')
            ->assertInertia(fn (Assert $page) => $page->where('activity.unread', 1)->has('auth.user.permissions'));

        // Tandai dibaca.
        $this->actingAs($this->staff)->postJson('/activity/read')->assertOk();
        $this->assertSame(0, app(ActivityService::class)->feedFor($this->staff->fresh())['unread']);
    }

    public function test_failed_or_denied_changes_do_not_notify(): void
    {
        $this->staff->syncPermissions([]);

        $this->actingAs($this->staff)->put("/inventory/skus/{$this->sku->id}", $this->skuPayload(['price' => 1]));
        $this->actingAs($this->owner)->put("/inventory/skus/{$this->sku->id}", ['name' => '']); // validasi gagal

        $this->assertSame(0, ActivityEvent::query()->count());
    }

    public function test_finance_changes_are_masked_for_non_owner(): void
    {
        $this->actingAs($this->owner)->post('/finance/expenses', [
            'title' => 'Iklan Meta',
            'category' => 'ads_meta',
            'amount' => 750000,
            'expense_date' => now()->toDateString(),
        ]);

        $event = ActivityEvent::query()->where('module', 'Keuangan')->sole();
        $this->assertStringContainsString('Biaya operasional', $event->messageFor($this->owner));
        $this->assertSame('Memperbarui data keuangan', $event->messageFor($this->staff));

        // Notifikasi keuangan khusus Owner: tidak masuk ke lonceng Karyawan maupun Administrator.
        $this->assertSame(0, app(ActivityService::class)->feedFor($this->staff)['unread']);
        $this->assertSame(0, app(ActivityService::class)->feedFor($this->admin)['unread']);
    }

    public function test_activity_log_page_lists_who_created_and_edited(): void
    {
        $this->actingAs($this->owner)->put("/inventory/skus/{$this->sku->id}", $this->skuPayload(['price' => 130000]));

        $this->actingAs($this->admin)->get('/riwayat-aktivitas')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('activity/index')
                ->where('events.data.0.kind', 'edit')
                ->where('events.data.0.actor', 'Owner Junso')
                ->where('events.data.0.module', 'Produk')
                ->has('modules')
                ->has('actors'));
    }

    public function test_activity_log_masks_finance_for_karyawan(): void
    {
        $this->actingAs($this->owner)->post('/finance/expenses', [
            'title' => 'Iklan Meta',
            'category' => 'ads_meta',
            'amount' => 500000,
            'expense_date' => now()->toDateString(),
        ]);

        // Karyawan tidak melihat catatan modul Keuangan milik Owner di Riwayat Aktivitas.
        $this->actingAs($this->staff)->get('/riwayat-aktivitas?module=Keuangan')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('events.data', []));

        // Owner melihat catatan Keuangan miliknya sendiri secara lengkap.
        $this->actingAs($this->owner)->get('/riwayat-aktivitas?module=Keuangan')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('events.data.0.module', 'Keuangan'));
    }

    public function test_assistant_prepares_access_request_card(): void
    {
        $this->staff->syncPermissions([]);

        $res = $this->actingAs($this->staff)->postJson('/assistant/ask', ['message' => 'minta akses ubah harga produk: untuk promo', 'page' => '/'])
            ->assertOk()->json();

        $card = collect($res['blocks'])->firstWhere('type', 'action');
        $this->assertSame('request_access', $card['kind']);
        $this->assertDatabaseCount('access_requests', 0);

        $this->actingAs($this->staff)->postJson("/assistant/actions/{$card['id']}/approve")
            ->assertOk()->assertJsonPath('action.status', 'approved');

        $this->assertSame('products.edit', AccessRequest::query()->sole()->permission->value);
    }
}
