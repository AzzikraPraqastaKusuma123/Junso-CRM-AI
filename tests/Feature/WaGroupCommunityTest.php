<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\CrmSetting;
use App\Models\LiveSchedule;
use App\Models\User;
use App\Models\WaGroupAnnouncement;
use App\Models\WaGroupMessage;
use App\Models\WaGroupSession;
use App\Services\WaGroupCommunityService;
use App\Services\WebChatBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WaGroupCommunityTest extends TestCase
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
    }

    private function fakeCatalog(): void
    {
        $this->mock(WebChatBotService::class, function ($mock): void {
            $mock->shouldReceive('loadLiveCatalog')->andReturn([
                'products' => [
                    ['sku' => 'SRM', 'name' => 'Brightening Serum', 'category' => 'Serum', 'price' => 319000, 'promo_price' => 279000, 'stock' => 5, 'in_stock' => true, 'facts' => ''],
                    ['sku' => 'TNR', 'name' => 'Daily Toner', 'category' => 'Toner', 'price' => 199000, 'promo_price' => null, 'stock' => 0, 'in_stock' => false, 'facts' => ''],
                ],
                'promos' => [['title' => 'Promo Akhir Tahun', 'type' => 'percent', 'discount_percent' => 20, 'ends_at' => null]],
            ]);
            $mock->shouldNotReceive('answerQuestion');
        });
    }

    private function group(): WaGroupSession
    {
        return WaGroupSession::query()->create(['provider' => 'fonnte', 'group_jid' => '1200000@g.us', 'group_name' => 'Komunitas JUNSO', 'mode' => 'bot', 'is_allowed' => true]);
    }

    public function test_perintah_singkat_dijawab_dari_data_crm_tanpa_ai(): void
    {
        $this->fakeCatalog();
        $community = app(WaGroupCommunityService::class);

        $this->assertStringContainsString('#stok', $community->commandReply('#bantuan'));
        $this->assertStringContainsString('Promo Akhir Tahun diskon 20%', $community->commandReply('#promo'));
        $this->assertStringContainsString('Brightening Serum: Rp 279.000 dari Rp 319.000', $community->commandReply('#promo'));
        $this->assertStringContainsString('Brightening Serum: Tersedia, Rp 279.000 promo', $community->commandReply('#stok serum'));
        $this->assertStringContainsString('Daily Toner: Sedang habis', $community->commandReply('#STOK toner'));
        $this->assertStringContainsString('belum ketemu', $community->commandReply('#stok sampo'));
        $this->assertStringContainsString('/club', $community->commandReply('#skinclub'));
        $this->assertNull($community->commandReply('#promosi besar'));
        $this->assertNull($community->commandReply('halo semua'));
    }

    public function test_perintah_di_grup_dibalas_bot_lewat_webhook(): void
    {
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true], 200)]);
        $this->fakeCatalog();
        $this->group();

        $this->postJson('/webhooks/wa?secret='.self::SECRET, ['sender' => '1200000@g.us', 'group' => 'Komunitas JUNSO', 'member' => '62811', 'name' => 'Sari', 'message' => '#promo'])->assertOk();

        $bot = WaGroupMessage::query()->where('sender_type', 'bot')->firstOrFail();
        $this->assertStringContainsString('Promo Akhir Tahun', $bot->body);
        $this->assertSame('perintah', $bot->meta['engine']);
    }

    public function test_jadwal_live_dan_draf_pengumuman_live(): void
    {
        LiveSchedule::query()->create(['platform' => 'tiktok', 'host_name' => 'Host A', 'title' => 'Bedah Skincare Pria', 'scheduled_at' => now()->addDay(), 'planned_minutes' => 60, 'status' => 'scheduled']);
        $community = app(WaGroupCommunityService::class);

        $this->assertStringContainsString('TikTok · Bedah Skincare Pria', $community->commandReply('#jadwallive'));
        $draft = $community->liveAnnouncementDraft();
        $this->assertStringContainsString('LIVE di TikTok', $draft['body']);
        $this->assertTrue(now()->addDay()->subMinutes(31)->lt($draft['send_at']));
    }

    public function test_pengumuman_terjadwal_dikirim_tepat_waktu_hanya_ke_grup_disetujui_dan_hanya_sekali(): void
    {
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true], 200)]);
        $approved = $this->group();
        WaGroupSession::query()->create(['provider' => 'fonnte', 'group_jid' => '1300@g.us', 'mode' => 'bot', 'is_allowed' => false]);
        $owner = User::factory()->create(['role' => UserRole::Owner->value]);

        $this->actingAs($owner)
            ->post('/admin/wa-groups/announcements', ['body' => 'Promo mulai besok!', 'send_at' => now()->setTimezone('Asia/Jakarta')->addMinutes(5)->format('Y-m-d\TH:i')])
            ->assertSessionHasNoErrors();
        $announcement = WaGroupAnnouncement::query()->firstOrFail();

        $this->artisan('crm:wa-group-community announcements')->assertSuccessful();
        Http::assertNothingSent();

        $this->travel(6)->minutes();
        $this->artisan('crm:wa-group-community announcements')->assertSuccessful();
        $this->artisan('crm:wa-group-community announcements')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $r) => $r['target'] === '1200000@g.us' && $r['message'] === 'Promo mulai besok!');
        $this->assertSame('sent', $announcement->fresh()->status);
        $this->assertSame(1, $approved->messages()->where('sender_name', 'Pengumuman terjadwal')->count());
        $this->assertTrue(ActivityEvent::query()->where('actor_id', $owner->id)->where('module', 'Grup WA')
            ->where('message', 'like', 'Menjadwalkan pengumuman grup WA untuk % WIB: Promo mulai besok!')->exists());
    }

    public function test_pengumuman_bisa_dibatalkan_dan_waktu_lewat_ditolak(): void
    {
        Http::fake();
        $this->group();
        $admin = User::factory()->create(['role' => UserRole::Administrator->value]);

        $this->actingAs($admin)->from('/admin/wa-groups')
            ->post('/admin/wa-groups/announcements', ['body' => 'Telat', 'send_at' => now()->setTimezone('Asia/Jakarta')->subHour()->format('Y-m-d\TH:i')])
            ->assertSessionHasErrors('send_at');

        $a = WaGroupAnnouncement::query()->create(['body' => 'Batal saja', 'send_at' => now()->addMinute(), 'status' => 'scheduled', 'created_by' => $admin->id]);
        $this->actingAs($admin)->post("/admin/wa-groups/announcements/{$a->id}/cancel")->assertRedirect();
        $this->travel(5)->minutes();
        $this->artisan('crm:wa-group-community announcements')->assertSuccessful();

        $this->assertSame('cancelled', $a->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_rangkuman_mingguan_menghitung_isi_grup_dan_masuk_lonceng(): void
    {
        $session = $this->group();
        $q = $session->messages()->create(['sender_type' => 'member', 'sender_name' => 'Sari', 'body' => 'Brightening Serum aman untuk kulit sensitif?']);
        $session->messages()->create(['sender_type' => 'bot', 'body' => 'Coba konsultasi Admin ya', 'meta' => ['suggest_admin' => true, 'reply_to' => $q->id]]);
        $session->messages()->create(['sender_type' => 'member', 'body' => 'serum itu bagus', 'meta' => ['skipped' => 'group_cooldown']]);
        \App\Models\MasterSku::query()->create(['sku' => 'SRM', 'name' => 'Brightening Serum', 'product_name' => 'Brightening Serum', 'price' => 1, 'stock_on_hand' => 1]);

        $summary = app(WaGroupCommunityService::class)->summary(7);
        $this->assertSame(2, $summary['member_messages']);
        $this->assertSame(1, $summary['needs_admin']);
        $this->assertSame(1, $summary['limited']);
        $this->assertSame([['name' => 'Brightening Serum', 'count' => 1]], $summary['top_products']);
        $this->assertSame('Sari', $summary['needs_admin_samples'][0]['sender']);

        $this->artisan('crm:wa-group-community weekly')->assertSuccessful();
        $this->assertSame(2, ActivityEvent::query()->where('action', 'wa-group.weekly-summary')->count());
    }

    public function test_halaman_bot_grup_menampilkan_rangkuman_dan_pengumuman(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Owner->value]);
        $this->group();

        $this->actingAs($owner)->get('/admin/wa-groups')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('admin/wa-groups')
                ->has('summary.member_messages')
                ->has('announcements')
                ->where('approvedGroups.0.name', 'Komunitas JUNSO')
                ->has('commands.#promo')
                ->where('config.can_configure', false));
    }
}
