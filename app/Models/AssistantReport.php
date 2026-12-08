<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssistantReport extends Model
{
    protected $attributes = ['status' => 'open'];

    protected $fillable = ['user_id', 'message', 'transcript', 'page', 'status', 'admin_note', 'resolved_by', 'resolved_at', 'user_seen_at'];

    protected function casts(): array
    {
        return [
            'transcript' => 'array',
            'resolved_at' => 'datetime',
            'user_seen_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
