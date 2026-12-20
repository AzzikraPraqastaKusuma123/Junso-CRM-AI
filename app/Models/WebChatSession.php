<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WebChatSession extends Model
{
    public const MODE_BOT = 'bot';

    public const MODE_ADMIN = 'admin';

    public const MODE_CLOSED = 'closed';

    protected $fillable = [
        'session_token',
        'visitor_name',
        'visitor_phone',
        'visitor_email',
        'junso_user_id',
        'crm_customer_id',
        'mode',
        'needs_admin',
        'handoff_reason',
        'page_url',
        'assigned_user_id',
        'unread_for_admin',
        'last_message_preview',
        'last_message_at',
    ];

    protected function casts(): array
    {
        return [
            'junso_user_id' => 'integer',
            'needs_admin' => 'boolean',
            'unread_for_admin' => 'integer',
            'last_message_at' => 'datetime',
        ];
    }

    /** @return HasMany<WebChatMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(WebChatMessage::class)->orderBy('id');
    }

    /** @return BelongsTo<CrmCustomer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(CrmCustomer::class, 'crm_customer_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function displayVisitorName(): string
    {
        $name = trim((string) ($this->visitor_name ?? ''));
        if ($name !== '') {
            return $name;
        }
        if ($this->customer !== null && trim((string) $this->customer->name) !== '') {
            return (string) $this->customer->name;
        }

        return 'Pengunjung #'.$this->id;
    }
}
