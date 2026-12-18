<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Satu pekerjaan Tim AI Marketing: brief, posisi agent berikutnya,
 * jatah revisi, dan penerima hasilnya di NOT.
 */
class AiMarketingJob extends Model
{
    public const RUNNING = 'running';

    public const PAUSED = 'paused';

    public const NEEDS_REVIEW = 'needs_review';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    public const STOPPED = 'stopped';

    public const MODE_IDE = 'ide';

    public const MODE_VIDEO = 'video';

    /** Status yang butuh tindakan manusia di Tim AI Marketing. */
    public const ATTENTION_STATUSES = [self::NEEDS_REVIEW, self::FAILED];

    protected $fillable = [
        'created_by',
        'recipient_id',
        'master_sku_id',
        'brief',
        'mode',
        'video_path',
        'video_name',
        'video_mime',
        'video_size',
        'gemini_file_uri',
        'gemini_file_name',
        'gemini_file_expires_at',
        'target_agent',
        'status',
        'next_agent',
        'revision_count',
        'human_revisions',
        'ai_calls',
        'total_tokens',
        'status_message',
        'flags',
        'decisions',
        'decision',
        'decided_by',
        'decided_at',
        'daily_task_id',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'brief' => 'array',
            'flags' => 'array',
            'decisions' => 'array',
            'revision_count' => 'integer',
            'human_revisions' => 'integer',
            'ai_calls' => 'integer',
            'total_tokens' => 'integer',
            'video_size' => 'integer',
            'gemini_file_expires_at' => 'datetime',
            'decided_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Penerima tugas di NOT. Kosong berarti Semua Staf.
     *
     * @return BelongsTo<User, $this>
     */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** @return BelongsTo<MasterSku, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(MasterSku::class, 'master_sku_id');
    }

    /** @return HasMany<AiMarketingStep, $this> */
    public function steps(): HasMany
    {
        return $this->hasMany(AiMarketingStep::class)->orderBy('id');
    }

    /** Hasil terakhir satu agent pada putaran mana pun. */
    public function latestStep(string $agent): ?AiMarketingStep
    {
        return $this->steps()->where('agent', $agent)->where('status', 'done')->reorder()->orderByDesc('id')->first();
    }

    public function isVideoMode(): bool
    {
        return ($this->mode ?? self::MODE_IDE) === self::MODE_VIDEO;
    }

    public function isActive(): bool
    {
        return $this->status === self::RUNNING;
    }

    public function needsAttention(): bool
    {
        return in_array($this->status, self::ATTENTION_STATUSES, true);
    }
}
