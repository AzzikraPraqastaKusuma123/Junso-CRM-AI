<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\AffiliateForm;
use App\Models\AiSchedulePlan;
use App\Models\AiScheduleSlot;
use App\Models\CrmSetting;
use App\Models\LiveNotice;
use App\Models\LiveSchedule;
use App\Models\SocialBroadcast;
use App\Models\User;
use App\Models\WaGroupAnnouncement;
use App\Services\Agents\AiScheduleService;
use App\Services\Agents\LiveNoticeService;
use App\Services\Agents\PostingBellService;
use App\Services\Social\Broadcast\BroadcastMedia;
use App\Services\Social\Broadcast\BroadcastPublishService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Posting foto, carousel, dan teks lewat Jadwal AI, pengumuman LIVE, lonceng posting, dan SS Pusat Kreator. */
class BroadcastLiveTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow(Carbon::parse('2026-12-18 03:00:00', 'UTC')); // 10.00 WIB
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(UserRole $role, array $permissions = []): User
    {
        $user = User::factory()->create(['role' => $role->value, 'is_active' => true]);
        if ($role === UserRole::Karyawan) {
            $user->syncPermissions($permissions);
        }

        return $user;
    }

    private function connectMeta(): void
    {
        CrmSetting::set('meta_connection', Crypt::encryptString((string) json_encode([
            'user_token' => 'user-token',
            'pages' => [['id' => 'page1', 'name' => 'Junso Official', 'token' => 'page-token', 'ig_id' => 'ig1', 'ig_username' => 'junso.official']],
            'selected_page_id' => 'page1',
        ])));
    }

    public function test_foto_dari_jadwal_ai_tayang_di_facebook_dan_lonceng_berbunyi_sekali(): void
    {
        $owner = $this->user(UserRole::Owner);

        $this->actingAs($owner)->post('/agen/jadwal/draft', [
            'media_kind' => 'foto',
            'title' => 'Promo 12.12 Face Wash',
            'images' => [UploadedFile::fake()->image('promo.png', 2000, 1000)],
            'platforms' => ['facebook', 'instagram'],
            'start_date' => '2026-12-18',
        ])->assertSessionHas('success');

        $plan = AiSchedulePlan::query()->with('slots')->firstOrFail();
        $this->assertSame('foto', $plan->media_kind);
        $this->assertNull($plan->content_planner_item_id);
        $this->assertCount(1, $plan->images);
        // Disimpan sebagai JPEG dan diperkecil ke sisi terpanjang 1440.
        $size = getimagesizefromstring((string) Storage::disk('local')->get($plan->images[0]));
        $this->assertSame([1440, 720, 'image/jpeg'], [$size[0], $size[1], $size['mime']]);
        $this->actingAs($owner)->get("/agen/jadwal/plans/{$plan->id}/images/0")->assertOk();

        $slot = $plan->slots->firstWhere('platform', 'facebook');
        $this->assertStringContainsString('Promo 12.12', (string) $slot->caption);
        $this->actingAs($owner)->post("/agen/jadwal/slots/{$slot->id}/approve")->assertSessionHas('success');

        $broadcast = SocialBroadcast::query()->firstOrFail();
        $this->assertSame([SocialBroadcast::KIND_CONTENT, 'foto', 'facebook', SocialBroadcast::SCHEDULED], [$broadcast->kind, $broadcast->format, $broadcast->platform, $broadcast->status]);
        $this->assertSame($broadcast->id, $slot->refresh()->social_broadcast_id);

        // Mesin posting hanya berjalan di server yang diaktifkan.
        $this->connectMeta();
        config(['services.social_publish.enabled' => true]);
        $photoUrl = null;
        Http::fake(function (Request $request) use (&$photoUrl) {
            if (str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/page1/photos')) {
                $photoUrl = $request->data()['url'] ?? null;

                return Http::response(['id' => 'ph1', 'post_id' => 'page1_777']);
            }

            return Http::response(['permalink_url' => 'https://www.facebook.com/junso/posts/777']);
        });

        Carbon::setTestNow($broadcast->scheduled_at->copy()->addMinute());
        $this->artisan('crm:broadcast-publish')->assertSuccessful();

        $broadcast->refresh();
        $this->assertSame(SocialBroadcast::PUBLISHED, $broadcast->status);
        $this->assertSame('https://www.facebook.com/junso/posts/777', $broadcast->post_url);
        $this->assertNotNull($photoUrl);
        $this->assertStringContainsString('/media/siaran/'.$broadcast->id.'/0', (string) $photoUrl);

        // Tautan gambar hanya berlaku selama postingan belum tayang.
        $this->get((string) $photoUrl)->assertNotFound();

        $bells = app(PostingBellService::class);
        $this->assertSame(1, $bells->scan());
        $this->assertSame(0, $bells->scan());
        $this->assertDatabaseHas('activity_events', ['module' => 'Posting Konten', 'target_role' => 'owner', 'action' => 'posting.tayang']);

        app(AiScheduleService::class)->syncOpen();
        $this->assertSame(AiSchedulePlan::DRAFT, $plan->refresh()->status, 'Instagram belum disetujui, rencana belum selesai.');
    }

    public function test_tautan_gambar_bertanda_tangan_dan_teks_saja_hanya_facebook_threads(): void
    {
        $owner = $this->user(UserRole::Owner);
        $path = app(BroadcastMedia::class)->store(UploadedFile::fake()->image('a.jpg', 400, 400), 'social-broadcasts/test');
        $b = SocialBroadcast::query()->create([
            'kind' => SocialBroadcast::KIND_CONTENT, 'format' => 'foto', 'platform' => 'instagram', 'title' => 'Uji',
            'caption' => 'Uji', 'images' => [$path], 'scheduled_at' => now()->addHour(), 'status' => SocialBroadcast::SCHEDULED, 'created_by' => $owner->id,
        ]);
        $url = app(BroadcastMedia::class)->publicUrls($b)[0];
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get('/media/siaran/'.$b->id.'/0')->assertForbidden();

        $this->actingAs($owner)->post('/agen/jadwal/draft', [
            'media_kind' => 'teks', 'title' => 'Tanya jawab', 'platforms' => ['tiktok', 'instagram'], 'start_date' => '2026-12-18',
        ])->assertSessionHas('error');
        $this->actingAs($owner)->post('/agen/jadwal/draft', [
            'media_kind' => 'teks', 'title' => 'Tanya jawab', 'platforms' => ['tiktok', 'facebook', 'threads'], 'start_date' => '2026-12-18',
        ])->assertSessionHas('success');
        $this->assertSame(['facebook', 'threads'], AiScheduleSlot::query()->orderBy('platform')->pluck('platform')->all());

        $this->actingAs($owner)->post('/agen/jadwal/draft', [
            'media_kind' => 'carousel', 'title' => 'Satu foto saja', 'images' => [UploadedFile::fake()->image('a.jpg')], 'platforms' => ['instagram'], 'start_date' => '2026-12-18',
        ])->assertSessionHas('error', 'Carousel butuh 2 sampai 10 foto.');
        $this->assertSame(1, AiSchedulePlan::query()->count());
    }

    public function test_pengumuman_live_disetujui_sekali_lalu_tahap_mulai_dikirim_saat_live(): void
    {
        $owner = $this->user(UserRole::Owner);
        $viewer = $this->user(UserRole::Karyawan);
        $schedule = LiveSchedule::query()->create([
            'platform' => 'tiktok', 'host_name' => 'Host A', 'title' => 'Bedah Skincare Pria',
            'scheduled_at' => now()->addHours(5), 'planned_minutes' => 60, 'status' => 'scheduled',
        ]);

        $live = app(LiveNoticeService::class);
        $this->assertSame(1, $live->autoDraft());
        $this->assertSame(0, $live->autoDraft());
        $notice = LiveNotice::query()->firstOrFail();
        $this->assertSame(LiveNotice::DRAFT, $notice->status);
        $this->assertDatabaseHas('activity_events', ['module' => 'LIVE', 'action' => 'live.notice_ready']);

        $payload = ['channels' => ['facebook', 'threads', 'wa'], 'drafts' => ['live_30' => ['facebook' => 'Teks FB baru 30 menit']]];
        $this->actingAs($viewer)->post("/agen/jadwal/live-notices/{$notice->id}/approve", $payload)->assertForbidden();
        $this->actingAs($owner)->post("/agen/jadwal/live-notices/{$notice->id}/approve", ['channels' => ['instagram'], 'drafts' => ['x' => ['y' => 'z']]])
            ->assertSessionHas('error');
        $this->actingAs($owner)->post("/agen/jadwal/live-notices/{$notice->id}/approve", $payload)->assertSessionHas('success');

        $notice->refresh();
        $this->assertSame(LiveNotice::APPROVED, $notice->status);
        $rows = SocialBroadcast::query()->where('live_notice_id', $notice->id)->get();
        $this->assertSame(6, $rows->count());
        $this->assertSame(2, $rows->where('status', SocialBroadcast::WAITING_LIVE)->count());
        $soonFb = $rows->first(fn ($b) => $b->kind === SocialBroadcast::KIND_SOON && $b->platform === 'facebook');
        $this->assertSame('Teks FB baru 30 menit', $soonFb->caption);
        $this->assertTrue($soonFb->scheduled_at->equalTo($schedule->scheduled_at->copy()->subMinutes(30)));
        $this->assertSame(1, WaGroupAnnouncement::query()->count());

        $this->actingAs($owner)->get('/agen/jadwal')->assertOk()->assertInertia(fn ($page) => $page
            ->where('lives.0.notice.status', LiveNotice::APPROVED)
            ->has('lives.0.notice.broadcasts', 6));

        // TikTok mendeteksi LIVE dimulai: tahap "Sedang LIVE" dikirim, pengingat yang belum terkirim dibatalkan.
        $schedule->forceFill(['status' => 'started'])->save();
        $this->assertGreaterThan(0, $live->tick());
        $rows = SocialBroadcast::query()->where('live_notice_id', $notice->id)->get();
        $this->assertSame(2, $rows->where('kind', SocialBroadcast::KIND_STARTED)->where('status', SocialBroadcast::SCHEDULED)->count());
        $this->assertSame(4, $rows->where('status', SocialBroadcast::CANCELLED)->count());
        $this->assertSame(2, WaGroupAnnouncement::query()->count());
        $this->assertNotNull($notice->refresh()->started_at);
        $this->assertSame(0, $live->tick(), 'Tahap mulai tidak dikirim dua kali.');
    }

    public function test_live_yang_dibatalkan_ikut_membatalkan_pengumuman(): void
    {
        $owner = $this->user(UserRole::Owner);
        $schedule = LiveSchedule::query()->create([
            'platform' => 'shopee', 'host_name' => 'Host B', 'scheduled_at' => now()->addHours(4), 'planned_minutes' => 60, 'status' => 'scheduled',
        ]);
        $live = app(LiveNoticeService::class);
        $notice = $live->draftFor($schedule);
        $live->approve($notice, $owner, ['facebook', 'wa'], []);
        $this->assertSame(3, SocialBroadcast::query()->whereIn('status', [SocialBroadcast::SCHEDULED, SocialBroadcast::WAITING_LIVE])->count());

        $schedule->forceFill(['status' => 'cancelled'])->save();
        $live->tick();

        $this->assertSame(LiveNotice::CANCELLED, $notice->refresh()->status);
        $this->assertSame(0, SocialBroadcast::query()->whereIn('status', [SocialBroadcast::SCHEDULED, SocialBroadcast::WAITING_LIVE])->count());
        $this->assertSame(WaGroupAnnouncement::STATUS_CANCELLED, WaGroupAnnouncement::query()->value('status'));
    }

    public function test_gagal_bisa_dicoba_lagi_dan_karyawan_berizin_boleh_membatalkan(): void
    {
        $editor = $this->user(UserRole::Karyawan, [Permission::ContentPlannerManage]);
        $b = SocialBroadcast::query()->create([
            'kind' => SocialBroadcast::KIND_CONTENT, 'format' => 'teks', 'platform' => 'facebook', 'title' => 'Uji',
            'caption' => 'Halo', 'scheduled_at' => now()->subMinute(), 'status' => SocialBroadcast::SCHEDULED, 'created_by' => $editor->id,
        ]);
        config(['services.social_publish.enabled' => true]);
        app(BroadcastPublishService::class)->run();
        $this->assertSame(SocialBroadcast::FAILED, $b->refresh()->status, 'Meta belum tersambung');

        $this->actingAs($editor)->post("/agen/jadwal/broadcasts/{$b->id}/retry")->assertSessionHas('success');
        $this->assertSame(SocialBroadcast::SCHEDULED, $b->refresh()->status);
        $this->actingAs($editor)->post("/agen/jadwal/broadcasts/{$b->id}/cancel")->assertSessionHas('success');
        $this->assertSame(SocialBroadcast::CANCELLED, $b->refresh()->status);
    }

    public function test_pertanyaan_ss_pusat_kreator_ditambahkan_ke_formulir_aktif_oleh_tim(): void
    {
        $owner = $this->user(UserRole::Owner);
        $form = AffiliateForm::query()->create([
            'slug' => 'daftar', 'title' => 'Daftar', 'is_active' => true,
            'fields' => [
                ['key' => 'full_name', 'label' => 'Nama', 'type' => 'text', 'required' => true],
                ['key' => 'tiktok_screenshot', 'label' => 'SS profil', 'type' => 'image', 'required' => false],
                ['key' => 'consent', 'label' => 'Setuju', 'type' => 'checkbox', 'required' => true],
            ],
        ]);

        $this->actingAs($owner)->get('/agen/operasional')->assertInertia(fn ($page) => $page->where('formsMissingCreatorShot', 1));
        $this->actingAs($this->user(UserRole::Karyawan))->post('/agen/operasional/forms/creator-screenshot')->assertForbidden();
        $this->actingAs($owner)->post('/agen/operasional/forms/creator-screenshot')->assertSessionHas('success');
        $this->actingAs($owner)->post('/agen/operasional/forms/creator-screenshot');

        $keys = array_column($form->refresh()->fields, 'key');
        $this->assertSame(['full_name', 'tiktok_screenshot', 'tiktok_creator_screenshot', 'consent'], $keys);
        $this->assertTrue($form->fields[2]['required']);
    }
}
