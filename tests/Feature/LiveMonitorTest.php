<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\ContentPost;
use App\Models\CrmSetting;
use App\Models\LiveSchedule;
use App\Models\LiveSession;
use App\Models\SyncLog;
use App\Models\User;
use App\Services\ActivityService;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\LiveMonitorService;
use App\Services\OmnichannelSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Pantauan LIVE & konten harian di dashboard.
 */
class LiveMonitorTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $budi;

    /** @var list<array<string, mixed>> */
    private array $tiktokLives = [];

    /** @var list<array<string, mixed>>|null */
    private ?array $tiktokMinutes = [];

    private bool $tiktokFaked = false;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-06 19:00', 'Asia/Jakarta'));
        $this->owner = User::query()->create(['name' => 'Owner', 'email' => 'o@example.test', 'role' => UserRole::Owner, 'password' => 'Rahasia1234']);
        $this->budi = User::query()->create(['name' => 'Budi', 'email' => 'b@example.test', 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_content_views_are_counted_per_day_from_snapshots(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 10:00', 'Asia/Jakarta'));
        $post = ContentPost::query()->create(['title' => 'Cara pakai serum', 'pillar' => 'edukasi', 'posted_at' => now(), 'views' => 100, 'source' => 'manual']);
        // Konten lama yang baru pertama kali tercatat tidak membuat lonjakan palsu.
        ContentPost::query()->create(['title' => 'Video lama', 'pillar' => 'promo', 'posted_at' => now()->subDays(40), 'views' => 50_000, 'source' => 'manual']);

        Carbon::setTestNow(Carbon::parse('2026-12-06 19:00', 'Asia/Jakarta'));
        $post->update(['views' => 250]);

        $data = app(LiveMonitorService::class)->dashboard(true);
        $this->assertSame(150, $data['today']['content_views']);
        $this->assertSame(100, $data['yesterday']['content_views']);
        $this->assertSame(1, $data['yesterday']['new_posts']);
        $this->assertCount(14, $data['daily']);
        $this->assertSame('Cara pakai serum', $data['top_content'][0]['title']);
        $this->assertSame(250, $data['top_content'][0]['gained']);
        $this->assertCount(1, $data['top_content']);
    }

    public function test_stale_sessions_are_closed_automatically(): void
    {
        $api = LiveSession::query()->create([
            'platform' => 'tiktok', 'external_id' => 'room1', 'host_name' => 'Host API', 'started_at' => now()->subHour(),
            'is_live' => true, 'last_seen_at' => now()->subMinutes(30), 'source' => 'api',
        ]);
        $manual = LiveSession::query()->create([
            'host_name' => 'Lupa', 'started_at' => now()->subHours(13), 'is_live' => true, 'source' => 'manual',
        ]);
        $fresh = LiveSession::query()->create([
            'host_name' => 'Masih', 'started_at' => now()->subMinutes(10), 'is_live' => true, 'source' => 'manual',
        ]);

        $this->artisan('crm:live-watch')->assertSuccessful();

        $this->assertFalse($api->fresh()->is_live);
        $this->assertNotNull($api->fresh()->ended_at);
        $this->assertFalse($manual->fresh()->is_live);
        $this->assertSame(720, $manual->fresh()->durationMinutes());
        $this->assertTrue($fresh->fresh()->is_live);
    }

    public function test_tiktok_rows_mark_ongoing_live_only_when_explicit(): void
    {
        $adapter = app(TikTokShopAdapter::class);
        $start = now()->subMinutes(20)->timestamp;

        $live = $adapter->normalizeLiveSession(['id' => 'r1', 'start_time' => $start, 'status' => 'LIVE', 'views' => 300]);
        $this->assertTrue($live['is_live']);
        $this->assertNull($live['ended_at']);

        $done = $adapter->normalizeLiveSession(['id' => 'r2', 'start_time' => $start, 'views' => 300]);
        $this->assertFalse($done['is_live']);
        $this->assertNotNull($done['ended_at']);
    }

    public function test_dashboards_include_live_monitor(): void
    {
        $this->actingAs($this->budi)->get('/karyawan')
            ->assertInertia(fn (Assert $page) => $page->has('liveMonitor.daily', 14)->where('liveMonitor.financial', false));
    }

    public function test_schedule_reminds_team_and_links_live_detected_from_tiktok(): void
    {
        // 19.00 WIB sekarang → jadwalkan 19.30 WIB.
        $this->actingAs($this->budi)->post('/live-schedules', [
            'host_name' => 'Sari', 'title' => 'Flash sale', 'live_url' => 'https://www.tiktok.com/@junso/live',
            'scheduled_at' => '2026-12-06T19:30', 'planned_minutes' => 90,
        ])->assertSessionHas('success');

        $schedule = LiveSchedule::query()->sole();
        $this->assertSame('2026-12-06 12:30:00', $schedule->scheduled_at->utc()->format('Y-m-d H:i:s'));
        $this->assertStringContainsString('LIVE dijadwalkan hari ini pukul 19.30 WIB: Sari', app(ActivityService::class)->feedFor($this->owner)['items'][0]['message']);

        // Belum 15 menit sebelum → belum diingatkan.
        $this->artisan('crm:live-watch')->assertSuccessful();
        $this->assertNull($schedule->fresh()->reminded_at);

        Carbon::setTestNow(Carbon::parse('2026-12-06 19:20', 'Asia/Jakarta'));
        $this->artisan('crm:live-watch')->assertSuccessful();
        $this->assertNotNull($schedule->fresh()->reminded_at);
        $this->assertStringContainsString('10 menit lagi: LIVE Sari pukul 19.30 WIB', app(ActivityService::class)->feedFor($this->budi)['items'][0]['message']);

        $this->actingAs($this->owner)->getJson('/live-monitor')
            ->assertJsonPath('schedules.0.live_url', 'https://www.tiktok.com/@junso/live')
            ->assertJsonPath('schedules.0.status', 'scheduled');

        // Tidak ada tombol "Mulai" manual lagi: LIVE terdeteksi sendiri dari TikTok.
        $this->actingAs($this->budi)->post("/live-schedules/{$schedule->id}/start")->assertNotFound();
        $channel = $this->configureTikTok();
        $this->fakeTikTok([$this->liveRow(['host_name' => 'Sari', 'status' => 'LIVE', 'start_time' => now()->timestamp])]);
        app(OmnichannelSyncService::class)->syncTikTokAnalytics($channel, 3);

        $session = LiveSession::query()->sole();
        $this->assertTrue($session->is_live);
        $this->assertSame('https://www.tiktok.com/@junso/live', $session->live_url);
        $this->assertSame('started', $schedule->fresh()->status);
        $this->assertSame($session->id, $schedule->fresh()->live_session_id);
    }

    public function test_missed_schedule_is_flagged_and_bad_links_rejected(): void
    {
        $this->actingAs($this->owner)->post('/live-schedules', [
            'host_name' => 'Rina', 'scheduled_at' => '2026-12-06T13:00',
        ])->assertSessionHasErrors('scheduled_at');

        $this->actingAs($this->owner)->post('/live-schedules', [
            'host_name' => 'Rina', 'scheduled_at' => '2026-12-06T20:00', 'live_url' => 'javascript:alert(1)',
        ])->assertSessionHasErrors('live_url');

        $this->actingAs($this->owner)->post('/live-schedules', ['host_name' => 'Rina', 'scheduled_at' => '2026-12-06T20:00']);
        Carbon::setTestNow(Carbon::parse('2026-12-06 20:31', 'Asia/Jakarta'));
        $this->artisan('crm:live-watch')->assertSuccessful();
        $this->assertSame('missed', LiveSchedule::query()->sole()->status);
    }

    public function test_manual_input_routes_are_gone(): void
    {
        $session = LiveSession::query()->create(['host_name' => 'X', 'started_at' => now(), 'is_live' => true, 'source' => 'api', 'external_id' => 'r9']);

        $this->actingAs($this->owner)->post('/live-sessions/start', ['host_name' => 'Sari'])->assertNotFound();
        $this->actingAs($this->owner)->post("/live-sessions/{$session->id}/metrics", ['current_viewers' => 5])->assertNotFound();
        $this->actingAs($this->owner)->post("/live-sessions/{$session->id}/finish")->assertNotFound();
        $this->assertSame(0, $session->fresh()->current_viewers);
    }

    public function test_tiktok_sync_drives_live_from_start_to_story_without_input(): void
    {
        $channel = $this->configureTikTok();
        $sync = app(OmnichannelSyncService::class);
        $start = now()->timestamp;

        // 1) TikTok melaporkan LIVE sedang berjalan.
        $this->fakeTikTok([$this->liveRow(['status' => 'LIVE', 'start_time' => $start, 'current_viewers' => 120, 'views' => 800, 'sku_orders' => 3])]);
        $sync->syncTikTokAnalytics($channel, 3);

        $session = LiveSession::query()->sole();
        $this->assertTrue($session->is_live);
        $this->assertSame('api', $session->source);
        $this->assertStringContainsString('Sedang LIVE: Host Rina', app(ActivityService::class)->feedFor($this->budi)['items'][0]['message']);

        // 2) Sinkron berikutnya (2 menit kemudian): angka naik, grafik bertambah.
        Carbon::setTestNow(now()->addMinutes(2));
        $this->fakeTikTok([$this->liveRow(['status' => 'LIVE', 'start_time' => $start, 'current_viewers' => 90, 'views' => 1500, 'sku_orders' => 7])]);
        $sync->syncTikTokAnalytics($channel, 3);

        $admin = User::query()->create(['name' => 'Admin', 'email' => 'a@example.test', 'role' => UserRole::Administrator, 'password' => 'Rahasia1234']);
        $this->actingAs($admin)->getJson('/live-monitor')
            ->assertOk()
            ->assertJsonPath('connected', true)
            ->assertJsonPath('auto_sync', true)
            ->assertJsonPath('sync_failed', false)
            ->assertJsonPath('now.0.current_viewers', 90)
            ->assertJsonPath('now.0.views', 1500)
            ->assertJsonPath('now.0.peak', 120)
            ->assertJsonPath('now.0.gmv', null)
            ->assertJsonCount(2, 'now.0.timeline');
        $this->actingAs($this->owner)->getJson('/live-monitor')->assertJsonPath('now.0.gmv', 1_250_000);
        $this->actingAs($this->budi)->get('/karyawan')->assertInertia(fn (Assert $page) => $page->where('liveMonitor.now.0.host_name', 'Host Rina'));

        // 3) LIVE selesai: TikTok mengirim jam selesai + data per menit untuk story.
        Carbon::setTestNow(now()->addMinutes(60));
        $this->fakeTikTok(
            [$this->liveRow(['start_time' => $start, 'end_time' => now()->timestamp, 'views' => 4000, 'sku_orders' => 15])],
            [
                ['timestamp' => $start + 60, 'viewers' => 40, 'total_views' => 300, 'sku_orders' => 1],
                ['timestamp' => $start + 1800, 'viewers' => 260, 'total_views' => 2600, 'sku_orders' => 8],
                ['timestamp' => $start + 3600, 'viewers' => 150, 'total_views' => 4000, 'sku_orders' => 15],
            ],
        );
        $sync->syncTikTokAnalytics($channel, 3);

        $session->refresh();
        $this->assertFalse($session->is_live);
        $this->assertSame(260, $session->peak_viewers);
        $this->assertNotNull($session->story_synced_at);
        $this->assertStringContainsString('LIVE Host Rina selesai', app(ActivityService::class)->feedFor($this->owner)['items'][0]['message']);

        $this->actingAs($this->budi)->getJson("/live/sessions/{$session->id}")
            ->assertOk()
            ->assertJsonCount(3, 'story')
            ->assertJsonPath('story.1.viewers', 260)
            ->assertJsonPath('story.2.views', 4000);

        // Story sudah ada: sinkron berikutnya tidak menarik ulang.
        $this->assertFalse(app(LiveMonitorService::class)->needsStory($session->fresh()));
    }

    public function test_story_failure_does_not_break_sync_and_retries_later(): void
    {
        $channel = $this->configureTikTok();
        $start = now()->subHours(2)->timestamp;
        $this->fakeTikTok([$this->liveRow(['start_time' => $start, 'end_time' => now()->subHour()->timestamp])], null);

        $result = app(OmnichannelSyncService::class)->syncTikTokAnalytics($channel, 3);
        $this->assertSame(1, $result['live_synced']);

        $session = LiveSession::query()->sole();
        $this->assertSame('failed', SyncLog::query()->where('topic', 'analytics.live_minutes')->sole()->status);
        $this->assertSame('success', SyncLog::query()->where('topic', 'analytics.sync')->sole()->status);
        $this->assertFalse(app(LiveMonitorService::class)->needsStory($session));

        Carbon::setTestNow(now()->addMinutes(31));
        $this->assertTrue(app(LiveMonitorService::class)->needsStory($session->fresh()));
    }

    public function test_status_shows_not_connected_and_failed_sync(): void
    {
        $this->actingAs($this->budi)->getJson('/live-monitor')
            ->assertJsonPath('connected', false)
            ->assertJsonPath('sync_failed', false);

        $channel = $this->configureTikTok();
        SyncLog::query()->create(['channel_id' => $channel->id, 'direction' => 'inbound', 'topic' => 'analytics.sync', 'status' => 'failed', 'message' => 'scope', 'created_at' => now()]);
        $this->actingAs($this->budi)->getJson('/live-monitor')
            ->assertJsonPath('connected', true)
            ->assertJsonPath('sync_failed', true);
    }

    private function configureTikTok(): Channel
    {
        CrmSetting::set('tiktok_app_key', 'app_key_live');
        CrmSetting::set('tiktok_app_secret', 'app_secret_live');
        CrmSetting::set('tiktok_env', 'production');
        CrmSetting::set('tiktok_auto_sync_analytics', '1');

        return Channel::query()->create([
            'code' => ChannelCode::TikTok->value, 'name' => 'TikTok Shop', 'external_shop_id' => '749001122', 'mode' => 'live',
            'credentials' => ['shop_cipher' => 'CIPHER'], 'access_token' => 'tts_access', 'refresh_token' => 'tts_refresh',
            'token_expires_at' => now()->addDays(5), 'is_active' => true,
        ]);
    }

    /** @param  array<string, mixed>  $over */
    private function liveRow(array $over): array
    {
        return [
            'id' => 'live-room-7', 'host_name' => 'Host Rina', 'title' => 'Flash Sale', 'views' => 0, 'sku_orders' => 0,
            'gmv' => ['amount' => '1250000', 'currency' => 'IDR'], ...$over,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $lives
     * @param  list<array<string, mixed>>|null  $minutes  null = endpoint per menit gagal
     */
    private function fakeTikTok(array $lives, ?array $minutes = []): void
    {
        $this->tiktokLives = $lives;
        $this->tiktokMinutes = $minutes;
        if ($this->tiktokFaked) {
            return;
        }
        $this->tiktokFaked = true;

        // Http::fake menumpuk stub; closure membaca data terbaru agar tiap sinkron bisa beda.
        $base = 'https://open-api.tiktokglobalshop.com/analytics/';
        Http::fake([
            $base.'202509/shop_lives/performance*' => fn () => Http::response(['code' => 0, 'message' => 'Success', 'data' => ['live_stream_sessions' => $this->tiktokLives, 'next_page_token' => '']]),
            $base.'202509/shop_lives/product_performance*' => Http::response(['code' => 0, 'data' => ['products' => []]]),
            $base.'202510/shop_lives/*' => fn () => $this->tiktokMinutes === null
                ? Http::response(['code' => 36009004, 'message' => 'Data not ready'])
                : Http::response(['code' => 0, 'data' => ['performance_per_minutes' => $this->tiktokMinutes]]),
            $base.'202509/shop_videos/performance*' => Http::response(['code' => 0, 'data' => ['videos' => [], 'next_page_token' => '']]),
        ]);
    }
}
