<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RetentionCampaign extends Model
{
    protected $fillable = [
        'name',
        'trigger_type',
        'min_days_since_order',
        'max_days_since_order',
        'voucher_code',
        'discount_label',
        'message_template',
        'channel',
        'is_active',
        'sent_count',
        'last_run_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'min_days_since_order' => 'integer',
            'max_days_since_order' => 'integer',
            'is_active' => 'boolean',
            'sent_count' => 'integer',
            'last_run_at' => 'datetime',
        ];
    }

    /** @return HasMany<RetentionLog, $this> */
    public function logs(): HasMany
    {
        return $this->hasMany(RetentionLog::class);
    }
}
