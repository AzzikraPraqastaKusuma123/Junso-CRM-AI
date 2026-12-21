<?php

namespace App\Models;

use App\Models\Concerns\RecordsHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Jadwal LIVE yang direncanakan (jam, host, link). */
class LiveSchedule extends Model
{
    use RecordsHistory;

    protected $fillable = [
        'created_by', 'live_session_id', 'platform', 'host_name', 'title', 'live_url',
        'scheduled_at', 'planned_minutes', 'status', 'reminded_at',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'reminded_at' => 'datetime',
            'planned_minutes' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<LiveSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(LiveSession::class, 'live_session_id');
    }
}
