<?php

namespace App\Services\Push;

use App\Enums\UserRole;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\DailyTaskRead;
use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Notifikasi HP aplikasi NOT Junso untuk NOT baru dan pesan chat baru.
 *
 * Penerima mengikuti aturan angka "belum dibaca" di halaman NOT website:
 * - Chat Semua Orang: semua Owner dan Karyawan.
 * - NOT pribadi, chat personal, dan grup: pembuat dan penerimanya.
 * - NOT tim tanpa penerima khusus: semua Owner dan Karyawan.
 * - NOT tim untuk satu orang: Owner, pembuat, penerima, dan siapa pun yang pernah ikut membalas.
 * Pengirim tidak pernah menerima notifikasinya sendiri.
 *
 * Dikirim setelah halaman selesai merespons agar kirim chat tetap cepat,
 * dan digabung per ruang agar banyak lampiran sekaligus tidak memicu banyak notifikasi.
 */
class NotPushNotifier
{
    /** @var array<int, int> id NOT baru => id */
    private array $tasks = [];

    /** @var array<int, list<int>> id ruang => id pesan baru */
    private array $messages = [];

    private bool $scheduled = false;

    public function __construct(private readonly WebPushService $push) {}

    public function taskCreated(DailyTask $task): void
    {
        if ($task->is_system_room || $task->room_kind === DailyTask::KIND_DIRECT) {
            return;
        }
        $this->tasks[$task->id] = $task->id;
        $this->schedule();
    }

    public function messageCreated(DailyTaskMessage $message): void
    {
        $this->messages[(int) $message->daily_task_id][] = $message->id;
        $this->schedule();
    }

    private function schedule(): void
    {
        if ($this->scheduled) {
            return;
        }
        $this->scheduled = true;
        defer(fn () => $this->flush());
    }

    /** Kirim semua notifikasi yang terkumpul. Penerima dihitung di sini agar penerima NOT sudah tersimpan. */
    public function flush(): int
    {
        $tasks = $this->tasks;
        $messages = $this->messages;
        $this->tasks = [];
        $this->messages = [];
        $this->scheduled = false;

        if ($tasks === [] && $messages === []) {
            return 0;
        }

        $sent = 0;
        // Notifikasi tidak boleh pernah mengganggu kirim chat, termasuk saat tabel atau koneksi bermasalah.
        try {
            if (! Schema::hasTable('push_subscriptions') || ! PushSubscription::query()->exists()) {
                return 0;
            }
            foreach (DailyTask::query()->whereKey(array_values($tasks))->get() as $task) {
                $sent += $this->notifyTask($task);
            }
            foreach ($messages as $taskId => $ids) {
                $sent += $this->notifyMessages((int) $taskId, $ids);
            }
        } catch (Throwable $e) {
            report($e);
        }

        return $sent;
    }

    private function notifyTask(DailyTask $task): int
    {
        $creatorId = (int) $task->created_by;
        $isGroup = $task->room_kind === DailyTask::KIND_GROUP;

        if ($task->is_private) {
            $ids = $task->recipients()->pluck('users.id')->map(fn ($id): int => (int) $id)->all();
        } elseif ($task->assigned_to !== null) {
            $ids = [(int) $task->assigned_to];
        } else {
            $ids = $this->operationalUserIds();
        }

        $ids = $this->onlySubscribedActive(array_diff($ids, [$creatorId]));
        if ($ids === []) {
            return 0;
        }

        $creator = $task->creator?->name ?? 'Owner';

        return $this->push->sendToUsers($ids, [
            'title' => $isGroup ? 'Grup baru di NOT' : 'NOT baru dari '.$creator,
            'body' => $isGroup
                ? "{$creator} menambahkan Anda ke grup \"{$task->title}\"."
                : Str::limit((string) $task->title, 140),
            'url' => '/tasks?app=not&task='.$task->id,
            'tag' => 'not-'.$task->id,
            'room_id' => $task->id,
        ]);
    }

    /** @param  list<int>  $messageIds */
    private function notifyMessages(int $taskId, array $messageIds): int
    {
        $task = DailyTask::query()->find($taskId);
        $messages = DailyTaskMessage::query()->with('sender:id,name')->whereKey($messageIds)->orderBy('id')->get();
        if ($task === null || $messages->isEmpty()) {
            return 0;
        }

        $sent = 0;
        foreach ($messages->groupBy('user_id') as $senderId => $group) {
            $ids = $this->onlySubscribedActive(array_diff($this->messageAudience($task), [(int) $senderId]));
            if ($ids === []) {
                continue;
            }

            /** @var DailyTaskMessage $first */
            $first = $group->first();
            $sender = $first->sender?->name ?? 'Pengguna';
            $text = trim((string) $first->message);
            if ($first->attachment_path !== null && ($text === '' || str_starts_with($text, 'Lampiran: '))) {
                $text = 'Mengirim lampiran '.($first->attachment_name ?? '');
            }
            if ($group->count() > 1) {
                $text .= ' (+'.($group->count() - 1).' lampiran)';
            }

            $title = match (true) {
                (bool) $task->is_system_room => 'Chat Semua Orang',
                $task->room_kind === DailyTask::KIND_DIRECT => $sender,
                default => Str::limit((string) $task->title, 60),
            };

            $sent += $this->push->sendToUsers($ids, [
                'title' => $title,
                'body' => Str::limit(($task->room_kind === DailyTask::KIND_DIRECT ? '' : $sender.': ').$text, 160),
                'url' => '/tasks?app=not&task='.$task->id,
                'tag' => 'not-'.$task->id,
                'room_id' => $task->id,
            ]);
        }

        return $sent;
    }

    /** @return list<int> */
    private function messageAudience(DailyTask $task): array
    {
        if ($task->is_system_room) {
            return $this->operationalUserIds();
        }

        if ($task->is_private) {
            $ids = $task->recipients()->pluck('users.id')->map(fn ($id): int => (int) $id)->all();
            $ids[] = (int) $task->created_by;
        } elseif ($task->assigned_to === null) {
            $ids = $this->operationalUserIds();
        } else {
            $ids = array_merge(
                [(int) $task->created_by, (int) $task->assigned_to],
                User::query()->where('role', UserRole::Owner->value)->pluck('id')->map(fn ($id): int => (int) $id)->all(),
                DailyTaskMessage::query()->where('daily_task_id', $task->id)->distinct()->pluck('user_id')->map(fn ($id): int => (int) $id)->all(),
            );
        }

        // NOT yang disembunyikan seseorang dari daftarnya tidak lagi mengirim notifikasi kepadanya.
        // Chat personal dan grup tetap, karena di website ruang itu muncul lagi saat ada pesan baru.
        if (! in_array($task->room_kind, [DailyTask::KIND_DIRECT, DailyTask::KIND_GROUP], true)) {
            $hidden = DailyTaskRead::query()->where('daily_task_id', $task->id)->whereNotNull('hidden_at')
                ->pluck('user_id')->map(fn ($id): int => (int) $id)->all();
            $ids = array_diff($ids, $hidden);
        }

        return array_values(array_unique($ids));
    }

    /** @return list<int> */
    private function operationalUserIds(): array
    {
        return User::query()
            ->whereIn('role', [UserRole::Owner->value, UserRole::Karyawan->value])
            ->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * Hanya Owner dan Karyawan aktif yang punya perangkat terdaftar.
     *
     * @param  array<int, int>  $ids
     * @return list<int>
     */
    private function onlySubscribedActive(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            return [];
        }

        return User::query()
            ->whereKey($ids)
            ->where('is_active', true)
            ->whereIn('role', [UserRole::Owner->value, UserRole::Karyawan->value])
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('push_subscriptions')->whereColumn('push_subscriptions.user_id', 'users.id'))
            ->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }
}
