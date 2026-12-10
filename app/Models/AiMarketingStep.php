<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Hasil satu agent pada satu percobaan. Disimpan utuh sebagai jejak audit. */
class AiMarketingStep extends Model
{
    protected $fillable = [
        'ai_marketing_job_id',
        'agent',
        'round',
        'attempt',
        'status',
        'passed',
        'score',
        'output',
        'sources',
        'feedback',
        'model',
        'tokens',
        'duration_ms',
        'error',
    ];

    protected function casts(): array
    {
        return [
            'output' => 'array',
            'sources' => 'array',
            'passed' => 'boolean',
            'score' => 'integer',
            'round' => 'integer',
            'attempt' => 'integer',
            'tokens' => 'integer',
            'duration_ms' => 'integer',
        ];
    }

    /** @return BelongsTo<AiMarketingJob, $this> */
    public function job(): BelongsTo
    {
        return $this->belongsTo(AiMarketingJob::class, 'ai_marketing_job_id');
    }
}
