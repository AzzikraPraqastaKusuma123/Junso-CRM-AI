<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AffiliateInboxAiState extends Model
{
    public const STATUS_IDLE = 'idle';

    public const STATUS_DRAFT_READY = 'draft_ready';

    public const STATUS_AUTO_REPLIED = 'auto_replied';

    public const STATUS_NEEDS_ADMIN = 'needs_admin';

    public const STATUS_PAUSED_HUMAN = 'paused_human';

    protected $fillable = [
        'conversation_id',
        'creator_username',
        'creator_im_id',
        'last_creator_message_id',
        'last_creator_message_text',
        'last_creator_message_at',
        'ai_status',
        'draft_reply',
        'draft_card_type',
        'draft_card_ref_id',
        'draft_reason',
        'escalation_reason',
        'paused_until',
        'last_ai_replied_at',
        'last_ai_message_id',
        'initial_messages_sent',
        'creator_has_replied',
    ];

    protected function casts(): array
    {
        return [
            'last_creator_message_at' => 'datetime',
            'paused_until' => 'datetime',
            'last_ai_replied_at' => 'datetime',
            'initial_messages_sent' => 'integer',
            'creator_has_replied' => 'boolean',
        ];
    }

    public function isPausedForHuman(): bool
    {
        return $this->paused_until !== null && $this->paused_until->isFuture();
    }
}
