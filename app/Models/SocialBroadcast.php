<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Postingan selain video: foto, carousel, teks, atau Story Instagram.
 * Dipakai untuk postingan konten Jadwal AI dan pengumuman LIVE ke pengikut.
 */
class SocialBroadcast extends Model
{
    public const FOTO = 'foto';

    public const CAROUSEL = 'carousel';

    public const TEKS = 'teks';

    public const STORY = 'story';

    /** Dikirim ke kotak draf aplikasi TikTok; host menambah musik lalu memposting sendiri. */
    public const DRAF = 'draf';

    public const VIDEO_EXTENSIONS = ['mp4', 'mov', 'webm'];

    public const KIND_CONTENT = 'konten';

    public const KIND_TEASER = 'live_teaser';

    public const KIND_SOON = 'live_30';

    public const KIND_STARTED = 'live_mulai';

    public const KIND_LABELS = [
        self::KIND_CONTENT => 'Postingan konten',
        self::KIND_TEASER => 'Pengumuman LIVE 3 jam sebelum',
        self::KIND_SOON => 'Pengingat LIVE 30 menit sebelum',
        self::KIND_STARTED => 'Sedang LIVE sekarang',
    ];

    public const SCHEDULED = 'scheduled';

    /** Pengumuman "Sedang LIVE" menunggu LIVE benar-benar dimulai. */
    public const WAITING_LIVE = 'waiting_live';

    public const PUBLISHING = 'publishing';

    public const PROCESSING = 'processing';

    public const PUBLISHED = 'published';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    public const STATUS_LABELS = [
        self::SCHEDULED => 'Terjadwal',
        self::WAITING_LIVE => 'Menunggu LIVE dimulai',
        self::PUBLISHING => 'Sedang diunggah',
        self::PROCESSING => 'Diproses platform',
        self::PUBLISHED => 'Tayang',
        self::FAILED => 'Gagal',
        self::CANCELLED => 'Dibatalkan',
    ];

    protected $fillable = [
        'kind', 'format', 'platform', 'title', 'caption', 'images', 'scheduled_at', 'status', 'tiktok_settings',
        'external_id', 'remote_post_id', 'post_url', 'attempts', 'last_error', 'started_at', 'published_at',
        'ai_schedule_slot_id', 'live_notice_id', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'images' => 'array',
            'tiktok_settings' => 'array',
            'scheduled_at' => 'datetime',
            'started_at' => 'datetime',
            'published_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    /** @return BelongsTo<LiveNotice, $this> */
    public function notice(): BelongsTo
    {
        return $this->belongsTo(LiveNotice::class, 'live_notice_id');
    }

    /** @return BelongsTo<AiScheduleSlot, $this> */
    public function slot(): BelongsTo
    {
        return $this->belongsTo(AiScheduleSlot::class, 'ai_schedule_slot_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function label(): string
    {
        return SocialPost::PLATFORM_LABELS[$this->platform] ?? $this->platform;
    }

    public static function isVideoPath(string $path): bool
    {
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::VIDEO_EXTENSIONS, true);
    }

    public function hasVideo(): bool
    {
        foreach ($this->imagePaths() as $path) {
            if (self::isVideoPath($path)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    public function imagePaths(): array
    {
        return array_values(array_map('strval', (array) ($this->images ?? [])));
    }
}
