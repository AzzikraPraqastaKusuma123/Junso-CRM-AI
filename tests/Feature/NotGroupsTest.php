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

/** Grup NOT otomatis: Konten Video Baru dan Maintenance IT Harian. */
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

        $this->assertSame(4, DailyTask::query()->where('room_kind', DailyTask::KIND_GROUP)->count());
        $daily = $groups->room(NotGroupService::DAILY);
        $this->assertSame('Laporan Harian Junso', $daily->title);
        $this->assertSame($daily->id, DailyTask::query()->where('room_kind', DailyTask::KIND_GROUP)->min('id'), 'Laporan Harian Junso dibuat paling awal.');
        $this->assertTrue($daily->isVisibleTo($this->staff));
        $content = $groups->room(NotGroupService::CONTENT);
        $this->assertTrue($content->isVisibleTo($this->editor));
        $this->assertFalse($content->isVisibleTo($this->staff));
        $video = $groups->room(NotGroupService::VIDEO);
        $it = $groups->room(NotGroupService::IT);
        $this->assertSame('Konten Video Baru', $video->title);
        $this->assertTrue($video->is_private);

        $this->assertTrue($video->isVisibleTo($this->owner));
        $this->assertTrue($video->isVisibleTo($this->editor));
        $this->assertFalse($video->isVisibleTo($this->staff));
        $this->assertTrue($it->isVisibleTo($this->admin));
        $this->assertTrue($it->isVisibleTo($this->owner));
        $this->assertFalse($it->isVisibleTo($this->editor));

        $this->actingAs($this->admin)->delete("/update-tim/groups/{$video->id}")->assertStatus(422);
        $this->assertNotNull(DailyTask::query()->find($video->id));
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

        $feed = DailyTaskMessage::query()->where('daily_task_id', $groups->room(NotGroupService::CONTENT)->id)->pluck('message');
        $this->assertCount(1, $feed, 'TikTok dari mesin posting tidak dikirim dua kali; TikTok masuk lewat sinkron Konten TikTok.');
        $this->assertStringContainsString('Konten baru tayang di Instagram', $feed[0]);
        $this->assertStringContainsString('https://www.instagram.com/reel/abc', $feed[0]);
        $this->assertStringContainsString('Video dari grup Konten Video Baru', $feed[0]);
        $this->assertSame(0, DailyTaskMessage::query()->where('daily_task_id', $room->id)->where('message', 'like', '%tayang di%')->count());
    }

    public function test_link_konten_tiktok_dan_live_masuk_sekali_dan_data_lama_tidak_dikirim(): void
    {
        $groups = app(NotGroupService::class);
        ContentPost::query()->create(['platform' => 'tiktok', 'title' => 'Video lama', 'url' => 'https://www.tiktok.com/@junso/video/lama', 'posted_at' => now()->subDays(5)]);
        $groups->ensure();
        $room = $groups->room(NotGroupService::CONTENT);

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
        $this->assertStringContainsString('https://www.tiktok.com/@junso/video/2', $msgs[0]);
        $this->assertStringContainsString('LIVE dimulai di TikTok', $msgs[1]);
        $this->assertStringContainsString('https://www.tiktok.com/@junso/live', $msgs[1]);
        $this->assertStringContainsString('LIVE selesai', $msgs[2]);
        $this->assertStringContainsString('Durasi 1 jam 30 menit, penonton 1.520, puncak 210', $msgs[2]);
        $this->assertFalse($msgs->contains(fn ($m) => str_contains($m, 'video/lama')), 'Konten sebelum grup dibuat tidak dikirim.');
    }

    public function test_draf_tiktok_dan_upload_gagal_dari_upload_konten_masuk_laporan_konten(): void
    {
        $groups = app(NotGroupService::class);
        $groups->ensure();
        $room = $groups->room(NotGroupService::CONTENT);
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

        $reports = app(NotReportService::class);
        $this->assertSame(2, $reports->contentFeed());
        $this->assertSame(0, $reports->contentFeed(), 'Kabar yang sama tidak dikirim dua kali.');

        $failed->forceFill(['attempts' => 2])->save();
        $this->assertSame(1, $reports->contentFeed(), 'Percobaan ulang yang gagal lagi dikabarkan lagi.');

        $msgs = DailyTaskMessage::query()->where('daily_task_id', $room->id)->orderBy('id')->pluck('message');
        $this->assertStringContainsString('Draf baru masuk kotak draf TikTok', $msgs[0]);
        $this->assertStringContainsString('Promo Face Wash', $msgs[0]);
        $this->assertStringContainsString('Gagal tayang di Instagram: "Story Serum". Alasan: Durasi video lebih dari 60 detik.', $msgs[1]);
        $this->assertStringContainsString('Upload Konten', $msgs[1]);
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

    public function test_laporan_it_mingguan_dikirim_sekali_seminggu(): void
    {
        $groups = app(NotGroupService::class);
        $groups->ensure();
        $reports = app(NotReportService::class);

        $this->artisan('crm:not-groups --weekly')->assertSuccessful();
        $this->assertFalse($reports->sendWeeklyIt());

        $text = (string) DailyTaskMessage::query()->where('daily_task_id', $groups->room(NotGroupService::IT)->id)->value('message');
        foreach (['Laporan Maintenance IT Mingguan', 'Backup: ada di', 'Sinkron gagal', 'minggu lalu', 'Posting gagal', 'Antrean gagal', 'Error di log', 'Ruang disk', 'Token koneksi', 'Gangguan sistem terbuka', 'Kesimpulan'] as $part) {
            $this->assertStringContainsString($part, $text);
        }
    }

    public function test_laporan_maintenance_it_dikirim_sekali_sehari(): void
    {
        $groups = app(NotGroupService::class);
        $groups->ensure();
        $room = $groups->room(NotGroupService::IT);

        $this->artisan('crm:not-groups --report')->assertSuccessful();
        $this->assertFalse($groups->sendItReport());
        $this->assertTrue($groups->sendItReport(true));

        $reports = DailyTaskMessage::query()->where('daily_task_id', $room->id)->pluck('message');
        $this->assertCount(2, $reports);
        $this->assertStringContainsString('Laporan Maintenance IT', $reports[0]);
        foreach (['Backup', 'Koneksi API', 'Gangguan sistem terbuka', 'Sinkron gagal', 'Posting gagal', 'Antrean gagal', 'Ruang disk', 'Error di log', 'Kesimpulan'] as $part) {
            $this->assertStringContainsString($part, $reports[0]);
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

        // Tampil di UI sebagai "Asisten Harian JUNSO" (is_bot = true), bukan atas nama Owner.
        $tasks = $this->actingAs($this->staff)->get('/tasks?mode=chat')->assertOk()->viewData('page')['props']['tasks'];
        $dailyPayload = collect($tasks)->firstWhere('id', $daily->id);
        $this->assertNotNull($dailyPayload);
        $this->assertTrue((bool) $dailyPayload['is_assistant_room']);
        $this->assertTrue((bool) $dailyPayload['messages'][0]['is_bot']);
        $this->assertSame('Asisten Harian JUNSO', $dailyPayload['messages'][0]['sender_name']);
        $this->assertFalse((bool) $dailyPayload['messages'][0]['is_mine']);
    }
}
