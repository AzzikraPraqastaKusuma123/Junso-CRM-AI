<?php

namespace App\Models;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class DailyTask extends Model
{
    protected $fillable = [
        'created_by',
        'assigned_to',
        'is_private',
        'title',
        'description',
        'category',
        'priority',
        'status',
        'task_date',
        'start_date',
        'end_date',
        'due_time',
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
            if ($task->start_date === null && $task->task_date !== null) {
                $task->start_date = $task->task_date;
            }
            if ($task->end_date === null || ($task->start_date !== null && $task->end_date->lt($task->start_date))) {
                $task->end_date = $task->start_date;
            }
        });

        // NOT untuk satu orang selalu pribadi: hanya pembuat dan penerimanya yang melihat.
        static::created(function (DailyTask $task): void {
            if ($task->assigned_to === null) {
                return;
            }
            $task->recipients()->syncWithoutDetaching([$task->assigned_to]);
            if (! $task->is_private) {
                $task->forceFill(['is_private' => true])->saveQuietly();
            }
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

    /** @return HasMany<DailyTaskMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(DailyTaskMessage::class, 'daily_task_id')->orderBy('id');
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
