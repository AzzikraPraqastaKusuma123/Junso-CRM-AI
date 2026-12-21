<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Satu rencana Jadwal AI untuk satu konten Content Planner. Alur: draf, dijadwalkan, selesai. */
class AiSchedulePlan extends Model
{
    public const DRAFT = 'draf';

    public const SCHEDULED = 'dijadwalkan';

    public const DONE = 'selesai';

    public const CANCELLED = 'dibatalkan';

    protected $fillable = [
        'content_planner_item_id', 'content_brief_id', 'status', 'start_date', 'ai_engine', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return ['start_date' => 'date:Y-m-d'];
    }

    /** @return BelongsTo<ContentPlannerItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(ContentPlannerItem::class, 'content_planner_item_id');
    }

    /** @return BelongsTo<ContentBrief, $this> */
    public function brief(): BelongsTo
    {
        return $this->belongsTo(ContentBrief::class, 'content_brief_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<AiScheduleSlot, $this> */
    public function slots(): HasMany
    {
        return $this->hasMany(AiScheduleSlot::class);
    }
}
