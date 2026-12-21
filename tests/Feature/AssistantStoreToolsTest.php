<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\Channel;
use App\Models\CrmSetting;
use App\Models\KnowledgeEntry;
use App\Models\OmnichannelOrder;
use App\Models\User;
use App\Models\WaGroupAnnouncement;
use App\Models\WaGroupSession;
use App\Services\Assistant\ActionService;
use App\Services\Assistant\AssistantStoreToolkit;
use App\Services\Assistant\AssistantWatchService;
use App\Services\Assistant\GeminiAssistant;
use App\Services\CrmSettingsService;
use App\Services\KnowledgeService;
use App\Services\WebChatBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use ReflectionMethod;
use Tests\TestCase;

/** Tahap 3: pusat pengetahuan, alat AI asisten untuk website dan grup WA, dan peringatan proaktif. */
class AssistantStoreToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        app(CrmSettingsService::class)->update([
            'junso_web_base_url' => 'https://toko.test',
            'junso_bridge_secret' => 'rahasia-uji',
        ]);
        $this->owner = User::query()->create(['name' => 'Owner Junso', 'email' => 'owner@example.test', 'role' => UserRole::Owner, 'password' => 'Rahasia1234']);
        $this->admin = User::query()->create(['name' => 'Admin Junso', 'email' => 'admin@example.test', 'role' => UserRole::Administrator, 'password' => 'Rahasia1234']);
        $this->staff = User::query()->create(['name' => 'Budi Staf', 'email' => 'staf@example.test', 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234']);
    }

    private function fakeBridge(int $waiting = 2, int $pendingClub = 1): void
    {
        Http::fake([
            'toko.test/api/bridge/admin/summary' => Http::response(['awaiting_payment' => 1, 'awaiting_verification' => $waiting, 'processing' => 3, 'shipped' => 0, 'memberships_pending' => $pendingClub, 'memberships_active' => 5]),
            'toko.test/api/bridge/admin/orders?*' => Http::response(['data' => [['id' => 7, 'order_number' => 'JNS-7', 'customer' => 'Rafi', 'status' => 'menunggu_verifikasi', 'proof_status' => 'pending', 'total' => 150000, 'created_at' => now()->toIso8601String()]], 'meta' => ['total' => 1]]),
            'toko.test/api/bridge/admin/orders/7' => Http::response(['order' => ['id' => 7, 'order_number' => 'JNS-7', 'status' => 'menunggu_verifikasi', 'total' => 150000, 'shipping_recipient_name' => 'Rafi']]),
            'toko.test/api/bridge/admin/orders/8' => Http::response(['order' => ['id' => 8, 'order_number' => 'JNS-8', 'status' => 'diproses', 'total' => 90000]]),
            'toko.test/api/bridge/admin/orders/7/accept' => Http::response(['message' => 'Pembayaran diterima.']),
            'api.fonnte.com/*' => Http::response(['status' => true, 'detail' => 'terkirim']),
        ]);
    }

    private function group(bool $allowed = true, string $jid = '1200000@g.us'): WaGroupSession
    {
        return WaGroupSession::query()->create([
            'provider' => 'fonnte',
            'group_jid' => $jid,
            'group_name' => 'Komunitas JUNSO',
            'mode' => WaGroupSession::MODE_BOT,
            'is_allowed' => $allowed,
        ]);
    }

    private function toolNames(User $user): array
    {
        $method = new ReflectionMethod(GeminiAssistant::class, 'tools');

        return array_column($method->invoke(app(GeminiAssistant::class), $user), 'name');
    }

    public function test_only_owner_and_admin_manage_knowledge_and_changes_are_logged(): void
    {
        $this->actingAs($this->staff)->get('/pengetahuan')->assertForbidden();
        $this->actingAs($this->staff)->post('/pengetahuan', ['title' => 'x', 'content' => 'y', 'audience' => 'public'])->assertForbidden();

        $this->actingAs($this->admin)->get('/pengetahuan')->assertOk();
        $this->actingAs($this->owner)->post('/pengetahuan', [
            'title' => 'Berapa lama pengiriman luar Jawa?',
            'content' => 'Pengiriman luar Jawa biasanya 3 sampai 5 hari kerja.',
            'audience' => 'public',
            'category' => 'Pengiriman',
            'is_active' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $entry = KnowledgeEntry::query()->sole();
        $this->assertSame($this->owner->id, $entry->updated_by);
        $this->assertTrue(ActivityEvent::query()->where('message', 'like', '%Menambah pengetahuan toko: Berapa lama%')->exists());

        $this->actingAs($this->admin)->put("/pengetahuan/{$entry->id}", [
            'title' => $entry->title,
            'content' => 'Luar Jawa 3 sampai 6 hari kerja.',
            'audience' => 'internal',
            'is_active' => false,
        ])->assertRedirect();
        $this->assertFalse($entry->refresh()->is_active);

        $this->actingAs($this->owner)->post('/pengetahuan', ['title' => '', 'content' => '', 'audience' => 'rahasia'])
            ->assertSessionHasErrors(['title', 'content', 'audience']);

        $this->actingAs($this->owner)->delete("/pengetahuan/{$entry->id}")->assertRedirect();
        $this->assertDatabaseCount('knowledge_entries', 0);
    }

    public function test_bots_use_public_knowledge_only_and_assistant_can_read_internal(): void
    {
        KnowledgeEntry::query()->create(['title' => 'Jam operasional toko', 'content' => 'Toko buka Senin sampai Sabtu jam 09.00 sampai 17.00 WIB.', 'audience' => 'public', 'is_active' => true]);
        KnowledgeEntry::query()->create(['title' => 'SOP komplain paket rusak', 'content' => 'Minta video unboxing lalu teruskan ke Owner.', 'audience' => 'internal', 'is_active' => true]);
        KnowledgeEntry::query()->create(['title' => 'Jam operasional lama', 'content' => 'Sudah tidak berlaku.', 'audience' => 'public', 'is_active' => false]);

        $answer = app(WebChatBotService::class)->answerQuestion('Kak jam operasional toko jam berapa ya?');
        $this->assertSame('knowledge', $answer['engine']);
        $this->assertStringContainsString('Senin sampai Sabtu', $answer['reply']);

        $catalog = app(WebChatBotService::class)->loadLiveCatalog();
        $titles = array_column($catalog['pengetahuan_toko'], 'judul');
        $this->assertContains('Jam operasional toko', $titles);
        $this->assertNotContains('SOP komplain paket rusak', $titles);
        $this->assertNotContains('Jam operasional lama', $titles);

        $internal = app(AssistantStoreToolkit::class)->searchKnowledge('bagaimana SOP komplain paket rusak?');
        $this->assertSame(1, $internal['ditemukan']);
        $this->assertSame('internal tim', $internal['hasil'][0]['untuk']);

        $this->assertSame([], app(KnowledgeService::class)->search('paket rusak komplain', publicOnly: true));
    }

    public function test_store_tools_are_offered_only_to_owner_and_admin(): void
    {
        $this->assertContains('cari_pengetahuan', $this->toolNames($this->staff));
        $this->assertNotContains('status_website_admin', $this->toolNames($this->staff));
        $this->assertNotContains('usulkan_balasan_grup_wa', $this->toolNames($this->staff));

        foreach ([$this->owner, $this->admin] as $user) {
            $names = $this->toolNames($user);
            $this->assertContains('status_website_admin', $names);
            $this->assertContains('status_grup_wa', $names);
            $this->assertContains('usulkan_terima_pembayaran', $names);
            $this->assertContains('usulkan_pengumuman_grup_wa', $names);
        }

        $this->expectException(InvalidArgumentException::class);
        app(AssistantStoreToolkit::class)->proposeWaReply($this->staff, $this->group()->id, 'Halo');
    }

    public function test_website_status_lists_orders_waiting_for_verification(): void
    {
        $this->fakeBridge();

        $status = app(AssistantStoreToolkit::class)->websiteStatus($this->owner);

        $this->assertTrue($status['ok']);
        $this->assertSame(2, $status['ringkasan']['menunggu_verifikasi_transfer']);
        $this->assertSame('JNS-7', $status['pesanan_menunggu_verifikasi'][0]['nomor']);
    }

    public function test_accept_payment_waits_for_acc_then_calls_the_bridge(): void
    {
        $this->fakeBridge();
        $toolkit = app(AssistantStoreToolkit::class);

        try {
            $toolkit->proposeAcceptPayment($this->owner, 8);
            $this->fail('Pesanan yang tidak menunggu verifikasi harus ditolak.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('tidak sedang menunggu verifikasi', $e->getMessage());
        }

        $action = $toolkit->proposeAcceptPayment($this->owner, 7);
        $card = app(ActionService::class)->present($action);
        $this->assertSame('Terima pembayaran pesanan website JNS-7', $card['title']);
        Http::assertNotSent(fn (ClientRequest $r): bool => str_ends_with($r->url(), '/accept'));

        $this->actingAs($this->admin)->postJson("/assistant/actions/{$action->id}/approve")->assertForbidden();
        $this->actingAs($this->owner)->postJson("/assistant/actions/{$action->id}/approve")
            ->assertOk()
            ->assertJsonPath('action.status', 'approved');

        Http::assertSent(fn (ClientRequest $r): bool => $r->method() === 'POST' && str_ends_with($r->url(), '/orders/7/accept'));
        $this->assertTrue(ActivityEvent::query()->where('message', 'like', '%JNS-7 lewat AI asisten%')->exists());
    }

    public function test_wa_reply_and_announcement_are_proposed_then_run_on_acc(): void
    {
        $this->fakeBridge();
        CrmSetting::set('wa_group_enabled', true);
        CrmSetting::set('wa_group_provider', 'fonnte');
        CrmSetting::set('wa_group_token', 'TEST_TOKEN');
        $group = $this->group();
        $pending = $this->group(false, '1300000@g.us');
        $toolkit = app(AssistantStoreToolkit::class);

        try {
            $toolkit->proposeWaReply($this->admin, $pending->id, 'Halo');
            $this->fail('Grup yang belum disetujui harus ditolak.');
        } catch (InvalidArgumentException) {
        }

        $reply = $toolkit->proposeWaReply($this->admin, $group->id, 'Halo kak, stok sudah tersedia lagi.');
        $this->assertSame(0, $group->messages()->count());
        $this->actingAs($this->admin)->postJson("/assistant/actions/{$reply->id}/approve")
            ->assertOk()
            ->assertJsonPath('action.status', 'approved');
        $this->assertSame('Halo kak, stok sudah tersedia lagi.', $group->messages()->sole()->body);
        Http::assertSent(fn (ClientRequest $r): bool => str_contains($r->url(), 'api.fonnte.com'));

        $sendAt = now()->setTimezone('Asia/Jakarta')->addDay()->format('Y-m-d').' 19:00';
        $ann = $toolkit->proposeWaAnnouncement($this->owner, 'LIVE malam ini jam 19.00!', $sendAt, null);
        $this->assertSame(0, WaGroupAnnouncement::query()->count());
        $this->actingAs($this->owner)->postJson("/assistant/actions/{$ann->id}/approve")->assertOk();

        $saved = WaGroupAnnouncement::query()->sole();
        $this->assertNull($saved->wa_group_session_id);
        $this->assertSame('19:00', $saved->send_at->setTimezone('Asia/Jakarta')->format('H:i'));

        $this->expectException(InvalidArgumentException::class);
        $toolkit->proposeWaAnnouncement($this->owner, 'Telat', now()->setTimezone('Asia/Jakarta')->subHour()->format('Y-m-d H:i'), null);
    }

    public function test_watch_rings_bell_for_old_transfers_once_and_resets_when_queue_is_empty(): void
    {
        $this->travelTo(now()->setTimezone('Asia/Jakarta')->setTime(10, 0)->utc());
        $this->fakeBridge(waiting: 2, pendingClub: 0);
        $watch = app(AssistantWatchService::class);

        $this->assertSame([], $watch->run());
        $this->travel(3)->hours();
        $this->assertSame(['transfer'], $watch->run());
        $this->assertSame([], $watch->run());

        $bells = ActivityEvent::query()->where('action', 'assistant.watch.transfer')->get();
        $this->assertCount(2, $bells);
        $this->assertEqualsCanonicalizing([UserRole::Owner->value, UserRole::Administrator->value], $bells->pluck('target_role')->map(fn ($r) => $r instanceof UserRole ? $r->value : $r)->all());
    }

    public function test_watch_warns_about_unanswered_admin_groups_and_sales_drop(): void
    {
        $this->travelTo(now()->setTimezone('Asia/Jakarta')->setTime(16, 0)->utc());
        $this->fakeBridge(waiting: 0, pendingClub: 0);

        $group = $this->group();
        $group->forceFill(['mode' => WaGroupSession::MODE_ADMIN, 'unread_for_admin' => 2, 'last_message_at' => now()->subHour()])->save();

        $channel = Channel::query()->create(['code' => 'web_junso', 'name' => 'Website', 'mode' => 'live', 'is_active' => true]);
        foreach ([1, 2, 3, 4] as $w) {
            OmnichannelOrder::query()->create([
                'channel_id' => $channel->id,
                'external_order_id' => "LALU-{$w}",
                'order_number' => "LALU-{$w}",
                'status_unified' => 'completed',
                'status_raw' => 'COMPLETED',
                'subtotal' => 0,
                'net_payout' => 0,
                'buyer_name' => 'Pembeli',
                'gross_amount' => 1_000_000,
                'is_sample' => false,
                'ordered_at' => now()->subWeeks($w)->subHours(2),
            ]);
        }
        OmnichannelOrder::query()->create([
            'channel_id' => $channel->id,
            'external_order_id' => 'HARI-INI',
            'order_number' => 'HARI-INI',
            'status_unified' => 'completed',
            'status_raw' => 'COMPLETED',
            'subtotal' => 0,
            'net_payout' => 0,
            'buyer_name' => 'Pembeli',
            'gross_amount' => 200_000,
            'is_sample' => false,
            'ordered_at' => now()->subHours(2),
        ]);

        $sent = app(AssistantWatchService::class)->run();

        $this->assertEqualsCanonicalizing(['wa-unread', 'sales'], $sent);
        $sales = ActivityEvent::query()->where('action', 'assistant.watch.sales-drop')->get();
        $this->assertCount(1, $sales);
        $this->assertStringContainsString('20%', $sales->first()->message);
        $this->assertSame([], app(AssistantWatchService::class)->run());
    }
}
