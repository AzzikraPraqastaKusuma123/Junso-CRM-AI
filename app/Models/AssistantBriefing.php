<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssistantBriefing extends Model
{
    protected $fillable = ['role', 'briefing_date', 'reply', 'blocks', 'suggestions', 'engine'];

    protected function casts(): array
    {
        return [
            'briefing_date' => 'date',
            'blocks' => 'array',
            'suggestions' => 'array',
        ];
    }
}
