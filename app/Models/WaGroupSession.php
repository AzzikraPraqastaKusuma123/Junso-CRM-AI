<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WaGroupSession extends Model
{
    public const MODE_BOT = 'bot';

    public const MODE_ADMIN = 'admin';

    public const MODE_OFF = 'off';

    protected $fillable = [
        'provider',
        'group_jid',
        'group_name',
        'mode',
        'is_allowed',
        'assigned_user_id',
        'unread_for_admin',
        'last_message_preview',
        'last_message_at',
        'auto_admin',
        'admin_replied_at',
    ];

    protected function casts(): array
    {
        return [
            'is_allowed' => 'boolean',
            'unread_for_admin' => 'integer',
            'last_message_at' => 'datetime',
            'auto_admin' => 'boolean',
            'admin_replied_at' => 'datetime',
        ];
    }

    /** @return HasMany<WaGroupMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(WaGroupMessage::class)->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function displayGroupName(): string
    {
        $name = trim((string) ($this->group_name ?? ''));

        return $name !== '' ? $name : 'Grup #'.$this->id;
    }
}
