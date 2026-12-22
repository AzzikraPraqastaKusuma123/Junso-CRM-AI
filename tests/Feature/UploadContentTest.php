<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\AiSchedulePlan;
use App\Models\AiScheduleSlot;
use App\Models\ContentPlannerItem;
use App\Models\ContentPlannerVideo;
use App\Models\CrmSetting;
use App\Models\SocialBroadcast;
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

        // Karyawan tanpa izin tidak bisa mengunggah.
        $staff = $this->user(UserRole::Karyawan);
        $this->actingAs($staff)->post('/agen/upload/chunk', [
            'upload_id' => 'xxxxxxxxxxxxxxxxxxxx', 'index' => 0, 'total' => 1, 'name' => 'a.mp4', 'size' => 10,
            'chunk' => UploadedFile::fake()->createWithContent('chunk', 'aaaaaaaaaa'),
        ], ['Accept' => 'application/json'])->assertForbidden();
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
}
