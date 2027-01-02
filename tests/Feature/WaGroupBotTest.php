<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\CrmSetting;
use App\Models\User;
use App\Models\WaGroupMessage;
use App\Models\WaGroupSession;
use App\Services\WebChatBotService;
use App\Services\WhatsAppGroupBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WaGroupBotTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'rahasia_benar';

    private function configureBot(string $provider = 'fonnte'): void
    {
        CrmSetting::set('wa_group_enabled', true);
        CrmSetting::set('wa_group_provider', $provider);
        CrmSetting::set('wa_group_token', 'TEST_TOKEN');
        CrmSetting::set('wa_group_reply_mode', 'mention_or_question');
        CrmSetting::set('wa_group_webhook_secret', self::SECRET);
    }

    private function fonntePayload(string $message, string $jid = '1200000@g.us', array $extra = []): array
    {
        return $extra + [
            'device' => '628999000000',
            'sender' => $jid,
            'group' => 'Komunitas JUNSO',
            'member' => '628110001111',
            'name' => 'Sari',
            'message' => $message,
        ];
    }

    private function sendWebhook(array $payload)
    {
        return $this->postJson('/webhooks/wa?secret='.self::SECRET, $payload);
    }

    private function approvedGroup(): WaGroupSession
    {
        return WaGroupSession::query()->create([
            'provider' => 'fonnte',
            'group_jid' => '1200000@g.us',
            'group_name' => 'Komunitas JUNSO',
            'mode' => WaGroupSession::MODE_BOT,
            'is_allowed' => true,
        ]);
    }

    private function fakeAnswer(bool $suggestAdmin = false): void
    {
        $this->mock(WebChatBotService::class, function ($mock) use ($suggestAdmin): void {
            $mock->shouldReceive('answerQuestion')->andReturn([
                'reply' => 'Untuk kulit berjerawat coba Daily Face Cleanser, kak.',
                'in_scope' => true,
                'suggest_admin' => $suggestAdmin,
                'handoff_reason' => null,
                'products' => [],
                'engine' => 'uji',
            ]);
        });
    }

    public function test_grup_baru_menunggu_persetujuan_lalu_bot_menjawab_setelah_disetujui(): void
    {
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true], 200)]);
        $this->configureBot();
        User::factory()->create(['role' => UserRole::Owner->value]);

        $this->sendWebhook($this->fonntePayload('Halo, rekomendasi sabun untuk jerawat?'))
            ->assertOk()
            ->assertJson(['ok' => true]);

        $session = WaGroupSession::query()->where('group_jid', '1200000@g.us')->firstOrFail();
        $this->assertFalse($session->is_allowed);
        $this->assertSame('Komunitas JUNSO', $session->group_name);
        $this->assertSame(0, WaGroupMessage::query()->where('sender_type', 'bot')->count());
        $this->assertSame('group_not_approved', WaGroupMessage::query()->where('sender_type', 'member')->first()->meta['skipped'] ?? null);
        Http::assertNothingSent();
        $this->assertSame(2, ActivityEvent::query()->where('action', 'wa-group.new')->count());

        $session->update(['is_allowed' => true]);
        $this->sendWebhook($this->fonntePayload('Kalau untuk kulit kering cocoknya apa?'))->assertOk();

        $this->assertSame(1, WaGroupMessage::query()->where('sender_type', 'bot')->count());
        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.fonnte.com'));
    }

    public function test_webhook_tanpa_kunci_pengaman_di_crm_ditolak(): void
    {
        Http::fake();
        $this->configureBot();
        CrmSetting::set('wa_group_webhook_secret', '');

        $this->postJson('/webhooks/wa', $this->fonntePayload('Apa promo hari ini?'))->assertStatus(403);

        $this->assertSame(0, WaGroupSession::query()->count());
        Http::assertNothingSent();
    }

    public function test_webhook_secret_salah_ditolak(): void
    {
        $this->configureBot();

        $this->postJson('/webhooks/wa', $this->fonntePayload('Apa promo hari ini?'), ['X-Webhook-Secret' => 'salah'])
            ->assertStatus(401);

        $this->assertSame(0, WaGroupSession::query()->count());
    }

    public function test_bot_mati_tidak_memproses_pesan(): void
    {
        Http::fake();
        $this->configureBot();
        CrmSetting::set('wa_group_enabled', false);

        $this->sendWebhook($this->fonntePayload('Apakah ready stok?'))
            ->assertOk()
            ->assertJson(['skipped' => 'disabled']);

        $this->assertSame(0, WaGroupSession::query()->count());
    }

    public function test_pesan_yang_dikirim_ulang_gerbang_hanya_diproses_sekali(): void
    {
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true], 200)]);
        $this->configureBot();
        $this->approvedGroup();
        $this->fakeAnswer();

        $payload = $this->fonntePayload('Apa promo hari ini?', extra: ['inboxid' => 'MSG-777']);
        $this->sendWebhook($payload)->assertOk()->assertJson(['duplicate' => false]);
        $this->sendWebhook($payload)->assertOk()->assertJson(['duplicate' => true]);

        $this->assertSame(1, WaGroupMessage::query()->where('sender_type', 'member')->count());
        $this->assertSame(1, WaGroupMessage::query()->where('sender_type', 'bot')->count());
        Http::assertSentCount(1);
    }

    public function test_jeda_balasan_mencegah_bot_membanjiri_grup(): void
    {
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true], 200)]);
        $this->configureBot();
        $this->approvedGroup();
        $this->fakeAnswer();

        $this->sendWebhook($this->fonntePayload('Apa promo hari ini?'))->assertOk();
        $this->sendWebhook($this->fonntePayload('Berapa harga serum?', extra: ['member' => '628110002222', 'name' => 'Budi']))->assertOk();
        $this->sendWebhook($this->fonntePayload('Kapan restock toner?'))->assertOk();

        $this->assertSame(1, WaGroupMessage::query()->where('sender_type', 'bot')->count());
        $skips = WaGroupMessage::query()->where('sender_type', 'member')->orderBy('id')->get()->map(fn ($m) => $m->meta['skipped'] ?? null)->all();
        // Pertanyaan yang kena jeda grup atau jeda pengirim diantre, bukan dibuang.
        $this->assertSame([null, 'queued', 'queued'], $skips);
        $this->assertSame(2, WaGroupMessage::query()->whereNotNull('reply_due_at')->count());
    }

    public function test_obrolan_santai_tidak_disela_bot_tetapi_pertanyaan_tanpa_tanda_tanya_tetap_dijawab(): void
    {
        $bot = app(WhatsAppGroupBotService::class);

        foreach (['mantap kak produknya', 'bisa aja kakak ini', 'minta doanya ya semua', 'tolong ya guys', 'ok'] as $chat) {
            $this->assertFalse($bot->looksLikeQuestion($chat), $chat);
        }
        foreach (['kak, gimana cara pakai serum', 'Min berapa harga toner', 'ada yang tau jadwal live', 'Ini ready stok kah?'] as $question) {
            $this->assertTrue($bot->looksLikeQuestion($question), $question);
        }
    }

    public function test_pesan_dari_nomor_bot_sendiri_dicatat_sebagai_admin_dan_tidak_dibalas(): void
    {
        Http::fake();
        $this->configureBot();
        $this->approvedGroup();

        $this->sendWebhook($this->fonntePayload('Apa kabar semua? Promo dimulai jam 7 ya', extra: ['member' => '628999000000']))->assertOk();

        $this->assertSame(1, WaGroupMessage::query()->where('sender_type', 'admin')->where('sender_name', 'Admin lewat HP')->count());
        $this->assertSame(0, WaGroupMessage::query()->where('sender_type', 'bot')->count());
        Http::assertNothingSent();
    }

    public function test_bot_minta_bantuan_admin_membunyikan_lonceng_owner_dan_admin(): void
    {
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true], 200)]);
        $this->configureBot();
        $session = $this->approvedGroup();
        $this->fakeAnswer(suggestAdmin: true);

        $this->sendWebhook($this->fonntePayload('Pesanan saya belum sampai, gimana ya?'))->assertOk();

        $events = ActivityEvent::query()->where('action', 'wa-group.needs-admin')->get();
        $this->assertSame(['administrator', 'owner'], $events->pluck('target_role')->sort()->values()->all());
        $this->assertSame('/admin/wa-groups?session='.$session->id, $events->first()->link);
        $this->assertStringContainsString('Pesanan saya belum sampai', $events->first()->message);
    }

    public function test_owner_bisa_memantau_dan_menyetujui_tetapi_pengaturan_token_khusus_administrator(): void
    {
        $this->configureBot();
        $owner = User::factory()->create(['role' => UserRole::Owner->value]);
        $staff = User::factory()->create(['role' => UserRole::Karyawan->value]);
        $session = WaGroupSession::query()->create(['provider' => 'fonnte', 'group_jid' => '1300@g.us', 'mode' => 'bot', 'is_allowed' => false]);

        $this->actingAs($owner)->get('/admin/wa-groups')->assertOk();
        $this->actingAs($owner)->patch("/admin/wa-groups/{$session->id}", ['is_allowed' => true])->assertRedirect();
        $this->assertTrue($session->fresh()->is_allowed);
        $this->actingAs($owner)->post('/admin/wa-groups/config', ['wa_group_enabled' => false, 'wa_group_provider' => 'fonnte', 'wa_group_reply_mode' => 'all'])->assertForbidden();
        $this->actingAs($staff)->get('/admin/wa-groups')->assertForbidden();
    }

    public function test_bot_tidak_bisa_dinyalakan_tanpa_kunci_pengaman_webhook(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Administrator->value]);

        $this->actingAs($admin)
            ->from('/admin/wa-groups')
            ->post('/admin/wa-groups/config', ['wa_group_enabled' => true, 'wa_group_provider' => 'fonnte', 'wa_group_reply_mode' => 'mention_or_question', 'wa_group_token' => 'TOKEN'])
            ->assertSessionHasErrors('wa_group_webhook_secret');

        $this->assertNotTrue(filter_var(CrmSetting::get('wa_group_enabled'), FILTER_VALIDATE_BOOL));

        $this->actingAs($admin)
            ->post('/admin/wa-groups/config', ['wa_group_enabled' => true, 'wa_group_provider' => 'fonnte', 'wa_group_reply_mode' => 'mention_or_question', 'wa_group_webhook_secret' => 'kunci-baru'])
            ->assertSessionHasErrors('wa_group_webhook_secret');

        $this->actingAs($admin)
            ->post('/admin/wa-groups/config', ['wa_group_enabled' => true, 'wa_group_provider' => 'fonnte', 'wa_group_reply_mode' => 'mention_or_question', 'wa_group_webhook_secret' => str_repeat('a1', 16)])
            ->assertSessionHasNoErrors();
    }

    public function test_admin_bisa_balas_manual_ke_grup(): void
    {
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true], 200)]);
        $this->configureBot();
        $admin = User::factory()->create(['role' => UserRole::Administrator->value, 'name' => 'Admin Junso']);
        $session = $this->approvedGroup();

        $this->actingAs($admin)
            ->post("/admin/wa-groups/{$session->id}/reply", ['body' => 'Halo kak, dibantu Admin ya.'])
            ->assertRedirect();

        $this->assertSame(1, WaGroupMessage::query()->where('sender_type', 'admin')->count());
        $this->assertSame(WaGroupSession::MODE_ADMIN, $session->fresh()->mode);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.fonnte.com'));
        $this->assertDatabaseHas('activity_events', ['actor_id' => $admin->id, 'module' => 'Grup WA']);
    }

    public function test_admin_bisa_matikan_bot_untuk_satu_grup(): void
    {
        $this->configureBot();
        $admin = User::factory()->create(['role' => UserRole::Administrator->value]);
        $session = $this->approvedGroup();

        $this->actingAs($admin)
            ->patch("/admin/wa-groups/{$session->id}", ['mode' => 'off'])
            ->assertRedirect();

        $this->assertSame(WaGroupSession::MODE_OFF, $session->fresh()->mode);
    }
}
