<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Satu video dari grup NOT "Konten Video Baru" yang sudah dijadikan draf Content Planner. */
class NotVideoImport extends Model
{
    public const IMPORTED = 'masuk';

    public const FAILED = 'gagal';

    protected $fillable = ['daily_task_message_id', 'daily_task_id', 'content_planner_item_id', 'status', 'error', 'posted_back_at'];

    protected function casts(): array
    {
        return ['posted_back_at' => 'datetime'];
    }

    /** @return BelongsTo<ContentPlannerItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(ContentPlannerItem::class, 'content_planner_item_id');
    }
}
