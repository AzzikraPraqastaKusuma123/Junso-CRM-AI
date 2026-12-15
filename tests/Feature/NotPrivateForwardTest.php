<?php

namespace Tests\Feature;

use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * NOT pribadi untuk beberapa orang, banyak file sekali kirim,
 * teruskan pesan, sembunyikan NOT, dan hapus oleh pembuat.
 */
class NotPrivateForwardTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $budi;

    private User $sari;

    private User $dika;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->owner = User::query()->create(['name' => 'Owner', 'email' => 'o@example.test', 'role' => UserRole::Owner, 'password' => 'Rahasia1234']);
        $this->budi = User::query()->create(['name' => 'Budi', 'email' => 'b@example.test', 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234']);
        $this->sari = User::query()->create(['name' => 'Sari', 'email' => 's@example.test', 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234']);
        $this->dika = User::query()->create(['name' => 'Dika', 'email' => 'd@example.test', 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234']);
    }

    private function teamTask(string $title = 'Info tim'): DailyTask
    {
        return DailyTask::query()->create([
            'created_by' => $this->owner->id, 'title' => $title, 'category' => 'operasional',
            'priority' => 'normal', 'status' => TaskStatus::Pending, 'task_date' => now()->toDateString(),
        ]);
    }

    public function test_private_note_with_several_recipients_is_hidden_from_everyone_else_including_owner(): void
    {
        $this->actingAs($this->budi)->post('/tasks', [
            'description' => 'Rencana kejutan ulang tahun Owner',
            'recipient_ids' => [$this->sari->id, $this->dika->id],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $task = DailyTask::query()->firstOrFail();
        $this->assertTrue($task->is_private);
        $this->assertNull($task->assigned_to);
        $this->assertEqualsCanonicalizing([$this->sari->id, $this->dika->id], $task->recipients()->pluck('users.id')->all());

        foreach ([$this->budi, $this->sari, $this->dika] as $member) {
            $this->actingAs($member)->get('/tasks')->assertInertia(fn (Assert $page) => $page
                ->has('tasks', 1)
                ->where('tasks.0.is_private', true)
                ->where('tasks.0.assignee_name', fn ($n) => str_contains($n, 'Sari') && str_contains($n, 'Dika')));
        }
        $this->actingAs($this->sari)->post("/tasks/{$task->id}/messages", ['message' => 'Siap ikut'])->assertRedirect();

        // Owner bukan peserta: tidak melihat di daftar, pencarian, maupun lewat tautan langsung.
        $this->actingAs($this->owner)->get("/tasks?task={$task->id}")->assertInertia(fn (Assert $page) => $page
            ->has('tasks', 0)
            ->where('selectedTaskId', null));
        $this->actingAs($this->owner)->post("/tasks/{$task->id}/messages", ['message' => 'intip'])->assertNotFound();
        $this->actingAs($this->owner)->getJson('/search?q=kejutan')->assertOk()
            ->assertJsonPath('groups', []);
    }

    public function test_note_for_team_stays_open_and_multiple_files_become_separate_messages(): void
    {
        $this->actingAs($this->budi)->post('/tasks', [
            'description' => 'Foto rak dan laporan',
            'attachments' => [
                UploadedFile::fake()->image('rak.jpg'),
                UploadedFile::fake()->create('laporan.zip', 300, 'application/zip'),
                UploadedFile::fake()->create('desain.psd', 400, 'image/vnd.adobe.photoshop'),
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $task = DailyTask::query()->firstOrFail();
        $this->assertFalse($task->is_private);
        $this->assertSame(3, $task->messages()->whereNotNull('attachment_path')->count());
        $this->assertSame('Foto rak dan laporan', $task->messages()->orderBy('id')->first()->message);

        $this->actingAs($this->dika)->get('/tasks')->assertInertia(fn (Assert $page) => $page->has('tasks', 1));
    }

    public function test_forward_message_to_other_note_and_to_people_copies_text_and_file(): void
    {
        $source = $this->teamTask('Promo 12.12');
        $this->actingAs($this->budi)->post("/tasks/{$source->id}/messages", [
            'message' => 'Harga final 99rb',
            'attachment' => UploadedFile::fake()->create('brief.pdf', 50, 'application/pdf'),
        ])->assertRedirect();
        $msg = DailyTaskMessage::query()->firstOrFail();
        $target = $this->teamTask('Live malam');

        $this->actingAs($this->sari)->post("/tasks/{$source->id}/messages/{$msg->id}/forward", [
            'task_ids' => [$target->id],
            'user_ids' => [$this->dika->id],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $copy = DailyTaskMessage::query()->where('daily_task_id', $target->id)->firstOrFail();
        $this->assertSame('Harga final 99rb', $copy->message);
        $this->assertSame($this->sari->id, $copy->user_id);
        $this->assertSame('Budi, dari NOT Promo 12.12', $copy->forwarded_from);
        $this->assertNotSame($msg->attachment_path, $copy->attachment_path);
        Storage::disk('local')->assertExists($copy->attachment_path);

        // Ke orang: satu NOT pribadi baru untuk Sari dan Dika saja.
        $private = DailyTask::query()->where('is_private', true)->firstOrFail();
        $this->assertSame($this->sari->id, $private->created_by);
        $this->assertSame([$this->dika->id], $private->recipients()->pluck('users.id')->all());
        $this->assertSame(1, $private->messages()->whereNotNull('forwarded_from')->count());

        // Meneruskan ke NOT pribadi orang lain ditolak.
        $other = DailyTask::query()->create([
            'created_by' => $this->owner->id, 'assigned_to' => $this->budi->id, 'title' => 'Rahasia',
            'category' => 'operasional', 'priority' => 'normal', 'status' => TaskStatus::Pending, 'task_date' => now()->toDateString(),
        ]);
        $this->actingAs($this->sari)->post("/tasks/{$source->id}/messages/{$msg->id}/forward", ['task_ids' => [$other->id]])
            ->assertSessionHasErrors('task_ids');
        $this->assertSame(0, $other->messages()->count());
    }

    public function test_hide_is_per_user_and_delete_is_only_for_creator_or_owner(): void
    {
        $task = $this->teamTask();
        $this->actingAs($this->budi)->patch("/tasks/{$task->id}/hide")->assertRedirect();

        $this->actingAs($this->budi)->get('/tasks')->assertInertia(fn (Assert $page) => $page
            ->has('tasks', 0)->where('hiddenCount', 1));
        $this->actingAs($this->budi)->get('/tasks?view=hidden')->assertInertia(fn (Assert $page) => $page
            ->has('tasks', 1)->where('tasks.0.is_hidden', true));
        $this->actingAs($this->sari)->get('/tasks')->assertInertia(fn (Assert $page) => $page->has('tasks', 1));

        $this->actingAs($this->budi)->patch("/tasks/{$task->id}/hide")->assertRedirect();
        $this->actingAs($this->budi)->get('/tasks')->assertInertia(fn (Assert $page) => $page->has('tasks', 1));

        $this->actingAs($this->budi)->delete("/tasks/{$task->id}")->assertForbidden();
        $this->actingAs($this->sari)->post('/tasks', ['description' => 'Catatan Sari'])->assertRedirect();
        $mine = DailyTask::query()->where('created_by', $this->sari->id)->firstOrFail();
        $this->actingAs($this->sari)->delete("/tasks/{$mine->id}")->assertRedirect();
        $this->assertModelMissing($mine);
        $this->actingAs($this->owner)->delete("/tasks/{$task->id}")->assertRedirect();
        $this->assertModelMissing($task);
    }
}
