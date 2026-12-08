<?php

namespace Tests\Feature;

use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\MasterSku;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * NOT tersimpan rapi: arsip otomatis, filter label, dan pencarian gabungan.
 */
class NoteOrganizationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::query()->create(['name' => 'Admin', 'email' => 'admin@example.test', 'role' => UserRole::Administrator, 'password' => 'Rahasia1234']);
        $this->owner = User::query()->create(['name' => 'Owner', 'email' => 'owner@example.test', 'role' => UserRole::Owner, 'password' => 'Rahasia1234']);
        $this->staff = User::query()->create(['name' => 'Budi', 'email' => 'budi@example.test', 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234']);
    }

    private function task(string $title, string $category = 'operasional', TaskStatus $status = TaskStatus::Pending, ?string $completedAt = null): DailyTask
    {
        return DailyTask::query()->create([
            'created_by' => $this->owner->id,
            'assigned_to' => $this->staff->id,
            'title' => $title,
            'category' => $category,
            'priority' => 'normal',
            'status' => $status,
            'task_date' => now()->toDateString(),
            'completed_at' => $completedAt,
        ]);
    }

    public function test_old_completed_notes_move_to_archive(): void
    {
        $this->task('Aktif');
        $this->task('Baru selesai', status: TaskStatus::Completed, completedAt: now()->subDays(2)->toDateTimeString());
        $this->task('Selesai lama', status: TaskStatus::Completed, completedAt: now()->subDays(10)->toDateTimeString());

        $this->actingAs($this->staff)->get('/tasks')
            ->assertInertia(fn (Assert $page) => $page
                ->has('tasks', 2)
                ->where('archivedCount', 1)
                ->where('filters.view', 'active'));

        $this->actingAs($this->staff)->get('/tasks?view=archive')
            ->assertInertia(fn (Assert $page) => $page
                ->has('tasks', 1)
                ->where('tasks.0.title', 'Selesai lama'));
    }

    public function test_notes_can_be_filtered_by_label(): void
    {
        $this->task('Cek rak A', 'cek_stok');
        $this->task('Bales chat pelanggan', 'crm_followup');

        $this->actingAs($this->owner)->get('/tasks?category=cek_stok')
            ->assertInertia(fn (Assert $page) => $page
                ->has('tasks', 1)
                ->where('tasks.0.category_label', 'Cek Stok Gudang'));

        // Label tidak dikenal diabaikan.
        $this->actingAs($this->owner)->get('/tasks?category=<script>')
            ->assertInertia(fn (Assert $page) => $page->has('tasks', 2)->where('filters.category', 'all'));
    }

    public function test_global_search_finds_notes_chats_and_products(): void
    {
        $task = $this->task('Cek stok Sun Shield');
        DailyTaskMessage::query()->create(['daily_task_id' => $task->id, 'user_id' => $this->staff->id, 'message' => 'Sun Shield tinggal 3 karton', 'message_type' => 'text']);
        MasterSku::query()->create(['sku' => 'JUNSOSS', 'name' => 'Sun Shield', 'product_name' => 'Sun Shield', 'price' => 100000, 'stock_on_hand' => 5, 'safety_buffer' => 0, 'is_active' => true]);

        $groups = collect($this->actingAs($this->staff)->getJson('/search?q=sun%20shield')->assertOk()->json('groups'))->keyBy('key');

        $this->assertSame("/tasks?task={$task->id}", $groups['tasks']['items'][0]['href']);
        $this->assertStringContainsString('tinggal 3 karton', $groups['messages']['items'][0]['title']);
        $this->assertSame('/inventory?search=JUNSOSS', $groups['products']['items'][0]['href']);
    }

    public function test_search_respects_roles_and_ignores_short_queries(): void
    {
        $this->task('Cek stok Sun Shield');

        // Admin tidak membuka NOT, jadi NOT tidak muncul di hasilnya.
        $keys = collect($this->actingAs($this->admin)->getJson('/search?q=sun')->json('groups'))->pluck('key');
        $this->assertNotContains('tasks', $keys);

        $this->actingAs($this->staff)->getJson('/search?q=s')->assertOk()->assertJsonPath('groups', []);
    }

    public function test_guest_cannot_search(): void
    {
        $this->getJson('/search?q=sun')->assertUnauthorized();
    }
}
