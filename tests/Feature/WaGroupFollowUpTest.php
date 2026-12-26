<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\CrmSetting;
use App\Models\User;
use App\Models\WaGroupAnnouncement;
use App\Models\WaGroupMessage;
use App\Models\WaGroupSession;
use App\Services\WaGateway\FonnteGateway;
use App\Services\WaGateway\WablasGateway;
use App\Services\WaGroupCommunityService;
use App\Services\WaGroupFollowUpService;
use App\Services\WaGroupSendGuard;
use App\Services\WaGroupStaff;
use App\Services\WebChatBotService;
use App\Services\WhatsAppGroupBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Bot grup WA tahap 1 sampai 4: mode uji, nomor tersembunyi, antrean, Butuh Admin,
 * kembali ke mode bot, CS Karyawan, sapaan nama, pertanyaan belanja, lampiran, dan anti blokir.
 */
class WaGroupFollowUpTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'rahasia_benar';

    protected function setUp(): void
    {
        parent::setUp();
        CrmSetting::set('wa_group_enabled', true);
        CrmSetting::set('wa_group_provider', 'fonnte');
        CrmSetting::set('wa_group_token', 'TEST_TOKEN');
        CrmSetting::set('wa_group_reply_mode', 'mention_or_question');
        CrmSetting::set('wa_group_webhook_secret', self::SECRET);
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true], 200)]);
    }

    private function payload(string $message, array $extra = []): array
    {
        return $extra + [
            'device' => '628999000000',
            'sender' => '1200000@g.us',
            'group' => 'Komunitas JUNSO',
            'member' => '628110001111',
            'name' => 'sari wulandari',
            'message' => $message,
        ];
    }

    private function webhook(array $payload)
    {
        return $this->postJson('/webhooks/wa?secret='.self::SECRET, $payload);
    }

    private function group(): WaGroupSession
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
                'reply' => 'Serum tersedia, kak.',
                'in_scope' => true,
                'suggest_admin' => $suggestAdmin,
                'handoff_reason' => null,
                'products' => [],
                'engine' => 'uji',
            ]);
        });
    }

    // ---------------------------------------------------------------- Tahap 1

    public function test_mode_uji_merekam_pesan_tanpa_membalas(): void
    {
        $this->group();
        $this->fakeAnswer();
        CrmSetting::set(WhatsAppGroupBotService::LISTEN_ONLY_SETTING, '1');

        $this->webhook($this->payload('Apa promo hari ini?'))->assertOk();

        $this->assertSame(1, WaGroupMessage::query()->where('sender_type', 'member')->count());
        $this->assertSame(0, WaGroupMessage::query()->where('sender_type', 'bot')->count());
        $this->assertSame('listen_only', WaGroupMessage::query()->first()->meta['skipped']);
        Http::assertNothingSent();
    }

    public function test_cekpesanan_dengan_nomor_tersembunyi_mengarahkan_ke_chat_pribadi(): void
    {
        $this->group();

        $this->webhook($this->payload('#cekpesanan', ['member' => '123456789012345@lid']))->assertOk();

        $bot = WaGroupMessage::query()->where('sender_type', 'bot')->first();
        $this->assertNotNull($bot);
        $this->assertStringContainsString('tersembunyi', $bot->body);
        $this->assertStringContainsString('CEK', $bot->body);
        // Hanya satu kiriman ke grup, tidak ada kiriman pribadi ke kode LID.
        Http::assertSentCount(1);
        Http::assertSent(fn ($req) => $req['target'] === '1200000@g.us');
    }

    public function test_chat_pribadi_cek_dijawab_lewat_chat_pribadi_tanpa_disimpan(): void
    {
        $this->webhook(['device' => '628999000000', 'sender' => '628110001111', 'name' => 'Sari', 'message' => 'CEK', 'inboxid' => 'PM-1'])
            ->assertOk()
            ->assertJson(['private' => 'sent']);

        Http::assertSent(fn ($req) => $req['target'] === '628110001111');
        $this->assertSame(0, WaGroupMessage::query()->count());

        // Chat pribadi selain CEK diabaikan.
        $this->webhook(['sender' => '628110001111', 'message' => 'halo kak'])->assertJson(['private' => 'ignored']);
    }

    public function test_nomor_tersembunyi_dikenali(): void
    {
        $this->assertTrue(WaGroupCommunityService::isHiddenNumber('123456789012345@lid'));
        $this->assertTrue(WaGroupCommunityService::isHiddenNumber(''));
        $this->assertTrue(WaGroupCommunityService::isHiddenNumber('1234567890123456789'));
        $this->assertFalse(WaGroupCommunityService::isHiddenNumber('628110001111'));
    }

    // ---------------------------------------------------------------- Tahap 2

    public function test_pertanyaan_yang_antre_dijawab_setelah_jeda_selesai(): void
    {
        $this->group();
        $this->fakeAnswer();

        $this->webhook($this->payload('Apa promo hari ini?'))->assertOk();
        $this->webhook($this->payload('Berapa harga serum?', ['member' => '628110002222', 'name' => 'Budi']))->assertOk();
        $this->assertSame(1, WaGroupMessage::query()->where('sender_type', 'bot')->count());

        $this->travel(25)->seconds();
        $result = app(WaGroupFollowUpService::class)->processQueue();

        $this->assertSame(1, $result['answered']);
        $this->assertSame(2, WaGroupMessage::query()->where('sender_type', 'bot')->count());
        $this->assertSame(0, WaGroupMessage::query()->whereNotNull('reply_due_at')->count());
    }

    public function test_antrean_yang_terlalu_lama_dioper_ke_admin(): void
    {
        $session = $this->group();
        $msg = $session->messages()->create([
            'sender_type' => 'member', 'sender_name' => 'Budi', 'sender_phone' => '628110002222',
            'body' => 'Ready toner?', 'meta' => ['skipped' => 'queued'], 'reply_due_at' => now()->subMinute(),
        ]);
        $msg->forceFill(['created_at' => now()->subMinutes(20)])->save();

        $result = app(WaGroupFollowUpService::class)->processQueue();

        $this->assertSame(1, $result['escalated']);
        $this->assertSame('open', $msg->fresh()->needs_admin_status);
        $this->assertSame('queue_expired', $msg->fresh()->needs_admin_reason);
    }

    public function test_butuh_admin_diingatkan_bertingkat_lalu_selesai_saat_admin_membalas(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Owner->value]);
        $this->group();
        $this->fakeAnswer(suggestAdmin: true);

        $this->webhook($this->payload('Kak saya mau refund gimana?'))->assertOk();
        $question = WaGroupMessage::query()->where('sender_type', 'member')->first();
        $this->assertSame('open', $question->needs_admin_status);
        $this->assertSame('bot_asked', $question->needs_admin_reason);

        $follow = app(WaGroupFollowUpService::class);
        $this->travel(11)->minutes();
        $this->assertSame(1, $follow->remindOpen());
        $this->travel(20)->minutes();
        $this->assertSame(1, $follow->remindOpen());
        $this->assertSame(0, $follow->remindOpen());
        $this->assertSame(2, $question->fresh()->needs_admin_reminded);
        $this->assertTrue(ActivityEvent::query()->where('action', 'wa-group.needs-admin-reminder')->exists());

        $this->actingAs($owner)->post('/admin/wa-groups/'.$question->wa_group_session_id.'/reply', ['body' => 'Halo kak, kami bantu ya'])->assertRedirect();
        $this->assertSame('handled', $question->fresh()->needs_admin_status);
        $this->assertSame($owner->id, $question->fresh()->handled_by);
    }

    public function test_grup_kembali_ke_mode_bot_setelah_admin_diam_30_menit(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Owner->value]);
        $session = $this->group();

        $this->actingAs($owner)->post("/admin/wa-groups/{$session->id}/reply", ['body' => 'Halo semua'])->assertRedirect();
        $session->refresh();
        $this->assertSame('admin', $session->mode);
        $this->assertTrue($session->auto_admin);

        $follow = app(WaGroupFollowUpService::class);
        $this->travel(10)->minutes();
        $this->assertSame(0, $follow->returnIdleGroupsToBot());
        $this->travel(25)->minutes();
        $this->assertSame(1, $follow->returnIdleGroupsToBot());
        $this->assertSame('bot', $session->fresh()->mode);
        $this->assertTrue(WaGroupMessage::query()->where('sender_type', 'system')->exists());
    }

    public function test_mode_admin_pilihan_manual_tidak_kembali_otomatis(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Owner->value]);
        $session = $this->group();
        $this->actingAs($owner)->post("/admin/wa-groups/{$session->id}/reply", ['body' => 'Halo'])->assertRedirect();
        $this->actingAs($owner)->patch("/admin/wa-groups/{$session->id}", ['mode' => 'admin'])->assertRedirect();

        $this->travel(40)->minutes();
        $this->assertSame(0, app(WaGroupFollowUpService::class)->returnIdleGroupsToBot());
        $this->assertSame('admin', $session->fresh()->mode);
    }

    public function test_karyawan_cs_boleh_membalas_tetapi_tidak_boleh_mengatur(): void
    {
        $cs = User::factory()->create(['role' => UserRole::Karyawan->value]);
        $other = User::factory()->create(['role' => UserRole::Karyawan->value]);
        CrmSetting::set(WaGroupStaff::CS_SETTING, json_encode([$cs->id]));
        $session = $this->group();
        $q = $session->messages()->create(['sender_type' => 'member', 'sender_name' => 'Budi', 'body' => 'Halo?', 'needs_admin_status' => 'open', 'needs_admin_at' => now()]);

        $this->actingAs($other)->get('/admin/wa-groups')->assertForbidden();
        $this->actingAs($other)->get('/admin/wa-groups/notifications')->assertForbidden();

        $this->actingAs($cs)->get('/admin/wa-groups')->assertOk()
            ->assertInertia(fn ($page) => $page->where('access.can_manage', false)->where('setup', null)->has('needsAdmin', 1));
        $this->actingAs($cs)->getJson('/admin/wa-groups/notifications')->assertOk();
        $this->actingAs($cs)->post("/admin/wa-groups/{$session->id}/reply", ['body' => 'Siap kak'])->assertRedirect();
        $this->actingAs($cs)->post("/admin/wa-groups/messages/{$q->id}/handled")->assertRedirect();
        $this->assertSame('handled', $q->fresh()->needs_admin_status);

        $this->actingAs($cs)->patch("/admin/wa-groups/{$session->id}", ['is_allowed' => false])->assertForbidden();
        $this->actingAs($cs)->post('/admin/wa-groups/announcements', ['body' => 'x', 'send_at' => now()->addDay()->format('Y-m-d\TH:i')])->assertForbidden();
        $this->actingAs($cs)->post('/admin/wa-groups/config', [])->assertForbidden();
        // Pusat Pengetahuan tetap khusus Owner dan Administrator.
        $this->actingAs($cs)->get('/pengetahuan')->assertForbidden();
    }

    public function test_cs_ikut_menerima_lonceng_butuh_admin(): void
    {
        $cs = User::factory()->create(['role' => UserRole::Karyawan->value]);
        CrmSetting::set(WaGroupStaff::CS_SETTING, json_encode([$cs->id]));
        $this->group();
        $this->fakeAnswer(suggestAdmin: true);

        $this->webhook($this->payload('Kak saya mau komplain?'))->assertOk();

        $this->assertTrue(ActivityEvent::query()->where('target_user_id', $cs->id)->where('action', 'wa-group.needs-admin')->exists());
    }

    public function test_administrator_menyimpan_mode_uji_batas_harian_dan_cs(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Administrator->value]);
        $cs = User::factory()->create(['role' => UserRole::Karyawan->value]);
        $owner = User::factory()->create(['role' => UserRole::Owner->value]);

        $this->actingAs($admin)->post('/admin/wa-groups/config', [
            'wa_group_enabled' => true,
            'wa_group_provider' => 'fonnte',
            'wa_group_reply_mode' => 'mention_or_question',
            'wa_group_listen_only' => true,
            'wa_group_daily_limit' => 150,
            'wa_group_cs_user_ids' => [$cs->id, $owner->id],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertTrue(WhatsAppGroupBotService::listenOnly());
        $this->assertSame(150, WaGroupSendGuard::dailyLimit());
        // Hanya Karyawan yang bisa jadi CS grup.
        $this->assertSame([$cs->id], WaGroupStaff::csUserIds());
    }

    // ---------------------------------------------------------------- Tahap 3

    public function test_jawaban_menyapa_nama_penanya(): void
    {
        $this->group();
        $this->fakeAnswer();

        $this->webhook($this->payload('Apa promo hari ini?'))->assertOk();

        $this->assertStringStartsWith('Kak Sari, ', WaGroupMessage::query()->where('sender_type', 'bot')->first()->body);
    }

    public function test_pertanyaan_belanja_tanpa_tanda_tanya_dikenali(): void
    {
        $bot = app(WhatsAppGroupBotService::class);
        foreach (['harga serum kak', 'ready?', 'berapaan kak', 'stok toner masih ada', 'ongkir ke bandung'] as $q) {
            $this->assertTrue($bot->looksLikeQuestion($q), $q);
        }
        foreach (['mantap kak produknya', 'ok', 'siap kak makasih'] as $chat) {
            $this->assertFalse($bot->looksLikeQuestion($chat), $chat);
        }
    }

    public function test_foto_dibalas_sopan_dan_dioper_ke_admin_stiker_diabaikan(): void
    {
        $this->group();
        $this->fakeAnswer();

        $this->webhook($this->payload('', ['url' => 'https://cdn.fonnte.com/a/foto.jpg', 'extension' => 'jpg', 'inboxid' => 'F1']))->assertOk();

        $member = WaGroupMessage::query()->where('sender_type', 'member')->first();
        $this->assertSame('image', $member->media_type);
        $this->assertSame('[Foto]', $member->body);
        $this->assertSame('open', $member->needs_admin_status);
        $this->assertSame('media', $member->needs_admin_reason);
        $reply = WaGroupMessage::query()->where('sender_type', 'bot')->first();
        $this->assertStringContainsString('foto sudah kami terima', $reply->body);

        $this->webhook($this->payload('', ['url' => 'https://cdn.fonnte.com/a/s.webp', 'extension' => 'webp', 'member' => '628110003333', 'inboxid' => 'S1']))->assertOk();
        $this->assertSame(1, WaGroupMessage::query()->where('sender_type', 'bot')->count());
    }

    public function test_adaptor_mengenali_voice_note_dan_chat_pribadi(): void
    {
        $f = new FonnteGateway('');
        $this->assertSame('audio', $f->parseInbound(['sender' => '1@g.us', 'group' => 'G', 'member' => '62811', 'message' => '', 'filename' => 'vn.ogg'])['media_type']);
        $this->assertNull($f->parsePrivate(['sender' => '1@g.us', 'group' => 'G', 'message' => 'CEK']));
        $this->assertSame('628110001111', $f->parsePrivate(['sender' => '628110001111', 'message' => 'CEK'])['sender_phone']);

        $w = new WablasGateway('', 'https://solo.wablas.com');
        $this->assertSame('image', $w->parseInbound(['isGroup' => true, 'phone' => '1@g.us', 'message' => 'ini cocok?', 'messageType' => 'image'])['media_type']);
        $this->assertNull($w->parsePrivate(['isGroup' => true, 'phone' => '1@g.us', 'message' => 'CEK']));
    }

    // ---------------------------------------------------------------- Tahap 4

    public function test_batas_harian_menahan_balasan_otomatis_dan_memperingatkan(): void
    {
        User::factory()->create(['role' => UserRole::Owner->value]);
        $session = $this->group();
        $this->fakeAnswer();
        CrmSetting::set(WaGroupSendGuard::SETTING, '20');
        for ($i = 0; $i < 20; $i++) {
            $session->messages()->create(['sender_type' => 'bot', 'sender_name' => 'Bot JUNSO', 'body' => "b{$i}"]);
        }

        $this->webhook($this->payload('Apa promo hari ini?'))->assertOk();

        $this->assertSame(20, WaGroupMessage::query()->where('sender_type', 'bot')->count());
        $q = WaGroupMessage::query()->where('sender_type', 'member')->first();
        $this->assertSame('daily_limit', $q->needs_admin_reason);
        Http::assertNothingSent();
    }

    public function test_peringatan_saat_mendekati_batas_harian(): void
    {
        User::factory()->create(['role' => UserRole::Owner->value]);
        $session = $this->group();
        CrmSetting::set(WaGroupSendGuard::SETTING, '20');
        for ($i = 0; $i < 16; $i++) {
            $session->messages()->create(['sender_type' => 'bot', 'sender_name' => 'Bot JUNSO', 'body' => "b{$i}"]);
        }

        app(WaGroupSendGuard::class)->afterSend();
        app(WaGroupSendGuard::class)->afterSend();

        $this->assertSame(1, ActivityEvent::query()->where('action', 'wa-group.limit-warn')->where('target_role', 'owner')->count());
    }

    public function test_pengumuman_ke_banyak_grup_diberi_jeda_acak(): void
    {
        Sleep::fake();
        $this->group();
        WaGroupSession::query()->create(['provider' => 'fonnte', 'group_jid' => '1300000@g.us', 'group_name' => 'Grup Dua', 'mode' => 'bot', 'is_allowed' => true]);
        WaGroupSession::query()->create(['provider' => 'fonnte', 'group_jid' => '1400000@g.us', 'group_name' => 'Grup Tiga', 'mode' => 'bot', 'is_allowed' => true]);
        WaGroupAnnouncement::query()->create(['body' => 'LIVE malam ini', 'send_at' => now()->subMinute(), 'status' => WaGroupAnnouncement::STATUS_SCHEDULED]);

        app(WaGroupCommunityService::class)->sendDueAnnouncements();

        Http::assertSentCount(3);
        Sleep::assertSleptTimes(2);
        Sleep::assertSlept(fn ($d) => $d->totalSeconds >= WaGroupCommunityService::ANNOUNCE_PAUSE_MIN && $d->totalSeconds <= WaGroupCommunityService::ANNOUNCE_PAUSE_MAX, 2);
    }
}
