<?php

namespace App\Services\Assistant;

use App\Enums\Permission;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\AssistantAction;
use App\Models\AssistantReport;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\DailyTaskRead;
use App\Models\User;
use App\Services\AccessRequestService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Aksi yang boleh diusulkan asisten.
 *
 * Asisten (aturan maupun AI) TIDAK PERNAH mengubah data secara langsung.
 * Ia hanya membuat usulan berstatus 'pending'. Usulan baru dijalankan saat
 * pengguna yang sama menekan ACC, dan izin perannya diperiksa ulang saat itu.
 *
 * Aksi yang ada (daftar tertutup):
 *  - send_note    : Owner mengirim NOT/tugas ke karyawan (boleh dengan lampiran).
 *  - review_task  : Owner meng-ACC (selesai) atau meminta revisi tugas karyawan.
 *  - report_admin : semua peran melaporkan masalah asisten ke Administrator.
 *  - request_access : semua peran meminta izin ubah data ke Administrator.
 *  - web_accept_payment, wa_group_reply, wa_group_announcement : Owner dan
 *    Administrator, dijalankan oleh AssistantStoreToolkit.
 */
class ActionService
{
    private const EXPIRES_HOURS = 24;

    public function __construct(
        private readonly FileService $files,
        private readonly AccessRequestService $access,
    ) {}

    // ---------------------------------------------------------------------
    // Pencarian karyawan berdasarkan nama
    // ---------------------------------------------------------------------

    /**
     * Karyawan aktif yang namanya paling cocok dengan teks.
     *
     * @return Collection<int, User>
     */
    public function findEmployees(string $text): Collection
    {
        $tokens = $this->tokens($text);
        $plain = ' '.implode(' ', $tokens).' ';
        if ($tokens === []) {
            return collect();
        }

        $scored = User::query()
            ->where('role', UserRole::Karyawan->value)
            ->where('is_active', true)
            ->get(['id', 'name', 'email'])
            ->map(function (User $u) use ($tokens, $plain): array {
                $nameTokens = $this->tokens((string) $u->name);
                $full = implode(' ', $nameTokens);
                $score = 0;

                if ($full !== '' && str_contains($plain, " {$full} ")) {
                    $score = 10;
                } else {
                    foreach ($nameTokens as $i => $nt) {
                        if (mb_strlen($nt) < 3) {
                            continue;
                        }
                        foreach ($tokens as $t) {
                            if ($t === $nt) {
                                $score += $i === 0 ? 4 : 3;
                            } elseif (mb_strlen($t) >= 4 && mb_strlen($nt) >= 4 && levenshtein($t, $nt) === 1) {
                                $score += 1; // salah ketik satu huruf
                            }
                        }
                    }
                }

                return ['user' => $u, 'score' => $score];
            })
            ->filter(fn (array $r): bool => $r['score'] > 0);

        $best = $scored->max('score');

        return $scored->where('score', $best)->pluck('user')->values();
    }

    /**
     * @return list<string>
     */
    private function tokens(string $s): array
    {
        $s = Str::lower(Str::ascii($s));
        $s = (string) preg_replace('/[^a-z0-9\s]/', ' ', $s);

        return array_values(array_filter(explode(' ', $s), fn ($t) => $t !== ''));
    }

    // ---------------------------------------------------------------------
    // Membuat usulan
    // ---------------------------------------------------------------------

    /**
     * @param  list<int>  $recipientIds
     * @param  list<string>  $fileIds
     */
    public function proposeNote(User $owner, array $recipientIds, string $title, string $description = '', string $priority = 'normal', ?string $date = null, ?string $dueTime = null, array $fileIds = []): AssistantAction
    {
        $this->requireOwner($owner, 'Hanya Owner yang bisa mengirim NOT ke karyawan.');

        $recipients = User::query()
            ->whereIn('id', $recipientIds)
            ->where('role', UserRole::Karyawan->value)
            ->where('is_active', true)
            ->get(['id', 'name']);
        if ($recipients->isEmpty()) {
            throw new InvalidArgumentException('Karyawan penerima tidak ditemukan atau tidak aktif. Gunakan cari_karyawan terlebih dahulu.');
        }

        $title = trim($title);
        $description = trim($description);
        if ($title === '' && $description === '' && $fileIds === []) {
            throw new InvalidArgumentException('Isi NOT masih kosong.');
        }
        if ($title === '') {
            $title = Str::limit(trim((string) preg_split('/\r?\n/', $description)[0]) ?: 'Tugas dengan lampiran', 75, '...');
        }

        $priority = in_array($priority, array_column(TaskPriority::cases(), 'value'), true) ? $priority : TaskPriority::Normal->value;
        $date = $this->validDate($date) ?? now('Asia/Jakarta')->toDateString();
        $dueTime = $dueTime !== null && preg_match('/^([01]?\d|2[0-3])[:.][0-5]\d$/', trim($dueTime)) ? str_replace('.', ':', trim($dueTime)) : null;
        $files = $this->files->owned($owner, $fileIds);

        return AssistantAction::query()->create([
            'user_id' => $owner->id,
            'type' => 'send_note',
            'payload' => [
                'recipients' => $recipients->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values()->all(),
                'title' => Str::limit($title, 180, ''),
                'description' => Str::limit($description, 3000, ''),
                'priority' => $priority,
                'task_date' => $date,
                'due_time' => $dueTime,
                'files' => $files->map(fn ($f) => ['id' => $f->id, 'name' => $f->name])->values()->all(),
            ],
        ]);
    }

    public function proposeReview(User $owner, int $taskId, string $decision, string $note = ''): AssistantAction
    {
        $this->requireOwner($owner, 'Hanya Owner yang bisa meng-ACC tugas.');

        $task = DailyTask::query()->visibleTo($owner)->with('assignee:id,name')->find($taskId);
        if ($task === null) {
            throw new InvalidArgumentException("Tugas #{$taskId} tidak ditemukan.");
        }
        $decision = $decision === 'revision' ? 'revision' : 'completed';

        return AssistantAction::query()->create([
            'user_id' => $owner->id,
            'type' => 'review_task',
            'payload' => [
                'task_id' => $task->id,
                'task_title' => $task->title,
                'assignee' => $task->assignee?->name,
                'current_status' => $task->status instanceof TaskStatus ? $task->status->value : (string) $task->status,
                'decision' => $decision,
                'note' => Str::limit(trim($note), 1500, ''),
            ],
        ]);
    }

    /**
     * @param  list<array{role: string, text: string}>  $transcript
     */
    public function proposeReport(User $user, string $message, ?string $page = null, array $transcript = []): AssistantAction
    {
        return AssistantAction::query()->create([
            'user_id' => $user->id,
            'type' => 'report_admin',
            'payload' => [
                'message' => Str::limit(trim($message) ?: 'Asisten tidak menjawab dengan benar.', 2000, ''),
                'page' => $page,
                'transcript' => array_slice($transcript, -12),
            ],
        ]);
    }

    /** Usulan minta izin ubah data ke Administrator (semua peran). */
    public function proposeAccess(User $user, Permission $permission, string $reason = ''): AssistantAction
    {
        if (! $permission->eligibleFor($user->userRole())) {
            throw new InvalidArgumentException("Izin \"{$permission->label()}\" tidak tersedia untuk peran {$user->userRole()->label()}.");
        }
        if ($user->hasPermission($permission)) {
            throw new InvalidArgumentException("Anda sudah punya izin \"{$permission->label()}\", tidak perlu minta akses lagi.");
        }

        return AssistantAction::query()->create([
            'user_id' => $user->id,
            'type' => 'request_access',
            'payload' => [
                'permission' => $permission->value,
                'permission_label' => $permission->label(),
                'reason' => Str::limit(trim($reason), 500, ''),
            ],
        ]);
    }

    // ---------------------------------------------------------------------
    // Tampilan usulan di chat
    // ---------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    public function present(AssistantAction $a): array
    {
        $p = $a->payload;
        $status = $this->effectiveStatus($a);

        [$title, $fields, $approveLabel] = match ($a->type) {
            'send_note' => [
                'Kirim NOT ke '.collect($p['recipients'])->pluck('name')->implode(', '),
                array_values(array_filter([
                    ['label' => 'Judul', 'value' => $p['title']],
                    $p['description'] !== '' ? ['label' => 'Isi', 'value' => $p['description']] : null,
                    ['label' => 'Tanggal', 'value' => Carbon::parse($p['task_date'])->locale('id')->translatedFormat('j M Y').($p['due_time'] ? ', jam '.$p['due_time'] : '')],
                    ['label' => 'Prioritas', 'value' => TaskPriority::from($p['priority'])->label()],
                ])),
                'ACC dan kirim',
            ],
            'review_task' => [
                ($p['decision'] === 'completed' ? 'ACC tugas selesai: ' : 'Minta revisi: ').$p['task_title'],
                array_values(array_filter([
                    ['label' => 'Karyawan', 'value' => $p['assignee'] ?? 'Semua karyawan'],
                    ['label' => 'Status sekarang', 'value' => TaskStatus::tryFrom($p['current_status'])?->label() ?? $p['current_status']],
                    ['label' => 'Diubah menjadi', 'value' => $p['decision'] === 'completed' ? TaskStatus::Completed->label() : TaskStatus::Revision->label()],
                    $p['note'] !== '' ? ['label' => 'Catatan', 'value' => $p['note']] : null,
                ])),
                $p['decision'] === 'completed' ? 'ACC selesai' : 'ACC revisi',
            ],
            'request_access' => [
                'Minta akses ke Administrator',
                array_values(array_filter([
                    ['label' => 'Izin', 'value' => $p['permission_label']],
                    $p['reason'] !== '' ? ['label' => 'Alasan', 'value' => $p['reason']] : null,
                ])),
                'ACC dan kirim permintaan',
            ],
            'report_admin' => [
                'Laporkan masalah ke Administrator',
                [['label' => 'Pesan', 'value' => $p['message']]],
                'ACC dan kirim ke Admin',
            ],
            default => in_array($a->type, AssistantStoreToolkit::ACTION_TYPES, true)
                ? app(AssistantStoreToolkit::class)->present($a->type, $p)
                : ['Aksi', [], 'ACC'],
        };

        return [
            'type' => 'action',
            'id' => $a->id,
            'kind' => $a->type,
            'title' => $title,
            'fields' => $fields,
            'files' => $p['files'] ?? [],
            'approve_label' => $approveLabel,
            'status' => $status,
            'result' => $a->result,
        ];
    }

    private function effectiveStatus(AssistantAction $a): string
    {
        if ($a->status === 'pending' && $a->created_at?->lt(now()->subHours(self::EXPIRES_HOURS))) {
            return 'expired';
        }

        return $a->status;
    }

    // ---------------------------------------------------------------------
    // ACC / batal
    // ---------------------------------------------------------------------

    /**
     * @return array<string, mixed> blok aksi terbaru
     */
    public function approve(User $user, AssistantAction $a): array
    {
        $this->assertOwnPending($user, $a);

        try {
            $result = DB::transaction(fn (): array => match ($a->type) {
                'send_note' => $this->runSendNote($user, $a->payload),
                'review_task' => $this->runReview($user, $a->payload),
                'report_admin' => $this->runReport($user, $a->payload),
                'request_access' => $this->runAccess($user, $a->payload),
                'web_accept_payment', 'wa_group_reply', 'wa_group_announcement' => app(AssistantStoreToolkit::class)->run($user, $a->type, $a->payload),
                default => throw new RuntimeException('Jenis aksi tidak dikenal.'),
            });
            $a->update(['status' => 'approved', 'result' => $result, 'executed_at' => now()]);
        } catch (InvalidArgumentException $e) {
            $a->update(['status' => 'failed', 'result' => ['message' => $e->getMessage()]]);
        }

        return $this->present($a->refresh());
    }

    /**
     * @return array<string, mixed>
     */
    public function cancel(User $user, AssistantAction $a): array
    {
        $this->assertOwnPending($user, $a);
        $a->update(['status' => 'cancelled', 'result' => ['message' => 'Dibatalkan.']]);

        return $this->present($a->refresh());
    }

    private function assertOwnPending(User $user, AssistantAction $a): void
    {
        abort_if($a->user_id !== $user->id, 403, 'Usulan ini bukan milik Anda.');
        abort_if($this->effectiveStatus($a) !== 'pending', 409, 'Usulan ini sudah diproses atau kedaluwarsa.');
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array{message: string, link: string}
     */
    private function runSendNote(User $owner, array $p): array
    {
        $this->requireOwner($owner, 'Hanya Owner yang bisa mengirim NOT.');

        $recipients = User::query()
            ->whereIn('id', collect($p['recipients'])->pluck('id'))
            ->where('role', UserRole::Karyawan->value)
            ->where('is_active', true)
            ->get();
        if ($recipients->isEmpty()) {
            throw new InvalidArgumentException('Karyawan penerima sudah tidak aktif.');
        }

        $files = $this->files->owned($owner, collect($p['files'] ?? [])->pluck('id')->all());

        foreach ($recipients as $r) {
            $task = DailyTask::query()->create([
                'created_by' => $owner->id,
                'assigned_to' => $r->id,
                'title' => $p['title'],
                'description' => $p['description'] !== '' ? $p['description'] : null,
                'category' => 'operasional',
                'priority' => $p['priority'],
                'status' => TaskStatus::Pending,
                'task_date' => $p['task_date'],
                'due_time' => $p['due_time'],
                'is_pinned_note' => false,
                'source_label' => 'Dari Asisten',
            ]);

            $lastId = null;
            foreach ($files as $f) {
                $lastId = DailyTaskMessage::query()->create([
                    'daily_task_id' => $task->id,
                    'user_id' => $owner->id,
                    'message' => "Lampiran: {$f->name}",
                    'message_type' => 'reply',
                    ...$this->files->copyToTask($f, $task->id),
                ])->id;
            }
            if ($lastId !== null) {
                DailyTaskRead::query()->updateOrCreate(
                    ['daily_task_id' => $task->id, 'user_id' => $owner->id],
                    ['last_read_message_id' => $lastId],
                );
            }
        }

        return [
            'message' => 'NOT terkirim ke '.$recipients->pluck('name')->implode(', ').'.',
            'link' => '/tasks',
        ];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array{message: string, link: string}
     */
    private function runReview(User $owner, array $p): array
    {
        $this->requireOwner($owner, 'Hanya Owner yang bisa meng-ACC tugas.');

        $task = DailyTask::query()->visibleTo($owner)->find($p['task_id']);
        if ($task === null) {
            throw new InvalidArgumentException('Tugas sudah dihapus.');
        }

        $next = $p['decision'] === 'completed' ? TaskStatus::Completed : TaskStatus::Revision;
        $task->update(['status' => $next, ...($next === TaskStatus::Completed ? ['completed_at' => now()] : [])]);

        if (($p['note'] ?? '') !== '') {
            DailyTaskMessage::query()->create([
                'daily_task_id' => $task->id,
                'user_id' => $owner->id,
                'message' => $p['note'],
                'message_type' => 'status_update',
            ]);
        }

        return [
            'message' => "Tugas \"{$task->title}\" diubah menjadi {$next->label()}.",
            'link' => '/tasks',
        ];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array{message: string, link: null}
     */
    private function runReport(User $user, array $p): array
    {
        AssistantReport::query()->create([
            'user_id' => $user->id,
            'message' => $p['message'],
            'transcript' => $p['transcript'] ?? [],
            'page' => $p['page'] ?? null,
        ]);

        return ['message' => 'Laporan terkirim ke Administrator. Balasannya akan muncul di chat ini.', 'link' => null];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array{message: string, link: null}
     */
    private function runAccess(User $user, array $p): array
    {
        $this->access->submit($user, Permission::from($p['permission']), $p['reason'] ?? null);

        return ['message' => 'Permintaan akses terkirim ke Administrator. Anda akan mendapat notifikasi saat diputuskan.', 'link' => null];
    }

    private function requireOwner(User $user, string $message): void
    {
        if ($user->userRole() !== UserRole::Owner) {
            throw new InvalidArgumentException($message);
        }
    }

    private function validDate(?string $date): ?string
    {
        if ($date === null || trim($date) === '') {
            return null;
        }
        try {
            return Carbon::parse($date, 'Asia/Jakarta')->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
