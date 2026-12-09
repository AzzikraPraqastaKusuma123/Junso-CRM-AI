<?php

namespace App\Models;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class DailyTask extends Model
{
    protected $fillable = [
        'created_by',
        'assigned_to',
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
