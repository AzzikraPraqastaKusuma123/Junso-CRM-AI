<?php

namespace App\Services\Push;

use App\Enums\UserRole;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\DailyTaskRead;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Not\NotGroupService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Notifikasi HP aplikasi NOT Junso untuk NOT baru dan pesan chat baru.
 *
 * Penerima mengikuti aturan angka "belum dibaca" di halaman NOT website:
 * - Chat Semua Orang: semua Owner, Karyawan, dan Administrator.
 * - Administrator hanya menerima kabar dari Chat Semua Orang dan grup yang ia ikuti,
 *   dengan tautan ke halaman Update Tim karena halaman NOT bukan untuk Administrator.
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
        $notice = $this->taskNotice($task);

        return $this->sendPerViewer($notice['ids'], $notice['payload'], $task);
    }

    /**
     * Penerima dan isi notifikasi untuk NOT baru.
     *
     * @return array{ids: list<int>, payload: array<string, mixed>}
     */
    private function taskNotice(DailyTask $task): array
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

        $creator = $task->creator?->name ?? 'Owner';

        return [
            'ids' => array_values(array_diff($ids, [$creatorId])),
            'payload' => [
                'title' => $isGroup ? 'Grup baru di NOT' : 'NOT baru dari '.$creator,
                'body' => $isGroup
                    ? "{$creator} menambahkan Anda ke grup \"{$task->title}\"."
                    : Str::limit((string) $task->title, 140),
                'url' => '/tasks?app=not&task='.$task->id,
                'tag' => 'not-'.$task->id,
                'room_id' => $task->id,
                'section' => $isGroup ? 'NOT · Grup baru' : 'NOT baru',
                'room_path' => '/tasks/'.$task->id,
            ],
        ];
    }

    /**
     * Isi notifikasi untuk satu akun di HP. Owner dan Karyawan membuka halaman NOT.
     * Administrator hanya menerima Chat Semua Orang dan grup, dibuka di halaman Update Tim.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function forViewer(array $payload, DailyTask $task, User $user): ?array
    {
        if ($user->userRole() !== UserRole::Administrator) {
            return $payload;
        }
        $isTeamRoom = (bool) $task->is_system_room || $task->room_kind === DailyTask::KIND_GROUP;
        if (! $isTeamRoom) {
            return null;
        }

        $payload['url'] = $task->is_system_room ? '/update-tim' : '/update-tim?room='.$task->id;
        $payload['room_path'] = '/update-tim/rooms/'.$task->id;
        $payload['section'] = 'Update Tim'.substr((string) ($payload['section'] ?? ' · Grup'), strlen('NOT'));

        return $payload;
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
        foreach ($this->messageNotices($task, $messages) as $notice) {
            $sent += $this->sendPerViewer($notice['ids'], $notice['payload'], $task);
        }

        return $sent;
    }

    /**
     * Kirim Web Push dengan tautan yang tepat per peran (Administrator ke /update-tim, Owner/Karyawan ke /tasks).
     *
     * @param  array<int, int>  $ids
     * @param  array<string, mixed>  $payload
     */
    private function sendPerViewer(array $ids, array $payload, DailyTask $task): int
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            return 0;
        }

        $users = User::query()
            ->whereKey($ids)
            ->where('is_active', true)
            ->whereIn('role', [UserRole::Owner->value, UserRole::Karyawan->value, UserRole::Administrator->value])
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('push_subscriptions')->whereColumn('push_subscriptions.user_id', 'users.id'))
            ->get(['id', 'role']);

        if ($users->isEmpty()) {
            return 0;
        }

        $standardIds = [];
        $adminIds = [];
        $adminPayload = null;

        foreach ($users as $u) {
            if ($u->userRole() === UserRole::Administrator) {
                $mapped = $this->forViewer($payload, $task, $u);
                if ($mapped !== null) {
                    $adminIds[] = (int) $u->id;
                    $adminPayload = $mapped;
                }
            } else {
                $standardIds[] = (int) $u->id;
            }
        }

        $sent = 0;
        if ($standardIds !== []) {
            $sent += $this->push->sendToUsers($standardIds, $payload);
        }
        if ($adminIds !== [] && $adminPayload !== null) {
            $sent += $this->push->sendToUsers($adminIds, $adminPayload);
        }

        return $sent;
    }

    /**
     * Notifikasi yang belum diambil oleh aplikasi Android NOT Junso milik satu akun.
     * Isinya dan penerimanya sama persis dengan notifikasi web di atas, hanya diambil oleh HP,
     * karena aplikasi Android tidak bisa menerima notifikasi web.
     * Tanpa titik awal, hanya titik awal yang dikembalikan agar pesan lama tidak dikirim ulang.
     *
     * @return array{after_msg: int, after_task: int, items: list<array<string, mixed>>}
     */
    public function pendingFor(User $user, ?int $afterMessageId, ?int $afterTaskId): array
    {
        $latestMessageId = (int) DailyTaskMessage::query()->max('id');
        $latestTaskId = (int) DailyTask::query()->max('id');
        if ($afterMessageId === null || $afterTaskId === null) {
            return ['after_msg' => $latestMessageId, 'after_task' => $latestTaskId, 'items' => []];
        }

        $userId = (int) $user->id;
        $items = [];

        $tasks = DailyTask::query()->where('id', '>', $afterTaskId)->orderBy('id')->limit(50)->get();
        foreach ($tasks as $task) {
            if ($task->is_system_room || $task->room_kind === DailyTask::KIND_DIRECT) {
                continue;
            }
            $notice = $this->taskNotice($task);
            if (in_array($userId, $notice['ids'], true)) {
                $payload = $this->forViewer($notice['payload'], $task, $user);
                if ($payload !== null) {
                    $items[] = $payload + ['id' => 'task-'.$task->id];
                }
            }
        }

        $messages = DailyTaskMessage::query()->with('sender:id,name')
            ->where('id', '>', $afterMessageId)
            ->orderBy('id')
            ->limit(200)
            ->get();
        $reads = DailyTaskRead::query()->where('user_id', $userId)
            ->whereIn('daily_task_id', $messages->pluck('daily_task_id')->unique())
            ->pluck('last_read_message_id', 'daily_task_id');
        $roomTasks = DailyTask::query()->whereKey($messages->pluck('daily_task_id')->unique())->get()->keyBy('id');

        foreach ($messages->groupBy('daily_task_id') as $taskId => $roomMessages) {
            $task = $roomTasks->get((int) $taskId);
            if ($task === null) {
                continue;
            }
            // Sudah dibaca di perangkat lain: tidak perlu dikabarkan lagi di HP.
            $lastRead = (int) ($reads[(int) $taskId] ?? 0);
            $unread = $roomMessages->filter(fn (DailyTaskMessage $m): bool => (int) $m->id > $lastRead)->values();
            if ($unread->isEmpty()) {
                continue;
            }
            foreach ($this->messageNotices($task, $unread) as $notice) {
                if (in_array($userId, $notice['ids'], true)) {
                    $payload = $this->forViewer($notice['payload'], $task, $user);
                    if ($payload !== null) {
                        $items[] = $payload;
                    }
                }
            }
        }

        $active = (bool) $user->is_active
            && in_array($user->userRole(), [UserRole::Owner, UserRole::Karyawan, UserRole::Administrator], true);

        return [
            'after_msg' => max($latestMessageId, $afterMessageId),
            'after_task' => max($latestTaskId, $afterTaskId),
            'items' => $active ? array_slice($items, -12) : [],
        ];
    }

    /**
     * Penerima dan isi notifikasi untuk pesan baru di satu ruang, digabung per pengirim.
     *
     * @param  Collection<int, DailyTaskMessage>  $messages
     * @return list<array{ids: list<int>, payload: array<string, mixed>}>
     */
    private function messageNotices(DailyTask $task, $messages): array
    {
        $groups = app(NotGroupService::class);
        $isAssistantRoom = $groups->isAssistantRoom($task);
        $botLabel = $isAssistantRoom ? ($groups->botLabel($task) ?? 'Asisten Junso') : null;
        $audience = $this->messageAudience($task);

        $notices = [];
        $buckets = $messages->groupBy(fn (DailyTaskMessage $m): string => ($isAssistantRoom && $m->message_type === 'status_update')
            ? 'bot'
            : 'user:'.((int) $m->user_id));

        foreach ($buckets as $bucketKey => $group) {
            $isBotBucket = $bucketKey === 'bot';
            /** @var DailyTaskMessage $first */
            $first = $group->first();

            // Pesan otomatis Asisten Junso (LIVE, Konten Video, Laporan Harian) dikirim ke SEMUA anggota termasuk Owner pembuat grup.
            $targetIds = $isBotBucket
                ? $audience
                : array_diff($audience, [(int) $first->user_id]);
            if ($targetIds === []) {
                continue;
            }

            $sender = $isBotBucket ? ($botLabel ?? 'Asisten Junso') : ($first->sender?->name ?? 'Pengguna');
            $text = trim((string) $first->message);
            if ($first->attachment_path !== null && ($text === '' || str_starts_with($text, 'Lampiran: '))) {
                $text = 'Mengirim lampiran '.($first->attachment_name ?? '');
            }
            if ($group->count() > 1) {
                $text .= ' (+'.($group->count() - 1).' '.($isBotBucket ? 'kabar lainnya' : 'lampiran').')';
            }

            $title = match (true) {
                $isBotBucket => $botLabel ?? Str::limit((string) $task->title, 60),
                (bool) $task->is_system_room => 'Grup Junso',
                $task->room_kind === DailyTask::KIND_DIRECT => $sender,
                default => Str::limit((string) $task->title, 60),
            };
            $body = $isBotBucket || $task->room_kind === DailyTask::KIND_DIRECT
                ? $text
                : $sender.': '.$text;

            $notices[] = [
                'ids' => array_values($targetIds),
                'payload' => [
                    'title' => $title,
                    'body' => Str::limit($body, 160),
                    'url' => '/tasks?app=not&task='.$task->id.($isBotBucket ? '&msg='.$first->id : ''),
                    'tag' => 'not-'.$task->id,
                    'room_id' => $task->id,
                    // Chat personal tanpa nama ruang: nama ruangnya mengikuti sudut pandang pembuatnya.
                    'room_title' => match (true) {
                        (bool) $task->is_system_room => 'Grup Junso',
                        $task->room_kind === DailyTask::KIND_DIRECT => '',
                        default => Str::limit((string) $task->title, 60),
                    },
                    'sender' => $sender,
                    'id' => 'msg-'.$first->id,
                    'can_reply' => ! $groups->isNotificationOnlyRoom($task),
                    'is_bot' => $isBotBucket,
                    // Bagian asal pesan, tampil di kepala notifikasi HP.
                    'section' => match (true) {
                        $isBotBucket => 'NOT · Asisten Junso',
                        (bool) $task->is_system_room => 'NOT · Semua Orang',
                        $task->room_kind === DailyTask::KIND_DIRECT => 'NOT · Chat pribadi',
                        $task->room_kind === DailyTask::KIND_GROUP => 'NOT · Grup',
                        default => 'NOT · Tugas',
                    },
                    'room_path' => '/tasks/'.$task->id,
                ],
            ];
        }

        return $notices;
    }

    /** @return list<int> */
    private function messageAudience(DailyTask $task): array
    {
        if ($task->is_system_room) {
            return $this->teamChatUserIds();
        }

        if ($task->is_private) {
            $ids = $task->recipients()->pluck('users.id')->map(fn ($id): int => (int) $id)->all();
            $ids[] = (int) $task->created_by;
        } elseif ($task->assigned_to === null) {
            // Grup terbuka juga tampil untuk Administrator di Update Tim.
            $ids = $task->room_kind === DailyTask::KIND_GROUP ? $this->teamChatUserIds() : $this->operationalUserIds();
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

    /** @return list<int> */
    private function teamChatUserIds(): array
    {
        return User::query()
            ->whereIn('role', [UserRole::Owner->value, UserRole::Karyawan->value, UserRole::Administrator->value])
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
