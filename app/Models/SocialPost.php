<?php

namespace App\Models;

use App\Models\Concerns\RecordsHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu jadwal posting: satu video, satu platform, satu jam tayang.
 * Video yang sama boleh punya jadwal berbeda jam di tiap platform.
 */
class SocialPost extends Model
{
    use RecordsHistory;

    public const INSTAGRAM = 'instagram';

    public const FACEBOOK = 'facebook';

    public const TIKTOK = 'tiktok';

    public const THREADS = 'threads';

    public const PLATFORMS = [self::INSTAGRAM, self::FACEBOOK, self::TIKTOK, self::THREADS];

    public const PLATFORM_LABELS = [
        self::INSTAGRAM => 'Instagram',
        self::FACEBOOK => 'Facebook',
        self::TIKTOK => 'TikTok',
        self::THREADS => 'Threads',
    ];

    /** Nama platform di Content Planner. */
    public const PLANNER_NAMES = [
        self::INSTAGRAM => 'INSTAGRAM',
        self::FACEBOOK => 'FACEBOOK',
        self::TIKTOK => 'TIKTOK',
        self::THREADS => 'THREADS',
    ];

    public const SCHEDULED = 'scheduled';

    public const PUBLISHING = 'publishing';

    /** Video sudah diunggah ke Meta lebih awal dan menunggu jam tayang. */
    public const PREPARED = 'prepared';

    public const PROCESSING = 'processing';

    public const PUBLISHED = 'published';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    /** Jadwal yang masih berjalan atau sudah tayang: tidak boleh dobel per platform. */
    public const ACTIVE = [self::SCHEDULED, self::PUBLISHING, self::PREPARED, self::PROCESSING, self::PUBLISHED];

    /** Jadwal yang belum selesai: video masih dibutuhkan. */
    public const PENDING = [self::SCHEDULED, self::PUBLISHING, self::PREPARED, self::PROCESSING];

    protected $fillable = [
        'content_planner_item_id',
        'platform',
        'scheduled_at',
        'caption',
        'status',
        'tiktok_settings',
        'external_id',
        'remote_post_id',
        'post_url',
        'attempts',
        'last_error',
        'started_at',
        'published_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'started_at' => 'datetime',
            'published_at' => 'datetime',
            'tiktok_settings' => 'array',
            'attempts' => 'integer',
        ];
    }

    /** @return BelongsTo<ContentPlannerItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(ContentPlannerItem::class, 'content_planner_item_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function label(): string
    {
        return self::PLATFORM_LABELS[$this->platform] ?? $this->platform;
    }

    public function isEditable(): bool
    {
        return in_array($this->status, [self::SCHEDULED, self::PREPARED, self::FAILED, self::CANCELLED], true);
    }
}
