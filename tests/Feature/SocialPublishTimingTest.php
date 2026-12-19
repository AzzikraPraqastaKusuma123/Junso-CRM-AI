<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ContentPlannerItem;
use App\Models\ContentPlannerVideo;
use App\Models\CrmSetting;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\Social\SocialPublishService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Video Instagram dan Facebook disiapkan lebih awal agar tayang tepat pada jam jadwal. */
class SocialPublishTimingTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $calls = [];

    private bool $faked = false;

    private int $igQuotaUsage = 0;

    private bool $deleteFails = false;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow(Carbon::parse('2026-12-18 03:00:00', 'UTC')); // 10.00 WIB
        config(['services.social_publish.enabled' => true]);
        $this->connectMeta();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function item(): ContentPlannerItem
    {
        return ContentPlannerItem::query()->create([
            'title' => 'Cara pakai Face Wash',
            'post_date' => '2026-12-18',
            'platforms' => ['INSTAGRAM', 'FACEBOOK'],
            'content_type' => 'REEL',
            'approval_status' => 'APPROVED',
            'status' => 'SCHEDULED',
        ]);
    }

    private function video(ContentPlannerItem $item, int $width = 1080, int $height = 1920): ContentPlannerVideo
    {
        $path = "social-videos/{$item->id}/video.mp4";
        Storage::disk('local')->put($path, str_repeat('v', 2048));

        return ContentPlannerVideo::query()->create([
            'content_planner_item_id' => $item->id,
            'path' => $path,
            'original_name' => 'video.mp4',
            'mime' => 'video/mp4',
            'size' => 2048,
            'duration_seconds' => 30,
            'width' => $width,
            'height' => $height,
        ]);
    }

    private function connectMeta(): void
    {
        CrmSetting::set('meta_connection', Crypt::encryptString((string) json_encode([
            'user_token' => 'user-token',
            'pages' => [[
                'id' => 'page1',
                'name' => 'Junso Official',
                'token' => 'page-token',
                'ig_id' => 'ig1',
                'ig_username' => 'junso.official',
            ]],
            'selected_page_id' => 'page1',
        ])));
    }

    private function schedule(ContentPlannerItem $item, string $platform, int $minutesFromNow): SocialPost
    {
        return SocialPost::query()->create([
            'content_planner_item_id' => $item->id,
            'platform' => $platform,
            'scheduled_at' => now()->addMinutes($minutesFromNow),
            'caption' => 'Caption '.$platform,
            'status' => SocialPost::SCHEDULED,
        ]);
    }

    /** Respons Meta palsu; setiap panggilan dicatat agar urutannya bisa diperiksa. */
    private function fakeMeta(int $igQuotaUsage = 0, bool $deleteFails = false): void
    {
        $this->calls = [];
        $this->igQuotaUsage = $igQuotaUsage;
        $this->deleteFails = $deleteFails;
        // Laravel menjalankan semua respons palsu yang terdaftar, jadi cukup didaftarkan sekali.
        if ($this->faked) {
            return;
        }
        $this->faked = true;

        Http::fake(function (Request $request) {
            $igQuotaUsage = $this->igQuotaUsage;
            $deleteFails = $this->deleteFails;
            $url = $request->url();
            $this->calls[] = $request->method().' '.$url.' '.$request->body();

            if (str_contains($url, 'content_publishing_limit')) {
                return Http::response(['data' => [['quota_usage' => $igQuotaUsage, 'config' => ['quota_total' => 50, 'quota_duration' => 86400]]]]);
            }
            if (str_contains($url, 'ig1/media_publish')) {
                return Http::response(['id' => 'media1']);
            }
            if (str_contains($url, 'ig1/media')) {
                return Http::response(['id' => 'container1', 'uri' => 'https://rupload.facebook.com/ig-api-upload/v27.0/container1']);
            }
            if (str_contains($url, 'rupload.facebook.com')) {
                return Http::response(['success' => true]);
            }
            if (str_contains($url, 'container1')) {
                return Http::response(['status_code' => 'FINISHED']);
            }
            if (str_contains($url, 'media1')) {
                return Http::response(['permalink' => 'https://www.instagram.com/reel/abc/']);
            }
            if (str_contains($url, 'page1/video_reels')) {
                return str_contains($request->body(), 'start')
                    ? Http::response(['video_id' => 'fbvideo1'])
                    : Http::response(['success' => true]);
            }
            if ($request->method() === 'DELETE') {
                return $deleteFails
                    ? Http::response(['error' => ['message' => 'Tidak bisa dihapus', 'code' => 100]], 400)
                    : Http::response(['success' => true]);
            }
            if (str_contains($url, 'fbvideo1')) {
                $published = now()->greaterThanOrEqualTo(Carbon::parse('2026-12-18 03:40:00', 'UTC'));

                return Http::response([
                    'status' => ['video_status' => 'ready', 'publishing_phase' => ['publish_status' => $published ? 'published' : 'scheduled']],
                    'permalink_url' => '/reel/999',
                ]);
            }

            return Http::response([]);
        });
    }

    private function callsContaining(string $needle): int
    {
        return count(array_filter($this->calls, fn (string $c): bool => str_contains($c, $needle)));
    }

    public function test_instagram_disiapkan_lebih_awal_lalu_terbit_tepat_jamnya(): void
    {
        $item = $this->item();
        $this->video($item);
        $post = $this->schedule($item, SocialPost::INSTAGRAM, 20);
        $this->fakeMeta();

        app(SocialPublishService::class)->run();

        $post->refresh();
        $this->assertSame(SocialPost::PREPARED, $post->status);
        $this->assertSame('container1', $post->external_id);
        $this->assertSame(1, $this->callsContaining('rupload.facebook.com'));
        $this->assertSame(0, $this->callsContaining('media_publish'), 'Belum boleh terbit sebelum jamnya.');

        $this->travelTo(now()->addMinutes(10));
        app(SocialPublishService::class)->run();
        $this->assertSame(0, $this->callsContaining('media_publish'));

        $this->travelTo(Carbon::parse('2026-12-18 03:20:00', 'UTC'));
        app(SocialPublishService::class)->run();

        $post->refresh();
        $this->assertSame(SocialPost::PUBLISHED, $post->status);
        $this->assertSame(1, $this->callsContaining('media_publish'));
        $this->assertSame(1, $this->callsContaining('rupload.facebook.com'), 'Video tidak diunggah dua kali.');
        $this->assertSame('https://www.instagram.com/reel/abc/', $post->post_url);
        $this->assertSame('2026-12-18 03:20:00', $post->published_at->utc()->format('Y-m-d H:i:s'));
    }

    public function test_facebook_memakai_jadwal_bawaan_facebook(): void
    {
        $item = $this->item();
        $this->video($item);
        $post = $this->schedule($item, SocialPost::FACEBOOK, 40);
        $this->fakeMeta();

        app(SocialPublishService::class)->run();

        $post->refresh();
        $this->assertSame(SocialPost::PREPARED, $post->status);
        $finish = collect($this->calls)->first(fn (string $c): bool => str_contains($c, 'video_reels') && str_contains($c, 'finish'));
        $this->assertNotNull($finish);
        $this->assertStringContainsString('video_state=SCHEDULED', $finish);
        $this->assertStringContainsString('scheduled_publish_time='.Carbon::parse('2026-12-18 03:40:00', 'UTC')->getTimestamp(), $finish);

        $this->travelTo(Carbon::parse('2026-12-18 03:40:00', 'UTC'));
        app(SocialPublishService::class)->run();

        $post->refresh();
        $this->assertSame(SocialPost::PUBLISHED, $post->status);
        $this->assertSame('https://www.facebook.com/reel/999', $post->post_url);
    }

    public function test_facebook_yang_terlalu_dekat_diposting_biasa_saat_jamnya(): void
    {
        $item = $this->item();
        $this->video($item);
        $post = $this->schedule($item, SocialPost::FACEBOOK, 15);
        $this->fakeMeta();

        app(SocialPublishService::class)->run();
        $this->assertSame(SocialPost::SCHEDULED, $post->refresh()->status);
        $this->assertSame([], $this->calls);

        $this->travelTo(now()->addMinutes(15));
        app(SocialPublishService::class)->run();

        $finish = collect($this->calls)->first(fn (string $c): bool => str_contains($c, 'video_reels') && str_contains($c, 'finish'));
        $this->assertStringContainsString('video_state=PUBLISHED', (string) $finish);
    }

    public function test_jadwal_yang_sudah_disiapkan_bisa_diubah_dan_dibatalkan(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Owner->value, 'is_active' => true]);
        $item = $this->item();
        $this->video($item);
        $fb = $this->schedule($item, SocialPost::FACEBOOK, 40);
        $this->fakeMeta();
        app(SocialPublishService::class)->run();
        $this->assertSame(SocialPost::PREPARED, $fb->refresh()->status);

        // Ubah jam: video terjadwal di Facebook dihapus dulu, lalu jadwal kembali menunggu disiapkan.
        $this->actingAs($owner)->putJson("/tasks/content-planner/items/{$item->id}/social/posts/{$fb->id}", [
            'date' => '2026-12-18', 'time' => '15:00', 'caption' => 'Caption baru',
        ])->assertOk()->assertJsonPath('post.status', SocialPost::SCHEDULED)->assertJsonPath('post.time', '15:00');
        $this->assertSame(1, $this->callsContaining('DELETE https://graph.facebook.com/v27.0/fbvideo1'));
        $this->assertNull($fb->refresh()->external_id);

        // Siapkan lagi mendekati jam baru, lalu batalkan.
        $this->travelTo(Carbon::parse('2026-12-18 07:30:00', 'UTC'));
        $this->fakeMeta();
        app(SocialPublishService::class)->run();
        $this->assertSame(SocialPost::PREPARED, $fb->refresh()->status);

        $this->actingAs($owner)->postJson("/tasks/content-planner/items/{$item->id}/social/posts/{$fb->id}/cancel")
            ->assertOk()->assertJsonPath('post.status', SocialPost::CANCELLED);
        $this->assertSame(1, $this->callsContaining('DELETE'));
    }

    public function test_pembatalan_ditolak_bila_meta_menolak_atau_sudah_hampir_tayang(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Owner->value, 'is_active' => true]);
        $item = $this->item();
        $this->video($item);
        $fb = $this->schedule($item, SocialPost::FACEBOOK, 40);
        $this->fakeMeta(deleteFails: true);
        app(SocialPublishService::class)->run();

        $this->actingAs($owner)->postJson("/tasks/content-planner/items/{$item->id}/social/posts/{$fb->id}/cancel")
            ->assertStatus(422)->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'gagal dibatalkan'));
        $this->assertSame(SocialPost::PREPARED, $fb->refresh()->status);

        $this->travelTo(Carbon::parse('2026-12-18 03:39:30', 'UTC'));
        $this->actingAs($owner)->postJson("/tasks/content-planner/items/{$item->id}/social/posts/{$fb->id}/cancel")
            ->assertStatus(422)->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'kurang dari 1 menit'));
    }

    public function test_batas_harian_dicek_saat_menjadwalkan_dan_sebelum_unggah(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Owner->value, 'is_active' => true]);
        $item = $this->item();
        $this->video($item);

        for ($i = 0; $i < 30; $i++) {
            $other = $this->item();
            SocialPost::query()->create([
                'content_planner_item_id' => $other->id,
                'platform' => SocialPost::FACEBOOK,
                'scheduled_at' => Carbon::parse('2026-12-18 08:10:00', 'UTC')->addMinutes($i * 10),
                'status' => SocialPost::SCHEDULED,
            ]);
        }

        $this->actingAs($owner)->postJson("/tasks/content-planner/items/{$item->id}/social/posts", [
            'platform' => 'facebook', 'date' => '2026-12-18', 'time' => '15:00',
        ])->assertStatus(422)->assertJsonValidationErrors(['time']);

        $this->actingAs($owner)->postJson("/tasks/content-planner/items/{$item->id}/social/posts", [
            'platform' => 'facebook', 'date' => '2026-12-21', 'time' => '15:00',
        ])->assertCreated();

        // Instagram: sisa kuota dibaca langsung dari Meta sebelum video diunggah.
        $ig = $this->schedule($this->itemWithVideo(), SocialPost::INSTAGRAM, 20);
        $this->fakeMeta(igQuotaUsage: 50);
        app(SocialPublishService::class)->run();

        $ig->refresh();
        $this->assertSame(SocialPost::FAILED, $ig->status);
        $this->assertStringContainsString('Batas posting Instagram', (string) $ig->last_error);
        $this->assertSame(0, $this->callsContaining('rupload.facebook.com'));
    }

    public function test_ukuran_video_facebook_dan_instagram_dicek(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Owner->value, 'is_active' => true]);

        $small = $this->item();
        $this->video($small, 480, 854);
        $this->actingAs($owner)->postJson("/tasks/content-planner/items/{$small->id}/social/posts", [
            'platform' => 'facebook', 'date' => '2026-12-19', 'time' => '15:00',
        ])->assertStatus(422)->assertJsonPath('errors.platform.0', fn (string $m): bool => str_contains($m, 'Minimal 540x960'));

        $wide = $this->item();
        $this->video($wide, 3000, 1000);
        $this->actingAs($owner)->postJson("/tasks/content-planner/items/{$wide->id}/social/posts", [
            'platform' => 'facebook', 'date' => '2026-12-19', 'time' => '15:00',
        ])->assertStatus(422)->assertJsonPath('errors.platform.0', fn (string $m): bool => str_contains($m, 'antara 16:9 dan 9:16'));

        $this->actingAs($owner)->postJson("/tasks/content-planner/items/{$wide->id}/social/posts", [
            'platform' => 'instagram', 'date' => '2026-12-19', 'time' => '15:00',
        ])->assertStatus(422)->assertJsonPath('errors.platform.0', fn (string $m): bool => str_contains($m, 'maksimal 1920'));

        $ok = $this->item();
        $this->video($ok, 1080, 1920);
        $this->actingAs($owner)->postJson("/tasks/content-planner/items/{$ok->id}/social/posts", [
            'platform' => 'facebook', 'date' => '2026-12-19', 'time' => '15:00',
        ])->assertCreated();
    }

    public function test_batas_harian_dan_rate_limit_tiktok_api_serta_slot_jam_ganda(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Owner->value, 'is_active' => true]);
        $item = $this->item();
        $this->video($item);
        $this->connectTikTok();

        Http::fake([
            'open.tiktokapis.com/v2/post/publish/creator_info/query/' => Http::response([
                'data' => [
                    'creator_nickname' => 'JUNSO STORE',
                    'creator_username' => 'junso',
                    'privacy_level_options' => ['SELF_ONLY'],
                    'max_video_post_duration_sec' => 180,
                ],
                'error' => ['code' => 'ok'],
            ]),
        ]);

        // Maksimal 6 jadwal TikTok pada menit yang sama (rate limit /video/init/).
        for ($i = 0; $i < 6; $i++) {
            $other = $this->item();
            SocialPost::query()->create([
                'content_planner_item_id' => $other->id,
                'platform' => SocialPost::TIKTOK,
                'scheduled_at' => Carbon::parse('2026-12-19 08:00:00', 'UTC'),
                'status' => SocialPost::SCHEDULED,
            ]);
        }

        $tiktokPayload = [
            'platform' => 'tiktok',
            'date' => '2026-12-19',
            'time' => '15:00',
            'tiktok' => ['privacy_level' => 'SELF_ONLY', 'consent' => true],
        ];
        $this->actingAs($owner)->postJson("/tasks/content-planner/items/{$item->id}/social/posts", $tiktokPayload)
            ->assertStatus(422)->assertJsonValidationErrors(['time']);

        // Menit berbeda diizinkan selama total 24 jam belum mencapai 15 video.
        $this->actingAs($owner)->postJson("/tasks/content-planner/items/{$item->id}/social/posts", array_merge($tiktokPayload, ['time' => '15:10']))
            ->assertCreated();

        // Tambahkan lagi 8 jadwal TikTok lain (total 15 aktif dalam 24 jam) -> slot ke-16 ditolak.
        for ($i = 0; $i < 8; $i++) {
            $extra = $this->item();
            SocialPost::query()->create([
                'content_planner_item_id' => $extra->id,
                'platform' => SocialPost::TIKTOK,
                'scheduled_at' => Carbon::parse('2026-12-19 02:00:00', 'UTC')->addMinutes($i * 20),
                'status' => SocialPost::SCHEDULED,
            ]);
        }

        $this->actingAs($owner)->postJson("/tasks/content-planner/items/{$item->id}/social/posts", array_merge($tiktokPayload, ['time' => '19:00']))
            ->assertStatus(422)->assertJsonValidationErrors(['time']);
    }

    private function connectTikTok(): void
    {
        \App\Models\CrmSetting::set('tiktok_content_client_key', 'ck');
        \App\Models\CrmSetting::set('tiktok_content_client_secret', 'cs');
        \App\Models\CrmSetting::set('tiktok_content_tokens', \Illuminate\Support\Facades\Crypt::encryptString((string) json_encode([
            'access_token' => 'tok_tt',
            'refresh_token' => 'ref_tt',
            'open_id' => 'open1',
            'scope' => 'user.info.basic,video.list,video.publish',
            'expires_at' => now()->addHours(2)->toIso8601String(),
            'refresh_expires_at' => now()->addDays(100)->toIso8601String(),
        ])));
        \App\Models\CrmSetting::set('tiktok_publish_enabled', '1');
    }

    private function itemWithVideo(): ContentPlannerItem
    {
        $item = $this->item();
        $this->video($item);

        return $item;
    }
}
