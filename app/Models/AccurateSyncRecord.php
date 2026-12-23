<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccurateSyncRecord extends Model
{
    protected $fillable = [
        'direction',
        'reference_key',
        'accurate_id',
        'summary_text',
        'amount',
        'status',
        'error_message',
        'raw_payload',
        'synced_by',
        'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'raw_payload' => 'array',
            'synced_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'synced_by');
    }
}
