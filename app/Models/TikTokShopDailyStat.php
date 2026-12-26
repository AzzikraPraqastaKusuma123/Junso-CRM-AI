<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TikTokShopDailyStat extends Model
{
    protected $table = 'tiktok_shop_daily_stats';

    protected $fillable = [
        'stat_date',
        'impressions',
        'page_views',
        'visitors',
        'buyers',
        'orders',
        'units_sold',
        'gmv',
        'gmv_live',
        'gmv_video',
        'gmv_product_card',
        'views_live',
        'views_video',
        'views_product_card',
        'refund_amount',
        'cancellations_and_returns',
        'ctr_pct',
        'conversion_pct',
        'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'stat_date' => 'date',
            'ctr_pct' => 'float',
            'conversion_pct' => 'float',
            'synced_at' => 'datetime',
        ];
    }
}
