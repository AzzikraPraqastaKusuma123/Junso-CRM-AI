<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ContentLinkAnalysis;
use App\Models\ContentPost;
use App\Models\CrmSetting;
use App\Models\MasterSku;
use App\Models\User;
use App\Services\AiMarketing\LinkInspector;
use App\Services\CrmSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ContentLinkAnalysisTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array<string, mixed>> Isi permintaan ke Gemini yang tertangkap. */
    private array $geminiBodies = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        app(CrmSettingsService::class)->update([
            'ai_provider' => 'gemini',
            'ai_api_key' => 'kunci-uji',
            'ai_model' => 'gemini-2.5-flash',
        ]);
    }

    private function user(UserRole $role, array $permissions = []): User
    {
        $user = User::factory()->create(['role' => $role->value, 'is_active' => true]);
        foreach ($permissions as $p) {
            $user->permissions()->firstOrCreate(['permission' => $p]);
        }

        return $user;
    }

    private function aiReply(): array
    {
        return [
            'ringkasan' => 'Video ini dibuka dengan masalah kulit kusam lalu menunjukkan cara pakai.',
            'hook' => 'Detik pertama memperlihatkan wajah kusam dengan teks besar.',
            'alur' => 'Masalah, cara pakai, hasil, ajakan.',
            'teks_layar' => 'Kulit kusam? Coba ini.',
            'audio' => 'Suara narator santai.',
            'cta' => 'Klik keranjang kuning.',
            'produk' => ['Daily Face Cleanser'],
            'alasan_performa' => 'Hook cepat dan jelas.',
            'kelebihan' => ['Hook kuat', 'Durasi pendek'],
            'kekurangan' => ['CTA terlalu cepat'],
            'saran' => ['Tahan CTA 2 detik', 'Tambah teks harga', 'Pakai subtitle', 'Saran keempat dibuang'],
            'ide_versi_baru' => ['judul' => 'Rutinitas pagi 15 detik', 'hook' => 'Pagi ini kulitku beda', 'alur' => 'Bangun, cuci muka, siap kerja.'],
            'komentar' => ['sentimen' => 'Mayoritas positif', 'pertanyaan' => ['Harga berapa'], 'keberatan' => ['Harga belum jelas'], 'minat_beli' => 'Tinggi', 'kata_populer' => ['glowing']],
            'skor' => 140,
        ];
    }

    /** @param  array<string, mixed>  $extra */
    private function fake(array $extra = []): void
    {
        Http::fake(function (Request $request) use ($extra) {
            $url = $request->url();
            foreach ($extra as $prefix => $response) {
                if (str_starts_with($url, $prefix)) {
                    return is_callable($response) ? $response($request) : $response;
                }
            }
            if (str_contains($url, 'generativelanguage.googleapis.com/upload/v1beta/files')) {
                return Http::response([], 200, ['X-Goog-Upload-URL' => 'https://upload.example.test/sesi-1']);
            }
            if (str_starts_with($url, 'https://upload.example.test/')) {
                return Http::response(['file' => ['name' => 'files/abc', 'uri' => 'https://generativelanguage.googleapis.com/v1beta/files/abc', 'mimeType' => 'video/mp4', 'state' => 'ACTIVE']]);
            }
            if (str_contains($url, 'generativelanguage.googleapis.com') && str_contains($url, ':generateContent')) {
                $this->geminiBodies[] = $request->data();

                return Http::response([
                    'candidates' => [['content' => ['parts' => [['text' => json_encode($this->aiReply())]]]]],
                    'usageMetadata' => ['promptTokenCount' => 1200, 'candidatesTokenCount' => 300],
                ]);
            }

            return Http::response('', 404);
        });
    }

    /** @return list<array<string, mixed>> */
    private function lastParts(): array
    {
        $body = end($this->geminiBodies);

        return (array) ($body['contents'][0]['parts'] ?? []);
    }

    public function test_link_inspector_recognizes_platforms(): void
    {
        $i = new LinkInspector;

        $this->assertSame('dQw4w9WgXcQ', $i->detect('https://youtu.be/dQw4w9WgXcQ')['id']);
        $this->assertSame('https://www.youtube.com/watch?v=dQw4w9WgXcQ', $i->detect('https://m.youtube.com/shorts/dQw4w9WgXcQ?si=x')['canonical']);
        $this->assertSame('7400000000000000001', $i->detect('https://www.tiktok.com/@junso.id/video/7400000000000000001?lang=id')['id']);
        $this->assertTrue($i->detect('https://vt.tiktok.com/ZSabc123/')['short']);
        $this->assertSame('C1aBcDeFgH', $i->detect('https://www.instagram.com/reels/C1aBcDeFgH/')['id']);
        $this->assertSame('1234567890', $i->detect('https://web.facebook.com/watch/?v=1234567890')['id']);
        $this->assertSame('shopee', $i->detect('https://id.shp.ee/abcd')['platform']);
        $this->assertNull($i->detect('https://contoh-jahat.test/video/1'));
        $this->assertNull($i->detect('file:///etc/passwd'));
        $this->assertNull($i->detect('https://tiktok.com.jahat.test/@a/video/7400000000000000001'));
    }

    public function test_short_link_does_not_follow_redirect_to_other_domain(): void
    {
        Http::fake([
            'vt.tiktok.com/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data']),
        ]);

        $found = (new LinkInspector)->resolve('https://vt.tiktok.com/ZSabc123/');

        $this->assertSame('tiktok', $found['platform']);
        $this->assertNull($found['id']);
        Http::assertSentCount(1);
    }

    public function test_youtube_link_is_watched_in_full_by_gemini(): void
    {
        $this->fake([
            'https://www.youtube.com/oembed' => Http::response(['title' => 'Review sabun muka', 'author_name' => 'Kanal Kecantikan', 'thumbnail_url' => 'https://i.ytimg.com/vi/x/hq.jpg']),
        ]);
        $owner = $this->user(UserRole::Owner);

        $this->actingAs($owner)->post('/ai-marketing/analisis-link', ['urls' => "https://youtu.be/dQw4w9WgXcQ\n"])
            ->assertSessionHas('success');
        $row = ContentLinkAnalysis::query()->sole();
        $this->assertSame(ContentLinkAnalysis::QUEUED, $row->status);

        $this->actingAs($owner)->postJson("/ai-marketing/analisis-link/{$row->id}/proses")->assertOk()->assertJson(['status' => 'selesai']);

        $row->refresh();
        $this->assertSame(ContentLinkAnalysis::MODE_VIDEO, $row->mode);
        $this->assertSame(ContentLinkAnalysis::EXTERNAL, $row->ownership);
        $this->assertSame('Review sabun muka', $row->title);
        $this->assertSame(100, $row->result['skor']);
        $this->assertCount(3, $row->result['saran']);
        $this->assertSame('https://www.youtube.com/watch?v=dQw4w9WgXcQ', $this->lastParts()[0]['fileData']['fileUri']);
        $this->assertGreaterThan(0, $row->tokens);
    }

    public function test_external_tiktok_falls_back_to_oembed_when_page_is_unreadable(): void
    {
        $this->fake([
            'https://www.tiktok.com/oembed' => Http::response(['title' => 'Skincare pagi dijamin glowing', 'author_name' => 'Kompetitor', 'thumbnail_url' => 'https://p16-sign.tiktokcdn.com/cover.jpg']),
            'https://p16-sign.tiktokcdn.com/' => Http::response('gambar-sampul', 200, ['Content-Type' => 'image/jpeg']),
        ]);
        $user = $this->user(UserRole::Karyawan, ['ai_marketing.run']);

        $this->actingAs($user)->post('/ai-marketing/analisis-link', ['urls' => 'https://www.tiktok.com/@kompetitor/video/7400000000000000009']);
        $row = ContentLinkAnalysis::query()->sole();
        $this->actingAs($user)->postJson("/ai-marketing/analisis-link/{$row->id}/proses")->assertOk();

        $row->refresh();
        $this->assertSame(ContentLinkAnalysis::DONE, $row->status);
        $this->assertSame(ContentLinkAnalysis::MODE_COVER, $row->mode);
        $this->assertSame('Kompetitor', $row->author);
        $this->assertSame(base64_encode('gambar-sampul'), $this->lastParts()[0]['inlineData']['data']);
        $this->assertContains('dijamin', array_column($row->claims, 'phrase'));
    }

    public function test_unreadable_external_instagram_needs_recording_without_ai_call(): void
    {
        $this->fake();
        $user = $this->user(UserRole::Owner);

        $this->actingAs($user)->post('/ai-marketing/analisis-link', ['urls' => 'https://www.instagram.com/reel/C1aBcDeFgH/']);
        $row = ContentLinkAnalysis::query()->sole();
        $this->actingAs($user)->postJson("/ai-marketing/analisis-link/{$row->id}/proses")->assertOk();

        $row->refresh();
        $this->assertSame(ContentLinkAnalysis::NEEDS_RECORDING, $row->status);
        $this->assertStringContainsString('rekaman layar', $row->error);
        $this->assertSame([], $this->geminiBodies);
    }

    public function test_external_tiktok_public_page_gives_numbers_comments_and_full_video(): void
    {
        $item = [
            'desc' => 'Rahasia kulit glowing pagi hari #skincare',
            'createTime' => 1767000000,
            'author' => ['uniqueId' => 'kompetitor'],
            'authorStats' => ['followerCount' => 120000],
            'stats' => ['playCount' => 250000, 'diggCount' => 12000, 'commentCount' => 340, 'shareCount' => 900, 'collectCount' => 1500],
            'video' => ['duration' => 28, 'cover' => 'https://p16-sign.tiktokcdn.com/sampul.jpg', 'playAddr' => 'https://v16-webapp.tiktok.com/video/asli.mp4'],
            'music' => ['title' => 'suara asli', 'authorName' => 'kompetitor'],
            'textExtra' => [['hashtagName' => 'skincare']],
        ];
        $html = '<html><script id="__UNIVERSAL_DATA_FOR_REHYDRATION__" type="application/json">'
            .json_encode(['__DEFAULT_SCOPE__' => ['webapp.video-detail' => ['itemInfo' => ['itemStruct' => $item]]]])
            .'</script></html>';
        $this->fake([
            'https://www.tiktok.com/@kompetitor/video/' => Http::response($html, 200, ['Content-Type' => 'text/html']),
            'https://www.tiktok.com/api/comment/list/' => Http::response(['comments' => [['text' => 'Harganya berapa kak?', 'user' => ['nickname' => 'rahasia']], ['text' => 'Aman untuk kulit sensitif?']]]),
            'https://v16-webapp.tiktok.com/' => Http::response('isi-video-kompetitor', 200, ['Content-Type' => 'video/mp4']),
        ]);
        $user = $this->user(UserRole::Karyawan);

        $this->actingAs($user)->post('/ai-marketing/analisis-link', ['urls' => 'https://www.tiktok.com/@kompetitor/video/7400000000000000777']);
        $row = ContentLinkAnalysis::query()->sole();
        $this->actingAs($user)->postJson("/ai-marketing/analisis-link/{$row->id}/proses")->assertOk();

        $row->refresh();
        $this->assertSame(ContentLinkAnalysis::DONE, $row->status);
        $this->assertSame(ContentLinkAnalysis::EXTERNAL, $row->ownership);
        $this->assertSame(ContentLinkAnalysis::MODE_VIDEO, $row->mode);
        $this->assertSame('@kompetitor', $row->author);
        $this->assertSame(250000, $row->metrics['views']);
        $this->assertSame(120000, $row->metrics['followers']);
        $this->assertSame(['Harganya berapa kak?', 'Aman untuk kulit sensitif?'], $row->metrics['comment_texts']);
        $this->assertNull($row->video_path);
        $this->assertSame('Harga belum jelas', $row->result['komentar']['keberatan'][0]);

        $parts = $this->lastParts();
        $this->assertSame('https://generativelanguage.googleapis.com/v1beta/files/abc', $parts[0]['fileData']['fileUri']);
        $prompt = (string) (end($parts)['text'] ?? '');
        $this->assertStringContainsString('Harganya berapa kak?', $prompt);
        $this->assertStringNotContainsString('rahasia', $prompt);
        $this->assertStringContainsString('"views":250000', $prompt);
        $this->assertStringContainsString('Tingkat interaksi', $prompt);
        Http::assertSent(fn (Request $r): bool => str_starts_with($r->url(), 'https://v16-webapp.tiktok.com/') && $r->header('Referer')[0] === 'https://www.tiktok.com/@kompetitor/video/7400000000000000777');

        $this->actingAs($user)->get('/ai-marketing?tab=link')->assertInertia(fn (Assert $page) => $page
            ->where('linkAnalysis.items.0.metrics.comments_read', 2)
            ->missing('linkAnalysis.items.0.metrics.comment_texts'));
    }

    public function test_youtube_data_api_adds_numbers_and_comments(): void
    {
        app(CrmSettingsService::class)->update(['youtube_api_key' => 'kunci-youtube-uji']);
        $this->fake([
            'https://www.googleapis.com/youtube/v3/videos' => Http::response(['items' => [[
                'snippet' => ['title' => 'Review sabun muka', 'description' => 'Uji 7 hari', 'channelTitle' => 'Kanal Kecantikan', 'thumbnails' => ['high' => ['url' => 'https://i.ytimg.com/vi/x/hq.jpg']]],
                'statistics' => ['viewCount' => '98000', 'likeCount' => '4100', 'commentCount' => '210'],
                'contentDetails' => ['duration' => 'PT1M5S'],
            ]]]),
            'https://www.googleapis.com/youtube/v3/commentThreads' => Http::response(['items' => [
                ['snippet' => ['topLevelComment' => ['snippet' => ['textOriginal' => 'Beli di mana?', 'authorDisplayName' => 'Nama Rahasia']]]],
            ]]),
        ]);
        $owner = $this->user(UserRole::Owner);

        $this->actingAs($owner)->post('/ai-marketing/analisis-link', ['urls' => 'https://youtu.be/dQw4w9WgXcQ']);
        $row = ContentLinkAnalysis::query()->sole();
        $this->actingAs($owner)->postJson("/ai-marketing/analisis-link/{$row->id}/proses")->assertOk();

        $row->refresh();
        $this->assertSame(ContentLinkAnalysis::MODE_VIDEO, $row->mode);
        $this->assertSame('Kanal Kecantikan', $row->author);
        $this->assertSame(98000, $row->metrics['views']);
        $this->assertSame(65, $row->metrics['duration_seconds']);
        $this->assertSame('YouTube Data API', $row->metrics['source']);
        $prompt = (string) (end($this->geminiBodies)['contents'][0]['parts'][1]['text'] ?? '');
        $this->assertStringContainsString('Beli di mana?', $prompt);
        $this->assertStringNotContainsString('Nama Rahasia', $prompt);
    }

    public function test_instagram_competitor_uses_business_discovery_through_junso_account(): void
    {
        CrmSetting::set('meta_connection', Crypt::encryptString((string) json_encode([
            'user_token' => 'token-pengguna',
            'pages' => [['id' => 'PAGE_1', 'name' => 'Junso', 'token' => 'token-halaman', 'ig_id' => 'IG_1', 'ig_username' => 'junso']],
            'selected_page_id' => 'PAGE_1',
        ])));
        $this->fake([
            'https://graph.facebook.com/' => Http::response(['business_discovery' => [
                'username' => 'brandlain',
                'followers_count' => 54000,
                'media' => ['data' => [
                    ['permalink' => 'https://www.instagram.com/reel/LAINNYA123/', 'media_type' => 'VIDEO'],
                    ['permalink' => 'https://www.instagram.com/reel/C9xYzAbCdE/', 'media_type' => 'VIDEO', 'caption' => 'Tutorial serum malam', 'like_count' => 3200, 'comments_count' => 75, 'view_count' => 61000, 'media_url' => 'https://scontent.cdninstagram.com/v/reel.mp4', 'thumbnail_url' => 'https://scontent.cdninstagram.com/v/thumb.jpg'],
                ]],
            ]]),
            'https://scontent.cdninstagram.com/v/reel.mp4' => Http::response('isi-reel', 200, ['Content-Type' => 'video/mp4']),
        ]);
        $user = $this->user(UserRole::Karyawan);

        $this->actingAs($user)->post('/ai-marketing/analisis-link', ['urls' => 'https://www.instagram.com/brandlain/reel/C9xYzAbCdE/?igsh=abc']);
        $row = ContentLinkAnalysis::query()->sole();
        $this->actingAs($user)->postJson("/ai-marketing/analisis-link/{$row->id}/proses")->assertOk();

        $row->refresh();
        $this->assertSame(ContentLinkAnalysis::DONE, $row->status);
        $this->assertSame(ContentLinkAnalysis::MODE_VIDEO, $row->mode);
        $this->assertSame('@brandlain', $row->author);
        $this->assertSame('Tutorial serum malam', $row->title);
        $this->assertSame(61000, $row->metrics['views']);
        $this->assertSame(54000, $row->metrics['followers']);
        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'business_discovery.username%28brandlain%29') || str_contains(urldecode($r->url()), 'business_discovery.username(brandlain)'));
    }

    public function test_facebook_public_page_open_graph_gives_cover_and_caption(): void
    {
        $html = '<html><head><meta property="og:title" content="Toko Sebelah" /><meta property="og:description" content="Promo akhir tahun serum &amp; toner" /><meta property="og:image" content="https://scontent.xx.fbcdn.net/sampul.jpg" /></head></html>';
        $this->fake([
            'https://www.facebook.com/' => Http::response($html, 200, ['Content-Type' => 'text/html']),
            'https://scontent.xx.fbcdn.net/' => Http::response('gambar-fb', 200, ['Content-Type' => 'image/jpeg']),
        ]);
        $user = $this->user(UserRole::Karyawan);

        $this->actingAs($user)->post('/ai-marketing/analisis-link', ['urls' => 'https://www.facebook.com/reel/1234567890123']);
        $row = ContentLinkAnalysis::query()->sole();
        $this->actingAs($user)->postJson("/ai-marketing/analisis-link/{$row->id}/proses")->assertOk();

        $row->refresh();
        $this->assertSame(ContentLinkAnalysis::DONE, $row->status);
        $this->assertSame(ContentLinkAnalysis::MODE_COVER, $row->mode);
        $this->assertSame('Promo akhir tahun serum & toner', $row->title);
        $this->assertSame(base64_encode('gambar-fb'), $this->lastParts()[0]['inlineData']['data']);
    }

    public function test_recording_upload_lets_ai_watch_external_instagram(): void
    {
        $this->fake();
        $user = $this->user(UserRole::Owner);
        Storage::disk('local')->put("ai-marketing-videos/staging/{$user->id}/rekamanuji123.mp4", 'isi-video');

        $this->actingAs($user)->post('/ai-marketing/analisis-link', [
            'urls' => 'https://www.instagram.com/reel/C1aBcDeFgH/',
            'recording_token' => 'rekamanuji123.mp4',
        ])->assertSessionHas('success');
        $row = ContentLinkAnalysis::query()->sole();
        $this->assertNotNull($row->video_path);

        $this->actingAs($user)->postJson("/ai-marketing/analisis-link/{$row->id}/proses")->assertOk();

        $row->refresh();
        $this->assertSame(ContentLinkAnalysis::DONE, $row->status);
        $this->assertSame(ContentLinkAnalysis::MODE_VIDEO, $row->mode);
        $this->assertSame('https://generativelanguage.googleapis.com/v1beta/files/abc', $this->lastParts()[0]['fileData']['fileUri']);
        $this->assertNull($row->video_path);
        $this->assertSame([], Storage::disk('local')->allFiles("ai-marketing-videos/link-analysis/{$user->id}"));
    }

    public function test_own_instagram_video_is_downloaded_through_graph_and_compared(): void
    {
        CrmSetting::set('meta_connection', Crypt::encryptString((string) json_encode([
            'user_token' => 'token-pengguna',
            'pages' => [['id' => 'PAGE_1', 'name' => 'Junso', 'token' => 'token-halaman', 'ig_id' => 'IG_1', 'ig_username' => 'junso']],
            'selected_page_id' => 'PAGE_1',
        ])));
        $post = ContentPost::query()->create([
            'platform' => 'instagram', 'external_id' => '17890000000000001', 'title' => 'Rutinitas pagi',
            'url' => 'https://www.instagram.com/reel/C1aBcDeFgH/', 'posted_at' => now()->subDays(3),
            'views' => 3000, 'likes' => 300, 'comments' => 30, 'shares' => 15, 'gmv' => 1500000,
        ]);
        ContentPost::query()->create([
            'platform' => 'instagram', 'external_id' => '17890000000000002', 'title' => 'Lain',
            'url' => 'https://www.instagram.com/reel/ZZZZZZZZZZ/', 'posted_at' => now()->subDays(10),
            'views' => 1000, 'likes' => 100, 'comments' => 10, 'shares' => 5,
        ]);

        $this->fake([
            'https://graph.facebook.com/' => fn (Request $r) => str_contains($r->url(), '17890000000000001')
                ? Http::response(['media_type' => 'VIDEO', 'media_url' => 'https://scontent.cdninstagram.com/v/video.mp4'])
                : Http::response(['error' => ['message' => 'tidak ada']], 400),
            'https://scontent.cdninstagram.com/' => Http::response('isi-video-junso', 200, ['Content-Type' => 'video/mp4']),
        ]);

        $user = $this->user(UserRole::Karyawan, ['ai_marketing.run']);
        $this->actingAs($user)->post('/ai-marketing/analisis-link', ['urls' => 'https://instagram.com/reel/C1aBcDeFgH/?igsh=abc']);
        $row = ContentLinkAnalysis::query()->sole();
        $this->actingAs($user)->postJson("/ai-marketing/analisis-link/{$row->id}/proses")->assertOk();

        $row->refresh();
        $this->assertSame(ContentLinkAnalysis::DONE, $row->status);
        $this->assertSame(ContentLinkAnalysis::OWN, $row->ownership);
        $this->assertSame($post->id, $row->content_post_id);
        $this->assertSame(ContentLinkAnalysis::MODE_VIDEO, $row->mode);
        $this->assertSame(1.5, $row->metrics['compare']['views_x']);
        $parts = $this->lastParts();
        $prompt = (string) (end($parts)['text'] ?? '');
        $this->assertStringContainsString('"views":3000', $prompt);
        $this->assertStringNotContainsString('1500000', $prompt);

        // Karyawan tanpa izin laporan keuangan tidak melihat GMV.
        $this->actingAs($user)->get('/ai-marketing?tab=link')->assertInertia(fn (Assert $page) => $page
            ->where('linkAnalysis.items.0.metrics.views', 3000)
            ->missing('linkAnalysis.items.0.metrics.gmv')
            ->where('linkAnalysis.weekly.best.0.id', $post->id));

        $owner = $this->user(UserRole::Owner);
        $this->actingAs($owner)->get('/ai-marketing')->assertInertia(fn (Assert $page) => $page
            ->where('linkAnalysis.items.0.metrics.gmv', 1500000));
    }

    public function test_access_rules_and_daily_limit(): void
    {
        $this->fake();
        // Semua akun boleh memakai Analisis Link, tanpa izin Jalankan Tim AI.
        $a = $this->user(UserRole::Karyawan);
        $b = $this->user(UserRole::Karyawan);
        $this->actingAs($a)->post('/ai-marketing/analisis-link', ['urls' => 'https://youtu.be/dQw4w9WgXcQ']);
        $row = ContentLinkAnalysis::query()->sole();

        $this->actingAs($b)->postJson("/ai-marketing/analisis-link/{$row->id}/proses")->assertForbidden();
        $this->actingAs($b)->delete("/ai-marketing/analisis-link/{$row->id}")->assertForbidden();
        $this->actingAs($b)->get('/ai-marketing')->assertInertia(fn (Assert $page) => $page->has('linkAnalysis.items', 0));

        $this->actingAs($a)->post('/ai-marketing/analisis-link', ['urls' => 'https://contoh.test/video'])->assertSessionHas('error');
        $this->actingAs($a)->post('/ai-marketing/analisis-link', ['urls' => 'https://youtu.be/dQw4w9WgXcQ https://youtu.be/aaaaaaaaaaa https://youtu.be/bbbbbbbbbbb https://youtu.be/ccccccccccc https://youtu.be/ddddddddddd https://youtu.be/eeeeeeeeeee'])
            ->assertSessionHas('error');

        ContentLinkAnalysis::query()->insert(array_fill(0, 29, [
            'user_id' => $a->id, 'url' => 'https://youtu.be/dQw4w9WgXcQ', 'platform' => 'youtube', 'status' => 'selesai',
            'created_at' => now(), 'updated_at' => now(),
        ]));
        $this->actingAs($a)->post('/ai-marketing/analisis-link', ['urls' => 'https://youtu.be/dQw4w9WgXcQ'])->assertSessionHas('error');
        $this->assertSame(30, ContentLinkAnalysis::query()->where('user_id', $a->id)->count());

        $this->actingAs($a)->delete("/ai-marketing/analisis-link/{$row->id}")->assertSessionHas('success');
        $this->assertNull(ContentLinkAnalysis::query()->find($row->id));
    }

    public function test_page_still_opens_before_migration_is_run(): void
    {
        Schema::drop('content_link_analyses');
        $owner = $this->user(UserRole::Owner);

        $this->actingAs($owner)->get('/ai-marketing')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('linkAnalysis.installed', false)
            ->has('linkAnalysis.items', 0));
        $this->actingAs($owner)->post('/ai-marketing/analisis-link', ['urls' => 'https://youtu.be/dQw4w9WgXcQ'])->assertSessionHas('error');
        $this->artisan('crm:content-link-analyze')->assertSuccessful();
    }

    public function test_weekly_button_analyzes_synced_affiliate_post_with_benchmark_and_products(): void
    {
        $this->fake([
            'https://www.tiktok.com/oembed' => Http::response(['title' => 'Caption dari TikTok', 'thumbnail_url' => 'https://p16-sign.tiktokcdn.com/baru.jpg']),
            'https://p16-sign.tiktokcdn.com/baru.jpg' => Http::response('sampul-baru', 200, ['Content-Type' => 'image/jpeg']),
            'https://p16-sign.tiktokcdn.com/' => Http::response('kedaluwarsa', 403),
        ]);
        MasterSku::query()->create([
            'sku' => 'JUNSOFW', 'name' => 'Daily Face Cleanser', 'product_name' => 'Daily Face Cleanser',
            'price' => 279000, 'cost_price' => 0, 'stock_on_hand' => 40, 'safety_buffer' => 5,
            'is_bundle' => false, 'is_sellable' => true, 'is_active' => true,
        ]);
        $post = ContentPost::query()->create([
            'platform' => 'tiktok', 'external_id' => '7400000000000000111', 'title' => 'Cuci muka pagi', 'account_type' => 'affiliate',
            'url' => 'https://www.tiktok.com/@kreator.satu/video/7400000000000000111', 'cover_url' => 'https://p16-sign.tiktokcdn.com/lama.jpg',
            'posted_at' => now()->subDays(4), 'views' => 500, 'likes' => 20, 'comments' => 2, 'shares' => 1,
        ]);
        ContentPost::query()->create([
            'platform' => 'tiktok', 'external_id' => '7400000000000000222', 'title' => 'Video affiliate juara', 'account_type' => 'affiliate',
            'url' => 'https://www.tiktok.com/@kreator.dua/video/7400000000000000222', 'posted_at' => now()->subDays(6), 'views' => 9000, 'likes' => 700, 'comments' => 40, 'shares' => 30,
        ]);
        ContentPost::query()->create([
            'platform' => 'tiktok', 'external_id' => '7400000000000000333', 'title' => 'Video resmi', 'account_type' => 'official',
            'url' => 'https://www.tiktok.com/@junsoofficial/video/7400000000000000333', 'posted_at' => now()->subDays(5), 'views' => 100000,
        ]);

        $user = $this->user(UserRole::Karyawan);
        $this->actingAs($user)->post('/ai-marketing/analisis-link', ['post_id' => $post->id])->assertSessionHas('success');
        $row = ContentLinkAnalysis::query()->sole();
        $this->assertSame($post->id, $row->content_post_id);
        $this->actingAs($user)->postJson("/ai-marketing/analisis-link/{$row->id}/proses")->assertOk();

        $row->refresh();
        $this->assertSame(ContentLinkAnalysis::DONE, $row->status);
        $this->assertSame(ContentLinkAnalysis::MODE_COVER, $row->mode);
        $this->assertSame('Affiliate @kreator.satu', $row->author);
        $this->assertSame('affiliate', $row->metrics['account_type']);
        // Pembanding hanya sesama video affiliate, bukan akun resmi.
        $this->assertSame(2, $row->metrics['compare']['sample']);
        $parts = $this->lastParts();
        $this->assertSame(base64_encode('sampul-baru'), $parts[0]['inlineData']['data']);
        $prompt = (string) (end($parts)['text'] ?? '');
        $this->assertStringContainsString('video affiliate yang menjual produk Junso', $prompt);
        $this->assertStringContainsString('Video affiliate juara', $prompt);
        $this->assertStringNotContainsString('Video resmi', $prompt);
        $this->assertStringContainsString('Daily Face Cleanser', $prompt);

        $this->actingAs($user)->get('/ai-marketing?tab=link')->assertInertia(fn (Assert $page) => $page
            ->where('linkAnalysis.canRun', true)
            ->where('linkAnalysis.items.0.metrics.account_type', 'affiliate'));
    }

    public function test_any_account_can_upload_recording_chunks_for_link_analysis(): void
    {
        $user = $this->user(UserRole::Karyawan);
        $file = UploadedFile::fake()->createWithContent('rekaman.mp4.part', str_repeat('a', 2048));

        $this->actingAs($user)->post('/ai-marketing/analisis-link/rekaman', [
            'upload_id' => 'uji_rekaman_1', 'chunk_index' => 0, 'total_chunks' => 2,
            'file_name' => 'rekaman.mp4', 'file_mime' => 'video/mp4', 'chunk' => $file,
        ], ['Accept' => 'application/json'])->assertOk()->assertJson(['complete' => false]);

        // Unggahan Tim AI tetap butuh izin.
        $this->actingAs($user)->post('/ai-marketing/videos/chunk', [
            'upload_id' => 'uji_rekaman_2', 'chunk_index' => 0, 'total_chunks' => 2,
            'file_name' => 'rekaman.mp4', 'file_mime' => 'video/mp4', 'chunk' => $file,
        ], ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_command_processes_queued_rows(): void
    {
        $this->fake();
        $owner = $this->user(UserRole::Owner);
        $this->actingAs($owner)->post('/ai-marketing/analisis-link', ['urls' => 'https://youtu.be/dQw4w9WgXcQ']);
        ContentLinkAnalysis::query()->update(['updated_at' => now()->subMinute()]);

        $this->artisan('crm:content-link-analyze')->assertSuccessful();

        $this->assertSame(ContentLinkAnalysis::DONE, ContentLinkAnalysis::query()->sole()->status);
    }
}
