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
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Chat NOT menerima video apa pun sampai 200 MB, dan video bisa diputar langsung.
 */
class NoteVideoAttachmentTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $budi;

    private DailyTask $task;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->owner = User::query()->create(['name' => 'Owner', 'email' => 'o@example.test', 'role' => UserRole::Owner, 'password' => 'Rahasia1234']);
        $this->budi = User::query()->create(['name' => 'Budi', 'email' => 'b@example.test', 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234']);
        $this->task = DailyTask::query()->create([
            'created_by' => $this->owner->id, 'assigned_to' => $this->budi->id, 'title' => 'Rekam konten live',
            'category' => 'konten_live', 'priority' => 'normal', 'status' => TaskStatus::Pending, 'task_date' => now()->toDateString(),
        ]);
    }

    private function send(UploadedFile $file): TestResponse
    {
        return $this->actingAs($this->budi)->post("/tasks/{$this->task->id}/messages", [
            'attachment' => $file, 'is_proof' => true,
        ]);
    }

    public function test_common_video_formats_are_accepted_and_play_inline(): void
    {
        foreach ([
            ['bukti.mp4', 'video/mp4'],
            ['iphone.mov', 'video/quicktime'],
            ['rekaman.mkv', 'video/x-matroska'],
            ['lama.avi', 'video/x-msvideo'],
            ['layar.webm', 'video/webm'],
            ['hp-lama.3gp', 'video/3gpp'],
        ] as [$name, $mime]) {
            $this->send(UploadedFile::fake()->create($name, 2048, $mime))->assertSessionHasNoErrors();
        }

        $this->assertSame(6, DailyTaskMessage::query()->whereNotNull('attachment_path')->count());

        $msg = DailyTaskMessage::query()->where('attachment_name', 'iphone.mov')->firstOrFail();
        $this->assertTrue($msg->isVideoAttachment());

        $this->actingAs($this->owner)->get("/tasks/{$this->task->id}/messages/{$msg->id}/attachment")
            ->assertOk()
            ->assertHeader('Content-Type', 'video/quicktime')
            ->assertHeader('Content-Disposition', 'inline; filename="iphone.mov"');

        $this->actingAs($this->owner)->get("/tasks?task={$this->task->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('tasks', fn ($tasks) => collect($tasks)->firstWhere('id', $this->task->id)['messages'] !== []
                    && collect(collect($tasks)->firstWhere('id', $this->task->id)['messages'])
                        ->contains(fn ($m) => $m['attachment_name'] === 'iphone.mov' && $m['attachment_is_video'] === true)));
    }

    public function test_video_the_server_cannot_identify_is_kept_by_extension_but_downloaded(): void
    {
        $this->send(UploadedFile::fake()->create('drone.hevc', 512, 'application/octet-stream'))->assertSessionHasNoErrors();

        $msg = DailyTaskMessage::query()->where('attachment_name', 'drone.hevc')->firstOrFail();
        $this->assertFalse($msg->isVideoAttachment());

        $this->actingAs($this->owner)->get("/tasks/{$this->task->id}/messages/{$msg->id}/attachment")
            ->assertOk()
            ->assertDownload('drone.hevc');
    }

    public function test_size_limits_and_disguised_files_are_rejected(): void
    {
        $this->send(UploadedFile::fake()->create('panjang.mp4', 201 * 1024, 'video/mp4'))
            ->assertSessionHasErrors(['attachment' => 'Ukuran video maksimal 200 MB.']);

        $this->send(UploadedFile::fake()->create('besar.pdf', 51 * 1024, 'application/pdf'))
            ->assertSessionHasErrors(['attachment' => 'Ukuran file maksimal 50 MB. Video boleh sampai 200 MB.']);

        // Program dan skrip ditolak, termasuk yang disamarkan dengan ekstensi ganda.
        foreach ([['setup.exe', 'application/x-msdownload'], ['foto.php.jpg', 'image/jpeg'], ['run.bat', 'text/plain'], ['app.js', 'text/javascript']] as [$name, $mime]) {
            $this->send(UploadedFile::fake()->create($name, 10, $mime))->assertSessionHasErrors('attachment');
        }

        $this->assertSame(0, DailyTaskMessage::query()->count());

        // Video besar tapi masih di bawah batas tetap diterima.
        $this->send(UploadedFile::fake()->create('acara.mp4', 150 * 1024, 'video/mp4'))->assertSessionHasNoErrors();
        $this->assertSame(1, DailyTaskMessage::query()->count());
    }

    public function test_finishing_a_task_with_a_video_proof_works(): void
    {
        $this->actingAs($this->budi)->post("/tasks/{$this->task->id}/status", [
            '_method' => 'patch', 'status' => 'submitted', 'attachment' => UploadedFile::fake()->create('hasil.mp4', 4096, 'video/mp4'),
        ])->assertSessionHasNoErrors();

        $msg = DailyTaskMessage::query()->where('attachment_name', 'hasil.mp4')->firstOrFail();
        $this->assertTrue($msg->is_proof);
        $this->assertTrue($msg->isVideoAttachment());
    }
}
