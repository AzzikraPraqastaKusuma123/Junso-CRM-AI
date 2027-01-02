<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\ContentPlannerItem;
use App\Models\ContentPlannerLog;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\DailyTaskRead;
use App\Models\LiveHostSlot;
use App\Models\LiveSchedule;
use App\Models\LiveScheduleLog;
use App\Models\SocialBroadcast;
use App\Models\SocialPost;
use App\Models\User;
use App\Models\WeeklyRecap;
use App\Services\ActivityService;
use App\Services\ContentPlannerService;
use App\Services\HostLiveScheduleService;
use App\Services\Not\NotGroupService;
use App\Services\VideoLinkService;
use App\Services\WeeklyRecapService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DailyTaskController extends Controller
{
    /** NOT yang selesai lebih dari sekian hari masuk tab Arsip. */
    public const ARCHIVE_DAYS = 7;

    private const TZ = 'Asia/Jakarta';

    /** Lebar tampilan Timeline yang boleh dipilih, dalam hari. */
    private const SPANS = [7, 14, 31];

    private const CATEGORIES = [
        ['value' => 'operasional', 'label' => 'Operasional Harian'],
        ['value' => 'packing_order', 'label' => 'Packing dan Kirim Order'],
        ['value' => 'cek_stok', 'label' => 'Cek Stok Gudang'],
        ['value' => 'crm_followup', 'label' => 'Follow-up Pelanggan CRM'],
        ['value' => 'konten_live', 'label' => 'Konten dan Live'],
        ['value' => 'lainnya', 'label' => 'Lainnya'],
    ];

    public function index(Request $request, WeeklyRecapService $recaps, HostLiveScheduleService $hostLive, ContentPlannerService $contentPlanner): Response
    {
        /** @var User $user */
        $user = $request->user();
        $canAssign = $user->canViewFinancialReports();

        $rawDate = (string) $request->query('date', 'all');
        $date = $rawDate === 'daily' ? 'today' : $rawDate;
        $status = (string) $request->query('status', 'all');
        $assignee = (string) $request->query('assignee', 'all');
        // Arsip: NOT selesai > ARCHIVE_DAYS hari otomatis pindah dari daftar aktif (tidak dihapus).
        // Tab "Note" menampilkan kumpulan catatan penting; daftar kiri tetap NOT aktif.
        // Tab "Disembunyikan" berisi NOT yang disembunyikan orang ini dari daftarnya sendiri.
        $view = match ($request->query('view')) {
            'archive' => 'archive',
            'notes' => 'notes',
            'hidden' => 'hidden',
            default => 'active',
        };
        $listView = in_array($view, ['archive', 'hidden'], true) ? $view : 'active';
        $mode = in_array($request->query('mode'), ['week', 'timeline', 'live', 'content', 'upload'], true) ? (string) $request->query('mode') : 'chat';
        $category = (string) $request->query('category', 'all');
        if ($category !== 'all' && !in_array($category, array_column(self::CATEGORIES, 'value'), true)) {
            $category = 'all';
        }
        $archiveCutoff = now()->subDays(self::ARCHIVE_DAYS);
        $archived = function ($q) use ($archiveCutoff): void {
            $q->where('status', TaskStatus::Completed->value)
                ->whereNotNull('completed_at')
                ->where('completed_at', '<', $archiveCutoff);
        };

        $todayWib = now('Asia/Jakarta')->toDateString();

        // NOT "Semua tim" terbuka untuk Owner dan setiap Karyawan.
        // NOT pribadi hanya terlihat oleh pembuat dan penerima yang dicentang, termasuk bagi Owner.
        // Perubahan status dan tanda keputusan untuk Owner, pembuat, penerima, atau NOT tim.
        $hiddenByMe = function ($q) use ($user): void {
            $q->whereHas('reads', fn($r) => $r->where('user_id', $user->id)->whereNotNull('hidden_at'));
        };
        $relations = $this->taskRelations($user);
        $baseQuery = DailyTask::query()
            ->visibleTo($user)
            ->regular()
            ->with($relations);
        $mine = function ($q) use ($user): void {
            $q->where(function ($sub) use ($user): void {
                $sub->where('created_by', $user->id)
                    ->orWhere(fn($team) => $team->whereNull('assigned_to')->where('is_private', false))
                    ->orWhereHas('recipients', fn($r) => $r->whereKey($user->id));
            });
        };

        $globalRoom = DailyTask::ensureGlobalRoom();
        $notGroups = app(NotGroupService::class);
        if (! app()->runningUnitTests()) {
            $notGroups->ensure();
            $notGroups->enrollUser($user);
        } else {
            $notGroups->syncExistingGroupNames();
        }
        if ($globalRoom !== null) {
            $globalRoom->load($relations);
        }

        $selectedTaskId = $request->filled('task') ? (int) $request->query('task') : null;
        if ($selectedTaskId !== null) {
            $selectedTask = DailyTask::query()->visibleTo($user)->find($selectedTaskId);
            if ($selectedTask !== null) {
                $this->markTaskReadForUser($selectedTask, $user->id);
            } else {
                $selectedTaskId = null;
            }
        }

        // Angka ringkasan karyawan tetap menghitung NOT miliknya sendiri (tidak termasuk ruang permanen).
        $statsTasks = DailyTask::query()->visibleTo($user)->tasksOnly()->when(!$canAssign, $mine)->get(['id', 'status', 'task_date', 'start_date', 'end_date', 'is_daily_routine']);
        $todayStats = $statsTasks->filter(fn(DailyTask $t): bool => $this->coversDate($t, $todayWib));

        // "Hari Ini" = gabungan NOT bertanggal hari ini & NOT rutin yang masih aktif.
        // "Hari Ini" = gabungan NOT bertanggal hari ini, NOT rutin, dan grup tim yang sedang aktif.
        $onDate = function ($q, string $day): void {
            $q->whereDate('start_date', '<=', $day)->whereDate('end_date', '>=', $day);
        };

        $present = fn(DailyTask $task): array => $this->presentTask($task, $user, $todayWib);

        $tasks = (clone $baseQuery)
            ->when($date === 'today', fn($q) => $q->where(fn($sub) => $sub
                ->where('is_daily_routine', true)
                ->orWhere('room_kind', DailyTask::KIND_GROUP)
                ->orWhere('room_kind', DailyTask::KIND_DIRECT)
                ->orWhere(fn($d) => $onDate($d, $todayWib))))
            ->when($date !== 'all' && $date !== 'today' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1, function ($q) use ($date, $onDate): void {
                $onDate($q, $date);
            })
            ->when($status !== 'all', fn($q) => $q->where('status', $status))
            ->when($listView === 'archive', fn($q) => $q->where($archived)->whereNot($hiddenByMe))
            ->when($listView === 'active', fn($q) => $q->whereNot($archived)->whereNot($hiddenByMe))
            ->when($listView === 'hidden', $hiddenByMe)
            ->when($category !== 'all', fn($q) => $q->where('category', $category))
            ->when($assignee === 'mine', $mine)
            ->when($assignee === 'private', fn($q) => $q->where('is_private', true))
            ->when(!in_array($assignee, ['all', 'mine', 'private'], true), function ($q) use ($assignee): void {
                if ($assignee === 'team') {
                    $q->whereNull('assigned_to')->where('is_private', false);
                } else {
                    $q->whereHas('recipients', fn($r) => $r->whereKey((int) $assignee));
                }
            })
            ->orderByLatestActivity()
            ->get()
            ->map($present)
            ->values()
            ->all();
        $tasks = \App\Services\Not\NotGroupService::pinDailyFirst($tasks);

        // NOT yang dibuka dari Note atau Timeline tetap tampil walau di luar filter, misalnya sudah diarsip.
        if ($selectedTaskId !== null && $selectedTaskId !== $globalRoom?->id && !in_array($selectedTaskId, array_column($tasks, 'id'), true)) {
            $extra = (clone $baseQuery)->whereKey($selectedTaskId)->first();
            if ($extra !== null) {
                array_unshift($tasks, $present($extra));
            }
        }

        // Daftar seluruh staf aktif (dan Owner lainnya, kecuali diri sendiri) untuk filter, NOT, dan chat personal.
        $employees = $user->hasAnyRole(UserRole::Owner, UserRole::Karyawan)
            ? User::query()
                ->where('is_active', true)
                ->whereKeyNot($user->id)
                ->whereIn('role', [UserRole::Owner->value, UserRole::Karyawan->value])
                ->orderByRaw("CASE WHEN role = 'owner' THEN 0 ELSE 1 END")
                ->orderBy('name')
                ->get(['id', 'name', 'email', 'role', 'avatar_path', 'avatar_preset', 'updated_at'])
                ->map(fn(User $u): array => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'role_label' => $u->userRole()->label(),
                    'avatar_url' => $u->avatarUrl(),
                    'avatar_preset' => $u->resolvedAvatarPreset(),
                ])
                ->all()
            : [];

        return Inertia::render('tasks/index', [
            'globalRoom' => $globalRoom !== null ? $present($globalRoom) : null,
            'tasks' => $tasks,
            'selectedTaskId' => $selectedTaskId,
            'canAssign' => $canAssign,
            'canCreateNote' => true,
            'employees' => $employees,
            'assistantInsights' => app(\App\Services\Not\NotReportService::class)->assistantContentLiveSnapshot(),
            'todayDate' => $todayWib,
            'filters' => [
                'date' => $date,
                'status' => $status,
                'assignee' => $assignee,
                'view' => $view,
                'category' => $category,
                'mode' => $mode,
            ],
            'schedule' => in_array($mode, ['week', 'timeline'], true) ? $this->schedulePayload($request, $user, $mode, $todayWib) : null,
            // Jadwal Host Live: shift bulanan dan jadwal live per jam.
            'hostLive' => $mode === 'live' ? $hostLive->pageData((string) $request->query('date_live', ''), $user->userRole() === UserRole::Owner || $user->hasPermission(Permission::LiveScheduleManage)) : null,
            // Jadwal Konten & Content Planner: terbuka dilihat semua di NOT, ubah hanya Owner atau Karyawan berizin.
            'contentPlanner' => $mode === 'content' ? $contentPlanner->pageData(
                [
                    'month' => $request->query('cp_month', 'all'),
                    'creator' => $request->query('cp_creator', 'all'),
                    'status' => $request->query('cp_status', 'all'),
                    'approval' => $request->query('cp_approval', 'all'),
                    'search' => $request->query('cp_search', ''),
                ],
                $user->userRole() === UserRole::Owner || $user->hasPermission(Permission::ContentPlannerManage),
            ) : null,
            // Upload Konten: satu upload untuk Meta dan TikTok, beserta spreadsheet jadwalnya.
            'uploadContent' => $mode === 'upload' ? app(\App\Services\Social\UploadPageService::class)->data($request) : null,
            'notes' => $view === 'notes' ? $this->notesFeed($user) : [],
            'notesCount' => DailyTaskMessage::query()->where('is_daily_note', true)
                ->whereHas('task', fn($q) => $q->visibleTo($user))->count(),
            'weeklyRecaps' => WeeklyRecap::query()->orderByDesc('week_start')->limit(12)->get()
                ->map(fn(WeeklyRecap $r): array => $recaps->present($r))->all(),
            'selectedRecapId' => $request->filled('recap') ? (int) $request->query('recap') : null,
            'archiveDays' => self::ARCHIVE_DAYS,
            'archivedCount' => DailyTask::query()->visibleTo($user)->regular()->where($archived)->whereNot($hiddenByMe)->count(),
            'hiddenCount' => DailyTask::query()->visibleTo($user)->regular()->where($hiddenByMe)->count(),
            'dailyRoutineCount' => DailyTask::query()->visibleTo($user)->regular()->where('is_daily_routine', true)->whereNot($archived)->whereNot($hiddenByMe)->count(),
            'stats' => [
                'total_all' => $statsTasks->count(),
                'today_total' => $todayStats->count(),
                'pending' => $statsTasks->where('status', TaskStatus::Pending)->count(),
                'in_progress' => $statsTasks->where('status', TaskStatus::InProgress)->count(),
                'submitted' => $statsTasks->where('status', TaskStatus::Submitted)->count(),
                'completed' => $statsTasks->where('status', TaskStatus::Completed)->count(),
                'revision' => $statsTasks->where('status', TaskStatus::Revision)->count(),
            ],
            'statuses' => array_map(fn(TaskStatus $s): array => [
                'value' => $s->value,
                'label' => $s->label(),
            ], TaskStatus::cases()),
            'priorities' => array_map(fn(TaskPriority $p): array => [
                'value' => $p->value,
                'label' => $p->label(),
            ], TaskPriority::cases()),
            'categories' => self::CATEGORIES,
        ]);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:180', 'required_without_all:description,attachment,attachments'],
            'description' => ['nullable', 'string', 'max:3000'],
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            // Opsional: kirim langsung ke grup tim yang sudah ada (tanpa membuat grup/NOT baru).
            'group_id' => ['nullable', 'integer', Rule::exists('daily_tasks', 'id')],
            // Penerima NOT pribadi, boleh lebih dari satu. Kosong berarti untuk semua tim.
            'recipient_ids' => ['nullable', 'array', 'max:50'],
            'recipient_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('users', 'id')
                    ->where('is_active', true)
                    ->whereIn('role', [UserRole::Owner->value, UserRole::Karyawan->value])
            ],
            'attachments' => ['nullable', 'array', 'max:' . self::MAX_FILES_PER_SEND],
            'attachments.*' => $this->attachmentRules(),
            'category' => ['nullable', Rule::in(array_column(self::CATEGORIES, 'value'))],
            'priority' => ['nullable', Rule::enum(TaskPriority::class)],
            'task_date' => ['nullable', 'date'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'start_time' => ['nullable', 'date_format:H:i'],
            'due_time' => ['nullable', 'string', 'max:16'],
            'is_pinned_note' => ['nullable', 'boolean'],
            'is_daily_routine' => ['nullable', 'boolean'],
            'source_path' => ['nullable', 'string', 'max:255'],
            'source_label' => ['nullable', 'string', 'max:120'],
            'attachment' => $this->attachmentRules(),
        ], [
            'title.required_without_all' => 'Tulis isi catatan, judul tugas, atau pilih file terlebih dahulu.',
            ...self::ATTACHMENT_MESSAGES,
            'attachments.max' => 'Maksimal ' . self::MAX_FILES_PER_SEND . ' file sekali kirim.',
            'attachments.*.uploaded' => self::ATTACHMENT_MESSAGES['attachment.uploaded'],
            'attachments.*.file' => self::ATTACHMENT_MESSAGES['attachment.file'],
            'recipient_ids.*.exists' => 'Penerima tidak ditemukan atau sudah tidak aktif.',
            'end_date.after_or_equal' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.',
        ]);

        /** @var User $user */
        $user = $request->user();
        $isOwner = $user->canViewFinancialReports();
        if (isset($validated['description'])) {
            $validated['description'] = app(VideoLinkService::class)->expandShortLinks((string) $validated['description']);
        }
        $startDate = $validated['start_date'] ?? $validated['task_date'] ?? now(self::TZ)->toDateString();
        $endDate = $validated['end_date'] ?? $startDate;
        // Hanya Owner yang boleh menempelkan Note sebagai banner atas di layar staf.
        $isPinned = $isOwner && (bool) ($validated['is_pinned_note'] ?? false);
        $sourcePath = $this->sanitizeSourcePath($validated['source_path'] ?? null);
        $sourceLabel = isset($validated['source_label']) && trim($validated['source_label']) !== ''
            ? mb_substr(trim($validated['source_label']), 0, 120)
            : null;

        $rawDesc = trim((string) ($validated['description'] ?? ''));
        $rawTitle = trim((string) ($validated['title'] ?? ''));
        $hasExplicitTitle = $rawTitle !== '';
        $isScheduledNot = $hasExplicitTitle
            || (bool) ($validated['is_daily_routine'] ?? false)
            || $startDate !== $endDate
            || trim((string) ($validated['start_time'] ?? '')) !== ''
            || trim((string) ($validated['due_time'] ?? '')) !== '';
        if ($rawTitle === '') {
            $firstLine = trim((string) preg_split('/\r?\n/', $rawDesc)[0]);
            if ($firstLine !== '') {
                $rawTitle = Str::limit($firstLine, 75, '...');
                if ($rawDesc === $firstLine && mb_strlen($firstLine) <= 75) {
                    $rawDesc = '';
                }
            } else {
                $rawTitle = $isPinned ? 'Note dengan lampiran' : 'Tugas dengan lampiran';
            }
        }

        // Penerima yang dicentang, tanpa pembuatnya sendiri.
        $recipientIds = collect($validated['recipient_ids'] ?? [])
            ->when(isset($validated['assigned_to']), fn($c) => $c->push($validated['assigned_to']))
            ->map(fn($id): int => (int) $id)
            ->reject(fn(int $id): bool => $id === $user->id)
            ->unique()
            ->values();
        $isPrivate = $recipientIds->isNotEmpty();
        $files = array_values(array_filter([$request->file('attachment'), ...((array) $request->file('attachments', []))]));

        $buildRoomMessageText = function () use ($validated): string {
            $inputTitle = trim((string) ($validated['title'] ?? ''));
            $inputDesc = trim((string) ($validated['description'] ?? ''));
            $fullText = $inputTitle !== '' && $inputDesc !== '' && !str_starts_with($inputDesc, $inputTitle)
                ? "{$inputTitle}\n{$inputDesc}"
                : ($inputDesc !== '' ? $inputDesc : $inputTitle);

            return app(VideoLinkService::class)->expandShortLinks($fullText);
        };

        // Kirim langsung ke grup tim yang sudah ada bila dipilih.
        if (isset($validated['group_id'])) {
            /** @var DailyTask $targetGroup */
            $targetGroup = DailyTask::query()->findOrFail((int) $validated['group_id']);
            abort_unless(
                $targetGroup->room_kind === DailyTask::KIND_GROUP
                && !$targetGroup->is_system_room
                && $targetGroup->isVisibleTo($user),
                404
            );

            DailyTaskRead::query()
                ->where('daily_task_id', $targetGroup->id)
                ->whereNotNull('hidden_at')
                ->update(['hidden_at' => null]);

            $fullText = $buildRoomMessageText();
            [$response, $firstMessage] = $this->postIntoExistingRoom(
                request: $request,
                user: $user,
                room: $targetGroup,
                fullText: $fullText,
                files: $files,
                roomKind: DailyTask::KIND_GROUP,
                isSystemRoom: false,
                isDailyNote: $isPinned,
                routedCategory: null,
                successText: "Pesan masuk ke grup \"{$targetGroup->title}\".",
            );

            $snippet = Str::limit($firstMessage?->message ?? 'Pesan baru', 75);
            $this->notifyPrivate($request, $targetGroup, "Mengirim update ke grup \"{$targetGroup->title}\": \"{$snippet}\"");

            return $response;
        }

        // Untuk Semua tim: langsung kirim ke grup "Chat Semua Orang · Update Terbaru" tanpa membuat grup baru.
        if (!$isPrivate) {
            $globalRoom = DailyTask::ensureGlobalRoom();
            if ($globalRoom !== null) {
                $fullText = $buildRoomMessageText();
                $category = (string) ($validated['category'] ?? 'operasional');
                [$response, $firstMessage] = $this->postIntoExistingRoom(
                    request: $request,
                    user: $user,
                    room: $globalRoom,
                    fullText: $fullText,
                    files: $files,
                    roomKind: DailyTask::KIND_SYSTEM,
                    isSystemRoom: true,
                    isDailyNote: true,
                    routedCategory: $category,
                    successText: 'Note langsung masuk ke Grup Junso.',
                );

                $request->attributes->set('activity_skip', true);
                $firstText = $firstMessage?->message ?? 'Note baru';
                app(ActivityService::class)->record(
                    actor: $user,
                    module: 'Update Tim',
                    message: 'Note di Grup Junso: ' . Str::limit($firstText, 90),
                    link: "/tasks?task={$globalRoom->id}",
                    action: 'team-chat.messages.store',
                );

                return $response;
            }
        }

        // Chat personal 1-ke-1 (bisa ceklis 1 atau banyak orang sekaligus — japri ke room personal masing-masing,
        // TIDAK membuat grup baru dan TIDAK membuat banyak room NOT duplikat).
        if ($recipientIds->isNotEmpty()) {
            $peers = User::query()
                ->where('is_active', true)
                ->whereIn('id', $recipientIds->all())
                ->get()
                ->keyBy('id');

            $category = (string) ($validated['category'] ?? 'operasional');
            $fullText = $buildRoomMessageText();
            $isPriorityNote = in_array($validated['priority'] ?? '', [TaskPriority::High->value, TaskPriority::Urgent->value], true);
            $isDailyNoteFlag = $isPinned || $isPriorityNote || (bool) ($validated['is_daily_routine'] ?? false);
            $hasTimeWindow = trim((string) ($validated['start_time'] ?? '')) !== ''
                || trim((string) ($validated['due_time'] ?? '')) !== '';

            $directRoomIds = [];
            $peerNames = [];
            $primaryRoom = null;
            $primaryCreatedMessages = [];
            /** @var list<array<string, mixed>> $storedFirstFiles */
            $storedFirstFiles = [];

            foreach ($recipientIds as $peerIdx => $peerId) {
                /** @var User|null $peer */
                $peer = $peers->get($peerId);
                if ($peer === null) {
                    continue;
                }

                $directRoom = DailyTask::findOrCreateDirectRoom($user, $peer, $category);

                $roomUpdates = ['title' => $peer->name, 'description' => null];
                if ($isPinned) {
                    $roomUpdates['is_pinned_note'] = true;
                    $roomUpdates['source_path'] = $sourcePath;
                    $roomUpdates['source_label'] = $sourceLabel;
                }
                if ((bool) ($validated['is_daily_routine'] ?? false)) {
                    $roomUpdates['is_daily_routine'] = true;
                }
                if ($startDate !== $endDate || $hasTimeWindow) {
                    $roomUpdates['task_date'] = $startDate;
                    $roomUpdates['start_date'] = $startDate;
                    $roomUpdates['end_date'] = $endDate;
                    $roomUpdates['start_time'] = isset($validated['start_time']) && trim($validated['start_time']) !== '' ? trim($validated['start_time']) : $directRoom->start_time;
                    $roomUpdates['due_time'] = isset($validated['due_time']) && trim($validated['due_time']) !== '' ? trim($validated['due_time']) : $directRoom->due_time;
                }
                $directRoom->forceFill($roomUpdates)->save();

                DailyTaskRead::query()
                    ->where('daily_task_id', $directRoom->id)
                    ->whereNotNull('hidden_at')
                    ->update(['hidden_at' => null]);

                $itemsToCreate = $files !== [] ? $files : [null];
                $createdForPeer = [];
                $lastMsgId = null;

                foreach ($itemsToCreate as $fileIdx => $file) {
                    if ($file === null) {
                        $attachment = [];
                    } elseif ($peerIdx === 0) {
                        $attachment = $this->storeAttachment($file, $directRoom->id);
                        $storedFirstFiles[$fileIdx] = $attachment;
                    } else {
                        $baseAtt = $storedFirstFiles[$fileIdx] ?? [];
                        $attachment = [];
                        if (! empty($baseAtt['attachment_path']) && Storage::disk('local')->exists((string) $baseAtt['attachment_path'])) {
                            $ext = pathinfo((string) $baseAtt['attachment_path'], PATHINFO_EXTENSION);
                            $newPath = "task-attachments/{$directRoom->id}/" . Str::random(40) . ($ext !== '' ? '.' . $ext : '');
                            Storage::disk('local')->copy((string) $baseAtt['attachment_path'], $newPath);
                            $attachment = [
                                ...$baseAtt,
                                'attachment_path' => $newPath,
                            ];
                        }
                    }

                    $curText = ($fileIdx === 0 && $fullText !== '')
                        ? $fullText
                        : ('Lampiran: ' . ($attachment['attachment_name'] ?? 'file'));

                    $msg = DailyTaskMessage::query()->create([
                        'daily_task_id' => $directRoom->id,
                        'user_id' => $user->id,
                        'message' => $curText,
                        'message_type' => $user->userRole() === UserRole::Karyawan ? 'feedback' : 'reply',
                        'is_daily_note' => $isDailyNoteFlag && $fileIdx === 0,
                        'routed_category' => null,
                        ...$attachment,
                    ]);
                    $createdForPeer[] = $msg;
                    $lastMsgId = $msg->id;
                }

                if ($lastMsgId !== null) {
                    $this->markTaskReadForUser($directRoom, $user->id, $lastMsgId);
                }

                $firstMsg = $createdForPeer[0] ?? null;
                $snippet = Str::limit($firstMsg?->message ?? 'Pesan baru', 75);
                $this->notifyPrivate($request, $directRoom, "Mengirim pesan personal: \"{$snippet}\"");

                if ($primaryRoom === null) {
                    $primaryRoom = $directRoom;
                    $primaryCreatedMessages = $createdForPeer;
                }
                $directRoomIds[] = $directRoom->id;
                $peerNames[] = $peer->name;
            }

            if ($primaryRoom !== null) {
                $successText = count($peerNames) === 1
                    ? "Pesan masuk ke {$peerNames[0]}."
                    : 'Pesan personal terkirim ke ' . count($peerNames) . ' orang (' . implode(', ', $peerNames) . ').';

                if ($request->expectsJson()) {
                    $isOp = $user->hasAnyRole(UserRole::Owner, UserRole::Karyawan);
                    $loaded = DailyTaskMessage::query()
                        ->with([
                            'sender:id,name,role,is_active,avatar_path,avatar_preset,updated_at',
                            'replyTo.sender:id,name',
                            'decisionMarker:id,name',
                        ])
                        ->whereIn('id', array_map(fn(DailyTaskMessage $m): int => $m->id, $primaryCreatedMessages))
                        ->orderBy('id')
                        ->get();

                    return response()->json([
                        'ok' => true,
                        'task_id' => $primaryRoom->id,
                        'task_ids' => $directRoomIds,
                        'room_kind' => DailyTask::KIND_DIRECT,
                        'is_system_room' => false,
                        'messages' => $loaded->map(
                            fn(DailyTaskMessage $m): array => $this->presentMessage($m, $user, $primaryRoom, false, $isOp)
                        )->values()->all(),
                        'flash_success' => $successText,
                    ]);
                }

                return back()
                    ->with('created_task_id', $primaryRoom->id)
                    ->with('created_task_ids', $directRoomIds)
                    ->with('success', $successText);
            }
        }

        $task = DailyTask::query()->create([
            'created_by' => $user->id,
            'assigned_to' => $recipientIds->count() === 1 ? $recipientIds->first() : null,
            'is_private' => true,
            'room_kind' => $recipientIds->count() > 1 ? DailyTask::KIND_GROUP : DailyTask::KIND_TASK,
            'is_daily_routine' => (bool) ($validated['is_daily_routine'] ?? false),
            'title' => $rawTitle,
            'description' => $rawDesc !== '' ? $rawDesc : null,
            'category' => $validated['category'] ?? 'operasional',
            'priority' => $validated['priority'] ?? ($isPinned ? TaskPriority::High->value : TaskPriority::Normal->value),
            'status' => TaskStatus::Pending,
            'task_date' => $startDate,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'start_time' => isset($validated['start_time']) && trim($validated['start_time']) !== '' ? trim($validated['start_time']) : null,
            'due_time' => isset($validated['due_time']) && trim($validated['due_time']) !== '' ? trim($validated['due_time']) : null,
            'is_pinned_note' => $isPinned,
            'source_path' => $sourcePath,
            'source_label' => $sourceLabel,
        ]);

        if ($isPrivate) {
            $task->recipients()->syncWithoutDetaching($recipientIds->all());
        }

        // Setiap file menjadi satu pesan, pesan pertama membawa isi catatan.
        $lastMsgId = null;
        foreach ($files as $i => $file) {
            $lastMsgId = DailyTaskMessage::query()->create([
                'daily_task_id' => $task->id,
                'user_id' => $user->id,
                'message' => $i === 0 ? ($rawDesc !== '' ? $rawDesc : $rawTitle) : 'Lampiran: ' . $file->getClientOriginalName(),
                'message_type' => 'reply',
                'is_daily_note' => $isPinned && $i === 0,
                ...$this->storeAttachment($file, $task->id),
            ])->id;
        }
        if ($lastMsgId !== null) {
            $this->markTaskReadForUser($task, $user->id, $lastMsgId);
        }

        $title = $rawTitle;
        $this->notifyPrivate($request, $task, "Mengirim NOT pribadi \"{$title}\" untuk Anda");
        $to = $isPrivate
            ? ' untuk ' . User::query()->whereIn('id', $recipientIds)->orderBy('name')->pluck('name')->implode(', ')
            : '';

        $successText = $isPinned
            ? "Note \"{$title}\" berhasil dikirim{$to}."
            : ($isOwner
                ? "Tugas \"{$title}\" berhasil dibuat{$to}."
                : "Note / chat \"{$title}\" berhasil dikirim{$to}.");

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'task_id' => $task->id,
                'is_system_room' => false,
                'flash_success' => $successText,
            ]);
        }

        return back()->with('created_task_id', $task->id)->with('success', $successText);
    }

    /** Owner membuat ulang ringkasan mingguan (default minggu lalu, atau minggu ini bila scope=current). */
    public function regenerateRecap(Request $request, WeeklyRecapService $recaps): RedirectResponse
    {
        $request->attributes->set('activity_skip', true);
        $scope = (string) $request->input('scope', 'last');
        $weekStart = $scope === 'current'
            ? now(self::TZ)->startOfWeek(Carbon::MONDAY)->startOfDay()
            : null;
        $recap = $recaps->generate($weekStart, true);

        return redirect("/tasks?recap={$recap->id}")->with('success', "Ringkasan mingguan {$recap->label()} sudah diperbarui.");
    }

    /**
     * Halaman khusus 1 ruang chat permanen "Semua Orang" (Admin, Owner, Karyawan).
     * Admin hanya mengakses halaman ini tanpa melihat NOT tugas lain.
     */
    public function teamChat(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $todayWib = now(self::TZ)->toDateString();
        $relations = $this->taskRelations($user);
        $room = DailyTask::ensureGlobalRoom();
        abort_if($room === null, 404);

        $room->load($relations);
        $notGroups = app(NotGroupService::class);
        if (! app()->runningUnitTests()) {
            $notGroups->ensure();
            $notGroups->enrollUser($user);
        } else {
            $notGroups->syncExistingGroupNames();
        }
        $this->markTaskReadForUser($room, $user->id);

        $customGroups = DailyTask::query()
            ->where('room_kind', DailyTask::KIND_GROUP)
            ->visibleTo($user)
            ->with($relations)
            ->orderByLatestActivity()
            ->get()
            ->map(fn(DailyTask $g): array => $this->presentTask($g, $user, $todayWib, useTeamAttachmentRoute: true))
            ->values()
            ->all();
        $customGroups = \App\Services\Not\NotGroupService::pinDailyFirst($customGroups);

        $canCreateGroup = $user->userRole() === UserRole::Administrator;
        $groupMembers = $canCreateGroup
            ? User::query()
                ->where('is_active', true)
                ->where('id', '!=', $user->id)
                ->orderByRaw("CASE role WHEN 'owner' THEN 0 WHEN 'administrator' THEN 1 ELSE 2 END")
                ->orderBy('name')
                ->get(['id', 'name', 'role', 'avatar_path', 'avatar_preset', 'updated_at'])
                ->map(fn(User $u): array => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'role_label' => $u->userRole()->label(),
                    'avatar_url' => $u->avatarUrl(),
                    'avatar_preset' => $u->resolvedAvatarPreset(),
                ])
                ->all()
            : [];

        $selectedGroupId = $request->filled('room') ? (int) $request->query('room') : null;

        return Inertia::render('tasks/team-chat', [
            'room' => $this->presentTask($room, $user, $todayWib, useTeamAttachmentRoute: true),
            'groups' => $customGroups,
            'selectedRoomId' => $selectedGroupId,
            'canCreateGroup' => $canCreateGroup,
            'groupMembers' => $groupMembers,
            'todayDate' => $todayWib,
            'assistantInsights' => app(\App\Services\Not\NotReportService::class)->assistantContentLiveSnapshot(),
            'memberCount' => User::query()->where('is_active', true)->count(),
            'categories' => self::CATEGORIES,
            'employees' => $user->hasAnyRole(UserRole::Owner, UserRole::Karyawan)
                ? User::query()
                    ->where('is_active', true)
                    ->whereIn('role', [UserRole::Owner->value, UserRole::Karyawan->value])
                    ->orderByRaw("CASE WHEN role = 'owner' THEN 0 ELSE 1 END")
                    ->orderBy('name')
                    ->get(['id', 'name', 'role', 'avatar_path', 'avatar_preset', 'updated_at'])
                    ->map(fn(User $u): array => [
                        'id' => $u->id,
                        'name' => $u->name,
                        'role_label' => $u->userRole()->label(),
                        'avatar_url' => $u->avatarUrl(),
                        'avatar_preset' => $u->resolvedAvatarPreset(),
                    ])
                    ->all()
                : [],
        ]);
    }

    /** Khusus Administrator: membuat grup chat baru (bisa memilih beberapa anggota tim). */
    public function storeGroup(Request $request): RedirectResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->userRole() === UserRole::Administrator, 403, 'Hanya Administrator yang dapat membuat grup chat baru.');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'member_ids' => ['required', 'array', 'min:1', 'max:50'],
            'member_ids.*' => ['integer', 'distinct', Rule::exists('users', 'id')->where('is_active', true)],
            'description' => ['nullable', 'string', 'max:500'],
        ], [
            'name.required' => 'Nama grup wajib diisi.',
            'member_ids.required' => 'Pilih minimal satu anggota untuk grup ini.',
            'member_ids.min' => 'Pilih minimal satu anggota untuk grup ini.',
        ]);

        $today = now(self::TZ)->toDateString();
        $memberIds = collect($validated['member_ids'])
            ->map(fn($id): int => (int) $id)
            ->reject(fn(int $id): bool => $id === $user->id)
            ->unique()
            ->values();

        if ($memberIds->isEmpty()) {
            return back()->withErrors(['member_ids' => 'Pilih minimal satu anggota lain selain Anda.']);
        }

        $group = DailyTask::query()->create([
            'created_by' => $user->id,
            'assigned_to' => null,
            'is_private' => true,
            'is_system_room' => false,
            'room_kind' => DailyTask::KIND_GROUP,
            'is_daily_routine' => false,
            'title' => trim((string) $validated['name']),
            'description' => isset($validated['description']) && trim((string) $validated['description']) !== ''
                ? trim((string) $validated['description'])
                : null,
            'category' => 'operasional',
            'priority' => TaskPriority::Normal->value,
            'status' => TaskStatus::InProgress->value,
            'task_date' => $today,
            'start_date' => $today,
            'end_date' => $today,
        ]);

        $group->recipients()->syncWithoutDetaching($memberIds->all());
        $this->notifyPrivate($request, $group, "Membuat grup chat \"{$group->title}\" dan mengundang Anda");

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'room_id' => $group->id,
                'flash_success' => "Grup \"{$group->title}\" berhasil dibuat.",
            ]);
        }

        return redirect()
            ->route('team-chat.index', ['room' => $group->id])
            ->with('success', "Grup \"{$group->title}\" berhasil dibuat.");
    }

    /** Khusus Administrator: ubah nama atau anggota grup yang dibuat. */
    public function updateGroup(Request $request, DailyTask $dailyTask): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->userRole() === UserRole::Administrator, 403);
        abort_unless($dailyTask->room_kind === DailyTask::KIND_GROUP && !$dailyTask->is_system_room, 404);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'member_ids' => ['required', 'array', 'min:1', 'max:50'],
            'member_ids.*' => ['integer', 'distinct', Rule::exists('users', 'id')->where('is_active', true)],
        ]);

        $memberIds = collect($validated['member_ids'])
            ->map(fn($id): int => (int) $id)
            ->reject(fn(int $id): bool => $id === $dailyTask->created_by)
            ->unique()
            ->values();

        $dailyTask->forceFill(['title' => trim((string) $validated['name'])])->save();
        $dailyTask->recipients()->sync($memberIds->all());

        return back()->with('success', "Grup \"{$dailyTask->title}\" diperbarui.");
    }

    /** Khusus Administrator: hapus grup kustom yang sudah tidak dipakai. */
    public function destroyGroup(Request $request, DailyTask $dailyTask): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->userRole() === UserRole::Administrator, 403);
        abort_unless($dailyTask->room_kind === DailyTask::KIND_GROUP && !$dailyTask->is_system_room, 404);
        abort_if(app(NotGroupService::class)->isSpecial($dailyTask), 422, 'Grup otomatis ini tidak bisa dihapus. Nama dan anggotanya tetap bisa diubah.');

        $title = $dailyTask->title;
        $this->deleteTaskAndFiles($request, $dailyTask);

        return redirect()->route('team-chat.index')->with('success', "Grup \"{$title}\" telah dihapus.");
    }

    /** Pastikan hanya ruang Semua Orang atau grup Admin yang boleh diakses lewat rute /update-tim/rooms. */
    private function authorizeTeamRoom(User $user, DailyTask $dailyTask): void
    {
        $this->ensureVisible($user, $dailyTask);
        abort_unless($dailyTask->is_system_room || $dailyTask->room_kind === DailyTask::KIND_GROUP, 404);
    }

    public function storeTeamRoomMessage(Request $request, DailyTask $dailyTask): RedirectResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeTeamRoom($user, $dailyTask);

        return $this->appendMessageToTask($request, $user, $dailyTask, allowAdmin: true);
    }

    public function destroyTeamRoomMessage(Request $request, DailyTask $dailyTask, DailyTaskMessage $message): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeTeamRoom($user, $dailyTask);
        abort_if($message->daily_task_id !== $dailyTask->id, 404);
        abort_unless(
            $this->canDeleteMessage($user, $message, $dailyTask),
            403,
            'Pesan hanya bisa dihapus oleh pengirimnya atau Administrator pembuat grup.'
        );

        $this->deleteMessagesBatch($dailyTask, collect([$message]), $request);

        return back()->with('success', 'Pesan di grup telah dihapus.');
    }

    public function promoteTeamRoomMessage(Request $request, DailyTask $dailyTask, DailyTaskMessage $message): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeTeamRoom($user, $dailyTask);

        return $this->promoteMessage($request, $dailyTask, $message);
    }

    public function markTeamRoomRead(Request $request, DailyTask $dailyTask): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeTeamRoom($user, $dailyTask);
        $this->markTaskReadForUser($dailyTask, $user->id);

        return back();
    }

    public function showTeamRoomAttachment(Request $request, DailyTask $dailyTask, DailyTaskMessage $message): BinaryFileResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeTeamRoom($user, $dailyTask);

        return $this->streamAttachmentResponse($request, $dailyTask, $message);
    }

    /** Tambah update terbaru ke ruang permanen "Semua Orang" (Admin, Owner, Karyawan). */
    public function storeTeamMessage(Request $request): RedirectResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $room = DailyTask::ensureGlobalRoom();
        abort_if($room === null, 404);

        return $this->appendMessageToTask($request, $user, $room, allowAdmin: true);
    }

    public function markTeamRead(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $room = DailyTask::ensureGlobalRoom();
        if ($room !== null) {
            $this->markTaskReadForUser($room, $user->id);
        }

        return back();
    }

    public function showTeamAttachment(Request $request, DailyTaskMessage $message): BinaryFileResponse
    {
        $room = DailyTask::ensureGlobalRoom();
        abort_if($room === null, 404);

        return $this->streamAttachmentResponse($request, $room, $message);
    }

    /** Pemeriksaan ringan real-time untuk halaman /tasks & /update-tim (anti-flicker, hemat bandwidth). */
    public function livePulse(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $isAdminOnly = $user->userRole() === UserRole::Administrator;

        $assistantRoomIds = app(NotGroupService::class)->assistantRoomIds();
        $incomingFilter = function ($q) use ($user, $assistantRoomIds): void {
            $q->where('user_id', '!=', $user->id);
            if ($assistantRoomIds !== []) {
                $q->orWhere(fn ($b) => $b->where('message_type', 'status_update')->whereIn('daily_task_id', $assistantRoomIds));
            }
        };

        if ($isAdminOnly) {
            DailyTask::ensureGlobalRoom();
            $adminRoomScope = fn($q) => $q->visibleTo($user)->where(fn($sub) => $sub
                ->where('is_system_room', true)
                ->orWhere('room_kind', DailyTask::KIND_GROUP));
            $taskAgg = DailyTask::query()
                ->where($adminRoomScope)
                ->selectRaw('COUNT(*) as cnt, COALESCE(MAX(updated_at), "") as max_upd')
                ->first();
            $msgAgg = DailyTaskMessage::query()
                ->whereHas('task', $adminRoomScope)
                ->selectRaw('COUNT(*) as cnt, COALESCE(MAX(id), 0) as max_id')
                ->first();
            $otherLatestMsgId = (int) (DailyTaskMessage::query()
                ->whereHas('task', $adminRoomScope)
                ->where($incomingFilter)
                ->max('id') ?? 0);

            $latestMsgId = (int) ($msgAgg->max_id ?? 0);
            $msgCount = (int) ($msgAgg->cnt ?? 0);
            $tasksCount = (int) ($taskAgg->cnt ?? 0);
            $latestUpdated = (string) ($taskAgg->max_upd ?? '');
            $fingerprint = "{$latestMsgId}:{$msgCount}:{$tasksCount}:{$latestUpdated}";
        } else {
            $taskAgg = DailyTask::query()
                ->visibleTo($user)
                ->selectRaw('COUNT(*) as cnt, COALESCE(MAX(updated_at), "") as max_upd')
                ->first();
            $msgAgg = DailyTaskMessage::query()
                ->whereHas('task', fn($q) => $q->visibleTo($user))
                ->selectRaw('COUNT(*) as cnt, COALESCE(MAX(id), 0) as max_id')
                ->first();
            $otherLatestMsgId = (int) (DailyTaskMessage::query()
                ->whereHas('task', fn($q) => $q->visibleTo($user))
                ->where($incomingFilter)
                ->max('id') ?? 0);

            $latestMsgId = (int) ($msgAgg->max_id ?? 0);
            $msgCount = (int) ($msgAgg->cnt ?? 0);
            $tasksCount = (int) ($taskAgg->cnt ?? 0);
            $latestUpdated = (string) ($taskAgg->max_upd ?? '');
            $fingerprint = "{$latestMsgId}:{$msgCount}:{$tasksCount}:{$latestUpdated}";
        }

        // Tab Jadwal Live dan Jadwal Konten ikut tahu saat orang lain mengubah jadwal.
        $fingerprint .= match ($request->query('mode')) {
            'live' => ':live-' . LiveScheduleLog::query()->max('id'),
            'content' => ':content-' . ContentPlannerLog::query()->max('id') . '-' . ContentPlannerItem::query()->max('updated_at'),
            'upload' => ':upload-' . \App\Services\Social\UploadPageService::fingerprint(),
            default => '',
        };

        $nowWib = now(self::TZ);

        return response()->json([
            'fingerprint' => $fingerprint,
            'other_latest_msg_id' => $otherLatestMsgId,
            'server_now_iso' => $nowWib->toIso8601String(),
            'server_clock' => $nowWib->copy()->locale('id')->translatedFormat('l, d M Y · H:i:s') . ' WIB',
        ]);
    }

    /** Pemilik pesan di ruang chat permanen "Semua Orang" boleh menghapus pesannya sendiri. */
    public function destroyTeamMessage(Request $request, DailyTaskMessage $message): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $room = DailyTask::ensureGlobalRoom();
        abort_if($room === null, 404);
        abort_if($message->daily_task_id !== $room->id, 404);
        abort_unless($this->canDeleteMessage($user, $message, $room), 403, 'Di grup chat permanen, pesan hanya bisa dihapus oleh orang yang mengirimnya.');

        $this->deleteMessagesBatch($room, collect([$message]), $request);

        return back()->with('success', 'Pesan Anda di grup permanen telah dihapus.');
    }

    /** Jadikan pesan apa pun di Chat Permanen langsung masuk ke NOT Harian / Hari Ini + Bagian target. */
    public function promoteTeamMessage(Request $request, DailyTaskMessage $message): RedirectResponse
    {
        $room = DailyTask::ensureGlobalRoom();
        abort_if($room === null, 404);

        return $this->promoteMessage($request, $room, $message);
    }

    /**
     * Jadikan sebuah pesan chat (termasuk dari Chat Permanen bila ada urgensi)
     * masuk ke bagian NOT (Harian / Hari Ini + Bagian target).
     */
    public function promoteMessage(Request $request, DailyTask $dailyTask, DailyTaskMessage $message): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->ensureVisible($user, $dailyTask);
        abort_if($message->daily_task_id !== $dailyTask->id, 404);
        if (!$dailyTask->is_system_room && $dailyTask->room_kind !== DailyTask::KIND_GROUP) {
            abort_unless($user->hasAnyRole(UserRole::Owner, UserRole::Karyawan), 403);
        }

        $validated = $request->validate([
            'scope' => ['nullable', Rule::in(['daily', 'today'])],
            'category' => ['required', Rule::in(array_column(self::CATEGORIES, 'value'))],
            'priority' => ['nullable', Rule::enum(TaskPriority::class)],
            'title' => ['nullable', 'string', 'max:140'],
            'recipient_ids' => ['nullable', 'array'],
            'recipient_ids.*' => [
                'integer',
                Rule::exists('users', 'id')
                    ->where('is_active', true)
                    ->whereIn('role', [UserRole::Owner->value, UserRole::Karyawan->value]),
            ],
        ]);

        $scope = (string) ($validated['scope'] ?? 'today');
        $rawText = trim((string) ($message->message ?? ''));
        $customTitle = trim((string) ($validated['title'] ?? ''));
        $fallbackText = $message->attachment_name ? 'Lampiran: ' . $message->attachment_name : 'Instruksi NOT';
        $catText = $this->categoryLabel($validated['category']);
        $prioLabel = isset($validated['priority']) && $validated['priority'] === TaskPriority::Urgent->value ? ' · Urgen' : '';

        $recIds = collect($validated['recipient_ids'] ?? [])
            ->map(fn($id): int => (int) $id)
            ->reject(fn(int $id): bool => $id === $user->id)
            ->unique()
            ->values();

        // Tidak pernah membuat room NOT baru dengan judul:
        // - Jika ceklis 1 atau beberapa orang -> langsung masuk ke Personal Chat yang sudah ada masing-masing.
        // - Jika Semua Tim (tanpa ceklis orang) -> ditandai langsung di ruang chat yang sudah ada.
        $routedRoomId = $dailyTask->id;
        $peerNames = [];

        if ($recIds->isNotEmpty()) {
            $peers = User::query()
                ->where('is_active', true)
                ->whereIn('role', [UserRole::Owner->value, UserRole::Karyawan->value])
                ->whereIn('id', $recIds->all())
                ->get()
                ->keyBy('id');

            $bodyText = $rawText !== '' ? $rawText : $fallbackText;
            $headerLine = $customTitle !== '' ? "[NOT · {$catText}{$prioLabel}] {$customTitle}" : "[NOT · {$catText}{$prioLabel}]";
            $composed = "{$headerLine}\n{$bodyText}";
            $primaryDirectId = null;

            foreach ($recIds as $peerId) {
                /** @var User|null $peer */
                $peer = $peers->get($peerId);
                if ($peer === null) {
                    continue;
                }

                $directRoom = DailyTask::findOrCreateDirectRoom($user, $peer, $validated['category']);
                DailyTaskRead::query()
                    ->where('daily_task_id', $directRoom->id)
                    ->whereNotNull('hidden_at')
                    ->update(['hidden_at' => null]);

                $attachment = [];
                if ($message->attachment_path !== null && Storage::disk('local')->exists((string) $message->attachment_path)) {
                    $ext = pathinfo((string) $message->attachment_path, PATHINFO_EXTENSION);
                    $newPath = "task-attachments/{$directRoom->id}/" . Str::random(40) . ($ext !== '' ? '.' . $ext : '');
                    Storage::disk('local')->copy((string) $message->attachment_path, $newPath);
                    $attachment = [
                        'attachment_path' => $newPath,
                        'attachment_name' => $message->attachment_name,
                        'attachment_mime' => $message->attachment_mime,
                        'attachment_size' => $message->attachment_size,
                    ];
                }

                $directMsg = DailyTaskMessage::query()->create([
                    'daily_task_id' => $directRoom->id,
                    'user_id' => $user->id,
                    'message' => $composed,
                    'message_type' => $user->userRole() === UserRole::Karyawan ? 'feedback' : 'reply',
                    'is_daily_note' => true,
                    'routed_scope' => $scope,
                    'routed_category' => $validated['category'],
                    ...$attachment,
                ]);
                $this->markTaskReadForUser($directRoom, $user->id, $directMsg->id);
                $this->notifyPrivate($request, $directRoom, "Mengirim NOT ({$catText}): \"" . Str::limit($bodyText, 75) . '"');

                $primaryDirectId ??= $directRoom->id;
                $peerNames[] = $peer->name;
            }

            if ($primaryDirectId !== null) {
                $routedRoomId = $primaryDirectId;
            }
        }

        $message->timestamps = false;
        $message->forceFill([
            'routed_task_id' => $routedRoomId,
            'routed_scope' => $scope,
            'routed_category' => $validated['category'],
            'is_daily_note' => true,
        ])->saveQuietly();

        $flash = $peerNames !== []
            ? 'NOT masuk ke chat personal ' . implode(', ', $peerNames) . " ({$catText})."
            : "Pesan ditandai sebagai NOT di ruang ini ({$catText}).";

        return back()->with('success', $flash);
    }

    public function togglePin(Request $request, DailyTask $dailyTask): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->userRole() === UserRole::Owner, 403, 'Hanya Owner yang dapat menempel atau melepas Note di banner karyawan.');
        $this->ensureVisible($user, $dailyTask);
        abort_if($dailyTask->is_system_room, 403, 'Ruang chat Semua Orang sudah terpasang permanen.');
        $nextPinned = !$dailyTask->is_pinned_note;
        $dailyTask->update(['is_pinned_note' => $nextPinned]);

        return back()->with(
            'success',
            $nextPinned
            ? "Tugas \"{$dailyTask->title}\" ditempel sebagai Note Halaman Karyawan."
            : "Note \"{$dailyTask->title}\" dilepas dari banner atas Karyawan."
        );
    }

    public function duplicateToday(Request $request, DailyTask $dailyTask): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->ensureVisible($user, $dailyTask);
        abort_if($dailyTask->is_system_room, 403, 'Ruang chat Semua Orang bersifat permanen dan tidak dapat diduplikasi.');

        $copy = DailyTask::query()->create([
            'created_by' => $user->id,
            'assigned_to' => $dailyTask->assigned_to,
            'title' => $dailyTask->title,
            'description' => $dailyTask->description,
            'category' => $dailyTask->category,
            'priority' => $dailyTask->priority,
            'status' => TaskStatus::Pending,
            'task_date' => now(self::TZ)->toDateString(),
            'start_date' => now(self::TZ)->toDateString(),
            'end_date' => now(self::TZ)->toDateString(),
            'due_time' => $dailyTask->due_time,
            'is_pinned_note' => $dailyTask->is_pinned_note,
            'source_path' => $dailyTask->source_path,
            'source_label' => $dailyTask->source_label,
            'is_private' => $dailyTask->is_private,
        ]);
        // Penerima NOT pribadi ikut disalin, pembuat lama ikut menerima bila bukan pembuat baru.
        if ($dailyTask->is_private) {
            $copy->recipients()->syncWithoutDetaching(
                $dailyTask->recipients()->pluck('users.id')
                    ->push($dailyTask->created_by)
                    ->filter(fn($id): bool => $id !== null && (int) $id !== $user->id)
                    ->unique()->values()->all()
            );
        }

        $this->notifyPrivate($request, $copy, "Mengulang NOT pribadi \"{$copy->title}\" untuk hari ini");

        return redirect("/tasks?task={$copy->id}")
            ->with('success', "Tugas \"{$copy->title}\" diulang untuk hari ini.");
    }

    public function updateStatus(Request $request, DailyTask $dailyTask): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->ensureVisible($user, $dailyTask);
        abort_if($dailyTask->is_system_room, 403, 'Ruang chat Semua Orang bersifat permanen dan tidak memiliki status selesai.');
        $this->authorizeTaskAccess($user, $dailyTask);

        $validated = $request->validate([
            'status' => ['required', Rule::enum(TaskStatus::class)],
            'note' => ['nullable', 'string', 'max:1500'],
            'attachment' => $this->attachmentRules(),
        ], [
            ...self::ATTACHMENT_MESSAGES,
        ]);

        $nextStatus = TaskStatus::from($validated['status']);

        if (!$user->canViewFinancialReports() && !in_array($nextStatus, [TaskStatus::InProgress, TaskStatus::Submitted], true)) {
            abort(403, 'Karyawan hanya dapat memperbarui status menjadi Dikerjakan atau Dilaporkan Selesai.');
        }

        $updates = ['status' => $nextStatus];
        if ($nextStatus === TaskStatus::Submitted) {
            $updates['submitted_at'] = now();
        } elseif ($nextStatus === TaskStatus::Completed) {
            $updates['completed_at'] = now();
        }

        $dailyTask->update($updates);

        $note = trim((string) ($validated['note'] ?? ''));
        $attachment = $this->storeAttachment($request->file('attachment'), $dailyTask->id);

        if ($note !== '' || $attachment['attachment_path'] !== null) {
            $fallbackText = $nextStatus === TaskStatus::Submitted
                ? "Bukti selesai: {$attachment['attachment_name']}"
                : "Lampiran status: {$attachment['attachment_name']}";

            DailyTaskMessage::query()->create([
                'daily_task_id' => $dailyTask->id,
                'user_id' => $user->id,
                'message' => $note !== '' ? $note : $fallbackText,
                'message_type' => 'status_update',
                'is_proof' => $nextStatus === TaskStatus::Submitted && $attachment['attachment_path'] !== null,
                ...$attachment,
            ]);
        }

        $this->markTaskReadForUser($dailyTask, $user->id);

        $this->notifyPrivate($request, $dailyTask, "Mengubah status NOT pribadi \"{$dailyTask->title}\" menjadi {$nextStatus->label()}");

        return back()->with('success', "Status tugas diubah menjadi \"{$nextStatus->label()}\".");
    }

    public function storeMessage(Request $request, DailyTask $dailyTask): RedirectResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->ensureVisible($user, $dailyTask);

        return $this->appendMessageToTask($request, $user, $dailyTask, allowAdmin: false);
    }

    /**
     * Menambah jadwal baru langsung dari tab Minggu Ini atau Timeline.
     * Hanya untuk Owner atau staf yang diberi izin Atur jadwal Minggu Ini & Timeline.
     */
    public function storeSchedule(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($this->canManageSchedule($user), 403, 'Hanya Owner atau staf berizin "Atur jadwal Minggu Ini & Timeline" yang boleh menambah jadwal.');

        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:180', 'required_without:description'],
            'description' => ['nullable', 'string', 'max:3000'],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'start_time' => ['nullable', 'date_format:H:i'],
            'due_time' => ['nullable', 'date_format:H:i'],
            'category' => ['nullable', Rule::in(array_column(self::CATEGORIES, 'value'))],
            'priority' => ['nullable', Rule::enum(TaskPriority::class)],
            'is_daily_routine' => ['nullable', 'boolean'],
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'recipient_ids' => ['nullable', 'array', 'max:50'],
            'recipient_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('users', 'id')
                    ->where('is_active', true)
                    ->whereIn('role', [UserRole::Owner->value, UserRole::Karyawan->value])
            ],
        ], [
            'title.required_without' => 'Tulis judul atau catatan jadwal terlebih dahulu.',
            'end_date.after_or_equal' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.',
            'recipient_ids.*.exists' => 'Penerima tidak ditemukan atau sudah tidak aktif.',
        ]);

        $startDate = (string) $validated['start_date'];
        $endDate = (string) ($validated['end_date'] ?? $startDate);
        $startTime = $validated['start_time'] ?? null;
        $dueTime = $validated['due_time'] ?? null;

        if ($startDate === $endDate && $startTime !== null && $dueTime !== null && $dueTime < $startTime) {
            return back()->withErrors([
                'due_time' => 'Jam selesai tidak boleh sebelum jam mulai pada hari yang sama.',
            ]);
        }

        $rawDesc = isset($validated['description'])
            ? trim(app(VideoLinkService::class)->expandShortLinks((string) $validated['description']))
            : '';
        $rawTitle = trim((string) ($validated['title'] ?? ''));
        if ($rawTitle === '') {
            $firstLine = trim((string) preg_split('/\r?\n/', $rawDesc)[0]);
            $rawTitle = $firstLine !== '' ? Str::limit($firstLine, 75, '...') : 'Jadwal Kerja';
        }

        $recipientIds = collect($validated['recipient_ids'] ?? [])
            ->when(isset($validated['assigned_to']), fn($c) => $c->push($validated['assigned_to']))
            ->map(fn($id): int => (int) $id)
            ->reject(fn(int $id): bool => $id === $user->id)
            ->unique()
            ->values();
        $isPrivate = $recipientIds->isNotEmpty();

        $task = DailyTask::query()->create([
            'created_by' => $user->id,
            'assigned_to' => $recipientIds->count() === 1 ? $recipientIds->first() : null,
            'is_private' => $isPrivate,
            'is_daily_routine' => (bool) ($validated['is_daily_routine'] ?? false),
            'title' => $rawTitle,
            'description' => $rawDesc !== '' ? $rawDesc : null,
            'category' => $validated['category'] ?? 'operasional',
            'priority' => $validated['priority'] ?? TaskPriority::Normal->value,
            'status' => TaskStatus::Pending,
            'task_date' => $startDate,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'start_time' => $startTime,
            'due_time' => $dueTime,
            'source_path' => '/tasks?mode=week',
            'source_label' => 'Minggu Ini',
        ]);

        if ($isPrivate) {
            $task->recipients()->syncWithoutDetaching($recipientIds->all());
            $this->notifyPrivate($request, $task, "Menambahkan jadwal \"{$rawTitle}\" untuk Anda");
        }

        return back()->with('success', "Jadwal \"{$rawTitle}\" berhasil ditambahkan.");
    }

    /** Mengatur tanggal, jam, serta detail NOT dari Minggu Ini atau Timeline. */
    public function updateSchedule(Request $request, DailyTask $dailyTask): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->ensureVisible($user, $dailyTask);
        abort_if($dailyTask->is_system_room, 403, 'Ruang chat Semua Orang tidak memiliki jadwal tugas.');
        abort_unless($this->canSchedule($user, $dailyTask), 403, 'Jadwal hanya bisa diubah oleh Owner atau orang yang diberi izin "Atur jadwal Minggu Ini & Timeline".');

        $validated = $request->validate([
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'start_time' => ['nullable', 'date_format:H:i'],
            'due_time' => ['nullable', 'date_format:H:i'],
            'title' => ['nullable', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:3000'],
            'category' => ['nullable', Rule::in(array_column(self::CATEGORIES, 'value'))],
            'priority' => ['nullable', Rule::enum(TaskPriority::class)],
            'is_daily_routine' => ['nullable', 'boolean'],
            'recipient_ids' => ['nullable', 'array', 'max:50'],
            'recipient_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('users', 'id')
                    ->where('is_active', true)
                    ->whereIn('role', [UserRole::Owner->value, UserRole::Karyawan->value])
            ],
        ], [
            'end_date.after_or_equal' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.',
            'recipient_ids.*.exists' => 'Penerima tidak ditemukan atau sudah tidak aktif.',
        ]);

        $startTime = array_key_exists('start_time', $validated) ? $validated['start_time'] : $dailyTask->start_time;
        $dueTime = array_key_exists('due_time', $validated) ? $validated['due_time'] : $dailyTask->due_time;

        if ($validated['start_date'] === $validated['end_date'] && $startTime !== null && $dueTime !== null && $dueTime < $startTime) {
            return back()->withErrors([
                'due_time' => 'Jam selesai tidak boleh sebelum jam mulai pada hari yang sama.',
            ]);
        }

        $updates = [
            'task_date' => $validated['start_date'],
            'start_date' => $validated['start_date'],
            'end_date' => $validated['end_date'],
            'start_time' => $startTime,
            'due_time' => $dueTime,
        ];

        if (array_key_exists('title', $validated) && trim((string) $validated['title']) !== '') {
            $updates['title'] = trim((string) $validated['title']);
        }
        if (array_key_exists('description', $validated)) {
            $desc = trim((string) ($validated['description'] ?? ''));
            $updates['description'] = $desc !== '' ? $desc : null;
        }
        if (array_key_exists('category', $validated) && $validated['category'] !== null) {
            $updates['category'] = $validated['category'];
        }
        if (array_key_exists('priority', $validated) && $validated['priority'] !== null) {
            $updates['priority'] = $validated['priority'];
        }
        if (array_key_exists('is_daily_routine', $validated)) {
            $updates['is_daily_routine'] = (bool) $validated['is_daily_routine'];
        }

        if ($request->has('recipient_ids')) {
            $recipientIds = collect($validated['recipient_ids'] ?? [])
                ->map(fn($id): int => (int) $id)
                ->reject(fn(int $id): bool => $id === $dailyTask->created_by)
                ->unique()
                ->values();
            $updates['is_private'] = $recipientIds->isNotEmpty();
            $updates['assigned_to'] = $recipientIds->count() === 1 ? $recipientIds->first() : null;
            $dailyTask->update($updates);
            $dailyTask->recipients()->sync($recipientIds->all());
        } else {
            $dailyTask->update($updates);
        }

        return back()->with('success', "Jadwal \"{$dailyTask->title}\" diperbarui.");
    }

    /** Tanda Note pada pesan bisa dilepas oleh pengirimnya atau Owner. */
    public function toggleNote(Request $request, DailyTask $dailyTask, DailyTaskMessage $message): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->ensureVisible($user, $dailyTask);
        abort_if($message->daily_task_id !== $dailyTask->id, 404);
        abort_unless($user->canViewFinancialReports() || $message->user_id === $user->id, 403);

        $message->timestamps = false;
        $message->forceFill(['is_daily_note' => !$message->is_daily_note])->saveQuietly();

        return back()->with('success', $message->is_daily_note ? 'Pesan disimpan di Note.' : 'Pesan dilepas dari Note.');
    }

    /**
     * Data Minggu Ini dan Timeline: NOT yang jadwalnya beririsan dengan rentang tampilan.
     *
     * @return array<string, mixed>
     */
    private function schedulePayload(Request $request, User $user, string $mode, string $todayWib): array
    {
        $rawSpan = (int) $request->query('span', $mode === 'week' ? 7 : 14);
        $span = in_array($rawSpan, self::SPANS, true) ? $rawSpan : ($mode === 'week' ? 7 : 14);

        $fromRaw = (string) $request->query('from', '');
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromRaw) === 1
            ? Carbon::parse($fromRaw, self::TZ)
            : Carbon::parse($todayWib, self::TZ);
        $from = $from->startOfWeek(Carbon::MONDAY);
        $to = $from->copy()->addDays($span - 1);

        $assignee = (string) $request->query('assignee', 'all');

        $items = DailyTask::query()
            ->visibleTo($user)
            ->tasksOnly()
            ->with(['assignee:id,name', 'creator:id,name', 'recipients:id,name'])
            ->where(fn($q) => $q
                ->where(fn($r) => $r->whereDate('start_date', '<=', $to->toDateString())->whereDate('end_date', '>=', $from->toDateString()))
                ->orWhere('is_daily_routine', true))
            ->when($assignee === 'team', fn($q) => $q->whereNull('assigned_to')->where('is_private', false))
            ->when($assignee === 'private', fn($q) => $q->where('is_private', true))
            ->when($assignee === 'mine', fn($q) => $q->where(fn($s) => $s
                ->where(fn($team) => $team->whereNull('assigned_to')->where('is_private', false))
                ->orWhereHas('recipients', fn($r) => $r->whereKey($user->id))))
            ->when(ctype_digit($assignee), fn($q) => $q->whereHas('recipients', fn($r) => $r->whereKey((int) $assignee)))
            ->orderBy('start_date')
            ->orderByRaw('CASE WHEN COALESCE(start_time, due_time) IS NULL THEN 1 ELSE 0 END')
            ->orderByRaw('COALESCE(start_time, due_time)')
            ->limit(400)
            ->get()
            ->map(fn(DailyTask $t): array => [
                'id' => $t->id,
                'title' => $t->title,
                'description' => $t->description,
                'status' => $t->status->value,
                'status_label' => $t->status->label(),
                'priority' => $t->priority->value,
                'category' => $t->category,
                'category_label' => $this->categoryLabel($t->category),
                'start_date' => ($t->start_date ?? $t->task_date)->toDateString(),
                'end_date' => ($t->end_date ?? $t->task_date)->toDateString(),
                'start_time' => $t->start_time,
                'due_time' => $t->due_time,
                'assigned_to' => $t->assigned_to,
                'assignee_name' => $this->audienceLabel($t),
                'recipient_ids' => $t->recipients->pluck('id')->map(fn($id): int => (int) $id)->values()->all(),
                'is_daily_routine' => (bool) $t->is_daily_routine,
                'is_private' => (bool) $t->is_private,
                'creator_name' => $t->creator?->name ?? 'Owner',
                'is_overdue' => $this->isOverdue($t, $todayWib),
                'can_act' => $this->canActOnTask($user, $t),
                'can_schedule' => $this->canSchedule($user, $t),
            ])
            ->values()
            ->all();

        $groupsSvc = app(NotGroupService::class);
        $rangeStartUtc = $from->copy()->startOfDay()->utc();
        $rangeEndUtc = $to->copy()->endOfDay()->utc();

        $assistantRoom = $groupsSvc->room(NotGroupService::DAILY);
        $assistantRoomVisible = $assistantRoom !== null && $assistantRoom->isVisibleTo($user);
        $assistantReports = $assistantRoomVisible
            ? DailyTaskMessage::query()
                ->where('daily_task_id', $assistantRoom->id)
                ->whereBetween('created_at', [$rangeStartUtc, $rangeEndUtc])
                ->latest('created_at')
                ->latest('id')
                ->limit(150)
                ->get(['id', 'daily_task_id', 'message', 'message_type', 'created_at'])
                ->map(function (DailyTaskMessage $m): array {
                    $atWib = $m->created_at?->copy()->timezone(self::TZ);
                    $meta = NotGroupService::classifyAssistantMessage((string) $m->message);

                    return [
                        'id' => $m->id,
                        'task_id' => $m->daily_task_id,
                        'date_wib' => $atWib?->toDateString() ?? '',
                        'day_label' => $atWib ? $atWib->translatedFormat('D, j M') : '',
                        'time_wib' => $atWib ? $atWib->format('H:i') : '',
                        'kind' => $meta['kind'],
                        'kind_label' => $meta['label'],
                        'title' => $meta['title'],
                        'body' => (string) $m->message,
                    ];
                })
                ->values()
                ->all()
            : [];

        $techRoom = $groupsSvc->room(NotGroupService::IT);
        $techRoomVisible = $techRoom !== null && $techRoom->isVisibleTo($user);
        $technicalIssues = $techRoomVisible
            ? DailyTaskMessage::query()
                ->with('sender:id,name,role')
                ->where('daily_task_id', $techRoom->id)
                ->where('message_type', '!=', 'status_update')
                ->whereBetween('created_at', [$rangeStartUtc, $rangeEndUtc])
                ->latest('created_at')
                ->latest('id')
                ->limit(150)
                ->get(['id', 'daily_task_id', 'user_id', 'message', 'attachment_name', 'attachment_path', 'created_at'])
                ->map(function (DailyTaskMessage $m): array {
                    $atWib = $m->created_at?->copy()->timezone(self::TZ);

                    return [
                        'id' => $m->id,
                        'task_id' => $m->daily_task_id,
                        'date_wib' => $atWib?->toDateString() ?? '',
                        'day_label' => $atWib ? $atWib->translatedFormat('D, j M') : '',
                        'time_wib' => $atWib ? $atWib->format('H:i') : '',
                        'sender_name' => $m->sender?->name ?? 'Tim',
                        'sender_role' => $m->sender?->userRole()->value ?? 'karyawan',
                        'sender_role_label' => $m->sender?->userRole()->label() ?? 'Karyawan',
                        'message' => trim((string) ($m->message ?: ($m->attachment_name ? "Lampiran: {$m->attachment_name}" : 'Lampiran'))),
                        'has_attachment' => $m->attachment_path !== null,
                        'attachment_name' => $m->attachment_name,
                    ];
                })
                ->values()
                ->all()
            : [];

        $fromIso = $from->toDateString();
        $toIso = $to->toDateString();

        // 1. Jadwal LIVE (gabungan slot jadwal host + jadwal live terjadwal)
        $liveSchedules = [];
        if (Schema::hasTable('live_host_slots')) {
            $slots = LiveHostSlot::query()
                ->with('crew:id,name,role')
                ->whereBetween('slot_date', [$fromIso, $toIso])
                ->where('lane', '!=', 'break')
                ->orderBy('slot_date')
                ->orderBy('start_hour')
                ->limit(200)
                ->get();

            foreach ($slots as $slot) {
                $slotDate = $slot->slot_date?->toDateString() ?? $fromIso;
                $atDay = Carbon::parse($slotDate, self::TZ);
                $laneKey = strtolower((string) $slot->lane);
                $laneLabel = HostLiveScheduleService::LANES[$laneKey] ?? ucfirst((string) $slot->lane);
                $platform = str_contains($laneKey, 'shopee') ? 'shopee' : (str_contains($laneKey, 'tiktok') ? 'tiktok' : $laneKey);
                $hostName = $slot->crew?->name ?? 'Host';
                $startTime = sprintf('%02d:00', (int) $slot->start_hour);
                $endTime = sprintf('%02d:00', (int) $slot->end_hour);

                $liveSchedules[] = [
                    'id' => 'slot-'.$slot->id,
                    'source' => 'host_slot',
                    'date_wib' => $slotDate,
                    'day_label' => $atDay->translatedFormat('D, j M'),
                    'start_time' => $startTime,
                    'time_label' => "{$startTime}–{$endTime} WIB",
                    'platform' => $platform,
                    'lane_label' => $laneLabel,
                    'host_name' => $hostName,
                    'title' => "{$laneLabel} · {$hostName}",
                    'location' => $slot->location,
                    'note' => $slot->note,
                    'status' => 'scheduled',
                    'status_label' => 'Terjadwal',
                    'live_url' => null,
                ];
            }
        }

        if (Schema::hasTable('live_schedules')) {
            $plannedLives = LiveSchedule::query()
                ->whereBetween('scheduled_at', [$rangeStartUtc, $rangeEndUtc])
                ->where('status', '!=', 'cancelled')
                ->orderBy('scheduled_at')
                ->limit(150)
                ->get();

            foreach ($plannedLives as $ls) {
                $atWib = $ls->scheduled_at?->copy()->timezone(self::TZ);
                if ($atWib === null) {
                    continue;
                }
                $startTime = $atWib->format('H:i');
                $endWib = $ls->planned_minutes ? $atWib->copy()->addMinutes((int) $ls->planned_minutes) : null;
                $timeLabel = $endWib !== null
                    ? "{$startTime}–{$endWib->format('H:i')} WIB"
                    : "{$startTime} WIB";
                $platform = strtolower((string) ($ls->platform ?: 'tiktok'));
                $hostName = trim((string) ($ls->host_name ?: 'Host'));
                $statusVal = strtolower((string) ($ls->status ?: 'scheduled'));
                $statusLabel = match ($statusVal) {
                    'live', 'running', 'active' => 'Sedang LIVE',
                    'completed', 'done', 'ended' => 'Selesai',
                    default => 'Terjadwal',
                };

                $liveSchedules[] = [
                    'id' => 'live-'.$ls->id,
                    'source' => 'live_schedule',
                    'date_wib' => $atWib->toDateString(),
                    'day_label' => $atWib->translatedFormat('D, j M'),
                    'start_time' => $startTime,
                    'time_label' => $timeLabel,
                    'platform' => $platform,
                    'lane_label' => strtoupper($platform).' LIVE',
                    'host_name' => $hostName,
                    'title' => trim((string) ($ls->title ?: "LIVE {$hostName}")),
                    'location' => null,
                    'note' => $ls->planned_minutes ? "Rencana durasi {$ls->planned_minutes} menit" : null,
                    'status' => $statusVal,
                    'status_label' => $statusLabel,
                    'live_url' => $ls->live_url,
                ];
            }
        }

        usort($liveSchedules, static fn (array $a, array $b): int => [$a['date_wib'], $a['start_time']] <=> [$b['date_wib'], $b['start_time']]);

        // 2. Jadwal Konten (Content Planner)
        $contentPlans = [];
        if (Schema::hasTable('content_planner_items')) {
            $plans = ContentPlannerItem::query()
                ->with('creator:id,name')
                ->where(function ($q) use ($fromIso, $toIso): void {
                    $q->whereBetween('post_date', [$fromIso, $toIso])
                        ->orWhereBetween('work_date', [$fromIso, $toIso])
                        ->orWhere(function ($spanQ) use ($fromIso, $toIso): void {
                            $spanQ->whereNotNull('work_date')
                                ->whereNotNull('post_date')
                                ->whereDate('work_date', '<=', $toIso)
                                ->whereDate('post_date', '>=', $fromIso);
                        });
                })
                ->orderByRaw('COALESCE(post_date, work_date) ASC')
                ->orderBy('post_time')
                ->limit(200)
                ->get();

            foreach ($plans as $cp) {
                $postDate = $cp->post_date?->toDateString();
                $workDate = $cp->work_date?->toDateString();
                $startDate = $workDate ?? $postDate;
                $endDate = $postDate ?? $workDate;
                if ($startDate === null || $endDate === null) {
                    continue;
                }
                if ($endDate < $startDate) {
                    [$startDate, $endDate] = [$endDate, $startDate];
                }

                $contentPlans[] = [
                    'id' => $cp->id,
                    'title' => trim((string) ($cp->title ?: 'Konten Terjadwal')),
                    'creator_name' => trim((string) ($cp->creator_name ?: ($cp->creator?->name ?? 'Tim Konten'))),
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'post_date' => $postDate,
                    'work_date' => $workDate,
                    'post_time' => $cp->post_time ? substr((string) $cp->post_time, 0, 5) : null,
                    'platforms' => array_values(array_filter(array_map('strval', (array) ($cp->platforms ?? [])))),
                    'content_type' => $cp->content_type ? (string) $cp->content_type : null,
                    'status' => (string) ($cp->status ?: 'SCHEDULED'),
                    'approval_status' => $cp->approval_status ? (string) $cp->approval_status : null,
                    'hook' => $cp->hook ? (string) $cp->hook : null,
                    'caption' => $cp->caption ? (string) $cp->caption : null,
                    'post_link' => $cp->post_link ? (string) $cp->post_link : null,
                    'video_link' => $cp->video_link ? (string) $cp->video_link : null,
                    'note' => $cp->note ? (string) $cp->note : null,
                ];
            }
        }

        // 3. Upload Konten Terjadwal Meta (IG, FB, Threads) dan TikTok
        $uploadSchedules = [];
        if (Schema::hasTable('social_posts')) {
            $socialPosts = SocialPost::query()
                ->with('item:id,title')
                ->where('status', '!=', SocialPost::CANCELLED)
                ->where(function ($q) use ($rangeStartUtc, $rangeEndUtc): void {
                    $q->whereBetween('scheduled_at', [$rangeStartUtc, $rangeEndUtc])
                        ->orWhereBetween('published_at', [$rangeStartUtc, $rangeEndUtc]);
                })
                ->orderByRaw('COALESCE(scheduled_at, published_at) ASC')
                ->limit(200)
                ->get();

            foreach ($socialPosts as $sp) {
                $atWib = ($sp->scheduled_at ?? $sp->published_at)?->copy()->timezone(self::TZ);
                if ($atWib === null) {
                    continue;
                }
                $statusLabel = match ($sp->status) {
                    SocialPost::SCHEDULED => 'Terjadwal',
                    SocialPost::PREPARED => 'Siap Tayang',
                    SocialPost::PUBLISHING, SocialPost::PROCESSING => 'Diproses',
                    SocialPost::PUBLISHED => 'Tayang',
                    SocialPost::FAILED => 'Gagal',
                    default => ucfirst((string) $sp->status),
                };

                $uploadSchedules[] = [
                    'id' => 'post-'.$sp->id,
                    'source' => 'social_post',
                    'date_wib' => $atWib->toDateString(),
                    'day_label' => $atWib->translatedFormat('D, j M'),
                    'time_wib' => $atWib->format('H:i'),
                    'platform' => (string) $sp->platform,
                    'platform_label' => $sp->label(),
                    'format_label' => 'Video',
                    'title' => trim((string) ($sp->item?->title ?: Str::limit((string) ($sp->caption ?: 'Upload '.$sp->label()), 80))),
                    'caption' => $sp->caption ? (string) $sp->caption : null,
                    'status' => (string) $sp->status,
                    'status_label' => $statusLabel,
                    'post_url' => $sp->post_url ? (string) $sp->post_url : null,
                    'last_error' => $sp->last_error ? (string) $sp->last_error : null,
                ];
            }
        }

        if (Schema::hasTable('social_broadcasts')) {
            $broadcasts = SocialBroadcast::query()
                ->where('status', '!=', SocialBroadcast::CANCELLED)
                ->where(function ($q) use ($rangeStartUtc, $rangeEndUtc): void {
                    $q->whereBetween('scheduled_at', [$rangeStartUtc, $rangeEndUtc])
                        ->orWhereBetween('published_at', [$rangeStartUtc, $rangeEndUtc]);
                })
                ->orderByRaw('COALESCE(scheduled_at, published_at) ASC')
                ->limit(200)
                ->get();

            foreach ($broadcasts as $sb) {
                $atWib = ($sb->scheduled_at ?? $sb->published_at)?->copy()->timezone(self::TZ);
                if ($atWib === null) {
                    continue;
                }
                $formatLabel = match ($sb->format) {
                    SocialBroadcast::FOTO => 'Foto',
                    SocialBroadcast::CAROUSEL => 'Carousel',
                    SocialBroadcast::STORY => 'Story',
                    SocialBroadcast::TEKS => 'Teks',
                    SocialBroadcast::DRAF => 'Draf TikTok',
                    default => ucfirst((string) ($sb->format ?: 'Konten')),
                };

                $uploadSchedules[] = [
                    'id' => 'bc-'.$sb->id,
                    'source' => 'social_broadcast',
                    'date_wib' => $atWib->toDateString(),
                    'day_label' => $atWib->translatedFormat('D, j M'),
                    'time_wib' => $atWib->format('H:i'),
                    'platform' => (string) $sb->platform,
                    'platform_label' => $sb->label(),
                    'format_label' => $formatLabel,
                    'title' => trim((string) ($sb->title ?: Str::limit((string) ($sb->caption ?: 'Postingan '.$sb->label()), 80))),
                    'caption' => $sb->caption ? (string) $sb->caption : null,
                    'status' => (string) $sb->status,
                    'status_label' => SocialBroadcast::STATUS_LABELS[$sb->status] ?? ucfirst((string) $sb->status),
                    'post_url' => $sb->post_url ? (string) $sb->post_url : null,
                    'last_error' => $sb->last_error ? (string) $sb->last_error : null,
                ];
            }
        }

        usort($uploadSchedules, static fn (array $a, array $b): int => [$a['date_wib'], $a['time_wib']] <=> [$b['date_wib'], $b['time_wib']]);

        return [
            'mode' => $mode,
            'from' => $fromIso,
            'to' => $toIso,
            'span' => $span,
            'today' => $todayWib,
            'can_edit' => $this->canManageSchedule($user),
            'items' => $items,
            'live_schedules' => $liveSchedules,
            'content_plans' => $contentPlans,
            'upload_schedules' => $uploadSchedules,
            'assistant_room_id' => $assistantRoomVisible ? $assistantRoom->id : null,
            'assistant_reports' => $assistantReports,
            'technical_room_id' => $techRoomVisible ? $techRoom->id : null,
            'technical_issues' => $technicalIssues,
        ];
    }

    /**
     * Kumpulan Note: pesan yang ditandai Note dan NOT yang ditempel, terbaru di atas.
     *
     * @return list<array<string, mixed>>
     */
    private function notesFeed(User $user): array
    {
        $messages = DailyTaskMessage::query()
            ->with([
                'sender:id,name,role,avatar_path,avatar_preset,updated_at',
                'task:id,title,status,room_kind,created_by,assigned_to',
                'task.creator:id,name',
                'task.assignee:id,name',
                'task.recipients:id,name',
            ])
            ->where('is_daily_note', true)
            ->whereHas('task', fn($q) => $q->visibleTo($user))
            ->latest('id')
            ->limit(200)
            ->get()
            ->filter(fn(DailyTaskMessage $m): bool => $m->task !== null)
            ->map(function (DailyTaskMessage $m) use ($user): array {
                $roomTitle = $m->task->room_kind === DailyTask::KIND_DIRECT
                    ? ($m->task->directPeerFor($user)?->name ?? $m->task->title)
                    : $m->task->title;

                return [
                    'key' => 'm' . $m->id,
                    'kind' => 'message',
                    'message_id' => $m->id,
                    'task_id' => $m->daily_task_id,
                    'task_title' => $roomTitle,
                    'text' => (string) $m->message,
                    'attachment_name' => $m->attachment_name,
                    'sender_id' => $m->user_id,
                    'sender_name' => $m->sender?->name ?? 'Pengguna',
                    'sender_role' => $m->sender?->userRole()->value ?? 'karyawan',
                    'sender_role_label' => $m->sender?->userRole()->label() ?? 'Karyawan',
                    'sender_avatar_url' => $m->sender?->avatarUrl(),
                    'sender_avatar_preset' => $m->sender?->resolvedAvatarPreset(),
                    'created_at' => $m->created_at?->toIso8601String(),
                ];
            });

        $pinned = DailyTask::query()
            ->with(['creator:id,name,role,avatar_path,avatar_preset,updated_at', 'assignee:id,name', 'recipients:id,name'])
            ->visibleTo($user)
            ->regular()
            ->where('is_pinned_note', true)
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(function (DailyTask $t) use ($user): array {
                $roomTitle = $t->room_kind === DailyTask::KIND_DIRECT
                    ? ($t->directPeerFor($user)?->name ?? $t->title)
                    : $t->title;

                return [
                    'key' => 't' . $t->id,
                    'kind' => 'pinned',
                    'message_id' => null,
                    'task_id' => $t->id,
                    'task_title' => $roomTitle,
                    // Judul tidak diulang bila isi catatan sudah diawali judul yang sama.
                    'text' => $t->room_kind === DailyTask::KIND_DIRECT
                        ? trim((string) ($t->description ?: $roomTitle))
                        : (str_starts_with(trim((string) $t->description), $t->title)
                            ? trim((string) $t->description)
                            : trim($t->title . "\n" . ($t->description ?? ''))),
                    'attachment_name' => null,
                    'sender_id' => $t->created_by,
                    'sender_name' => $t->creator?->name ?? 'Owner',
                    'sender_role' => $t->creator?->userRole()->value ?? 'owner',
                    'sender_role_label' => $t->creator?->userRole()->label() ?? 'Owner',
                    'sender_avatar_url' => $t->creator?->avatarUrl(),
                    'sender_avatar_preset' => $t->creator?->resolvedAvatarPreset() ?? 'owner_female',
                    'created_at' => $t->created_at?->toIso8601String(),
                ];
            });

        return $messages->concat($pinned)
            ->sortByDesc('created_at')
            ->values()
            ->all();
    }

    private function coversDate(DailyTask $task, string $day): bool
    {
        if ($task->is_daily_routine) {
            return true;
        }
        $start = ($task->start_date ?? $task->task_date)?->toDateString();
        $end = ($task->end_date ?? $task->task_date)?->toDateString();

        return $start !== null && $end !== null && $start <= $day && $end >= $day;
    }

    private function isOverdue(DailyTask $task, string $todayWib): bool
    {
        $end = ($task->end_date ?? $task->task_date)?->toDateString();

        return $end !== null
            && $end < $todayWib
            && !in_array($task->status, [TaskStatus::Completed, TaskStatus::Submitted], true);
    }

    private function canManageSchedule(User $user): bool
    {
        return $user->canViewFinancialReports() || $user->hasPermission(Permission::ScheduleManage);
    }

    /** Jadwal Minggu Ini & Timeline boleh diatur Owner atau staf berizin khusus. */
    private function canSchedule(User $user, DailyTask $task): bool
    {
        return !$task->is_system_room && $this->canManageSchedule($user);
    }

    /**
     * Tandai / batalkan pesan sebagai "Keputusan penting". Boleh oleh Owner
     * dan orang yang terlibat di NOT ini (bukan yang hanya melihat).
     */
    public function toggleDecision(Request $request, DailyTask $dailyTask, DailyTaskMessage $message, ActivityService $activity): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->ensureVisible($user, $dailyTask);
        abort_if($dailyTask->is_system_room, 403, 'Ruang chat Semua Orang hanya untuk menambahkan update terbaru.');
        $this->authorizeTaskAccess($user, $dailyTask);
        abort_if($message->daily_task_id !== $dailyTask->id, 404);
        abort_if($message->message_type === 'status_update' && trim((string) $message->message) === '', 422);

        $on = !$message->is_decision;
        // Tanpa updated_at/touch: menandai tidak boleh menggeser urutan chat.
        $message->timestamps = false;
        $message->forceFill([
            'is_decision' => $on,
            'decision_marked_by' => $on ? $user->id : null,
            'decision_marked_at' => $on ? now() : null,
        ])->saveQuietly();

        $snippet = Str::limit((string) ($message->message ?: $message->attachment_name ?: 'lampiran'), 80);
        $request->attributes->set('activity_skip', true);
        if ($on && $dailyTask->is_private) {
            $this->notifyPrivate($request, $dailyTask, "Menandai keputusan penting di NOT pribadi \"{$dailyTask->title}\": {$snippet}");
        } elseif ($on) {
            $activity->record(
                actor: $user,
                module: 'NOT',
                message: "Menandai keputusan penting di \"{$dailyTask->title}\": {$snippet}",
                link: "/tasks?task={$dailyTask->id}",
                action: 'tasks.decision',
            );
        }

        return back()->with('success', $on ? 'Ditandai sebagai keputusan penting.' : 'Tanda keputusan dibatalkan.');
    }

    public function markRead(Request $request, DailyTask $dailyTask): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->ensureVisible($user, $dailyTask);
        // NOT tim bisa dibuka semua orang, NOT pribadi hanya pembuat dan penerimanya.
        $this->markTaskReadForUser($dailyTask, $user->id);

        return back();
    }

    private function markTaskReadForUser(DailyTask $task, int $userId, ?int $latestMessageId = null): void
    {
        $maxId = $latestMessageId ?? (int) ($task->messages()->max('id') ?? 0);
        if ($maxId <= 0) {
            return;
        }

        $record = DailyTaskRead::query()->firstOrNew([
            'daily_task_id' => $task->id,
            'user_id' => $userId,
        ]);

        if ((int) ($record->last_read_message_id ?? 0) < $maxId) {
            $record->last_read_message_id = $maxId;
            $record->save();
        }
    }

    public function showAttachment(Request $request, DailyTask $dailyTask, DailyTaskMessage $message): BinaryFileResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->ensureVisible($user, $dailyTask);

        return $this->streamAttachmentResponse($request, $dailyTask, $message);
    }

    /** Sembunyikan NOT dari daftar orang ini saja, atau tampilkan lagi. NOT tetap ada untuk orang lain. */
    public function toggleHidden(Request $request, DailyTask $dailyTask): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->ensureVisible($user, $dailyTask);
        abort_if($dailyTask->is_system_room, 403, 'Ruang chat Semua Orang selalu tampil dan tidak dapat disembunyikan.');

        $record = DailyTaskRead::query()->firstOrNew(['daily_task_id' => $dailyTask->id, 'user_id' => $user->id]);
        $hide = $record->hidden_at === null;
        $record->last_read_message_id ??= (int) ($dailyTask->messages()->max('id') ?? 0);
        $record->hidden_at = $hide ? now() : null;
        $record->save();

        $request->attributes->set('activity_skip', true);

        return back()->with('success', $hide
            ? "\"{$dailyTask->title}\" disembunyikan dari daftar Anda. Buka tab Disembunyikan untuk menampilkannya lagi."
            : "\"{$dailyTask->title}\" tampil lagi di daftar Anda.");
    }

    /**
     * Teruskan pesan ke NOT lain seperti di WhatsApp. Teks dan file lampiran ikut disalin,
     * dan setiap tujuan harus NOT yang boleh dilihat pengirim.
     */
    public function forwardMessage(Request $request, DailyTask $dailyTask, DailyTaskMessage $message): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->ensureVisible($user, $dailyTask);
        abort_if($message->daily_task_id !== $dailyTask->id, 404);

        // Tujuan: NOT yang sudah ada, dan atau orang tertentu lewat satu NOT pribadi baru.
        $validated = $request->validate([
            'task_ids' => ['nullable', 'array', 'max:20', 'required_without:user_ids'],
            'task_ids.*' => ['integer', 'distinct'],
            'user_ids' => ['nullable', 'array', 'max:50'],
            'user_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('users', 'id')
                    ->where('is_active', true)
                    ->whereIn('role', [UserRole::Owner->value, UserRole::Karyawan->value])
            ],
            'open_private' => ['nullable', 'boolean'],
        ], [
            'task_ids.required_without' => 'Pilih minimal satu NOT atau orang tujuan.',
            'task_ids.max' => 'Maksimal 20 NOT tujuan sekali teruskan.',
            'user_ids.*.exists' => 'Penerima tidak ditemukan atau sudah tidak aktif.',
        ]);

        $taskIds = array_map('intval', $validated['task_ids'] ?? []);
        $targets = DailyTask::query()->visibleTo($user)->whereIn('id', $taskIds)->get();
        if ($targets->count() !== count($taskIds)) {
            return back()->withErrors(['task_ids' => 'Sebagian NOT tujuan tidak ditemukan atau bukan untuk Anda.']);
        }

        $origin = $message->forwarded_from
            ?? Str::limit(($message->sender?->name ?? 'Pengguna') . ', dari NOT ' . $dailyTask->title, 200, '');

        $people = collect($validated['user_ids'] ?? [])->map(fn($id): int => (int) $id)
            ->reject(fn(int $id): bool => $id === $user->id)->unique()->values();
        $directRooms = collect();
        if ($people->isNotEmpty()) {
            $peers = User::query()->where('is_active', true)->whereIn('id', $people->all())->get();
            foreach ($peers as $peer) {
                $direct = DailyTask::findOrCreateDirectRoom($user, $peer);
                DailyTaskRead::query()
                    ->where('daily_task_id', $direct->id)
                    ->whereNotNull('hidden_at')
                    ->update(['hidden_at' => null]);
                $directRooms->push($direct);
                $targets->push($direct);
            }
        }

        foreach ($targets as $target) {
            $this->copyMessageToTask($message, $target, $user, $origin);
        }

        $names = $targets->map(function (DailyTask $t) use ($user): string {
            if ($t->room_kind === DailyTask::KIND_DIRECT) {
                $peerName = $t->created_by === $user->id ? ($t->assignee?->name ?? $t->title) : ($t->creator?->name ?? $t->title);

                return '"' . Str::limit((string) $peerName, 40) . '"';
            }

            return '"' . Str::limit((string) $t->title, 40) . '"';
        })->implode(', ');

        if ($directRooms->count() === 1 && $taskIds === [] && $request->boolean('open_private')) {
            /** @var DailyTask $onlyDirect */
            $onlyDirect = $directRooms->first();

            return redirect()
                ->route('tasks.index', ['task' => $onlyDirect->id, 'view' => 'active', 'mode' => 'chat'])
                ->with('success', "Pesan diteruskan dan chat personal {$names} dibuka.");
        }

        return back()->with('success', "Pesan diteruskan ke {$names}.");
    }

    /**
     * Picu notifikasi bot otomatis 1-klik di ruang Asisten Junso tanpa membuat bubble chat pengguna.
     */
    public function triggerBotReport(Request $request, DailyTask $dailyTask): RedirectResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->ensureVisible($user, $dailyTask);
        abort_unless($user->hasAnyRole(UserRole::Owner, UserRole::Karyawan), 403);
        abort_unless(app(NotGroupService::class)->isNotificationOnlyRoom($dailyTask), 422, 'Ruang ini bukan saluran notifikasi otomatis.');

        $validated = $request->validate([
            'topic' => ['required', 'string', Rule::in(['content', 'live', 'summary', 'restock', 'packages'])],
        ]);

        $msg = app(\App\Services\Not\NotAssistantCommandService::class)
            ->postBotReport($dailyTask, (string) $validated['topic']);
        abort_if($msg === null, 422, 'Jenis laporan tidak tersedia untuk ruang ini.');

        $this->markTaskReadForUser($dailyTask, $user->id, $msg->id);

        if ($request->expectsJson()) {
            $msg->load('sender:id,name,role,avatar_path,avatar_preset,updated_at');

            return response()->json([
                'message' => $this->presentMessage($msg, $user, $dailyTask, false, true),
            ]);
        }

        return back()->with('success', 'Pembaruan Asisten Junso dikirim.');
    }

    /**
     * Buka atau buat 1 kali ruang chat personal 1-ke-1 dengan Owner atau Karyawan aktif
     * langsung dari daftar Chat Personal di sidebar NOT.
     */
    public function openDirect(Request $request): RedirectResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->hasAnyRole(UserRole::Owner, UserRole::Karyawan), 403);

        $validated = $request->validate([
            'peer_id' => [
                'required',
                'integer',
                Rule::notIn([$user->id]),
                Rule::exists('users', 'id')
                    ->where('is_active', true)
                    ->whereIn('role', [UserRole::Owner->value, UserRole::Karyawan->value]),
            ],
        ], [
            'peer_id.exists' => 'Akun staf tidak ditemukan atau sudah tidak aktif.',
            'peer_id.not_in' => 'Tidak dapat membuka chat personal dengan akun sendiri.',
        ]);

        /** @var User $peer */
        $peer = User::query()->findOrFail((int) $validated['peer_id']);
        $room = DailyTask::findOrCreateDirectRoom($user, $peer, 'operasional');

        DailyTaskRead::query()
            ->where('daily_task_id', $room->id)
            ->where('user_id', $user->id)
            ->whereNotNull('hidden_at')
            ->update(['hidden_at' => null]);

        if ($request->expectsJson()) {
            $todayWib = now(self::TZ)->toDateString();
            $room->load($this->taskRelations($user));

            return response()->json([
                'task' => $this->presentTask($room, $user, $todayWib),
            ]);
        }

        return redirect()->route('tasks.index', [
            'task' => $room->id,
            'view' => 'active',
            'mode' => 'chat',
        ]);
    }

    /**
     * Balas pesan seseorang secara pribadi 1-ke-1: memakai ruang chat personal 1-ke-1
     * dengan orang tersebut (atau membuat 1 kali bila belum pernah) lalu langsung membukanya.
     */
    public function replyPrivate(Request $request, DailyTask $dailyTask, DailyTaskMessage $message): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->ensureVisible($user, $dailyTask);
        abort_if($message->daily_task_id !== $dailyTask->id, 404);
        abort_unless($user->hasAnyRole(UserRole::Owner, UserRole::Karyawan), 403);

        $recipient = User::query()
            ->whereKey($message->user_id)
            ->where('is_active', true)
            ->whereIn('role', [UserRole::Owner->value, UserRole::Karyawan->value])
            ->first();
        if ($recipient === null || $recipient->id === $user->id) {
            return back()->withErrors(['message' => 'Pengirim pesan tidak dapat diajak balas pribadi.']);
        }

        $validated = $request->validate([
            'message' => ['nullable', 'string', 'max:2000'],
        ]);

        $private = DailyTask::findOrCreateDirectRoom($user, $recipient, $dailyTask->category ?: 'operasional');
        DailyTaskRead::query()
            ->where('daily_task_id', $private->id)
            ->whereNotNull('hidden_at')
            ->update(['hidden_at' => null]);

        $origin = $message->forwarded_from
            ?? Str::limit(($recipient->name ?? 'Pengguna') . ', dari NOT ' . $dailyTask->title, 200, '');
        $copied = $this->copyMessageToTask($message, $private, $user, $origin);

        $replyText = trim((string) ($validated['message'] ?? ''));
        if ($replyText !== '') {
            $expanded = app(VideoLinkService::class)->expandShortLinks($replyText);
            $replyMsg = DailyTaskMessage::query()->create([
                'daily_task_id' => $private->id,
                'user_id' => $user->id,
                'reply_to_message_id' => $copied->id,
                'message' => $expanded,
                'message_type' => $user->userRole() === UserRole::Karyawan ? 'feedback' : 'reply',
            ]);
            $this->markTaskReadForUser($private, $user->id, $replyMsg->id);
        }

        return redirect()
            ->route('tasks.index', ['task' => $private->id, 'view' => 'active', 'mode' => 'chat'])
            ->with('success', "Chat personal dengan {$recipient->name} dibuka.");
    }

    /** Hapus 1 pesan chat beserta lampiran fisiknya (di grup permanen hanya oleh pengirimnya sendiri; di NOT lain oleh pengirim atau Owner). */
    public function destroyMessage(Request $request, DailyTask $dailyTask, DailyTaskMessage $message): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->ensureVisible($user, $dailyTask);
        abort_if($message->daily_task_id !== $dailyTask->id, 404);
        abort_unless(
            $this->canDeleteMessage($user, $message, $dailyTask),
            403,
            $dailyTask->is_system_room
            ? 'Di grup chat permanen, pesan hanya bisa dihapus oleh orang yang mengirimnya.'
            : 'Pesan hanya bisa dihapus oleh pengirimnya atau Owner.'
        );

        $this->deleteMessagesBatch($dailyTask, collect([$message]), $request);

        return back()->with('success', 'Pesan chat telah dihapus.');
    }

    /** Hapus beberapa pesan chat sekaligus (hapus gabungnya / batch) di satu NOT. */
    public function destroyMessagesBulk(Request $request, DailyTask $dailyTask): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->ensureVisible($user, $dailyTask);

        $validated = $request->validate([
            'message_ids' => ['required', 'array', 'min:1', 'max:100'],
            'message_ids.*' => ['integer', 'distinct'],
        ], [
            'message_ids.required' => 'Pilih minimal satu pesan chat untuk dihapus.',
        ]);

        $ids = array_map('intval', $validated['message_ids']);
        $messages = DailyTaskMessage::query()
            ->where('daily_task_id', $dailyTask->id)
            ->whereIn('id', $ids)
            ->get();

        if ($messages->count() !== count($ids)) {
            return back()->withErrors(['message_ids' => 'Sebagian pesan tidak ditemukan di NOT ini.']);
        }
        if ($messages->contains(fn(DailyTaskMessage $m): bool => !$this->canDeleteMessage($user, $m, $dailyTask))) {
            abort(403, 'Hanya Owner atau pengirim pesan yang dapat menghapus pesan terpilih.');
        }

        $deleted = $this->deleteMessagesBatch($dailyTask, $messages, $request);

        return back()->with('success', "{$deleted} pesan chat telah dihapus.");
    }

    public function destroy(Request $request, DailyTask $dailyTask): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->ensureVisible($user, $dailyTask);
        abort_if($dailyTask->is_system_room, 403, 'Ruang chat Semua Orang bersifat permanen dan tidak bisa dihapus.');
        abort_unless($this->canDelete($user, $dailyTask), 403, 'NOT hanya bisa dihapus oleh pembuatnya atau Owner. Anda bisa menyembunyikannya dari daftar Anda.');

        $title = $dailyTask->title;
        $this->deleteTaskAndFiles($request, $dailyTask);

        return back()->with('success', "NOT \"{$title}\" telah dihapus.");
    }

    /** Hapus beberapa NOT sekaligus yang boleh dihapus pengguna (Owner atau pembuatnya). */
    public function destroyBulk(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'task_ids' => ['required', 'array', 'min:1', 'max:50'],
            'task_ids.*' => ['integer', 'distinct'],
        ], [
            'task_ids.required' => 'Pilih minimal satu NOT untuk dihapus.',
        ]);

        $ids = array_map('intval', $validated['task_ids']);
        $tasks = DailyTask::query()->visibleTo($user)->whereIn('id', $ids)->get();
        if ($tasks->count() !== count($ids)) {
            return back()->withErrors(['task_ids' => 'Sebagian NOT tidak ditemukan atau bukan untuk Anda.']);
        }
        if ($tasks->contains(fn(DailyTask $t): bool => (bool) $t->is_system_room)) {
            abort(403, 'Ruang chat Semua Orang bersifat permanen dan tidak bisa dihapus.');
        }
        if ($tasks->contains(fn(DailyTask $t): bool => !$this->canDelete($user, $t))) {
            abort(403, 'NOT hanya bisa dihapus oleh pembuatnya atau Owner.');
        }

        foreach ($tasks as $task) {
            $this->deleteTaskAndFiles($request, $task);
        }

        return back()->with('success', "{$tasks->count()} NOT beserta chatnya telah dihapus.");
    }

    /**
     * @param  list<int>  $recipientIds
     */
    private function createPrivateThreadForUsers(
        User $creator,
        array $recipientIds,
        string $titlePrefix,
        DailyTask $sourceTask,
        DailyTaskMessage $sourceMessage,
    ): DailyTask {
        $today = now(self::TZ)->toDateString();
        $snippet = trim(preg_replace('/\s+/', ' ', (string) ($sourceMessage->message ?: $sourceMessage->attachment_name ?: $sourceTask->title)));
        $private = DailyTask::query()->create([
            'created_by' => $creator->id,
            'assigned_to' => count($recipientIds) === 1 ? $recipientIds[0] : null,
            'is_private' => true,
            'title' => Str::limit($titlePrefix . $snippet, 75, '...'),
            'category' => $sourceTask->category,
            'priority' => TaskPriority::Normal->value,
            'status' => TaskStatus::Pending,
            'task_date' => $today,
            'start_date' => $today,
            'end_date' => $today,
        ]);
        $private->recipients()->syncWithoutDetaching($recipientIds);

        return $private;
    }

    private function copyMessageToTask(DailyTaskMessage $message, DailyTask $target, User $actor, string $origin): DailyTaskMessage
    {
        $copy = [];
        if ($message->attachment_path !== null && Storage::disk('local')->exists($message->attachment_path)) {
            $ext = pathinfo((string) $message->attachment_path, PATHINFO_EXTENSION);
            $newPath = "task-attachments/{$target->id}/" . Str::random(40) . ($ext !== '' ? '.' . $ext : '');
            Storage::disk('local')->copy($message->attachment_path, $newPath);
            $copy = [
                'attachment_path' => $newPath,
                'attachment_name' => $message->attachment_name,
                'attachment_mime' => $message->attachment_mime,
                'attachment_size' => $message->attachment_size,
            ];
        }

        $msg = DailyTaskMessage::query()->create([
            'daily_task_id' => $target->id,
            'user_id' => $actor->id,
            'message' => (string) ($message->message ?: ($message->attachment_name ? 'Lampiran: ' . $message->attachment_name : '')),
            'forwarded_from' => $origin,
            'message_type' => $actor->userRole() === UserRole::Karyawan ? 'feedback' : 'reply',
            ...$copy,
        ]);
        $this->markTaskReadForUser($target, $actor->id, $msg->id);

        return $msg;
    }

    private function canDeleteMessage(User $user, DailyTaskMessage $message, ?DailyTask $task = null): bool
    {
        $resolved = $task ?? $message->task;
        if ($resolved?->is_system_room) {
            return (int) $message->user_id === (int) $user->id;
        }
        if ($resolved?->room_kind === DailyTask::KIND_GROUP) {
            return $user->userRole() === UserRole::Administrator
                || $user->canViewFinancialReports()
                || (int) $message->user_id === (int) $user->id;
        }

        return $user->canViewFinancialReports() || (int) $message->user_id === (int) $user->id;
    }

    /** @return list<mixed> */
    private function taskRelations(User $user): array
    {
        return [
            'creator:id,name,role,avatar_path,avatar_preset,updated_at',
            'assignee:id,name,role,avatar_path,avatar_preset,updated_at',
            'recipients:id,name,role,avatar_path,avatar_preset,updated_at',
            'messages.sender:id,name,role,is_active,avatar_path,avatar_preset,updated_at',
            'messages.replyTo.sender:id,name',
            'messages.decisionMarker:id,name',
            'reads' => fn($q) => $q->where('user_id', $user->id),
        ];
    }

    /** @return array<string, mixed> */
    private function presentTask(DailyTask $task, User $user, string $todayWib, bool $useTeamAttachmentRoute = false): array
    {
        $isSystemRoom = (bool) $task->is_system_room;
        $roomKind = $isSystemRoom
            ? DailyTask::KIND_SYSTEM
            : ($task->room_kind ?: DailyTask::KIND_TASK);
        $isDirect = $roomKind === DailyTask::KIND_DIRECT;
        $isGroup = $roomKind === DailyTask::KIND_GROUP;

        $peer = $isDirect ? $task->directPeerFor($user) : null;

        $isAssistantRoom = $isGroup && app(NotGroupService::class)->isAssistantRoom($task);
        $canAct = !$isSystemRoom && !$isDirect && !$isGroup && $this->canActOnTask($user, $task);
        $lastReadId = (int) ($task->reads->first()?->last_read_message_id ?? 0);
        $lastMineId = (int) ($task->messages
            ->filter(fn(DailyTaskMessage $m): bool => $m->user_id === $user->id && ! ($isAssistantRoom && $m->message_type === 'status_update'))
            ->max('id') ?? 0);
        $cutoffId = max($lastReadId, $lastMineId);
        $unreadCount = ($isSystemRoom || $isDirect || $isGroup || $canAct || $lastMineId > 0)
            ? $task->messages
                ->filter(fn(DailyTaskMessage $m): bool => $m->id > $cutoffId
                    && ($m->user_id !== $user->id || ($isAssistantRoom && $m->message_type === 'status_update')))
                ->count()
            : 0;
        $isOperationalMember = $user->hasAnyRole(UserRole::Owner, UserRole::Karyawan);

        $memberCount = $isGroup
            ? $task->recipients->pluck('id')->push($task->created_by)->filter()->unique()->count()
            : null;

        return [
            'id' => $task->id,
            'title' => $isDirect ? ($peer?->name ?? $task->title) : $task->title,
            'description' => $isDirect ? null : $task->description,
            'category' => $task->category,
            'category_label' => $isSystemRoom
                ? 'Update Semua Tim'
                : ($isGroup ? 'Grup' : ($isDirect ? 'Chat Personal' : $this->categoryLabel($task->category))),
            'priority' => $task->priority->value,
            'priority_label' => $task->priority->label(),
            'status' => $task->status->value,
            'status_label' => $isSystemRoom
                ? 'Semua Tim'
                : ($isGroup ? "{$memberCount} anggota" : ($isDirect ? ($peer?->userRole()->label() ?? 'Chat Personal') : $task->status->label())),
            'room_kind' => $roomKind,
            'is_group' => $isGroup,
            'is_assistant_room' => $isGroup && app(NotGroupService::class)->isAssistantRoom($task),
            'is_notification_only' => $isGroup && app(NotGroupService::class)->isNotificationOnlyRoom($task),
            'room_avatar_type' => ($isSystemRoom || $isGroup) ? app(NotGroupService::class)->roomAvatarType($task) : null,
            'member_count' => $memberCount,
            'peer_id' => $peer?->id,
            'peer_name' => $peer?->name,
            'peer_role_label' => $peer?->userRole()->label(),
            'peer_avatar_url' => $peer?->avatarUrl(),
            'peer_avatar_preset' => $peer?->resolvedAvatarPreset(),
            'task_date' => $task->task_date->toDateString(),
            'start_date' => ($task->start_date ?? $task->task_date)->toDateString(),
            'end_date' => ($task->end_date ?? $task->task_date)->toDateString(),
            'is_overdue' => !$isSystemRoom && !$isDirect && !$isGroup && $this->isOverdue($task, $todayWib),
            'can_schedule' => !$isSystemRoom && !$isDirect && !$isGroup && $this->canSchedule($user, $task),
            'start_time' => $task->start_time,
            'due_time' => $task->due_time,
            'is_pinned_note' => (bool) $task->is_pinned_note,
            'source_path' => $task->source_path,
            'source_label' => $task->source_label,
            'creator_name' => $task->creator?->name ?? 'Owner',
            'creator_role_label' => $task->creator?->userRole()->label() ?? 'Owner',
            'creator_avatar_url' => $task->creator?->avatarUrl(),
            'creator_avatar_preset' => $task->creator?->resolvedAvatarPreset() ?? 'owner_female',
            'assigned_to' => $task->assigned_to,
            'assignee_name' => $isSystemRoom
                ? 'Owner, Admin & Karyawan'
                : ($isDirect ? ($peer?->name ?? $this->audienceLabel($task)) : ($isGroup ? "{$memberCount} anggota" : $this->audienceLabel($task))),
            'assignee_avatar_url' => $task->assignee?->avatarUrl(),
            'assignee_avatar_preset' => $task->assignee?->resolvedAvatarPreset() ?? 'staff_casual',
            'is_private' => (bool) $task->is_private,
            'is_system_room' => $isSystemRoom,
            'is_daily_routine' => (bool) $task->is_daily_routine,
            'recipients' => $task->recipients->map(fn(User $r): array => [
                'id' => $r->id,
                'name' => $r->name,
                'avatar_url' => $r->avatarUrl(),
                'avatar_preset' => $r->resolvedAvatarPreset(),
            ])->values()->all(),
            'is_hidden' => !$isSystemRoom && ($task->reads->first()?->hidden_at !== null),
            'can_hide' => !$isSystemRoom,
            'can_delete' => $this->canDelete($user, $task),
            'submitted_at' => $task->submitted_at?->copy()->timezone(self::TZ)->toIso8601String(),
            'completed_at' => $task->completed_at?->copy()->timezone(self::TZ)->toIso8601String(),
            'created_at' => $task->created_at?->copy()->timezone(self::TZ)->toIso8601String(),
            'attachments_count' => $task->messages->whereNotNull('attachment_path')->count(),
            'proof_count' => $task->messages->where('is_proof', true)->count(),
            'decisions_count' => $task->messages->where('is_decision', true)->count(),
            'unread_count' => $unreadCount,
            'can_act' => $canAct,
            'can_chat' => ! ($isGroup && app(NotGroupService::class)->isNotificationOnlyRoom($task)),
            'messages' => $task->messages->map(
                fn(DailyTaskMessage $msg): array => $this->presentMessage(
                    $msg,
                    $user,
                    $task,
                    $isSystemRoom || $useTeamAttachmentRoute,
                    $isOperationalMember,
                )
            )->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function presentMessage(
        DailyTaskMessage $msg,
        User $user,
        DailyTask $task,
        bool $useTeamAttachmentRoute,
        bool $isOperationalMember,
    ): array {
        $attachmentUrl = null;
        if ($msg->attachment_path !== null) {
            if ($useTeamAttachmentRoute && !$task->is_system_room && $task->room_kind === DailyTask::KIND_GROUP) {
                $attachmentUrl = route('team-chat.rooms.attachments.show', ['dailyTask' => $task->id, 'message' => $msg->id]);
            } elseif ($useTeamAttachmentRoute) {
                $attachmentUrl = route('team-chat.attachments.show', ['message' => $msg->id]);
            } else {
                $attachmentUrl = route('tasks.attachments.show', ['dailyTask' => $task->id, 'message' => $msg->id]);
            }
        }

        $botLabel = $msg->message_type === 'status_update'
            ? app(NotGroupService::class)->botLabel($task)
            : null;
        $isBot = $botLabel !== null;

        return [
            'id' => $msg->id,
            'user_id' => $msg->user_id,
            'is_bot' => $isBot,
            'sender_name' => $isBot ? $botLabel : ($msg->sender?->name ?? 'Pengguna'),
            'sender_role' => $isBot ? 'bot' : ($msg->sender?->userRole()->value ?? 'karyawan'),
            'sender_role_label' => $isBot ? 'Otomatis' : ($msg->sender?->userRole()->label() ?? 'Karyawan'),
            'sender_avatar_url' => $isBot ? null : $msg->sender?->avatarUrl(),
            'sender_avatar_preset' => $isBot ? null : ($msg->sender?->resolvedAvatarPreset() ?? 'staff_casual'),
            'is_mine' => !$isBot && $msg->user_id === $user->id,
            'can_delete' => !$isBot && $this->canDeleteMessage($user, $msg, $task),
            'can_reply_private' => !$isBot
                && $isOperationalMember
                && $msg->user_id !== $user->id
                && ($msg->sender?->is_active ?? false)
                && in_array($msg->sender?->userRole(), [UserRole::Owner, UserRole::Karyawan], true),
            'message' => $msg->message,
            'forwarded_from' => $msg->forwarded_from,
            'reply_to' => $msg->replyTo ? [
                'id' => $msg->replyTo->id,
                'sender_name' => $msg->replyTo->sender?->name ?? 'Pengguna',
                'excerpt' => Str::limit(trim((string) ($msg->replyTo->message ?: ($msg->replyTo->attachment_name ? 'Lampiran: ' . $msg->replyTo->attachment_name : ''))), 120),
                'has_attachment' => $msg->replyTo->attachment_path !== null,
            ] : null,
            'message_type' => $msg->message_type,
            'routed_task_id' => $msg->routed_task_id ? (int) $msg->routed_task_id : null,
            'routed_scope' => $msg->routed_scope,
            'routed_category' => $msg->routed_category,
            'routed_category_label' => $msg->routed_category ? $this->categoryLabel($msg->routed_category) : null,
            'attachment_url' => $attachmentUrl,
            'attachment_name' => $msg->attachment_name,
            'attachment_mime' => $msg->attachment_mime,
            'attachment_size' => $msg->attachment_size,
            'attachment_is_image' => $msg->isImageAttachment(),
            'attachment_is_video' => $msg->isVideoAttachment(),
            'is_proof' => (bool) $msg->is_proof,
            'is_daily_note' => (bool) $msg->is_daily_note,
            'is_decision' => (bool) $msg->is_decision,
            'decision_marked_by' => $msg->decisionMarker?->name,
            'decision_marked_at' => $msg->decision_marked_at?->copy()->timezone(self::TZ)->toIso8601String(),
            'created_at' => $msg->created_at?->copy()->timezone(self::TZ)->toIso8601String(),
            'created_full_label' => $msg->created_at
                ? $msg->created_at->copy()->timezone(self::TZ)->locale('id')->translatedFormat('l, d M Y · H:i:s') . ' WIB'
                : null,
        ];
    }

    private function appendMessageToTask(Request $request, User $user, DailyTask $dailyTask, bool $allowAdmin): RedirectResponse|JsonResponse
    {
        $sendKey = $this->messageSendKey($request, $user, $dailyTask);
        if ($sendKey === null) {
            return $this->appendMessageOnce($request, $user, $dailyTask, $allowAdmin);
        }

        // Kirim ulang setelah koneksi putus: bila pesan ini ternyata sudah tersimpan, kembalikan yang itu.
        return Cache::lock("{$sendKey}:lock", 120)->block(20, function () use ($request, $user, $dailyTask, $allowAdmin, $sendKey): RedirectResponse|JsonResponse {
            $sentIds = Cache::get($sendKey);
            if (is_array($sentIds)) {
                return $request->expectsJson()
                    ? $this->sentMessagesResponse($user, $dailyTask, $allowAdmin, $sentIds, null, 'Pesan berhasil dikirim.')
                    : back()->with('success', 'Pesan berhasil dikirim.');
            }

            return $this->appendMessageOnce($request, $user, $dailyTask, $allowAdmin);
        });
    }

    /** Nomor kiriman dari browser, supaya satu pesan yang dikirim ulang tidak tersimpan dua kali. */
    private function messageSendKey(Request $request, User $user, DailyTask $dailyTask): ?string
    {
        $key = $request->input('client_key');

        return is_string($key) && preg_match('/^[A-Za-z0-9-]{8,64}$/', $key) === 1
            ? "not_send:{$user->id}:{$dailyTask->id}:{$key}"
            : null;
    }

    private function appendMessageOnce(Request $request, User $user, DailyTask $dailyTask, bool $allowAdmin): RedirectResponse|JsonResponse
    {
        if ($allowAdmin) {
            abort_unless(
                ($dailyTask->is_system_room || $dailyTask->room_kind === DailyTask::KIND_GROUP)
                && $user->hasAnyRole(UserRole::Administrator, UserRole::Owner, UserRole::Karyawan),
                403
            );
        } else {
            abort_unless($user->hasAnyRole(UserRole::Owner, UserRole::Karyawan), 403, 'Hanya Owner dan Karyawan yang dapat mengirim chat di NOT.');
        }

        $validated = $request->validate([
            'message' => ['nullable', 'string', 'required_without_all:attachment,attachments', 'max:2000'],
            'attachment' => $this->attachmentRules(),
            'attachments' => ['nullable', 'array', 'max:' . self::MAX_FILES_PER_SEND],
            'attachments.*' => $this->attachmentRules(),
            'is_proof' => ['nullable', 'boolean'],
            'is_daily_note' => ['nullable', 'boolean'],
            'reply_to_message_id' => ['nullable', 'integer', Rule::exists('daily_task_messages', 'id')->where('daily_task_id', $dailyTask->id)],
            'instruction_scope' => ['nullable', Rule::in(['none', 'daily', 'today'])],
            'instruction_category' => ['nullable', Rule::in(array_column(self::CATEGORIES, 'value'))],
            'instruction_priority' => ['nullable', Rule::enum(TaskPriority::class)],
            'instruction_batch_key' => ['nullable', 'string', 'max:64'],
            'instruction_recipient_ids' => ['nullable', 'array', 'max:50'],
            'instruction_recipient_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('users', 'id')
                    ->where('is_active', true)
                    ->whereIn('role', [UserRole::Owner->value, UserRole::Karyawan->value])
            ],
        ], [
            'message.required_without_all' => 'Tulis pesan atau pilih file lampiran terlebih dahulu.',
            'reply_to_message_id.exists' => 'Pesan yang ingin dibalas tidak ditemukan di ruang chat ini.',
            'attachments.max' => 'Maksimal ' . self::MAX_FILES_PER_SEND . ' file sekali kirim.',
            'attachments.*.uploaded' => self::ATTACHMENT_MESSAGES['attachment.uploaded'],
            'attachments.*.file' => self::ATTACHMENT_MESSAGES['attachment.file'],
            ...self::ATTACHMENT_MESSAGES,
        ]);

        $rawText = app(VideoLinkService::class)->expandShortLinks(trim((string) ($validated['message'] ?? '')));
        $isSystemRoom = (bool) $dailyTask->is_system_room;
        $files = array_values(array_filter([
            $request->file('attachment'),
            ...((array) $request->file('attachments', [])),
        ]));

        // Instruksi NOT dari Chat Bersama: tidak membuat room NOT baru dengan judul.
        // - Jika ada penerima spesifik (instruction_recipient_ids): masuk ke Personal Chat yang sudah ada masing-masing.
        // - Jika Semua Tim (tanpa penerima spesifik): tetap di Chat Semua Orang dan ditandai sebagai NOT (is_daily_note).
        $instructionScope = $isSystemRoom ? (string) ($validated['instruction_scope'] ?? 'none') : 'none';
        $instructionCategory = (string) ($validated['instruction_category'] ?? 'operasional');
        $isNotInstruction = in_array($instructionScope, ['daily', 'today'], true);
        $recIds = $isNotInstruction
            ? collect($validated['instruction_recipient_ids'] ?? [])
                ->map(fn($id): int => (int) $id)
                ->reject(fn(int $id): bool => $id === $user->id)
                ->unique()
                ->values()
            : collect();

        /** @var list<DailyTask> $targetDirectRooms */
        $targetDirectRooms = [];
        /** @var list<string> $targetPeerNames */
        $targetPeerNames = [];
        if ($isNotInstruction && $recIds->isNotEmpty()) {
            $peers = User::query()
                ->where('is_active', true)
                ->whereIn('id', $recIds->all())
                ->get()
                ->keyBy('id');

            foreach ($recIds as $peerId) {
                /** @var User|null $peer */
                $peer = $peers->get($peerId);
                if ($peer === null) {
                    continue;
                }
                $directRoom = DailyTask::findOrCreateDirectRoom($user, $peer, $instructionCategory);
                DailyTaskRead::query()
                    ->where('daily_task_id', $directRoom->id)
                    ->whereNotNull('hidden_at')
                    ->update(['hidden_at' => null]);
                $targetDirectRooms[] = $directRoom;
                $targetPeerNames[] = $peer->name;
            }
        }

        $primaryRoutedRoomId = $isNotInstruction
            ? ($targetDirectRooms[0]->id ?? $dailyTask->id)
            : null;

        $itemsToCreate = $files !== [] ? $files : [null];
        $createdMessages = [];
        $lastMsgId = null;
        $messageBody = $rawText;
        $isProof = false;
        $isDailyNote = false;
        $catText = $this->categoryLabel($instructionCategory);
        $prioLabel = ($validated['instruction_priority'] ?? 'normal') === TaskPriority::Urgent->value ? ' · Urgen' : '';

        foreach ($itemsToCreate as $idx => $file) {
            $attachment = $this->storeAttachment($file, $dailyTask->id);
            $curProof = !$isSystemRoom && (bool) ($validated['is_proof'] ?? false) && $attachment['attachment_path'] !== null;
            $curDailyNote = ((bool) ($validated['is_daily_note'] ?? false) || $isNotInstruction) && $idx === 0;
            $isProof = $isProof || $curProof;
            $isDailyNote = $isDailyNote || $curDailyNote;

            $curText = ($idx === 0 && $rawText !== '')
                ? $rawText
                : ($curProof
                    ? "Bukti kerja: {$attachment['attachment_name']}"
                    : 'Lampiran: ' . ($attachment['attachment_name'] ?? 'file'));

            if ($idx === 0) {
                $messageBody = $curText;
            }

            $msg = DailyTaskMessage::query()->create([
                'daily_task_id' => $dailyTask->id,
                'user_id' => $user->id,
                'reply_to_message_id' => $idx === 0 && isset($validated['reply_to_message_id']) ? (int) $validated['reply_to_message_id'] : null,
                'routed_task_id' => $primaryRoutedRoomId,
                'routed_scope' => $isNotInstruction ? $instructionScope : null,
                'routed_category' => $isNotInstruction ? $instructionCategory : null,
                'message' => $curText,
                'message_type' => $user->userRole() === UserRole::Karyawan ? 'feedback' : 'reply',
                'is_proof' => $curProof,
                'is_daily_note' => $curDailyNote,
                ...$attachment,
            ]);
            $createdMessages[] = $msg;
            $lastMsgId = $msg->id;

            // Jika target personal diceklis, kirim langsung ke Personal Chat yang sudah ada milik tiap orang.
            foreach ($targetDirectRooms as $directRoom) {
                $directAtt = [];
                if (!empty($attachment['attachment_path']) && Storage::disk('local')->exists((string) $attachment['attachment_path'])) {
                    $ext = pathinfo((string) $attachment['attachment_path'], PATHINFO_EXTENSION);
                    $newPath = "task-attachments/{$directRoom->id}/" . Str::random(40) . ($ext !== '' ? '.' . $ext : '');
                    Storage::disk('local')->copy((string) $attachment['attachment_path'], $newPath);
                    $directAtt = [
                        ...$attachment,
                        'attachment_path' => $newPath,
                    ];
                }
                $directText = $idx === 0
                    ? "[NOT · {$catText}{$prioLabel}]\n{$curText}"
                    : $curText;

                $directMsg = DailyTaskMessage::query()->create([
                    'daily_task_id' => $directRoom->id,
                    'user_id' => $user->id,
                    'message' => $directText,
                    'message_type' => $user->userRole() === UserRole::Karyawan ? 'feedback' : 'reply',
                    'is_daily_note' => $idx === 0,
                    'routed_scope' => $instructionScope,
                    'routed_category' => $instructionCategory,
                    ...$directAtt,
                ]);
                $this->markTaskReadForUser($directRoom, $user->id, $directMsg->id);
            }
        }

        foreach ($targetDirectRooms as $directRoom) {
            $this->notifyPrivate($request, $directRoom, "Mengirim NOT ({$catText}): \"" . Str::limit($messageBody, 75) . '"');
        }

        $createdIds = array_map(fn(DailyTaskMessage $m): int => $m->id, $createdMessages);

        // Perintah cepat interaktif di ruang Asisten Junso (/cekstok, /ringkasan, /restock, /paket, /bantuan).
        if ($messageBody !== '' && str_starts_with(trim($messageBody), '/')) {
            try {
                $botReply = app(\App\Services\Not\NotAssistantCommandService::class)
                    ->handleIfCommand($dailyTask, $user, $messageBody);
                if ($botReply !== null) {
                    $createdIds[] = $botReply->id;
                    $lastMsgId = $botReply->id;
                }
            } catch (Throwable) {
                // Jangan gagalkan pengiriman pesan pengguna jika perintah cepat gagal diproses.
            }
        }

        $sendKey = $this->messageSendKey($request, $user, $dailyTask);
        if ($sendKey !== null) {
            Cache::put($sendKey, $createdIds, now()->addDay());
        }

        if ($lastMsgId !== null) {
            $this->markTaskReadForUser($dailyTask, $user->id, $lastMsgId);
        }

        if (in_array($dailyTask->room_kind, [DailyTask::KIND_DIRECT, DailyTask::KIND_GROUP], true)) {
            DailyTaskRead::query()
                ->where('daily_task_id', $dailyTask->id)
                ->whereNotNull('hidden_at')
                ->update(['hidden_at' => null]);
        }

        if ($isSystemRoom) {
            $request->attributes->set('activity_skip', true);
            $snippet = Str::limit($messageBody, 90);
            app(ActivityService::class)->record(
                actor: $user,
                module: 'Update Tim',
                message: $isNotInstruction
                ? 'NOT (' . $catText . ") di Grup Junso: {$snippet}"
                : "Update terbaru di Grup Junso: {$snippet}",
                link: $primaryRoutedRoomId !== null ? "/tasks?task={$primaryRoutedRoomId}" : '/update-tim',
                action: 'team-chat.messages.store',
            );
        }

        if ($isNotInstruction) {
            $successText = $targetPeerNames !== []
                ? 'NOT masuk ke chat personal ' . implode(', ', $targetPeerNames) . " ({$catText})."
                : "NOT terkirim di Grup Junso ({$catText}) untuk semua tim.";
        } else {
            $successText = $isSystemRoom
                ? 'Update terbaru berhasil dikirim ke semua tim.'
                : ($isProof
                    ? 'Bukti kerja berhasil dikirim.'
                    : ($isDailyNote ? 'Pesan dikirim dan disimpan di Note.' : 'Pesan berhasil dikirim.'));
        }

        if ($request->expectsJson()) {
            return $this->sentMessagesResponse($user, $dailyTask, $allowAdmin, $createdIds, $primaryRoutedRoomId, $successText);
        }

        return back()->with('success', $successText);
    }

    /** @param  list<int>  $messageIds */
    private function sentMessagesResponse(User $user, DailyTask $dailyTask, bool $allowAdmin, array $messageIds, ?int $routedTaskId, string $successText): JsonResponse
    {
        $isOp = $user->hasAnyRole(UserRole::Owner, UserRole::Karyawan);
        $loaded = DailyTaskMessage::query()
            ->with([
                'sender:id,name,role,is_active,avatar_path,avatar_preset,updated_at',
                'replyTo.sender:id,name',
                'decisionMarker:id,name',
            ])
            ->whereIn('id', $messageIds)
            ->orderBy('id')
            ->get();

        return response()->json([
            'ok' => true,
            'task_id' => $dailyTask->id,
            'routed_task_id' => $routedTaskId,
            'messages' => $loaded->map(
                fn(DailyTaskMessage $m): array => $this->presentMessage($m, $user, $dailyTask, $dailyTask->is_system_room || $allowAdmin, $isOp)
            )->values()->all(),
            'flash_success' => $successText,
        ]);
    }

    private function streamAttachmentResponse(Request $request, DailyTask $dailyTask, DailyTaskMessage $message): BinaryFileResponse
    {
        if ($message->daily_task_id !== $dailyTask->id || $message->attachment_path === null) {
            abort(404);
        }

        if (!Storage::disk('local')->exists($message->attachment_path)) {
            abort(404);
        }

        $fullPath = Storage::disk('local')->path($message->attachment_path);
        $safeName = $message->attachment_name ?: basename($fullPath);
        $headers = ['X-Content-Type-Options' => 'nosniff'];

        $canInline = $message->isImageAttachment() || $message->isVideoAttachment() || $message->attachment_mime === 'application/pdf';
        if ($request->boolean('download') || !$canInline) {
            return response()->download($fullPath, $safeName, $headers);
        }

        return response()->file($fullPath, [
            ...$headers,
            'Content-Type' => $message->attachment_mime ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="' . addslashes($safeName) . '"',
        ]);
    }

    /**
     * @param  Collection<int, DailyTaskMessage>  $messages
     */
    private function deleteMessagesBatch(DailyTask $task, Collection $messages, ?Request $request = null): int
    {
        $paths = $messages->pluck('attachment_path')->filter()->values()->all();
        if ($paths !== []) {
            Storage::disk('local')->delete($paths);
        }

        $routedRefs = $messages
            ->filter(fn(DailyTaskMessage $m): bool => $m->routed_task_id !== null)
            ->map(fn(DailyTaskMessage $m): array => [
                'task_id' => (int) $m->routed_task_id,
                'attachment_name' => $m->attachment_name,
                'attachment_size' => $m->attachment_size,
            ])
            ->values();

        $ids = $messages->pluck('id')->all();
        DailyTaskMessage::query()
            ->whereIn('reply_to_message_id', $ids)
            ->update(['reply_to_message_id' => null]);

        $deleted = DailyTaskMessage::query()
            ->where('daily_task_id', $task->id)
            ->whereIn('id', $ids)
            ->delete();

        $affectedReads = DailyTaskRead::query()
            ->where('daily_task_id', $task->id)
            ->whereIn('last_read_message_id', $ids)
            ->get(['id', 'last_read_message_id']);

        foreach ($affectedReads as $read) {
            $prevId = (int) ($task->messages()->where('id', '<', (int) $read->last_read_message_id)->max('id') ?? 0);
            DailyTaskRead::query()
                ->whereKey($read->id)
                ->update(['last_read_message_id' => $prevId > 0 ? $prevId : null]);
        }

        // Jika pesan yang dihapus terhubung ke NOT hasil instruksi/promote:
        // hapus NOT-nya bila seluruh pesan sumbernya sudah hilang, atau bersihkan lampiran salinannya bila parsial.
        foreach ($routedRefs->pluck('task_id')->unique() as $routedTaskId) {
            $routedTask = DailyTask::query()
                ->whereKey($routedTaskId)
                ->where('is_system_room', false)
                ->where('room_kind', DailyTask::KIND_TASK)
                ->first();
            if ($routedTask === null) {
                continue;
            }

            $stillLinked = DailyTaskMessage::query()
                ->where('routed_task_id', $routedTaskId)
                ->exists();

            if (!$stillLinked) {
                if ($request !== null) {
                    $this->deleteTaskAndFiles($request, $routedTask);
                } else {
                    $routedPaths = $routedTask->messages()->whereNotNull('attachment_path')->pluck('attachment_path')->filter()->all();
                    if ($routedPaths !== []) {
                        Storage::disk('local')->delete($routedPaths);
                    }
                    ActivityEvent::query()->where('link', "/tasks?task={$routedTask->id}")->delete();
                    $routedTask->delete();
                }
                continue;
            }

            // Hapus lampiran salinan yang berasal dari pesan yang baru dihapus.
            foreach ($routedRefs->where('task_id', $routedTaskId) as $ref) {
                if ($ref['attachment_name'] === null) {
                    continue;
                }
                $copied = $routedTask->messages()
                    ->where('attachment_name', $ref['attachment_name'])
                    ->when($ref['attachment_size'] !== null, fn($q) => $q->where('attachment_size', $ref['attachment_size']))
                    ->first();
                if ($copied !== null) {
                    if ($copied->attachment_path !== null) {
                        Storage::disk('local')->delete($copied->attachment_path);
                    }
                    $copied->delete();
                }
            }
        }

        return $deleted;
    }

    private function deleteTaskAndFiles(Request $request, DailyTask $dailyTask): void
    {
        $title = $dailyTask->title;
        $paths = $dailyTask->messages()
            ->whereNotNull('attachment_path')
            ->pluck('attachment_path')
            ->filter()
            ->all();

        if ($paths !== []) {
            Storage::disk('local')->delete($paths);
        }

        // Lepaskan tautan pesan asal yang pernah membuat NOT ini agar tidak meninggalkan tombol "Buka NOT" yang mati.
        DailyTaskMessage::query()
            ->where('routed_task_id', $dailyTask->id)
            ->update([
                'routed_task_id' => null,
                'routed_scope' => null,
                'routed_category' => null,
            ]);

        ActivityEvent::query()
            ->where('link', "/tasks?task={$dailyTask->id}")
            ->delete();

        $participants = $dailyTask->recipients()->pluck('users.id')->push($dailyTask->created_by)->all();
        $dailyTask->delete();
        $this->notifyPrivate($request, $dailyTask, "Menghapus NOT pribadi \"{$title}\"", $participants);
    }

    /**
     * Notifikasi lonceng untuk NOT pribadi hanya dikirim ke pembuat dan penerimanya,
     * bukan ke semua pengguna seperti NOT tim.
     *
     * @param  list<int>|null  $participants  Diisi bila NOT sudah dihapus dan relasinya tidak bisa dibaca lagi.
     */
    /**
     * Kirim pesan dan lampiran langsung ke ruang chat yang sudah ada (Semua Orang, grup Admin, atau personal).
     *
     * @param  list<\Illuminate\Http\UploadedFile>  $files
     * @return array{0: RedirectResponse|JsonResponse, 1: DailyTaskMessage|null}
     */
    private function postIntoExistingRoom(
        Request $request,
        User $user,
        DailyTask $room,
        string $fullText,
        array $files,
        string $roomKind,
        bool $isSystemRoom,
        bool $isDailyNote,
        ?string $routedCategory,
        string $successText,
    ): array {
        $itemsToCreate = $files !== [] ? $files : [null];
        $createdMessages = [];
        $lastMsgId = null;

        foreach ($itemsToCreate as $i => $file) {
            $attachment = $this->storeAttachment($file, $room->id);
            $curText = ($i === 0 && $fullText !== '')
                ? $fullText
                : ('Lampiran: ' . ($attachment['attachment_name'] ?? 'file'));

            $msg = DailyTaskMessage::query()->create([
                'daily_task_id' => $room->id,
                'user_id' => $user->id,
                'message' => $curText,
                'message_type' => $user->userRole() === UserRole::Karyawan ? 'feedback' : 'reply',
                'is_daily_note' => $isDailyNote && $i === 0,
                'routed_category' => $i === 0 ? $routedCategory : null,
                ...$attachment,
            ]);
            $createdMessages[] = $msg;
            $lastMsgId = $msg->id;
        }

        if ($lastMsgId !== null) {
            $this->markTaskReadForUser($room, $user->id, $lastMsgId);
        }

        $firstMessage = $createdMessages[0] ?? null;

        if ($request->expectsJson()) {
            $isOp = $user->hasAnyRole(UserRole::Owner, UserRole::Karyawan);
            $loaded = DailyTaskMessage::query()
                ->with([
                    'sender:id,name,role,is_active,avatar_path,avatar_preset,updated_at',
                    'replyTo.sender:id,name',
                    'decisionMarker:id,name',
                ])
                ->whereIn('id', array_map(fn(DailyTaskMessage $m): int => $m->id, $createdMessages))
                ->orderBy('id')
                ->get();

            return [
                response()->json([
                    'ok' => true,
                    'task_id' => $room->id,
                    'room_kind' => $roomKind,
                    'is_system_room' => $isSystemRoom,
                    'messages' => $loaded->map(
                        fn(DailyTaskMessage $m): array => $this->presentMessage($m, $user, $room, $isSystemRoom, $isOp)
                    )->values()->all(),
                    'flash_success' => $successText,
                ]),
                $firstMessage,
            ];
        }

        return [
            back()->with('created_task_id', $room->id)->with('success', $successText),
            $firstMessage,
        ];
    }

    /**
     * Notifikasi lonceng untuk NOT pribadi hanya dikirim ke pembuat dan penerimanya,
     * bukan ke semua pengguna seperti NOT tim.
     *
     * @param  list<int>|null  $participants  Diisi bila NOT sudah dihapus dan relasinya tidak bisa dibaca lagi.
     */
    private function notifyPrivate(Request $request, DailyTask $task, string $message, ?array $participants = null): void
    {
        if (!$task->is_private) {
            return;
        }
        $request->attributes->set('activity_skip', true);
        /** @var User $actor */
        $actor = $request->user();
        $ids = collect($participants ?? $task->recipients()->pluck('users.id')->push($task->created_by)->all())
            ->filter()->map(fn($id): int => (int) $id)->reject(fn(int $id): bool => $id === $actor->id)->unique();

        $activity = app(ActivityService::class);
        User::query()->whereIn('id', $ids)->get()->each(fn(User $to) => $activity->record(
            actor: $actor,
            module: 'NOT',
            message: $message,
            link: $task->exists ? "/tasks?task={$task->id}" : '/tasks',
            targetUser: $to,
            action: 'tasks.private',
        ));
    }

    /** NOT pribadi yang bukan untuknya dianggap tidak ada. */
    private function ensureVisible(User $user, DailyTask $task): void
    {
        abort_unless($task->isVisibleTo($user), 404);
    }

    /** Hapus NOT: Owner atau pembuatnya (ruang permanen Semua Orang tidak pernah boleh dihapus; grup buatan Admin hanya oleh Administrator). */
    private function canDelete(User $user, DailyTask $task): bool
    {
        if ($task->is_system_room) {
            return false;
        }
        if ($task->room_kind === DailyTask::KIND_GROUP) {
            return $user->userRole() === UserRole::Administrator;
        }

        return $user->canViewFinancialReports() || $task->created_by === $user->id;
    }

    /** Siapa yang menerima NOT: "Semua Karyawan" atau nama penerima yang dicentang. */
    private function audienceLabel(DailyTask $task): string
    {
        if (!$task->is_private) {
            return $task->assignee?->name ?? 'Semua Karyawan';
        }
        $names = $task->relationLoaded('recipients')
            ? $task->recipients->pluck('name')
            : $task->recipients()->pluck('name');

        return $names->isEmpty() ? ($task->assignee?->name ?? 'Pribadi') : $names->implode(', ');
    }

    /**
     * File apa pun boleh dikirim kecuali program dan skrip yang bisa dijalankan,
     * karena file seperti itu berbahaya bila dibuka orang lain.
     */
    private const BLOCKED_EXTENSIONS = [
        'exe',
        'msi',
        'msp',
        'bat',
        'cmd',
        'com',
        'scr',
        'pif',
        'cpl',
        'msc',
        'dll',
        'sys',
        'drv',
        'ps1',
        'psm1',
        'vbs',
        'vbe',
        'js',
        'jse',
        'mjs',
        'wsf',
        'wsh',
        'hta',
        'jar',
        'reg',
        'lnk',
        'inf',
        'php',
        'phtml',
        'phar',
        'php3',
        'php4',
        'php5',
        'php7',
        'php8',
        'pht',
        'sh',
        'bash',
        'cgi',
        'pl',
        'py',
        'htaccess',
        'gadget',
        'application',
        'appref-ms',
        'ws',
        'scf',
        'url',
    ];

    /** Batas file selain video. */
    private const DOC_MAX_KB = 50 * 1024;

    /** Batas jumlah file dalam satu kali kirim. */
    private const MAX_FILES_PER_SEND = 20;

    /** Video apa pun, maksimal 200 MB. Sebagian format tidak terbaca jenisnya oleh server, jadi dikenali dari ekstensi. */
    private const VIDEO_EXTENSIONS = [
        'mp4',
        'm4v',
        'mov',
        'qt',
        'webm',
        'mkv',
        'avi',
        'wmv',
        'asf',
        'flv',
        'f4v',
        '3gp',
        '3g2',
        'mpeg',
        'mpg',
        'mpe',
        'm2v',
        'ts',
        'mts',
        'm2ts',
        'ogv',
        'ogg',
        'vob',
        'hevc',
        'h264',
        'h265',
        'mxf',
        'dv',
        'rm',
        'rmvb',
        'divx',
        'xvid',
        'mod',
        'tod',
        'insv',
        'lrv',
    ];

    /** Jenis isi file yang masih diterima bila ekstensinya video, karena server tidak selalu mengenali format video. */
    private const VIDEO_FALLBACK_MIMES = ['application/octet-stream', 'application/vnd.rn-realmedia', 'application/mxf', 'application/ogg'];

    private const VIDEO_MAX_KB = 200 * 1024;

    /** Pesan yang sama untuk semua formulir lampiran NOT. */
    private const ATTACHMENT_MESSAGES = [
        'attachment.uploaded' => 'File gagal terunggah. Ukurannya kemungkinan melebihi batas server, coba file yang lebih kecil.',
        'attachment.file' => 'File gagal terunggah. Coba pilih ulang filenya.',
    ];

    /**
     * @return list<mixed>
     */
    private function attachmentRules(): array
    {
        return [
            'bail',
            'nullable',
            'file',
            function (string $attribute, mixed $file, \Closure $fail): void {
                if (!$file instanceof UploadedFile) {
                    return;
                }
                $kb = (int) ceil(($file->getSize() ?: 0) / 1024);
                $mime = strtolower((string) $file->getMimeType());
                $ext = strtolower($file->getClientOriginalExtension());
                $name = strtolower($file->getClientOriginalName());

                // Nama seperti "foto.php.jpg" juga ditolak agar server tidak pernah menyimpan skrip.
                $parts = array_slice(explode('.', $name), 1);
                if (
                    array_intersect($parts, self::BLOCKED_EXTENSIONS) !== []
                    || in_array(strtolower((string) $file->guessExtension()), self::BLOCKED_EXTENSIONS, true)
                    || in_array($mime, ['application/x-dosexec', 'application/x-msdownload', 'application/x-executable', 'text/x-php', 'application/x-php', 'application/x-httpd-php'], true)
                ) {
                    $fail('File program atau skrip seperti EXE, BAT, PHP, atau JS tidak boleh dikirim demi keamanan.');

                    return;
                }

                $isVideo = str_starts_with($mime, 'video/')
                    || (in_array($ext, self::VIDEO_EXTENSIONS, true) && in_array($mime, self::VIDEO_FALLBACK_MIMES, true));
                if ($isVideo) {
                    if ($kb > self::VIDEO_MAX_KB) {
                        $fail('Ukuran video maksimal 200 MB.');
                    }

                    return;
                }

                if ($kb > self::DOC_MAX_KB) {
                    $fail('Ukuran file maksimal 50 MB. Video boleh sampai 200 MB.');
                }
            }
        ];
    }

    /**
     * @return array{attachment_path: string|null, attachment_name: string|null, attachment_mime: string|null, attachment_size: int|null}
     */
    private function storeAttachment(?UploadedFile $file, int $taskId): array
    {
        if ($file === null) {
            return [
                'attachment_path' => null,
                'attachment_name' => null,
                'attachment_mime' => null,
                'attachment_size' => null,
            ];
        }

        $orig = preg_replace('/[^\pL\pN._ -]+/u', '-', $file->getClientOriginalName()) ?: 'lampiran';
        $safeName = Str::limit(trim($orig), 180, '');
        $storedPath = Storage::disk('local')->putFile("task-attachments/{$taskId}", $file);

        return [
            'attachment_path' => $storedPath ?: null,
            'attachment_name' => $safeName,
            'attachment_mime' => $file->getMimeType() ?: $file->getClientMimeType(),
            'attachment_size' => (int) ($file->getSize() ?? 0),
        ];
    }

    /** Mengubah status / menandai keputusan: Owner, pembuat NOT, penerima NOT, atau NOT untuk semua karyawan. */
    private function canActOnTask(User $user, DailyTask $task): bool
    {
        if ($task->is_private) {
            return $task->created_by === $user->id
                || ($task->relationLoaded('recipients')
                    ? $task->recipients->contains('id', $user->id)
                    : $task->recipients()->whereKey($user->id)->exists());
        }

        return $user->canViewFinancialReports()
            || $task->created_by === $user->id
            || $task->assigned_to === null
            || $task->assigned_to === $user->id;
    }

    private function authorizeTaskAccess(User $user, DailyTask $task): void
    {
        if (!$this->canActOnTask($user, $task)) {
            abort(403, 'Anda tetap bisa berdiskusi lewat chat, namun perubahan status dan keputusan hanya untuk Owner, pembuat, atau penerima NOT.');
        }
    }

    private function sanitizeSourcePath(?string $path): ?string
    {
        $clean = trim((string) $path);
        if ($clean === '' || !str_starts_with($clean, '/') || str_starts_with($clean, '//')) {
            return null;
        }

        return mb_substr($clean, 0, 255);
    }

    private function categoryLabel(string $code): string
    {
        foreach (self::CATEGORIES as $cat) {
            if ($cat['value'] === $code) {
                return $cat['label'];
            }
        }

        return 'Operasional';
    }
}
