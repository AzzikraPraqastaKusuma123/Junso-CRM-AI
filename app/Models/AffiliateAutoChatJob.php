<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AffiliateAutoChatJob extends Model
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_SENT = 'sent';

    public const STATUS_REPLIED = 'replied';

    public const STATUS_SKIPPED_LIMIT = 'skipped_limit';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_FAILED = 'failed';

    public const SCENARIO_OUTREACH = 'outreach';

    public const SCENARIO_FOLLOWUP = 'followup';

    public const SCENARIO_SAMPLE_REMINDER = 'sample_reminder';

    protected $fillable = [
        'batch_code',
        'scenario',
        'creator_username',
        'creator_open_id',
        'conversation_id',
        'message_text',
        'card_type',
        'card_ref_id',
        'status',
        'scheduled_for',
        'sent_at',
        'sent_message_id',
        'error_message',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_for' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
