<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdSpendRecord extends Model
{
    protected $fillable = [
        'platform',
        'campaign_id',
        'campaign_name',
        'stat_date',
        'spend',
        'impressions',
        'clicks',
        'conversions',
        'attributed_gmv',
        'roas',
        'raw_payload',
    ];

    protected function casts(): array
    {
        return [
            'stat_date' => 'date',
            'spend' => 'integer',
            'impressions' => 'integer',
            'clicks' => 'integer',
            'conversions' => 'integer',
            'attributed_gmv' => 'integer',
            'roas' => 'float',
            'raw_payload' => 'array',
        ];
    }
}
