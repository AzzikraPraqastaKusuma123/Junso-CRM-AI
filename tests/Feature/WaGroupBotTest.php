<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\CrmSetting;
use App\Models\User;
use App\Models\WaGroupMessage;
use App\Models\WaGroupSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WaGroupBotTest extends TestCase
{
    use RefreshDatabase;

    private function configureBot(string $provider = 'fonnte'): void
    {
        CrmSetting::set('wa_group_enabled', true);
        CrmSetting::set('wa_group_provider', $provider);
        CrmSetting::set('wa_group_token', 'TEST_TOKEN');
        CrmSetting::set('wa_group_reply_mode', 'mention_or_question');
    }

    private function fonntePayload(string $message, string $jid = '1200000@g.us'): array
    {
        return [
            'sender' => $jid,
            'group' => 'Komunitas JUNSO',
            'member' => '628110001111',
            'name' => 'Sari',
            'message' => $message,
        ];
    }

    public function test_pertanyaan_di_grup_memicu_balasan_bot(): void
    {
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true], 200)]);
        $this->configureBot();

        $this->postJson('/webhooks/wa', $this->fonntePayload('Halo, rekomendasi sabun untuk jerawat?'))
            ->assertOk()
            ->assertJson(['ok' => true]);

        $session = WaGroupSession::query()->where('group_jid', '1200000@g.us')->first();
        $this->assertNotNull($session);
        $this->assertSame('Komunitas JUNSO', $session->group_name);
        $this->assertSame(1, WaGroupMessage::query()->where('sender_type', 'member')->count());
        $this->assertSame(1, WaGroupMessage::query()->where('sender_type', 'bot')->count());

        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.fonnte.com'));
    }

    public function test_pesan_biasa_bukan_pertanyaan_tidak_dibalas(): void
    {
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true], 200)]);
        $this->configureBot();

        $this->postJson('/webhooks/wa', $this->fonntePayload('mantap kak produknya'))
            ->assertOk();

        $this->assertSame(1, WaGroupMessage::query()->where('sender_type', 'member')->count());
        $this->assertSame(0, WaGroupMessage::query()->where('sender_type', 'bot')->count());
        Http::assertNothingSent();
    }

    public function test_bot_mati_tidak_memproses_pesan(): void
    {
        Http::fake();
        CrmSetting::set('wa_group_enabled', false);
        CrmSetting::set('wa_group_provider', 'fonnte');
        CrmSetting::set('wa_group_token', 'TEST_TOKEN');

        $this->postJson('/webhooks/wa', $this->fonntePayload('Apakah ready stok?'))
            ->assertOk()
            ->assertJson(['skipped' => 'disabled']);

        $this->assertSame(0, WaGroupSession::query()->count());
    }

    public function test_webhook_secret_salah_ditolak(): void
    {
        $this->configureBot();
        CrmSetting::set('wa_group_webhook_secret', 'rahasia_benar');

        $this->postJson('/webhooks/wa', $this->fonntePayload('Apa promo hari ini?'), ['X-Webhook-Secret' => 'salah'])
            ->assertStatus(401);

        $this->assertSame(0, WaGroupSession::query()->count());
    }

    public function test_admin_bisa_balas_manual_ke_grup(): void
    {
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true], 200)]);
        $this->configureBot();
        $admin = User::factory()->create(['role' => UserRole::Administrator->value, 'name' => 'Admin Junso']);

        $session = WaGroupSession::query()->create([
            'provider' => 'fonnte',
            'group_jid' => '1200000@g.us',
            'group_name' => 'Komunitas JUNSO',
            'mode' => WaGroupSession::MODE_BOT,
            'is_allowed' => true,
        ]);

        $this->actingAs($admin)
            ->post("/admin/wa-groups/{$session->id}/reply", ['body' => 'Halo kak, dibantu Admin ya.'])
            ->assertRedirect();

        $this->assertSame(1, WaGroupMessage::query()->where('sender_type', 'admin')->count());
        $this->assertSame(WaGroupSession::MODE_ADMIN, $session->fresh()->mode);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.fonnte.com'));
    }

    public function test_admin_bisa_matikan_bot_untuk_satu_grup(): void
    {
        $this->configureBot();
        $admin = User::factory()->create(['role' => UserRole::Administrator->value]);
        $session = WaGroupSession::query()->create([
            'provider' => 'fonnte',
            'group_jid' => '1200000@g.us',
            'mode' => WaGroupSession::MODE_BOT,
            'is_allowed' => true,
        ]);

        $this->actingAs($admin)
            ->patch("/admin/wa-groups/{$session->id}", ['mode' => 'off'])
            ->assertRedirect();

        $this->assertSame(WaGroupSession::MODE_OFF, $session->fresh()->mode);
    }
}
