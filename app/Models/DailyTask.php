<?php

namespace App\Models;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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
            'is_pinned_note' => 'boolean',
            'submitted_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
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
}
