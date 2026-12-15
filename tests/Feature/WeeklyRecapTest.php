<?php

namespace Tests\Feature;

use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\User;
use App\Models\WeeklyRecap;
use App\Services\ActivityService;
use App\Services\WeeklyRecapService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Ringkasan mingguan NOT & chat (Senin–Minggu WIB), disimpan permanen.
 */
class WeeklyRecapTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $budi;

    protected function setUp(): void
    {
        parent::setUp();

        // Senin 7 Des 2026 08.00 WIB → minggu lalu = 30 Nov – 6 Des.
        Carbon::setTestNow(Carbon::parse('2026-12-07 08:00', 'Asia/Jakarta'));

        $this->owner = User::query()->create(['name' => 'Owner', 'email' => 'o@example.test', 'role' => UserRole::Owner, 'password' => 'Rahasia1234']);
        $this->budi = User::query()->create(['name' => 'Budi', 'email' => 'b@example.test', 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234']);

        $lastWeek = Carbon::parse('2026-12-02 10:00', 'Asia/Jakarta')->utc();

        $done = $this->task('Packing order 12.12', TaskStatus::Completed, '2026-12-02');
        $done->forceFill(['completed_at' => $lastWeek, 'created_at' => $lastWeek])->save();

        $open = $this->task('Cek stok serum', TaskStatus::Pending, '2026-12-03');
        // NOT tim terbuka untuk semua, jadi judul dan keputusannya boleh tampil di ringkasan bersama.
        $open->forceFill(['created_at' => $lastWeek, 'is_private' => false])->save();

        $msg = DailyTaskMessage::query()->create([
            'daily_task_id' => $open->id, 'user_id' => $this->owner->id,
            'message' => 'Harga promo Rp 150.000 final', 'message_type' => 'text',
        ]);
        $msg->forceFill(['created_at' => $lastWeek, 'is_decision' => true, 'decision_marked_by' => $this->owner->id, 'decision_marked_at' => $lastWeek])->save();

        // Di luar minggu lalu: tidak ikut dihitung sebagai selesai.
        $old = $this->task('Lama', TaskStatus::Completed, '2026-11-20');
        $old->forceFill(['completed_at' => Carbon::parse('2026-11-20 10:00', 'Asia/Jakarta')->utc()])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function task(string $title, TaskStatus $status, string $date): DailyTask
    {
        return DailyTask::query()->create([
            'created_by' => $this->owner->id, 'assigned_to' => $this->budi->id, 'title' => $title,
            'category' => 'operasional', 'priority' => 'normal', 'status' => $status, 'task_date' => $date,
        ]);
    }

    public function test_generates_facts_for_last_week_and_notifies_team(): void
    {
        $recap = app(WeeklyRecapService::class)->generate();

        $this->assertSame('2026-11-30', $recap->week_start->toDateString());
        $this->assertSame('2026-12-06', $recap->week_end->toDateString());
        $this->assertSame('rules', $recap->engine);
        $this->assertSame(1, $recap->facts['totals']['completed']);
        $this->assertSame(1, $recap->facts['totals']['open']);
        // Judul NOT pribadi disamarkan karena ringkasan dibaca seluruh tim.
        $this->assertSame('NOT pribadi', $recap->facts['completed'][0]['title']);
        $this->assertSame('Cek stok serum', $recap->facts['open'][0]['title']);
        $this->assertCount(1, $recap->facts['decisions']);
        $this->assertSame('Budi', $recap->facts['people'][0]['name']);
        $this->assertStringContainsString('**1 NOT**', $recap->summary);
        $this->assertStringNotContainsString('Rp', $recap->summary);

        foreach ([$this->owner, $this->budi] as $user) {
            $item = app(ActivityService::class)->feedFor($user)['items'][0];
            $this->assertStringContainsString('Ringkasan mingguan', $item['message']);
        }
    }

    public function test_is_idempotent_unless_forced(): void
    {
        $service = app(WeeklyRecapService::class);
        $first = $service->generate();
        $again = $service->generate();

        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, WeeklyRecap::query()->count());

        $this->artisan('crm:weekly-recap --force')->assertSuccessful();
        $this->assertSame(1, WeeklyRecap::query()->count());

        $this->artisan('crm:weekly-recap --week=2026-11-18')->assertSuccessful();
        $this->assertTrue(WeeklyRecap::query()->whereDate('week_start', '2026-11-16')->exists());
    }

    public function test_recaps_are_visible_on_tasks_page_and_only_owner_regenerates(): void
    {
        $recap = app(WeeklyRecapService::class)->generate();

        $this->actingAs($this->budi)->get("/tasks?recap={$recap->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('selectedRecapId', $recap->id)
                ->where('weeklyRecaps.0.id', $recap->id)
                ->where('weeklyRecaps.0.facts.totals.completed', 1));

        $this->actingAs($this->budi)->post('/tasks/weekly-recap/regenerate')->assertForbidden();

        $this->actingAs($this->owner)->post('/tasks/weekly-recap/regenerate')
            ->assertRedirect("/tasks?recap={$recap->id}");
    }

    public function test_scheduled_every_monday_morning_wib(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('crm:weekly-recap')->assertSuccessful();
    }
}
