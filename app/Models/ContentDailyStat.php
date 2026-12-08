<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Potret angka kumulatif sebuah konten pada satu hari (WIB). */
class ContentDailyStat extends Model
{
    protected $fillable = ['content_post_id', 'stat_date', 'views', 'likes', 'comments', 'shares', 'orders_count'];

    protected function casts(): array
    {
        return [
            'stat_date' => 'date',
            'views' => 'integer',
            'likes' => 'integer',
            'comments' => 'integer',
            'shares' => 'integer',
            'orders_count' => 'integer',
        ];
    }

    /** @return BelongsTo<ContentPost, $this> */
    public function post(): BelongsTo
    {
        return $this->belongsTo(ContentPost::class, 'content_post_id');
    }
}
