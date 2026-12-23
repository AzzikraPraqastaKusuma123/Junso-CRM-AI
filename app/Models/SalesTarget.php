<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalesTarget extends Model
{
    protected $fillable = [
        'period_month',
        'scope_type',
        'scope_key',
        'scope_label',
        'target_units',
        'target_gmv',
        'commission_rate_bps',
        'bonus_per_unit',
        'min_achievement_pct',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'target_units' => 'integer',
            'target_gmv' => 'integer',
            'commission_rate_bps' => 'integer',
            'bonus_per_unit' => 'integer',
            'min_achievement_pct' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
