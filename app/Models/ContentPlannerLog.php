<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContentPlannerLog extends Model
{
    protected $fillable = [
        'user_id',
        'content_planner_item_id',
        'action',
        'summary',
        'affected_date',
    ];

    protected function casts(): array
    {
        return [
            'affected_date' => 'date:Y-m-d',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
