<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/** Video siap posting milik satu konten di Content Planner. */
class ContentPlannerVideo extends Model
{
    protected $fillable = [
        'content_planner_item_id',
        'path',
        'original_name',
        'mime',
        'size',
        'duration_seconds',
        'width',
        'height',
        'uploaded_by',
    ];

    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'duration_seconds' => 'float',
            'width' => 'integer',
            'height' => 'integer',
        ];
    }

    /** @return BelongsTo<ContentPlannerItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(ContentPlannerItem::class, 'content_planner_item_id');
    }

    public function fullPath(): string
    {
        return Storage::disk('local')->path($this->path);
    }

    public function extension(): string
    {
        return strtolower(pathinfo($this->path, PATHINFO_EXTENSION));
    }
}
