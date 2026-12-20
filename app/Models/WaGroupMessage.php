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

    protected $fillable = [
        'wa_group_session_id',
        'sender_type',
        'sender_user_id',
        'sender_name',
        'sender_phone',
        'body',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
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
}
