<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\AiSchedulePlan;
use App\Models\AiScheduleSlot;
use App\Models\ContentPlannerItem;
use App\Models\ContentPlannerVideo;
use App\Models\ContentPost;
use App\Models\CrmSetting;
use App\Models\SocialBroadcast;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\Social\Broadcast\BroadcastPublishService;
use App\Services\Social\FirstCommentService;
use App\Services\Social\GoogleSheetsSyncService;
use App\Services\Social\UploadRules;
use App\Services\TikTokContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;
use ZipArchive;

/** Upload Konten: unggah bertahap, format per platform, story, carousel campuran, draf TikTok, komentar pertama, kuota, dan spreadsheet. */
class UploadContentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow(Carbon::parse('2026-12-22 03:00:00', 'UTC')); // 10.00 WIB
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

    private function connectTikTok(string $scope): void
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
        ])));
    }

    /** Isi MP4 kecil yang lolos cek tanda tangan file. */
    private function mp4Bytes(int $size = 3000): string
    {
        return str_pad("\x00\x00\x00\x18ftypmp42", $size, "\x00");
    }

    /** Unggah lewat potongan seperti di browser. */
    private function chunked(User $user, string $name, string $bytes, int $chunk = 1000): string
    {
        $id = 'abcdEFGH1234ijklMNOP'.substr(md5($name.microtime()), 0, 8);
        $parts = str_split($bytes, $chunk);
        $path = '';
        foreach ($parts as $i => $part) {
            $res = $this->actingAs($user)->post('/agen/upload/chunk', [
                'upload_id' => $id,
                'index' => $i,
                'total' => count($parts),
                'name' => $name,
                'size' => strlen($bytes),
                'chunk' => UploadedFile::fake()->createWithContent('chunk', $part),
            ], ['Accept' => 'application/json'])->assertOk();
            $path = (string) ($res->json('path') ?? '');
        }

        return $path;
    }

    private function pngBytes(): string
    {
        $img = imagecreatetruecolor(1080, 1350);
        ob_start();
        imagepng($img);
        imagedestroy($img);

        return (string) ob_get_clean();
    }

    public function test_unggah_bertahap_berurutan_dan_isi_file_dicek(): void
    {
        Http::fake();
        $owner = $this->user(UserRole::Owner);
        $path = $this->chunked($owner, 'hook.mp4', $this->mp4Bytes());
        $this->assertStringStartsWith("social-uploads/{$owner->id}/", $path);
        Storage::disk('local')->assertExists($path);

        // Potongan tidak berurutan ditolak.
        $this->actingAs($owner)->post('/agen/upload/chunk', [
            'upload_id' => 'zzzzzzzzzzzzzzzzzzzz', 'index' => 1, 'total' => 2, 'name' => 'a.mp4', 'size' => 2000,
            'chunk' => UploadedFile::fake()->createWithContent('chunk', str_repeat('a', 1000)),
        ], ['Accept' => 'application/json'])->assertStatus(409);

        // File yang bukan video ditolak walau namanya .mp4.
        $this->actingAs($owner)->post('/agen/upload/chunk', [
            'upload_id' => 'yyyyyyyyyyyyyyyyyyyy', 'index' => 0, 'total' => 1, 'name' => 'palsu.mp4', 'size' => 1000,
            'chunk' => UploadedFile::fake()->createWithContent('chunk', str_repeat('a', 1000)),
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // Akun nonaktif dikeluarkan sebelum bisa mengunggah.
        $staff = $this->user(UserRole::Karyawan);
        $staff->forceFill(['is_active' => false])->save();
        $this->actingAs($staff)->post('/agen/upload/chunk', [
            'upload_id' => 'xxxxxxxxxxxxxxxxxxxx', 'index' => 0, 'total' => 1, 'name' => 'a.mp4', 'size' => 10,
            'chunk' => UploadedFile::fake()->createWithContent('chunk', 'aaaaaaaaaa'),
        ], ['Accept' => 'application/json'])->assertRedirect();
    }

    public function test_video_untuk_story_facebook_reels_instagram_dan_draf_tiktok(): void
    {
        Http::fake();
        $owner = $this->user(UserRole::Owner);
        $path = $this->chunked($owner, 'hook.mp4', $this->mp4Bytes());

        $this->actingAs($owner)->post('/agen/upload/draft', [
            'kind' => 'video',
            'title' => 'Rutinitas pagi 30 detik',
            'start_date' => '2026-12-23',
            'platforms' => ['facebook', 'instagram', 'tiktok'],
            'formats' => ['facebook' => 'story', 'instagram' => 'reels', 'tiktok' => 'draf'],
            'media' => [['path' => $path, 'type' => 'video', 'name' => 'hook.mp4', 'duration' => 28, 'width' => 1080, 'height' => 1920]],
        ])->assertSessionHas('success');

        $plan = AiSchedulePlan::query()->with('slots')->sole();
        $item = ContentPlannerItem::query()->sole();
        $video = ContentPlannerVideo::query()->sole();
        $this->assertSame($item->id, $plan->content_planner_item_id);
        $this->assertNull($item->approval_status, 'Konten tetap menunggu persetujuan.');
        $this->assertSame(28.0, (float) $video->duration_seconds);
        Storage::disk('local')->assertMissing($path);
        $this->assertSame(['facebook' => 'story', 'instagram' => 'reels', 'tiktok' => 'draf'], $plan->slots->pluck('format', 'platform')->sortKeys()->all());

        // Story Facebook: disetujui, konten ikut APPROVED, video disalin ke mesin postingan umum.
        $fb = $plan->slots->firstWhere('platform', 'facebook');
        $this->actingAs($owner)->post("/agen/upload/slots/{$fb->id}/approve")->assertSessionHas('success');
        $story = SocialBroadcast::query()->where('platform', 'facebook')->sole();
        $this->assertSame([SocialBroadcast::STORY, true], [$story->format, $story->hasVideo()]);
        $this->assertNotSame($video->path, $story->imagePaths()[0]);
        Storage::disk('local')->assertExists($story->imagePaths()[0]);
        $this->assertSame('APPROVED', $item->fresh()->approval_status);

        // Draf TikTok tidak meminta pilihan privasi.
        $tt = $plan->slots->firstWhere('platform', 'tiktok');
        $this->actingAs($owner)->post("/agen/upload/slots/{$tt->id}/approve")->assertSessionHas('success');
        $this->assertSame(SocialBroadcast::DRAF, SocialBroadcast::query()->where('platform', 'tiktok')->sole()->format);
    }

    public function test_aturan_format_menolak_video_terlalu_panjang_untuk_reels_facebook(): void
    {
        Http::fake();
        $owner = $this->user(UserRole::Owner);
        $path = $this->chunked($owner, 'panjang.mp4', $this->mp4Bytes());

        $this->actingAs($owner)->post('/agen/upload/draft', [
            'kind' => 'video',
            'title' => 'Video panjang',
            'start_date' => '2026-12-23',
            'platforms' => ['facebook'],
            'formats' => ['facebook' => 'reels'],
            'media' => [['path' => $path, 'type' => 'video', 'duration' => 120, 'width' => 1080, 'height' => 1920]],
        ])->assertSessionHas('error', fn (string $m) => str_contains($m, '3 detik sampai 1 menit 30 detik'));
        $this->assertSame(0, AiSchedulePlan::query()->count());

        $problems = UploadRules::problems('video', 'instagram', 'story', [['type' => 'video', 'duration' => 20, 'width' => 1920, 'height' => 1080, 'size' => 1000]]);
        $this->assertSame(['warning'], array_column($problems, 'level'));
        $this->assertNotEmpty(UploadRules::problems('teks', 'instagram', 'feed', []));
    }

    public function test_carousel_campuran_instagram_diproses_sampai_tayang(): void
    {
        $owner = $this->user(UserRole::Owner);
        $this->connectMeta();
        $photo = $this->chunked($owner, 'foto.png', $this->pngBytes(), 4_000_000);
        $clip = $this->chunked($owner, 'klip.mp4', $this->mp4Bytes());

        $this->actingAs($owner)->post('/agen/upload/draft', [
            'kind' => 'campuran',
            'title' => 'Before after Face Wash',
            'start_date' => '2026-12-23',
            'platforms' => ['instagram', 'facebook'],
            'media' => $media = [
                ['path' => $photo, 'type' => 'image', 'width' => 1080, 'height' => 1350],
                ['path' => $clip, 'type' => 'video', 'duration' => 12, 'width' => 1080, 'height' => 1350],
            ],
        ])->assertSessionHas('error', fn (string $m) => str_contains($m, 'Facebook tidak menerima'));
        $this->actingAs($owner)->post('/agen/upload/draft', [
            'kind' => 'campuran', 'title' => 'Before after Face Wash', 'start_date' => '2026-12-23', 'platforms' => ['instagram'], 'media' => $media,
        ])->assertSessionHas('success');

        $plan = AiSchedulePlan::query()->with('slots')->sole();
        $this->assertSame(['instagram'], $plan->slots->pluck('platform')->all());
        $this->assertStringEndsWith('.jpg', $plan->images[0]);
        $this->assertStringEndsWith('.mp4', $plan->images[1]);
        $this->actingAs($owner)->get("/agen/upload/plans/{$plan->id}/media/1")->assertOk()->assertHeader('Content-Type', 'video/mp4');

        $slot = $plan->slots->first();
        $this->actingAs($owner)->post("/agen/upload/slots/{$slot->id}/approve")->assertSessionHas('success');
        $b = SocialBroadcast::query()->sole();
        $this->assertSame(SocialBroadcast::CAROUSEL, $b->format);

        $childStatus = 'IN_PROGRESS';
        $calls = [];
        Http::fake(function (Request $request) use (&$childStatus, &$calls) {
            $url = $request->url();
            $calls[] = $request->method().' '.parse_url($url, PHP_URL_PATH).' '.($request->data()['media_type'] ?? '');
            if (str_ends_with((string) parse_url($url, PHP_URL_PATH), '/ig1/media')) {
                return Http::response(['id' => ($request->data()['media_type'] ?? '') === 'CAROUSEL' ? 'parent1' : 'child'.count($calls)]);
            }
            if (str_contains($url, 'media_publish')) {
                return Http::response(['id' => 'media99']);
            }
            if (str_contains($url, '/parent1')) {
                return Http::response(['status_code' => 'FINISHED']);
            }
            if (str_contains($url, '/media99')) {
                return Http::response(['permalink' => 'https://www.instagram.com/p/abc/']);
            }

            return Http::response(['status_code' => $childStatus]);
        });
        config(['services.social_publish.enabled' => true]);
        $b->forceFill(['scheduled_at' => now()->subMinute()])->save();

        app(BroadcastPublishService::class)->run();
        $b->refresh();
        $this->assertSame(SocialBroadcast::PROCESSING, $b->status);
        $this->assertStringStartsWith('children:', (string) $b->external_id);
        $this->assertTrue(collect($calls)->contains(fn (string $c) => str_ends_with($c, ' VIDEO')), 'Video dikirim sebagai anak carousel VIDEO.');

        $childStatus = 'FINISHED';
        app(BroadcastPublishService::class)->run();
        $this->assertSame('parent1', $b->fresh()->external_id);
        app(BroadcastPublishService::class)->run();
        $b->refresh();
        $this->assertSame([SocialBroadcast::PUBLISHED, 'media99', 'https://www.instagram.com/p/abc/'], [$b->status, $b->remote_post_id, $b->post_url]);
    }

    public function test_story_video_facebook_dan_draf_tiktok_dikirim_ke_platform(): void
    {
        $this->connectMeta();
        $this->connectTikTok('user.info.basic,video.list,video.upload');
        Storage::disk('local')->put('social-broadcasts/videos/202612/a.mp4', $this->mp4Bytes(5000));
        $story = SocialBroadcast::query()->create(['format' => SocialBroadcast::STORY, 'platform' => 'facebook', 'images' => ['social-broadcasts/videos/202612/a.mp4'], 'scheduled_at' => now()->subMinute(), 'status' => SocialBroadcast::SCHEDULED]);
        $draft = SocialBroadcast::query()->create(['format' => SocialBroadcast::DRAF, 'platform' => 'tiktok', 'title' => 'Hook', 'images' => ['social-broadcasts/videos/202612/a.mp4'], 'scheduled_at' => now()->subMinute(), 'status' => SocialBroadcast::SCHEDULED]);

        $sent = [];
        Http::fake(function (Request $request) use (&$sent) {
            $url = $request->url();
            $sent[] = $request->method().' '.$url;
            if (str_contains($url, 'video_stories') && ($request->data()['upload_phase'] ?? '') === 'start') {
                return Http::response(['video_id' => 'v1', 'upload_url' => 'https://rupload.facebook.com/video-upload/v27.0/v1']);
            }
            if (str_contains($url, 'rupload.facebook.com')) {
                return Http::response(['success' => true]);
            }
            if (str_contains($url, 'video_stories')) {
                return Http::response(['success' => true, 'post_id' => 'story1']);
            }
            if (str_contains($url, '/inbox/video/init/')) {
                return Http::response(['data' => ['publish_id' => 'pub1', 'upload_url' => 'https://open-upload.tiktokapis.com/upload/?id=1'], 'error' => ['code' => 'ok']]);
            }
            if (str_contains($url, 'open-upload.tiktokapis.com')) {
                return Http::response('', 201);
            }
            if (str_contains($url, '/status/fetch/')) {
                return Http::response(['data' => ['status' => 'SEND_TO_USER_INBOX'], 'error' => ['code' => 'ok']]);
            }

            return Http::response([], 404);
        });
        config(['services.social_publish.enabled' => true]);

        app(BroadcastPublishService::class)->run();

        $this->assertSame([SocialBroadcast::PUBLISHED, 'story1'], [$story->fresh()->status, $story->fresh()->remote_post_id]);
        $this->assertSame(SocialBroadcast::PUBLISHED, $draft->fresh()->status);
        $this->assertTrue(collect($sent)->contains(fn (string $s) => str_starts_with($s, 'PUT https://open-upload.tiktokapis.com')));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'rupload.facebook.com') && $r->header('file_size') === ['5000'] && $r->header('Authorization') === ['OAuth page-token']);
    }

    public function test_komentar_pertama_dikirim_sekali_setelah_tayang_dan_tidak_untuk_story(): void
    {
        $owner = $this->user(UserRole::Owner);
        $this->connectMeta();
        $plan = AiSchedulePlan::query()->create(['title' => 'Promo', 'media_kind' => 'foto', 'images' => ['x.jpg'], 'status' => 'dijadwalkan', 'start_date' => '2026-12-22']);
        $broadcast = SocialBroadcast::query()->create(['format' => 'foto', 'platform' => 'instagram', 'status' => 'published', 'remote_post_id' => 'media1', 'published_at' => now()]);
        $slot = $plan->slots()->create(['platform' => 'instagram', 'format' => 'feed', 'status' => AiScheduleSlot::SCHEDULED, 'social_broadcast_id' => $broadcast->id, 'first_comment' => 'Link produk: junso.id/facewash']);
        $draftSlot = $plan->slots()->create(['platform' => 'facebook', 'format' => 'story', 'status' => AiScheduleSlot::DRAFT, 'scheduled_at' => now()->addDay()]);

        Http::fake(['*' => Http::response(['id' => 'c1'])]);
        $this->assertSame(1, app(FirstCommentService::class)->run());
        $this->assertSame(0, app(FirstCommentService::class)->run(), 'Hanya sekali.');
        $this->assertSame([AiScheduleSlot::COMMENT_SENT, 'c1'], [$slot->fresh()->first_comment_status, $slot->fresh()->first_comment_id]);
        Http::assertSent(fn (Request $r) => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/media1/comments') && $r['message'] === 'Link produk: junso.id/facewash');

        $this->actingAs($owner)->put("/agen/upload/slots/{$draftSlot->id}", [
            'caption' => '', 'date' => '2026-12-23', 'time' => '19:00', 'first_comment' => 'Link',
        ])->assertSessionHas('error', fn (string $m) => str_contains($m, 'Reels dan Feed'));
    }

    public function test_halaman_kuota_dan_spreadsheet_meta_dan_tiktok(): void
    {
        $owner = $this->user(UserRole::Owner);
        $viewer = $this->user(UserRole::Karyawan);
        $this->connectMeta();
        Http::fake(['*content_publishing_limit*' => Http::response(['data' => [['quota_usage' => 7, 'config' => ['quota_total' => 100]]]])]);

        $plan = AiSchedulePlan::query()->create(['title' => 'Hook pagi', 'media_kind' => 'foto', 'images' => ['x.jpg'], 'status' => 'draf', 'start_date' => '2026-12-22', 'created_by' => $owner->id]);
        $plan->slots()->create(['platform' => 'instagram', 'format' => 'story', 'status' => 'draf', 'scheduled_at' => now()->addDay(), 'caption' => 'Story pagi']);
        $plan->slots()->create(['platform' => 'tiktok', 'format' => 'draf', 'status' => 'draf', 'scheduled_at' => now()->addDays(2), 'caption' => 'Untuk TikTok']);

        $this->actingAs($owner)->get('/agen/upload')->assertRedirect(route('tasks.index', ['mode' => 'upload']));
        $this->actingAs($owner)->get('/tasks?mode=upload')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->component('tasks/index')
            ->where('filters.mode', 'upload')
            ->where('uploadContent.canEdit', true)
            ->where('uploadContent.quotas.instagram.used', 7)
            ->where('uploadContent.quotas.instagram.limit', 100)
            ->where('uploadContent.quotas.instagram.source', 'api')
            ->where('uploadContent.plans.0.slots.0.format_label', 'Kirim ke draf')
            ->where('uploadContent.plans.0.slots.1.format_label', 'Story')
            ->where('uploadContent.sheet.ready', false));
        $this->actingAs($viewer)->get('/tasks?mode=upload')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('uploadContent.canEdit', false));
        $this->actingAs($viewer)->get('/tasks?mode=chat')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('uploadContent', null));
        $this->actingAs($owner)->getJson('/update-tim/live-pulse?mode=upload')->assertOk()->assertJsonPath('fingerprint', fn (string $f) => str_contains($f, ':upload-'));

        $res = $this->actingAs($viewer)->get('/agen/upload/spreadsheet')->assertOk();
        $file = tempnam(sys_get_temp_dir(), 'x');
        copy($res->baseResponse->getFile()->getPathname(), $file);
        $zip = new ZipArchive;
        $zip->open($file);
        $this->assertStringContainsString('<sheet name="Meta"', (string) $zip->getFromName('xl/workbook.xml'));
        $this->assertStringContainsString('<sheet name="TikTok"', (string) $zip->getFromName('xl/workbook.xml'));
        $meta = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $tiktok = (string) $zip->getFromName('xl/worksheets/sheet2.xml');
        $zip->close();
        @unlink($file);
        foreach (['FACEBOOK (0 jadwal)', 'INSTAGRAM (1 jadwal)', 'THREADS (0 jadwal)', 'Story foto', 'Menunggu persetujuan', 'Hook pagi'] as $text) {
            $this->assertStringContainsString($text, $meta);
        }
        $this->assertStringNotContainsString('Untuk TikTok', $meta, 'TikTok tidak bercampur dengan Meta.');
        $this->assertStringContainsString('Untuk TikTok', $tiktok);
    }

    public function test_google_sheets_diisi_dengan_kunci_akun_layanan(): void
    {
        $owner = $this->user(UserRole::Owner);
        $cnf = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        $opts = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + (is_file($cnf) ? ['config' => $cnf] : []);
        $key = openssl_pkey_new($opts);
        if ($key === false) {
            $this->markTestSkipped('OpenSSL tidak bisa membuat kunci uji di mesin ini.');
        }
        openssl_pkey_export($key, $pem, null, is_file($cnf) ? ['config' => $cnf] : []);
        Storage::disk('local')->put(GoogleSheetsSyncService::KEY_FILE, (string) json_encode(['client_email' => 'jadwal@junso.iam.gserviceaccount.com', 'private_key' => $pem]));

        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'g-token']),
            'sheets.googleapis.com/v4/spreadsheets/*:batchUpdate' => Http::response([]),
            'sheets.googleapis.com/v4/spreadsheets/*/values:*' => Http::response([]),
            'sheets.googleapis.com/v4/spreadsheets/*' => Http::response(['sheets' => [['properties' => ['title' => 'Sheet1']]]]),
        ]);

        $this->actingAs($owner)->post('/agen/upload/sheets', ['sheet' => 'https://docs.google.com/spreadsheets/d/1AbCdEfGhIjKlMnOpQrStUvWxYz0123456789/edit#gid=0'])
            ->assertSessionHas('success', fn (string $m) => str_contains($m, 'sudah terisi'));

        $this->assertSame('1AbCdEfGhIjKlMnOpQrStUvWxYz0123456789', app(GoogleSheetsSyncService::class)->sheetId());
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), ':batchUpdate') && ! str_contains($r->url(), 'values') && count($r['requests']) === 2);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'values:batchUpdate') && $r['data'][0]['range'] === "'Meta'!A1" && $r['data'][1]['values'][0][0] === 'TIKTOK (0 jadwal)');
        $status = app(GoogleSheetsSyncService::class)->status();
        $this->assertTrue($status['ready']);
        $this->assertSame('jadwal@junso.iam.gserviceaccount.com', $status['client_email']);
        $this->assertArrayNotHasKey('private_key', $status);

        // Karyawan berizin bisa mengatur; tanpa izin ditolak.
        $this->actingAs($this->user(UserRole::Karyawan))->post('/agen/upload/sheets', ['sheet' => ''])->assertForbidden();
        $this->actingAs($this->user(UserRole::Karyawan, [Permission::ContentPlannerManage]))->post('/agen/upload/sheets/sync')->assertSessionHas('success');
    }

    public function test_draf_tiktok_menambah_izin_video_upload_saat_menyambung(): void
    {
        Http::fake();
        $owner = $this->user(UserRole::Owner);
        $this->actingAs($owner)->post('/agen/upload/tiktok-draft', ['enabled' => true])->assertSessionHas('success');
        $this->assertStringContainsString('video.upload', app(TikTokContentService::class)->scopes());
        $this->actingAs($this->user(UserRole::Karyawan, [Permission::ContentPlannerManage]))->post('/agen/upload/tiktok-draft', ['enabled' => false])->assertForbidden();
    }

    public function test_buat_konten_carousel_dijadwalkan_jam_berbeda_per_platform_dengan_caption_tim(): void
    {
        Http::fake();
        $owner = $this->user(UserRole::Owner);
        $this->connectMeta();
        $a = $this->chunked($owner, 'a.png', $this->pngBytes(), 400000);
        $b = $this->chunked($owner, 'b.png', $this->pngBytes(), 400000);

        $this->actingAs($owner)->post('/agen/upload/compose', [
            'type' => 'carousel',
            'title' => '',
            'platforms' => ['facebook', 'instagram'],
            'captions' => ['facebook' => "Rutinitas pagi Junso\nCoba sekarang.", 'instagram' => 'Pagi segar bareng Junso #junso'],
            'comments' => ['instagram' => 'Link produk di bio'],
            'mode' => 'schedule',
            'times' => ['facebook' => '2026-12-22 19:00', 'instagram' => '2026-12-23 12:30'],
            'media' => [
                ['path' => $a, 'type' => 'image', 'name' => 'a.png', 'width' => 1080, 'height' => 1350],
                ['path' => $b, 'type' => 'image', 'name' => 'b.png', 'width' => 1080, 'height' => 1350],
            ],
        ])->assertSessionHas('success');

        $plan = AiSchedulePlan::query()->with('slots')->sole();
        $this->assertSame(['manual', 'carousel', 'Rutinitas pagi Junso'], [$plan->ai_engine, $plan->media_kind, $plan->title]);
        $this->assertSame([AiScheduleSlot::SCHEDULED, AiScheduleSlot::SCHEDULED], $plan->slots->pluck('status')->all());
        $fb = SocialBroadcast::query()->where('platform', 'facebook')->sole();
        $ig = SocialBroadcast::query()->where('platform', 'instagram')->sole();
        $this->assertSame('2026-12-22 12:00', $fb->scheduled_at->utc()->format('Y-m-d H:i'), '19.00 WIB');
        $this->assertSame('2026-12-23 05:30', $ig->scheduled_at->utc()->format('Y-m-d H:i'), '12.30 WIB');
        $this->assertSame([SocialBroadcast::CAROUSEL, 'Pagi segar bareng Junso #junso'], [$ig->format, $ig->caption]);
        $this->assertSame('Link produk di bio', $plan->slots->firstWhere('platform', 'instagram')->first_comment);
        $this->assertNull($plan->slots->firstWhere('platform', 'facebook')->first_comment);
        Storage::disk('local')->assertMissing($a);
    }

    public function test_buat_konten_menolak_isi_yang_tidak_cocok_dan_simpan_draf_tanpa_menayangkan(): void
    {
        Http::fake();
        $owner = $this->user(UserRole::Owner);

        // Teks saja tidak bisa ke Instagram.
        $this->actingAs($owner)->post('/agen/upload/compose', [
            'type' => 'post', 'platforms' => ['facebook', 'instagram'], 'captions' => ['facebook' => 'Halo', 'instagram' => 'Halo'], 'mode' => 'draft',
        ])->assertSessionHas('error', fn (string $m) => str_contains($m, 'Instagram tidak menerima Postingan'));
        // Teks saja wajib ada caption.
        $this->actingAs($owner)->post('/agen/upload/compose', [
            'type' => 'post', 'platforms' => ['facebook'], 'captions' => ['facebook' => ''], 'mode' => 'draft',
        ])->assertSessionHas('error', fn (string $m) => str_contains($m, 'butuh caption'));
        // Jam yang sudah lewat ditolak.
        $this->actingAs($owner)->post('/agen/upload/compose', [
            'type' => 'post', 'platforms' => ['facebook'], 'captions' => ['facebook' => 'Halo'], 'mode' => 'schedule', 'times' => ['facebook' => '2026-12-22 10:02'],
        ])->assertSessionHas('error', fn (string $m) => str_contains($m, 'minimal 5 menit'));
        // Story tidak bisa ke Threads.
        $photo = $this->chunked($owner, 's.png', $this->pngBytes(), 400000);
        $this->actingAs($owner)->post('/agen/upload/compose', [
            'type' => 'story', 'platforms' => ['threads'], 'mode' => 'draft', 'media' => [['path' => $photo, 'type' => 'image', 'name' => 's.png']],
        ])->assertSessionHas('error', fn (string $m) => str_contains($m, 'Threads tidak menerima Story'));
        $this->assertSame(0, AiSchedulePlan::query()->count());
        Storage::disk('local')->assertExists($photo);

        // Simpan draf: tersimpan menunggu persetujuan, tidak ada yang masuk mesin posting.
        $this->actingAs($owner)->post('/agen/upload/compose', [
            'type' => 'post', 'title' => 'Tanya jawab', 'platforms' => ['facebook', 'threads'], 'captions' => ['facebook' => 'Kulit kering pagi hari?', 'threads' => 'Kulit kering?'], 'mode' => 'draft',
        ])->assertSessionHas('success', fn (string $m) => str_contains($m, 'Draf untuk 2 platform'));
        $plan = AiSchedulePlan::query()->with('slots')->sole();
        $this->assertSame([AiScheduleSlot::DRAFT, AiScheduleSlot::DRAFT], $plan->slots->pluck('status')->all());
        $this->assertSame('teks', $plan->media_kind);
        $this->assertSame(0, SocialBroadcast::query()->count());

        // Karyawan tanpa izin menyetujui tidak bisa langsung menjadwalkan.
        $this->actingAs($this->user(UserRole::Karyawan))->post('/agen/upload/compose', [
            'type' => 'post', 'platforms' => ['facebook'], 'captions' => ['facebook' => 'Halo'], 'mode' => 'schedule', 'times' => ['facebook' => '2026-12-23 19:00'],
        ])->assertSessionHas('error', fn (string $m) => str_contains($m, 'perlu disetujui'));
        $this->assertSame(1, AiSchedulePlan::query()->count());
    }

    public function test_buat_konten_reel_posting_sekarang_ke_draf_tiktok_dan_tiktok_langsung_wajib_privasi(): void
    {
        Http::fake();
        $owner = $this->user(UserRole::Owner);
        $video = $this->chunked($owner, 'reel.mp4', $this->mp4Bytes());
        $media = [['path' => $video, 'type' => 'video', 'name' => 'reel.mp4', 'duration' => 20, 'width' => 1080, 'height' => 1920]];

        // TikTok langsung tanpa pilihan privasi dan persetujuan musik ditolak sebelum apa pun disimpan.
        $this->actingAs($owner)->post('/agen/upload/compose', [
            'type' => 'reel', 'platforms' => ['tiktok'], 'tiktok_format' => 'langsung', 'captions' => ['tiktok' => 'Hook'], 'mode' => 'now', 'media' => $media,
        ])->assertSessionHasErrors(['tiktok.privacy_level', 'tiktok.consent']);
        $this->assertSame(0, AiSchedulePlan::query()->count());

        // Posting sekarang ke draf TikTok: 6 menit dari sekarang, konten Content Planner ikut APPROVED.
        $this->actingAs($owner)->post('/agen/upload/compose', [
            'type' => 'reel', 'platforms' => ['tiktok'], 'tiktok_format' => 'draf', 'captions' => ['tiktok' => 'Hook pagi'], 'mode' => 'now', 'media' => $media,
        ])->assertSessionHas('success', fn (string $m) => str_starts_with($m, 'Masuk antrean posting.'));
        $draft = SocialBroadcast::query()->sole();
        $this->assertSame([SocialBroadcast::DRAF, 'tiktok'], [$draft->format, $draft->platform]);
        $this->assertSame('2026-12-22 03:06', $draft->scheduled_at->utc()->format('Y-m-d H:i'));
        $this->assertSame('APPROVED', ContentPlannerItem::query()->sole()->approval_status);
        $this->assertSame('Hook pagi', ContentPlannerItem::query()->sole()->title);
    }

    public function test_tulis_dengan_ai_saran_jam_dan_pratinjau_file_sementara(): void
    {
        Http::fake();
        $owner = $this->user(UserRole::Owner);

        $this->actingAs($owner)->postJson('/agen/upload/ai-caption', ['type' => 'post', 'platforms' => ['facebook']])->assertStatus(422);
        $res = $this->actingAs($owner)->postJson('/agen/upload/ai-caption', ['title' => 'Face Wash pagi', 'type' => 'post', 'platforms' => ['facebook', 'threads']])->assertOk();
        $this->assertSame(['facebook', 'threads'], array_keys($res->json('captions')));
        $this->assertIsBool($res->json('ai'));
        $inactive = $this->user(UserRole::Karyawan);
        $inactive->forceFill(['is_active' => false])->save();
        $this->actingAs($inactive)->postJson('/agen/upload/ai-caption', ['title' => 'x', 'type' => 'post', 'platforms' => ['facebook']])->assertRedirect();

        $times = $this->actingAs($owner)->getJson('/agen/upload/suggest-times?date=2026-12-23&platforms[]=instagram&platforms[]=tiktok')->assertOk()->json('times');
        $this->assertEqualsCanonicalizing(['instagram', 'tiktok'], array_keys($times));

        $path = $this->chunked($owner, 'p.png', $this->pngBytes(), 400000);
        $this->actingAs($owner)->get('/agen/upload/temp?path='.urlencode($path))->assertOk();
        $other = $this->user(UserRole::Owner);
        $this->actingAs($other)->get('/agen/upload/temp?path='.urlencode($path))->assertNotFound();
    }

    public function test_karyawan_mengunggah_sendiri_dan_menunggu_persetujuan_sebelum_tayang(): void
    {
        Http::fake();
        $this->connectMeta();
        $owner = $this->user(UserRole::Owner);
        $editor = $this->user(UserRole::Karyawan, [Permission::ContentPlannerManage]);
        $staff = $this->user(UserRole::Karyawan);
        $video = $this->chunked($staff, 'reel.mp4', $this->mp4Bytes());
        $media = [['path' => $video, 'type' => 'video', 'name' => 'reel.mp4', 'duration' => 20, 'width' => 1080, 'height' => 1920]];

        // Jam usulan yang sudah lewat ditolak.
        $this->actingAs($staff)->post('/agen/upload/compose', [
            'type' => 'reel', 'platforms' => ['instagram'], 'captions' => ['instagram' => 'Rutinitas pagi'], 'mode' => 'draft', 'times' => ['instagram' => '2026-12-22 09:00'], 'media' => $media,
        ])->assertSessionHas('error', fn (string $m) => str_contains($m, 'minimal 5 menit'));

        // Usulan masuk draf dengan jam pilihan karyawan, belum ada yang masuk mesin posting.
        $this->actingAs($staff)->post('/agen/upload/compose', [
            'type' => 'reel', 'title' => 'Rutinitas pagi', 'platforms' => ['facebook', 'instagram'], 'captions' => ['facebook' => 'Pagi segar', 'instagram' => 'Pagi segar #junso'],
            'mode' => 'draft', 'times' => ['facebook' => '2026-12-24 19:00', 'instagram' => '2026-12-24 12:00'], 'media' => $media,
        ])->assertSessionHas('success', fn (string $m) => str_contains($m, 'dikirim untuk disetujui'));
        $plan = AiSchedulePlan::query()->with('slots')->sole();
        $this->assertSame($staff->id, $plan->created_by);
        $this->assertSame([AiScheduleSlot::DRAFT, AiScheduleSlot::DRAFT], $plan->slots->pluck('status')->all());
        $this->assertSame('2026-12-24 12:00', $plan->slots->firstWhere('platform', 'facebook')->scheduled_at->utc()->format('Y-m-d H:i'), '19.00 WIB');
        $this->assertSame(0, SocialPost::query()->count() + SocialBroadcast::query()->count());

        // Lonceng ke Owner dan tim berizin, bukan ke pengunggah.
        $this->assertDatabaseHas('activity_events', ['action' => 'posting.upload_submitted', 'target_role' => 'owner', 'link' => '/tasks?mode=upload']);
        $this->assertDatabaseHas('activity_events', ['action' => 'posting.upload_submitted', 'target_user_id' => $editor->id]);
        $this->assertDatabaseMissing('activity_events', ['action' => 'posting.upload_submitted', 'target_user_id' => $staff->id]);

        // Karyawan tidak bisa menyetujui sendiri. Owner menyetujui, baru masuk jadwal tayang.
        $slot = $plan->slots->firstWhere('platform', 'facebook');
        $this->actingAs($staff)->post("/agen/upload/slots/{$slot->id}/approve")->assertForbidden();
        $this->actingAs($owner)->post("/agen/upload/slots/{$slot->id}/approve")->assertSessionHas('success');
        $this->assertSame(AiScheduleSlot::SCHEDULED, $slot->fresh()->status);
    }

    public function test_kalender_menampilkan_jadwal_seluruh_tim_dengan_nama_pengunggah(): void
    {
        Http::fake();
        $owner = $this->user(UserRole::Owner);
        $staff = $this->user(UserRole::Karyawan);
        $other = $this->user(UserRole::Karyawan);

        $this->actingAs($owner)->post('/agen/upload/compose', [
            'type' => 'post', 'title' => 'Promo akhir tahun', 'platforms' => ['facebook'], 'captions' => ['facebook' => 'Diskon akhir tahun'], 'mode' => 'schedule', 'times' => ['facebook' => '2026-12-28 19:00'],
        ])->assertSessionHas('success');
        $this->actingAs($staff)->post('/agen/upload/compose', [
            'type' => 'post', 'title' => 'Tanya jawab', 'platforms' => ['threads'], 'captions' => ['threads' => 'Kulit kering?'], 'mode' => 'draft', 'times' => ['threads' => '2026-12-23 08:30'],
        ])->assertSessionHas('success');
        $this->actingAs($staff)->post('/agen/upload/compose', [
            'type' => 'post', 'title' => 'Ditolak', 'platforms' => ['facebook'], 'captions' => ['facebook' => 'Tidak jadi'], 'mode' => 'draft', 'times' => ['facebook' => '2026-12-23 09:00'],
        ])->assertSessionHas('success');
        AiScheduleSlot::query()->whereHas('plan', fn ($q) => $q->where('title', 'Ditolak'))->update(['status' => AiScheduleSlot::REJECTED]);

        $events = $this->actingAs($other)->getJson('/agen/upload/calendar?from=2026-12-21&to=2026-12-31')->assertOk()->json('events');
        $this->assertSame(['Tanya jawab', 'Promo akhir tahun'], array_column($events, 'title'));
        $this->assertSame(['2026-12-23', '08:30', 'menunggu', 'threads', $staff->name, false], [$events[0]['date'], $events[0]['time'], $events[0]['status'], $events[0]['platform'], $events[0]['pic'], $events[0]['mine']]);
        $this->assertSame(['2026-12-28', '19:00', 'terjadwal', $owner->name], [$events[1]['date'], $events[1]['time'], $events[1]['status'], $events[1]['pic']]);

        $mine = $this->actingAs($staff)->getJson('/agen/upload/calendar?from=2026-12-23&to=2026-12-23')->assertOk()->json('events');
        $this->assertSame([true], array_column($mine, 'mine'));

        $this->actingAs($owner)->getJson('/agen/upload/calendar?from=2026-12-01&to=2027-03-01')->assertStatus(422);
        $this->actingAs($owner)->getJson('/agen/upload/calendar?from=2026-12-10&to=2026-12-01')->assertStatus(422);

        $props = $this->actingAs($staff)->get('/tasks?mode=upload')->assertOk()->viewData('page')['props']['uploadContent'];
        $this->assertSame([true, false, $staff->id], [$props['canUpload'], $props['canEdit'], $props['userId']]);
    }

    public function test_media_library_dipakai_ulang_tanpa_unggah_lagi(): void
    {
        Http::fake();
        $owner = $this->user(UserRole::Owner);
        $staff = $this->user(UserRole::Karyawan);
        $a = $this->chunked($owner, 'a.png', $this->pngBytes(), 400000);
        $b = $this->chunked($owner, 'b.png', $this->pngBytes(), 400000);
        $this->actingAs($owner)->post('/agen/upload/compose', [
            'type' => 'carousel', 'title' => 'Koleksi pagi', 'platforms' => ['facebook'], 'captions' => ['facebook' => 'Pagi'], 'mode' => 'draft',
            'media' => [['path' => $a, 'type' => 'image', 'name' => 'a.png', 'width' => 1080, 'height' => 1350], ['path' => $b, 'type' => 'image', 'name' => 'b.png']],
        ])->assertSessionHas('success');

        $items = $this->actingAs($staff)->getJson('/agen/upload/library')->assertOk()->json('items');
        $this->assertCount(2, $items);
        $this->assertSame(['image', 'a.png', 'Koleksi pagi', $owner->name, 1080], [$items[0]['type'], $items[0]['name'], $items[0]['used_in'], $items[0]['uploader'], $items[0]['width']]);
        $this->assertSame([], $this->actingAs($staff)->getJson('/agen/upload/library?type=video')->assertOk()->json('items'));
        $this->actingAs($staff)->get('/agen/upload/library/file?ref='.urlencode($items[0]['ref']))->assertOk();
        $this->actingAs($staff)->get('/agen/upload/library/file?ref=p:999:0')->assertNotFound();

        // Dipakai karyawan: disalin ke folder unggahan miliknya, file asli tetap ada.
        $copy = $this->actingAs($staff)->postJson('/agen/upload/library/use', ['ref' => $items[0]['ref']])->assertOk()->json();
        $this->assertStringStartsWith("social-uploads/{$staff->id}/", $copy['path']);
        Storage::disk('local')->assertExists($copy['path']);
        $this->actingAs($staff)->get('/agen/upload/library/file?ref='.urlencode($items[0]['ref']))->assertOk();
        $this->actingAs($staff)->postJson('/agen/upload/library/use', ['ref' => 'v:999'])->assertNotFound();

        // Salinannya langsung bisa dipakai di Buat konten.
        $this->actingAs($staff)->post('/agen/upload/compose', [
            'type' => 'post', 'platforms' => ['facebook'], 'captions' => ['facebook' => 'Ulang'], 'mode' => 'draft', 'times' => ['facebook' => '2026-12-24 19:00'],
            'media' => [['path' => $copy['path'], 'type' => 'image', 'name' => $copy['name']]],
        ])->assertSessionHas('success');
        $this->assertSame(2, AiSchedulePlan::query()->count());
    }

    public function test_analitik_status_per_platform_dan_performa_tiktok(): void
    {
        Http::fake();
        $owner = $this->user(UserRole::Owner);
        $this->actingAs($owner)->post('/agen/upload/compose', [
            'type' => 'post', 'title' => 'Promo', 'platforms' => ['facebook', 'threads'], 'captions' => ['facebook' => 'Promo', 'threads' => 'Promo'], 'mode' => 'schedule',
            'times' => ['facebook' => '2026-12-22 19:00', 'threads' => '2026-12-22 20:00'],
        ])->assertSessionHas('success');
        SocialBroadcast::query()->where('platform', 'facebook')->update(['status' => 'published']);
        SocialBroadcast::query()->where('platform', 'threads')->update(['status' => 'failed', 'last_error' => 'Token Threads kedaluwarsa.']);
        ContentPost::query()->create(['platform' => 'tiktok', 'source' => 'api', 'external_id' => '1', 'title' => 'Hook pagi', 'posted_at' => '2026-12-20 12:00:00', 'views' => 1200, 'likes' => 30]);
        ContentPost::query()->create(['platform' => 'tiktok', 'source' => 'api', 'external_id' => '2', 'title' => 'Hook malam', 'posted_at' => '2026-12-20 12:30:00', 'views' => 800, 'likes' => 10]);
        ContentPost::query()->create(['platform' => 'tiktok', 'source' => 'api', 'external_id' => '3', 'title' => 'Lama', 'posted_at' => '2026-10-01 12:00:00', 'views' => 99999]);

        $d = $this->actingAs($this->user(UserRole::Karyawan))->getJson('/agen/upload/analytics?days=7')->assertOk()->json();
        $this->assertSame(['2026-12-16', '2026-12-22'], [$d['from'], $d['to']]);
        $this->assertSame([1, 1], [$d['totals']['tayang'], $d['totals']['gagal']]);
        $this->assertSame([1, 1], [$d['platforms']['facebook']['tayang'], $d['platforms']['threads']['gagal']]);
        $this->assertSame([['text' => 'Token Threads kedaluwarsa.', 'count' => 1]], $d['errors']);
        $this->assertSame($owner->name, $d['people'][0]['name']);
        $this->assertSame([2, 2000, 40], [$d['tiktok']['posts'], $d['tiktok']['views'], $d['tiktok']['likes']]);
        $this->assertSame(['hour' => 19, 'posts' => 2, 'avg' => 1000], $d['tiktok']['hours'][19], '12.00 dan 12.30 UTC = 19.00 WIB');
        $this->assertSame('Hook pagi', $d['tiktok']['top'][0]['title']);
        $this->actingAs($owner)->getJson('/agen/upload/analytics?days=12')->assertStatus(422);
    }
}
