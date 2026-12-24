<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\DailyTask;
use App\Models\DailyTaskRead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotDirectPersonalChatTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $zikra;

    private User $elisya;

    private User $inactiveStaff;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create([
            'name' => 'Owner Junso',
            'role' => UserRole::Owner->value,
            'is_active' => true,
        ]);

        $this->zikra = User::factory()->create([
            'name' => 'Zikra',
            'role' => UserRole::Karyawan->value,
            'is_active' => true,
        ]);

        $this->elisya = User::factory()->create([
            'name' => 'Elisya Caety',
            'role' => UserRole::Karyawan->value,
            'is_active' => true,
        ]);

        $this->inactiveStaff = User::factory()->create([
            'name' => 'Mantan Staf',
            'role' => UserRole::Karyawan->value,
            'is_active' => false,
        ]);

        $this->admin = User::factory()->create([
            'name' => 'Admin IT',
            'role' => UserRole::Administrator->value,
            'is_active' => true,
        ]);
    }

    public function test_tasks_index_lists_all_active_team_peers_excluding_self_without_creating_empty_rooms(): void
    {
        $this->actingAs($this->zikra)
            ->get('/tasks')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('tasks/index')
                ->has('employees', 2)
                ->where('employees.0.name', 'Owner Junso')
                ->where('employees.1.name', 'Elisya Caety'));

        $this->actingAs($this->owner)
            ->get('/tasks')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('tasks/index')
                ->has('employees', 2)
                ->where('employees.0.name', 'Elisya Caety')
                ->where('employees.1.name', 'Zikra'));

        $this->assertSame(
            0,
            DailyTask::query()->where('room_kind', DailyTask::KIND_DIRECT)->count()
        );
    }

    public function test_open_direct_creates_single_idempotent_personal_room_and_returns_peer_metadata(): void
    {
        $first = $this->actingAs($this->zikra)
            ->postJson('/tasks/direct', ['peer_id' => $this->elisya->id])
            ->assertOk()
            ->assertJsonPath('task.room_kind', DailyTask::KIND_DIRECT)
            ->assertJsonPath('task.peer_id', $this->elisya->id)
            ->assertJsonPath('task.peer_name', 'Elisya Caety');

        $roomId = (int) $first->json('task.id');
        $this->assertGreaterThan(0, $roomId);

        // Membuka ulang dari sisi lawan bicara memakai 1 ruang personal yang sama (tidak duplikat).
        $second = $this->actingAs($this->elisya)
            ->postJson('/tasks/direct', ['peer_id' => $this->zikra->id])
            ->assertOk()
            ->assertJsonPath('task.id', $roomId)
            ->assertJsonPath('task.peer_id', $this->zikra->id)
            ->assertJsonPath('task.peer_name', 'Zikra');

        $this->assertSame($roomId, (int) $second->json('task.id'));
        $this->assertSame(
            1,
            DailyTask::query()->where('room_kind', DailyTask::KIND_DIRECT)->count()
        );
    }

    public function test_open_direct_unhides_previously_hidden_personal_room(): void
    {
        $room = DailyTask::findOrCreateDirectRoom($this->zikra, $this->elisya);
        DailyTaskRead::query()->updateOrCreate(
            ['daily_task_id' => $room->id, 'user_id' => $this->zikra->id],
            ['hidden_at' => now()],
        );

        $this->actingAs($this->zikra)
            ->postJson('/tasks/direct', ['peer_id' => $this->elisya->id])
            ->assertOk()
            ->assertJsonPath('task.id', $room->id)
            ->assertJsonPath('task.is_hidden', false);

        $this->assertNull(
            DailyTaskRead::query()
                ->where('daily_task_id', $room->id)
                ->where('user_id', $this->zikra->id)
                ->value('hidden_at')
        );
    }

    public function test_open_direct_rejects_self_inactive_and_administrator(): void
    {
        $this->actingAs($this->zikra)
            ->postJson('/tasks/direct', ['peer_id' => $this->zikra->id])
            ->assertUnprocessable();

        $this->actingAs($this->zikra)
            ->postJson('/tasks/direct', ['peer_id' => $this->inactiveStaff->id])
            ->assertUnprocessable();

        $this->actingAs($this->zikra)
            ->postJson('/tasks/direct', ['peer_id' => $this->admin->id])
            ->assertUnprocessable();

        $this->actingAs($this->admin)
            ->postJson('/tasks/direct', ['peer_id' => $this->zikra->id])
            ->assertForbidden();
    }
}
