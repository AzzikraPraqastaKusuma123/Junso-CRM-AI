<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ContentPost;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\LiveSession;
use App\Models\User;
use App\Services\Not\NotGroupService;
use App\Services\Not\NotReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class NotAssistantBotFeedTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $staff;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-24 03:00:00', 'UTC')); // 10.00 WIB

        $this->owner = User::factory()->create([
            'name' => 'Owner Junso',
            'role' => UserRole::Owner->value,
            'is_active' => true,
        ]);

        $this->staff = User::factory()->create([
            'name' => 'Zikra',
            'role' => UserRole::Karyawan->value,
            'is_active' => true,
        ]);

        $this->admin = User::factory()->create([
            'name' => 'Admin IT',
            'role' => UserRole::Administrator->value,
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_asisten_junso_room_is_notification_only_and_exposes_live_and_content_insights_without_revenue(): void
    {
        $groups = app(NotGroupService::class);
        $groups->ensure();
        $daily = $groups->room(NotGroupService::DAILY);
        $tech = $groups->room(NotGroupService::IT);
        $this->assertNotNull($daily);
        $this->assertNotNull($tech);
        $this->assertSame($daily->id, $groups->room(NotGroupService::CONTENT)->id);
        $this->assertSame($daily->id, $groups->room(NotGroupService::VIDEO)->id);

        LiveSession::query()->create([
            'platform' => 'tiktok',
            'host_name' => 'Host Neneng',
            'title' => 'LIVE Pagi Skincare',
            'live_url' => 'https://www.tiktok.com/@junsoofficial/live',
            'started_at' => now()->subHours(20),
            'ended_at' => now()->subHours(18),
            'is_live' => false,
            'views_total' => 2400,
            'viewers_total' => 2400,
            'peak_viewers' => 195,
            'likes_count' => 4200,
            'orders_count' => 18,
            'units_sold' => 25,
            'gmv' => 3500000,
        ]);

        ContentPost::query()->create([
            'platform' => 'tiktok',
            'title' => 'Cara atasi muka berminyak pria',
            'pillar' => 'edukasi',
            'url' => 'https://www.tiktok.com/@junsoofficial/video/7722001',
            'posted_at' => now()->subHours(12),
            'views' => 5400,
            'likes' => 310,
            'comments' => 28,
            'shares' => 19,
            'orders_count' => 9,
            'units_sold' => 12,
            'gmv' => 1200000,
        ]);

        $page = $this->actingAs($this->staff)
            ->get('/tasks?mode=chat')
            ->assertOk()
            ->viewData('page')['props'];

        $dailyPayload = collect($page['tasks'])->firstWhere('id', $daily->id);
        $techPayload = collect($page['tasks'])->firstWhere('id', $tech->id);

        $this->assertTrue((bool) $dailyPayload['is_notification_only']);
        $this->assertFalse((bool) $dailyPayload['can_chat']);
        $this->assertFalse((bool) $techPayload['is_notification_only']);
        $this->assertTrue((bool) $techPayload['can_chat']);

        $insights = $page['assistantInsights'];
        $this->assertSame(1, $insights['live']['sessions_7d']);
        $this->assertSame(2400, $insights['live']['total_views_7d']);
        $this->assertSame(18, $insights['live']['orders_7d']);
        $this->assertSame('Host Neneng', $insights['live']['best_host']);
        $this->assertNotEmpty($insights['live']['analysis_note']);

        $this->assertSame(1, $insights['content']['posts_7d']);
        $this->assertSame(5400, $insights['content']['total_views_7d']);
        $this->assertSame('Edukasi Kulit', $insights['content']['best_pillar']);
        $this->assertSame('Cara atasi muka berminyak pria', $insights['content']['top_post']['title']);
        $this->assertNotEmpty($insights['content']['analysis_note']);

        // Pastikan angka rupiah/omzet tidak pernah bocor di payload bersama.
        $json = json_encode($insights) ?: '';
        $this->assertStringNotContainsString('3500000', $json);
        $this->assertStringNotContainsString('1200000', $json);
    }

    public function test_daily_live_feed_includes_content_and_live_analysis_and_followup_evaluation(): void
    {
        $groups = app(NotGroupService::class);
        $groups->ensure();
        $daily = $groups->room(NotGroupService::DAILY);
        $this->assertNotNull($daily);

        // Baseline video lama (untuk perbandingan rata-rata 30 hari).
        ContentPost::query()->create([
            'platform' => 'tiktok',
            'title' => 'Video Baseline',
            'pillar' => 'review',
            'url' => 'https://www.tiktok.com/@junsoofficial/video/100',
            'posted_at' => now()->subDays(5),
            'views' => 1000,
            'likes' => 40,
            'comments' => 5,
            'shares' => 2,
        ]);

        Carbon::setTestNow(now()->addHours(4));

        // Konten baru berumur 3 jam dengan metrik nyata -> kirim kabar tayang + analisis konten.
        ContentPost::query()->create([
            'platform' => 'tiktok',
            'title' => 'Toner Serum Pria 3 Detik Segar',
            'pillar' => 'edukasi',
            'url' => 'https://www.tiktok.com/@junsoofficial/video/200',
            'posted_at' => now()->subHours(3),
            'duration_seconds' => 38,
            'views' => 2600,
            'likes' => 145,
            'comments' => 18,
            'shares' => 12,
            'product_clicks' => 44,
            'orders_count' => 6,
            'units_sold' => 9,
        ]);

        // LIVE selesai dengan metrik nyata -> kirim kabar LIVE Selesai + Data & Analisis LIVE.
        LiveSession::query()->create([
            'platform' => 'tiktok',
            'host_name' => 'Host Tasya',
            'title' => 'Cuci Gudang Facial Wash',
            'live_url' => 'https://www.tiktok.com/@junsoofficial/live/200',
            'started_at' => now()->subHours(2),
            'ended_at' => now()->subMinutes(10),
            'is_live' => false,
            'views_total' => 1800,
            'viewers_total' => 1800,
            'peak_viewers' => 160,
            'avg_watch_seconds' => 95,
            'likes_count' => 3100,
            'new_followers' => 42,
            'product_clicks' => 95,
            'ctr_pct' => 5.3,
            'orders_count' => 12,
            'units_sold' => 16,
        ]);

        $reports = app(NotReportService::class);
        $sent = $reports->dailyLiveFeed();
        $this->assertSame(3, $sent); // LIVE Selesai + Konten Baru Tayang + Analisis Konten
        $this->assertSame(0, $reports->dailyLiveFeed(), 'Tidak boleh mengirim notifikasi duplikat.');

        $msgs = DailyTaskMessage::query()
            ->where('daily_task_id', $daily->id)
            ->orderBy('id')
            ->pluck('message');

        $this->assertTrue($msgs->contains(fn (string $m): bool => str_contains($m, 'LIVE Selesai · TikTok') && str_contains($m, 'Data LIVE:') && str_contains($m, 'Analisis LIVE:')));
        $this->assertTrue($msgs->contains(fn (string $m): bool => str_contains($m, 'Konten Baru Tayang · TikTok') && str_contains($m, 'Data Konten:') && str_contains($m, 'Analisis Konten:')));
        $this->assertTrue($msgs->contains(fn (string $m): bool => str_contains($m, 'Analisis Konten · TikTok') && str_contains($m, 'Toner Serum Pria 3 Detik Segar')));
    }

    public function test_bot_report_endpoint_posts_only_bot_notification_cards_for_content_and_live(): void
    {
        $groups = app(NotGroupService::class);
        $groups->ensure();
        $daily = $groups->room(NotGroupService::DAILY);
        $tech = $groups->room(NotGroupService::IT);
        $this->assertNotNull($daily);
        $this->assertNotNull($tech);

        ContentPost::query()->create([
            'platform' => 'tiktok',
            'title' => 'Review Face Wash Oil Control',
            'pillar' => 'review',
            'url' => 'https://www.tiktok.com/@junsoofficial/video/300',
            'posted_at' => now()->subDay(),
            'views' => 3200,
            'likes' => 190,
            'comments' => 14,
            'shares' => 8,
            'orders_count' => 5,
            'units_sold' => 7,
        ]);

        $resContent = $this->actingAs($this->staff)
            ->postJson("/tasks/{$daily->id}/bot-report", ['topic' => 'content'])
            ->assertOk()
            ->assertJsonPath('message.is_bot', true)
            ->assertJsonPath('message.sender_name', 'Asisten Junso');

        $this->assertStringContainsString('Analisis Konten JUNSO', (string) $resContent->json('message.message'));
        $this->assertStringContainsString('Review Face Wash Oil Control', (string) $resContent->json('message.message'));

        $resLive = $this->actingAs($this->owner)
            ->postJson("/tasks/{$daily->id}/bot-report", ['topic' => 'live'])
            ->assertOk()
            ->assertJsonPath('message.is_bot', true);

        $this->assertStringContainsString('Analisis LIVE JUNSO', (string) $resLive->json('message.message'));

        // Hanya pesan bot (status_update) yang masuk, tidak ada bubble pesan pengguna.
        $this->assertSame(
            2,
            DailyTaskMessage::query()->where('daily_task_id', $daily->id)->where('message_type', 'status_update')->count()
        );
        $this->assertSame(
            0,
            DailyTaskMessage::query()->where('daily_task_id', $daily->id)->where('message_type', '!=', 'status_update')->count()
        );

        // Tidak boleh dipanggil pada grup biasa seperti Masalah Teknis.
        $this->actingAs($this->staff)
            ->postJson("/tasks/{$tech->id}/bot-report", ['topic' => 'content'])
            ->assertStatus(422);

        // Administrator diblokir di rute /tasks.
        $this->actingAs($this->admin)
            ->postJson("/tasks/{$daily->id}/bot-report", ['topic' => 'content'])
            ->assertForbidden();
    }

    public function test_meta_instagram_facebook_threads_content_notifies_asisten_junso_and_floating_ai_assistant(): void
    {
        $groups = app(NotGroupService::class);
        $groups->ensure();
        $daily = $groups->room(NotGroupService::DAILY);
        $this->assertNotNull($daily);

        Carbon::setTestNow(now()->addHours(4));

        // Konten Instagram Reels & Facebook Video + Threads.
        ContentPost::query()->create([
            'platform' => 'instagram',
            'external_id' => 'ig_reel_1',
            'title' => 'Reels Sun Shield Anti Lengket',
            'pillar' => 'edukasi',
            'url' => 'https://www.instagram.com/reel/JUNSO123/',
            'posted_at' => now()->subHours(3),
            'views' => 4100,
            'likes' => 230,
            'comments' => 19,
            'shares' => 25,
        ]);

        ContentPost::query()->create([
            'platform' => 'facebook',
            'external_id' => 'fbvid_999',
            'title' => 'Video Demo Facial Wash Pria',
            'pillar' => 'review',
            'url' => 'https://www.facebook.com/junso/videos/999/',
            'posted_at' => now()->subHours(3),
            'duration_seconds' => 45,
            'views' => 1900,
            'likes' => 88,
            'comments' => 12,
            'shares' => 14,
        ]);

        ContentPost::query()->create([
            'platform' => 'threads',
            'external_id' => 'th_1',
            'title' => 'Tips skincare simpel sebelum kerja',
            'url' => 'https://www.threads.net/@junso/post/1',
            'posted_at' => now()->subMinutes(10),
        ]);

        $sent = app(NotReportService::class)->dailyLiveFeed();
        $this->assertGreaterThanOrEqual(5, $sent); // 3 Konten Baru Tayang + 2 Analisis Konten (IG & FB)

        $msgs = DailyTaskMessage::query()
            ->where('daily_task_id', $daily->id)
            ->orderBy('id')
            ->pluck('message');

        $this->assertTrue($msgs->contains(fn (string $m): bool => str_contains($m, 'Konten Baru Tayang · Instagram') && str_contains($m, 'Analisis Konten:')));
        $this->assertTrue($msgs->contains(fn (string $m): bool => str_contains($m, 'Konten Baru Tayang · Facebook') && str_contains($m, 'Analisis Konten:')));
        $this->assertTrue($msgs->contains(fn (string $m): bool => str_contains($m, 'Konten Baru Tayang · Threads')));
        $this->assertTrue($msgs->contains(fn (string $m): bool => str_contains($m, 'Analisis Konten · Instagram')));
        $this->assertTrue($msgs->contains(fn (string $m): bool => str_contains($m, 'Analisis Konten · Facebook')));

        // AI Asisten di luar grup (/assistant/briefing) menerima live_content_feed & tabel konten multi-platform.
        $briefingRes = $this->actingAs($this->staff)
            ->getJson('/assistant/briefing')
            ->assertOk()
            ->json();

        $this->assertNotEmpty($briefingRes['live_content_feed']);
        $feedTitles = implode(' | ', array_column($briefingRes['live_content_feed'], 'title'));
        $this->assertStringContainsString('Instagram', $feedTitles);
        $this->assertStringContainsString('Facebook', $feedTitles);

        // Admin tidak menerima feed konten bisnis di /assistant/briefing.
        $adminBriefing = $this->actingAs($this->admin)
            ->getJson('/assistant/briefing')
            ->assertOk()
            ->json();
        $this->assertSame([], $adminBriefing['live_content_feed']);

        // Tanya AI Asisten luar grup tentang performa konten semua platform -> mencakup IG & FB.
        $askRes = $this->actingAs($this->owner)
            ->postJson('/assistant/ask', ['message' => 'Analisis performa konten bulan ini'])
            ->assertOk()
            ->json();

        $askJson = json_encode($askRes) ?: '';
        $this->assertStringContainsString('Instagram (Meta)', $askJson);
        $this->assertStringContainsString('Facebook (Meta)', $askJson);
    }

    public function test_asisten_junso_uses_official_live_funnel_and_human_content_classification_without_rupiah(): void
    {
        $groups = app(NotGroupService::class);
        $groups->ensure();
        $daily = $groups->room(NotGroupService::DAILY);
        $this->assertNotNull($daily);

        Carbon::setTestNow(now()->addHours(4));

        // 1. LIVE selesai dengan data resmi lengkap (TikTok Shop LIVE: impressions, enter rate, ATC, traffic sources, pinned products + GMV rahasia).
        LiveSession::query()->create([
            'platform' => 'tiktok',
            'host_name' => 'Host Aulia',
            'title' => 'LIVE Skincare Pria Malam',
            'live_url' => 'https://www.tiktok.com/@junsoofficial/live/778899',
            'started_at' => now()->subHours(2),
            'ended_at' => now()->subMinutes(15),
            'is_live' => false,
            'live_impressions' => 45000,
            'enter_room_rate_pct' => 5.2,
            'views_total' => 2340,
            'viewers_total' => 2340,
            'peak_viewers' => 185,
            'avg_watch_seconds' => 68,
            'engaged_viewers' => 410,
            'over_1m_view_rate_pct' => 22.5,
            'likes_count' => 3800,
            'comments_count' => 112,
            'new_followers' => 54,
            'product_clicks' => 165,
            'ctr_pct' => 7.1,
            'add_to_cart_count' => 48,
            'ctor_sku_pct' => 9.7,
            'orders_count' => 16,
            'units_sold' => 21,
            'gmv' => 4850000,
            'traffic_sources_json' => [
                ['channel' => 'For You feed', 'views_pct' => 64.5, 'impressions_pct' => 55.0],
                ['channel' => 'LIVE preview', 'views_pct' => 6.2, 'impressions_pct' => 32.0],
            ],
            'pinned_products_json' => [
                ['name' => 'Junso Acne Toner Serum', 'clicks' => 82, 'orders' => 11, 'units' => 14, 'ctr_pct' => 8.4, 'gmv' => 2950000],
                ['name' => 'Junso Sun Shield Spray', 'clicks' => 18, 'orders' => 0, 'units' => 0, 'ctr_pct' => 3.1, 'gmv' => 0],
            ],
        ]);

        // 2. Konten ramai tetapi belum beli (TikTok, views tinggi, 0 order).
        ContentPost::query()->create([
            'platform' => 'tiktok',
            'title' => 'Tips pilih face wash pria anti ketarik',
            'pillar' => 'edukasi',
            'url' => 'https://www.tiktok.com/@junsoofficial/video/991122',
            'posted_at' => now()->subHours(3),
            'duration_seconds' => 34,
            'views' => 4200,
            'likes' => 210,
            'comments' => 14,
            'shares' => 9,
            'product_clicks' => 31,
            'orders_count' => 0,
            'units_sold' => 0,
            'gmv' => 0,
        ]);

        $sent = app(NotReportService::class)->dailyLiveFeed();
        $this->assertGreaterThanOrEqual(3, $sent);

        $msgs = DailyTaskMessage::query()
            ->where('daily_task_id', $daily->id)
            ->orderBy('id')
            ->pluck('message');

        $liveMsg = $msgs->first(fn (string $m): bool => str_contains($m, 'LIVE Selesai · TikTok'));
        $this->assertNotNull($liveMsg);
        $this->assertStringContainsString('Impresi 45.000', $liveMsg);
        $this->assertStringContainsString('Enter 5,2%', $liveMsg);
        $this->assertStringContainsString('ATC 48', $liveMsg);
        $this->assertStringContainsString('Sumber Trafik: For You feed', $liveMsg);
        $this->assertStringContainsString('Produk Pin: Terlaris: Junso Acne Toner Serum', $liveMsg);
        $this->assertStringContainsString('Diklik tapi belum beli: Junso Sun Shield Spray', $liveMsg);
        $this->assertStringContainsString('Analisis LIVE:', $liveMsg);
        $this->assertStringContainsString('Saran Aksi:', $liveMsg);
        // Pastikan nol rupiah di pesan bersama!
        $this->assertStringNotContainsString('4.850.000', $liveMsg);
        $this->assertStringNotContainsString('4850000', $liveMsg);
        $this->assertStringNotContainsString('2.950.000', $liveMsg);
        $this->assertStringNotContainsString('Rp', $liveMsg);

        $contentMsg = $msgs->first(fn (string $m): bool => str_contains($m, 'Analisis Konten · TikTok'));
        $this->assertNotNull($contentMsg);
        $this->assertStringContainsString('Status: Ramai Tapi Sepi Beli', $contentMsg);
        $this->assertStringContainsString('31 klik produk', $contentMsg);
        $this->assertStringContainsString('Analisis Konten:', $contentMsg);
        $this->assertStringContainsString('Saran Aksi:', $contentMsg);

        // 3. Cek bot-report untuk konten dan LIVE: kaya funnel + 0 Rupiah.
        $resContent = $this->actingAs($this->staff)
            ->postJson("/tasks/{$daily->id}/bot-report", ['topic' => 'content'])
            ->assertOk();
        $contentBody = (string) $resContent->json('message.message');
        $this->assertStringContainsString('Rincian per platform (30 hari):', $contentBody);
        $this->assertStringContainsString('Perhatian Funnel:', $contentBody);
        $this->assertStringContainsString('Saran Aksi:', $contentBody);
        $this->assertStringNotContainsString('Rp', $contentBody);

        $resLive = $this->actingAs($this->staff)
            ->postJson("/tasks/{$daily->id}/bot-report", ['topic' => 'live'])
            ->assertOk();
        $liveBody = (string) $resLive->json('message.message');
        $this->assertStringContainsString('Data LIVE:', $liveBody);
        $this->assertStringContainsString('Enter Rate 5,2%', $liveBody);
        $this->assertStringContainsString('ATC 7 hari 48', $liveBody);
        $this->assertStringContainsString('Saran Aksi:', $liveBody);
        $this->assertStringNotContainsString('4.850.000', $liveBody);
        $this->assertStringNotContainsString('Rp', $liveBody);
    }
}
