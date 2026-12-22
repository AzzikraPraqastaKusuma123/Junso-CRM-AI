<?php

namespace Tests\Feature;

use App\Enums\TaskPriority;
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

class NoteRoutineAndMultiFileTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->owner = User::query()->create([
            'name' => 'Owner',
            'email' => 'owner-routine@example.test',
            'role' => UserRole::Owner,
            'password' => 'Rahasia1234',
        ]);
        $this->staff = User::query()->create([
            'name' => 'Karyawan',
            'email' => 'staff-routine@example.test',
            'role' => UserRole::Karyawan,
            'password' => 'Rahasia1234',
        ]);
    }

    public function test_daily_routine_and_today_tasks_unify_under_hari_ini_filter(): void
    {
        $yesterday = now('Asia/Jakarta')->subDay()->toDateString();

        $this->actingAs($this->owner)
            ->post('/tasks', [
                'title' => 'Cek stok gudang setiap pagi',
                'description' => 'Pastikan angka Lt.2 sampai Lt.5 cocok.',
                'category' => 'cek_stok',
                'recipient_ids' => [$this->staff->id],
                'is_daily_routine' => true,
                'task_date' => $yesterday,
                'start_date' => $yesterday,
                'end_date' => $yesterday,
            ])
            ->assertRedirect();

        $task = DailyTask::query()->regular()->firstOrFail();
        $this->assertTrue((bool) $task->is_daily_routine);

        // Baik URL ?date=daily maupun ?date=today mengarah ke tampilan terpadu "Hari Ini".
        $this->actingAs($this->staff)
            ->get('/tasks?date=daily')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.date', 'today')
                ->where('stats.today_total', 1)
                ->has('tasks', 1)
                ->where('tasks.0.id', $task->id));

        $this->actingAs($this->staff)
            ->get('/tasks?date=today')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.date', 'today')
                ->where('stats.today_total', 1)
                ->has('tasks', 1)
                ->where('tasks.0.id', $task->id));
    }

    public function test_permanent_chat_instruction_with_multiple_photos_and_videos_routes_to_existing_chats_without_new_not_room(): void
    {
        $globalRoom = DailyTask::ensureGlobalRoom();
        $this->assertNotNull($globalRoom);

        $foto1 = UploadedFile::fake()->image('packing-1.jpg', 400, 400);
        $foto2 = UploadedFile::fake()->image('packing-2.png', 400, 400);
        $video1 = UploadedFile::fake()->create('demo-packing.mp4', 120, 'video/mp4');

        // 1. Kirim NOT dari Chat Semua Orang ke 1 staf spesifik -> masuk ke Personal Chat yang sudah ada (tanpa buat room NOT baru dengan judul).
        $this->actingAs($this->owner)
            ->post('/update-tim/messages', [
                'message' => 'Instruksi harian cek resi & foto paket sebelum pickup sore.',
                'instruction_scope' => 'daily',
                'instruction_category' => 'packing_order',
                'instruction_recipient_ids' => [$this->staff->id],
                'attachments' => [$foto1, $foto2, $video1],
            ])
            ->assertRedirect();

        $this->assertSame(0, DailyTask::query()->where('room_kind', DailyTask::KIND_TASK)->count());
        $directRoom = DailyTask::query()->where('room_kind', DailyTask::KIND_DIRECT)->sole();
        $this->assertSame(3, $directRoom->messages()->whereNotNull('attachment_path')->count());
        $this->assertStringContainsString('Instruksi harian cek resi', (string) $directRoom->messages()->orderBy('id')->value('message'));

        $permMessages = DailyTaskMessage::query()->where('daily_task_id', $globalRoom->id)->get();
        $this->assertCount(3, $permMessages);
        $this->assertSame($directRoom->id, $permMessages->first()->routed_task_id);
        $this->assertSame('daily', $permMessages->first()->routed_scope);
        $this->assertSame('packing_order', $permMessages->first()->routed_category);

        // 2. Kirim NOT untuk Semua Tim (tanpa ceklis orang) -> tetap di Chat Semua Orang (tidak membuat room baru).
        $vidA = UploadedFile::fake()->create('stok-rak-1.mp4', 90, 'video/mp4');
        $vidB = UploadedFile::fake()->create('stok-rak-2.mov', 90, 'video/quicktime');

        $this->actingAs($this->owner)->post("/tasks/{$globalRoom->id}/messages", [
            'message' => 'Hari ini rapikan rak Lt.3.',
            'instruction_scope' => 'today',
            'instruction_category' => 'cek_stok',
            'attachments' => [$vidA, $vidB],
        ])->assertRedirect();

        $this->assertSame(0, DailyTask::query()->where('room_kind', DailyTask::KIND_TASK)->count());
        $globalNotMsg = DailyTaskMessage::query()
            ->where('daily_task_id', $globalRoom->id)
            ->where('message', 'Hari ini rapikan rak Lt.3.')
            ->firstOrFail();
        $this->assertSame($globalRoom->id, $globalNotMsg->routed_task_id);
        $this->assertSame('cek_stok', $globalNotMsg->routed_category);
        $this->assertTrue((bool) $globalNotMsg->is_daily_note);
    }

    public function test_regular_not_chat_accepts_multiple_photos_and_videos_in_one_send(): void
    {
        $task = DailyTask::query()->create([
            'created_by' => $this->owner->id,
            'title' => 'Laporan harian tim',
            'category' => 'operasional',
            'priority' => 'normal',
            'status' => TaskStatus::Pending,
            'task_date' => now('Asia/Jakarta')->toDateString(),
        ]);

        $this->actingAs($this->staff)
            ->post("/tasks/{$task->id}/messages", [
                'message' => 'Berikut foto dan video hasil pekerjaan.',
                'attachments' => [
                    UploadedFile::fake()->image('hasil-1.jpg', 300, 300),
                    UploadedFile::fake()->image('hasil-2.jpg', 300, 300),
                    UploadedFile::fake()->create('hasil-video.mp4', 100, 'video/mp4'),
                ],
            ])
            ->assertRedirect();

        $this->assertSame(3, $task->messages()->whereNotNull('attachment_path')->count());
    }

    public function test_urgent_message_in_permanent_chat_can_be_marked_note_or_promoted_to_personal_chat_without_creating_new_room(): void
    {
        // 1. Kirim chat dengan tombol Note aktif di Chat Semua Orang -> tampil di tab Note.
        $this->actingAs($this->staff)->post('/update-tim/messages', [
            'message' => 'Stok kardus ukuran M sisa 15 lembar.',
            'is_daily_note' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($this->owner)->get('/tasks?view=notes')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('notesCount', 1)
                ->has('notes', 1));

        // 2. Chat biasa yang mendadak urgen bisa dijadikan NOT ke Personal Chat Owner tanpa bikin room NOT baru.
        $this->actingAs($this->staff)->post('/update-tim/messages', [
            'message' => 'AC gudang lantai 2 bocor dekat rak serum!',
            'attachment' => UploadedFile::fake()->image('bocor.jpg', 320, 320),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $urgentMsg = \App\Models\DailyTaskMessage::query()
            ->where('message', 'like', '%AC gudang%')
            ->firstOrFail();

        $this->actingAs($this->staff)->post("/update-tim/messages/{$urgentMsg->id}/promote", [
            'scope' => 'today',
            'category' => 'cek_stok',
            'priority' => 'urgent',
            'recipient_ids' => [$this->owner->id],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $urgentMsg->refresh();
        $this->assertTrue((bool) $urgentMsg->is_daily_note);
        $this->assertNotNull($urgentMsg->routed_task_id);
        $this->assertSame(0, DailyTask::query()->where('room_kind', DailyTask::KIND_TASK)->count());

        $directRoom = DailyTask::query()->findOrFail($urgentMsg->routed_task_id);
        $this->assertSame(DailyTask::KIND_DIRECT, $directRoom->room_kind);
        $this->assertSame(1, $directRoom->messages()->whereNotNull('attachment_path')->count());

        // 3. Hanya pengirim yang bisa menghapus chat sumber di grup; ruang Personal Chat tetap utuh (tidak ikut terhapus).
        $this->actingAs($this->owner)->delete("/update-tim/messages/{$urgentMsg->id}")->assertForbidden();
        $this->actingAs($this->staff)->delete("/update-tim/messages/{$urgentMsg->id}")->assertRedirect();
        $this->assertDatabaseMissing('daily_task_messages', ['id' => $urgentMsg->id]);
        $this->assertDatabaseHas('daily_tasks', ['id' => $directRoom->id, 'room_kind' => DailyTask::KIND_DIRECT]);
    }

    public function test_promote_for_all_team_keeps_message_in_existing_group_without_creating_titled_room(): void
    {
        $globalRoom = DailyTask::ensureGlobalRoom();
        $this->assertNotNull($globalRoom);

        $this->actingAs($this->staff)->post("/tasks/{$globalRoom->id}/messages", [
            'message' => 'tes masuk konten live',
            'instruction_scope' => 'today',
            'instruction_category' => 'konten_live',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $srcMsg = DailyTaskMessage::query()
            ->where('daily_task_id', $globalRoom->id)
            ->where('message', 'tes masuk konten live')
            ->firstOrFail();

        $this->assertSame($globalRoom->id, $srcMsg->routed_task_id);
        $this->assertSame('konten_live', $srcMsg->routed_category);
        $this->assertTrue((bool) $srcMsg->is_daily_note);
        $this->assertSame(0, DailyTask::query()->where('room_kind', DailyTask::KIND_TASK)->count());
    }

    public function test_live_pulse_and_wib_timestamps_keep_messages_intact_and_real_time(): void
    {
        $room = DailyTask::ensureGlobalRoom();
        $this->assertNotNull($room);

        $before = $this->actingAs($this->staff)
            ->getJson('/update-tim/live-pulse')
            ->assertOk()
            ->assertJsonStructure(['fingerprint', 'server_now_iso', 'server_clock']);

        $this->assertStringContainsString('WIB', (string) $before->json('server_clock'));

        $this->actingAs($this->owner)
            ->post('/update-tim/messages', ['message' => 'Pesan asli jam kerja aman.'])
            ->assertRedirect();

        $after = $this->actingAs($this->staff)
            ->getJson('/update-tim/live-pulse')
            ->assertOk();

        $this->assertNotSame($before->json('fingerprint'), $after->json('fingerprint'));

        $msg = DailyTaskMessage::query()->where('daily_task_id', $room->id)->firstOrFail();
        $this->assertSame('Pesan asli jam kerja aman.', $msg->message);

        $this->actingAs($this->staff)->get('/update-tim')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('room.messages.0.message', 'Pesan asli jam kerja aman.')
                ->where('room.messages.0.created_full_label', fn ($v) => is_string($v) && str_contains($v, 'WIB')));
    }

    public function test_instant_json_chat_and_broadcast_note_send_without_inertia_redirect(): void
    {
        $room = DailyTask::ensureGlobalRoom();
        $this->assertNotNull($room);

        // 1. Kirim pesan instan JSON langsung ke /update-tim/messages dan /tasks/{id}/messages.
        $this->actingAs($this->staff)
            ->postJson('/update-tim/messages', ['message' => 'Kirim instan tanpa loading 1'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('task_id', $room->id)
            ->assertJsonPath('messages.0.message', 'Kirim instan tanpa loading 1')
            ->assertJsonPath('messages.0.is_mine', true);

        $this->actingAs($this->owner)
            ->postJson("/tasks/{$room->id}/messages", ['message' => 'Balasan instan owner'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('messages.0.message', 'Balasan instan owner');

        // 2. Tambah Note baru untuk Semua tim lewat /tasks langsung masuk ke Chat Semua Orang tanpa membuat grup baru.
        $this->actingAs($this->owner)
            ->postJson('/tasks', [
                'description' => 'Update stok event sudah siap dikirim semua.',
                'recipient_ids' => [],
                'category' => 'operasional',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('task_id', $room->id)
            ->assertJsonPath('is_system_room', true)
            ->assertJsonPath('messages.0.is_daily_note', true);

        $this->assertSame(0, DailyTask::query()->regular()->count());
        $this->assertSame(3, $room->messages()->count());
    }
}
