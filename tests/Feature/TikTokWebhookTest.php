<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\CrmSetting;
use App\Models\OmnichannelOrder;
use App\Models\SyncLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TikTokWebhookTest extends TestCase
{
    use RefreshDatabase;

    private int $orderSearchCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();

        CrmSetting::set('tiktok_app_key', 'app_key_live');
        CrmSetting::set('tiktok_app_secret', 'app_secret_live');
        CrmSetting::set('tiktok_env', 'production');

        Channel::query()->create([
            'code' => ChannelCode::TikTok->value,
            'name' => 'TikTok Shop',
            'external_shop_id' => '749001122',
            'mode' => 'live',
            'credentials' => ['shop_cipher' => 'CIPHER_JUNSO_01'],
            'access_token' => 'tts_access_valid',
            'refresh_token' => 'tts_refresh_valid',
            'token_expires_at' => now()->addDays(5),
            'is_active' => true,
        ]);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/order/202309/orders/search')) {
                $this->orderSearchCalls++;

                return Http::response(['code' => 0, 'data' => [
                    'orders' => [[
                        'id' => 'ORD-777',
                        'status' => 'AWAITING_SHIPMENT',
                        'create_time' => now()->getTimestamp(),
                        'payment' => ['total_amount' => '150000'],
                        'recipient_address' => ['name' => 'Budi'],
                        'line_items' => [['seller_sku' => 'JNS-1', 'product_name' => 'Kaos', 'sale_price' => '150000', 'quantity' => 1]],
                    ]],
                    'next_page_token' => '',
                ]]);
            }
            if (str_contains($request->url(), '/event/202309/webhooks')) {
                return $request->method() === 'PUT'
                    ? Http::response(['code' => 0, 'message' => 'Success'])
                    : Http::response(['code' => 0, 'data' => ['webhooks' => [
                        ['event_type' => 'ORDER_STATUS_CHANGE', 'address' => 'https://crm.junso.id/webhooks/tiktok'],
                    ]]]);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sendWebhook(array $payload): TestResponse
    {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES);

        return $this->call('POST', '/webhooks/tiktok', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => hash_hmac('sha256', 'app_key_live'.$body, 'app_secret_live'),
        ], $body);
    }

    public function test_order_event_pulls_orders_once_even_when_tiktok_retries(): void
    {
        $payload = [
            'type' => 1,
            'tts_notification_id' => 'notif-001',
            'shop_id' => '749001122',
            'timestamp' => now()->getTimestamp(),
            'data' => ['order_id' => 'ORD-777', 'order_status' => 'AWAITING_SHIPMENT'],
        ];

        $this->sendWebhook($payload)->assertOk()->assertJson(['ok' => true, 'event' => '1']);
        $this->assertSame(1, $this->orderSearchCalls);
        $this->assertTrue(OmnichannelOrder::query()->where('external_order_id', 'ORD-777')->exists());

        // Pengiriman ulang notifikasi yang sama tidak diproses dua kali.
        $this->sendWebhook($payload)->assertOk()->assertJson(['duplicate' => true]);
        $this->assertSame(1, $this->orderSearchCalls);
        $this->assertSame(1, SyncLog::query()->where('topic', 'webhook.tiktok.1')->count());

        // Event pembatalan (11) juga menarik pesanan.
        $this->sendWebhook(['type' => 11, 'tts_notification_id' => 'notif-002', 'shop_id' => '749001122', 'data' => ['order_id' => 'ORD-777']])->assertOk();
        $this->assertSame(2, $this->orderSearchCalls);
    }

    public function test_webhook_for_another_shop_is_ignored(): void
    {
        $this->sendWebhook([
            'type' => 1,
            'tts_notification_id' => 'notif-x',
            'shop_id' => '999999',
            'data' => ['order_id' => 'ORD-OTHER'],
        ])->assertOk()->assertJson(['ignored' => 'shop_mismatch']);

        $this->assertSame(0, $this->orderSearchCalls);
        $this->assertDatabaseHas('sync_logs', ['topic' => 'webhook.tiktok.1', 'status' => 'skipped']);
    }

    public function test_message_events_are_logged_without_pulling_data(): void
    {
        $this->sendWebhook(['type' => 14, 'tts_notification_id' => 'notif-m', 'shop_id' => '749001122', 'data' => []])->assertOk();

        $this->assertSame(0, $this->orderSearchCalls);
        $this->assertDatabaseHas('sync_logs', ['topic' => 'webhook.tiktok.14', 'status' => 'success']);
    }

    public function test_webhook_command_lists_and_registers_topics_only_on_https(): void
    {
        $this->artisan('crm:tiktok-webhooks')
            ->expectsOutputToContain('https://crm.junso.id/webhooks/tiktok')
            ->assertExitCode(0);

        $this->artisan('crm:tiktok-webhooks --register --url=http://127.0.0.1:8000/webhooks/tiktok')
            ->assertExitCode(1);

        $this->artisan('crm:tiktok-webhooks --register --url=https://crm.junso.id/webhooks/tiktok')
            ->expectsOutputToContain('[OK] ORDER_STATUS_CHANGE')
            ->assertExitCode(0);

        Http::assertSent(fn (Request $r): bool => $r->method() === 'PUT'
            && str_contains($r->url(), '/event/202309/webhooks')
            && $r['event_type'] === 'SELLER_DEAUTHORIZATION');
    }
}
