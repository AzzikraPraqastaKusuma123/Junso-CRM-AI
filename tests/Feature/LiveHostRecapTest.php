<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\LiveCrew;
use App\Models\LiveHostSlot;
use App\Models\LiveSession;
use App\Models\User;
use App\Services\LiveHostRecapService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LiveHostRecapTest extends TestCase
{
    use RefreshDatabase;

    private function liveSession(string $id, CarbonImmutable $startWib, int $orders, int $views, string $type = 'official'): void
    {
        LiveSession::query()->create([
            'platform' => 'tiktok',
            'source' => 'api',
            'account_type' => $type,
            'external_id' => $id,
            'host_name' => 'junsoofficial',
            'title' => 'LIVE '.$id,
            'started_at' => $startWib->utc(),
            'ended_at' => $startWib->addHours(2)->utc(),
            'is_live' => false,
            'views_total' => $views,
            'orders_count' => $orders,
            'units_sold' => $orders,
            'gmv' => $orders * 100000,
        ]);
    }

    public function test_sessions_follow_host_schedule_and_rest_fall_back_to_account(): void
    {
        $day = CarbonImmutable::now('Asia/Jakarta')->subDays(2)->startOfDay();
        $rina = LiveCrew::query()->create(['name' => 'Rina', 'role' => LiveCrew::ROLE_HOST, 'is_active' => true]);
        $operator = LiveCrew::query()->create(['name' => 'Budi', 'role' => LiveCrew::ROLE_OPERATOR, 'is_active' => true]);
        LiveHostSlot::query()->create(['slot_date' => $day->toDateString(), 'start_hour' => 19, 'end_hour' => 22, 'lane' => 'tiktok', 'live_crew_id' => $rina->id]);
        LiveHostSlot::query()->create(['slot_date' => $day->toDateString(), 'start_hour' => 10, 'end_hour' => 12, 'lane' => 'operator', 'live_crew_id' => $operator->id]);

        $this->liveSession('1', $day->setTime(19, 30), 6, 300);
        $this->liveSession('2', $day->setTime(20, 0), 2, 100);
        $this->liveSession('3', $day->setTime(10, 15), 4, 200);
        $this->liveSession('4', $day->setTime(19, 0), 50, 900, 'affiliate');

        $r = app(LiveHostRecapService::class)->recap(null, null, true);

        $this->assertTrue($r['has_schedule']);
        $this->assertSame(2, $r['matched']);
        $this->assertSame(1, $r['unmatched']);

        $byName = collect($r['rows'])->keyBy('name');
        $this->assertSame('jadwal', $byName['Rina']['source']);
        $this->assertSame(2, $byName['Rina']['sessions']);
        $this->assertSame(8, $byName['Rina']['orders']);
        $this->assertSame(800000, $byName['Rina']['gmv']);
        $this->assertSame('19.00', $byName['Rina']['best_hour']);
        $this->assertSame(2.0, $byName['Rina']['orders_per_hour']);

        $this->assertSame('akun', $byName['junsoofficial']['source']);
        $this->assertSame(1, $byName['junsoofficial']['sessions']);
        $this->assertArrayNotHasKey('Budi', $byName->all());
    }

    public function test_money_is_hidden_without_financial_access(): void
    {
        $this->liveSession('1', CarbonImmutable::now('Asia/Jakarta')->subDay()->setTime(19, 0), 3, 100);

        $r = app(LiveHostRecapService::class)->recap(null, null, false);

        $this->assertNull($r['rows'][0]['gmv']);
        $this->assertFalse($r['has_schedule']);
    }

    public function test_live_page_sends_host_recap_tab(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Owner->value, 'is_active' => true]);
        $this->liveSession('1', CarbonImmutable::now('Asia/Jakarta')->subDay()->setTime(19, 0), 3, 100);

        $this->actingAs($owner)->get('/live?tab=host')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('live/index')
                ->where('tab', 'host')
                ->where('hostRecap.rows.0.sessions', 1));
    }
}
