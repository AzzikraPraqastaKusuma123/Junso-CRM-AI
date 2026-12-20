<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\CrmSetting;
use App\Models\MasterSku;
use App\Models\User;
use App\Models\WebChatSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class WebChatBotTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'junso_test_bridge_secret_123';

    private function signedPost(string $path, array $payload): TestResponse
    {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $ts = (string) time();
        $sig = hash_hmac('sha256', $ts.'.POST.'.$path.'.'.$body, self::SECRET);

        return $this->call('POST', $path, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_BRIDGE_TIMESTAMP' => $ts,
            'HTTP_X_BRIDGE_SIGNATURE' => $sig,
        ], $body);
    }

    private function signedGet(string $path, array $query = []): TestResponse
    {
        $ts = (string) time();
        $sig = hash_hmac('sha256', $ts.'.GET.'.$path.'.', self::SECRET);
        $url = $path.($query !== [] ? '?'.http_build_query($query) : '');

        return $this->getJson($url, [
            'X-Bridge-Timestamp' => $ts,
            'X-Bridge-Signature' => $sig,
        ]);
    }

    public function test_bridge_rejects_missing_or_invalid_hmac_signature(): void
    {
        CrmSetting::set('junso_bridge_secret', self::SECRET);

        $this->postJson('/webhooks/junso/chat/session', [])
            ->assertUnauthorized();

        $this->postJson('/webhooks/junso/chat/session', [], [
            'X-Bridge-Timestamp' => (string) time(),
            'X-Bridge-Signature' => 'invalid_signature',
        ])->assertUnauthorized();
    }

    public function test_bot_answers_product_questions_and_escalates_out_of_context_to_crm_admin(): void
    {
        CrmSetting::set('junso_bridge_secret', self::SECRET);

        $web = Channel::query()->create([
            'code' => ChannelCode::WebJunso->value,
            'name' => 'Website junso.id',
            'mode' => 'live',
            'is_active' => true,
        ]);

        $sku = MasterSku::query()->create([
            'sku' => 'JNS-ACNE-20',
            'name' => 'Junso Acne Spot Treatment 20g',
            'product_name' => 'Junso Acne Spot Treatment',
            'price' => 89000,
            'stock_on_hand' => 45,
            'safety_buffer' => 5,
            'is_sellable' => true,
            'is_active' => true,
        ]);

        ChannelListing::query()->create([
            'channel_id' => $web->id,
            'master_sku_id' => $sku->id,
            'external_product_id' => '101',
            'external_variant_id' => '201',
            'external_sku' => 'JNS-ACNE-20',
            'channel_price' => 89000,
            'promo_price' => 75000,
        ]);

        // 1. Mulai sesi chat dari junso.id
        $start = $this->signedPost('/webhooks/junso/chat/session', [
            'page_url' => 'https://junso.id/shop',
        ]);
        $start->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('session.mode', 'bot');

        $token = (string) $start->json('session.session_token');
        $this->assertNotEmpty($token);

        // 2. Pengunjung tanya produk jerawat -> Bot jawab pakai data katalog riil
        $prodRes = $this->signedPost('/webhooks/junso/chat/message', [
            'session_token' => $token,
            'body' => 'Kak ada produk buat jerawat yang ready?',
        ]);
        $prodRes->assertOk()
            ->assertJsonPath('bot_message.meta.in_scope', true)
            ->assertJsonPath('bot_message.meta.suggest_admin', false)
            ->assertJsonPath('bot_message.meta.products.0.sku', 'JNS-ACNE-20')
            ->assertJsonPath('bot_message.meta.products.0.promo_price', 75000);

        // 3. Pengunjung tanya di luar konteks -> Bot sarankan Hubungi Admin
        $outRes = $this->signedPost('/webhooks/junso/chat/message', [
            'session_token' => $token,
            'body' => 'Bagaimana cara mengajukan komplain barang pecah?',
        ]);
        $outRes->assertOk()
            ->assertJsonPath('bot_message.meta.in_scope', false)
            ->assertJsonPath('bot_message.meta.suggest_admin', true);

        // 4. Pengunjung klik Hubungi Admin -> dialihkan ke Dashboard CRM & kirim notifikasi
        $handoff = $this->signedPost('/webhooks/junso/chat/handoff', [
            'session_token' => $token,
            'visitor_name' => 'Budi Santoso',
            'visitor_phone' => '081234567890',
            'reason' => 'Komplain paket pecah',
        ]);
        $handoff->assertOk()
            ->assertJsonPath('session.mode', 'admin')
            ->assertJsonPath('session.needs_admin', true);

        $session = WebChatSession::query()->where('session_token', $token)->firstOrFail();
        $this->assertSame(3, ActivityEvent::query()->where('action', "web_chat.handoff.{$session->id}")->count());

        // 5. Pesan lanjutan dari pengunjung saat mode Admin tidak disela Bot
        $followUp = $this->signedPost('/webhooks/junso/chat/message', [
            'session_token' => $token,
            'body' => 'Ini nomor pesanan saya #JNS-8899',
        ]);
        $followUp->assertOk()
            ->assertJsonPath('bot_message', null);

        $lastIdBeforeAdmin = (int) $followUp->json('visitor_message.id');

        // 6. Admin membuka Inbox /web-chat di Dashboard CRM dan membalas
        $admin = User::factory()->create(['role' => UserRole::Administrator->value, 'name' => 'Admin Junso']);
        $this->actingAs($admin)
            ->get("/web-chat?session={$session->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('web-chat/index')
                ->where('activeSession.id', $session->id)
                ->where('activeSession.visitor_name', 'Budi Santoso')
            );

        $this->actingAs($admin)
            ->post("/web-chat/{$session->id}/reply", [
                'body' => 'Halo Pak Budi, kami bantu ganti unit barunya hari ini ya.',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        // 7. Widget di junso.id polling pesan baru dan langsung menerima balasan Admin CRM
        $poll = $this->signedGet('/webhooks/junso/chat/messages', [
            'session_token' => $token,
            'after_id' => $lastIdBeforeAdmin,
        ]);
        $poll->assertOk()
            ->assertJsonPath('messages.0.sender_type', 'admin')
            ->assertJsonPath('messages.0.body', 'Halo Pak Budi, kami bantu ganti unit barunya hari ini ya.');

        // 8. Admin kembalikan ke Bot & tandai selesai
        $this->actingAs($admin)->post("/web-chat/{$session->id}/resume-bot")->assertRedirect();
        $this->assertSame(WebChatSession::MODE_BOT, $session->fresh()->mode);

        $this->actingAs($admin)->post("/web-chat/{$session->id}/close")->assertRedirect();
        $this->assertSame(WebChatSession::MODE_CLOSED, $session->fresh()->mode);
    }
}
