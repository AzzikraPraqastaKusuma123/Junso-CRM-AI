<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Halaman statis kustom yang dikelola admin. Konten = daftar blok terstruktur
 * (lihat PageService). URL publik di root: /{slug}.
 */
class Page extends Model
{
    protected $fillable = [
        'title',
        'slug',
        'banner_path',
        'blocks',
        'meta_title',
        'meta_description',
        'is_active',
    ];

    protected $casts = [
        'blocks' => 'array',
        'is_active' => 'boolean',
    ];

    /** @param  Builder<Page>  $query */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
