<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class ContentPost extends Model
{
    public const PILLARS = [
        ['value' => 'edukasi', 'label' => 'Edukasi Kulit'],
        ['value' => 'review', 'label' => 'Review Produk'],
        ['value' => 'before_after', 'label' => 'Before After'],
        ['value' => 'promo', 'label' => 'Promo / Hard Selling'],
        ['value' => 'testimoni', 'label' => 'Testimoni Pembeli'],
        ['value' => 'lainnya', 'label' => 'Lainnya'],
    ];

    protected $fillable = [
        'created_by',
        'platform',
        'title',
        'url',
        'pillar',
        'posted_at',
        'views',
        'likes',
        'comments',
        'shares',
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
            'posted_at' => 'datetime',
            'views' => 'integer',
            'likes' => 'integer',
            'comments' => 'integer',
            'shares' => 'integer',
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
        return $this->belongsToMany(MasterSku::class, 'content_post_products')->withPivot('units_sold');
    }

    public static function pillarLabel(string $value): string
    {
        return collect(self::PILLARS)->firstWhere('value', $value)['label'] ?? $value;
    }
}
