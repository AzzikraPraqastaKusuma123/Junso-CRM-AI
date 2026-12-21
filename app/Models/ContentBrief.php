<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Draf brief, ide, atau rundown. Alur status: draf, disetujui, terjadwal, tayang. */
class ContentBrief extends Model
{
    public const KINDS = ['brief', 'ide', 'rundown'];

    public const STATUSES = ['draf', 'disetujui', 'terjadwal', 'tayang'];

    protected $fillable = [
        'kind', 'title', 'platform', 'is_wave', 'products', 'topic', 'body', 'status', 'scheduled_at',
        'posted_url', 'posted_at', 'ai_engine', 'pic_user_id', 'approved_by', 'approved_at', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'is_wave' => 'boolean',
            'products' => 'array',
            'scheduled_at' => 'datetime',
            'posted_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function pic(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pic_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
