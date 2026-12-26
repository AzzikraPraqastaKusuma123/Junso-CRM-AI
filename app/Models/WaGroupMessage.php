<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WaGroupMessage extends Model
{
    public const SENDER_MEMBER = 'member';

    public const SENDER_BOT = 'bot';

    public const SENDER_ADMIN = 'admin';

    public const SENDER_SYSTEM = 'system';

    public const NEEDS_ADMIN_OPEN = 'open';

    public const NEEDS_ADMIN_HANDLED = 'handled';

    protected $fillable = [
        'wa_group_session_id',
        'sender_type',
        'sender_user_id',
        'sender_name',
        'sender_phone',
        'body',
        'meta',
        'needs_admin_status',
        'needs_admin_reason',
        'needs_admin_at',
        'needs_admin_reminded',
        'handled_by',
        'handled_at',
        'reply_due_at',
        'media_type',
    ];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'needs_admin_at' => 'datetime',
            'needs_admin_reminded' => 'integer',
            'handled_at' => 'datetime',
            'reply_due_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<WaGroupSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(WaGroupSession::class, 'wa_group_session_id');
    }

    /** @return BelongsTo<User, $this> */
    public function senderUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }
}
