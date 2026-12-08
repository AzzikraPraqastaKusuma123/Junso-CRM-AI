<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AffiliateLinkClick extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'affiliate_tracking_link_id',
        'ip_hash',
        'referer',
        'user_agent',
        'device_type',
        'clicked_at',
    ];

    protected function casts(): array
    {
        return [
            'clicked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<AffiliateTrackingLink, $this> */
    public function trackingLink(): BelongsTo
    {
        return $this->belongsTo(AffiliateTrackingLink::class, 'affiliate_tracking_link_id');
    }
}
