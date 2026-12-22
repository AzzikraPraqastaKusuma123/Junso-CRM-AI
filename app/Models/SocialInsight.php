<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Angka performa satu konten Instagram, Facebook, atau Threads dari API insights. */
class SocialInsight extends Model
{
    protected $fillable = [
        'platform', 'remote_id', 'social_post_id', 'social_broadcast_id', 'format', 'title', 'url', 'created_by',
        'posted_at', 'views', 'reach', 'likes', 'comments', 'shares', 'saves', 'synced_at', 'last_error',
    ];

    protected function casts(): array
    {
        return [
            'posted_at' => 'datetime',
            'synced_at' => 'datetime',
            'views' => 'integer',
            'reach' => 'integer',
            'likes' => 'integer',
            'comments' => 'integer',
            'shares' => 'integer',
            'saves' => 'integer',
        ];
    }

    /** @return BelongsTo<SocialPost, $this> */
    public function post(): BelongsTo
    {
        return $this->belongsTo(SocialPost::class, 'social_post_id');
    }

    /** @return BelongsTo<SocialBroadcast, $this> */
    public function broadcast(): BelongsTo
    {
        return $this->belongsTo(SocialBroadcast::class, 'social_broadcast_id');
    }
}
