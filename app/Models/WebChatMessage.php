<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WebChatMessage extends Model
{
    public const SENDER_VISITOR = 'visitor';

    public const SENDER_BOT = 'bot';

    public const SENDER_ADMIN = 'admin';

    public const SENDER_SYSTEM = 'system';

    protected $fillable = [
        'web_chat_session_id',
        'sender_type',
        'sender_user_id',
        'sender_name',
        'body',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
        ];
    }

    /** @return BelongsTo<WebChatSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(WebChatSession::class, 'web_chat_session_id');
    }

    /** @return BelongsTo<User, $this> */
    public function senderUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }
}
