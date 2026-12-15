<?php

namespace Tests\Feature;

use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\User;
use App\Services\ActivityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Tandai pesan chat NOT sebagai "Keputusan penting".
 */
class TaskDecisionTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $budi;

    private User $sari;

    private DailyTask $task;

    private DailyTaskMessage $msg;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::query()->create(['name' => 'Owner', 'email' => 'o@example.test', 'role' => UserRole::Owner, 'password' => 'Rahasia1234']);
        $this->budi = User::query()->create(['name' => 'Budi', 'email' => 'b@example.test', 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234']);
        $this->sari = User::query()->create(['name' => 'Sari', 'email' => 's@example.test', 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234']);

        $this->task = DailyTask::query()->create([
            'created_by' => $this->owner->id, 'assigned_to' => $this->budi->id, 'title' => 'Promo 12.12',
            'category' => 'konten_live', 'priority' => 'normal', 'status' => TaskStatus::Pending, 'task_date' => now()->toDateString(),
        ]);
        $this->msg = DailyTaskMessage::query()->create([
            'daily_task_id' => $this->task->id, 'user_id' => $this->owner->id,
            'message' => 'Diskon 12.12 final 15%, mulai jam 19.00', 'message_type' => 'text',
        ]);
    }

    public function test_participant_can_mark_and_unmark_decision(): void
    {
        $this->actingAs($this->budi)->patch("/tasks/{$this->task->id}/messages/{$this->msg->id}/decision")
            ->assertSessionHas('success');

        $fresh = $this->msg->fresh();
        $this->assertTrue($fresh->is_decision);
        $this->assertSame($this->budi->id, $fresh->decision_marked_by);

        $this->actingAs($this->owner)->get("/tasks?task={$this->task->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('tasks.0.decisions_count', 1)
                ->where('tasks.0.messages.0.is_decision', true)
                ->where('tasks.0.messages.0.decision_marked_by', 'Budi'));

        // Semua orang lain mendapat notifikasi keputusan.
        $this->assertStringContainsString('keputusan penting', app(ActivityService::class)->feedFor($this->owner)['items'][0]['message']);

        $this->actingAs($this->budi)->patch("/tasks/{$this->task->id}/messages/{$this->msg->id}/decision");
        $this->assertFalse($this->msg->fresh()->is_decision);
        $this->assertNull($this->msg->fresh()->decision_marked_by);
    }

    public function test_view_only_karyawan_and_admin_cannot_mark(): void
    {
        // Sari bukan peserta NOT pribadi ini, jadi NOT dianggap tidak ada.
        $this->actingAs($this->sari)->patch("/tasks/{$this->task->id}/messages/{$this->msg->id}/decision")->assertNotFound();

        $admin = User::query()->create(['name' => 'Admin', 'email' => 'a@example.test', 'role' => UserRole::Administrator, 'password' => 'Rahasia1234']);
        $this->actingAs($admin)->patch("/tasks/{$this->task->id}/messages/{$this->msg->id}/decision")->assertForbidden();

        $this->assertFalse($this->msg->fresh()->is_decision);
    }

    public function test_message_must_belong_to_the_task(): void
    {
        $other = DailyTask::query()->create([
            'created_by' => $this->owner->id, 'assigned_to' => null, 'title' => 'Lain',
            'category' => 'lainnya', 'priority' => 'normal', 'status' => TaskStatus::Pending, 'task_date' => now()->toDateString(),
        ]);

        $this->actingAs($this->owner)->patch("/tasks/{$other->id}/messages/{$this->msg->id}/decision")->assertNotFound();
    }
}
