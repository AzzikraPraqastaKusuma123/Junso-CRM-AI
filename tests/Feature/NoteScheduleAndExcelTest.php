<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\ContentPlannerItem;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\LiveCrew;
use App\Models\LiveHostSlot;
use App\Models\LiveSchedule;
use App\Models\SocialBroadcast;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\VideoLinkService;
use App\Support\SpreadsheetReader;
use App\Support\XlsxWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;
use ZipArchive;

/**
 * NOT versi baru: tab Note, jadwal mulai-selesai untuk Minggu Ini dan
 * Timeline, link video pendek TikTok, serta ekspor dan impor Excel.
 */
class NoteScheduleAndExcelTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::query()->create(['name' => 'Owner', 'email' => 'owner@example.test', 'role' => UserRole::Owner, 'password' => 'Rahasia1234']);
        $this->staff = User::query()->create(['name' => 'Budi', 'email' => 'budi@example.test', 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234']);
    }

    private function task(array $attrs = []): DailyTask
    {
        return DailyTask::query()->create([
            'created_by' => $this->owner->id,
            'assigned_to' => $this->staff->id,
            'title' => 'Siapkan konten',
            'category' => 'konten_live',
            'priority' => 'normal',
            'status' => TaskStatus::Pending,
            'task_date' => now('Asia/Jakarta')->toDateString(),
            ...$attrs,
        ]);
    }

    public function test_task_gets_schedule_range_from_task_date(): void
    {
        $task = $this->task();

        $this->assertSame($task->task_date->toDateString(), $task->start_date->toDateString());
        $this->assertSame($task->task_date->toDateString(), $task->end_date->toDateString());
    }

    public function test_owner_creates_multi_day_task_and_it_appears_on_timeline(): void
    {
        $monday = now('Asia/Jakarta')->startOfWeek()->toDateString();
        $wednesday = now('Asia/Jakarta')->startOfWeek()->addDays(2)->toDateString();

        $this->actingAs($this->owner)->post('/tasks', [
            'description' => 'Materi Natal 3 hari',
            'assigned_to' => $this->staff->id,
            'start_date' => $monday,
            'end_date' => $wednesday,
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->staff)->get("/tasks?mode=timeline&from={$monday}&span=14")
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.mode', 'timeline')
                ->where('schedule.from', $monday)
                ->where('schedule.span', 14)
                ->has('schedule.items', 1)
                ->where('schedule.items.0.start_date', $monday)
                ->where('schedule.items.0.end_date', $wednesday)
                ->where('schedule.items.0.can_schedule', false));
    }

    public function test_end_date_before_start_is_rejected(): void
    {
        $this->actingAs($this->owner)->post('/tasks', [
            'description' => 'Salah tanggal',
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-08',
        ])->assertSessionHasErrors('end_date');
    }

    public function test_only_owner_or_creator_can_change_schedule(): void
    {
        $task = $this->task();

        $this->actingAs($this->staff)->patch("/tasks/{$task->id}/schedule", [
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-12',
        ])->assertForbidden();

        $this->actingAs($this->owner)->patch("/tasks/{$task->id}/schedule", [
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-12',
            'due_time' => '15:00',
        ])->assertSessionHasNoErrors();

        $task->refresh();
        $this->assertSame('2026-12-12', $task->end_date->toDateString());
        $this->assertSame('15:00', $task->due_time);
    }

    public function test_today_filter_includes_tasks_spanning_today(): void
    {
        $today = now('Asia/Jakarta');
        $this->task(['title' => 'Rentang', 'task_date' => $today->copy()->subDay()->toDateString(), 'start_date' => $today->copy()->subDay()->toDateString(), 'end_date' => $today->copy()->addDay()->toDateString()]);
        $this->task(['title' => 'Besok', 'task_date' => $today->copy()->addDays(2)->toDateString()]);

        $this->actingAs($this->owner)->get('/tasks?date=today')
            ->assertInertia(fn (Assert $page) => $page
                ->has('tasks', 1)
                ->where('tasks.0.title', 'Rentang'));
    }

    public function test_overdue_flag_for_unfinished_past_task(): void
    {
        $past = now('Asia/Jakarta')->subDays(3)->toDateString();
        $this->task(['task_date' => $past]);

        $this->actingAs($this->owner)->get('/tasks')
            ->assertInertia(fn (Assert $page) => $page->where('tasks.0.is_overdue', true));
    }

    public function test_staff_can_save_message_to_note_tab(): void
    {
        $task = $this->task();

        $this->actingAs($this->staff)->post("/tasks/{$task->id}/messages", [
            'message' => "Fahmi\n- tulis skrip\n- edit video",
            'is_daily_note' => true,
        ])->assertSessionHasNoErrors();

        $this->assertTrue((bool) DailyTaskMessage::query()->latest('id')->value('is_daily_note'));

        $this->actingAs($this->owner)->get('/tasks?view=notes')
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.view', 'notes')
                ->where('notesCount', 1)
                ->has('notes', 1)
                ->where('notes.0.sender_name', 'Budi')
                ->where('notes.0.task_id', $task->id));
    }

    public function test_note_toggle_limited_to_sender_or_owner(): void
    {
        $task = $this->task();
        $msg = DailyTaskMessage::query()->create([
            'daily_task_id' => $task->id,
            'user_id' => $this->owner->id,
            'message' => 'Arahan penting',
            'message_type' => 'reply',
            'is_daily_note' => true,
        ]);

        $this->actingAs($this->staff)->patch("/tasks/{$task->id}/messages/{$msg->id}/note")->assertForbidden();
        $this->actingAs($this->owner)->patch("/tasks/{$task->id}/messages/{$msg->id}/note");
        $this->assertFalse((bool) $msg->fresh()->is_daily_note);
    }

    public function test_archived_task_opened_from_note_still_loads(): void
    {
        $task = $this->task(['status' => TaskStatus::Completed, 'completed_at' => now()->subDays(20)]);

        $this->actingAs($this->owner)->get("/tasks?task={$task->id}")
            ->assertInertia(fn (Assert $page) => $page->where('tasks.0.id', $task->id));
    }

    public function test_short_tiktok_link_is_expanded_only_to_tiktok(): void
    {
        Http::fake([
            'https://vt.tiktok.com/ZSabc123/' => Http::response('', 301, ['Location' => 'https://www.tiktok.com/@junso.id/video/7412345678901234567?_r=1']),
            'https://vm.tiktok.com/ZSevil/' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest']),
        ]);

        $service = app(VideoLinkService::class);

        $this->assertSame(
            'Cek ini https://www.tiktok.com/@junso.id/video/7412345678901234567 ya',
            $service->expandShortLinks('Cek ini https://vt.tiktok.com/ZSabc123/ ya'),
        );
        $this->assertSame(
            'https://vm.tiktok.com/ZSevil/',
            $service->expandShortLinks('https://vm.tiktok.com/ZSevil/'),
        );
        // Link non-TikTok tidak pernah dipanggil.
        $this->assertSame('https://example.com/x', $service->expandShortLinks('https://example.com/x'));
        Http::assertSentCount(2);
    }

    public function test_xlsx_writer_and_reader_round_trip(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'xt');
        (new XlsxWriter('Uji'))
            ->header(['Kode', 'Nama', 'Stok', 'Harga'])
            ->row(['0812', '=HYPERLINK("x")', 12, 279000])
            ->row(['B-2', 'Krim & Serum', null, 1.5])
            ->save($path);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        $this->assertStringContainsString('<autoFilter ref="A1:D3"/>', $sheet);
        $this->assertStringNotContainsString('<f>', $sheet);

        $rows = SpreadsheetReader::xlsxRows($path);
        @unlink($path);

        $this->assertSame(['Kode', 'Nama', 'Stok', 'Harga'], $rows[0]);
        $this->assertSame(['0812', '=HYPERLINK("x")', '12', '279000'], $rows[1]);
        $this->assertSame(['B-2', 'Krim & Serum', '', '1.5'], $rows[2]);
    }

    public function test_reader_still_accepts_csv(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($path, "\xEF\xBB\xBFkode;nama\nA1;Sabun\n");
        $rows = SpreadsheetReader::rows(new UploadedFile($path, 'stok.csv', 'text/csv', null, true));
        @unlink($path);

        $this->assertSame([['kode', 'nama'], ['A1', 'Sabun']], $rows);
    }

    public function test_sales_report_downloads_as_excel(): void
    {
        $response = $this->actingAs($this->owner)->get('/reports/export?mode=orders');

        $response->assertOk();
        $this->assertStringContainsString('spreadsheetml', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('.xlsx', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_week_and_timeline_allow_schedule_input_and_time_only_for_owner_and_permitted_staff(): void
    {
        $monday = now('Asia/Jakarta')->startOfWeek()->toDateString();

        $planner = User::query()->create([
            'name' => 'Koordinator Jadwal',
            'email' => 'planner@example.test',
            'role' => UserRole::Karyawan,
            'password' => 'Rahasia1234',
        ]);
        $planner->syncPermissions([Permission::ScheduleManage], $this->owner);

        // Karyawan biasa tanpa izin schedule.manage hanya melihat (can_edit=false) dan ditolak input/edit.
        $this->actingAs($this->staff)->get("/tasks?mode=week&from={$monday}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.mode', 'week')
                ->where('schedule.can_edit', false));

        $this->actingAs($this->staff)->postJson('/tasks/schedule', [
            'title' => 'Jadwal Tanpa Izin',
            'start_date' => $monday,
            'end_date' => $monday,
            'start_time' => '09:00',
            'due_time' => '11:00',
        ])->assertForbidden()->assertJsonPath('permission', Permission::ScheduleManage->value);

        // Staf yang diberi izin Admin dapat input data jadwal + jam di Minggu Ini / Timeline.
        $this->actingAs($planner)->get("/tasks?mode=week&from={$monday}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('schedule.can_edit', true));

        // Jam selesai sebelum jam mulai di hari yang sama ditolak validasi.
        $this->actingAs($planner)->post('/tasks/schedule', [
            'title' => 'Jam Terbalik',
            'start_date' => $monday,
            'end_date' => $monday,
            'start_time' => '15:00',
            'due_time' => '10:00',
        ])->assertSessionHasErrors('due_time');

        $this->actingAs($planner)->post('/tasks/schedule', [
            'title' => 'Briefing Live Siang',
            'description' => 'Cek rundown & host',
            'start_date' => $monday,
            'end_date' => $monday,
            'start_time' => '10:00',
            'due_time' => '12:30',
            'category' => 'konten_live',
            'priority' => TaskPriority::Urgent->value,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $created = DailyTask::query()->where('title', 'Briefing Live Siang')->firstOrFail();
        $this->assertSame('10:00', $created->start_time);
        $this->assertSame('12:30', $created->due_time);
        $this->assertSame(TaskPriority::Urgent, $created->priority);

        // Staf berizin & Owner dapat melihat + mengedit jadwal & jam di Timeline maupun Minggu Ini.
        $this->actingAs($planner)->get("/tasks?mode=timeline&from={$monday}&span=7")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('schedule.can_edit', true)
                ->where('schedule.items.0.start_time', '10:00')
                ->where('schedule.items.0.due_time', '12:30')
                ->where('schedule.items.0.can_schedule', true));

        // Staf biasa tanpa izin tetap ditolak mengedit meskipun melihatnya di Timeline.
        $this->actingAs($this->staff)->patch("/tasks/{$created->id}/schedule", [
            'start_date' => $monday,
            'end_date' => $monday,
            'start_time' => '08:00',
            'due_time' => '09:00',
        ])->assertForbidden();

        // Staf berizin boleh memperbarui jadwal & jam.
        $this->actingAs($planner)->patch("/tasks/{$created->id}/schedule", [
            'start_date' => $monday,
            'end_date' => $monday,
            'start_time' => '13:00',
            'due_time' => '16:00',
            'title' => 'Briefing Live Sore',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $created->refresh();
        $this->assertSame('Briefing Live Sore', $created->title);
        $this->assertSame('13:00', $created->start_time);
        $this->assertSame('16:00', $created->due_time);
    }

    public function test_unified_weekly_and_timeline_payload_includes_live_content_and_meta_tiktok_uploads(): void
    {
        $monday = now('Asia/Jakarta')->startOfWeek();
        $mondayIso = $monday->toDateString();
        $tuesdayIso = $monday->copy()->addDay()->toDateString();
        $wednesdayIso = $monday->copy()->addDays(2)->toDateString();

        // 1. Jadwal LIVE (Host Slot aktif + slot istirahat yang harus diabaikan + LiveSchedule)
        $crew = LiveCrew::query()->create([
            'name' => 'Tasya',
            'role' => LiveCrew::ROLE_HOST,
            'is_active' => true,
        ]);
        LiveHostSlot::query()->create([
            'slot_date' => $mondayIso,
            'start_hour' => 19,
            'end_hour' => 22,
            'lane' => 'tiktok',
            'live_crew_id' => $crew->id,
            'location' => 'Studio 1',
            'created_by' => $this->owner->id,
        ]);
        LiveHostSlot::query()->create([
            'slot_date' => $mondayIso,
            'start_hour' => 12,
            'end_hour' => 13,
            'lane' => 'break',
            'live_crew_id' => $crew->id,
            'created_by' => $this->owner->id,
        ]);
        LiveSchedule::query()->create([
            'created_by' => $this->owner->id,
            'platform' => 'shopee',
            'host_name' => 'Nadia',
            'title' => 'Flash Sale Siang JUNSO',
            'scheduled_at' => $monday->copy()->setTime(14, 0)->utc(),
            'planned_minutes' => 90,
            'status' => 'scheduled',
        ]);

        // 2. Jadwal Konten (Content Planner multi-hari dari work_date ke post_date)
        $plannerItem = ContentPlannerItem::query()->create([
            'title' => 'Reels Toner Jerawat Pria',
            'creator_name' => 'RESTI',
            'work_date' => $mondayIso,
            'post_date' => $wednesdayIso,
            'post_time' => '18:30',
            'platforms' => ['INSTAGRAM', 'TIKTOK'],
            'content_type' => 'REEL',
            'status' => 'SCHEDULED',
            'approval_status' => 'APPROVED',
            'hook' => 'Muka berminyak baru 1 jam keluar rumah?',
            'created_by' => $this->owner->id,
        ]);

        // 3. Upload Konten Terjadwal Meta (Instagram) dan TikTok (SocialPost + SocialBroadcast)
        SocialPost::query()->create([
            'content_planner_item_id' => $plannerItem->id,
            'platform' => SocialPost::INSTAGRAM,
            'scheduled_at' => $monday->copy()->addDay()->setTime(19, 0)->utc(),
            'caption' => 'Reels baru JUNSO!',
            'status' => SocialPost::SCHEDULED,
            'created_by' => $this->owner->id,
        ]);
        SocialBroadcast::query()->create([
            'kind' => SocialBroadcast::KIND_CONTENT,
            'format' => SocialBroadcast::DRAF,
            'platform' => SocialPost::TIKTOK,
            'title' => 'Draf TikTok Face Wash',
            'caption' => 'Cek keranjang kuning',
            'scheduled_at' => $monday->copy()->addDay()->setTime(11, 30)->utc(),
            'status' => SocialBroadcast::PUBLISHED,
            'post_url' => 'https://www.tiktok.com/@junso/video/999',
            'created_by' => $this->owner->id,
        ]);
        SocialBroadcast::query()->create([
            'kind' => SocialBroadcast::KIND_CONTENT,
            'format' => SocialBroadcast::STORY,
            'platform' => SocialPost::FACEBOOK,
            'title' => 'Story Dibatalkan',
            'scheduled_at' => $monday->copy()->addDay()->setTime(10, 0)->utc(),
            'status' => SocialBroadcast::CANCELLED,
            'created_by' => $this->owner->id,
        ]);

        // Mode week (gabung) mendukung span 14 hari agar bagian Timeline bisa 2 minggu sekaligus.
        $this->actingAs($this->staff)->get("/tasks?mode=week&from={$mondayIso}&span=14")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.mode', 'week')
                ->where('schedule.span', 14)
                ->has('schedule.live_schedules', 2)
                ->where('schedule.live_schedules.0.host_name', 'Nadia')
                ->where('schedule.live_schedules.0.start_time', '14:00')
                ->where('schedule.live_schedules.1.host_name', 'Tasya')
                ->where('schedule.live_schedules.1.start_time', '19:00')
                ->has('schedule.content_plans', 1)
                ->where('schedule.content_plans.0.title', 'Reels Toner Jerawat Pria')
                ->where('schedule.content_plans.0.start_date', $mondayIso)
                ->where('schedule.content_plans.0.end_date', $wednesdayIso)
                ->has('schedule.upload_schedules', 2)
                ->where('schedule.upload_schedules.0.platform', 'tiktok')
                ->where('schedule.upload_schedules.0.date_wib', $tuesdayIso)
                ->where('schedule.upload_schedules.0.time_wib', '11:30')
                ->where('schedule.upload_schedules.1.platform', 'instagram')
                ->where('schedule.upload_schedules.1.time_wib', '19:00'));
    }
}
