<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Satu link video yang dibedah AI di tab Analisis Link AI Marketing.
 *
 * @property int $id
 * @property int $user_id
 * @property string $url
 * @property string|null $canonical_url
 * @property string $platform
 * @property string $ownership
 * @property int|null $content_post_id
 * @property string|null $mode
 * @property string $status
 * @property string|null $title
 * @property string|null $author
 * @property string|null $cover_url
 * @property array<string, mixed>|null $metrics
 * @property string|null $video_path
 * @property string|null $video_mime
 * @property string|null $gemini_file_name
 * @property string|null $gemini_file_uri
 * @property Carbon|null $gemini_file_expires_at
 * @property array<string, mixed>|null $result
 * @property list<array{phrase: string, level: string, reason: string}>|null $claims
 * @property string|null $error
 * @property int $tokens
 * @property string|null $model
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 */
class ContentLinkAnalysis extends Model
{
    public const QUEUED = 'antre';

    public const PROCESSING = 'proses';

    public const DONE = 'selesai';

    public const FAILED = 'gagal';

    /** Link tidak bisa dibaca sama sekali: tim perlu mengunggah rekaman layar. */
    public const NEEDS_RECORDING = 'perlu_rekaman';

    /** AI menonton video penuh. */
    public const MODE_VIDEO = 'video';

    /** AI hanya melihat gambar sampul dan caption. */
    public const MODE_COVER = 'sampul';

    /** AI hanya membaca caption dan angka. */
    public const MODE_TEXT = 'teks';

    public const OWN = 'junso';

    public const EXTERNAL = 'luar';

    protected $fillable = [
        'user_id', 'url', 'canonical_url', 'platform', 'ownership', 'content_post_id', 'content_planner_item_id', 'auto', 'mode', 'status',
        'title', 'author', 'cover_url', 'metrics', 'video_path', 'video_mime', 'gemini_file_name',
        'gemini_file_uri', 'gemini_file_expires_at', 'result', 'claims', 'error', 'tokens', 'model', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'metrics' => 'array',
            'result' => 'array',
            'claims' => 'array',
            'tokens' => 'integer',
            'auto' => 'boolean',
            'gemini_file_expires_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<ContentPlannerItem, $this> */
    public function plannerItem(): BelongsTo
    {
        return $this->belongsTo(ContentPlannerItem::class, 'content_planner_item_id');
    }

    /** @return BelongsTo<ContentPost, $this> */
    public function post(): BelongsTo
    {
        return $this->belongsTo(ContentPost::class, 'content_post_id');
    }

    public function isPending(): bool
    {
        return in_array($this->status, [self::QUEUED, self::PROCESSING], true);
    }
}
