<?php

namespace App\Models;

use App\Models\Concerns\RecordsHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Satu blok jadwal live, contoh: TikTok FEVES jam 19 sampai 22, host Tasya. */
class LiveHostSlot extends Model
{
    use RecordsHistory;

    protected $fillable = [
        'slot_date', 'start_hour', 'end_hour', 'lane', 'live_crew_id',
        'location', 'note', 'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'slot_date' => 'date:Y-m-d',
            'start_hour' => 'integer',
            'end_hour' => 'integer',
        ];
    }

    public function crew(): BelongsTo
    {
        return $this->belongsTo(LiveCrew::class, 'live_crew_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
