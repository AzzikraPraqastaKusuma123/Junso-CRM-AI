<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Draf satu platform dalam Jadwal AI: caption, tanggal dan jam WIB, lalu jadwal posting setelah disetujui. */
class AiScheduleSlot extends Model
{
    public const DRAFT = 'draf';

    public const SCHEDULED = 'dijadwalkan';

    public const REJECTED = 'ditolak';

    /** Status komentar pertama Instagram dan Facebook setelah tayang. */
    public const COMMENT_SENT = 'terkirim';

    public const COMMENT_FAILED = 'gagal';

    public const COMMENT_SKIPPED = 'dilewati';

    protected $fillable = [
        'ai_schedule_plan_id', 'platform', 'format', 'caption', 'first_comment', 'first_comment_status', 'first_comment_error', 'first_comment_id', 'scheduled_at', 'reason', 'status', 'social_post_id', 'social_broadcast_id',
        'views', 'likes', 'comments', 'stats_checked_at', 'stats_error', 'approved_by', 'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'stats_checked_at' => 'datetime',
            'approved_at' => 'datetime',
            'views' => 'integer',
            'likes' => 'integer',
            'comments' => 'integer',
        ];
    }

    /** @return BelongsTo<AiSchedulePlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(AiSchedulePlan::class, 'ai_schedule_plan_id');
    }

    /** @return BelongsTo<SocialBroadcast, $this> */
    public function broadcast(): BelongsTo
    {
        return $this->belongsTo(SocialBroadcast::class, 'social_broadcast_id');
    }

    /** @return BelongsTo<SocialPost, $this> */
    public function post(): BelongsTo
    {
        return $this->belongsTo(SocialPost::class, 'social_post_id');
    }
}
