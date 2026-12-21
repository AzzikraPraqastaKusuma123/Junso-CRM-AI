<?php

namespace App\Models;

use App\Models\Concerns\RecordsHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContentPlannerItem extends Model
{
    use RecordsHistory;

    protected $fillable = [
        'post_date',
        'post_time',
        'work_date',
        'creator_name',
        'title',
        'products',
        'platforms',
        'content_pillars',
        'content_type',
        'hook',
        'key_message',
        'cta',
        'script_text',
        'visual_reference',
        'voice_over',
        'asset_needed',
        'approval_status',
        'revision_notes',
        'caption',
        'video_link',
        'post_link',
        'status',
        'note',
        'source_sheet',
        'created_by',
        'updated_by',
        'approved_by',
        'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'post_date' => 'date:Y-m-d',
            'work_date' => 'date:Y-m-d',
            'products' => 'array',
            'platforms' => 'array',
            'content_pillars' => 'array',
            'approved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
