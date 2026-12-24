<?php

namespace App\Services\Not;

use App\Enums\Permission;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\ContentPlannerItem;
use App\Models\ContentPlannerVideo;
use App\Models\CrmSetting;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\NotVideoImport;
use App\Models\SocialBroadcast;
use App\Models\SocialPost;
use App\Models\SyncLog;
use App\Models\SystemAlert;
use App\Models\User;
use App\Services\ActivityService;
use App\Services\ApiConnectionMonitorService;
use App\Services\ContentPlannerService;
use App\Services\DatabaseBackupService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Grup NOT khusus yang bekerja otomatis:
 * - "Asisten Junso": satu saluran terpadu notifikasi & laporan otomatis (LIVE mulai/selesai + analisis,
 *   konten baru tayang lintas TikTok/IG/FB/Threads/Shopee + analisis, konten video baru / draf / gagal tayang,
 *   aktivitas stok/QC/affiliate, serta Laporan Harian 08.00 WIB dan Rekap Sore 18.00 WIB).
 * - "Masalah Teknis": grup chat khusus antara Admin (Staf IT), Owner, dan Karyawan untuk melaporkan kendala teknis (tanpa pesan bot otomatis).
 * Grup Laporan Konten dan Live serta Konten Video Baru sudah digabungkan ke Asisten Junso agar daftar grup tetap ringkas.
 * Grup khusus tidak bisa dihapus.
 */
class NotGroupService
{
    public const TZ = 'Asia/Jakarta';

    public const DAILY = 'laporan_harian';

    /** @deprecated Digabungkan ke self::DAILY (Asisten Junso). */
    public const CONTENT = 'konten_live';

    /** @deprecated Digabungkan ke self::DAILY (Asisten Junso). */
    public const VIDEO = 'konten_video';

    public const IT = 'maintenance_it';

    /** Urutan pembuatan: Asisten Junso dibuat paling awal, diikuti Masalah Teknis. */
    public const GROUPS = [
        self::DAILY => [
            'title' => 'Asisten Junso',
            'description' => 'Saluran terpadu Asisten Junso: notifikasi & link LIVE, konten baru tayang lintas TikTok, Instagram, Facebook, Threads, dan Shopee beserta analisisnya, kabar konten video baru dan gagal tayang, aktivitas penting (stok, QC, affiliate), serta laporan harian 08.00 WIB dan rekap sore 18.00 WIB.',
        ],
        self::IT => [
            'title' => 'Masalah Teknis',
            'description' => 'Grup khusus chat masalah teknis antara Admin (Staf IT), Owner, dan Karyawan. Laporkan kendala aplikasi, error, atau kirim screenshot di sini agar segera ditangani Staf IT.',
        ],
    ];

    /** Video yang diterima mesin posting, sama dengan unggahan Content Planner. */
    private const VIDEO_EXTENSIONS = ['mp4', 'mov', 'webm'];

    private const VIDEO_MAX_BYTES = 200 * 1024 * 1024;

    public function __construct(
        private readonly ContentPlannerService $planner,
        private readonly ApiConnectionMonitorService $api,
        private readonly DatabaseBackupService $backups,
    ) {}

    /** Buat grup khusus yang belum ada dan migrasikan grup IT lama menjadi Masalah Teknis sekali saja. Aman dipanggil berulang. */
    public function ensure(): void
    {
        foreach (array_keys(self::GROUPS) as $key) {
            if ($this->room($key) === null) {
                $this->create($key);
            }
        }

        $this->syncExistingGroupNames();
    }

    /**
     * Pastikan nama & aturan grup yang sudah ada langsung mutakhir saat /tasks dibuka pertama kali pasca-deploy,
     * tanpa membuat ruang baru (aman untuk test maupun migrasi Hostinger sebelum cron berjalan).
     */
    public function syncExistingGroupNames(): void
    {
        $this->migrateItRoomToMasalahTeknis();
        $this->ensureMasalahTeknisHumanOnly();
        $this->ensureDailyRenamedAsistenJunso();
        $this->mergeLegacyContentAndVideoRoomsIntoAsistenJunso();
    }

    /**
     * Gabungkan 1x ruang grup lama "Laporan Konten dan Live" dan "Konten Video Baru"
     * ke dalam "Asisten Junso" agar seluruh notifikasi LIVE, konten, dan video berada di satu ruang.
     * Pesan lama dan catatan impor video dipindahkan ke Asisten Junso sebelum ruang lama dihapus.
     */
    private function mergeLegacyContentAndVideoRoomsIntoAsistenJunso(): void
    {
        $daily = $this->room(self::DAILY);
        if ($daily === null) {
            return;
        }

        $legacyIds = array_values(array_filter(array_unique([
            (int) CrmSetting::get($this->settingKey(self::CONTENT)),
            (int) CrmSetting::get($this->settingKey(self::VIDEO)),
        ]), fn (int $id): bool => $id > 0 && $id !== (int) $daily->id));

        $legacyByTitle = DailyTask::query()
            ->where('room_kind', DailyTask::KIND_GROUP)
            ->where('id', '!=', $daily->id)
            ->whereIn('title', ['Laporan Konten dan Live', 'Konten Video Baru'])
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $allLegacyIds = array_values(array_unique([...$legacyIds, ...$legacyByTitle]));
        if ($allLegacyIds === [] && CrmSetting::get('not_group_merged_content_video_into_daily_v1') === '1') {
            return;
        }

        $existingBodies = DailyTaskMessage::query()
            ->where('daily_task_id', $daily->id)
            ->pluck('message')
            ->map(fn ($m): string => trim((string) $m))
            ->flip()
            ->all();

        foreach ($allLegacyIds as $legacyId) {
            $legacy = DailyTask::query()->where('room_kind', DailyTask::KIND_GROUP)->find($legacyId);
            if ($legacy === null) {
                continue;
            }

            if (Schema::hasTable('not_video_imports')) {
                NotVideoImport::query()
                    ->where('daily_task_id', $legacy->id)
                    ->update(['daily_task_id' => $daily->id]);
            }

            $messages = DailyTaskMessage::query()
                ->where('daily_task_id', $legacy->id)
                ->orderBy('id')
                ->get();

            foreach ($messages as $msg) {
                $body = trim((string) $msg->message);
                $hasAttachment = ! empty($msg->attachment_path);
                if (! $hasAttachment && $body !== '' && isset($existingBodies[$body])) {
                    $msg->delete();

                    continue;
                }

                $msg->forceFill(['daily_task_id' => $daily->id])->save();
                if ($body !== '') {
                    $existingBodies[$body] = true;
                }
            }

            $legacy->recipients()->detach();
            $legacy->reads()->delete();
            $legacy->delete();
        }

        $daily->forceFill([
            'description' => self::GROUPS[self::DAILY]['description'],
        ])->save();

        CrmSetting::set($this->settingKey(self::CONTENT), null);
        CrmSetting::set($this->settingKey(self::VIDEO), null);
        CrmSetting::set('not_group_merged_content_video_into_daily_v1', '1');
    }

    /**
     * Upgrade 1x nama ruang "Laporan Harian Junso" / "Asisten AI" menjadi "Asisten Junso" pada DB yang sudah ada.
     */
    private function ensureDailyRenamedAsistenJunso(): void
    {
        if (CrmSetting::get('not_group_daily_renamed_asisten_junso_v1') === '1') {
            return;
        }

        $room = $this->room(self::DAILY);
        if ($room === null) {
            return;
        }

        if (in_array(trim((string) $room->title), ['Laporan Harian Junso', 'Asisten AI'], true)) {
            $room->forceFill([
                'title' => self::GROUPS[self::DAILY]['title'],
                'description' => self::GROUPS[self::DAILY]['description'],
            ])->save();
        }

        CrmSetting::set('not_group_daily_renamed_asisten_junso_v1', '1');
    }

    /**
     * Pastikan 1x bahwa grup "Masalah Teknis" bersih dari pesan bot otomatis lama
     * sehingga murni dipakai chat Admin (Staf IT), Owner, dan Karyawan.
     */
    private function ensureMasalahTeknisHumanOnly(): void
    {
        if (CrmSetting::get('not_group_it_human_only_v1') === '1') {
            return;
        }

        $room = $this->room(self::IT);
        if ($room === null) {
            return;
        }

        $room->forceFill([
            'description' => self::GROUPS[self::IT]['description'],
        ])->save();

        // Hapus hanya pesan otomatis lama (status_update); pesan chat manusia tidak disentuh.
        DailyTaskMessage::query()
            ->where('daily_task_id', $room->id)
            ->where('message_type', 'status_update')
            ->delete();

        $activeIds = User::query()
            ->where('is_active', true)
            ->pluck('id')
            ->reject(fn (int $id): bool => $id === (int) $room->created_by)
            ->unique()
            ->values()
            ->all();

        if ($activeIds !== []) {
            $room->recipients()->syncWithoutDetaching($activeIds);
        }

        CrmSetting::set('not_group_it_human_only_v1', '1');
    }

    /**
     * Upgrade otomatis 1x untuk database lama (Hostinger/lokal):
     * gabungkan grup "Maintenance IT" / "Maintenance IT Harian" menjadi "Masalah Teknis"
     * dan tambahkan seluruh akun aktif (Admin, Owner, Karyawan) agar tidak ada 2 grup teknis.
     */
    private function migrateItRoomToMasalahTeknis(): void
    {
        if (CrmSetting::get('not_group_it_migrated_masalah_teknis') === '1') {
            return;
        }

        $room = $this->room(self::IT);
        if ($room === null) {
            return;
        }

        if (in_array(trim((string) $room->title), ['Maintenance IT', 'Maintenance IT Harian'], true)) {
            $room->forceFill([
                'title' => self::GROUPS[self::IT]['title'],
                'description' => self::GROUPS[self::IT]['description'],
            ])->save();
        }

        $activeIds = User::query()
            ->where('is_active', true)
            ->pluck('id')
            ->reject(fn (int $id): bool => $id === (int) $room->created_by)
            ->unique()
            ->values()
            ->all();

        if ($activeIds !== []) {
            $room->recipients()->syncWithoutDetaching($activeIds);
        }

        CrmSetting::set('not_group_it_migrated_masalah_teknis', '1');
    }

    /** Masukkan akun baru aktif ke grup wajib tim (Laporan Harian Junso & Masalah Teknis). */
    public function enrollUser(User $user): void
    {
        if (! $user->is_active) {
            return;
        }

        foreach ([self::DAILY, self::IT] as $key) {
            $room = $this->room($key);
            if ($room !== null && (int) $room->created_by !== (int) $user->id) {
                $room->recipients()->syncWithoutDetaching([$user->id]);
            }
        }
    }

    public function room(string $key): ?DailyTask
    {
        if (in_array($key, [self::CONTENT, self::VIDEO], true)) {
            $key = self::DAILY;
        }

        $id = (int) CrmSetting::get($this->settingKey($key));

        return $id > 0 ? DailyTask::query()->where('room_kind', DailyTask::KIND_GROUP)->find($id) : null;
    }

    /**
     * Grup Laporan Harian selalu di urutan paling atas daftar NOT. Urutan ruang lain tidak berubah.
     *
     * @param  list<array<string, mixed>>  $rooms
     * @return list<array<string, mixed>>
     */
    public static function pinDailyFirst(array $rooms): array
    {
        $id = (int) CrmSetting::get('not_group_'.self::DAILY);
        if ($id <= 0) {
            return $rooms;
        }
        $pinned = array_values(array_filter($rooms, fn (array $r): bool => (int) ($r['id'] ?? 0) === $id));
        $rest = array_values(array_filter($rooms, fn (array $r): bool => (int) ($r['id'] ?? 0) !== $id));

        return [...$pinned, ...$rest];
    }

    /** True bila ruang ini salah satu grup khusus, yang tidak boleh dihapus. */
    public function isSpecial(DailyTask $task): bool
    {
        return $this->specialKey($task) !== null;
    }

    /** Kode grup khusus (DAILY/CONTENT/VIDEO/IT) jika cocok. */
    public function specialKey(DailyTask $task): ?string
    {
        foreach (array_keys(self::GROUPS) as $key) {
            if ((int) CrmSetting::get($this->settingKey($key)) === (int) $task->id) {
                return $key;
            }
        }

        return null;
    }

    /** True bila ruang adalah grup asisten otomatis (memakai kartu Asisten). */
    public function isAssistantRoom(DailyTask $task): bool
    {
        return $this->specialKey($task) === self::DAILY;
    }

    /** True bila ruang murni saluran bot notifikasi otomatis (tanpa kotak ketik pesan pengguna). */
    public function isNotificationOnlyRoom(DailyTask $task): bool
    {
        return $this->specialKey($task) === self::DAILY;
    }

    /**
     * Daftar ID ruang grup asisten otomatis yang aktif di DB.
     *
     * @return list<int>
     */
    public function assistantRoomIds(): array
    {
        $id = (int) CrmSetting::get($this->settingKey(self::DAILY));

        return $id > 0 ? [$id] : [];
    }

    /** Jenis ikon profil ruang grup untuk UI NOT & Chat Tim. */
    public function roomAvatarType(DailyTask $task): string
    {
        if ($task->is_system_room) {
            return 'all_team';
        }

        return match ($this->specialKey($task)) {
            self::DAILY => 'daily_assistant',
            self::IT => 'tech_support',
            default => 'custom_group',
        };
    }

    /** Nama identitas Asisten Otomatis untuk ruang grup khusus yang memakai bot. */
    public function botLabel(DailyTask $task): ?string
    {
        return match ($this->specialKey($task)) {
            self::DAILY => 'Asisten Junso',
            default => null,
        };
    }

    private function create(string $key): ?DailyTask
    {
        $users = User::query()->where('is_active', true)->orderBy('id')->get();
        $owners = $users->filter(fn (User $u): bool => $u->userRole() === UserRole::Owner);
        $admins = $users->filter(fn (User $u): bool => $u->userRole() === UserRole::Administrator);

        [$creator, $members] = match ($key) {
            self::DAILY => [$owners->first() ?? $admins->first(), $users],
            default => [$admins->first() ?? $owners->first(), $users],
        };
        if ($creator === null) {
            return null;
        }

        $today = now(self::TZ)->toDateString();
        $room = DailyTask::query()->create([
            'created_by' => $creator->id,
            'assigned_to' => null,
            'is_private' => true,
            'is_system_room' => false,
            'room_kind' => DailyTask::KIND_GROUP,
            'is_daily_routine' => false,
            'title' => self::GROUPS[$key]['title'],
            'description' => self::GROUPS[$key]['description'],
            'category' => 'operasional',
            'priority' => TaskPriority::Normal->value,
            'status' => TaskStatus::InProgress->value,
            'task_date' => $today,
            'start_date' => $today,
            'end_date' => $today,
        ]);
        $room->recipients()->syncWithoutDetaching($members->pluck('id')->reject(fn (int $id): bool => $id === $creator->id)->unique()->values()->all());
        CrmSetting::set($this->settingKey($key), (string) $room->id);

        return $room;
    }

    /**
     * Jadikan video baru di ruang Asisten Junso (jika ada lampiran video) sebagai draf Content Planner.
     * Draf menunggu APPROVED seperti konten lain; tidak ada yang otomatis dijadwalkan.
     */
    public function importVideos(): int
    {
        $room = $this->room(self::DAILY);
        if ($room === null) {
            return 0;
        }

        $messages = DailyTaskMessage::query()
            ->with('sender')
            ->where('daily_task_id', $room->id)
            ->whereNotNull('attachment_path')
            ->where('attachment_mime', 'like', 'video/%')
            ->where('created_at', '>=', now()->subDays(7))
            ->whereNotIn('id', NotVideoImport::query()->select('daily_task_message_id'))
            ->orderBy('id')
            ->limit(5)
            ->get();

        $done = 0;
        foreach ($messages as $message) {
            $this->importOne($room, $message);
            $done++;
        }

        return $done;
    }

    private function importOne(DailyTask $room, DailyTaskMessage $message): void
    {
        $import = NotVideoImport::query()->firstOrCreate(
            ['daily_task_message_id' => $message->id],
            ['daily_task_id' => $room->id, 'status' => NotVideoImport::FAILED],
        );
        if (! $import->wasRecentlyCreated) {
            return;
        }

        $name = (string) ($message->attachment_name ?: basename((string) $message->attachment_path));
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION) ?: pathinfo((string) $message->attachment_path, PATHINFO_EXTENSION));
        $problem = match (true) {
            ! in_array($ext, self::VIDEO_EXTENSIONS, true) => 'Video '.$name.' belum masuk Content Planner: format harus MP4, MOV, atau WebM.',
            (int) $message->attachment_size > self::VIDEO_MAX_BYTES => 'Video '.$name.' belum masuk Content Planner: ukurannya lebih dari 200 MB.',
            ! Storage::disk('local')->exists((string) $message->attachment_path) => 'Video '.$name.' belum masuk Content Planner: file tidak ditemukan.',
            $message->sender === null => 'Video '.$name.' belum masuk Content Planner: pengirimnya tidak ditemukan.',
            default => null,
        };
        if ($problem !== null) {
            $import->forceFill(['error' => $problem])->save();
            $this->post($room, $problem);

            return;
        }

        $title = trim((string) preg_split('/\r?\n/', trim((string) $message->message))[0]);
        if ($title === '') {
            $title = Str::of(pathinfo($name, PATHINFO_FILENAME))->replace(['_', '-'], ' ')->squish()->limit(150, '')->toString() ?: 'Video baru dari NOT';
        }

        try {
            $item = DB::transaction(function () use ($message, $title, $ext, $name): ContentPlannerItem {
                $item = $this->planner->createItem([
                    'title' => mb_substr($title, 0, 180),
                    'caption' => trim((string) $message->message) !== '' ? mb_substr(trim((string) $message->message), 0, 2000) : null,
                    'platforms' => array_values(SocialPost::PLANNER_NAMES),
                    'content_type' => 'REEL',
                    'status' => 'SCHEDULED',
                    'post_date' => now(self::TZ)->toDateString(),
                    'creator_name' => $message->sender->name,
                ], $message->sender);

                $path = "social-videos/{$item->id}/".Str::random(32).'.'.$ext;
                Storage::disk('local')->copy((string) $message->attachment_path, $path);
                ContentPlannerVideo::query()->create([
                    'content_planner_item_id' => $item->id,
                    'path' => $path,
                    'original_name' => mb_substr($name, 0, 200),
                    'mime' => (string) $message->attachment_mime,
                    'size' => (int) ($message->attachment_size ?: Storage::disk('local')->size($path)),
                    'uploaded_by' => $message->user_id,
                ]);

                return $item;
            });
        } catch (Throwable $e) {
            report($e);
            $import->forceFill(['error' => mb_substr('Gagal membuat draf: '.$e->getMessage(), 0, 500)])->save();
            $this->post($room, 'Video '.$name.' belum masuk Content Planner karena ada gangguan. Tim IT sudah bisa melihat penyebabnya di log.');

            return;
        }

        $import->forceFill(['status' => NotVideoImport::IMPORTED, 'content_planner_item_id' => $item->id, 'error' => null])->save();
        $posted = $this->post($room, "Video \"{$item->title}\" dari {$message->sender->name} masuk Content Planner sebagai draf. Setelah APPROVED, buat jadwalnya di Jadwal AI. Link saat tayang akan masuk langsung ke Asisten Junso.");
        app(ActivityService::class)->record(
            actor: null,
            module: 'NOT',
            message: "Video baru masuk Content Planner: \"{$item->title}\" (dari {$message->sender->name}).",
            link: "/tasks?task={$room->id}&msg={$posted->id}",
            action: 'not.assistant.video_draft',
        );
    }

    /**
     * Grup "Masalah Teknis" khusus chat langsung Admin (Staf IT), Owner, dan Karyawan
     * tanpa kiriman otomatis bot agar tidak membanjiri percakapan.
     */
    public function sendItReport(bool $force = false): bool
    {
        return false;
    }

    /** Isi laporan teknis harian. Hanya angka dan nama koneksi; tidak ada isi log, token, atau data pelanggan. */
    public function itReport(): string
    {
        $since = now()->subDay();
        $issues = 0;
        $lines = ['Laporan Masalah Teknis & Kesehatan Sistem, '.now(self::TZ)->translatedFormat('l, j F Y').' pukul '.now(self::TZ)->format('H.i').' WIB', ''];

        // Backup database.
        try {
            $latest = $this->backups->listBackups()[0] ?? null;
        } catch (Throwable) {
            $latest = null;
        }
        if ($latest === null) {
            $issues++;
            $lines[] = '1. Backup: belum ada file backup. Perlu dicek.';
        } else {
            $at = Carbon::parse($latest['created_at']);
            $old = $at->lt(now()->subHours(26));
            $issues += $old ? 1 : 0;
            $lines[] = '1. Backup: terakhir '.$at->timezone(self::TZ)->translatedFormat('j M H.i').' WIB, '.number_format($latest['size_bytes'] / 1048576, 1, ',', '.').' MB.'.($old ? ' Lebih dari 1 hari, perlu dicek.' : ' Aman.');
        }

        // Koneksi API.
        try {
            $snap = $this->api->snapshot();
            $off = (array) $snap['disconnected_names'];
            $issues += $off === [] ? 0 : 1;
            $lines[] = "2. Koneksi API: {$snap['connected_count']} dari {$snap['total']} tersambung.".($off === [] ? ' Aman.' : ' Belum tersambung: '.implode(', ', $off).'.');
        } catch (Throwable) {
            $issues++;
            $lines[] = '2. Koneksi API: gagal dicek.';
        }

        // Gangguan sistem yang masih terbuka. Peringatan stok bukan urusan IT, jadi tidak dihitung.
        $alerts = Schema::hasTable('system_alerts')
            ? SystemAlert::query()->where('status', SystemAlert::STATUS_OPEN)->where('code', 'not like', 'stock.%')->orderByRaw("CASE severity WHEN 'critical' THEN 0 WHEN 'warning' THEN 1 ELSE 2 END")->get(['title', 'severity'])
            : collect();
        $critical = $alerts->where('severity', SystemAlert::SEVERITY_CRITICAL)->count();
        $issues += $alerts->isEmpty() ? 0 : 1;
        $lines[] = '3. Gangguan sistem terbuka: '.$alerts->count().($critical > 0 ? ", {$critical} kritis" : '').'.'
            .($alerts->isEmpty() ? ' Aman.' : ' Teratas: '.$alerts->take(3)->pluck('title')->map(fn ($t) => Str::limit((string) $t, 80))->implode('; ').'.');

        // Sinkron gagal 24 jam.
        $failedSync = SyncLog::query()->where('status', 'failed')->where('created_at', '>=', $since);
        $syncCount = (clone $failedSync)->count();
        $topics = (clone $failedSync)->select('topic', DB::raw('COUNT(*) as total'))->groupBy('topic')->orderByDesc('total')->limit(3)->get();
        $issues += $syncCount > 0 ? 1 : 0;
        $lines[] = "4. Sinkron gagal 24 jam: {$syncCount}.".($syncCount > 0 ? ' Paling banyak: '.$topics->map(fn ($t) => "{$t->topic} {$t->total}x")->implode(', ').'.' : ' Aman.');

        // Posting gagal 24 jam.
        $postFailed = SocialPost::query()->where('status', SocialPost::FAILED)->where('updated_at', '>=', $since)->count()
            + SocialBroadcast::query()->where('status', SocialBroadcast::FAILED)->where('updated_at', '>=', $since)->count();
        $issues += $postFailed > 0 ? 1 : 0;
        $lines[] = "5. Posting gagal 24 jam: {$postFailed}.".($postFailed > 0 ? ' Cek di Jadwal AI atau Content Planner.' : ' Aman.');

        // Antrean gagal 24 jam.
        $jobs = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->where('failed_at', '>=', $since)->count() : 0;
        $issues += $jobs > 0 ? 1 : 0;
        $lines[] = "6. Antrean gagal 24 jam: {$jobs}.".($jobs > 0 ? ' Perlu dicek.' : ' Aman.');

        // Ruang disk.
        $free = @disk_free_space(storage_path());
        $total = @disk_total_space(storage_path());
        if ($free !== false && $total !== false && $total > 0) {
            $pct = (int) round($free / $total * 100);
            $low = $pct < 10 || $free < 2 * 1073741824;
            $issues += $low ? 1 : 0;
            $lines[] = '7. Ruang disk: sisa '.number_format($free / 1073741824, 1, ',', '.')." GB, {$pct} persen.".($low ? ' Hampir penuh, perlu dicek.' : ' Aman.');
        } else {
            $lines[] = '7. Ruang disk: tidak bisa dibaca di server ini.';
        }

        // Error di log aplikasi hari ini, hanya jumlahnya.
        $errors = $this->logErrorsToday();
        $issues += $errors > 0 ? 1 : 0;
        $lines[] = '8. Error di log hari ini: '.($errors === null ? 'log tidak bisa dibaca.' : $errors.'.'.($errors > 0 ? ' Perlu dicek.' : ' Aman.'));

        $lines[] = '';
        $lines[] = $issues === 0 ? 'Kesimpulan: semua sistem berjalan normal.' : "Kesimpulan: {$issues} hal teknis perlu dicek tim hari ini.";

        return implode("\n", $lines);
    }

    /** Hitung baris ERROR di log hari ini dari 4 MB terakhir, tanpa membaca isi pesan. */
    private function logErrorsToday(): ?int
    {
        $dir = storage_path('logs');
        $today = now()->toDateString();
        $file = collect([$dir.'/laravel-'.$today.'.log', $dir.'/laravel.log'])->first(fn (string $f): bool => is_file($f));
        if ($file === null) {
            return 0;
        }
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return null;
        }
        $size = (int) filesize($file);
        $read = min($size, 4 * 1048576);
        fseek($handle, $size - $read);
        $chunk = (string) fread($handle, $read);
        fclose($handle);

        return preg_match_all('/^\['.preg_quote($today, '/').'[^\]]*\] \w+\.(ERROR|CRITICAL|ALERT|EMERGENCY):/m', $chunk);
    }

    /** Klasifikasikan pesan dari grup Asisten AI untuk tampilan Minggu Ini dan Laporan Mingguan. */
    public static function classifyAssistantMessage(string $message): array
    {
        $trimmed = trim($message);
        $firstLine = trim((string) (preg_split('/\r?\n/', $trimmed)[0] ?? $trimmed));
        $lower = mb_strtolower($firstLine);

        [$kind, $label] = match (true) {
            str_starts_with($lower, 'laporan harian') => ['daily_report', 'Laporan Harian'],
            str_starts_with($lower, 'rekap aktivitas') => ['evening_recap', 'Rekap Sore'],
            str_starts_with($lower, 'live ') || str_starts_with($lower, 'analisis live') => ['live', 'LIVE'],
            str_starts_with($lower, 'konten ') || str_starts_with($lower, 'draf konten') || str_starts_with($lower, 'analisis konten') || str_starts_with($lower, 'gagal tayang') || str_starts_with($lower, 'video "') || str_contains($lower, 'baru tayang') => ['content', 'Konten'],
            str_contains($lower, 'stok') => ['stock', 'Stok'],
            str_contains($lower, 'affiliate') => ['affiliate', 'Affiliate'],
            str_contains($lower, 'qc') => ['qc', 'QC'],
            default => ['activity', 'Aktivitas'],
        };

        return [
            'kind' => $kind,
            'label' => $label,
            'title' => Str::limit($firstLine !== '' ? $firstLine : 'Laporan Asisten Junso', 110),
        ];
    }

    /** Pesan sistem di grup, tampil sebagai catatan status atas nama Asisten Junso. */
    public function post(DailyTask $room, string $text): DailyTaskMessage
    {
        return DailyTaskMessage::query()->create([
            'daily_task_id' => $room->id,
            'user_id' => $room->created_by,
            'message' => mb_substr($text, 0, 4000),
            'message_type' => 'status_update',
        ]);
    }

    private function settingKey(string $key): string
    {
        return 'not_group_'.$key;
    }
}
