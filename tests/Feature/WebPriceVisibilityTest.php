<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\MasterSku;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Harga jual & produk boleh dilihat semua peran; modal/HPP hanya Owner. */
class WebPriceVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role, string $email): User
    {
        return User::query()->create(['name' => $role->value, 'email' => $email, 'role' => $role, 'password' => 'Rahasia1234']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $sku = MasterSku::query()->create(['sku' => 'JUNSOSS', 'name' => 'Sun Shield', 'product_name' => 'Sun Shield', 'price' => 100000, 'cost_price' => 40000, 'stock_on_hand' => 10, 'is_sellable' => true, 'is_active' => true]);
        $web = Channel::query()->create(['code' => ChannelCode::WebJunso->value, 'name' => 'Website', 'mode' => 'live', 'is_active' => true]);
        ChannelListing::query()->create(['channel_id' => $web->id, 'master_sku_id' => $sku->id, 'external_product_id' => 'P1', 'external_sku' => 'JUNSOSS', 'channel_price' => 100000, 'last_synced_stock' => 10, 'sync_stock' => true]);
    }

    public function test_every_role_sees_selling_price_but_only_owner_sees_cost(): void
    {
        $this->actingAs($this->user(UserRole::Owner, 'owner@example.test'))->get('/inventory')
            ->assertInertia(fn (Assert $page) => $page->where('skus.0.price', 100000)->where('skus.0.cost_price', 40000));

        $this->actingAs($this->user(UserRole::Karyawan, 'staf@example.test'))->get('/inventory')
            ->assertInertia(fn (Assert $page) => $page->where('skus.0.price', 100000)->where('skus.0.cost_price', null)
                ->where('webOverview.products_breakdown.0.price', 100000));

        // Administrator kini bisa membuka halaman produk & stok (hanya lihat).
        $this->actingAs($this->user(UserRole::Administrator, 'admin@example.test'))->get('/inventory')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('skus.0.price', 100000)->where('skus.0.cost_price', null));
    }
}
