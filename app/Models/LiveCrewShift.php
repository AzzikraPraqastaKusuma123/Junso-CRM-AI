<?php

namespace App\Models;

use App\Models\Concerns\RecordsHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Shift harian satu crew: A, B, C, full day, setengah hari, atau tidak masuk. */
class LiveCrewShift extends Model
{
    use RecordsHistory;

    protected $fillable = ['live_crew_id', 'shift_date', 'code', 'starts_at', 'ends_at', 'note', 'updated_by'];

    protected function casts(): array
    {
        return [
            'shift_date' => 'date:Y-m-d',
        ];
    }

    public function crew(): BelongsTo
    {
        return $this->belongsTo(LiveCrew::class, 'live_crew_id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
