<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Nilai AI satu pendaftar affiliate. AI hanya merekomendasikan, tim yang menerima atau menolak. */
class AffiliateScreening extends Model
{
    public const PRIORITY = 'prioritas';

    public const REVIEW = 'perlu_dicek';

    public const NOT_YET = 'belum_layak';

    public const UNQUALIFIED = 'belum_memenuhi';

    public const VERDICTS = [
        self::PRIORITY => 'Prioritas',
        self::REVIEW => 'Perlu dicek tim',
        self::NOT_YET => 'Belum layak',
        self::UNQUALIFIED => 'Belum memenuhi syarat',
    ];

    protected $fillable = [
        'affiliate_submission_id', 'followers', 'items_sold_30d', 'gmv_30d', 'videos_30d', 'username_read',
        'username_match', 'niche_fit', 'authenticity', 'scores', 'total_percent', 'coverage_percent', 'verdict',
        'reasons', 'ai_summary', 'ai_engine', 'decision', 'decided_by', 'decided_at', 'notified_at', 'screened_at',
    ];

    protected function casts(): array
    {
        return [
            'followers' => 'integer',
            'items_sold_30d' => 'integer',
            'gmv_30d' => 'integer',
            'videos_30d' => 'integer',
            'username_match' => 'boolean',
            'niche_fit' => 'integer',
            'authenticity' => 'integer',
            'scores' => 'array',
            'total_percent' => 'integer',
            'coverage_percent' => 'integer',
            'reasons' => 'array',
            'decided_at' => 'datetime',
            'notified_at' => 'datetime',
            'screened_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<AffiliateSubmission, $this> */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(AffiliateSubmission::class, 'affiliate_submission_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
