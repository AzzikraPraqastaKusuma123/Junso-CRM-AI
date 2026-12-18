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
        'reply_to_message_id',
        'routed_task_id',
        'routed_scope',
        'routed_category',
        'message',
        'forwarded_from',
        'message_type',
        'attachment_path',
        'attachment_name',
        'attachment_mime',
        'attachment_size',
        'is_proof',
        'is_daily_note',
        'is_decision',
        'decision_marked_by',
        'decision_marked_at',
    ];

    protected function casts(): array
    {
        return [
            'routed_task_id' => 'integer',
            'attachment_size' => 'integer',
            'is_proof' => 'boolean',
            'is_daily_note' => 'boolean',
            'is_decision' => 'boolean',
            'decision_marked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<DailyTask, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(DailyTask::class, 'daily_task_id');
    }

    /** @return BelongsTo<DailyTask, $this> */
    public function routedTask(): BelongsTo
    {
        return $this->belongsTo(DailyTask::class, 'routed_task_id');
    }

    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<DailyTaskMessage, $this> */
    public function replyTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reply_to_message_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decisionMarker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decision_marked_by');
    }

    /** Semua jenis video, dikenali dari isi file, bisa diputar langsung di chat bila browser mendukung. */
    public function isVideoAttachment(): bool
    {
        return str_starts_with((string) $this->attachment_mime, 'video/');
    }

    public function isImageAttachment(): bool
    {
        return in_array($this->attachment_mime, [
            'image/jpeg',
            'image/png',
            'image/webp',
            'image/gif',
        ], true);
    }
}
