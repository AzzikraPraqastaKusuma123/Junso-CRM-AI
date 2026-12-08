<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\CrmSetting;
use App\Models\LiveSession;
use App\Services\LiveMonitorService;
use App\Services\OmnichannelSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class TikTokLiveFromOrdersTest extends TestCase
{
    use RefreshDatabase;

    private Channel $channel;

    /** @var list<array<string, mixed>> */
    private array $orders = [];

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        CrmSetting::set('tiktok_app_key', 'k_test');
        CrmSetting::set('tiktok_app_secret', 's_test');
        $this->channel = Channel::query()->create([
            'code' => ChannelCode::TikTok->value,
            'name' => 'TikTok Shop',
            'external_shop_id' => '749001122',
            'mode' => 'live',
            'credentials' => ['shop_cipher' => 'CIPHER'],
            'access_token' => 'tok',
            'token_expires_at' => now()->addDays(5),
            'is_active' => true,
        ]);

        Http::fake(function () {
            return Http::response(['code' => 0, 'data' => ['orders' => $this->orders, 'next_page_token' => '']]);
        });
    }

    private function order(string $id, string $roomId, int $minutesAgo): array
    {
        return [
            'id' => $id,
            'status' => 'AWAITING_SHIPMENT',
            'create_time' => now()->subMinutes($minutesAgo)->getTimestamp(),
            'payment' => ['total_amount' => '99000'],
            'recipient_address' => ['name' => 'Budi'],
            'line_items' => [['seller_sku' => 'JNS-1', 'product_name' => 'Kaos', 'sale_price' => '99000', 'quantity' => 1, 'room_id' => $roomId]],
        ];
    }

    public function test_new_order_from_live_room_marks_session_live_and_it_closes_after_orders_stop(): void
    {
        $this->orders = [$this->order('O-1', '7716016186005130002', 3)];
        app(OmnichannelSyncService::class)->syncOrders($this->channel, now()->subMinutes(30));

        $session = LiveSession::query()->where('external_id', '7716016186005130002')->firstOrFail();
        $this->assertTrue($session->is_live);
        $this->assertNull($session->ended_at);
        $this->assertSame('api', $session->source);
        $this->assertNotNull($session->order_signal_at);

        // Sinkron Analytics menyebut sesi ini sudah selesai, tapi pesanan masih baru: tetap LIVE.
        $this->assertTrue(LiveMonitorService::hasFreshOrderSignal($session));

        // Pesanan berhenti > 30 menit dan TikTok tidak lagi melihatnya: ditutup otomatis.
        $this->travel(40)->minutes();
        $closed = app(LiveMonitorService::class)->closeStale();
        $this->assertSame(1, $closed);
        $session->refresh();
        $this->assertFalse($session->is_live);
        $this->assertEquals($session->order_signal_at, $session->ended_at);
    }

    public function test_old_orders_or_orders_before_recorded_end_do_not_reopen_live(): void
    {
        $ended = LiveSession::query()->create([
            'platform' => 'tiktok',
            'external_id' => '7675260800245025556',
            'host_name' => 'junsoofficial',
            'started_at' => now()->subHours(2),
            'ended_at' => now()->subMinutes(5),
            'is_live' => false,
            'source' => 'api',
        ]);

        $this->orders = [
            $this->order('O-2', '7675260800245025556', 10), // sebelum jam selesai tercatat
            $this->order('O-3', '7600000000000000001', 120), // terlalu lama
        ];
        app(OmnichannelSyncService::class)->syncOrders($this->channel, now()->subHours(3));

        $this->assertFalse($ended->fresh()->is_live);
        $this->assertFalse(LiveSession::query()->where('external_id', '7600000000000000001')->exists());
    }
}
