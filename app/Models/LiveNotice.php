<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Paket pengumuman LIVE ke pengikut untuk satu jadwal LIVE: 3 jam sebelum, 30 menit sebelum,
 * dan saat LIVE dimulai. AI menulis draf, tim menyetujui sekali, mesin posting yang mengirim.
 */
class LiveNotice extends Model
{
    public const DRAFT = 'draf';

    public const APPROVED = 'disetujui';

    public const CANCELLED = 'dibatalkan';

    /** Tahap pengumuman dan jarak menitnya dari jam LIVE. Null berarti saat LIVE dimulai. */
    public const STAGES = [
        SocialBroadcast::KIND_TEASER => 180,
        SocialBroadcast::KIND_SOON => 30,
        SocialBroadcast::KIND_STARTED => null,
    ];

    /** Kanal pengumuman. TikTok tidak bisa posting teks dan sudah mengabari pengikutnya sendiri saat LIVE. */
    public const CHANNELS = [SocialPost::INSTAGRAM, SocialPost::FACEBOOK, SocialPost::THREADS, 'wa'];

    protected $fillable = [
        'live_schedule_id', 'status', 'drafts', 'platforms', 'poster_path', 'wa_announcement_ids', 'ai_engine',
        'approved_by', 'approved_at', 'started_at',
    ];

    protected function casts(): array
    {
        return [
            'drafts' => 'array',
            'platforms' => 'array',
            'wa_announcement_ids' => 'array',
            'approved_at' => 'datetime',
            'started_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<LiveSchedule, $this> */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(LiveSchedule::class, 'live_schedule_id');
    }

    /** @return HasMany<SocialBroadcast, $this> */
    public function broadcasts(): HasMany
    {
        return $this->hasMany(SocialBroadcast::class);
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
