<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ContentLinkAnalysis;
use App\Models\ContentPlannerItem;
use App\Models\ContentPost;
use App\Models\CrmSetting;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\AiMarketing\ContentLinkAnalyzer;
use App\Services\ContentPlannerLinkService;
use App\Services\ContentPlannerService;
use App\Services\CrmSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Jadwal Konten NOT: link postingan terisi sendiri, lalu AI menganalisis hasilnya dibanding rencana. */
class ContentPlannerAnalysisTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array<string, mixed>> */
    private array $geminiBodies = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['inertia.testing.ensure_pages_exist' => false, 'services.platform_guard.enabled' => false]);
        Carbon::setTestNow(Carbon::parse('2026-12-28 10:00:00', 'Asia/Jakarta'));
        app(CrmSettingsService::class)->update(['ai_provider' => 'gemini', 'ai_api_key' => 'kunci-uji', 'ai_model' => 'gemini-2.5-flash']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(UserRole $role, array $permissions = []): User
    {
        $user = User::factory()->create(['role' => $role->value, 'is_active' => true]);
        foreach ($permissions as $p) {
            $user->permissions()->firstOrCreate(['permission' => $p]);
        }

        return $user;
    }

    private function plan(array $attrs = []): ContentPlannerItem
    {
        return ContentPlannerItem::query()->create(array_merge([
            'post_date' => '2026-12-26',
            'post_time' => '19:00',
            'creator_name' => 'Rina',
            'title' => 'Rutinitas pagi sabun wajah',
            'hook' => 'Kulit kusam tiap pagi',
            'key_message' => 'Sabun lembut untuk pagi',
            'cta' => 'Klik keranjang kuning',
            'products' => ['SABUN'],
            'platforms' => ['INSTAGRAM', 'TIKTOK'],
            'content_type' => 'REEL',
            'status' => 'SCHEDULED',
        ], $attrs));
    }

    private function fakeAi(): void
    {
        CrmSetting::set('meta_connection', Crypt::encryptString((string) json_encode([
            'user_token' => 'token-pengguna',
            'pages' => [['id' => 'PAGE_1', 'name' => 'Junso', 'token' => 'token-halaman', 'ig_id' => 'IG_1', 'ig_username' => 'junso']],
            'selected_page_id' => 'PAGE_1',
        ])));
        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_starts_with($url, 'https://graph.facebook.com/')) {
                return str_contains($url, '17890000000000001')
                    ? Http::response(['media_type' => 'VIDEO', 'media_url' => 'https://scontent.cdninstagram.com/v/video.mp4'])
                    : Http::response(['error' => ['message' => 'tidak ada']], 400);
            }
            if (str_starts_with($url, 'https://scontent.cdninstagram.com/')) {
                return Http::response('isi-video-junso', 200, ['Content-Type' => 'video/mp4']);
            }
            if (str_contains($url, 'generativelanguage.googleapis.com/upload/v1beta/files')) {
                return Http::response([], 200, ['X-Goog-Upload-URL' => 'https://upload.example.test/sesi-1']);
            }
            if (str_starts_with($url, 'https://upload.example.test/')) {
                return Http::response(['file' => ['name' => 'files/abc', 'uri' => 'https://generativelanguage.googleapis.com/v1beta/files/abc', 'mimeType' => 'video/mp4', 'state' => 'ACTIVE']]);
            }
            if (str_contains($url, ':generateContent')) {
                $this->geminiBodies[] = $request->data();

                return Http::response([
                    'candidates' => [['content' => ['parts' => [['text' => json_encode([
                        'ringkasan' => 'Rutinitas pagi dengan hook kulit kusam.',
                        'hook' => 'Wajah kusam di detik pertama.', 'alur' => 'Masalah, cara pakai, hasil.', 'teks_layar' => 'Kusam?',
                        'audio' => 'Narator.', 'cta' => 'Klik keranjang.', 'produk' => ['Sabun'], 'alasan_performa' => 'Views 3000, 1,5 kali rata-rata.',
                        'kelebihan' => ['Hook cepat'], 'kekurangan' => ['CTA singkat'], 'saran' => ['A', 'B', 'C'],
                        'ide_versi_baru' => ['judul' => 'Pagi 15 detik', 'hook' => 'Pagi ini kulitku beda', 'alur' => 'Bangun, cuci muka, siap kerja.'],
                        'komentar' => ['sentimen' => 'Positif', 'pertanyaan' => ['Harga berapa'], 'keberatan' => [], 'minat_beli' => 'Tinggi', 'kata_populer' => []],
                        'skor' => 82,
                        'rencana_vs_hasil' => ['nilai' => 150, 'sesuai' => ['Hook kulit kusam dipakai'], 'beda' => ['CTA tidak disebut'], 'catatan' => 'Layak diulang.'],
                        'saran_jadwal' => 'Kamis pukul 19.00 WIB.',
                    ])]]]]],
                    'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 300],
                ]);
            }

            return Http::response('', 404);
        });
    }

    private function igPost(array $attrs = []): ContentPost
    {
        return ContentPost::query()->create(array_merge([
            'platform' => 'instagram', 'external_id' => '17890000000000001', 'title' => 'Rutinitas pagi pakai sabun wajah lembut',
            'url' => 'https://www.instagram.com/reel/C1aBcDeFgH/', 'posted_at' => Carbon::parse('2026-12-26 19:05', 'Asia/Jakarta'),
            'views' => 3000, 'likes' => 300, 'comments' => 30, 'shares' => 15,
        ], $attrs));
    }

    public function test_link_terisi_sendiri_dari_upload_konten_dan_konten_tersinkron(): void
    {
        $fromUpload = $this->plan(['title' => 'Promo akhir tahun', 'post_date' => '2026-12-27']);
        SocialPost::query()->create([
            'content_planner_item_id' => $fromUpload->id, 'platform' => 'tiktok', 'scheduled_at' => now()->subDay(),
            'status' => SocialPost::PUBLISHED, 'post_url' => 'https://www.tiktok.com/@junso.id/video/7400000000000000009', 'published_at' => now()->subDay(),
        ]);
        $matched = $this->plan();
        $post = $this->igPost();
        $noMatch = $this->plan(['title' => 'Tips tidur', 'hook' => 'Susah tidur', 'post_date' => '2026-12-20']);

        $this->artisan('crm:content-planner-links')->assertSuccessful();

        $fromUpload->refresh();
        $this->assertSame('https://www.tiktok.com/@junso.id/video/7400000000000000009', $fromUpload->post_link);
        $this->assertSame('upload', $fromUpload->link_source);
        $matched->refresh();
        $this->assertSame($post->url, $matched->post_link);
        $this->assertSame($post->id, $matched->content_post_id);
        $this->assertSame('auto', $matched->link_source);
        $this->assertNull($noMatch->fresh()->post_link);
    }

    public function test_link_yang_diganti_manual_disambungkan_ke_konten_tersinkron(): void
    {
        $owner = $this->user(UserRole::Owner);
        $item = $this->plan(['post_date' => '2026-12-10']);
        $post = $this->igPost(['posted_at' => Carbon::parse('2026-12-11 08:00', 'Asia/Jakarta')]);

        $this->actingAs($owner)->patch("/tasks/content-planner/items/{$item->id}/status", ['post_link' => 'https://instagram.com/reel/C1aBcDeFgH/?igsh=abc'])->assertRedirect();

        $item->refresh();
        $this->assertSame($post->id, $item->content_post_id);
        $this->assertSame('manual', $item->link_source);
    }

    public function test_analisis_dari_jadwal_membandingkan_rencana_dan_memberi_ide_jadwal_baru(): void
    {
        $this->fakeAi();
        $owner = $this->user(UserRole::Owner);
        $post = $this->igPost();
        $item = $this->plan(['post_link' => $post->url, 'content_post_id' => $post->id]);

        $this->actingAs($owner)->postJson("/tasks/content-planner/items/{$item->id}/analisis")->assertOk();
        $this->actingAs($owner)->postJson("/tasks/content-planner/items/{$item->id}/analisis/proses")->assertOk()->assertJsonPath('status', ContentLinkAnalysis::DONE);

        $row = ContentLinkAnalysis::query()->sole();
        $this->assertSame($item->id, $row->content_planner_item_id);
        $this->assertSame(100, $row->result['rencana_vs_hasil']['nilai']);
        $this->assertSame('Kamis pukul 19.00 WIB.', $row->result['saran_jadwal']);
        $prompt = (string) (end($this->geminiBodies)['contents'][0]['parts'][1]['text'] ?? json_encode(end($this->geminiBodies)));
        $this->assertStringContainsString('Jadwal Konten NOT', $prompt);
        $this->assertStringContainsString('Kulit kusam tiap pagi', $prompt);
        $schema = json_encode(end($this->geminiBodies));
        $this->assertStringContainsString('rencana_vs_hasil', (string) $schema);

        $this->actingAs($owner)->getJson("/tasks/content-planner/items/{$item->id}/analisis")->assertOk()
            ->assertJsonPath('analysis.result.skor', 82)->assertJsonPath('can_run', true);

        $this->actingAs($owner)->postJson("/tasks/content-planner/items/{$item->id}/jadwal-baru")->assertOk();
        $new = ContentPlannerItem::query()->where('source_sheet', 'analisis-ai')->sole();
        $this->assertSame('Pagi 15 detik', $new->title);
        $this->assertSame('Pagi ini kulitku beda', $new->hook);
        $this->assertNull($new->approval_status);
        $this->assertSame(['INSTAGRAM', 'TIKTOK'], $new->platforms);
    }

    public function test_karyawan_tanpa_izin_hanya_bisa_membaca_hasil(): void
    {
        $staff = $this->user(UserRole::Karyawan);
        $item = $this->plan(['post_link' => 'https://www.instagram.com/reel/C1aBcDeFgH/']);

        $this->actingAs($staff)->getJson("/tasks/content-planner/items/{$item->id}/analisis")->assertOk()->assertJsonPath('can_run', false);
        $this->actingAs($staff)->postJson("/tasks/content-planner/items/{$item->id}/analisis")->assertForbidden();
        $this->actingAs($staff)->postJson("/tasks/content-planner/items/{$item->id}/jadwal-baru")->assertForbidden();
        $this->assertSame(0, ContentLinkAnalysis::query()->count());

        $planner = $this->user(UserRole::Karyawan, ['content_planner.manage']);
        $this->actingAs($planner)->postJson("/tasks/content-planner/items/{$item->id}/analisis")->assertOk();
    }

    public function test_jadwal_tanpa_link_tidak_bisa_dianalisis(): void
    {
        $owner = $this->user(UserRole::Owner);
        $item = $this->plan();

        $this->actingAs($owner)->postJson("/tasks/content-planner/items/{$item->id}/analisis")->assertStatus(422);
    }

    public function test_analisis_otomatis_setelah_24_jam_tanpa_memakai_jatah_harian(): void
    {
        $owner = $this->user(UserRole::Owner);
        $old = $this->plan(['post_link' => 'https://www.instagram.com/reel/C1aBcDeFgH/']);
        $fresh = $this->plan(['post_date' => '2026-12-28', 'post_time' => '08:00', 'post_link' => 'https://www.instagram.com/reel/ZZZZZZZZZZ/']);

        $links = app(ContentPlannerLinkService::class);
        $this->assertSame(1, $links->queueAutoAnalyses());
        $this->assertSame(0, $links->queueAutoAnalyses());

        $row = ContentLinkAnalysis::query()->sole();
        $this->assertSame($old->id, $row->content_planner_item_id);
        $this->assertTrue($row->auto);
        $this->assertSame(0, app(ContentLinkAnalyzer::class)->usedToday($owner));
        $this->assertSame(0, $fresh->analyses()->count());

        // CRM salinan di laptop tidak menganalisis otomatis.
        config(['services.platform_guard.enabled' => true]);
        $old->analyses()->delete();
        $this->assertSame(0, $links->queueAutoAnalyses());
    }

    public function test_kartu_jadwal_membawa_skor_analisis_terakhir(): void
    {
        $item = $this->plan(['post_link' => 'https://www.instagram.com/reel/C1aBcDeFgH/']);
        $owner = $this->user(UserRole::Owner);
        ContentLinkAnalysis::query()->create([
            'user_id' => $owner->id, 'url' => $item->post_link, 'platform' => 'instagram', 'content_planner_item_id' => $item->id,
            'status' => ContentLinkAnalysis::DONE, 'result' => ['skor' => 77, 'rencana_vs_hasil' => ['nilai' => 60]],
        ]);

        $items = app(ContentPlannerService::class)->pageData([], true)['items'];
        $this->assertSame(['status' => ContentLinkAnalysis::DONE, 'skor' => 77, 'rencana' => 60], $items[0]['analysis']);
    }
}
