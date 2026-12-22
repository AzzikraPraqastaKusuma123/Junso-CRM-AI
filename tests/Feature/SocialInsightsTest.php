<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\CrmSetting;
use App\Models\SocialBroadcast;
use App\Models\SocialInsight;
use App\Models\User;
use App\Services\Social\PostingTimeAdvisor;
use App\Services\Social\SocialInsightService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Analitik Instagram, Facebook, dan Threads dari API insights, dan saran jam dari data platform sendiri. */
class SocialInsightsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-22 03:00:00', 'UTC')); // 10.00 WIB
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function connect(): void
    {
        CrmSetting::set('meta_connection', Crypt::encryptString((string) json_encode([
            'user_token' => 'user-token',
            'pages' => [['id' => 'page1', 'name' => 'Junso Official', 'token' => 'page-token', 'ig_id' => 'ig1', 'ig_username' => 'junso.official']],
            'selected_page_id' => 'page1',
        ])));
        CrmSetting::set('threads_connection', Crypt::encryptString((string) json_encode([
            'token' => 'threads-token', 'user_id' => 'th1', 'username' => 'junso.official',
            'expires_at' => now()->addDays(50)->toIso8601String(), 'refreshed_at' => now()->toIso8601String(),
        ])));
    }

    private function published(string $platform, string $format, string $remoteId, string $title, string $at, ?int $by = null): SocialBroadcast
    {
        return SocialBroadcast::query()->create([
            'kind' => SocialBroadcast::KIND_CONTENT, 'format' => $format, 'platform' => $platform, 'title' => $title,
            'status' => SocialBroadcast::PUBLISHED, 'remote_post_id' => $remoteId, 'post_url' => "https://contoh.test/{$remoteId}",
            'scheduled_at' => $at, 'published_at' => $at, 'created_by' => $by,
        ]);
    }

    private function fakeApis(bool $igAllowed = true): void
    {
        Http::fake(function (Request $request) use ($igAllowed) {
            $url = $request->url();
            if (str_contains($url, '/ig-media-1/insights')) {
                return $igAllowed
                    ? Http::response(['data' => [
                        ['name' => 'views', 'values' => [['value' => 1500]]],
                        ['name' => 'reach', 'values' => [['value' => 900]]],
                        ['name' => 'likes', 'values' => [['value' => 120]]],
                        ['name' => 'comments', 'values' => [['value' => 8]]],
                        ['name' => 'shares', 'values' => [['value' => 5]]],
                        ['name' => 'saved', 'values' => [['value' => 30]]],
                    ]])
                    : Http::response(['error' => ['message' => '(#10) Application does not have permission for this action', 'code' => 10]], 403);
            }
            if (str_contains($url, '/page1_post1/insights')) {
                return Http::response(['error' => ['message' => '(#100) The value must be a valid insights metric', 'code' => 100]], 400);
            }
            if (str_contains($url, '/page1_post1')) {
                return Http::response(['likes' => ['summary' => ['total_count' => 40]], 'comments' => ['summary' => ['total_count' => 3]], 'shares' => ['count' => 2]]);
            }
            if (str_contains($url, '/fbvideo9/video_insights')) {
                return Http::response(['data' => [['name' => 'fb_reels_total_plays', 'values' => [['value' => 2200]]]]]);
            }
            if (str_contains($url, '/fbvideo9')) {
                return Http::response(['likes' => ['summary' => ['total_count' => 70]], 'comments' => ['summary' => ['total_count' => 6]]]);
            }
            if (str_contains($url, 'graph.threads.net/v1.0/th-media-1/insights')) {
                return Http::response(['data' => [
                    ['name' => 'views', 'values' => [['value' => 640]]],
                    ['name' => 'likes', 'values' => [['value' => 25]]],
                    ['name' => 'replies', 'values' => [['value' => 4]]],
                    ['name' => 'reposts', 'values' => [['value' => 2]]],
                    ['name' => 'quotes', 'values' => [['value' => 1]]],
                    ['name' => 'shares', 'values' => [['value' => 3]]],
                ]]);
            }

            return Http::response(['error' => ['message' => 'tidak dikenal', 'code' => 1]], 404);
        });
    }

    public function test_angka_instagram_facebook_dan_threads_diambil_tanpa_menebak_yang_tidak_diizinkan(): void
    {
        $this->connect();
        $owner = User::factory()->create(['role' => UserRole::Owner->value, 'is_active' => true]);
        $this->published('instagram', 'feed', 'ig-media-1', 'Rutinitas pagi', '2026-12-20 12:00:00', $owner->id);
        $this->published('facebook', 'foto', 'page1_post1', 'Promo akhir tahun', '2026-12-21 05:00:00');
        $this->published('facebook', 'reels', 'fbvideo9', 'Reel pagi', '2026-12-21 06:00:00');
        $this->published('threads', 'teks', 'th-media-1', 'Tanya jawab', '2026-12-21 13:00:00');
        $this->fakeApis();

        $r = app(SocialInsightService::class)->sync();
        $this->assertSame(['synced' => 4, 'failed' => 0, 'blocked' => []], $r);

        $ig = SocialInsight::query()->where('platform', 'instagram')->sole();
        $this->assertSame([1500, 900, 120, 8, 5, 30], [$ig->views, $ig->reach, $ig->likes, $ig->comments, $ig->shares, $ig->saves]);
        $this->assertSame([$owner->id, 'Rutinitas pagi'], [$ig->created_by, $ig->title]);

        // Facebook: likes, komentar, dan share tersimpan. Views ditolak Meta, jadi dibiarkan kosong.
        $fb = SocialInsight::query()->where('remote_id', 'page1_post1')->sole();
        $this->assertSame([null, 40, 3, 2], [$fb->views, $fb->likes, $fb->comments, $fb->shares]);
        $reel = SocialInsight::query()->where('remote_id', 'fbvideo9')->sole();
        $this->assertSame([2200, 70, 6, null], [$reel->views, $reel->likes, $reel->comments, $reel->shares]);

        // Threads: balasan menjadi komentar, share digabung repost.
        $th = SocialInsight::query()->where('platform', 'threads')->sole();
        $this->assertSame([640, 25, 4, 5], [$th->views, $th->likes, $th->comments, $th->shares]);

        // Putaran berikutnya dalam jam yang sama tidak meminta ulang.
        Http::fake();
        $this->assertSame(0, app(SocialInsightService::class)->sync()['synced']);
        Http::assertNothingSent();

        // Analitik menampilkan angka per platform.
        $d = $this->actingAs($owner)->getJson('/agen/upload/analytics?days=7')->assertOk()->json();
        $this->assertSame([1, 1500, 900, 30], [$d['meta']['instagram']['posts'], $d['meta']['instagram']['views'], $d['meta']['instagram']['reach'], $d['meta']['instagram']['saves']]);
        $this->assertSame([2, 2200, 110], [$d['meta']['facebook']['posts'], $d['meta']['facebook']['views'], $d['meta']['facebook']['likes']]);
        $this->assertSame(['hour' => 19, 'posts' => 1, 'avg' => 1500], $d['meta']['instagram']['hours'][19], '12.00 UTC = 19.00 WIB');
        $this->assertSame('Reel pagi', $d['meta']['facebook']['top'][0]['title']);
        $this->assertTrue($d['insights']['instagram']['ok']);
    }

    public function test_izin_instagram_belum_ada_dicatat_dan_platform_lain_tetap_jalan(): void
    {
        $this->connect();
        $this->published('instagram', 'feed', 'ig-media-1', 'Rutinitas pagi', '2026-12-20 12:00:00');
        $this->published('threads', 'teks', 'th-media-1', 'Tanya jawab', '2026-12-21 13:00:00');
        $this->fakeApis(igAllowed: false);

        $r = app(SocialInsightService::class)->sync();
        $this->assertSame(['instagram'], $r['blocked']);
        $this->assertSame(1, $r['synced']);
        $this->assertSame(0, SocialInsight::query()->where('platform', 'instagram')->count());
        $status = SocialInsightService::status();
        $this->assertFalse($status['instagram']['ok']);
        $this->assertStringContainsString('instagram_manage_insights', (string) $status['instagram']['error']);
        $this->assertTrue($status['threads']['ok']);

        $this->artisan('crm:social-insights')->assertSuccessful();
    }

    public function test_saran_jam_instagram_memakai_data_instagram_sendiri_bila_cukup(): void
    {
        foreach (range(1, 12) as $i) {
            SocialInsight::query()->create([
                'platform' => 'instagram', 'remote_id' => "ig{$i}", 'posted_at' => Carbon::parse('2026-12-01 13:00:00', 'UTC')->addDays($i), // 20.00 WIB
                'views' => $i % 2 === 0 ? 5000 : 4000, 'synced_at' => now(),
            ]);
        }
        foreach (range(1, 4) as $i) {
            SocialInsight::query()->create([
                'platform' => 'instagram', 'remote_id' => "igpagi{$i}", 'posted_at' => Carbon::parse('2026-12-01 01:00:00', 'UTC')->addDays($i), // 08.00 WIB
                'views' => 300, 'synced_at' => now(),
            ]);
        }

        [$ranking, $reason] = app(PostingTimeAdvisor::class)->ranking('instagram');
        $this->assertSame(20, $ranking[0]);
        $this->assertStringContainsString('Instagram', $reason);
        $this->assertStringNotContainsString('TikTok', $reason);
    }
}
