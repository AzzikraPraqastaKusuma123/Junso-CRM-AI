<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class LiveSession extends Model
{
    protected $fillable = [
        'created_by',
        'platform',
        'host_name',
        'title',
        'started_at',
        'ended_at',
        'viewers_total',
        'peak_viewers',
        'avg_watch_seconds',
        'product_clicks',
        'orders_count',
        'units_sold',
        'gmv',
        'ad_spend',
        'notes',
        'source',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'viewers_total' => 'integer',
            'peak_viewers' => 'integer',
            'avg_watch_seconds' => 'integer',
            'product_clicks' => 'integer',
            'orders_count' => 'integer',
            'units_sold' => 'integer',
            'gmv' => 'integer',
            'ad_spend' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsToMany<MasterSku, $this> */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(MasterSku::class, 'live_session_products')->withPivot('units_sold');
    }

    public function durationMinutes(): int
    {
        if ($this->started_at === null || $this->ended_at === null) {
            return 0;
        }

        return max(0, (int) $this->started_at->diffInMinutes($this->ended_at));
    }
}
