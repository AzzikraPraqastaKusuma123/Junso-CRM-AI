<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Testimoni pelanggan (before/after) yang dikelola admin. Tampil di home &
 * halaman Club. Brand-agnostic: tidak ada referensi "Junso" di logika.
 */
class Testimonial extends Model
{
    protected $fillable = [
        'author',
        'product_caption',
        'quote',
        'before_path',
        'after_path',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    /** @param  Builder<Testimonial>  $query */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Urutan tampil storefront: sort_order menaik, lalu terbaru.
     *
     * @param  Builder<Testimonial>  $query
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderByDesc('id');
    }
}
