<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ContentPlannerItem;
use App\Models\ContentPlannerVideo;
use App\Models\CrmSetting;
use App\Models\SocialPost;
use App\Models\SystemAlert;
use App\Models\User;
use App\Services\Social\MetaConnectionService;
use App\Services\Social\SocialVideoCleanup;
use App\Services\TokenMonitorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Login Meta tipe Business, cek kesehatan token, pembersihan file video, dan tanda jadwal di kalender. */
class SocialPublishMaintenanceTest extends TestCase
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

    private function item(string $title = 'Cara pakai Face Wash'): ContentPlannerItem
    {
        return ContentPlannerItem::query()->create([
            'title' => $title,
            'post_date' => '2026-12-19',
            'platforms' => ['INSTAGRAM', 'FACEBOOK', 'TIKTOK'],
            'content_type' => 'REEL',
            'approval_status' => 'APPROVED',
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

    private function socialPost(ContentPlannerItem $item, string $platform, string $status, string $scheduledUtc = '2026-12-19 08:00:00'): SocialPost
    {
        return SocialPost::query()->create([
            'content_planner_item_id' => $item->id,
            'platform' => $platform,
            'scheduled_at' => Carbon::parse($scheduledUtc, 'UTC'),
            'status' => $status,
        ]);
    }

    private function connectMeta(?string $expiresAt = null): void
    {
        CrmSetting::set('meta_app_id', '123');
        CrmSetting::set('meta_app_secret', 'rahasia');
        CrmSetting::set('meta_connection', Crypt::encryptString((string) json_encode([
            'user_token' => 'user-token',
            'user_token_expires_at' => $expiresAt,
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

    private function metaCard(): ?array
    {
        $method = new \ReflectionMethod(TokenMonitorService::class, 'channelTokens');

        return collect($method->invoke(app(TokenMonitorService::class)))->firstWhere('code', 'meta');
    }

    public function test_login_meta_memakai_config_id_bila_diisi(): void
    {
        $admin = $this->user(UserRole::Administrator);
        CrmSetting::set('meta_app_id', '123');
        CrmSetting::set('meta_app_secret', 'rahasia');

        $plain = urldecode((string) $this->actingAs($admin)->get('/settings/meta/connect')->headers->get('Location'));
        $this->assertStringContainsString('scope=pages_show_list', $plain);
        $this->assertStringNotContainsString('config_id', $plain);

        CrmSetting::set('meta_login_config_id', '5550001');
        $business = urldecode((string) $this->actingAs($admin)->get('/settings/meta/connect')->headers->get('Location'));
        $this->assertStringContainsString('config_id=5550001', $business);
        $this->assertStringNotContainsString('scope=', $business);
        $this->assertTrue(app(MetaConnectionService::class)->status()['business_login']);
    }

    public function test_setelan_menyimpan_config_id_hanya_angka(): void
    {
        $admin = $this->user(UserRole::Administrator);
        $base = ['shopee_env' => 'production', 'tiktok_env' => 'production', 'ai_provider' => 'local', 'auto_sync_stock' => true];

        $this->actingAs($admin)->put('/settings', $base + ['meta_login_config_id' => 'abc'])
            ->assertSessionHasErrors('meta_login_config_id');

        $this->actingAs($admin)->put('/settings', $base + ['meta_login_config_id' => '5550001'])
            ->assertSessionHasNoErrors();
        $this->assertSame('5550001', CrmSetting::get('meta_login_config_id'));
    }

    public function test_sambungan_tetap_dibuat_bila_token_jangka_panjang_ditolak(): void
    {
        $admin = $this->user(UserRole::Administrator);
        CrmSetting::set('meta_app_id', '123');
        CrmSetting::set('meta_app_secret', 'rahasia');
        CrmSetting::set('meta_login_config_id', '5550001');

        $location = (string) $this->actingAs($admin)->get('/settings/meta/connect')->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'fb_exchange_token')) {
                return Http::response(['error' => ['message' => 'Unsupported', 'code' => 100]], 400);
            }
            if (str_contains($url, 'oauth/access_token')) {
                return Http::response(['access_token' => 'short-user', 'expires_in' => 3600]);
            }
            if (str_contains($url, 'me/accounts')) {
                return Http::response(['data' => [['id' => 'p2', 'name' => 'Junso Official', 'access_token' => 'pt2']]]);
            }

            return Http::response(['instagram_business_account' => ['id' => 'ig2', 'username' => 'junso.official']]);
        });

        $this->actingAs($admin)->get('/settings/meta/callback?state='.$query['state'].'&code=abc')
            ->assertSessionHas('success');

        $status = app(MetaConnectionService::class)->status();
        $this->assertTrue($status['connected']);
        $this->assertNotNull($status['user_token_expires_at']);
        $this->assertSame('expiring_soon', $this->metaCard()['status']);
    }

    public function test_token_meta_ditolak_memunculkan_alarm_lalu_pulih(): void
    {
        $this->connectMeta();

        $rejected = true;
        Http::fake(function () use (&$rejected) {
            return $rejected
                ? Http::response(['error' => ['message' => 'Session has expired', 'code' => 190]], 400)
                : Http::response(['id' => 'page1']);
        });
        $this->artisan('crm:social-maintenance')->assertSuccessful();

        $alert = SystemAlert::query()->where('code', MetaConnectionService::ALERT_INVALID)->first();
        $this->assertNotNull($alert);
        $this->assertSame(SystemAlert::STATUS_OPEN, $alert->status);
        $card = $this->metaCard();
        $this->assertSame('expired', $card['status']);
        $this->assertStringContainsString('Sambungkan Ulang', $card['remaining_label']);
        $this->assertStringNotContainsString('page-token', json_encode($card));

        $rejected = false;
        $this->assertTrue(app(MetaConnectionService::class)->checkHealth());
        $this->assertSame(SystemAlert::STATUS_RESOLVED, $alert->refresh()->status);
        $this->assertSame('active', $this->metaCard()['status']);
    }

    public function test_login_meta_hampir_habis_memberi_peringatan(): void
    {
        $this->connectMeta(now()->addDays(3)->toIso8601String());
        Http::fake(['graph.facebook.com/*' => Http::response(['id' => 'page1'])]);

        $this->assertTrue(app(MetaConnectionService::class)->checkHealth());
        $this->assertTrue(SystemAlert::query()->where('code', MetaConnectionService::ALERT_EXPIRING)->exists());
        $this->assertSame('expiring_soon', $this->metaCard()['status']);
    }

    public function test_meta_tidak_tampil_di_token_monitor_bila_belum_diatur(): void
    {
        $this->assertNull($this->metaCard());
        $this->assertNull(app(MetaConnectionService::class)->checkHealth());
    }

    public function test_file_video_dihapus_setelah_tidak_dibutuhkan(): void
    {
        $disk = Storage::disk('local');

        // Semua jadwal selesai 8 hari lalu: dihapus.
        $old = $this->item('Lama');
        $oldVideo = $this->video($old);
        $oldPost = $this->socialPost($old, SocialPost::INSTAGRAM, SocialPost::PUBLISHED);
        SocialPost::query()->whereKey($oldPost->id)->update(['updated_at' => now()->subDays(8)]);
        ContentPlannerVideo::query()->whereKey($oldVideo->id)->update(['updated_at' => now()->subDays(8)]);

        // Selesai 2 hari lalu: masih disimpan untuk platform lain atau Coba lagi.
        $recent = $this->item('Baru');
        $recentVideo = $this->video($recent);
        $recentPost = $this->socialPost($recent, SocialPost::FACEBOOK, SocialPost::PUBLISHED);
        SocialPost::query()->whereKey($recentPost->id)->update(['updated_at' => now()->subDays(2)]);
        ContentPlannerVideo::query()->whereKey($recentVideo->id)->update(['updated_at' => now()->subDays(8)]);

        // Masih ada jadwal yang menunggu: tidak disentuh walau videonya lama.
        $waiting = $this->item('Menunggu');
        $waitingVideo = $this->video($waiting);
        $this->socialPost($waiting, SocialPost::INSTAGRAM, SocialPost::PUBLISHED);
        $this->socialPost($waiting, SocialPost::TIKTOK, SocialPost::SCHEDULED);
        SocialPost::query()->where('content_planner_item_id', $waiting->id)->update(['updated_at' => now()->subDays(10)]);
        ContentPlannerVideo::query()->whereKey($waitingVideo->id)->update(['updated_at' => now()->subDays(10)]);

        // Video tanpa jadwal sama sekali: tidak disentuh.
        $noSchedule = $this->video($this->item('Belum dijadwalkan'));

        // Konten sudah dihapus dari Content Planner: file yatim dihapus.
        $disk->put('social-videos/9999/yatim.mp4', 'x');
        touch($disk->path('social-videos/9999/yatim.mp4'), now()->subDays(2)->getTimestamp());

        // Potongan unggahan yang tidak selesai.
        $disk->put('social-videos/chunks/1/up1/0.part', 'x');
        touch($disk->path('social-videos/chunks/1/up1/0.part'), now()->subDays(2)->getTimestamp());
        $disk->put('social-videos/chunks/1/up2/0.part', 'x');

        $stats = app(SocialVideoCleanup::class)->run();

        $this->assertSame(['finished' => 1, 'orphans' => 1, 'chunks' => 1], $stats);
        $this->assertFalse($disk->exists($oldVideo->path));
        $this->assertNull(ContentPlannerVideo::query()->find($oldVideo->id));
        $this->assertTrue($disk->exists($recentVideo->path));
        $this->assertTrue($disk->exists($waitingVideo->path));
        $this->assertTrue($disk->exists($noSchedule->path));
        $this->assertFalse($disk->exists('social-videos/9999/yatim.mp4'));
        $this->assertFalse($disk->exists('social-videos/chunks/1/up1'));
        $this->assertTrue($disk->exists('social-videos/chunks/1/up2/0.part'));
    }

    public function test_ringkasan_jadwal_untuk_tanda_di_kalender(): void
    {
        $viewer = $this->user(UserRole::Karyawan);
        $a = $this->item('A');
        $b = $this->item('B');
        $this->socialPost($a, SocialPost::TIKTOK, SocialPost::SCHEDULED, '2026-12-19 08:00:00');
        $this->socialPost($a, SocialPost::INSTAGRAM, SocialPost::PUBLISHED, '2026-12-19 06:00:00');
        $this->socialPost($b, SocialPost::FACEBOOK, SocialPost::CANCELLED);

        $res = $this->actingAs($viewer)->getJson('/tasks/content-planner/social-summary?ids='.$a->id.','.$b->id)
            ->assertOk();

        $marks = $res->json('items.'.$a->id);
        $this->assertCount(2, $marks);
        $this->assertSame(['instagram', '13.00', 'published'], [$marks[0]['platform'], $marks[0]['time'], $marks[0]['status']]);
        $this->assertSame(['tiktok', '15.00', 'scheduled'], [$marks[1]['platform'], $marks[1]['time'], $marks[1]['status']]);
        $this->assertNull($res->json('items.'.$b->id));

        $this->actingAs($this->user(UserRole::Administrator))
            ->getJson('/tasks/content-planner/social-summary?ids='.$a->id)
            ->assertForbidden();
    }
}
