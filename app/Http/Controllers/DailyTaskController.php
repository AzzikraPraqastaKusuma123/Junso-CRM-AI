<?php

namespace App\Http\Controllers;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\DailyTaskRead;
use App\Models\User;
use App\Models\WeeklyRecap;
use App\Services\ActivityService;
use App\Services\WeeklyRecapService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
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

    private const CATEGORIES = [
        ['value' => 'operasional', 'label' => 'Operasional Harian'],
        ['value' => 'packing_order', 'label' => 'Packing dan Kirim Order'],
        ['value' => 'cek_stok', 'label' => 'Cek Stok Gudang'],
        ['value' => 'crm_followup', 'label' => 'Follow-up Pelanggan CRM'],
        ['value' => 'konten_live', 'label' => 'Konten dan Live'],
        ['value' => 'lainnya', 'label' => 'Lainnya'],
    ];

    public function index(Request $request, WeeklyRecapService $recaps): Response
    {
        /** @var User $user */
        $user = $request->user();
        $canAssign = $user->canViewFinancialReports();

        $date = (string) $request->query('date', 'all');
        $status = (string) $request->query('status', 'all');
        $assignee = (string) $request->query('assignee', 'all');
        // Arsip: NOT selesai > ARCHIVE_DAYS hari otomatis pindah dari daftar aktif (tidak dihapus).
        $view = $request->query('view') === 'archive' ? 'archive' : 'active';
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

        // Semua NOT & chat terbuka untuk Owner dan setiap Karyawan.
        // Setiap Karyawan dapat membuat NOT/chat dan membalas di thread mana pun;
        // perubahan status & tanda keputusan tetap untuk Owner, pembuat, penerima, atau NOT tim.
        $baseQuery = DailyTask::query()
            ->with([
                'creator:id,name,role,avatar_path,avatar_preset,updated_at',
                'assignee:id,name,role,avatar_path,avatar_preset,updated_at',
                'messages.sender:id,name,role,avatar_path,avatar_preset,updated_at',
                'messages.decisionMarker:id,name',
                'reads' => fn ($q) => $q->where('user_id', $user->id),
            ]);
        $mine = function ($q) use ($user): void {
            $q->where(function ($sub) use ($user): void {
                $sub->where('assigned_to', $user->id)
                    ->orWhere('created_by', $user->id)
                    ->orWhereNull('assigned_to');
            });
        };

        $selectedTaskId = $request->filled('task') ? (int) $request->query('task') : null;
        if ($selectedTaskId !== null) {
            $selectedTask = DailyTask::query()->find($selectedTaskId);
            if ($selectedTask !== null) {
                $this->markTaskReadForUser($selectedTask, $user->id);
            }
        }

        // Angka ringkasan karyawan tetap menghitung NOT miliknya sendiri.
        $statsTasks = (clone $baseQuery)->when(! $canAssign, $mine)->get(['id', 'status', 'task_date']);
        $todayStats = $statsTasks->filter(fn (DailyTask $t): bool => $t->task_date->toDateString() === $todayWib);

        $tasks = (clone $baseQuery)
            ->when($date === 'today', fn ($q) => $q->whereDate('task_date', $todayWib))
            ->when($date !== 'all' && $date !== 'today' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1, function ($q) use ($date): void {
                $q->whereDate('task_date', $date);
            })
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($view === 'archive', $archived)
            ->when($view === 'active', fn ($q) => $q->whereNot($archived))
            ->when($category !== 'all', fn ($q) => $q->where('category', $category))
            ->when($assignee === 'mine', $mine)
            ->when(! in_array($assignee, ['all', 'mine'], true), function ($q) use ($assignee): void {
                if ($assignee === 'team') {
                    $q->whereNull('assigned_to');
                } else {
                    $q->where('assigned_to', (int) $assignee);
                }
            })
            ->orderByLatestActivity()
            ->get()
            ->map(function (DailyTask $task) use ($user): array {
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
                    'due_time' => $task->due_time,
                    'is_pinned_note' => (bool) $task->is_pinned_note,
                    'source_path' => $task->source_path,
                    'source_label' => $task->source_label,
                    'creator_name' => $task->creator?->name ?? 'Owner',
                    'creator_role_label' => $task->creator?->userRole()->label() ?? 'Owner',
                    'creator_avatar_url' => $task->creator?->avatarUrl(),
                    'creator_avatar_preset' => $task->creator?->resolvedAvatarPreset() ?? 'owner_female',
                    'assigned_to' => $task->assigned_to,
                    'assignee_name' => $task->assignee?->name ?? 'Semua Karyawan',
                    'assignee_avatar_url' => $task->assignee?->avatarUrl(),
                    'assignee_avatar_preset' => $task->assignee?->resolvedAvatarPreset() ?? 'staff_casual',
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
                        'message_type' => $msg->message_type,
                        'attachment_url' => $msg->attachment_path !== null
                            ? route('tasks.attachments.show', ['dailyTask' => $task->id, 'message' => $msg->id])
                            : null,
                        'attachment_name' => $msg->attachment_name,
                        'attachment_mime' => $msg->attachment_mime,
                        'attachment_size' => $msg->attachment_size,
                        'attachment_is_image' => $msg->isImageAttachment(),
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
            'selectedTaskId' => $request->filled('task') ? (int) $request->query('task') : null,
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
            ],
            'weeklyRecaps' => WeeklyRecap::query()->orderByDesc('week_start')->limit(12)->get()
                ->map(fn (WeeklyRecap $r): array => $recaps->present($r))->all(),
            'selectedRecapId' => $request->filled('recap') ? (int) $request->query('recap') : null,
            'archiveDays' => self::ARCHIVE_DAYS,
            'archivedCount' => DailyTask::query()->where($archived)->count(),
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
            'title' => ['nullable', 'string', 'max:180', 'required_without_all:description,attachment'],
            'description' => ['nullable', 'string', 'max:3000'],
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'category' => ['nullable', Rule::in(array_column(self::CATEGORIES, 'value'))],
            'priority' => ['nullable', Rule::enum(TaskPriority::class)],
            'task_date' => ['nullable', 'date'],
            'due_time' => ['nullable', 'string', 'max:16'],
            'is_pinned_note' => ['nullable', 'boolean'],
            'source_path' => ['nullable', 'string', 'max:255'],
            'source_label' => ['nullable', 'string', 'max:120'],
            'attachment' => $this->attachmentRules(),
        ], [
            'title.required_without_all' => 'Tulis isi catatan, judul tugas, atau pilih file terlebih dahulu.',
            'attachment.mimes' => 'Format file harus JPG, PNG, WEBP, PDF, Word, Excel, CSV, atau TXT.',
            'attachment.max' => 'Ukuran file maksimal 10 MB.',
        ]);

        /** @var User $user */
        $user = $request->user();
        $isOwner = $user->canViewFinancialReports();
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

        $task = DailyTask::query()->create([
            'created_by' => $user->id,
            'assigned_to' => $validated['assigned_to'] ?? null,
            'title' => $rawTitle,
            'description' => $rawDesc !== '' ? $rawDesc : null,
            'category' => $validated['category'] ?? 'operasional',
            'priority' => $validated['priority'] ?? ($isPinned ? TaskPriority::High->value : TaskPriority::Normal->value),
            'status' => TaskStatus::Pending,
            'task_date' => $validated['task_date'] ?? now('Asia/Jakarta')->toDateString(),
            'due_time' => isset($validated['due_time']) && trim($validated['due_time']) !== '' ? trim($validated['due_time']) : null,
            'is_pinned_note' => $isPinned,
            'source_path' => $sourcePath,
            'source_label' => $sourceLabel,
        ]);

        $attachment = $this->storeAttachment($request->file('attachment'), $task->id);
        if ($attachment['attachment_path'] !== null) {
            $openingMsg = DailyTaskMessage::query()->create([
                'daily_task_id' => $task->id,
                'user_id' => $user->id,
                'message' => $rawDesc !== '' ? $rawDesc : $rawTitle,
                'message_type' => 'reply',
                'is_daily_note' => $isPinned,
                ...$attachment,
            ]);
            $this->markTaskReadForUser($task, $user->id, $openingMsg->id);
        }

        $title = $rawTitle;

        return back()->with(
            'success',
            $isPinned
                ? "Note \"{$title}\" berhasil dikirim ke Karyawan."
                : ($isOwner
                    ? "Tugas \"{$title}\" berhasil dibuat."
                    : "Note / chat \"{$title}\" berhasil dikirim.")
        );
    }

    /** Owner membuat ulang ringkasan minggu lalu (mis. setelah ada NOT yang telat ditutup). */
    public function regenerateRecap(Request $request, WeeklyRecapService $recaps): RedirectResponse
    {
        $request->attributes->set('activity_skip', true);
        $recap = $recaps->generate(null, true);

        return redirect("/tasks?recap={$recap->id}")->with('success', "Ringkasan mingguan {$recap->label()} sudah diperbarui.");
    }

    public function togglePin(DailyTask $dailyTask): RedirectResponse
    {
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

        $copy = DailyTask::query()->create([
            'created_by' => $user->id,
            'assigned_to' => $dailyTask->assigned_to,
            'title' => $dailyTask->title,
            'description' => $dailyTask->description,
            'category' => $dailyTask->category,
            'priority' => $dailyTask->priority,
            'status' => TaskStatus::Pending,
            'task_date' => now('Asia/Jakarta')->toDateString(),
            'due_time' => $dailyTask->due_time,
            'is_pinned_note' => $dailyTask->is_pinned_note,
            'source_path' => $dailyTask->source_path,
            'source_label' => $dailyTask->source_label,
        ]);

        return redirect("/tasks?task={$copy->id}")
            ->with('success', "Tugas \"{$copy->title}\" diulang untuk hari ini.");
    }

    public function updateStatus(Request $request, DailyTask $dailyTask): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeTaskAccess($user, $dailyTask);

        $validated = $request->validate([
            'status' => ['required', Rule::enum(TaskStatus::class)],
            'note' => ['nullable', 'string', 'max:1500'],
            'attachment' => $this->attachmentRules(),
        ], [
            'attachment.mimes' => 'Format file harus JPG, PNG, WEBP, PDF, Word, Excel, CSV, atau TXT.',
            'attachment.max' => 'Ukuran file maksimal 10 MB.',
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

        return back()->with('success', "Status tugas diubah menjadi \"{$nextStatus->label()}\".");
    }

    public function storeMessage(Request $request, DailyTask $dailyTask): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->hasAnyRole(UserRole::Owner, UserRole::Karyawan), 403, 'Hanya Owner dan Karyawan yang dapat mengirim chat di NOT.');

        $validated = $request->validate([
            'message' => ['nullable', 'string', 'required_without:attachment', 'max:2000'],
            'attachment' => $this->attachmentRules(),
            'is_proof' => ['nullable', 'boolean'],
            'is_daily_note' => ['nullable', 'boolean'],
        ], [
            'message.required_without' => 'Tulis pesan atau pilih file lampiran terlebih dahulu.',
            'attachment.mimes' => 'Format file harus JPG, PNG, WEBP, PDF, Word, Excel, CSV, atau TXT.',
            'attachment.max' => 'Ukuran file maksimal 10 MB.',
        ]);

        $attachment = $this->storeAttachment($request->file('attachment'), $dailyTask->id);
        $rawText = trim((string) ($validated['message'] ?? ''));
        $isProof = (bool) ($validated['is_proof'] ?? false) && $attachment['attachment_path'] !== null;
        $isDailyNote = $user->canViewFinancialReports() && (bool) ($validated['is_daily_note'] ?? false);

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

        return back()->with('success', $isProof ? 'Bukti kerja berhasil dikirim.' : 'Pesan berhasil dikirim.');
    }

    /**
     * Tandai / batalkan pesan sebagai "Keputusan penting". Boleh oleh Owner
     * dan orang yang terlibat di NOT ini (bukan yang hanya melihat).
     */
    public function toggleDecision(Request $request, DailyTask $dailyTask, DailyTaskMessage $message, ActivityService $activity): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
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
        if ($on) {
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
        // Semua Owner & karyawan boleh membuka (melihat) NOT mana pun.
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
        // Lampiran NOT bisa dilihat semua Owner & karyawan (rute sudah dibatasi peran).

        if ($message->daily_task_id !== $dailyTask->id || $message->attachment_path === null) {
            abort(404);
        }

        if (! Storage::disk('local')->exists($message->attachment_path)) {
            abort(404);
        }

        $fullPath = Storage::disk('local')->path($message->attachment_path);
        $safeName = $message->attachment_name ?: basename($fullPath);
        $headers = ['X-Content-Type-Options' => 'nosniff'];

        $canInline = $message->isImageAttachment() || $message->attachment_mime === 'application/pdf';
        if ($request->boolean('download') || ! $canInline) {
            return response()->download($fullPath, $safeName, $headers);
        }

        return response()->file($fullPath, [
            ...$headers,
            'Content-Type' => $message->attachment_mime ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="'.addslashes($safeName).'"',
        ]);
    }

    public function destroy(DailyTask $dailyTask): RedirectResponse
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

        $dailyTask->delete();

        return back()->with('success', "Tugas \"{$title}\" telah dihapus.");
    }

    /**
     * @return list<string>
     */
    private function attachmentRules(): array
    {
        return ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf,doc,docx,xls,xlsx,csv,txt', 'max:10240'];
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
