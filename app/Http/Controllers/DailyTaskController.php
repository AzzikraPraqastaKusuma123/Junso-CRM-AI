<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\DailyTaskRead;
use App\Models\User;
use App\Models\WeeklyRecap;
use App\Services\ActivityService;
use App\Services\HostLiveScheduleService;
use App\Services\VideoLinkService;
use App\Services\WeeklyRecapService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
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

    public function index(Request $request, WeeklyRecapService $recaps, HostLiveScheduleService $hostLive): Response
    {
        /** @var User $user */
        $user = $request->user();
        $canAssign = $user->canViewFinancialReports();

        $date = (string) $request->query('date', 'all');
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
        $mode = in_array($request->query('mode'), ['week', 'timeline', 'live'], true) ? (string) $request->query('mode') : 'chat';
        $category = (string) $request->query('category', 'all');
        if ($category !== 'all' && ! in_array($category, array_column(self::CATEGORIES, 'value'), true)) {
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
            $q->whereHas('reads', fn ($r) => $r->where('user_id', $user->id)->whereNotNull('hidden_at'));
        };
        $baseQuery = DailyTask::query()
            ->visibleTo($user)
            ->with([
                'creator:id,name,role,avatar_path,avatar_preset,updated_at',
                'assignee:id,name,role,avatar_path,avatar_preset,updated_at',
                'recipients:id,name,role,avatar_path,avatar_preset,updated_at',
                'messages.sender:id,name,role,avatar_path,avatar_preset,updated_at',
                'messages.decisionMarker:id,name',
                'reads' => fn ($q) => $q->where('user_id', $user->id),
            ]);
        $mine = function ($q) use ($user): void {
            $q->where(function ($sub) use ($user): void {
                $sub->where('created_by', $user->id)
                    ->orWhere(fn ($team) => $team->whereNull('assigned_to')->where('is_private', false))
                    ->orWhereHas('recipients', fn ($r) => $r->whereKey($user->id));
            });
        };

        $selectedTaskId = $request->filled('task') ? (int) $request->query('task') : null;
        if ($selectedTaskId !== null) {
            $selectedTask = DailyTask::query()->visibleTo($user)->find($selectedTaskId);
            if ($selectedTask !== null) {
                $this->markTaskReadForUser($selectedTask, $user->id);
            } else {
                $selectedTaskId = null;
            }
        }

        // Angka ringkasan karyawan tetap menghitung NOT miliknya sendiri.
        $statsTasks = DailyTask::query()->visibleTo($user)->when(! $canAssign, $mine)->get(['id', 'status', 'task_date', 'start_date', 'end_date']);
        $todayStats = $statsTasks->filter(fn (DailyTask $t): bool => $this->coversDate($t, $todayWib));

        // "Hari Ini" = NOT yang jadwalnya mencakup hari ini, termasuk tugas beberapa hari.
        $onDate = function ($q, string $day): void {
            $q->whereDate('start_date', '<=', $day)->whereDate('end_date', '>=', $day);
        };

        $tasks = (clone $baseQuery)
            ->when($date === 'today', fn ($q) => $onDate($q, $todayWib))
            ->when($date !== 'all' && $date !== 'today' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1, function ($q) use ($date, $onDate): void {
                $onDate($q, $date);
            })
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($listView === 'archive', fn ($q) => $q->where($archived)->whereNot($hiddenByMe))
            ->when($listView === 'active', fn ($q) => $q->whereNot($archived)->whereNot($hiddenByMe))
            ->when($listView === 'hidden', $hiddenByMe)
            ->when($category !== 'all', fn ($q) => $q->where('category', $category))
            ->when($assignee === 'mine', $mine)
            ->when($assignee === 'private', fn ($q) => $q->where('is_private', true))
            ->when(! in_array($assignee, ['all', 'mine', 'private'], true), function ($q) use ($assignee): void {
                if ($assignee === 'team') {
                    $q->whereNull('assigned_to')->where('is_private', false);
                } else {
                    $q->whereHas('recipients', fn ($r) => $r->whereKey((int) $assignee));
                }
            })
            ->orderByLatestActivity()
            ->get()
            ->map($present = function (DailyTask $task) use ($user, $todayWib): array {
                $canAct = $this->canActOnTask($user, $task);
                $lastReadId = (int) ($task->reads->first()?->last_read_message_id ?? 0);
                $lastMineId = (int) ($task->messages->where('user_id', $user->id)->max('id') ?? 0);
                $cutoffId = max($lastReadId, $lastMineId);
                // Badge "belum dibaca" muncul untuk NOT miliknya/tim atau thread yang pernah ia ikuti chat.
                $unreadCount = ($canAct || $lastMineId > 0)
                    ? $task->messages
                        ->filter(fn (DailyTaskMessage $m): bool => $m->id > $cutoffId && $m->user_id !== $user->id)
                        ->count()
                    : 0;

                return [
                    'id' => $task->id,
                    'title' => $task->title,
                    'description' => $task->description,
                    'category' => $task->category,
                    'category_label' => $this->categoryLabel($task->category),
                    'priority' => $task->priority->value,
                    'priority_label' => $task->priority->label(),
                    'status' => $task->status->value,
                    'status_label' => $task->status->label(),
                    'task_date' => $task->task_date->toDateString(),
                    'start_date' => ($task->start_date ?? $task->task_date)->toDateString(),
                    'end_date' => ($task->end_date ?? $task->task_date)->toDateString(),
                    'is_overdue' => $this->isOverdue($task, $todayWib),
                    'can_schedule' => $this->canSchedule($user, $task),
                    'due_time' => $task->due_time,
                    'is_pinned_note' => (bool) $task->is_pinned_note,
                    'source_path' => $task->source_path,
                    'source_label' => $task->source_label,
                    'creator_name' => $task->creator?->name ?? 'Owner',
                    'creator_role_label' => $task->creator?->userRole()->label() ?? 'Owner',
                    'creator_avatar_url' => $task->creator?->avatarUrl(),
                    'creator_avatar_preset' => $task->creator?->resolvedAvatarPreset() ?? 'owner_female',
                    'assigned_to' => $task->assigned_to,
                    'assignee_name' => $this->audienceLabel($task),
                    'assignee_avatar_url' => $task->assignee?->avatarUrl(),
                    'assignee_avatar_preset' => $task->assignee?->resolvedAvatarPreset() ?? 'staff_casual',
                    'is_private' => (bool) $task->is_private,
                    'recipients' => $task->recipients->map(fn (User $r): array => [
                        'id' => $r->id,
                        'name' => $r->name,
                        'avatar_url' => $r->avatarUrl(),
                        'avatar_preset' => $r->resolvedAvatarPreset(),
                    ])->values()->all(),
                    'is_hidden' => $task->reads->first()?->hidden_at !== null,
                    'can_delete' => $this->canDelete($user, $task),
                    'submitted_at' => $task->submitted_at?->toIso8601String(),
                    'completed_at' => $task->completed_at?->toIso8601String(),
                    'created_at' => $task->created_at?->toIso8601String(),
                    'attachments_count' => $task->messages->whereNotNull('attachment_path')->count(),
                    'proof_count' => $task->messages->where('is_proof', true)->count(),
                    'decisions_count' => $task->messages->where('is_decision', true)->count(),
                    'unread_count' => $unreadCount,
                    'can_act' => $canAct,
                    'can_chat' => true,
                    'messages' => $task->messages->map(fn (DailyTaskMessage $msg): array => [
                        'id' => $msg->id,
                        'user_id' => $msg->user_id,
                        'sender_name' => $msg->sender?->name ?? 'Pengguna',
                        'sender_role' => $msg->sender?->userRole()->value ?? 'karyawan',
                        'sender_role_label' => $msg->sender?->userRole()->label() ?? 'Karyawan',
                        'sender_avatar_url' => $msg->sender?->avatarUrl(),
                        'sender_avatar_preset' => $msg->sender?->resolvedAvatarPreset() ?? 'staff_casual',
                        'is_mine' => $msg->user_id === $user->id,
                        'message' => $msg->message,
                        'forwarded_from' => $msg->forwarded_from,
                        'message_type' => $msg->message_type,
                        'attachment_url' => $msg->attachment_path !== null
                            ? route('tasks.attachments.show', ['dailyTask' => $task->id, 'message' => $msg->id])
                            : null,
                        'attachment_name' => $msg->attachment_name,
                        'attachment_mime' => $msg->attachment_mime,
                        'attachment_size' => $msg->attachment_size,
                        'attachment_is_image' => $msg->isImageAttachment(),
                        'attachment_is_video' => $msg->isVideoAttachment(),
                        'is_proof' => (bool) $msg->is_proof,
                        'is_daily_note' => (bool) $msg->is_daily_note,
                        'is_decision' => (bool) $msg->is_decision,
                        'decision_marked_by' => $msg->decisionMarker?->name,
                        'decision_marked_at' => $msg->decision_marked_at?->toIso8601String(),
                        'created_at' => $msg->created_at?->toIso8601String(),
                    ])->values()->all(),
                ];
            })
            ->values()
            ->all();

        // NOT yang dibuka dari Note atau Timeline tetap tampil walau di luar filter, misalnya sudah diarsip.
        if ($selectedTaskId !== null && ! in_array($selectedTaskId, array_column($tasks, 'id'), true)) {
            $extra = (clone $baseQuery)->whereKey($selectedTaskId)->first();
            if ($extra !== null) {
                array_unshift($tasks, $present($extra));
            }
        }

        // Daftar staf (dan Owner untuk Karyawan) untuk filter & pengiriman NOT/chat.
        $employees = $user->hasAnyRole(UserRole::Owner, UserRole::Karyawan)
            ? User::query()
                ->where('is_active', true)
                ->whereIn(
                    'role',
                    $canAssign
                        ? [UserRole::Karyawan->value]
                        : [UserRole::Owner->value, UserRole::Karyawan->value]
                )
                ->orderByRaw("CASE WHEN role = 'owner' THEN 0 ELSE 1 END")
                ->orderBy('name')
                ->get(['id', 'name', 'email', 'role', 'avatar_path', 'avatar_preset', 'updated_at'])
                ->map(fn (User $u): array => [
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
            'tasks' => $tasks,
            'selectedTaskId' => $selectedTaskId,
            'canAssign' => $canAssign,
            'canCreateNote' => true,
            'employees' => $employees,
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
            'notes' => $view === 'notes' ? $this->notesFeed($user) : [],
            'notesCount' => DailyTaskMessage::query()->where('is_daily_note', true)
                ->whereHas('task', fn ($q) => $q->visibleTo($user))->count(),
            'weeklyRecaps' => WeeklyRecap::query()->orderByDesc('week_start')->limit(12)->get()
                ->map(fn (WeeklyRecap $r): array => $recaps->present($r))->all(),
            'selectedRecapId' => $request->filled('recap') ? (int) $request->query('recap') : null,
            'archiveDays' => self::ARCHIVE_DAYS,
            'archivedCount' => DailyTask::query()->visibleTo($user)->where($archived)->whereNot($hiddenByMe)->count(),
            'hiddenCount' => DailyTask::query()->visibleTo($user)->where($hiddenByMe)->count(),
            'stats' => [
                'total_all' => $statsTasks->count(),
                'today_total' => $todayStats->count(),
                'pending' => $statsTasks->where('status', TaskStatus::Pending)->count(),
                'in_progress' => $statsTasks->where('status', TaskStatus::InProgress)->count(),
                'submitted' => $statsTasks->where('status', TaskStatus::Submitted)->count(),
                'completed' => $statsTasks->where('status', TaskStatus::Completed)->count(),
                'revision' => $statsTasks->where('status', TaskStatus::Revision)->count(),
            ],
            'statuses' => array_map(fn (TaskStatus $s): array => [
                'value' => $s->value,
                'label' => $s->label(),
            ], TaskStatus::cases()),
            'priorities' => array_map(fn (TaskPriority $p): array => [
                'value' => $p->value,
                'label' => $p->label(),
            ], TaskPriority::cases()),
            'categories' => self::CATEGORIES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:180', 'required_without_all:description,attachment,attachments'],
            'description' => ['nullable', 'string', 'max:3000'],
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            // Penerima NOT pribadi, boleh lebih dari satu. Kosong berarti untuk semua tim.
            'recipient_ids' => ['nullable', 'array', 'max:50'],
            'recipient_ids.*' => ['integer', 'distinct', Rule::exists('users', 'id')
                ->where('is_active', true)
                ->whereIn('role', [UserRole::Owner->value, UserRole::Karyawan->value])],
            'attachments' => ['nullable', 'array', 'max:'.self::MAX_FILES_PER_SEND],
            'attachments.*' => $this->attachmentRules(),
            'category' => ['nullable', Rule::in(array_column(self::CATEGORIES, 'value'))],
            'priority' => ['nullable', Rule::enum(TaskPriority::class)],
            'task_date' => ['nullable', 'date'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'due_time' => ['nullable', 'string', 'max:16'],
            'is_pinned_note' => ['nullable', 'boolean'],
            'source_path' => ['nullable', 'string', 'max:255'],
            'source_label' => ['nullable', 'string', 'max:120'],
            'attachment' => $this->attachmentRules(),
        ], [
            'title.required_without_all' => 'Tulis isi catatan, judul tugas, atau pilih file terlebih dahulu.',
            ...self::ATTACHMENT_MESSAGES,
            'attachments.max' => 'Maksimal '.self::MAX_FILES_PER_SEND.' file sekali kirim.',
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

        // Penerima yang dicentang, tanpa pembuatnya sendiri. Satu penerima disimpan juga di assigned_to.
        $recipientIds = collect($validated['recipient_ids'] ?? [])
            ->when(isset($validated['assigned_to']), fn ($c) => $c->push($validated['assigned_to']))
            ->map(fn ($id): int => (int) $id)
            ->reject(fn (int $id): bool => $id === $user->id)
            ->unique()
            ->values();
        $isPrivate = $recipientIds->isNotEmpty();

        $task = DailyTask::query()->create([
            'created_by' => $user->id,
            'assigned_to' => $recipientIds->count() === 1 ? $recipientIds->first() : null,
            'is_private' => $isPrivate,
            'title' => $rawTitle,
            'description' => $rawDesc !== '' ? $rawDesc : null,
            'category' => $validated['category'] ?? 'operasional',
            'priority' => $validated['priority'] ?? ($isPinned ? TaskPriority::High->value : TaskPriority::Normal->value),
            'status' => TaskStatus::Pending,
            'task_date' => $startDate,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'due_time' => isset($validated['due_time']) && trim($validated['due_time']) !== '' ? trim($validated['due_time']) : null,
            'is_pinned_note' => $isPinned,
            'source_path' => $sourcePath,
            'source_label' => $sourceLabel,
        ]);

        if ($isPrivate) {
            $task->recipients()->syncWithoutDetaching($recipientIds->all());
        }

        // Setiap file menjadi satu pesan, pesan pertama membawa isi catatan.
        $files = array_values(array_filter([$request->file('attachment'), ...((array) $request->file('attachments', []))]));
        $lastMsgId = null;
        foreach ($files as $i => $file) {
            $lastMsgId = DailyTaskMessage::query()->create([
                'daily_task_id' => $task->id,
                'user_id' => $user->id,
                'message' => $i === 0 ? ($rawDesc !== '' ? $rawDesc : $rawTitle) : 'Lampiran: '.$file->getClientOriginalName(),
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
            ? ' untuk '.User::query()->whereIn('id', $recipientIds)->orderBy('name')->pluck('name')->implode(', ')
            : '';

        return back()->with(
            'success',
            $isPinned
                ? "Note \"{$title}\" berhasil dikirim{$to}."
                : ($isOwner
                    ? "Tugas \"{$title}\" berhasil dibuat{$to}."
                    : "Note / chat \"{$title}\" berhasil dikirim{$to}.")
        );
    }

    /** Owner membuat ulang ringkasan minggu lalu (mis. setelah ada NOT yang telat ditutup). */
    public function regenerateRecap(Request $request, WeeklyRecapService $recaps): RedirectResponse
    {
        $request->attributes->set('activity_skip', true);
        $recap = $recaps->generate(null, true);

        return redirect("/tasks?recap={$recap->id}")->with('success', "Ringkasan mingguan {$recap->label()} sudah diperbarui.");
    }

    public function togglePin(Request $request, DailyTask $dailyTask): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->ensureVisible($user, $dailyTask);
        $nextPinned = ! $dailyTask->is_pinned_note;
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
                    ->filter(fn ($id): bool => $id !== null && (int) $id !== $user->id)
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
        $this->authorizeTaskAccess($user, $dailyTask);

        $validated = $request->validate([
            'status' => ['required', Rule::enum(TaskStatus::class)],
            'note' => ['nullable', 'string', 'max:1500'],
            'attachment' => $this->attachmentRules(),
        ], [
            ...self::ATTACHMENT_MESSAGES,
        ]);

        $nextStatus = TaskStatus::from($validated['status']);

        if (! $user->canViewFinancialReports() && ! in_array($nextStatus, [TaskStatus::InProgress, TaskStatus::Submitted], true)) {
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

    public function storeMessage(Request $request, DailyTask $dailyTask): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->ensureVisible($user, $dailyTask);
        abort_unless($user->hasAnyRole(UserRole::Owner, UserRole::Karyawan), 403, 'Hanya Owner dan Karyawan yang dapat mengirim chat di NOT.');

        $validated = $request->validate([
            'message' => ['nullable', 'string', 'required_without:attachment', 'max:2000'],
            'attachment' => $this->attachmentRules(),
            'is_proof' => ['nullable', 'boolean'],
            'is_daily_note' => ['nullable', 'boolean'],
        ], [
            'message.required_without' => 'Tulis pesan atau pilih file lampiran terlebih dahulu.',
            ...self::ATTACHMENT_MESSAGES,
        ]);

        $attachment = $this->storeAttachment($request->file('attachment'), $dailyTask->id);
        $rawText = app(VideoLinkService::class)->expandShortLinks(trim((string) ($validated['message'] ?? '')));
        $isProof = (bool) ($validated['is_proof'] ?? false) && $attachment['attachment_path'] !== null;
        // Owner dan Karyawan sama-sama boleh menandai pesan sebagai Note.
        $isDailyNote = (bool) ($validated['is_daily_note'] ?? false);

        $messageBody = $rawText !== ''
            ? $rawText
            : ($isProof ? "Bukti kerja: {$attachment['attachment_name']}" : "Lampiran: {$attachment['attachment_name']}");

        $msg = DailyTaskMessage::query()->create([
            'daily_task_id' => $dailyTask->id,
            'user_id' => $user->id,
            'message' => $messageBody,
            'message_type' => $user->userRole() === UserRole::Karyawan ? 'feedback' : 'reply',
            'is_proof' => $isProof,
            'is_daily_note' => $isDailyNote,
            ...$attachment,
        ]);

        $this->markTaskReadForUser($dailyTask, $user->id, $msg->id);

        return back()->with('success', $isProof
            ? 'Bukti kerja berhasil dikirim.'
            : ($isDailyNote ? 'Pesan dikirim dan disimpan di Note.' : 'Pesan berhasil dikirim.'));
    }

    /** Mengatur tanggal mulai, selesai, dan jam batas NOT dari Timeline. */
    public function updateSchedule(Request $request, DailyTask $dailyTask): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->ensureVisible($user, $dailyTask);
        abort_unless($this->canSchedule($user, $dailyTask), 403, 'Jadwal hanya bisa diatur oleh Owner atau pembuat NOT.');

        $validated = $request->validate([
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'due_time' => ['nullable', 'date_format:H:i'],
        ], [
            'end_date.after_or_equal' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.',
        ]);

        $dailyTask->update([
            'task_date' => $validated['start_date'],
            'start_date' => $validated['start_date'],
            'end_date' => $validated['end_date'],
            'due_time' => $validated['due_time'] ?? $dailyTask->due_time,
        ]);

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
        $message->forceFill(['is_daily_note' => ! $message->is_daily_note])->saveQuietly();

        return back()->with('success', $message->is_daily_note ? 'Pesan disimpan di Note.' : 'Pesan dilepas dari Note.');
    }

    /**
     * Data Minggu Ini dan Timeline: NOT yang jadwalnya beririsan dengan rentang tampilan.
     *
     * @return array<string, mixed>
     */
    private function schedulePayload(Request $request, User $user, string $mode, string $todayWib): array
    {
        $span = (int) $request->query('span', $mode === 'week' ? 7 : 14);
        $span = $mode === 'week' ? 7 : (in_array($span, self::SPANS, true) ? $span : 14);

        $fromRaw = (string) $request->query('from', '');
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromRaw) === 1
            ? Carbon::parse($fromRaw, self::TZ)
            : Carbon::parse($todayWib, self::TZ);
        $from = $from->startOfWeek(Carbon::MONDAY);
        $to = $from->copy()->addDays($span - 1);

        $assignee = (string) $request->query('assignee', 'all');

        $items = DailyTask::query()
            ->visibleTo($user)
            ->with(['assignee:id,name', 'creator:id,name', 'recipients:id,name'])
            ->whereDate('start_date', '<=', $to->toDateString())
            ->whereDate('end_date', '>=', $from->toDateString())
            ->when($assignee === 'team', fn ($q) => $q->whereNull('assigned_to')->where('is_private', false))
            ->when($assignee === 'private', fn ($q) => $q->where('is_private', true))
            ->when($assignee === 'mine', fn ($q) => $q->where(fn ($s) => $s
                ->where(fn ($team) => $team->whereNull('assigned_to')->where('is_private', false))
                ->orWhereHas('recipients', fn ($r) => $r->whereKey($user->id))))
            ->when(ctype_digit($assignee), fn ($q) => $q->whereHas('recipients', fn ($r) => $r->whereKey((int) $assignee)))
            ->orderBy('start_date')
            ->orderByRaw('CASE WHEN due_time IS NULL THEN 1 ELSE 0 END')
            ->orderBy('due_time')
            ->limit(400)
            ->get()
            ->map(fn (DailyTask $t): array => [
                'id' => $t->id,
                'title' => $t->title,
                'status' => $t->status->value,
                'status_label' => $t->status->label(),
                'priority' => $t->priority->value,
                'category_label' => $this->categoryLabel($t->category),
                'start_date' => ($t->start_date ?? $t->task_date)->toDateString(),
                'end_date' => ($t->end_date ?? $t->task_date)->toDateString(),
                'due_time' => $t->due_time,
                'assigned_to' => $t->assigned_to,
                'assignee_name' => $this->audienceLabel($t),
                'is_private' => (bool) $t->is_private,
                'creator_name' => $t->creator?->name ?? 'Owner',
                'is_overdue' => $this->isOverdue($t, $todayWib),
                'can_act' => $this->canActOnTask($user, $t),
                'can_schedule' => $this->canSchedule($user, $t),
            ])
            ->values()
            ->all();

        return [
            'mode' => $mode,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'span' => $span,
            'today' => $todayWib,
            'items' => $items,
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
            ->with(['sender:id,name,role,avatar_path,avatar_preset,updated_at', 'task:id,title,status'])
            ->where('is_daily_note', true)
            ->whereHas('task', fn ($q) => $q->visibleTo($user))
            ->latest('id')
            ->limit(200)
            ->get()
            ->filter(fn (DailyTaskMessage $m): bool => $m->task !== null)
            ->map(fn (DailyTaskMessage $m): array => [
                'key' => 'm'.$m->id,
                'kind' => 'message',
                'message_id' => $m->id,
                'task_id' => $m->daily_task_id,
                'task_title' => $m->task->title,
                'text' => (string) $m->message,
                'attachment_name' => $m->attachment_name,
                'sender_id' => $m->user_id,
                'sender_name' => $m->sender?->name ?? 'Pengguna',
                'sender_role' => $m->sender?->userRole()->value ?? 'karyawan',
                'sender_role_label' => $m->sender?->userRole()->label() ?? 'Karyawan',
                'sender_avatar_url' => $m->sender?->avatarUrl(),
                'sender_avatar_preset' => $m->sender?->resolvedAvatarPreset(),
                'created_at' => $m->created_at?->toIso8601String(),
            ]);

        $pinned = DailyTask::query()
            ->with('creator:id,name,role,avatar_path,avatar_preset,updated_at')
            ->visibleTo($user)
            ->where('is_pinned_note', true)
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (DailyTask $t): array => [
                'key' => 't'.$t->id,
                'kind' => 'pinned',
                'message_id' => null,
                'task_id' => $t->id,
                'task_title' => $t->title,
                // Judul tidak diulang bila isi catatan sudah diawali judul yang sama.
                'text' => str_starts_with(trim((string) $t->description), $t->title)
                    ? trim((string) $t->description)
                    : trim($t->title."\n".($t->description ?? '')),
                'attachment_name' => null,
                'sender_id' => $t->created_by,
                'sender_name' => $t->creator?->name ?? 'Owner',
                'sender_role' => $t->creator?->userRole()->value ?? 'owner',
                'sender_role_label' => $t->creator?->userRole()->label() ?? 'Owner',
                'sender_avatar_url' => $t->creator?->avatarUrl(),
                'sender_avatar_preset' => $t->creator?->resolvedAvatarPreset(),
                'created_at' => $t->created_at?->toIso8601String(),
            ]);

        return $messages->concat($pinned)
            ->sortByDesc('created_at')
            ->values()
            ->all();
    }

    private function coversDate(DailyTask $task, string $day): bool
    {
        $start = ($task->start_date ?? $task->task_date)?->toDateString();
        $end = ($task->end_date ?? $task->task_date)?->toDateString();

        return $start !== null && $end !== null && $start <= $day && $end >= $day;
    }

    private function isOverdue(DailyTask $task, string $todayWib): bool
    {
        $end = ($task->end_date ?? $task->task_date)?->toDateString();

        return $end !== null
            && $end < $todayWib
            && ! in_array($task->status, [TaskStatus::Completed, TaskStatus::Submitted], true);
    }

    /** Jadwal boleh diatur Owner atau pembuat NOT. */
    private function canSchedule(User $user, DailyTask $task): bool
    {
        return $user->canViewFinancialReports() || $task->created_by === $user->id;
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
        $this->authorizeTaskAccess($user, $dailyTask);
        abort_if($message->daily_task_id !== $dailyTask->id, 404);
        abort_if($message->message_type === 'status_update' && trim((string) $message->message) === '', 422);

        $on = ! $message->is_decision;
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
        // Lampiran NOT pribadi hanya untuk pembuat dan penerimanya.

        if ($message->daily_task_id !== $dailyTask->id || $message->attachment_path === null) {
            abort(404);
        }

        if (! Storage::disk('local')->exists($message->attachment_path)) {
            abort(404);
        }

        $fullPath = Storage::disk('local')->path($message->attachment_path);
        $safeName = $message->attachment_name ?: basename($fullPath);
        $headers = ['X-Content-Type-Options' => 'nosniff'];

        $canInline = $message->isImageAttachment() || $message->isVideoAttachment() || $message->attachment_mime === 'application/pdf';
        if ($request->boolean('download') || ! $canInline) {
            return response()->download($fullPath, $safeName, $headers);
        }

        return response()->file($fullPath, [
            ...$headers,
            'Content-Type' => $message->attachment_mime ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="'.addslashes($safeName).'"',
        ]);
    }

    /** Sembunyikan NOT dari daftar orang ini saja, atau tampilkan lagi. NOT tetap ada untuk orang lain. */
    public function toggleHidden(Request $request, DailyTask $dailyTask): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->ensureVisible($user, $dailyTask);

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
            'user_ids.*' => ['integer', 'distinct', Rule::exists('users', 'id')
                ->where('is_active', true)
                ->whereIn('role', [UserRole::Owner->value, UserRole::Karyawan->value])],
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
            ?? Str::limit(($message->sender?->name ?? 'Pengguna').', dari NOT '.$dailyTask->title, 200, '');

        $people = collect($validated['user_ids'] ?? [])->map(fn ($id): int => (int) $id)
            ->reject(fn (int $id): bool => $id === $user->id)->unique()->values();
        if ($people->isNotEmpty()) {
            $today = now(self::TZ)->toDateString();
            $private = DailyTask::query()->create([
                'created_by' => $user->id,
                'assigned_to' => $people->count() === 1 ? $people->first() : null,
                'is_private' => true,
                'title' => Str::limit('Diteruskan: '.trim(preg_replace('/\s+/', ' ', (string) ($message->message ?: $message->attachment_name ?: $dailyTask->title))), 75, '...'),
                'category' => $dailyTask->category,
                'priority' => TaskPriority::Normal->value,
                'status' => TaskStatus::Pending,
                'task_date' => $today,
                'start_date' => $today,
                'end_date' => $today,
            ]);
            $private->recipients()->syncWithoutDetaching($people->all());
            $targets->push($private);
        }
        $hasFile = $message->attachment_path !== null && Storage::disk('local')->exists($message->attachment_path);

        foreach ($targets as $target) {
            $copy = [];
            if ($hasFile) {
                $ext = pathinfo((string) $message->attachment_path, PATHINFO_EXTENSION);
                $newPath = "task-attachments/{$target->id}/".Str::random(40).($ext !== '' ? '.'.$ext : '');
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
                'user_id' => $user->id,
                'message' => (string) ($message->message ?: ($message->attachment_name ? 'Lampiran: '.$message->attachment_name : '')),
                'forwarded_from' => $origin,
                'message_type' => $user->userRole() === UserRole::Karyawan ? 'feedback' : 'reply',
                ...$copy,
            ]);
            $this->markTaskReadForUser($target, $user->id, $msg->id);
        }

        $names = $targets->pluck('title')->map(fn ($t): string => '"'.Str::limit((string) $t, 40).'"')->implode(', ');

        return back()->with('success', "Pesan diteruskan ke {$names}.");
    }

    public function destroy(Request $request, DailyTask $dailyTask): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->ensureVisible($user, $dailyTask);
        abort_unless($this->canDelete($user, $dailyTask), 403, 'NOT hanya bisa dihapus oleh pembuatnya atau Owner. Anda bisa menyembunyikannya dari daftar Anda.');

        $title = $dailyTask->title;
        $paths = $dailyTask->messages()
            ->whereNotNull('attachment_path')
            ->pluck('attachment_path')
            ->filter()
            ->all();

        if ($paths !== []) {
            Storage::disk('local')->delete($paths);
        }

        $participants = $dailyTask->recipients()->pluck('users.id')->push($dailyTask->created_by)->all();
        $dailyTask->delete();
        $this->notifyPrivate($request, $dailyTask, "Menghapus NOT pribadi \"{$title}\"", $participants);

        return back()->with('success', "NOT \"{$title}\" telah dihapus.");
    }

    /**
     * Notifikasi lonceng untuk NOT pribadi hanya dikirim ke pembuat dan penerimanya,
     * bukan ke semua pengguna seperti NOT tim.
     *
     * @param  list<int>|null  $participants  Diisi bila NOT sudah dihapus dan relasinya tidak bisa dibaca lagi.
     */
    private function notifyPrivate(Request $request, DailyTask $task, string $message, ?array $participants = null): void
    {
        if (! $task->is_private) {
            return;
        }
        $request->attributes->set('activity_skip', true);
        /** @var User $actor */
        $actor = $request->user();
        $ids = collect($participants ?? $task->recipients()->pluck('users.id')->push($task->created_by)->all())
            ->filter()->map(fn ($id): int => (int) $id)->reject(fn (int $id): bool => $id === $actor->id)->unique();

        $activity = app(ActivityService::class);
        User::query()->whereIn('id', $ids)->get()->each(fn (User $to) => $activity->record(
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

    /** Hapus NOT: Owner atau pembuatnya. Orang lain cukup menyembunyikan dari daftarnya. */
    private function canDelete(User $user, DailyTask $task): bool
    {
        return $user->canViewFinancialReports() || $task->created_by === $user->id;
    }

    /** Siapa yang menerima NOT: "Semua Karyawan" atau nama penerima yang dicentang. */
    private function audienceLabel(DailyTask $task): string
    {
        if (! $task->is_private) {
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
        'exe', 'msi', 'msp', 'bat', 'cmd', 'com', 'scr', 'pif', 'cpl', 'msc', 'dll', 'sys', 'drv',
        'ps1', 'psm1', 'vbs', 'vbe', 'js', 'jse', 'mjs', 'wsf', 'wsh', 'hta', 'jar', 'reg', 'lnk', 'inf',
        'php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'php8', 'pht', 'sh', 'bash', 'cgi', 'pl', 'py',
        'htaccess', 'gadget', 'application', 'appref-ms', 'ws', 'scf', 'url',
    ];

    /** Batas file selain video. */
    private const DOC_MAX_KB = 50 * 1024;

    /** Batas jumlah file dalam satu kali kirim saat membuat NOT. */
    private const MAX_FILES_PER_SEND = 10;

    /** Video apa pun, maksimal 200 MB. Sebagian format tidak terbaca jenisnya oleh server, jadi dikenali dari ekstensi. */
    private const VIDEO_EXTENSIONS = [
        'mp4', 'm4v', 'mov', 'qt', 'webm', 'mkv', 'avi', 'wmv', 'asf', 'flv', 'f4v', '3gp', '3g2',
        'mpeg', 'mpg', 'mpe', 'm2v', 'ts', 'mts', 'm2ts', 'ogv', 'ogg', 'vob', 'hevc', 'h264', 'h265',
        'mxf', 'dv', 'rm', 'rmvb', 'divx', 'xvid', 'mod', 'tod', 'insv', 'lrv',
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
        return ['bail', 'nullable', 'file', function (string $attribute, mixed $file, \Closure $fail): void {
            if (! $file instanceof UploadedFile) {
                return;
            }
            $kb = (int) ceil(($file->getSize() ?: 0) / 1024);
            $mime = strtolower((string) $file->getMimeType());
            $ext = strtolower($file->getClientOriginalExtension());
            $name = strtolower($file->getClientOriginalName());

            // Nama seperti "foto.php.jpg" juga ditolak agar server tidak pernah menyimpan skrip.
            $parts = array_slice(explode('.', $name), 1);
            if (array_intersect($parts, self::BLOCKED_EXTENSIONS) !== []
                || in_array(strtolower((string) $file->guessExtension()), self::BLOCKED_EXTENSIONS, true)
                || in_array($mime, ['application/x-dosexec', 'application/x-msdownload', 'application/x-executable', 'text/x-php', 'application/x-php', 'application/x-httpd-php'], true)) {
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
        }];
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
        if (! $this->canActOnTask($user, $task)) {
            abort(403, 'Anda tetap bisa berdiskusi lewat chat, namun perubahan status dan keputusan hanya untuk Owner, pembuat, atau penerima NOT.');
        }
    }

    private function sanitizeSourcePath(?string $path): ?string
    {
        $clean = trim((string) $path);
        if ($clean === '' || ! str_starts_with($clean, '/') || str_starts_with($clean, '//')) {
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
