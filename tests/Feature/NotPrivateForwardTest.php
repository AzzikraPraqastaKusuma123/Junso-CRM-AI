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

    public function test_checking_many_people_sends_to_each_personal_chat_without_new_group(): void
    {
        $this->actingAs($this->budi)->post('/tasks', [
            'description' => 'Rencana kejutan ulang tahun Owner',
            'recipient_ids' => [$this->sari->id, $this->dika->id],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->post('/tasks', [
            'description' => 'Info untuk Sari dan Dika',
            'recipient_ids' => [$this->sari->id, $this->dika->id],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(0, DailyTask::query()->where('room_kind', DailyTask::KIND_GROUP)->count());
        $this->assertSame(4, DailyTask::query()->where('room_kind', DailyTask::KIND_DIRECT)->count());
    }

    public function test_only_administrator_can_create_custom_multi_person_groups(): void
    {
        $admin = User::query()->create(['name' => 'Admin Grup', 'email' => 'admin-grp@example.test', 'role' => UserRole::Administrator, 'password' => 'Rahasia1234']);

        $this->actingAs($this->owner)->post('/update-tim/groups', [
            'name' => 'Grup Ditolak',
            'member_ids' => [$this->sari->id, $this->dika->id],
        ])->assertForbidden();

        // Administrator berhasil membuat grup baru untuk Sari & Dika.
        $this->actingAs($admin)->post('/update-tim/groups', [
            'name' => 'Tim Promo Malam',
            'description' => 'Koordinasi live & konten malam',
            'member_ids' => [$this->sari->id, $this->dika->id],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $group = DailyTask::query()->where('room_kind', DailyTask::KIND_GROUP)->firstOrFail();
        $this->assertTrue($group->is_private);
        $this->assertEqualsCanonicalizing([$this->sari->id, $this->dika->id], $group->recipients()->pluck('users.id')->all());

        // Anggota grup (Sari & Dika) melihat grup di /tasks maupun /update-tim, dan bisa mengirim pesan.
        foreach ([$this->sari, $this->dika] as $member) {
            $this->actingAs($member)->get('/tasks')->assertInertia(fn (Assert $page) => $page
                ->has('tasks', 1)
                ->where('tasks.0.id', $group->id)
                ->where('tasks.0.room_kind', DailyTask::KIND_GROUP)
                ->where('tasks.0.is_group', true));
        }
        $this->actingAs($this->sari)->post("/update-tim/rooms/{$group->id}/messages", ['message' => 'Siap ikut'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($admin)->get("/update-tim?room={$group->id}")->assertInertia(fn (Assert $page) => $page
            ->where('canCreateGroup', true)
            ->has('groups', 1)
            ->where('groups.0.messages.0.message', 'Siap ikut'));

        // Owner & Budi bukan anggota grup: tidak melihat grup ini.
        $this->actingAs($this->owner)->get("/tasks?task={$group->id}")->assertInertia(fn (Assert $page) => $page
            ->has('tasks', 0)
            ->where('selectedTaskId', null));
        $this->actingAs($this->budi)->post("/update-tim/rooms/{$group->id}/messages", ['message' => 'intip'])->assertNotFound();
    }

    public function test_personal_chat_reuses_same_room_without_creating_duplicate_not(): void
    {
        // Kirim pesan personal pertama dari Budi ke Sari.
        $this->actingAs($this->budi)->post('/tasks', [
            'description' => 'Halo Sari, stok etalase aman?',
            'recipient_ids' => [$this->sari->id],
        ])->assertRedirect()->assertSessionHasNoErrors();

        // Kirim lagi dari Sari ke Budi -> masuk ke ruang chat personal yang SAMA (tidak buat NOT baru).
        $this->actingAs($this->sari)->post('/tasks', [
            'description' => 'Aman Mas Budi, baru masuk 20 pcs.',
            'recipient_ids' => [$this->budi->id],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, DailyTask::query()->where('room_kind', DailyTask::KIND_DIRECT)->count());
        $room = DailyTask::query()->where('room_kind', DailyTask::KIND_DIRECT)->firstOrFail();
        $this->assertSame(2, $room->messages()->count());

        // Di layar Budi tertulis nama Sari; di layar Sari tertulis nama Budi (seperti WhatsApp).
        $this->actingAs($this->budi)->get('/tasks')->assertInertia(fn (Assert $page) => $page
            ->has('tasks', 1)
            ->where('tasks.0.id', $room->id)
            ->where('tasks.0.room_kind', DailyTask::KIND_DIRECT)
            ->where('tasks.0.title', 'Sari'));
        $this->actingAs($this->sari)->get('/tasks')->assertInertia(fn (Assert $page) => $page
            ->has('tasks', 1)
            ->where('tasks.0.id', $room->id)
            ->where('tasks.0.title', 'Budi'));
    }

    public function test_owner_and_karyawan_repeat_personal_not_never_creates_new_room_or_shows_title(): void
    {
        // 1. Owner membuat NOT pribadi pertama untuk Sari dengan judul & jam.
        $this->actingAs($this->owner)->post('/tasks', [
            'title' => 'Cek stok rak B',
            'description' => 'Segera lapor sore ini',
            'due_time' => '17:00',
            'recipient_ids' => [$this->sari->id],
        ])->assertRedirect()->assertSessionHasNoErrors();

        // 2. Owner membuat NOT pribadi lagi untuk Sari dengan judul berbeda -> tetap masuk room pertama.
        $this->actingAs($this->owner)->post('/tasks', [
            'title' => 'Follow up reseller',
            'description' => 'Kirim katalog terbaru',
            'recipient_ids' => [$this->sari->id],
        ])->assertRedirect()->assertSessionHasNoErrors();

        // 3. Sari (Karyawan) membalas lewat "Buat Note" personal ke Owner -> tetap masuk 1 room yang sama.
        $this->actingAs($this->sari)->post('/tasks', [
            'title' => 'Laporan malam',
            'description' => 'Semua order sudah dipacking',
            'recipient_ids' => [$this->owner->id],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, DailyTask::query()->regular()->count());
        $room = DailyTask::query()->regular()->firstOrFail();
        $this->assertSame(DailyTask::KIND_DIRECT, $room->room_kind);
        $this->assertSame(3, $room->messages()->count());

        // Judul room di tampilan Owner hanya nama "Sari", dan di tampilan Sari hanya nama "Owner".
        $this->actingAs($this->owner)->get('/tasks?date=today')->assertInertia(fn (Assert $page) => $page
            ->has('tasks', 1)
            ->where('tasks.0.id', $room->id)
            ->where('tasks.0.title', 'Sari')
            ->where('tasks.0.peer_name', 'Sari'));
        $this->actingAs($this->sari)->get('/tasks?date=today')->assertInertia(fn (Assert $page) => $page
            ->has('tasks', 1)
            ->where('tasks.0.id', $room->id)
            ->where('tasks.0.title', 'Owner')
            ->where('tasks.0.peer_name', 'Owner'));
    }

    public function test_note_for_team_routes_directly_into_permanent_group_without_creating_new_group(): void
    {
        $response = $this->actingAs($this->budi)->post('/tasks', [
            'description' => 'Foto rak dan laporan',
            'attachments' => [
                UploadedFile::fake()->image('rak.jpg'),
                UploadedFile::fake()->create('laporan.zip', 300, 'application/zip'),
                UploadedFile::fake()->create('desain.psd', 400, 'image/vnd.adobe.photoshop'),
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $room = DailyTask::ensureGlobalRoom();
        $this->assertNotNull($room);
        $response->assertSessionHas('created_task_id', $room->id);

        // Tidak membuat grup baru: hanya ada 1 ruang permanen "Chat Semua Orang · Update Terbaru".
        $this->assertSame(0, DailyTask::query()->regular()->count());
        $this->assertSame(3, $room->messages()->whereNotNull('attachment_path')->count());
        $this->assertSame('Foto rak dan laporan', $room->messages()->orderBy('id')->first()->message);

        $this->actingAs($this->dika)->get('/tasks')->assertInertia(fn (Assert $page) => $page
            ->has('tasks', 0)
            ->where('globalRoom.id', $room->id)
            ->has('globalRoom.messages', 3));
    }

    public function test_quick_note_sends_first_file_then_rest_one_by_one_into_same_note(): void
    {
        // Jendela Kirim Note: permintaan pertama membuat NOT dengan file pertama, lalu memberi ID-nya.
        $response = $this->actingAs($this->budi)->post('/tasks', [
            'description' => 'Bukti belanja',
            'recipient_ids' => [$this->sari->id],
            'attachments' => [UploadedFile::fake()->create('nota-1.pdf', 80, 'application/pdf')],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $task = DailyTask::query()->firstOrFail();
        $response->assertSessionHas('created_task_id', $task->id);

        // File berikutnya dikirim satu per satu ke NOT yang sama.
        foreach (['nota-2.docx', 'video.mp4'] as $name) {
            $this->actingAs($this->budi)->post("/tasks/{$task->id}/messages", [
                'message' => '',
                'attachment' => UploadedFile::fake()->create($name, 120),
            ])->assertRedirect()->assertSessionHasNoErrors();
        }

        $this->assertSame(1, DailyTask::query()->count());
        $this->assertSame(
            ['nota-1.pdf', 'nota-2.docx', 'video.mp4'],
            $task->messages()->orderBy('id')->pluck('attachment_name')->all(),
        );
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
        $this->actingAs($this->sari)->post('/tasks', [
            'description' => 'Catatan Sari',
            'recipient_ids' => [$this->budi->id],
        ])->assertRedirect();
        $mine = DailyTask::query()->where('created_by', $this->sari->id)->firstOrFail();
        $this->actingAs($this->sari)->delete("/tasks/{$mine->id}")->assertRedirect();
        $this->assertModelMissing($mine);
        $this->actingAs($this->owner)->delete("/tasks/{$task->id}")->assertRedirect();
        $this->assertModelMissing($task);
    }

    public function test_quote_reply_and_one_on_one_private_reply(): void
    {
        $team = $this->teamTask('Koordinasi Konten');
        $this->actingAs($this->budi)->post("/tasks/{$team->id}/messages", [
            'message' => 'Hook video 1 sudah siap',
            'attachment' => UploadedFile::fake()->create('script.pdf', 40, 'application/pdf'),
        ])->assertRedirect();
        $first = DailyTaskMessage::query()->firstOrFail();

        // Quote-reply di thread yang sama.
        $this->actingAs($this->sari)->post("/tasks/{$team->id}/messages", [
            'message' => 'Bagian intro dipercepat ya',
            'reply_to_message_id' => $first->id,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $reply = DailyTaskMessage::query()->latest('id')->firstOrFail();
        $this->assertSame($first->id, $reply->reply_to_message_id);

        $this->actingAs($this->sari)->get("/tasks?task={$team->id}")->assertInertia(fn (Assert $page) => $page
            ->where('tasks.0.messages.1.reply_to.id', $first->id)
            ->where('tasks.0.messages.1.reply_to.sender_name', 'Budi'));

        // Tidak boleh mengutip pesan dari NOT lain.
        $other = $this->teamTask('Lain');
        $this->actingAs($this->sari)->post("/tasks/{$other->id}/messages", [
            'message' => 'Salah referensi',
            'reply_to_message_id' => $first->id,
        ])->assertSessionHasErrors('reply_to_message_id');

        // Balas pribadi 1-ke-1 ke Budi dari pesan pertamanya -> langsung buka thread pribadi hanya Sari & Budi.
        $res = $this->actingAs($this->sari)->post("/tasks/{$team->id}/messages/{$first->id}/reply-private")
            ->assertRedirect();
        $private = DailyTask::query()->where('is_private', true)->latest('id')->firstOrFail();
        $res->assertRedirect("/tasks?task={$private->id}&view=active&mode=chat");
        $this->assertSame([$this->budi->id], $private->recipients()->pluck('users.id')->all());
        $this->assertSame(1, $private->messages()->count());
        Storage::disk('local')->assertExists($private->messages()->firstOrFail()->attachment_path);

        // Owner & Dika tidak melihat chat pribadi 1-ke-1 Sari dan Budi.
        $this->actingAs($this->owner)->get("/tasks?task={$private->id}")
            ->assertInertia(fn (Assert $page) => $page->where('selectedTaskId', null));
        $this->actingAs($this->dika)->get("/tasks?task={$private->id}")
            ->assertInertia(fn (Assert $page) => $page->where('selectedTaskId', null));
    }

    public function test_delete_single_message_bulk_messages_and_bulk_tasks(): void
    {
        $task = $this->teamTask('Thread Hapus');
        $this->actingAs($this->budi)->post("/tasks/{$task->id}/messages", [
            'message' => 'Pesan Budi dengan file',
            'attachment' => UploadedFile::fake()->create('lampiran.pdf', 30, 'application/pdf'),
        ])->assertRedirect();
        $budiMsg = DailyTaskMessage::query()->latest('id')->firstOrFail();

        $this->actingAs($this->sari)->post("/tasks/{$task->id}/messages", [
            'message' => 'Balasan Sari',
            'reply_to_message_id' => $budiMsg->id,
        ])->assertRedirect();
        $sariMsg = DailyTaskMessage::query()->latest('id')->firstOrFail();

        // Dika tidak boleh menghapus pesan Budi atau pesan Sari.
        $this->actingAs($this->dika)->delete("/tasks/{$task->id}/messages/{$budiMsg->id}")->assertForbidden();
        $this->actingAs($this->dika)->post("/tasks/{$task->id}/messages/bulk-delete", [
            'message_ids' => [$budiMsg->id],
        ])->assertForbidden();

        // Budi bisa menghapus pesannya sendiri, file fisik ikut terhapus, balasan Sari tetap utuh (reply_to null).
        $budiPath = $budiMsg->attachment_path;
        $this->actingAs($this->budi)->delete("/tasks/{$task->id}/messages/{$budiMsg->id}")->assertRedirect();
        $this->assertModelMissing($budiMsg);
        Storage::disk('local')->assertMissing($budiPath);
        $this->assertNull($sariMsg->fresh()->reply_to_message_id);

        // Owner bisa hapus gabung / banyak pesan sekaligus.
        $this->actingAs($this->budi)->post("/tasks/{$task->id}/messages", ['message' => 'Pesan extra'])->assertRedirect();
        $extra = DailyTaskMessage::query()->latest('id')->firstOrFail();
        $this->actingAs($this->owner)->post("/tasks/{$task->id}/messages/bulk-delete", [
            'message_ids' => [$sariMsg->id, $extra->id],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(0, $task->messages()->count());

        // Owner bisa hapus banyak NOT sekaligus (bulk-delete).
        $task2 = $this->teamTask('Thread Hapus 2');
        $this->actingAs($this->dika)->post('/tasks/bulk-delete', ['task_ids' => [$task->id, $task2->id]])->assertForbidden();
        $this->actingAs($this->owner)->post('/tasks/bulk-delete', ['task_ids' => [$task->id, $task2->id]])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertModelMissing($task);
        $this->assertModelMissing($task2);
    }

    public function test_permanent_global_room_for_all_roles_is_append_only_and_undeletable(): void
    {
        $admin = User::query()->create([
            'name' => 'Admin Sistem',
            'email' => 'admin-room@junso.id',
            'role' => UserRole::Administrator,
            'password' => 'Pass1234',
        ]);

        // Admin tetap dilarang membuka NOT tugas reguler, hanya boleh mengakses ruang Update Tim.
        $this->actingAs($admin)->get('/tasks')->assertForbidden();
        $this->actingAs($admin)->get('/update-tim')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('tasks/team-chat')
                ->where('room.is_system_room', true)
                ->where('room.can_delete', false));

        // Owner & Karyawan melihat globalRoom di /tasks dan /update-tim.
        $this->actingAs($this->owner)->get('/tasks')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('globalRoom.is_system_room', true)
                ->where('globalRoom.can_delete', false)
                ->has('tasks', 0));

        $room = DailyTask::query()->where('is_system_room', true)->firstOrFail();

        // Owner, Karyawan, dan Admin semua bisa menambahkan update terbaru (termasuk lampiran & balas kutipan).
        $this->actingAs($this->budi)->post("/tasks/{$room->id}/messages", [
            'message' => 'Stok gudang batch pagi aman.',
            'attachment' => UploadedFile::fake()->create('rekapan.pdf', 25, 'application/pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $budiMsg = DailyTaskMessage::query()->where('daily_task_id', $room->id)->firstOrFail();

        $this->actingAs($admin)->post('/update-tim/messages', [
            'message' => 'Token TikTok & sinkron website sudah sehat.',
            'reply_to_message_id' => $budiMsg->id,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $adminMsg = DailyTaskMessage::query()->where('daily_task_id', $room->id)->latest('id')->firstOrFail();
        $this->assertSame($budiMsg->id, $adminMsg->reply_to_message_id);

        $this->actingAs($this->owner)->post('/update-tim/messages', [
            'message' => 'Mantap, lanjutkan sesuai SOP.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(3, $room->messages()->count());

        // Lampiran di ruang permanen bisa diakses oleh Admin, Owner, dan Karyawan.
        $this->actingAs($admin)->get("/update-tim/messages/{$budiMsg->id}/attachment")->assertOk();
        $this->actingAs($this->owner)->get("/update-tim/messages/{$budiMsg->id}/attachment")->assertOk();

        // Search Admin dapat menemukan chat dari ruang Semua Orang (tautan ke /update-tim).
        $this->actingAs($admin)->getJson('/search?q=batch')->assertOk()
            ->assertJsonPath('groups.0.items.0.href', '/update-tim');

        // Ruang permanen TIDAK bisa dihapus, disembunyikan, diubah status, atau dipin oleh siapa pun (termasuk Owner).
        // Chat di ruang permanen juga tidak bisa dihapus oleh orang lain (hanya pengirimnya sendiri yang boleh hapus).
        foreach ([$this->owner, $this->budi] as $actor) {
            $this->actingAs($actor)->delete("/tasks/{$room->id}")->assertForbidden();
            $this->actingAs($actor)->post('/tasks/bulk-delete', ['task_ids' => [$room->id]])->assertForbidden();
            $this->actingAs($actor)->delete("/tasks/{$room->id}/messages/{$adminMsg->id}")->assertForbidden();
            $this->actingAs($actor)->patch("/tasks/{$room->id}/hide")->assertForbidden();
            $this->actingAs($actor)->patch("/tasks/{$room->id}/status", ['status' => 'completed'])->assertForbidden();
            $this->actingAs($actor)->post("/tasks/{$room->id}/repeat-today")->assertForbidden();
            $this->actingAs($actor)->patch("/tasks/{$room->id}/pin")->assertForbidden();
        }

        // Owner & Admin tetap dilarang menghapus chat milik orang lain di grup permanen.
        $this->actingAs($this->owner)->delete("/tasks/{$room->id}/messages/{$budiMsg->id}")->assertForbidden();
        $this->actingAs($this->owner)->post("/tasks/{$room->id}/messages/bulk-delete", ['message_ids' => [$budiMsg->id]])->assertForbidden();
        $this->actingAs($admin)->delete("/tasks/{$room->id}")->assertForbidden();
        $this->actingAs($admin)->delete("/tasks/{$room->id}/messages/{$budiMsg->id}")->assertForbidden();

        // Pengirim asli dapat menghapus chat miliknya sendiri di grup permanen tanpa menghapus ruangnya.
        $this->actingAs($this->budi)->delete("/tasks/{$room->id}/messages/{$budiMsg->id}")->assertRedirect();
        $this->actingAs($admin)->delete("/update-tim/messages/{$adminMsg->id}")->assertRedirect();

        // Pastikan ruang & update dari pengguna lain (Owner) tetap utuh di database.
        $this->assertModelExists($room);
        $this->assertSame(1, $room->messages()->count());
    }

    public function test_sending_into_existing_group_and_today_filter_keep_groups_unified(): void
    {
        $admin = User::query()->create(['name' => 'Admin Grup', 'email' => 'admin-uni@example.test', 'role' => UserRole::Administrator, 'password' => 'Rahasia1234']);

        $this->actingAs($admin)->post('/update-tim/groups', [
            'name' => 'Grup Gudang & Ops',
            'member_ids' => [$this->owner->id, $this->budi->id],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $group = DailyTask::query()->where('room_kind', DailyTask::KIND_GROUP)->firstOrFail();

        // Ubah tanggal pembuatan grup ke 3 hari lalu -> tetap harus muncul di tab "Hari Ini" bersama Chat Semua Orang.
        $past = now('Asia/Jakarta')->subDays(3)->toDateString();
        $group->forceFill(['task_date' => $past, 'start_date' => $past, 'end_date' => $past])->save();

        // Kirim note langsung ke grup yang sudah ada melalui /tasks (tanpa membuat grup/NOT baru).
        $resp = $this->actingAs($this->owner)->post('/tasks', [
            'group_id' => $group->id,
            'description' => 'Stok rak A sudah dicek',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $resp->assertSessionHas('created_task_id', $group->id);
        $this->assertSame(1, DailyTask::query()->regular()->count());
        $this->assertSame(1, $group->messages()->count());
        $this->assertSame('Stok rak A sudah dicek', $group->messages()->firstOrFail()->message);

        // Orang yang bukan anggota grup (Dika) tidak dapat mengirim ke grup ini.
        $this->actingAs($this->dika)->post('/tasks', [
            'group_id' => $group->id,
            'description' => 'Coba masuk grup lain',
        ])->assertNotFound();

        // Di /tasks?date=today maupun quickChatGroups Inertia, grup yang sudah ada tetap tampil bersama globalRoom.
        $this->actingAs($this->budi)->get('/tasks?date=today')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('globalRoom.is_system_room', true)
            ->has('tasks', 1)
            ->where('tasks.0.id', $group->id)
            ->where('tasks.0.is_group', true)
            ->has('quickChatGroups', 1)
            ->where('quickChatGroups.0.id', $group->id));
    }

    public function test_legacy_team_chats_merge_into_anti_delete_global_room_in_chronological_order(): void
    {
        $sopDate = now('Asia/Jakarta')->subDays(2)->setTime(14, 0, 0);
        $replyDate = now('Asia/Jakarta')->subDays(2)->setTime(15, 0, 0);

        $legacyTeam = DailyTask::query()->create([
            'created_by' => $this->owner->id,
            'assigned_to' => null,
            'is_private' => false,
            'is_system_room' => false,
            'room_kind' => DailyTask::KIND_TASK,
            'title' => 'SOP Harian Lama',
            'description' => 'SOP lengkap tim untuk semua anggota.',
            'category' => 'operasional',
            'priority' => 'high',
            'status' => TaskStatus::Pending,
            'task_date' => $sopDate->toDateString(),
            'start_date' => $sopDate->toDateString(),
            'end_date' => $sopDate->toDateString(),
            'is_pinned_note' => true,
            'created_at' => $sopDate,
            'updated_at' => $sopDate,
        ]);

        $file = UploadedFile::fake()->create('sop-brief.pdf', 30, 'application/pdf');
        $path = $file->store("task-attachments/{$legacyTeam->id}", 'local');
        $legacyMsg = DailyTaskMessage::query()->create([
            'daily_task_id' => $legacyTeam->id,
            'user_id' => $this->budi->id,
            'message' => 'Baik bu, siap dilaksanakan.',
            'message_type' => 'feedback',
            'attachment_path' => $path,
            'attachment_name' => 'sop-brief.pdf',
            'attachment_mime' => 'application/pdf',
            'attachment_size' => 1024,
            'is_decision' => true,
            'decision_marked_by' => $this->owner->id,
            'decision_marked_at' => $replyDate,
        ]);

        \Illuminate\Support\Facades\DB::table('daily_tasks')
            ->where('id', $legacyTeam->id)
            ->update(['created_at' => $sopDate, 'updated_at' => $sopDate]);
        \Illuminate\Support\Facades\DB::table('daily_task_messages')
            ->where('id', $legacyMsg->id)
            ->update(['created_at' => $replyDate, 'updated_at' => $replyDate]);

        // Tugas staf spesifik & jadwal Minggu Ini harus tetap utuh (tidak ikut digabung).
        $personalTask = DailyTask::query()->create([
            'created_by' => $this->owner->id,
            'assigned_to' => $this->budi->id,
            'title' => 'Tugas khusus Budi',
            'category' => 'operasional',
            'priority' => 'normal',
            'status' => TaskStatus::Pending,
            'task_date' => $sopDate->toDateString(),
        ]);
        $scheduleItem = DailyTask::query()->create([
            'created_by' => $this->owner->id,
            'assigned_to' => null,
            'is_private' => false,
            'title' => 'Jadwal Briefing Mingguan',
            'category' => 'operasional',
            'priority' => 'normal',
            'status' => TaskStatus::Pending,
            'task_date' => $sopDate->toDateString(),
            'source_label' => 'Minggu Ini',
        ]);

        $globalRoom = DailyTask::ensureGlobalRoom();
        $this->assertNotNull($globalRoom);

        $migration = require database_path('migrations/2026_12_19_000053_merge_legacy_team_chats_into_global_room.php');
        $migration->up();
        // Idempoten bila dijalankan ulang.
        $migration->up();

        $this->assertModelMissing($legacyTeam);
        $this->assertModelExists($personalTask);
        $this->assertModelExists($scheduleItem);

        $globalRoom->refresh();
        $msgs = $globalRoom->messages()->get();
        $this->assertCount(2, $msgs);
        $this->assertSame('SOP lengkap tim untuk semua anggota.', $msgs[0]->message);
        $this->assertTrue($msgs[0]->is_daily_note);
        $this->assertSame($legacyMsg->id, $msgs[1]->id);
        $this->assertTrue($msgs[1]->is_decision);

        $this->actingAs($this->budi)
            ->get("/tasks/{$globalRoom->id}/messages/{$legacyMsg->id}/attachment")
            ->assertOk();
    }
}
