<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\AiTokenUsage;
use App\Models\Channel;
use App\Models\CrmCustomer;
use App\Models\CrmSetting;
use App\Models\OmnichannelOrder;
use App\Models\User;
use App\Models\WaGroupMessage;
use App\Models\WaGroupSession;
use App\Services\Assistant\GeminiAssistant;
use App\Services\WaGroupCommunityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/** Tahap 4: penjaga tautan, #cekpesanan lewat chat pribadi, penanda anggota, mesin AI per tugas. */
class WaGroupSafetyAndAiEngineTest extends TestCase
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
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true])]);

        WaGroupSession::query()->create([
            'provider' => 'fonnte',
            'group_jid' => '1200000@g.us',
            'group_name' => 'Komunitas JUNSO',
            'mode' => WaGroupSession::MODE_BOT,
            'is_allowed' => true,
        ]);
    }

    private function send(string $message, string $member = '628110001111', array $extra = [])
    {
        return $this->postJson('/webhooks/wa?secret='.self::SECRET, $extra + [
            'device' => '628999000000',
            'sender' => '1200000@g.us',
            'group' => 'Komunitas JUNSO',
            'member' => $member,
            'name' => 'Sari',
            'message' => $message,
        ]);
    }

    private function customerWithOrder(): CrmCustomer
    {
        $customer = CrmCustomer::query()->create([
            'name' => 'Sari Pelanggan',
            'phone_normalized' => '628110001111',
            'member_no' => 'SC-0042',
            'membership_status' => 'active',
        ]);
        $channel = Channel::query()->create(['code' => 'web_junso', 'name' => 'Website', 'mode' => 'live', 'is_active' => true]);
        OmnichannelOrder::query()->create([
            'channel_id' => $channel->id,
            'crm_customer_id' => $customer->id,
            'external_order_id' => 'JNS-900',
            'order_number' => 'JNS-900',
            'status_unified' => 'shipped',
            'status_raw' => 'SHIPPED',
            'subtotal' => 150000,
            'gross_amount' => 150000,
            'net_payout' => 150000,
            'buyer_name' => 'Sari',
            'airwaybill_number' => 'AWB777',
            'ordered_at' => now()->subDay(),
        ]);

        return $customer;
    }

    public function test_links_are_flagged_not_answered_and_admin_is_told_once(): void
    {
        $this->send('Kak cek promo murah di https://tokolain.xyz/promo ya?', '628110001111', ['inboxid' => 'L1'])->assertOk();
        $this->send('Join grup ini chat.whatsapp.com/abc dong', '628110002222', ['inboxid' => 'L2'])->assertOk();

        $flagged = WaGroupMessage::query()->where('sender_type', 'member')->get();
        $this->assertCount(2, $flagged);
        $this->assertTrue($flagged->every(fn (WaGroupMessage $m): bool => ($m->meta['skipped'] ?? null) === 'link_flagged'));
        $this->assertSame(0, WaGroupMessage::query()->where('sender_type', 'bot')->count());
        Http::assertNothingSent();
        $this->assertSame(2, ActivityEvent::query()->where('action', 'wa-group.link')->count(), 'Satu lonceng untuk Owner dan satu untuk Admin.');

        $community = app(WaGroupCommunityService::class);
        $this->assertFalse($community->containsLink('Beli di junso.id atau https://junso.id/shop ya kak'));
        $this->assertTrue($community->containsLink('cek bit.ly/xyz'));
    }

    public function test_order_check_goes_to_private_chat_and_never_shows_order_data_in_group(): void
    {
        $this->customerWithOrder();

        $this->send('#cekpesanan', '628110001111', ['inboxid' => 'C1'])->assertOk();

        $private = collect(Http::recorded())->map(fn ($pair) => $pair[0])->first(fn (ClientRequest $r): bool => ($r['target'] ?? '') === '628110001111');
        $this->assertNotNull($private, 'Pesan pribadi harus dikirim ke nomor pengirim.');
        $this->assertStringContainsString('JNS-900', $private['message']);
        $this->assertStringContainsString('AWB777', $private['message']);

        $group = collect(Http::recorded())->map(fn ($pair) => $pair[0])->first(fn (ClientRequest $r): bool => ($r['target'] ?? '') === '1200000@g.us');
        $this->assertNotNull($group);
        $this->assertStringNotContainsString('JNS-900', $group['message']);
        $this->assertStringNotContainsString('AWB777', $group['message']);
        $this->assertStringContainsString('chat pribadi', $group['message']);

        $bot = WaGroupMessage::query()->where('sender_type', 'bot')->sole();
        $this->assertStringNotContainsString('JNS-900', $bot->body);
        $this->assertTrue($bot->meta['private_sent']);
    }

    public function test_unknown_number_gets_no_private_message(): void
    {
        $this->send('#cekpesanan', '628119999999', ['inboxid' => 'C2'])->assertOk();

        $targets = collect(Http::recorded())->map(fn ($pair) => $pair[0]['target'] ?? null)->all();
        $this->assertSame(['1200000@g.us'], $targets);
        $this->assertStringContainsString('belum tercatat', WaGroupMessage::query()->where('sender_type', 'bot')->sole()->body);
    }

    public function test_panel_marks_members_that_match_crm_customers(): void
    {
        $this->customerWithOrder();
        $owner = User::query()->create(['name' => 'Owner', 'email' => 'owner@example.test', 'role' => UserRole::Owner, 'password' => 'Rahasia1234']);
        $session = WaGroupSession::query()->sole();
        $session->messages()->create(['sender_type' => 'member', 'sender_name' => 'Sari', 'sender_phone' => '628110001111', 'body' => 'Halo semua']);
        $session->messages()->create(['sender_type' => 'member', 'sender_name' => 'Tamu', 'sender_phone' => '628550000000', 'body' => 'Halo juga']);

        $this->actingAs($owner)->get('/admin/wa-groups?session='.$session->id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('messages.0.member.member_no', 'SC-0042')
                ->where('messages.1.member', null));
    }

    public function test_heavy_model_is_used_only_for_complex_questions(): void
    {
        $ai = app(GeminiAssistant::class);
        $this->assertNull($ai->modelForTask('Buatkan strategi naikkan omzet bulan depan'));

        CrmSetting::set('ai_heavy_model', 'gemini-3.5-flash');
        $this->assertSame('gemini-3.5-flash', $ai->modelForTask('Buatkan strategi naikkan omzet bulan depan'));
        $this->assertSame('gemini-3.5-flash', $ai->modelForTask('Halo', hasFiles: true));
        $this->assertNull($ai->modelForTask('Stok serum berapa?'));
    }

    public function test_personal_daily_token_cap_blocks_only_that_user(): void
    {
        $budi = User::query()->create(['name' => 'Budi', 'email' => 'budi@example.test', 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234']);
        $sari = User::query()->create(['name' => 'Sari', 'email' => 'sari@example.test', 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234']);
        AiTokenUsage::query()->create(['user_id' => $budi->id, 'provider' => 'gemini', 'model' => 'x', 'feature' => 'assistant.chat', 'status' => 'success', 'total_tokens' => 6000]);

        $check = new ReflectionMethod(GeminiAssistant::class, 'assertUserBudget');
        $ai = app(GeminiAssistant::class);

        $check->invoke($ai, $budi);

        CrmSetting::set('ai_user_daily_token_limit', 5000);
        $check->invoke($ai, $sari);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Kuota AI asisten Anda hari ini sudah habis');
        $check->invoke($ai, $budi);
    }
}
