<?php

namespace App\Http\Controllers;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class DailyTaskController extends Controller
{
    private const CATEGORIES = [
        ['value' => 'operasional', 'label' => 'Operasional Harian'],
        ['value' => 'packing_order', 'label' => 'Packing & Kirim Order'],
        ['value' => 'cek_stok', 'label' => 'Cek Stok Gudang'],
        ['value' => 'crm_followup', 'label' => 'Follow-up Pelanggan CRM'],
        ['value' => 'lainnya', 'label' => 'Lainnya'],
    ];

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $canAssign = $user->canViewFinancialReports();

        $date = (string) $request->query('date', 'all');
        $status = (string) $request->query('status', 'all');
        $assignee = (string) $request->query('assignee', 'all');

        $todayWib = now('Asia/Jakarta')->toDateString();

        $baseQuery = DailyTask::query()
            ->with([
                'creator:id,name,role',
                'assignee:id,name,role',
                'messages.sender:id,name,role',
            ])
            ->when(! $canAssign, function ($q) use ($user): void {
                $q->where(function ($sub) use ($user): void {
                    $sub->where('assigned_to', $user->id)
                        ->orWhereNull('assigned_to');
                });
            });

        $statsTasks = (clone $baseQuery)->get(['id', 'status', 'task_date']);
        $todayStats = $statsTasks->filter(fn (DailyTask $t): bool => $t->task_date->toDateString() === $todayWib);

        $tasks = (clone $baseQuery)
            ->when($date === 'today', fn ($q) => $q->whereDate('task_date', $todayWib))
            ->when($date !== 'all' && $date !== 'today' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1, function ($q) use ($date): void {
                $q->whereDate('task_date', $date);
            })
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($canAssign && $assignee !== 'all', function ($q) use ($assignee): void {
                if ($assignee === 'team') {
                    $q->whereNull('assigned_to');
                } else {
                    $q->where('assigned_to', (int) $assignee);
                }
            })
            ->orderByDesc('is_pinned_note')
            ->orderByDesc('task_date')
            ->orderByRaw("CASE priority WHEN 'urgent' THEN 1 WHEN 'high' THEN 2 ELSE 3 END")
            ->latest('id')
            ->get()
            ->map(fn (DailyTask $task): array => [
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
                'assigned_to' => $task->assigned_to,
                'assignee_name' => $task->assignee?->name ?? 'Semua Karyawan',
                'submitted_at' => $task->submitted_at?->toIso8601String(),
                'completed_at' => $task->completed_at?->toIso8601String(),
                'created_at' => $task->created_at?->toIso8601String(),
                'messages' => $task->messages->map(fn (DailyTaskMessage $msg): array => [
                    'id' => $msg->id,
                    'user_id' => $msg->user_id,
                    'sender_name' => $msg->sender?->name ?? 'Pengguna',
                    'sender_role' => $msg->sender?->userRole()->value ?? 'karyawan',
                    'sender_role_label' => $msg->sender?->userRole()->label() ?? 'Karyawan',
                    'is_mine' => $msg->user_id === $user->id,
                    'message' => $msg->message,
                    'message_type' => $msg->message_type,
                    'created_at' => $msg->created_at?->toIso8601String(),
                ])->values()->all(),
            ])
            ->values()
            ->all();

        $employees = $canAssign
            ? User::query()
                ->where('is_active', true)
                ->orderByRaw("CASE role WHEN 'karyawan' THEN 1 WHEN 'owner' THEN 2 ELSE 3 END")
                ->orderBy('name')
                ->get(['id', 'name', 'role'])
                ->map(fn (User $u): array => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'role_label' => $u->userRole()->label(),
                ])
                ->all()
            : [];

        return Inertia::render('tasks/index', [
            'tasks' => $tasks,
            'selectedTaskId' => $request->filled('task') ? (int) $request->query('task') : null,
            'canAssign' => $canAssign,
            'employees' => $employees,
            'todayDate' => $todayWib,
            'filters' => [
                'date' => $date,
                'status' => $status,
                'assignee' => $assignee,
            ],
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
            'title' => ['required', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:3000'],
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'category' => ['required', Rule::in(array_column(self::CATEGORIES, 'value'))],
            'priority' => ['required', Rule::enum(TaskPriority::class)],
            'task_date' => ['required', 'date'],
            'due_time' => ['nullable', 'string', 'max:16'],
            'is_pinned_note' => ['nullable', 'boolean'],
            'source_path' => ['nullable', 'string', 'max:255'],
            'source_label' => ['nullable', 'string', 'max:120'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $isPinned = (bool) ($validated['is_pinned_note'] ?? false);
        $sourcePath = $this->sanitizeSourcePath($validated['source_path'] ?? null);
        $sourceLabel = isset($validated['source_label']) && trim($validated['source_label']) !== ''
            ? mb_substr(trim($validated['source_label']), 0, 120)
            : null;

        DailyTask::query()->create([
            'created_by' => $user->id,
            'assigned_to' => $validated['assigned_to'] ?? null,
            'title' => trim($validated['title']),
            'description' => isset($validated['description']) ? trim($validated['description']) : null,
            'category' => $validated['category'],
            'priority' => $validated['priority'],
            'status' => TaskStatus::Pending,
            'task_date' => $validated['task_date'],
            'due_time' => isset($validated['due_time']) ? trim($validated['due_time']) : null,
            'is_pinned_note' => $isPinned,
            'source_path' => $sourcePath,
            'source_label' => $sourceLabel,
        ]);

        $title = trim($validated['title']);

        return back()->with(
            'success',
            $isPinned
                ? "Note & tugas \"{$title}\" berhasil ditempel ke halaman Karyawan."
                : "Tugas harian \"{$title}\" berhasil dibuat."
        );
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

    public function updateStatus(Request $request, DailyTask $dailyTask): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeTaskAccess($user, $dailyTask);

        $validated = $request->validate([
            'status' => ['required', Rule::enum(TaskStatus::class)],
            'note' => ['nullable', 'string', 'max:1500'],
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
        if ($note !== '') {
            DailyTaskMessage::query()->create([
                'daily_task_id' => $dailyTask->id,
                'user_id' => $user->id,
                'message' => $note,
                'message_type' => 'status_update',
            ]);
        }

        return back()->with('success', "Status tugas diubah menjadi \"{$nextStatus->label()}\".");
    }

    public function storeMessage(Request $request, DailyTask $dailyTask): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeTaskAccess($user, $dailyTask);

        $validated = $request->validate([
            'message' => ['required', 'string', 'min:1', 'max:2000'],
        ], [
            'message.required' => 'Pesan atau feedback tidak boleh kosong.',
        ]);

        DailyTaskMessage::query()->create([
            'daily_task_id' => $dailyTask->id,
            'user_id' => $user->id,
            'message' => trim($validated['message']),
            'message_type' => $user->userRole() === UserRole::Karyawan ? 'feedback' : 'reply',
        ]);

        return back()->with('success', 'Pesan / feedback berhasil dikirim.');
    }

    public function destroy(DailyTask $dailyTask): RedirectResponse
    {
        $title = $dailyTask->title;
        $dailyTask->delete();

        return back()->with('success', "Tugas \"{$title}\" telah dihapus.");
    }

    private function authorizeTaskAccess(User $user, DailyTask $task): void
    {
        if ($user->canViewFinancialReports()) {
            return;
        }

        if ($task->assigned_to !== null && $task->assigned_to !== $user->id) {
            abort(403, 'Anda tidak memiliki akses ke tugas karyawan lain.');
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
