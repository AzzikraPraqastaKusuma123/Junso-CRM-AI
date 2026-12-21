<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\Channel;
use App\Models\User;
use App\Services\ActivityService;
use App\Services\CrmSettingsService;
use App\Services\OmnichannelSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Pesanan baru dari sinkron masuk ke lonceng semua orang, satu notifikasi per sekali sinkron. */
class NewOrderNotificationTest extends TestCase
{
    use RefreshDatabase;

    private Channel $web;

    protected function setUp(): void
    {
        parent::setUp();

        app(CrmSettingsService::class)->update([
            'junso_web_base_url' => 'http://127.0.0.1:8000',
            'junso_bridge_secret' => 'test-secret-123',
        ]);
        app(OmnichannelSyncService::class)->ensureDefaultChannels();
        $this->web = Channel::query()->where('code', ChannelCode::WebJunso->value)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function webOrder(int $id, string $status, string $createdAt): array
    {
        return [
            'id' => $id,
            'order_number' => 'JNS-'.$id,
            'status' => $status,
            'subtotal' => 100000,
            'member_discount' => 0,
            'voucher_discount' => 0,
            'shipping_cost' => 0,
            'total' => 100000,
            'customer' => ['user_id' => $id, 'name' => 'Pembeli '.$id, 'email' => "p{$id}@example.test", 'phone' => '0812000000'.$id, 'city' => 'Jakarta'],
            'items' => [['product_variant_id' => 1, 'product_name' => 'Sun Shield', 'sku' => 'JUNSOSS', 'price' => 50000, 'qty' => 2, 'line_total' => 100000]],
            'created_at' => $createdAt,
        ];
    }

    /** @param  list<array<string, mixed>>  $orders */
    private function fakeOrders(array $orders): void
    {
        Http::fake([
            '127.0.0.1:8000/api/bridge/orders*' => Http::response([
                'data' => $orders,
                'meta' => ['current_page' => 1, 'last_page' => 1, 'total' => count($orders)],
            ], 200),
            '*' => Http::response([], 200),
        ]);
    }

    public function test_new_orders_from_one_sync_become_one_bell_notification_for_everyone(): void
    {
        $staff = User::query()->create(['name' => 'Budi Staf', 'email' => 'staf@example.test', 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234']);
        $owner = User::query()->create(['name' => 'Owner Junso', 'email' => 'owner@example.test', 'role' => UserRole::Owner, 'password' => 'Rahasia1234']);

        $this->fakeOrders([
            $this->webOrder(1, 'diproses', now()->subMinutes(5)->toIso8601String()),
            $this->webOrder(2, 'diproses', now()->subMinutes(3)->toIso8601String()),
            $this->webOrder(3, 'dibatalkan', now()->subMinutes(2)->toIso8601String()),
            $this->webOrder(4, 'selesai', now()->subDays(3)->toIso8601String()),
        ]);

        $sync = app(OmnichannelSyncService::class);
        $sync->syncOrders($this->web, now()->subMinutes(10));

        $events = ActivityEvent::query()->where('action', 'orders.incoming')->get();
        $this->assertCount(1, $events);
        $this->assertStringContainsString('2 pesanan baru', $events[0]->message);
        $this->assertStringContainsString('#JNS-1', $events[0]->message);
        $this->assertStringNotContainsString('#JNS-3', $events[0]->message);
        $this->assertStringNotContainsString('#JNS-4', $events[0]->message);
        $this->assertSame('/orders', $events[0]->link);

        foreach ([$staff, $owner] as $user) {
            $feed = app(ActivityService::class)->feedFor($user);
            $this->assertSame(1, $feed['unread']);
            $this->assertSame('Sistem', $feed['items'][0]['actor']);
        }

        // Sinkron ulang pesanan yang sama tidak membuat notifikasi lagi.
        $sync->syncOrders($this->web, now()->subMinutes(10));
        $this->assertSame(1, ActivityEvent::query()->where('action', 'orders.incoming')->count());
    }

    public function test_single_new_order_shows_number_and_items(): void
    {
        $this->fakeOrders([$this->webOrder(9, 'diproses', now()->subMinute()->toIso8601String())]);

        app(OmnichannelSyncService::class)->syncOrders($this->web, now()->subMinutes(10));

        $event = ActivityEvent::query()->where('action', 'orders.incoming')->sole();
        $this->assertStringContainsString('Pesanan baru #JNS-9', $event->message);
        $this->assertStringContainsString('2 barang, Sun Shield', $event->message);
    }

    public function test_first_full_pull_of_old_history_does_not_flood_the_bell(): void
    {
        $this->fakeOrders([
            $this->webOrder(21, 'selesai', now()->subDays(10)->toIso8601String()),
            $this->webOrder(22, 'selesai', now()->subDays(5)->toIso8601String()),
        ]);

        app(OmnichannelSyncService::class)->syncOrders($this->web);

        $this->assertSame(0, ActivityEvent::query()->where('action', 'orders.incoming')->count());
    }
}
