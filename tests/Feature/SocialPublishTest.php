<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\ContentPlannerItem;
use App\Models\ContentPlannerLog;
use App\Models\ContentPlannerVideo;
use App\Models\ContentPost;
use App\Models\CrmSetting;
use App\Models\SocialPost;
use App\Models\SystemAlert;
use App\Models\User;
use App\Services\Social\MetaConnectionService;
use App\Services\Social\PostingTimeAdvisor;
use App\Services\Social\TikTokPublisher;
use App\Services\TikTokContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SocialPublishTest extends TestCase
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

    private function item(array $attrs = []): ContentPlannerItem
    {
        return ContentPlannerItem::query()->create($attrs + [
            'title' => 'Cara pakai Face Wash',
            'post_date' => '2026-12-19',
            'platforms' => ['INSTAGRAM', 'FACEBOOK', 'TIKTOK'],
            'content_type' => 'REEL',
            'caption' => 'Wajah segar tiap pagi',
            'approval_status' => 'APPROVED',
            'status' => 'SCHEDULED',
        ]);
    }

    private function video(ContentPlannerItem $item, float $duration = 30, string $ext = 'mp4', int $bytes = 2048): ContentPlannerVideo
    {
        $path = "social-videos/{$item->id}/video.{$ext}";
        Storage::disk('local')->put($path, str_repeat('v', $bytes));

        return ContentPlannerVideo::query()->create([
            'content_planner_item_id' => $item->id,
            'path' => $path,
            'original_name' => "video.{$ext}",
            'mime' => $ext === 'mp4' ? 'video/mp4' : 'video/webm',
            'size' => $bytes,
            'duration_seconds' => $duration,
        ]);
    }

    private function connectMeta(bool $withInstagram = true): void
    {
        CrmSetting::set('meta_connection', Crypt::encryptString((string) json_encode([
            'user_token' => 'user-token',
            'pages' => [[
                'id' => 'page1',
                'name' => 'Junso Official',
                'token' => 'page-token',
                'ig_id' => $withInstagram ? 'ig1' : null,
                'ig_username' => $withInstagram ? 'junso.official' : null,
            ]],
            'selected_page_id' => 'page1',
        ])));
    }

    private function connectTikTok(string $scope = 'user.info.basic,video.list,video.publish'): void
    {
        CrmSetting::set('tiktok_content_client_key', 'ck');
        CrmSetting::set('tiktok_content_client_secret', 'cs');
        CrmSetting::set('tiktok_content_tokens', Crypt::encryptString((string) json_encode([
            'access_token' => 'tt-access',
            'refresh_token' => 'tt-refresh',
            'open_id' => 'open1',
            'scope' => $scope,
            'expires_at' => now()->addHours(2)->toIso8601String(),
            'refresh_expires_at' => now()->addDays(100)->toIso8601String(),
            'display_name' => 'JUNSO STORE',
        ])));
    }

    private function schedule(ContentPlannerItem $item, string $platform, string $minutesFromNow = '-1'): SocialPost
    {
        return SocialPost::query()->create([
            'content_planner_item_id' => $item->id,
            'platform' => $platform,
            'scheduled_at' => now()->addMinutes((int) $minutesFromNow),
            'caption' => 'Caption '.$platform,
            'status' => SocialPost::SCHEDULED,
            'tiktok_settings' => $platform === SocialPost::TIKTOK ? [
                'privacy_level' => 'SELF_ONLY',
                'allow_comment' => true,
                'allow_duet' => false,
                'allow_stitch' => false,
                'brand_organic' => false,
                'brand_content' => false,
                'consent_at' => now()->toIso8601String(),
            ] : null,
        ]);
    }

    private function fakeCreatorInfo(array $options = ['SELF_ONLY']): array
    {
        return ['data' => [
            'creator_nickname' => 'JUNSO STORE',
            'creator_username' => 'junso.store',
            'privacy_level_options' => $options,
            'comment_disabled' => false,
            'duet_disabled' => false,
            'stitch_disabled' => false,
            'max_video_post_duration_sec' => 600,
        ], 'error' => ['code' => 'ok', 'message' => '']];
    }

    public function test_karyawan_tanpa_izin_hanya_bisa_melihat_jadwal(): void
    {
        $item = $this->item();
        $karyawan = $this->user(UserRole::Karyawan);

        $this->actingAs($karyawan)->getJson("/tasks/content-planner/items/{$item->id}/social")
            ->assertOk()
            ->assertJsonPath('can_edit', false)
            ->assertJsonPath('item.platforms', ['instagram', 'facebook', 'tiktok'])
            ->assertJsonPath('publish_enabled_here', false)
            ->assertJsonPath('connections.threads.ready', false)
            ->assertJsonPath('limits.daily_limit.threads', 250);

        $this->actingAs($karyawan)->postJson("/tasks/content-planner/items/{$item->id}/social/posts", [
            'platform' => 'instagram', 'date' => '2026-12-19', 'time' => '15:00',
        ])->assertForbidden()->assertJsonPath('access_required', true);
    }

    public function test_karyawan_berizin_mengunggah_video_bertahap(): void
    {
        $item = $this->item();
        $karyawan = $this->user(UserRole::Karyawan, [Permission::ContentPlannerManage]);
        $url = "/tasks/content-planner/items/{$item->id}/social/video/chunk";

        $this->actingAs($karyawan)->post($url, [
            'upload_id' => 'upload_abc123', 'chunk_index' => 0, 'total_chunks' => 2,
            'file_name' => 'reels.mp4', 'duration' => '45.5', 'width' => 1080, 'height' => 1920,
            'chunk' => UploadedFile::fake()->createWithContent('reels.mp4.part', str_repeat('a', 1000)),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('complete', false);

        $this->actingAs($karyawan)->post($url, [
            'upload_id' => 'upload_abc123', 'chunk_index' => 1, 'total_chunks' => 2,
            'file_name' => 'reels.mp4', 'duration' => '45.5', 'width' => 1080, 'height' => 1920,
            'chunk' => UploadedFile::fake()->createWithContent('reels.mp4.part', str_repeat('b', 500)),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('complete', true)->assertJsonPath('video.size', 1500);

        $video = ContentPlannerVideo::query()->where('content_planner_item_id', $item->id)->firstOrFail();
        $this->assertSame(45.5, $video->duration_seconds);
        $this->assertSame(1920, $video->height);
        Storage::disk('local')->assertExists($video->path);
        $this->assertSame(str_repeat('a', 1000).str_repeat('b', 500), Storage::disk('local')->get($video->path));
    }

    public function test_jadwal_tiap_platform_bisa_beda_jam_dan_mengikuti_aturan(): void
    {
        $owner = $this->user(UserRole::Owner);
        $item = $this->item(['approval_status' => null]);
        $url = "/tasks/content-planner/items/{$item->id}/social/posts";

        // Belum disetujui.
        $this->actingAs($owner)->postJson($url, ['platform' => 'instagram', 'date' => '2026-12-19', 'time' => '15:00'])
            ->assertStatus(422)->assertJsonValidationErrors('platform');

        $item->update(['approval_status' => 'APPROVED']);

        // Belum ada video.
        $this->actingAs($owner)->postJson($url, ['platform' => 'instagram', 'date' => '2026-12-19', 'time' => '15:00'])
            ->assertStatus(422)->assertJsonValidationErrors('platform');

        $this->video($item, 120);

        // Jam yang sudah lewat ditolak.
        $this->actingAs($owner)->postJson($url, ['platform' => 'instagram', 'date' => '2026-12-18', 'time' => '09:00'])
            ->assertStatus(422)->assertJsonValidationErrors('time');

        $this->actingAs($owner)->postJson($url, ['platform' => 'instagram', 'date' => '2026-12-19', 'time' => '15:00', 'caption' => 'Caption IG'])
            ->assertCreated()->assertJsonPath('post.time', '15:00')->assertJsonPath('post.status', 'scheduled');

        // Jam terlalu berdekatan (< 15 menit) di platform yang sama ditolak, sedangkan jam lain (>= 15 menit) bisa ditambahkan.
        $this->actingAs($owner)->postJson($url, ['platform' => 'instagram', 'date' => '2026-12-19', 'time' => '15:05'])
            ->assertStatus(422)->assertJsonValidationErrors('time');

        $secondSlot = $this->actingAs($owner)->postJson($url, ['platform' => 'instagram', 'date' => '2026-12-19', 'time' => '19:00'])
            ->assertCreated()->assertJsonPath('post.time', '19:00');
        $this->actingAs($owner)->postJson("{$url}/{$secondSlot->json('post.id')}/cancel")->assertOk();

        // Reels Facebook maksimal 90 detik, video ini 120 detik.
        $this->actingAs($owner)->postJson($url, ['platform' => 'facebook', 'date' => '2026-12-19', 'time' => '19:00'])
            ->assertStatus(422)->assertJsonValidationErrors('platform');

        $post = SocialPost::query()->firstOrFail();
        $this->assertSame('2026-12-19 08:00:00', $post->scheduled_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('SCHEDULE POST', $item->fresh()->status);
        $this->assertTrue(ContentPlannerLog::query()->where('action', 'post_schedule')->exists());

        // Ubah jam lalu batalkan.
        $this->actingAs($owner)->putJson("{$url}/{$post->id}", ['date' => '2026-12-20', 'time' => '08:30', 'caption' => 'Baru'])
            ->assertOk()->assertJsonPath('post.date', '2026-12-20')->assertJsonPath('post.time', '08:30');
        $this->actingAs($owner)->postJson("{$url}/{$post->id}/cancel")->assertOk()->assertJsonPath('post.status', 'cancelled');
    }

    public function test_tiktok_wajib_pilih_privasi_dan_persetujuan(): void
    {
        $owner = $this->user(UserRole::Owner);
        $item = $this->item();
        $this->video($item, 30);
        $this->connectTikTok();
        Http::fake(['open.tiktokapis.com/v2/post/publish/creator_info/query/' => Http::response($this->fakeCreatorInfo(['SELF_ONLY']))]);
        $url = "/tasks/content-planner/items/{$item->id}/social/posts";

        $this->actingAs($owner)->postJson($url, ['platform' => 'tiktok', 'date' => '2026-12-19', 'time' => '19:00'])
            ->assertStatus(422)->assertJsonValidationErrors(['tiktok.privacy_level', 'tiktok.consent']);

        $this->actingAs($owner)->postJson($url, [
            'platform' => 'tiktok', 'date' => '2026-12-19', 'time' => '19:00',
            'tiktok' => ['privacy_level' => 'PUBLIC_TO_EVERYONE', 'consent' => true],
        ])->assertStatus(422)->assertJsonValidationErrors('tiktok.privacy_level');

        $this->actingAs($owner)->postJson($url, [
            'platform' => 'tiktok', 'date' => '2026-12-19', 'time' => '19:00',
            'tiktok' => ['privacy_level' => 'SELF_ONLY', 'brand_content' => true, 'consent' => true],
        ])->assertStatus(422)->assertJsonValidationErrors('tiktok.privacy_level');

        $this->actingAs($owner)->postJson($url, [
            'platform' => 'tiktok', 'date' => '2026-12-19', 'time' => '19:00',
            'tiktok' => ['privacy_level' => 'SELF_ONLY', 'allow_comment' => true, 'consent' => true],
        ])->assertCreated()->assertJsonPath('post.tiktok.privacy_level', 'SELF_ONLY')->assertJsonPath('post.tiktok.creator_nickname', 'JUNSO STORE');
    }

    public function test_saran_jam_memakai_data_views_dan_tidak_bertabrakan(): void
    {
        foreach ([[8, 9, 100], [15, 12, 900], [19, 12, 600], [12, 6, 300]] as [$hour, $count, $views]) {
            for ($i = 0; $i < $count; $i++) {
                ContentPost::query()->create([
                    'platform' => 'tiktok',
                    'title' => "Video {$hour}-{$i}",
                    'posted_at' => Carbon::parse('2026-11-0'.(($i % 9) + 1)." {$hour}:00:00", 'Asia/Jakarta')->utc(),
                    'views' => $views,
                    'account_type' => 'official',
                    'source' => 'tiktok',
                ]);
            }
        }

        $out = app(PostingTimeAdvisor::class)->suggest('2026-12-19', ['instagram', 'facebook', 'tiktok']);

        $this->assertSame('15:00', $out['tiktok']['time']);
        $this->assertSame('19:00', $out['instagram']['time']);
        $this->assertNotContains($out['facebook']['time'], ['15:00', '19:00']);
        $this->assertStringContainsString('dipakai data TikTok', $out['instagram']['reason']);

        // Jadwal Instagram lain di jam 19 membuat saran Instagram bergeser.
        $other = $this->item(['title' => 'Konten lain']);
        SocialPost::query()->create([
            'content_planner_item_id' => $other->id, 'platform' => 'instagram',
            'scheduled_at' => Carbon::parse('2026-12-19 19:00', 'Asia/Jakarta')->utc(), 'status' => 'scheduled',
        ]);
        $again = app(PostingTimeAdvisor::class)->suggest('2026-12-19', ['instagram']);
        $this->assertNotSame('19:00', $again['instagram']['time']);
    }

    public function test_mesin_posting_tidak_jalan_tanpa_izin_server(): void
    {
        $item = $this->item();
        $this->video($item);
        $this->connectMeta();
        $post = $this->schedule($item, SocialPost::INSTAGRAM);
        Http::fake();

        $this->artisan('crm:social-publish')->expectsOutputToContain('dilewati')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame(SocialPost::SCHEDULED, $post->fresh()->status);
    }

    public function test_posting_instagram_sampai_tayang_dan_planner_ditandai_posted(): void
    {
        config(['services.social_publish.enabled' => true]);
        $item = $this->item();
        $this->video($item);
        $this->connectMeta();
        $post = $this->schedule($item, SocialPost::INSTAGRAM);
        $statusCalls = 0;
        $uploaded = null;

        Http::fake(function (Request $request) use (&$statusCalls, &$uploaded) {
            $url = $request->url();
            if (str_contains($url, '/ig1/media_publish')) {
                return Http::response(['id' => 'media99']);
            }
            if (str_contains($url, '/ig1/media')) {
                return Http::response(['id' => 'cont1', 'uri' => 'https://rupload.facebook.com/ig-api-upload/v27.0/cont1']);
            }
            if (str_contains($url, 'rupload.facebook.com')) {
                $uploaded = [$request->header('Authorization')[0], $request->header('file_size')[0], $request->body()];

                return Http::response(['success' => true, 'message' => 'Upload successful.']);
            }
            if (str_contains($url, '/cont1?')) {
                $statusCalls++;

                return Http::response(['status_code' => $statusCalls === 1 ? 'IN_PROGRESS' : 'FINISHED']);
            }
            if (str_contains($url, '/media99?')) {
                return Http::response(['permalink' => 'https://www.instagram.com/reel/abc/']);
            }

            return Http::response([], 404);
        });

        $this->artisan('crm:social-publish')->assertSuccessful();
        $this->assertSame(SocialPost::PROCESSING, $post->fresh()->status);
        $this->assertSame('cont1', $post->fresh()->external_id);

        $this->artisan('crm:social-publish')->assertSuccessful();
        $post->refresh();
        $this->assertSame(SocialPost::PUBLISHED, $post->status);
        $this->assertSame('https://www.instagram.com/reel/abc/', $post->post_url);
        $this->assertSame('POSTED', $item->fresh()->status);
        $this->assertSame('https://www.instagram.com/reel/abc/', $item->fresh()->post_link);

        $this->assertSame(['OAuth page-token', '2048', str_repeat('v', 2048)], $uploaded);
    }

    public function test_posting_facebook_reels(): void
    {
        config(['services.social_publish.enabled' => true]);
        $item = $this->item();
        $this->video($item, 30);
        $this->connectMeta(false);
        $post = $this->schedule($item, SocialPost::FACEBOOK);

        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, '/page1/video_reels')) {
                return $request['upload_phase'] === 'start'
                    ? Http::response(['video_id' => 'vid7', 'upload_url' => 'https://rupload.facebook.com/video-upload/vid7'])
                    : Http::response(['success' => true]);
            }
            if (str_contains($url, 'rupload.facebook.com/video-upload/v27.0/vid7')) {
                return Http::response(['success' => true]);
            }
            if (str_contains($url, '/vid7?')) {
                return Http::response(['status' => ['video_status' => 'ready', 'publishing_phase' => ['status' => 'complete', 'publish_status' => 'published']], 'permalink_url' => '/reel/777']);
            }

            return Http::response([], 404);
        });

        $this->artisan('crm:social-publish')->assertSuccessful();

        $post->refresh();
        $this->assertSame(SocialPost::PUBLISHED, $post->status);
        $this->assertSame('https://www.facebook.com/reel/777', $post->post_url);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/page1/video_reels') && $r['upload_phase'] === 'finish'
            && $r['video_state'] === 'PUBLISHED' && $r['description'] === 'Caption facebook');
    }

    public function test_posting_tiktok_dengan_unggah_file(): void
    {
        config(['services.social_publish.enabled' => true]);
        $item = $this->item();
        $this->video($item, 30);
        $this->connectTikTok();
        $post = $this->schedule($item, SocialPost::TIKTOK);

        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, '/creator_info/query/')) {
                return Http::response($this->fakeCreatorInfo());
            }
            if (str_contains($url, '/video/init/')) {
                return Http::response(['data' => ['publish_id' => 'pub1', 'upload_url' => 'https://open-upload.tiktokapis.com/video/?upload_id=1'], 'error' => ['code' => 'ok']]);
            }
            if (str_contains($url, 'open-upload.tiktokapis.com')) {
                return Http::response('', 201);
            }
            if (str_contains($url, '/status/fetch/')) {
                return Http::response(['data' => ['status' => 'PUBLISH_COMPLETE', 'publicaly_available_post_id' => [7123]], 'error' => ['code' => 'ok']]);
            }

            return Http::response([], 404);
        });

        $this->artisan('crm:social-publish')->assertSuccessful();

        $post->refresh();
        $this->assertSame(SocialPost::PUBLISHED, $post->status, (string) $post->last_error);
        $this->assertSame('https://www.tiktok.com/@junso.store/video/7123', $post->post_url);

        Http::assertSent(function (Request $r) {
            if (! str_contains($r->url(), '/video/init/')) {
                return false;
            }
            $d = $r->data();

            return $d['post_info']['privacy_level'] === 'SELF_ONLY'
                && $d['post_info']['disable_comment'] === false
                && $d['post_info']['disable_duet'] === true
                && $d['post_info']['brand_content_toggle'] === false
                && $d['source_info'] === ['source' => 'FILE_UPLOAD', 'video_size' => 2048, 'chunk_size' => 2048, 'total_chunk_count' => 1];
        });
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'open-upload.tiktokapis.com')
            && $r->method() === 'PUT'
            && $r->header('Content-Range')[0] === 'bytes 0-2047/2048');
    }

    public function test_pembagian_potongan_tiktok_sesuai_aturan(): void
    {
        $this->assertSame([3_000_000, 1], TikTokPublisher::chunkPlan(3_000_000));
        $this->assertSame([50_000_000, 1], TikTokPublisher::chunkPlan(50_000_000));
        $this->assertSame([10_000_000, 15], TikTokPublisher::chunkPlan(155_000_123));
    }

    public function test_posting_gagal_dicatat_dan_bisa_dicoba_lagi(): void
    {
        config(['services.social_publish.enabled' => true]);
        $owner = $this->user(UserRole::Owner);
        $item = $this->item();
        $this->video($item);
        $this->connectMeta();
        $post = $this->schedule($item, SocialPost::INSTAGRAM);

        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, '/ig1/media')) {
                return Http::response(['id' => 'cont1', 'uri' => 'https://rupload.facebook.com/ig-api-upload/v27.0/cont1']);
            }
            if (str_contains($url, 'rupload.facebook.com')) {
                return Http::response(['success' => true]);
            }

            return Http::response(['status_code' => 'ERROR', 'status' => 'Format video tidak didukung']);
        });

        $this->artisan('crm:social-publish')->assertSuccessful();

        $post->refresh();
        $this->assertSame(SocialPost::FAILED, $post->status);
        $this->assertStringContainsString('ERROR', (string) $post->last_error);
        $this->assertTrue(SystemAlert::query()->where('code', 'social.publish_failed')->exists());
        $this->assertTrue(ContentPlannerLog::query()->where('action', 'auto_post_failed')->exists());

        $this->actingAs($owner)->postJson("/tasks/content-planner/items/{$item->id}/social/posts/{$post->id}/retry")
            ->assertOk()->assertJsonPath('post.status', 'scheduled');
    }

    public function test_tanpa_sambungan_posting_gagal_dengan_pesan_jelas(): void
    {
        config(['services.social_publish.enabled' => true]);
        $item = $this->item();
        $this->video($item);
        $post = $this->schedule($item, SocialPost::INSTAGRAM);
        Http::fake();

        $this->artisan('crm:social-publish')->assertSuccessful();

        $this->assertSame(SocialPost::FAILED, $post->fresh()->status);
        $this->assertStringContainsString('belum tersambung', (string) $post->fresh()->last_error);
        Http::assertNothingSent();
    }

    public function test_scope_posting_tiktok_hanya_diminta_bila_diaktifkan(): void
    {
        $this->connectTikTok('user.info.basic,video.list');
        $service = app(TikTokContentService::class);

        $this->assertSame('user.info.basic,video.list', $service->scopes());
        $this->assertFalse($service->canPublish());

        CrmSetting::set('tiktok_publish_enabled', '1');
        $this->assertSame('user.info.basic,video.list,video.publish', $service->scopes());
    }

    public function test_menyambungkan_meta_mengambil_halaman_dan_instagram(): void
    {
        $admin = $this->user(UserRole::Administrator);
        CrmSetting::set('meta_app_id', '123');
        CrmSetting::set('meta_app_secret', 'rahasia');

        $connect = $this->actingAs($admin)->get('/settings/meta/connect');
        $connect->assertRedirect();
        $location = (string) $connect->headers->get('Location');
        $this->assertStringStartsWith('https://www.facebook.com/v27.0/dialog/oauth?', $location);
        $this->assertStringContainsString('instagram_content_publish', urldecode($location));
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'oauth/access_token') && str_contains($url, 'fb_exchange_token')) {
                return Http::response(['access_token' => 'long-user', 'expires_in' => 5183944]);
            }
            if (str_contains($url, 'oauth/access_token')) {
                return Http::response(['access_token' => 'short-user']);
            }
            if (str_contains($url, 'me/accounts')) {
                return Http::response(['data' => [
                    ['id' => 'p1', 'name' => 'Halaman Lain', 'access_token' => 'pt1'],
                    ['id' => 'p2', 'name' => 'Junso Official', 'access_token' => 'pt2'],
                ]]);
            }
            if (str_contains($url, '/p2?')) {
                return Http::response(['instagram_business_account' => ['id' => 'ig2', 'username' => 'junso.official'], 'id' => 'p2']);
            }

            return Http::response(['id' => 'p1']);
        });

        $this->actingAs($admin)->get('/settings/meta/callback?state='.$query['state'].'&code=abc')
            ->assertRedirect(route('settings.index'))
            ->assertSessionHas('success');

        $status = app(MetaConnectionService::class)->status();
        $this->assertTrue($status['connected']);
        $this->assertSame('Junso Official', $status['page_name']);
        $this->assertSame('junso.official', $status['ig_username']);
        $this->assertCount(2, $status['pages']);
        $this->assertStringNotContainsString('pt2', json_encode($status));
        $this->assertStringNotContainsString('long-user', (string) CrmSetting::get('meta_connection'));
    }

    public function test_setelan_api_menyimpan_rahasia_meta_terenkripsi(): void
    {
        $admin = $this->user(UserRole::Administrator);

        $this->actingAs($admin)->get('/settings')->assertOk()
            ->assertInertia(fn ($page) => $page->has('metaConnection')->where('metaConnection.connected', false));

        $this->actingAs($admin)->put('/settings', [
            'shopee_env' => 'production', 'tiktok_env' => 'production', 'ai_provider' => 'local', 'auto_sync_stock' => true,
            'meta_app_id' => '987', 'meta_app_secret' => 'super-rahasia', 'tiktok_publish_enabled' => true,
        ])->assertSessionHasNoErrors();

        $this->assertSame('987', CrmSetting::get('meta_app_id'));
        $this->assertStringStartsWith('enc:', (string) CrmSetting::get('meta_app_secret'));
        $this->assertSame('1', CrmSetting::get('tiktok_publish_enabled'));
    }
}
