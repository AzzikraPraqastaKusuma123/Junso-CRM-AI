<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailyTaskMessage extends Model
{
    /** @var list<string> */
    protected $touches = ['task'];

    protected $fillable = [
        'daily_task_id',
        'user_id',
        'message',
        'message_type',
        'attachment_path',
        'attachment_name',
        'attachment_mime',
        'attachment_size',
        'is_proof',
        'is_daily_note',
    ];

    protected function casts(): array
    {
        return [
            'attachment_size' => 'integer',
            'is_proof' => 'boolean',
            'is_daily_note' => 'boolean',
        ];
    }

    /** @return BelongsTo<DailyTask, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(DailyTask::class, 'daily_task_id');
    }

    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function isImageAttachment(): bool
    {
        return in_array($this->attachment_mime, [
            'image/jpeg',
            'image/png',
            'image/webp',
        ], true);
    }
}
