<?php

namespace App\Models;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class DailyTask extends Model
{
    public const KIND_SYSTEM = 'system';

    public const KIND_DIRECT = 'direct';

    public const KIND_GROUP = 'group';

    public const KIND_TASK = 'task';

    protected $fillable = [
        'created_by',
        'assigned_to',
        'is_private',
        'is_system_room',
        'room_kind',
        'direct_key',
        'is_daily_routine',
        'title',
        'description',
        'category',
        'priority',
        'status',
        'task_date',
        'start_date',
        'end_date',
        'due_time',
        'start_time',
        'is_pinned_note',
        'source_path',
        'source_label',
        'submitted_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'priority' => TaskPriority::class,
            'status' => TaskStatus::class,
            'task_date' => 'date:Y-m-d',
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'is_pinned_note' => 'boolean',
            'is_private' => 'boolean',
            'is_system_room' => 'boolean',
            'is_daily_routine' => 'boolean',
            'submitted_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * Model selalu punya rentang jadwal: bila kosong, mulai dan selesai
     * mengikuti task_date sehingga semua cara membuat NOT tetap tampil di Timeline.
     */
    protected static function booted(): void
    {
        static::saving(function (DailyTask $task): void {
            if ($task->is_system_room) {
                $task->room_kind = self::KIND_SYSTEM;
            } elseif ($task->room_kind === null || $task->room_kind === '') {
                $task->room_kind = self::KIND_TASK;
            }
            if ($task->start_date === null && $task->task_date !== null) {
                $task->start_date = $task->task_date;
            }
            if ($task->end_date === null || ($task->start_date !== null && $task->end_date->lt($task->start_date))) {
                $task->end_date = $task->start_date;
            }
        });

        // NOT untuk satu orang selalu pribadi: hanya pembuat dan penerimanya yang melihat.
        static::created(function (DailyTask $task): void {
            if ($task->is_system_room || $task->room_kind === self::KIND_GROUP || $task->assigned_to === null) {
                return;
            }
            $task->recipients()->syncWithoutDetaching([$task->assigned_to]);
            if (! $task->is_private) {
                $task->forceFill(['is_private' => true])->saveQuietly();
            }
        });
    }

    public const GLOBAL_ROOM_TITLE = 'Grup Junso';

    public static function directKeyFor(int $userA, int $userB): string
    {
        return min($userA, $userB).':'.max($userA, $userB);
    }

    /**
     * Ambil 1 ruang chat personal permanen antara dua pengguna (seperti WhatsApp),
     * atau pakai ulang ruang chat personal 1-ke-1 yang sudah pernah ada.
     */
    public static function findOrCreateDirectRoom(User $actor, User $peer, string $category = 'operasional'): self
    {
        $key = self::directKeyFor($actor->id, $peer->id);

        $existing = static::query()->where('direct_key', $key)->first();
        if ($existing !== null) {
            return $existing;
        }

        // Pakai ulang ruang personal 1-ke-1 lama antara dua user ini bila ada.
        // NOT berjudul dan jadwal untuk satu orang (KIND_TASK) tidak boleh diubah jadi ruang chat,
        // karena judul, isi, dan tanggalnya akan hilang.
        $legacy = static::query()
            ->where('is_system_room', false)
            ->where('is_private', true)
            ->where(function (Builder $q): void {
                $q->whereNull('room_kind')->orWhere('room_kind', self::KIND_DIRECT);
            })
            ->where(function (Builder $q) use ($actor, $peer): void {
                $q->where(fn (Builder $a) => $a->where('created_by', $actor->id)->where('assigned_to', $peer->id))
                    ->orWhere(fn (Builder $b) => $b->where('created_by', $peer->id)->where('assigned_to', $actor->id));
            })
            ->with('recipients:id')
            ->orderByDesc('id')
            ->get()
            ->first(fn (self $candidate): bool => $candidate->recipients->pluck('id')->diff([$actor->id, $peer->id])->isEmpty());

        if ($legacy !== null) {
            try {
                $legacy->forceFill([
                    'room_kind' => self::KIND_DIRECT,
                    'direct_key' => $key,
                    'title' => $peer->name,
                    'description' => null,
                ])->saveQuietly();
                $legacy->recipients()->syncWithoutDetaching([$peer->id === $legacy->created_by ? $actor->id : $peer->id]);

                return $legacy;
            } catch (QueryException) {
                $concurrent = static::query()->where('direct_key', $key)->first();
                if ($concurrent !== null) {
                    return $concurrent;
                }
            }
        }

        $today = now('Asia/Jakarta')->toDateString();

        try {
            $room = static::query()->create([
                'created_by' => $actor->id,
                'assigned_to' => $peer->id,
                'is_private' => true,
                'is_system_room' => false,
                'room_kind' => self::KIND_DIRECT,
                'direct_key' => $key,
                'is_daily_routine' => false,
                'title' => $peer->name,
                'description' => null,
                'category' => $category ?: 'operasional',
                'priority' => TaskPriority::Normal->value,
                'status' => TaskStatus::Pending->value,
                'task_date' => $today,
                'start_date' => $today,
                'end_date' => $today,
            ]);
            $room->recipients()->syncWithoutDetaching([$peer->id]);

            return $room;
        } catch (QueryException) {
            return static::query()->where('direct_key', $key)->firstOrFail();
        }
    }

    public static function ensureGlobalRoom(): ?self
    {
        $existing = static::query()->where('is_system_room', true)->orderBy('id')->first();
        if ($existing !== null) {
            if (in_array(trim((string) $existing->title), ['Chat Semua Orang · Update Terbaru', 'Chat Semua Orang'], true)) {
                $existing->forceFill(['title' => self::GLOBAL_ROOM_TITLE])->saveQuietly();
            }

            return $existing;
        }

        $owner = User::query()
            ->where('is_active', true)
            ->orderByRaw("CASE role WHEN 'owner' THEN 0 WHEN 'administrator' THEN 1 ELSE 2 END")
            ->orderBy('id')
            ->first() ?? User::query()->orderBy('id')->first();

        if ($owner === null) {
            return null;
        }

        $today = now('Asia/Jakarta')->toDateString();

        return static::query()->create([
            'created_by' => $owner->id,
            'assigned_to' => null,
            'is_private' => false,
            'is_system_room' => true,
            'room_kind' => self::KIND_SYSTEM,
            'title' => self::GLOBAL_ROOM_TITLE,
            'description' => 'Ruang koordinasi utama untuk Owner, Admin, dan seluruh Karyawan.',
            'category' => 'operasional',
            'priority' => TaskPriority::Normal,
            'status' => TaskStatus::InProgress,
            'task_date' => $today,
            'start_date' => $today,
            'end_date' => $today,
            'is_pinned_note' => false,
        ]);
    }

    /** NOT tugas reguler (di luar 1 ruang permanen "Grup Junso"). */
    public function scopeRegular(Builder $query): Builder
    {
        return $query->where('daily_tasks.is_system_room', false);
    }

    /**
     * Khusus NOT tugas terjadwal (mengeluarkan semua grup dan chat personal biasa).
     * Chat personal 1-ke-1 tetap ikut hanya bila punya jadwal rentang/jam/rutin yang eksplisit.
     */
    public function scopeTasksOnly(Builder $query): Builder
    {
        return $query
            ->where('daily_tasks.is_system_room', false)
            ->where(function (Builder $q): void {
                $q->whereNull('daily_tasks.room_kind')
                    ->orWhere('daily_tasks.room_kind', self::KIND_TASK)
                    ->orWhere(function (Builder $direct): void {
                        $direct->where('daily_tasks.room_kind', self::KIND_DIRECT)
                            ->where(function (Builder $sched): void {
                                $sched->whereColumn('daily_tasks.start_date', '!=', 'daily_tasks.end_date')
                                    ->orWhereNotNull('daily_tasks.start_time')
                                    ->orWhereNotNull('daily_tasks.due_time')
                                    ->orWhere('daily_tasks.is_daily_routine', true)
                                    ->orWhere('daily_tasks.is_pinned_note', true);
                            });
                    });
            });
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /**
     * Penerima NOT pribadi. NOT pribadi hanya terlihat oleh pembuat dan penerima ini.
     *
     * @return BelongsToMany<User, $this>
     */
    public function recipients(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'daily_task_recipients', 'daily_task_id', 'user_id')->withTimestamps();
    }

    /** NOT yang boleh dilihat orang ini: NOT tim, NOT buatannya, atau NOT pribadi yang ditujukan kepadanya. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query->where(function (Builder $q) use ($user): void {
            $q->where('daily_tasks.is_private', false)
                ->orWhere('daily_tasks.created_by', $user->id)
                ->orWhereExists(fn ($r) => $r->selectRaw('1')->from('daily_task_recipients')
                    ->whereColumn('daily_task_recipients.daily_task_id', 'daily_tasks.id')
                    ->where('daily_task_recipients.user_id', $user->id));
        });
    }

    public function isVisibleTo(User $user): bool
    {
        return ! $this->is_private
            || $this->created_by === $user->id
            || $this->recipients()->whereKey($user->id)->exists();
    }

    /** Lawan bicara untuk ruang chat personal 1-ke-1 dari sudut pandang $viewer. */
    public function directPeerFor(User $viewer): ?User
    {
        if ((int) $this->created_by !== (int) $viewer->id && $this->creator !== null) {
            return $this->creator;
        }

        if ($this->relationLoaded('recipients')) {
            $other = $this->recipients->first(fn (User $r): bool => (int) $r->id !== (int) $viewer->id);
            if ($other !== null) {
                return $other;
            }
        }

        if ((int) $this->assigned_to !== (int) $viewer->id && $this->assignee !== null) {
            return $this->assignee;
        }

        return $this->recipients()->where('users.id', '!=', $viewer->id)->first()
            ?? $this->creator;
    }

    /** @return HasMany<DailyTaskMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(DailyTaskMessage::class, 'daily_task_id')
            ->orderBy('created_at')
            ->orderBy('id');
    }

    /** @return HasMany<DailyTaskRead, $this> */
    public function reads(): HasMany
    {
        return $this->hasMany(DailyTaskRead::class, 'daily_task_id');
    }

    /**
     * Urutkan percakapan agar balasan chat terbaru dari Karyawan maupun Owner selalu naik ke atas.
     *
     * @param  Builder<DailyTask>  $query
     * @return Builder<DailyTask>
     */
    public function scopeOrderByLatestActivity(Builder $query): Builder
    {
        return $query
            ->orderByDesc(DB::raw(
                'COALESCE((SELECT MAX(m.created_at) FROM daily_task_messages AS m WHERE m.daily_task_id = daily_tasks.id), daily_tasks.updated_at, daily_tasks.created_at)'
            ))
            ->orderByDesc(DB::raw(
                'COALESCE((SELECT MAX(m.id) FROM daily_task_messages AS m WHERE m.daily_task_id = daily_tasks.id), 0)'
            ))
            ->orderByDesc('daily_tasks.id');
    }
}
