<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\ContentPlannerItem;
use App\Models\ContentPlannerVideo;
use App\Models\ContentPost;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\LiveSchedule;
use App\Models\LiveSession;
use App\Models\NotVideoImport;
use App\Models\SocialBroadcast;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\Agents\PostingBellService;
use App\Services\Not\NotGroupService;
use App\Services\Not\NotReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Grup NOT otomatis: Asisten Junso (terpadu untuk LIVE, konten, video baru & laporan) dan Masalah Teknis. */
class NotGroupsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    private User $editor;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow(Carbon::parse('2026-12-18 00:00:00', 'UTC')); // 07.00 WIB
        $this->owner = User::factory()->create(['role' => UserRole::Owner->value, 'is_active' => true]);
        $this->admin = User::factory()->create(['role' => UserRole::Administrator->value, 'is_active' => true]);
        $this->editor = User::factory()->create(['role' => UserRole::Karyawan->value, 'is_active' => true]);
        $this->editor->syncPermissions([Permission::ContentPlannerManage]);
        $this->staff = User::factory()->create(['role' => UserRole::Karyawan->value, 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sendVideo(DailyTask $room, User $from, string $text, string $name = 'hook-pagi.mp4', string $mime = 'video/mp4'): DailyTaskMessage
    {
        $path = "task-attachments/{$room->id}/".$name;
        Storage::disk('local')->put($path, str_repeat('v', 4096));

        return DailyTaskMessage::query()->create([
            'daily_task_id' => $room->id,
            'user_id' => $from->id,
            'message' => $text,
            'message_type' => 'feedback',
            'attachment_path' => $path,
            'attachment_name' => $name,
            'attachment_mime' => $mime,
            'attachment_size' => 4096,
        ]);
    }

    public function test_dua_grup_dibuat_sekali_dengan_anggota_sesuai_peran_dan_tidak_bisa_dihapus(): void
    {
        $groups = app(NotGroupService::class);
        $groups->ensure();
        $groups->ensure();

        $this->assertSame(2, DailyTask::query()->where('room_kind', DailyTask::KIND_GROUP)->count());
        $daily = $groups->room(NotGroupService::DAILY);
        $this->assertSame('Asisten Junso', $daily->title);
        $this->assertSame($daily->id, DailyTask::query()->where('room_kind', DailyTask::KIND_GROUP)->min('id'), 'Asisten Junso dibuat paling awal.');
        $this->assertTrue($daily->isVisibleTo($this->staff));

        // Alias lama CONTENT & VIDEO kini langsung mengarah ke Asisten Junso tanpa membuat grup terpisah.
        $this->assertSame($daily->id, $groups->room(NotGroupService::CONTENT)->id);
        $this->assertSame($daily->id, $groups->room(NotGroupService::VIDEO)->id);

        $it = $groups->room(NotGroupService::IT);
        $this->assertSame('Masalah Teknis', $it->title);
        $this->assertTrue($it->is_private);

        $this->assertTrue($it->isVisibleTo($this->admin));
        $this->assertTrue($it->isVisibleTo($this->owner));
        $this->assertTrue($it->isVisibleTo($this->editor));
        $this->assertTrue($it->isVisibleTo($this->staff));

        $this->actingAs($this->admin)->delete("/update-tim/groups/{$daily->id}")->assertStatus(422);
        $this->assertNotNull(DailyTask::query()->find($daily->id));
    }

    public function test_grup_lama_laporan_konten_dan_konten_video_otomatis_digabungkan_ke_asisten_junso(): void
    {
        $groups = app(NotGroupService::class);
        $groups->ensure();
        $daily = $groups->room(NotGroupService::DAILY);

        // Simulasikan database lama yang masih punya ruang terpisah "Laporan Konten dan Live" & "Konten Video Baru".
        $today = now('Asia/Jakarta')->toDateString();
        $legacyContent = DailyTask::query()->create([
            'created_by' => $this->owner->id,
            'is_private' => true,
            'is_system_room' => false,
            'room_kind' => DailyTask::KIND_GROUP,
            'title' => 'Laporan Konten dan Live',
            'category' => 'operasional',
            'priority' => 'normal',
            'status' => 'in_progress',
            'task_date' => $today,
            'start_date' => $today,
            'end_date' => $today,
        ]);
        $legacyVideo = DailyTask::query()->create([
            'created_by' => $this->owner->id,
            'is_private' => true,
            'is_system_room' => false,
            'room_kind' => DailyTask::KIND_GROUP,
            'title' => 'Konten Video Baru',
            'category' => 'operasional',
            'priority' => 'normal',
            'status' => 'in_progress',
            'task_date' => $today,
            'start_date' => $today,
            'end_date' => $today,
        ]);
        \App\Models\CrmSetting::set('not_group_konten_live', (string) $legacyContent->id);
        \App\Models\CrmSetting::set('not_group_konten_video', (string) $legacyVideo->id);
        \App\Models\CrmSetting::set('not_group_merged_content_video_into_daily_v1', '');

        $groups->post($legacyContent, 'Kabar lama dari Laporan Konten dan Live');
        $groups->post($legacyVideo, 'Kabar lama dari Konten Video Baru');

        $groups->ensure();

        $this->assertNull(DailyTask::query()->find($legacyContent->id));
        $this->assertNull(DailyTask::query()->find($legacyVideo->id));
        $this->assertSame(2, DailyTask::query()->where('room_kind', DailyTask::KIND_GROUP)->count());

        $mergedMsgs = DailyTaskMessage::query()->where('daily_task_id', $daily->id)->pluck('message');
        $this->assertTrue($mergedMsgs->contains('Kabar lama dari Laporan Konten dan Live'));
        $this->assertTrue($mergedMsgs->contains('Kabar lama dari Konten Video Baru'));
    }

    public function test_laporan_harian_selalu_paling_atas_daftar_not(): void
    {
        $groups = app(NotGroupService::class);
        $groups->ensure();
        $daily = $groups->room(NotGroupService::DAILY);
        $it = $groups->room(NotGroupService::IT);
        Carbon::setTestNow(Carbon::parse('2026-12-18 02:00:00', 'UTC'));
        $groups->post($it, 'Kabar IT terbaru');

        $tasks = $this->actingAs($this->owner)->get('/tasks?mode=chat')->assertOk()->viewData('page')['props']['tasks'];
        $this->assertSame($daily->id, $tasks[0]['id']);
        $groupsList = $this->actingAs($this->owner)->get('/update-tim')->assertOk()->viewData('page')['props']['groups'];
        $this->assertSame([$daily->id, $it->id], array_slice(array_column($groupsList, 'id'), 0, 2));
    }

    public function test_video_di_grup_menjadi_draf_content_planner_dan_link_tayang_masuk_laporan_konten(): void
    {
        $groups = app(NotGroupService::class);
        $groups->ensure();
        $room = $groups->room(NotGroupService::VIDEO);

        $msg = $this->sendVideo($room, $this->editor, "Hook pagi 30 detik\nPakai Face Wash");
        $this->sendVideo($room, $this->editor, '', 'rekaman.avi', 'video/x-msvideo');

        $this->assertSame(2, $groups->importVideos());
        $this->assertSame(0, $groups->importVideos(), 'Tiap video hanya diproses sekali.');

        $item = ContentPlannerItem::query()->sole();
        $this->assertSame('Hook pagi 30 detik', $item->title);
        $this->assertNull($item->approval_status, 'Draf tetap menunggu APPROVED.');
        $this->assertSame($this->editor->id, $item->created_by);
        $video = ContentPlannerVideo::query()->where('content_planner_item_id', $item->id)->sole();
        $this->assertTrue(Storage::disk('local')->exists($video->path));
        $this->assertTrue(Storage::disk('local')->exists($msg->attachment_path), 'Video di chat tidak ikut terhapus.');

        $notes = DailyTaskMessage::query()->where('daily_task_id', $room->id)->where('message_type', 'status_update')->pluck('message');
        $this->assertTrue($notes->contains(fn ($m) => str_contains($m, 'masuk Content Planner sebagai draf')));
        $this->assertTrue($notes->contains(fn ($m) => str_contains($m, 'format harus MP4, MOV, atau WebM')));
        $this->assertSame(1, NotVideoImport::query()->where('status', NotVideoImport::FAILED)->count());

        SocialPost::query()->create([
            'content_planner_item_id' => $item->id,
            'platform' => SocialPost::TIKTOK,
            'scheduled_at' => now()->subMinutes(5),
            'caption' => 'Caption',
            'status' => SocialPost::PUBLISHED,
            'published_at' => now(),
            'post_url' => 'https://www.tiktok.com/@junso/video/1',
        ]);
        SocialPost::query()->create([
            'content_planner_item_id' => $item->id,
            'platform' => SocialPost::INSTAGRAM,
            'scheduled_at' => now()->subMinutes(5),
            'caption' => 'Caption',
            'status' => SocialPost::PUBLISHED,
            'published_at' => now(),
            'post_url' => 'https://www.instagram.com/reel/abc',
        ]);
        app(PostingBellService::class)->scan();
        app(NotReportService::class)->contentFeed();

        $feed = DailyTaskMessage::query()->where('daily_task_id', $groups->room(NotGroupService::DAILY)->id)
            ->where('message', 'like', '%Konten Baru Tayang%')
            ->pluck('message');
        $this->assertCount(1, $feed, 'TikTok dari mesin posting tidak dikirim dua kali; TikTok masuk lewat sinkron Konten TikTok.');
        $this->assertStringContainsString('Konten Baru Tayang · Instagram', $feed[0]);
        $this->assertStringContainsString('https://www.instagram.com/reel/abc', $feed[0]);
        $this->assertStringContainsString('video dari draf NOT', $feed[0]);
    }

    public function test_link_konten_tiktok_dan_live_masuk_sekali_dan_data_lama_tidak_dikirim(): void
    {
        $groups = app(NotGroupService::class);
        ContentPost::query()->create(['platform' => 'tiktok', 'title' => 'Video lama', 'url' => 'https://www.tiktok.com/@junso/video/lama', 'posted_at' => now()->subDays(5)]);
        $groups->ensure();
        $room = $groups->room(NotGroupService::DAILY);

        Carbon::setTestNow(now()->addHour());
        ContentPost::query()->create(['platform' => 'tiktok', 'title' => 'Cara pakai Face Wash', 'url' => 'https://www.tiktok.com/@junso/video/2', 'posted_at' => now()->subMinutes(3)]);
        $live = LiveSession::query()->create(['platform' => 'tiktok', 'host_name' => 'Host A', 'title' => 'Promo Akhir Tahun', 'live_url' => 'https://www.tiktok.com/@junso/live', 'started_at' => now()->subMinutes(10), 'is_live' => true]);

        $reports = app(NotReportService::class);
        $this->assertSame(2, $reports->contentFeed());
        $this->assertSame(0, $reports->contentFeed());

        $live->forceFill(['is_live' => false, 'ended_at' => now()->addMinutes(80), 'viewers_total' => 1520, 'peak_viewers' => 210, 'likes_count' => 3400, 'new_followers' => 37])->save();
        Carbon::setTestNow(now()->addMinutes(81));
        $this->assertSame(1, $reports->contentFeed());

        $msgs = DailyTaskMessage::query()->where('daily_task_id', $room->id)->orderBy('id')->pluck('message');
        $this->assertCount(3, $msgs);
        $this->assertStringContainsString('LIVE Dimulai · TikTok', $msgs[0]);
        $this->assertStringContainsString('https://www.tiktok.com/@junso/live', $msgs[0]);
        $this->assertStringContainsString('https://www.tiktok.com/@junso/video/2', $msgs[1]);
        $this->assertStringContainsString('LIVE Selesai · TikTok', $msgs[2]);
        $this->assertStringContainsString('Durasi 1 jam 30 menit', $msgs[2]);
        $this->assertStringContainsString('Penonton 1.520 (puncak 210)', $msgs[2]);
        $this->assertFalse($msgs->contains(fn ($m) => str_contains($m, 'video/lama')), 'Konten sebelum grup dibuat tidak dikirim.');
    }

    public function test_draf_tiktok_dan_upload_gagal_serta_video_baru_masuk_asisten_junso(): void
    {
        $groups = app(NotGroupService::class);
        $groups->ensure();
        $room = $groups->room(NotGroupService::DAILY);
        Carbon::setTestNow(now()->addHour());

        SocialBroadcast::query()->create([
            'kind' => SocialBroadcast::KIND_CONTENT, 'format' => SocialBroadcast::DRAF, 'platform' => 'tiktok', 'title' => 'Promo Face Wash',
            'images' => ['social-broadcasts/videos/202612/a.mp4'], 'scheduled_at' => now()->subMinutes(5), 'status' => SocialBroadcast::PUBLISHED, 'published_at' => now(),
        ]);
        $failed = SocialBroadcast::query()->create([
            'kind' => SocialBroadcast::KIND_CONTENT, 'format' => SocialBroadcast::STORY, 'platform' => 'instagram', 'title' => 'Story Serum',
            'images' => ['social-broadcasts/videos/202612/b.mp4'], 'scheduled_at' => now()->subMinutes(5), 'status' => SocialBroadcast::FAILED,
            'attempts' => 1, 'last_error' => 'Durasi video lebih dari 60 detik',
        ]);
        $plannerItem = ContentPlannerItem::query()->create([
            'title' => 'Video Hook Pagi Baru',
            'platforms' => ['TikTok', 'Instagram'],
            'content_type' => 'REEL',
            'status' => 'SCHEDULED',
            'post_date' => now('Asia/Jakarta')->toDateString(),
            'creator_name' => $this->editor->name,
            'created_by' => $this->editor->id,
        ]);
        ContentPlannerVideo::query()->create([
            'content_planner_item_id' => $plannerItem->id,
            'path' => 'social-videos/1/demo.mp4',
            'original_name' => 'demo-hook.mp4',
            'mime' => 'video/mp4',
            'size' => 2048,
            'uploaded_by' => $this->editor->id,
        ]);

        $reports = app(NotReportService::class);
        $this->assertSame(3, $reports->contentFeed());
        $this->assertSame(0, $reports->contentFeed(), 'Kabar yang sama tidak dikirim dua kali.');

        $failed->forceFill(['attempts' => 2])->save();
        $this->assertSame(1, $reports->contentFeed(), 'Percobaan ulang yang gagal lagi dikabarkan lagi.');

        $msgs = DailyTaskMessage::query()->where('daily_task_id', $room->id)->orderBy('id')->pluck('message');
        $this->assertStringContainsString('Draf Konten Siap di TikTok', $msgs[0]);
        $this->assertStringContainsString('Promo Face Wash', $msgs[0]);
        $this->assertStringContainsString('Gagal tayang di Instagram: "Story Serum". Alasan: Durasi video lebih dari 60 detik.', $msgs[1]);
        $this->assertStringContainsString('Upload Konten', $msgs[1]);
        $this->assertStringContainsString('Konten Video Baru · Content Planner', $msgs[2]);
        $this->assertStringContainsString('Video Hook Pagi Baru', $msgs[2]);
    }

    public function test_laporan_harian_junso_tanpa_omzet_bila_ada_karyawan(): void
    {
        $groups = app(NotGroupService::class);
        $groups->ensure();
        $room = $groups->room(NotGroupService::DAILY);
        LiveSession::query()->create(['platform' => 'tiktok', 'host_name' => 'Host A', 'started_at' => now()->subHours(20), 'ended_at' => now()->subHours(18), 'viewers_total' => 800, 'peak_viewers' => 90]);
        LiveSchedule::query()->create(['platform' => 'tiktok', 'host_name' => 'Host B', 'scheduled_at' => now()->addHours(12), 'planned_minutes' => 60, 'status' => 'scheduled']);

        $reports = app(NotReportService::class);
        $this->artisan('crm:not-groups --daily')->assertSuccessful();
        $this->assertFalse($reports->sendDaily());

        $text = (string) DailyTaskMessage::query()->where('daily_task_id', $room->id)->value('message');
        foreach (['Laporan Harian Junso', 'Penjualan', 'Terlaris', 'Stok', 'LIVE: 1 sesi, total 2 jam 0 menit, penonton 800', 'Konten', 'QC', 'Affiliate', 'Tugas NOT terlambat', 'Hari ini: 1 LIVE, 19.00 Host B'] as $part) {
            $this->assertStringContainsString($part, $text);
        }
        $this->assertStringNotContainsString('Omzet Rp', $text);
        $this->assertStringContainsString('Omzet tidak ditampilkan', $text);

        // Bila anggotanya hanya Owner, omzet ditampilkan.
        $room->recipients()->sync([]);
        $this->assertStringContainsString('Omzet Rp0', $reports->daily($room->refresh()));
    }

    public function test_laporan_it_mingguan_tidak_spam_ke_grup_masalah_teknis(): void
    {
        $groups = app(NotGroupService::class);
        $groups->ensure();
        $reports = app(NotReportService::class);

        $this->artisan('crm:not-groups --weekly')->assertSuccessful();
        $this->assertFalse($reports->sendWeeklyIt());
        $this->assertSame(0, DailyTaskMessage::query()->where('daily_task_id', $groups->room(NotGroupService::IT)->id)->count());

        // Helper diagnostik tetap menghasilkan ringkasan lengkap bila dipanggil Admin secara internal.
        $text = $reports->weeklyIt();
        foreach (['Laporan Masalah Teknis Mingguan', 'Backup: ada di', 'Sinkron gagal', 'minggu lalu', 'Posting gagal', 'Antrean gagal', 'Error di log', 'Ruang disk', 'Token koneksi', 'Gangguan sistem terbuka', 'Kesimpulan'] as $part) {
            $this->assertStringContainsString($part, $text);
        }
    }

    public function test_laporan_maintenance_it_tidak_spam_ke_grup_masalah_teknis(): void
    {
        $groups = app(NotGroupService::class);
        $groups->ensure();
        $room = $groups->room(NotGroupService::IT);

        $this->artisan('crm:not-groups --report')->assertSuccessful();
        $this->assertFalse($groups->sendItReport());
        $this->assertFalse($groups->sendItReport(true));
        $this->assertSame(0, DailyTaskMessage::query()->where('daily_task_id', $room->id)->count());

        $diag = $groups->itReport();
        $this->assertStringContainsString('Laporan Masalah Teknis & Kesehatan Sistem', $diag);
        foreach (['Backup', 'Koneksi API', 'Gangguan sistem terbuka', 'Sinkron gagal', 'Posting gagal', 'Antrean gagal', 'Ruang disk', 'Error di log', 'Kesimpulan'] as $part) {
            $this->assertStringContainsString($part, $diag);
        }
    }

    public function test_bot_harian_mengirim_link_live_konten_baru_aktivitas_dan_rekap_sore_di_laporan_harian(): void
    {
        $groups = app(NotGroupService::class);
        $groups->ensure();
        $daily = $groups->room(NotGroupService::DAILY);
        Carbon::setTestNow(now()->addHour());

        // Simulasikan LIVE dimulai, konten TikTok baru tayang, peringatan stok, dan pendaftar affiliate baru.
        $live = LiveSession::query()->create([
            'platform' => 'tiktok',
            'host_name' => 'Host Neneng',
            'title' => 'Flash Sale Acne Care',
            'live_url' => 'https://www.tiktok.com/@junso/live/999',
            'started_at' => now()->subMinutes(5),
            'is_live' => true,
        ]);
        ContentPost::query()->create([
            'platform' => 'tiktok',
            'title' => 'Tips Wajah Cerah 2 Menit',
            'url' => 'https://www.tiktok.com/@junso/video/777',
            'posted_at' => now()->subMinutes(2),
        ]);
        \App\Models\SystemAlert::query()->create([
            'code' => 'stock.low.TEST1',
            'severity' => 'warning',
            'status' => 'open',
            'title' => 'Stok Acne Spot 20g tersisa 3 pcs',
            'message' => 'Segera restock gudang utama.',
            'first_occurred_at' => now(),
            'last_occurred_at' => now(),
        ]);

        $reports = app(NotReportService::class);
        $this->assertSame(3, $reports->dailyLiveFeed());
        $this->assertSame(0, $reports->dailyLiveFeed(), 'Bot Harian tidak mengirim duplikat.');

        // LIVE selesai -> kirim ringkasan LIVE + link.
        $live->forceFill([
            'is_live' => false,
            'ended_at' => now()->addMinutes(45),
            'viewers_total' => 950,
            'peak_viewers' => 140,
            'likes_count' => 2100,
            'new_followers' => 24,
        ])->save();
        Carbon::setTestNow(now()->addMinutes(46));
        $this->assertSame(1, $reports->dailyLiveFeed());

        // Rekap sore jam 18.00 WIB via --evening (sekali per hari).
        $this->artisan('crm:not-groups --evening')->assertSuccessful();
        $this->assertFalse($reports->sendEvening());

        $msgs = DailyTaskMessage::query()->where('daily_task_id', $daily->id)->orderBy('id')->pluck('message');
        $this->assertCount(5, $msgs);
        $this->assertStringContainsString('LIVE Dimulai · TikTok', $msgs[0]);
        $this->assertStringContainsString('https://www.tiktok.com/@junso/live/999', $msgs[0]);
        $this->assertStringContainsString('Konten Baru Tayang · TikTok', $msgs[1]);
        $this->assertStringContainsString('https://www.tiktok.com/@junso/video/777', $msgs[1]);
        $this->assertStringContainsString('Aktivitas Stok Kritis', $msgs[2]);
        $this->assertStringContainsString('LIVE Selesai · TikTok', $msgs[3]);
        $this->assertStringContainsString('Rekap Aktivitas Hari Ini', $msgs[4]);

        // Tampil di UI sebagai "Asisten Junso" (is_bot = true), bukan atas nama Owner.
        $tasks = $this->actingAs($this->staff)->get('/tasks?mode=chat')->assertOk()->viewData('page')['props']['tasks'];
        $dailyPayload = collect($tasks)->firstWhere('id', $daily->id);
        $this->assertNotNull($dailyPayload);
        $this->assertTrue((bool) $dailyPayload['is_assistant_room']);
        $this->assertTrue((bool) $dailyPayload['messages'][0]['is_bot']);
        $this->assertSame('Asisten Junso', $dailyPayload['messages'][0]['sender_name']);
        $this->assertFalse((bool) $dailyPayload['messages'][0]['is_mine']);

        // Owner juga menerima unread_count, live-pulse, dan notifikasi lonceng Web/Android untuk LIVE & konten video!
        $ownerTasks = $this->actingAs($this->owner)->get('/tasks?mode=chat')->assertOk()->viewData('page')['props']['tasks'];
        $ownerDaily = collect($ownerTasks)->firstWhere('id', $daily->id);
        $this->assertGreaterThanOrEqual(5, $ownerDaily['unread_count']);

        $ownerPulse = $this->actingAs($this->owner)->getJson('/update-tim/live-pulse')->assertOk()->json();
        $this->assertGreaterThan(0, $ownerPulse['other_latest_msg_id']);

        $ownerFeed = app(\App\Services\ActivityService::class)->feedFor($this->owner, 10)['items'];
        $actions = array_column($ownerFeed, 'action');
        $this->assertContains('not.assistant.live_start', $actions);
        $this->assertContains('not.assistant.live_end', $actions);
        $this->assertContains('not.assistant.content', $actions);
        $liveNotif = collect($ownerFeed)->firstWhere('action', 'not.assistant.live_start');
        $this->assertSame('NOT', $liveNotif['module']);
        $this->assertSame('Asisten Junso', $liveNotif['actor']);
        $this->assertStringContainsString("/tasks?task={$daily->id}&msg=", (string) $liveNotif['link']);
    }

    public function test_grup_masalah_teknis_khusus_chat_admin_owner_karyawan_dengan_avatar_khusus(): void
    {
        $groups = app(NotGroupService::class);
        $groups->ensure();
        $techRoom = $groups->room(NotGroupService::IT);
        $this->assertNotNull($techRoom);

        // Simulasikan database lama: nama masih "Maintenance IT Harian", anggota hanya Admin+Owner,
        // ada pesan bot lama (status_update) DAN ada pesan chat manusia dari Karyawan.
        $techRoom->forceFill(['title' => 'Maintenance IT Harian'])->save();
        $techRoom->recipients()->sync([$this->owner->id]);
        DailyTaskMessage::query()->create([
            'daily_task_id' => $techRoom->id,
            'user_id' => $this->admin->id,
            'message' => 'Sinkronisasi Gagal · cURL error 28',
            'message_type' => 'status_update',
        ]);
        DailyTaskMessage::query()->create([
            'daily_task_id' => $techRoom->id,
            'user_id' => $this->staff->id,
            'message' => 'Mas Admin IT, tombol cetak resi agak lambat hari ini',
            'message_type' => 'feedback',
        ]);
        \App\Models\CrmSetting::set('not_group_it_migrated_masalah_teknis', '');
        \App\Models\CrmSetting::set('not_group_it_human_only_v1', '');
        $this->assertFalse($techRoom->fresh()->isVisibleTo($this->staff));

        // Jalankan ensure() -> upgrade ke "Masalah Teknis", masukkan seluruh tim aktif, bersihkan bot spam, pertahankan chat manusia.
        $groups->ensure();
        $techRoom->refresh();
        $this->assertSame('Masalah Teknis', $techRoom->title);
        $this->assertTrue($techRoom->isVisibleTo($this->admin));
        $this->assertTrue($techRoom->isVisibleTo($this->owner));
        $this->assertTrue($techRoom->isVisibleTo($this->editor));
        $this->assertTrue($techRoom->isVisibleTo($this->staff));
        $this->assertSame(2, DailyTask::query()->where('room_kind', DailyTask::KIND_GROUP)->count());

        $remaining = DailyTaskMessage::query()->where('daily_task_id', $techRoom->id)->pluck('message');
        $this->assertCount(1, $remaining);
        $this->assertStringContainsString('tombol cetak resi agak lambat', $remaining[0]);

        // User baru otomatis masuk Laporan Harian Junso & Masalah Teknis.
        $newStaff = User::factory()->create(['role' => UserRole::Karyawan->value, 'is_active' => true]);
        $groups->enrollUser($newStaff);
        $this->assertTrue($techRoom->fresh()->isVisibleTo($newStaff));
        $this->assertTrue($groups->room(NotGroupService::DAILY)->fresh()->isVisibleTo($newStaff));

        // Bot otomatis tidak mengirim pesan spam error ke Masalah Teknis.
        $this->assertSame(0, app(NotReportService::class)->technicalFeed());

        // Verifikasi ikon profil berbeda tiap grup (all_team vs daily_assistant vs tech_support).
        $page = $this->actingAs($this->staff)->get('/tasks?mode=chat')->assertOk()->viewData('page')['props'];
        $this->assertSame('all_team', $page['globalRoom']['room_avatar_type']);
        $dailyPayload = collect($page['tasks'])->firstWhere('id', $groups->room(NotGroupService::DAILY)->id);
        $techPayload = collect($page['tasks'])->firstWhere('id', $techRoom->id);
        $this->assertSame('daily_assistant', $dailyPayload['room_avatar_type']);
        $this->assertTrue((bool) $dailyPayload['is_assistant_room']);
        $this->assertSame('tech_support', $techPayload['room_avatar_type']);
        $this->assertFalse((bool) $techPayload['is_assistant_room']);
        $this->assertFalse((bool) $techPayload['messages'][0]['is_bot']);
    }

    public function test_rename_grup_dan_laporan_asisten_ai_serta_masalah_teknis_di_minggu_ini_dan_ringkasan(): void
    {
        // 1. Auto-rename ruang global lama -> "Grup Junso" dan grup harian lama -> "Asisten AI".
        $global = DailyTask::ensureGlobalRoom();
        $this->assertNotNull($global);
        $global->forceFill(['title' => 'Chat Semua Orang · Update Terbaru'])->saveQuietly();
        $this->assertSame('Grup Junso', DailyTask::ensureGlobalRoom()->title);

        $groups = app(NotGroupService::class);
        $groups->ensure();
        $daily = $groups->room(NotGroupService::DAILY);
        $tech = $groups->room(NotGroupService::IT);
        $daily->forceFill(['title' => 'Laporan Harian Junso'])->saveQuietly();
        \App\Models\CrmSetting::set('not_group_daily_renamed_asisten_junso_v1', '');
        $groups->ensure();
        $this->assertSame('Asisten Junso', $daily->fresh()->title);

        // 2. Buat chat personal biasa (tanpa jadwal khusus), laporan Asisten AI, dan laporan Masalah Teknis minggu ini.
        $direct = DailyTask::findOrCreateDirectRoom($this->owner, $this->staff);
        DailyTaskMessage::query()->create([
            'daily_task_id' => $direct->id,
            'user_id' => $this->staff->id,
            'message' => 'test chat biasa',
            'message_type' => 'feedback',
        ]);

        $groups->post($daily, "Laporan Harian Junso, Kamis, 17 Desember 2026\n1. Penjualan: 5 pesanan lunas.");
        DailyTaskMessage::query()->create([
            'daily_task_id' => $tech->id,
            'user_id' => $this->staff->id,
            'message' => 'Printer resi di gudang tidak merespons',
            'message_type' => 'feedback',
        ]);

        // 3. Halaman Minggu Ini: grup & chat personal biasa TIDAK masuk daftar jadwal tugas,
        //    namun laporan Asisten AI dan Masalah Teknis tersedia di payload schedule.
        $weekPage = $this->actingAs($this->staff)->get('/tasks?mode=week')->assertOk()->viewData('page')['props'];
        $schedule = $weekPage['schedule'];
        $this->assertCount(0, $schedule['items'], 'Grup dan chat personal biasa tidak boleh menjadi kartu tugas terlambat.');
        $this->assertSame($daily->id, $schedule['assistant_room_id']);
        $this->assertSame($tech->id, $schedule['technical_room_id']);
        $this->assertCount(1, $schedule['assistant_reports']);
        $this->assertStringContainsString('Laporan Harian Junso', $schedule['assistant_reports'][0]['body']);
        $this->assertCount(1, $schedule['technical_issues']);
        $this->assertStringContainsString('Printer resi di gudang', $schedule['technical_issues'][0]['message']);

        // 3b. Halaman Timeline (14 hari) juga menerima laporan Asisten Junso & Masalah Teknis dan bebas grup/chat personal.
        $timelineSchedule = $this->actingAs($this->staff)->get('/tasks?mode=timeline&span=14')->assertOk()->viewData('page')['props']['schedule'];
        $this->assertCount(0, $timelineSchedule['items']);
        $this->assertCount(1, $timelineSchedule['assistant_reports']);
        $this->assertCount(1, $timelineSchedule['technical_issues']);

        // 4. Laporan Mingguan (WeeklyRecapService) juga memuat Asisten AI & Masalah Teknis untuk minggu berjalan.
        $weekStart = Carbon::now('Asia/Jakarta')->startOfWeek(Carbon::MONDAY)->startOfDay();
        $recap = app(\App\Services\WeeklyRecapService::class)->generate($weekStart, true);
        $this->assertSame(1, $recap->facts['totals']['assistant_reports']);
        $this->assertSame(1, $recap->facts['totals']['technical_issues']);
        $this->assertCount(1, $recap->facts['assistant_reports']);
        $this->assertCount(1, $recap->facts['technical_issues']);
        $this->assertStringContainsString('Asisten Junso', $recap->summary);
        $this->assertStringContainsString('Masalah Teknis', $recap->summary);

        // 5. Owner dapat regenerate ringkasan untuk minggu berjalan (scope=current).
        $this->actingAs($this->owner)
            ->post('/tasks/weekly-recap/regenerate', ['scope' => 'current'])
            ->assertRedirect("/tasks?recap={$recap->id}");
    }
}
