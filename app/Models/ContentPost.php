<?php

namespace App\Models;

use App\Models\Concerns\RecordsHistory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ContentPost extends Model
{
    use RecordsHistory;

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
        'external_id',
        'title',
        'url',
        'pillar',
        'posted_at',
        'duration_seconds',
        'views',
        'likes',
        'comments',
        'shares',
        'product_clicks',
        'ctr_pct',
        'orders_count',
        'units_sold',
        'avg_customers',
        'gmv',
        'gpm',
        'ad_spend',
        'notes',
        'source',
        'account_type',
        'from_tiktok_content',
        'cover_url',
    ];

    protected function casts(): array
    {
        return [
            'posted_at' => 'datetime',
            'duration_seconds' => 'integer',
            'views' => 'integer',
            'likes' => 'integer',
            'comments' => 'integer',
            'shares' => 'integer',
            'product_clicks' => 'integer',
            'ctr_pct' => 'float',
            'orders_count' => 'integer',
            'units_sold' => 'integer',
            'avg_customers' => 'integer',
            'gmv' => 'integer',
            'gpm' => 'integer',
            'ad_spend' => 'integer',
            'from_tiktok_content' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // Setiap kali angka konten diperbarui (sinkron API, import, atau manual),
        // simpan potret hari ini agar kenaikan view per hari bisa dihitung.
        static::saved(function (ContentPost $post): void {
            $today = now('Asia/Jakarta')->toDateString();
            $values = [
                'views' => (int) $post->views,
                'likes' => (int) $post->likes,
                'comments' => (int) $post->comments,
                'shares' => (int) $post->shares,
                'orders_count' => (int) $post->orders_count,
            ];

            // whereDate: aman di MySQL maupun SQLite (yang menyimpan tanggal + jam).
            $existing = ContentDailyStat::query()->where('content_post_id', $post->id)->whereDate('stat_date', $today)->first();
            $existing !== null
                ? $existing->update($values)
                : ContentDailyStat::query()->create(['content_post_id' => $post->id, 'stat_date' => $today, ...$values]);
        });
    }

    /** @return HasMany<ContentDailyStat, $this> */
    public function dailyStats(): HasMany
    {
        return $this->hasMany(ContentDailyStat::class);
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

    /**
     * Hanya konten resmi milik akun toko JUNSO (termasuk input manual/impor tim) — mengecualikan video kreator affiliate.
     *
     * @param  Builder<ContentPost>  $query
     * @return Builder<ContentPost>
     */
    public function scopeOfficial(Builder $query): Builder
    {
        return $query->where(function (Builder $q): void {
            $q->whereNull('account_type')->orWhere('account_type', 'official');
        });
    }

    /**
     * Hanya konten video milik kreator affiliate eksternal (bukan akun resmi toko JUNSO).
     *
     * @param  Builder<ContentPost>  $query
     * @return Builder<ContentPost>
     */
    public function scopeAffiliate(Builder $query): Builder
    {
        return $query->where('account_type', 'affiliate');
    }

    public static function pillarLabel(string $value): string
    {
        return collect(self::PILLARS)->firstWhere('value', $value)['label'] ?? $value;
    }
}
