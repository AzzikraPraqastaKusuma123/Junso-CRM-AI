<?php

namespace App\Models;

use App\Models\Concerns\RecordsHistory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LiveSession extends Model
{
    use RecordsHistory;

    protected $fillable = [
        'created_by',
        'platform',
        'external_id',
        'host_name',
        'title',
        'live_url',
        'current_viewers',
        'metrics_updated_at',
        'story_synced_at',
        'started_at',
        'ended_at',
        'is_live',
        'last_seen_at',
        'views_total',
        'live_impressions',
        'enter_room_rate_pct',
        'unique_viewers',
        'viewers_total',
        'peak_viewers',
        'acu',
        'engaged_viewers',
        'over_1m_view_rate_pct',
        'avg_watch_seconds',
        'new_followers',
        'likes_count',
        'comments_count',
        'comment_rate_pct',
        'shares_count',
        'product_clicks',
        'add_to_cart_count',
        'product_impressions',
        'products_pinned',
        'ctr_pct',
        'click_to_order_pct',
        'ctor_sku_pct',
        'order_rate_sku_pct',
        'payment_rate_pct',
        'orders_count',
        'main_orders_count',
        'created_sku_orders_count',
        'buyers_count',
        'units_sold',
        'gmv',
        'attributed_gmv',
        'watch_gpm',
        'show_gpm',
        'gmv_per_hour',
        'avg_price',
        'aov',
        'ad_spend',
        'notes',
        'traffic_sources_json',
        'pinned_products_json',
        'audience_profile_json',
        'extra_metrics_json',
        'source',
        'account_type',
        'order_signal_at',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'is_live' => 'boolean',
            'last_seen_at' => 'datetime',
            'order_signal_at' => 'datetime',
            'metrics_updated_at' => 'datetime',
            'story_synced_at' => 'datetime',
            'current_viewers' => 'integer',
            'views_total' => 'integer',
            'live_impressions' => 'integer',
            'enter_room_rate_pct' => 'float',
            'unique_viewers' => 'integer',
            'viewers_total' => 'integer',
            'peak_viewers' => 'integer',
            'acu' => 'integer',
            'engaged_viewers' => 'integer',
            'over_1m_view_rate_pct' => 'float',
            'avg_watch_seconds' => 'integer',
            'new_followers' => 'integer',
            'likes_count' => 'integer',
            'comments_count' => 'integer',
            'comment_rate_pct' => 'float',
            'shares_count' => 'integer',
            'product_clicks' => 'integer',
            'add_to_cart_count' => 'integer',
            'product_impressions' => 'integer',
            'products_pinned' => 'integer',
            'ctr_pct' => 'float',
            'click_to_order_pct' => 'float',
            'ctor_sku_pct' => 'float',
            'order_rate_sku_pct' => 'float',
            'payment_rate_pct' => 'float',
            'orders_count' => 'integer',
            'main_orders_count' => 'integer',
            'created_sku_orders_count' => 'integer',
            'buyers_count' => 'integer',
            'units_sold' => 'integer',
            'gmv' => 'integer',
            'attributed_gmv' => 'integer',
            'watch_gpm' => 'integer',
            'show_gpm' => 'integer',
            'gmv_per_hour' => 'integer',
            'avg_price' => 'integer',
            'aov' => 'integer',
            'ad_spend' => 'integer',
            'traffic_sources_json' => 'array',
            'pinned_products_json' => 'array',
            'audience_profile_json' => 'array',
            'extra_metrics_json' => 'array',
        ];
    }

    /** @return HasMany<LiveSessionSnapshot, $this> */
    public function snapshots(): HasMany
    {
        return $this->hasMany(LiveSessionSnapshot::class);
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

    /**
     * Hanya sesi LIVE resmi milik akun toko JUNSO (termasuk jadwal/catatan manual tim) — mengecualikan LIVE kreator affiliate.
     *
     * @param  Builder<LiveSession>  $query
     * @return Builder<LiveSession>
     */
    public function scopeOfficial(Builder $query): Builder
    {
        return $query->where(function (Builder $q): void {
            $q->whereNull('account_type')->orWhere('account_type', 'official');
        });
    }

    /**
     * Hanya sesi LIVE milik kreator affiliate eksternal.
     *
     * @param  Builder<LiveSession>  $query
     * @return Builder<LiveSession>
     */
    public function scopeAffiliate(Builder $query): Builder
    {
        return $query->where('account_type', 'affiliate');
    }

    public function durationMinutes(): int
    {
        if ($this->started_at === null) {
            return 0;
        }

        // Sesi yang masih berjalan dihitung sampai sekarang.
        $end = $this->ended_at ?? ($this->is_live ? now() : null);
        if ($end === null) {
            return 0;
        }

        return max(0, (int) $this->started_at->diffInMinutes($end));
    }
}
