<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Satu baris riwayat input Jadwal Host Live. */
class LiveScheduleLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'action', 'summary', 'affected_date'];

    protected function casts(): array
    {
        return [
            'affected_date' => 'date:Y-m-d',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
