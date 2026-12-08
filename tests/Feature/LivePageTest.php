<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ContentPost;
use App\Models\LiveSession;
use App\Models\User;
use App\Services\LiveMonitorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Halaman LIVE & Konten: riwayat, story per LIVE, konten, dan analisis AI untuk semua peran.
 */
class LivePageTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $budi;

    private User $admin;

    private LiveSession $done;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-06 19:00', 'Asia/Jakarta'));
        $this->owner = User::query()->create(['name' => 'Owner', 'email' => 'o@example.test', 'role' => UserRole::Owner, 'password' => 'Rahasia1234']);
        $this->budi = User::query()->create(['name' => 'Budi', 'email' => 'b@example.test', 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234']);
        $this->admin = User::query()->create(['name' => 'Admin', 'email' => 'a@example.test', 'role' => UserRole::Administrator, 'password' => 'Rahasia1234']);

        // LIVE dari TikTok yang sudah selesai, lengkap dengan story per menit.
        $this->done = LiveSession::query()->create([
            'platform' => 'tiktok', 'external_id' => 'room-siang', 'host_name' => 'Sari', 'title' => 'LIVE siang',
            'live_url' => 'https://www.tiktok.com/@junso/live',
            'started_at' => Carbon::parse('2026-12-06 13:00', 'Asia/Jakarta')->utc(),
            'ended_at' => Carbon::parse('2026-12-06 13:50', 'Asia/Jakarta')->utc(),
            'views_total' => 2100, 'peak_viewers' => 0, 'orders_count' => 9, 'gmv' => 1_800_000, 'source' => 'api',
        ]);
        app(LiveMonitorService::class)->storeStory($this->done, [
            ['captured_at' => Carbon::parse('2026-12-06 13:20', 'Asia/Jakarta'), 'current_viewers' => 150, 'views_total' => 900, 'likes_count' => 0, 'orders_count' => 4, 'units_sold' => 0, 'gmv' => 700_000],
            ['captured_at' => Carbon::parse('2026-12-06 13:50', 'Asia/Jakarta'), 'current_viewers' => 210, 'views_total' => 2100, 'likes_count' => 0, 'orders_count' => 9, 'units_sold' => 0, 'gmv' => 1_800_000],
        ]);
        $this->done->refresh();
        for ($i = 1; $i <= 16; $i++) {
            LiveSession::query()->create([
                'host_name' => $i % 2 ? 'Rina' : 'Sari', 'title' => "Lama {$i}",
                'started_at' => Carbon::parse('2026-11-01 19:00', 'Asia/Jakarta')->addDays($i)->utc(),
                'ended_at' => Carbon::parse('2026-11-01 20:00', 'Asia/Jakarta')->addDays($i)->utc(),
                'views_total' => 1000 + $i * 50, 'peak_viewers' => 80, 'orders_count' => 5, 'gmv' => 500_000, 'source' => 'manual',
            ]);
        }
        ContentPost::query()->create(['title' => 'Cara pakai serum', 'pillar' => 'edukasi', 'posted_at' => now()->subDays(2), 'views' => 5400, 'gmv' => 750_000, 'source' => 'manual', 'url' => 'https://www.tiktok.com/@junso/video/1']);

        Carbon::setTestNow(Carbon::parse('2026-12-06 19:00', 'Asia/Jakarta'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_every_role_can_open_live_page_and_money_is_owner_only(): void
    {
        foreach ([$this->owner, $this->budi, $this->admin] as $user) {
            $this->actingAs($user)->get('/live?tab=history')
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('live/index')
                    ->where('tab', 'history')
                    ->where('history.total', 17)
                    ->has('history.data', 15)
                    ->where('history.data.0.host_name', 'Sari')
                    ->where('history.data.0.views', 2100)
                    ->where('history.data.0.gmv', $user->is($this->owner) ? 1_800_000 : null)
                    ->where('contents.data.0.gmv', $user->is($this->owner) ? 750_000 : null)
                    ->where('contentSummary.posts', 1)
                    ->where('contentSummary.views', 5400)
                    ->where('historySummary.sessions', 17));
        }
    }

    public function test_history_filters_and_pagination_keep_tab(): void
    {
        $this->actingAs($this->budi)->get('/live?tab=history&q=Rina')
            ->assertInertia(fn (Assert $page) => $page
                ->where('history.total', 8)
                ->where('filters.q', 'Rina'));

        $this->actingAs($this->budi)->get('/live?tab=now')
            ->assertInertia(function (Assert $page): void {
                $next = collect($page->toArray()['props']['history']['links'])->firstWhere('label', '2');
                $this->assertStringContainsString('tab=history', (string) $next['url']);
            });

        $this->actingAs($this->budi)->get('/live?tab=history&from=2026-12-01&to=2026-12-06')
            ->assertInertia(fn (Assert $page) => $page->where('history.total', 1));
    }

    public function test_session_story_shows_minute_by_minute_numbers(): void
    {
        $this->actingAs($this->admin)->getJson("/live/sessions/{$this->done->id}")
            ->assertOk()
            ->assertJsonPath('host_name', 'Sari')
            ->assertJsonPath('live_url', 'https://www.tiktok.com/@junso/live')
            ->assertJsonPath('minutes', 50)
            ->assertJsonPath('peak', 210)
            ->assertJsonPath('gmv', null)
            ->assertJsonCount(2, 'story')
            ->assertJsonPath('story.0.viewers', 150)
            ->assertJsonPath('story.1.views', 2100)
            ->assertJsonPath('story.1.gmv', null);

        $this->actingAs($this->owner)->getJson("/live/sessions/{$this->done->id}")->assertJsonPath('gmv', 1_800_000);
    }

    public function test_ai_insight_works_for_all_roles_without_leaking_money(): void
    {
        $res = $this->actingAs($this->budi)->getJson('/live/insight')->assertOk();
        $this->assertSame('rules', $res->json('engine'));
        $this->assertStringContainsString('**12 LIVE**', $res->json('summary'));
        $this->assertArrayNotHasKey('gmv', $res->json('facts.live'));
        $this->assertNotEmpty($res->json('highlights'));

        $this->assertArrayHasKey('gmv', $this->actingAs($this->owner)->getJson('/live/insight')->json('facts.live'));
        $this->actingAs($this->admin)->getJson('/live/insight?refresh=1')->assertOk();
    }

    public function test_guest_cannot_access(): void
    {
        $this->get('/live')->assertRedirect();
        $this->getJson('/live/sessions/'.$this->done->id)->assertUnauthorized();
    }
}
