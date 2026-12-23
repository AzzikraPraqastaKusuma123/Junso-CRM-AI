<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\DailyTaskMessage;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\User;
use App\Models\WebChatMessage;
use App\Models\WebChatSession;
use App\Services\Not\NotGroupService;
use App\Services\Not\NotReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OperationalUpgradesTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(UserRole $role, string $email): User
    {
        return User::query()->create([
            'name' => ucfirst($role->value).' Uji',
            'email' => $email,
            'role' => $role,
            'password' => 'Rahasia1234',
            'is_active' => true,
        ]);
    }

    public function test_bulk_ship_processes_selected_orders_and_filters_stuck_shipments(): void
    {
        $owner = $this->createUser(UserRole::Owner, 'owner-bulk@junso.id');
        $channel = Channel::query()->create([
            'code' => ChannelCode::OfflineEvent->value,
            'name' => 'Event Offline',
            'mode' => 'manual',
            'is_active' => true,
        ]);

        $ready1 = OmnichannelOrder::query()->create([
            'channel_id' => $channel->id,
            'external_order_id' => 'EVT-1',
            'order_number' => 'JNS-READY-1',
            'buyer_name' => 'Raka',
            'status_unified' => UnifiedOrderStatus::ReadyToShip->value,
            'status_raw' => 'ready_to_ship',
            'gross_amount' => 120000,
            'net_payout' => 120000,
            'ordered_at' => now()->subHours(2),
        ]);
        $done = OmnichannelOrder::query()->create([
            'channel_id' => $channel->id,
            'external_order_id' => 'EVT-2',
            'order_number' => 'JNS-DONE-2',
            'buyer_name' => 'Budi',
            'status_unified' => UnifiedOrderStatus::Completed->value,
            'status_raw' => 'completed',
            'gross_amount' => 120000,
            'net_payout' => 120000,
            'ordered_at' => now()->subDays(2),
        ]);
        $stuck = OmnichannelOrder::query()->create([
            'channel_id' => $channel->id,
            'external_order_id' => 'EVT-3',
            'order_number' => 'JNS-STUCK-3',
            'buyer_name' => 'Siti',
            'shipping_city' => 'Surabaya',
            'airwaybill_number' => 'JNE123456789',
            'status_unified' => UnifiedOrderStatus::Shipped->value,
            'status_raw' => 'shipped',
            'gross_amount' => 150000,
            'net_payout' => 150000,
            'ordered_at' => now()->subDays(5),
            'shipped_at' => now()->subDays(4),
        ]);

        // Bulk ship processes ready_to_ship and skips completed
        $this->actingAs($owner)
            ->post('/orders/bulk-ship', ['order_ids' => [$ready1->id, $done->id]])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(UnifiedOrderStatus::Shipped, $ready1->refresh()->status_unified);
        $this->assertSame(UnifiedOrderStatus::Completed, $done->refresh()->status_unified);

        // Filter status=stuck_shipped returns only stuck shipment and exposes count
        $this->actingAs($owner)
            ->get('/orders?status=stuck_shipped')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('orders/index')
                ->where('stuckShipmentsCount', 1)
                ->has('orders.data', 1)
                ->where('orders.data.0.order_number', $stuck->order_number)
                ->where('orders.data.0.is_stuck', true));

        // NotReportService alerts Asisten Junso once for stuck shipment
        app(NotGroupService::class)->ensure();
        $sent = app(NotReportService::class)->dailyLiveFeed();
        $this->assertGreaterThanOrEqual(1, $sent);
        $this->assertDatabaseHas('daily_task_messages', [
            'message_type' => 'status_update',
        ]);
        // Second call is deduplicated
        $sentAgain = app(NotReportService::class)->dailyLiveFeed();
        $this->assertSame(0, $sentAgain);
    }

    public function test_web_chat_provides_ai_draft_and_buyer_order_history(): void
    {
        $staff = $this->createUser(UserRole::Karyawan, 'cs-web@junso.id');
        $channel = Channel::query()->create([
            'code' => ChannelCode::WebJunso->value,
            'name' => 'Website junso.id',
            'mode' => 'live',
            'is_active' => true,
        ]);

        OmnichannelOrder::query()->create([
            'channel_id' => $channel->id,
            'external_order_id' => 'WEB-99',
            'order_number' => 'JNS-WEB-99',
            'buyer_name' => 'Andi Pratama',
            'buyer_email' => 'andi@example.com',
            'buyer_phone' => '081234567890',
            'airwaybill_number' => 'BITESHIP-999',
            'status_unified' => UnifiedOrderStatus::Shipped->value,
            'status_raw' => 'dikirim',
            'gross_amount' => 250000,
            'net_payout' => 250000,
            'ordered_at' => now()->subDay(),
        ]);

        $session = WebChatSession::query()->create([
            'session_token' => 'tok-test-99',
            'visitor_name' => 'Andi Pratama',
            'visitor_email' => 'andi@example.com',
            'visitor_phone' => '081234567890',
            'mode' => WebChatSession::MODE_ADMIN,
            'needs_admin' => true,
            'last_message_at' => now(),
        ]);

        WebChatMessage::query()->create([
            'web_chat_session_id' => $session->id,
            'sender_type' => WebChatMessage::SENDER_VISITOR,
            'sender_name' => 'Andi Pratama',
            'body' => 'Kak, pesanan saya apakah sudah dikirim?',
        ]);

        $this->actingAs($staff)
            ->get('/web-chat?session='.$session->id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('web-chat/index')
                ->has('buyerOrders', 1)
                ->where('buyerOrders.0.order_number', 'JNS-WEB-99')
                ->where('buyerOrders.0.airwaybill_number', 'BITESHIP-999'));

        $this->actingAs($staff)
            ->postJson('/web-chat/'.$session->id.'/draft-ai')
            ->assertOk()
            ->assertJsonStructure(['ok', 'draft']);
    }

    public function test_asisten_junso_interactive_slash_commands_reply_with_real_data(): void
    {
        $owner = $this->createUser(UserRole::Owner, 'owner-notcmd@junso.id');
        $staff = $this->createUser(UserRole::Karyawan, 'staff-notcmd@junso.id');

        $groups = app(NotGroupService::class);
        $groups->ensure();
        $room = $groups->room(NotGroupService::DAILY);
        $this->assertNotNull($room);

        $sku = MasterSku::query()->create([
            'sku' => 'JUN-FW-01',
            'name' => 'Junso Facial Wash Precision',
            'product_name' => 'Junso Facial Wash Precision',
            'price' => 89000,
            'stock_on_hand' => 3,
            'safety_buffer' => 10,
            'is_sellable' => true,
            'is_active' => true,
        ]);

        $webCh = Channel::query()->create([
            'code' => ChannelCode::WebJunso->value,
            'name' => 'Website junso.id',
            'mode' => 'live',
            'is_active' => true,
        ]);

        ChannelListing::query()->create([
            'channel_id' => $webCh->id,
            'master_sku_id' => $sku->id,
            'external_product_id' => 'P1',
            'external_sku' => 'JUN-FW-01',
            'external_name' => 'Junso Facial Wash Precision',
            'channel_price' => 89000,
            'last_synced_stock' => 3,
            'is_active' => true,
        ]);

        // Karyawan runs /cekstok Facial Wash in Asisten Junso room
        $this->actingAs($staff)
            ->postJson("/tasks/{$room->id}/messages", ['message' => '/cekstok Facial Wash'])
            ->assertOk();

        $stockReply = DailyTaskMessage::query()
            ->where('daily_task_id', $room->id)
            ->where('message_type', 'status_update')
            ->latest('id')
            ->first();

        $this->assertNotNull($stockReply);
        $this->assertStringContainsString('Junso Facial Wash Precision', $stockReply->message);
        $this->assertStringContainsString('Web: 3', $stockReply->message);

        // Owner runs /ringkasan — must reply without exposing omzet in shared group
        $this->actingAs($owner)
            ->postJson("/tasks/{$room->id}/messages", ['message' => '/ringkasan'])
            ->assertOk();

        $summaryReply = DailyTaskMessage::query()
            ->where('daily_task_id', $room->id)
            ->where('message_type', 'status_update')
            ->latest('id')
            ->first();

        $this->assertNotNull($summaryReply);
        $this->assertStringContainsString('Ringkasan Operasional Hari Ini', $summaryReply->message);
        $this->assertStringContainsString('angka omzet tidak ditampilkan', $summaryReply->message);

        // /restock lists critical SKU
        $this->actingAs($staff)
            ->postJson("/tasks/{$room->id}/messages", ['message' => '/restock'])
            ->assertOk();

        $restockReply = DailyTaskMessage::query()
            ->where('daily_task_id', $room->id)
            ->where('message_type', 'status_update')
            ->latest('id')
            ->first();

        $this->assertNotNull($restockReply);
        $this->assertStringContainsString('JUN-FW-01', $restockReply->message);
    }
}
