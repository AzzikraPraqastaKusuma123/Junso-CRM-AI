<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\AiSchedulePlan;
use App\Models\AiScheduleSlot;
use App\Models\ContentBrief;
use App\Models\ContentPlannerItem;
use App\Models\ContentPlannerVideo;
use App\Models\CrmSetting;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\Agents\AiScheduleService;
use App\Services\CrmSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Jadwal AI: draf caption dan jam per platform, disetujui tim, diposting mesin Content Planner, termasuk Threads. */
class JadwalAiTest extends TestCase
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

    private function item(string $approval = 'APPROVED'): ContentPlannerItem
    {
        return ContentPlannerItem::query()->create([
            'title' => 'Cara pakai Face Wash',
            'post_date' => '2026-12-19',
            'platforms' => ['TIKTOK', 'INSTAGRAM', 'FACEBOOK', 'THREADS'],
            'content_type' => 'REEL',
            'hook' => 'Cuma 30 detik tiap pagi',
            'key_message' => 'Wajah bersih tanpa terasa kering',
            'cta' => 'Cek keranjang kuning',
            'approval_status' => $approval,
            'status' => 'SCHEDULED',
        ]);
    }

    private function video(ContentPlannerItem $item): ContentPlannerVideo
    {
        $path = "social-videos/{$item->id}/video.mp4";
        Storage::disk('local')->put($path, 'isi-video');

        return ContentPlannerVideo::query()->create([
            'content_planner_item_id' => $item->id,
            'path' => $path,
            'original_name' => 'video.mp4',
            'mime' => 'video/mp4',
            'size' => 9,
            'duration_seconds' => 30,
        ]);
    }

    private function connectThreads(): void
    {
        CrmSetting::set('threads_connection', Crypt::encryptString((string) json_encode([
            'token' => 'threads-token',
            'user_id' => 'th1',
            'username' => 'junso.official',
            'expires_at' => now()->addDays(50)->toIso8601String(),
            'refreshed_at' => now()->toIso8601String(),
        ])));
    }

    private function fakeGemini(?callable $inspect = null): void
    {
        app(CrmSettingsService::class)->update(['ai_provider' => 'gemini', 'ai_api_key' => 'kunci-uji', 'ai_model' => 'gemini-3.5-flash']);
        Http::fake(function (Request $request) use ($inspect) {
            if (str_contains($request->url(), 'upload/v1beta/files')) {
                return Http::response([], 200, ['X-Goog-Upload-URL' => 'https://generativelanguage.googleapis.com/upload-session/1']);
            }
            if (str_contains($request->url(), 'upload-session/1')) {
                return Http::response(['file' => ['uri' => 'https://generativelanguage.googleapis.com/v1beta/files/vid1', 'name' => 'files/vid1', 'mimeType' => 'video/mp4', 'state' => 'ACTIVE']]);
            }
            if (str_contains($request->url(), 'generativelanguage.googleapis.com')) {
                if ($inspect) {
                    $parts = $request->data()['contents'][0]['parts'] ?? [];
                    $inspect((string) (end($parts)['text'] ?? ''), $parts);
                }

                return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode([
                    'platform' => [
                        'tiktok' => ['caption' => 'Pagi cuma 30 detik, wajah langsung segar. #junso #skincarepria', 'jam' => '15:00', 'alasan' => 'Jam teramai'],
                        'instagram' => ['caption' => 'Rutinitas pagi pria sibuk. #junso #reels', 'jam' => '19:00', 'alasan' => 'Penonton IG malam'],
                        'facebook' => ['caption' => 'Bapak-bapak, coba rutinitas 30 detik ini.', 'jam' => '25:99', 'alasan' => 'Jam salah'],
                        'threads' => ['caption' => str_repeat('a', 700), 'jam' => '', 'alasan' => ''],
                    ],
                    'catatan' => 'Hook pagi cocok untuk semua platform.',
                ])]]]]]]);
            }

            return Http::response([], 404);
        });
    }

    public function test_draf_ai_membuat_caption_dan_jam_lengkap_per_platform(): void
    {
        $owner = $this->user(UserRole::Owner);
        $item = $this->item();
        $this->video($item);
        $prompt = '';
        $sawVideo = false;
        $this->fakeGemini(function (string $p, array $parts) use (&$prompt, &$sawVideo) {
            $prompt = $p;
            $sawVideo = ($parts[0]['fileData']['fileUri'] ?? '') === 'https://generativelanguage.googleapis.com/v1beta/files/vid1';
        });

        $this->actingAs($owner)->post('/agen/jadwal/draft', [
            'item_id' => $item->id,
            'platforms' => ['tiktok', 'instagram', 'facebook', 'threads'],
            'start_date' => '2026-12-18',
        ])->assertSessionHas('success');

        // Gemini menonton video dulu di latar belakang; draf tidak bisa disetujui sebelum selesai.
        $this->assertSame(AiSchedulePlan::COMPOSING, AiSchedulePlan::query()->value('status'));
        $this->assertSame(1, app(AiScheduleService::class)->processPending());

        $plan = AiSchedulePlan::query()->with('slots')->firstOrFail();
        $this->assertSame(AiSchedulePlan::DRAFT, $plan->status);
        $this->assertSame('gemini-video', $plan->ai_engine);
        $this->assertTrue($sawVideo, 'Video harus dikirim ke Gemini');
        $this->assertDatabaseHas('activity_events', ['module' => 'Posting Konten', 'target_user_id' => $owner->id]);
        $this->assertSame(4, $plan->slots->count());
        $this->assertStringContainsString('Hook pagi cocok', (string) $plan->notes);

        $slots = $plan->slots->keyBy('platform');
        foreach ($slots as $slot) {
            $this->assertNotNull($slot->scheduled_at, $slot->platform.' harus punya tanggal dan jam');
            $this->assertTrue($slot->scheduled_at->gt(now()), $slot->platform.' harus di masa depan');
            $this->assertSame(AiScheduleSlot::DRAFT, $slot->status);
        }
        $this->assertStringContainsString('30 detik', (string) $slots['tiktok']->caption);
        // Threads dibatasi 500 karakter walau AI menulis lebih panjang.
        $this->assertSame(500, mb_strlen((string) $slots['threads']->caption));
        // Jam yang dikarang AI di luar pilihan tidak dipakai.
        $this->assertNotSame('25:99', $slots['facebook']->scheduled_at->timezone('Asia/Jakarta')->format('H:i'));
        // Dua platform tidak dijadwalkan pada jam yang sama.
        $this->assertSame(4, $plan->slots->map(fn ($s) => $s->scheduled_at->toIso8601String())->unique()->count());

        $this->assertStringContainsString('Cara pakai Face Wash', $prompt);
        $this->assertStringContainsString('menyembuhkan', $prompt);

        $this->actingAs($owner)->get('/agen/jadwal')->assertInertia(fn (Assert $page) => $page
            ->component('agents/schedule')
            ->has('plans', 1)
            ->has('plans.0.slots', 4)
            ->where('plans.0.slots.0.platform', 'tiktok')
            ->has('connections.threads'));
    }

    public function test_tanpa_ai_memakai_templat_dan_karyawan_tanpa_izin_ditolak(): void
    {
        $item = $this->item();
        $viewer = $this->user(UserRole::Karyawan);
        $editor = $this->user(UserRole::Karyawan, [Permission::ContentPlannerManage]);

        $this->actingAs($viewer)->get('/agen/jadwal')->assertOk()->assertInertia(fn (Assert $page) => $page->where('canEdit', false));
        $this->actingAs($viewer)->post('/agen/jadwal/draft', [
            'item_id' => $item->id, 'platforms' => ['tiktok'], 'start_date' => '2026-12-18',
        ])->assertForbidden();

        $this->actingAs($editor)->post('/agen/jadwal/draft', [
            'item_id' => $item->id, 'platforms' => ['tiktok', 'threads'], 'start_date' => '2026-12-18',
        ])->assertSessionHas('success');

        $plan = AiSchedulePlan::query()->with('slots')->firstOrFail();
        $this->assertSame('template', $plan->ai_engine);
        $tiktok = $plan->slots->firstWhere('platform', 'tiktok');
        $this->assertStringContainsString('Cuma 30 detik tiap pagi', (string) $tiktok->caption);
        $this->assertStringContainsString('#junso', (string) $tiktok->caption);

        // Draf baru untuk konten yang sama membatalkan draf lama yang belum dijadwalkan.
        $this->actingAs($editor)->post('/agen/jadwal/draft', [
            'item_id' => $item->id, 'platforms' => ['tiktok'], 'start_date' => '2026-12-19',
        ]);
        $this->assertSame(AiSchedulePlan::CANCELLED, $plan->fresh()->status);
    }

    public function test_setuju_memakai_aturan_jadwal_content_planner(): void
    {
        $owner = $this->user(UserRole::Owner);
        $item = $this->item('PENDING');
        $this->video($item);
        $brief = ContentBrief::query()->create(['kind' => 'brief', 'title' => 'Brief Face Wash', 'platform' => 'instagram', 'body' => 'isi', 'status' => 'disetujui']);

        $this->actingAs($owner)->post('/agen/jadwal/draft', [
            'item_id' => $item->id, 'platforms' => ['instagram'], 'start_date' => '2026-12-18', 'brief_id' => $brief->id,
        ]);
        $slot = AiScheduleSlot::query()->firstOrFail();

        // Konten belum APPROVED: ditolak dengan alasan yang sama seperti jadwal manual.
        $this->actingAs($owner)->post("/agen/jadwal/slots/{$slot->id}/approve")
            ->assertSessionHas('error', fn (string $m) => str_contains($m, 'APPROVED'));
        $this->assertSame(AiScheduleSlot::DRAFT, $slot->fresh()->status);
        $this->assertSame(0, SocialPost::query()->count());

        $item->forceFill(['approval_status' => 'APPROVED'])->save();
        $this->actingAs($owner)->put("/agen/jadwal/slots/{$slot->id}", [
            'caption' => 'Caption disunting tim',
            'date' => '2026-12-19',
            'time' => '19:30',
        ])->assertSessionHas('success');

        $this->actingAs($owner)->post("/agen/jadwal/slots/{$slot->id}/approve")->assertSessionHas('success');

        $post = SocialPost::query()->firstOrFail();
        $this->assertSame(SocialPost::INSTAGRAM, $post->platform);
        $this->assertSame('Caption disunting tim', $post->caption);
        $this->assertSame('2026-12-19 12:30:00', $post->scheduled_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame($post->id, $slot->fresh()->social_post_id);
        $this->assertSame(AiSchedulePlan::SCHEDULED, AiSchedulePlan::query()->first()->status);
        $this->assertSame('terjadwal', $brief->fresh()->status);

        // Draf yang sudah dijadwalkan tidak bisa disetujui dua kali.
        $this->actingAs($owner)->post("/agen/jadwal/slots/{$slot->id}/approve")->assertSessionHas('error');
        $this->assertSame(1, SocialPost::query()->count());
    }

    public function test_threads_diposting_tepat_jam_dan_brief_menjadi_tayang(): void
    {
        config(['services.social_publish.enabled' => true]);
        $owner = $this->user(UserRole::Owner);
        $item = $this->item();
        $this->video($item);
        $this->connectThreads();
        $brief = ContentBrief::query()->create(['kind' => 'brief', 'title' => 'Brief Threads', 'platform' => 'tiktok', 'body' => 'isi', 'status' => 'disetujui']);

        $this->actingAs($owner)->post('/agen/jadwal/draft', [
            'item_id' => $item->id, 'platforms' => ['threads', 'instagram'], 'start_date' => '2026-12-18', 'brief_id' => $brief->id,
        ]);
        $slots = AiScheduleSlot::query()->get()->keyBy('platform');
        $this->actingAs($owner)->post("/agen/jadwal/slots/{$slots['instagram']->id}/reject")->assertSessionHas('success');
        $this->actingAs($owner)->put("/agen/jadwal/slots/{$slots['threads']->id}", [
            'caption' => 'Kalian cuci muka berapa kali sehari?',
            'date' => '2026-12-18',
            'time' => '12:00',
        ]);
        $this->actingAs($owner)->post("/agen/jadwal/slots/{$slots['threads']->id}/approve")->assertSessionHas('success');
        $post = SocialPost::query()->where('platform', SocialPost::THREADS)->firstOrFail();

        $videoUrl = null;
        $published = false;
        Http::fake(function (Request $request) use (&$videoUrl, &$published) {
            $url = $request->url();
            if (str_contains($url, 'graph.threads.net/v1.0/th1/threads_publish')) {
                $published = true;

                return Http::response(['id' => 'media77']);
            }
            if (str_contains($url, 'graph.threads.net/v1.0/th1/threads')) {
                $videoUrl = $request->data()['video_url'] ?? null;
                $this->assertSame('VIDEO', $request->data()['media_type']);
                $this->assertSame('Kalian cuci muka berapa kali sehari?', $request->data()['text']);

                return Http::response(['id' => 'cont9']);
            }
            if (str_contains($url, 'graph.threads.net/v1.0/cont9')) {
                return Http::response(['status' => 'FINISHED']);
            }
            if (str_contains($url, 'graph.threads.net/v1.0/media77/insights')) {
                return Http::response(['data' => [
                    ['name' => 'views', 'values' => [['value' => 1520]]],
                    ['name' => 'likes', 'values' => [['value' => 40]]],
                    ['name' => 'replies', 'values' => [['value' => 7]]],
                ]]);
            }
            if (str_contains($url, 'graph.threads.net/v1.0/media77')) {
                return Http::response(['permalink' => 'https://www.threads.net/@junso.official/post/abc']);
            }

            return Http::response([], 404);
        });

        // 30 menit sebelum jam tayang: container dibuat lebih awal, belum diterbitkan.
        $this->travelTo(Carbon::parse('2026-12-18 04:40:00', 'UTC'));
        $this->artisan('crm:social-publish')->assertSuccessful();
        $this->assertSame(SocialPost::PREPARED, $post->fresh()->status);
        $this->assertFalse($published);
        $this->assertNotNull($videoUrl);

        // Threads mengambil video lewat tautan bertanda tangan tanpa login. Tautan tanpa tanda tangan ditolak.
        auth()->logout();
        $this->get((string) $videoUrl)->assertOk();
        $this->get(route('threads.video', ['socialPost' => $post->id]))->assertForbidden();

        // Tepat jam tayang: diterbitkan.
        $this->travelTo(Carbon::parse('2026-12-18 05:00:30', 'UTC'));
        $this->artisan('crm:social-publish')->assertSuccessful();
        $post->refresh();
        $this->assertTrue($published);
        $this->assertSame(SocialPost::PUBLISHED, $post->status);
        $this->assertSame('https://www.threads.net/@junso.official/post/abc', $post->post_url);

        // Setelah tayang, video tidak lagi dibuka untuk publik.
        $this->get((string) $videoUrl)->assertNotFound();

        $this->artisan('crm:jadwal-ai-sync')->assertSuccessful();
        $this->assertSame(AiSchedulePlan::DONE, AiSchedulePlan::query()->first()->status);
        $brief->refresh();
        $this->assertSame('tayang', $brief->status);
        $this->assertSame('https://www.threads.net/@junso.official/post/abc', $brief->posted_url);

        $this->actingAs($owner)->post('/agen/jadwal/plans/'.AiSchedulePlan::query()->value('id').'/stats')->assertSessionHas('success');
        $slot = $slots['threads']->fresh();
        $this->assertSame(1520, $slot->views);
        $this->assertSame(40, $slot->likes);
        $this->assertSame(7, $slot->comments);
    }

    public function test_sambungan_threads_khusus_administrator_dan_token_tersimpan_terenkripsi(): void
    {
        config(['services.threads.app_id' => '777', 'services.threads.app_secret' => 'rahasia-threads']);
        $owner = $this->user(UserRole::Owner);
        $admin = $this->user(UserRole::Administrator);

        $this->actingAs($owner)->get('/agen/jadwal/threads/connect')->assertForbidden();

        $res = $this->actingAs($admin)->get('/agen/jadwal/threads/connect');
        $res->assertRedirect();
        $this->assertStringStartsWith('https://threads.net/oauth/authorize?', (string) $res->headers->get('Location'));
        $this->assertStringContainsString('threads_content_publish', (string) $res->headers->get('Location'));
        $state = session('threads_oauth_state');

        Http::fake([
            'graph.threads.net/oauth/access_token' => Http::response(['access_token' => 'pendek', 'user_id' => 'th1']),
            'graph.threads.net/access_token*' => Http::response(['access_token' => 'panjang', 'expires_in' => 5184000]),
            'graph.threads.net/v1.0/me*' => Http::response(['id' => 'th1', 'username' => 'junso.official']),
            // Setelah login, CRM langsung menguji izin posting Threads.
            'graph.threads.net/v1.0/th1/threads_publishing_limit*' => Http::response(['data' => [['quota_usage' => 0]]]),
        ]);

        $this->actingAs($admin)->get('/agen/jadwal/threads/callback?state='.$state.'&code=abc')
            ->assertRedirect('/agen/jadwal')
            ->assertSessionHas('success', fn (string $m) => str_contains($m, '@junso.official'));

        $raw = (string) CrmSetting::get('threads_connection');
        $this->assertStringNotContainsString('panjang', $raw);
        $this->assertSame('panjang', json_decode(Crypt::decryptString($raw), true)['token']);

        $this->actingAs($admin)->get('/agen/jadwal')->assertInertia(fn (Assert $page) => $page
            ->where('threads.connected', true)
            ->where('connections.threads.ready', true)
            ->missing('threads.token'));
    }
}
