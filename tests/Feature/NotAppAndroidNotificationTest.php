<?php

namespace Tests\Feature;

use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\DailyTaskRead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Notifikasi yang diambil aplikasi Android NOT Junso: penerimanya sama dengan notifikasi web. */
class NotAppAndroidNotificationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $budi;

    private User $sari;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::query()->create(['name' => 'Owner', 'email' => 'o@example.test', 'role' => UserRole::Owner, 'password' => 'Rahasia1234']);
        $this->budi = User::query()->create(['name' => 'Budi', 'email' => 'b@example.test', 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234']);
        $this->sari = User::query()->create(['name' => 'Sari', 'email' => 's@example.test', 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234']);
    }

    private function message(DailyTask $room, User $from, string $text): DailyTaskMessage
    {
        return DailyTaskMessage::query()->create([
            'daily_task_id' => $room->id, 'user_id' => $from->id, 'message' => $text, 'message_type' => 'chat',
        ]);
    }

    private function poll(User $user, ?array $after = null): array
    {
        $query = $after === null ? '' : '?'.http_build_query($after);

        return $this->actingAs($user)->getJson('/not-app/notifications'.$query)->assertOk()->json();
    }

    public function test_first_poll_only_sets_the_starting_point(): void
    {
        $room = DailyTask::findOrCreateDirectRoom($this->owner, $this->budi);
        $this->message($room, $this->owner, 'Pesan lama');

        $data = $this->poll($this->budi);

        $this->assertSame([], $data['items']);
        $this->assertGreaterThan(0, $data['after_msg']);
        $this->assertGreaterThan(0, $data['after_task']);
    }

    public function test_personal_chat_shows_sender_and_text_only_to_the_other_person(): void
    {
        $room = DailyTask::findOrCreateDirectRoom($this->owner, $this->budi);
        $start = $this->poll($this->budi);
        $this->message($room, $this->owner, 'Tolong cek stok hari ini');

        $forBudi = $this->poll($this->budi, $start);
        $this->assertCount(1, $forBudi['items']);
        $this->assertSame('Owner', $forBudi['items'][0]['title']);
        $this->assertSame('Tolong cek stok hari ini', $forBudi['items'][0]['body']);
        $this->assertSame('/tasks?app=not&task='.$room->id, $forBudi['items'][0]['url']);
        $this->assertSame($room->id, $forBudi['items'][0]['room_id']);
        $this->assertTrue((bool) $forBudi['items'][0]['can_reply']);
        $this->assertFalse((bool) $forBudi['items'][0]['is_bot']);

        // Pengirim tidak menerima pesannya sendiri, dan orang di luar chat tidak melihat apa pun.
        $this->assertSame([], $this->poll($this->owner, $start)['items']);
        $this->assertSame([], $this->poll($this->sari, $start)['items']);

        // Titik berikutnya maju, jadi pesan yang sama tidak dikirim dua kali.
        $this->assertSame([], $this->poll($this->budi, ['after_msg' => $forBudi['after_msg'], 'after_task' => $forBudi['after_task']])['items']);
    }

    public function test_message_already_read_on_another_device_is_skipped(): void
    {
        $room = DailyTask::findOrCreateDirectRoom($this->owner, $this->budi);
        $start = $this->poll($this->budi);
        $msg = $this->message($room, $this->owner, 'Sudah dibaca di laptop');
        DailyTaskRead::query()->create(['daily_task_id' => $room->id, 'user_id' => $this->budi->id, 'last_read_message_id' => $msg->id]);

        $this->assertSame([], $this->poll($this->budi, $start)['items']);
    }

    public function test_group_message_and_new_task_follow_the_web_rules(): void
    {
        $start = $this->poll($this->sari);
        $task = DailyTask::query()->create([
            'created_by' => $this->owner->id, 'title' => 'Siapkan bahan live', 'category' => 'operasional',
            'priority' => 'normal', 'status' => TaskStatus::Pending, 'task_date' => now()->toDateString(),
        ]);
        $this->message($task, $this->budi, 'Siap, saya kerjakan');

        $items = $this->poll($this->sari, $start)['items'];
        $this->assertSame('NOT baru dari Owner', $items[0]['title']);
        $this->assertSame('Siapkan bahan live', $items[1]['title']);
        $this->assertSame('Budi: Siap, saya kerjakan', $items[1]['body']);

        $this->assertSame('NOT baru', $items[0]['section']);
        $this->assertSame('NOT · Tugas', $items[1]['section']);
        $this->assertSame('/tasks/'.$task->id, $items[1]['room_path']);

        // Administrator tidak menerima NOT tugas, karena halaman NOT bukan untuk Administrator.
        $admin = User::query()->create(['name' => 'Admin', 'email' => 'a@example.test', 'role' => UserRole::Administrator, 'password' => 'Rahasia1234']);
        $this->assertSame([], $this->poll($admin, $start)['items']);
    }

    public function test_administrator_gets_everyone_chat_and_own_groups_with_update_tim_links(): void
    {
        $admin = User::query()->create(['name' => 'Admin', 'email' => 'a@example.test', 'role' => UserRole::Administrator, 'password' => 'Rahasia1234']);
        $global = DailyTask::ensureGlobalRoom();
        $this->assertNotNull($global);
        $group = DailyTask::query()->create([
            'created_by' => $admin->id, 'title' => 'Tim Gudang', 'category' => 'operasional', 'priority' => 'normal',
            'status' => TaskStatus::Pending, 'task_date' => now()->toDateString(),
            'room_kind' => DailyTask::KIND_GROUP, 'is_private' => true,
        ]);
        $group->recipients()->attach([$this->budi->id]);
        $direct = DailyTask::findOrCreateDirectRoom($this->owner, $this->budi);

        $start = $this->poll($admin);
        $this->message($global, $this->owner, 'Rapat jam 3');
        $this->message($group, $this->budi, 'Barang sudah datang');
        $this->message($direct, $this->owner, 'Rahasia berdua');

        $items = $this->poll($admin, $start)['items'];
        $this->assertCount(2, $items);
        $this->assertSame('Owner: Rapat jam 3', $items[0]['body']);
        $this->assertSame('/update-tim', $items[0]['url']);
        $this->assertSame('Update Tim · Semua Orang', $items[0]['section']);
        $this->assertSame('/update-tim/rooms/'.$global->id, $items[0]['room_path']);
        $this->assertSame('Budi: Barang sudah datang', $items[1]['body']);
        $this->assertSame('/update-tim?room='.$group->id, $items[1]['url']);
        $this->assertSame('Update Tim · Grup', $items[1]['section']);

        // Owner dan Karyawan tetap membuka halaman NOT untuk pesan yang sama.
        $forBudi = $this->poll($this->budi, $start)['items'];
        $this->assertSame('/tasks?app=not&task='.$global->id, $forBudi[0]['url']);
        $this->assertSame('NOT · Semua Orang', $forBudi[0]['section']);

        // Balasan Administrator dari notifikasi lewat alamat ruang Update Tim diterima server.
        $this->actingAs($admin)->post('/update-tim/rooms/'.$group->id.'/messages', ['message' => 'Oke, terima kasih'])->assertRedirect();
        $this->assertDatabaseHas('daily_task_messages', ['daily_task_id' => $group->id, 'user_id' => $admin->id, 'message' => 'Oke, terima kasih']);
    }

    public function test_asisten_junso_notifications_are_marked_read_only_and_bot(): void
    {
        $groups = app(\App\Services\Not\NotGroupService::class);
        $groups->ensure();
        $daily = $groups->room(\App\Services\Not\NotGroupService::DAILY);
        $this->assertNotNull($daily);

        $start = $this->poll($this->budi);
        $groups->post($daily, "LIVE Dimulai · TikTok\nHost: Neneng");

        $forBudi = $this->poll($this->budi, $start);
        $this->assertCount(1, $forBudi['items']);
        $this->assertSame('Asisten Junso', $forBudi['items'][0]['title']);
        $this->assertFalse((bool) $forBudi['items'][0]['can_reply']);
        $this->assertTrue((bool) $forBudi['items'][0]['is_bot']);
    }

    public function test_guest_is_rejected(): void
    {
        $this->getJson('/not-app/notifications')->assertUnauthorized();
    }

    public function test_non_not_modules_flow_into_android_activity_feed(): void
    {
        app(\App\Services\AffiliateFormService::class)->ensureDefaultForm();
        $this->post('/f/affiliate-junso', [
            'answers' => [
                'full_name' => 'Kreator Baru Tes',
                'whatsapp' => '081234567890',
                'tiktok_username' => '@kreatorbaru',
                'shopee_username' => 'kreatorbaru_shop',
                'age' => 24,
                'consent' => true,
            ],
        ])->assertRedirect()->assertSessionHas('reference_code');

        $feed = $this->actingAs($this->owner)->getJson('/activity?limit=30')->assertOk()->json();
        $items = collect($feed['items'] ?? []);
        $aff = $items->first(fn (array $i): bool => ($i['module'] ?? '') === 'Affiliate' && str_contains((string) ($i['message'] ?? ''), 'Kreator Baru Tes'));
        $this->assertNotNull($aff, 'Pendaftar affiliate baru harus masuk ke feed /activity untuk notifikasi aplikasi Android.');
        $this->assertSame('/affiliates', $aff['link']);
        $this->assertSame('affiliates.submissions.incoming', $aff['action']);
    }
}
