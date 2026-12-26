<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Potret angka LIVE pada satu waktu (manual oleh tim atau dari sinkron TikTok). */
class LiveSessionSnapshot extends Model
{
    protected $fillable = [
        'live_session_id', 'captured_at', 'current_viewers', 'engaged_viewers', 'entering_viewers',
        'views_total', 'impressions', 'likes_count', 'comments_count', 'shares_count',
        'product_clicks', 'add_to_cart_count', 'orders_count', 'units_sold', 'gmv', 'source',
    ];

    protected function casts(): array
    {
        return [
            'captured_at' => 'datetime',
            'current_viewers' => 'integer',
            'engaged_viewers' => 'integer',
            'entering_viewers' => 'integer',
            'views_total' => 'integer',
            'impressions' => 'integer',
            'likes_count' => 'integer',
            'comments_count' => 'integer',
            'shares_count' => 'integer',
            'product_clicks' => 'integer',
            'add_to_cart_count' => 'integer',
            'orders_count' => 'integer',
            'units_sold' => 'integer',
            'gmv' => 'integer',
        ];
    }
}
