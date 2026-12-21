<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WaGroupAnnouncement extends Model
{
    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'wa_group_session_id',
        'body',
        'send_at',
        'status',
        'sent_at',
        'result',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'send_at' => 'datetime',
            'sent_at' => 'datetime',
            'result' => 'array',
        ];
    }

    /** @return BelongsTo<WaGroupSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(WaGroupSession::class, 'wa_group_session_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
