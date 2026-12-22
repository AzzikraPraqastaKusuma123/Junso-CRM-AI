<?php

namespace App\Services\Social;

use App\Models\SocialPost;

/**
 * Aturan format Upload Konten per platform, dari dokumentasi resmi Meta dan TikTok.
 * Dipakai dua kali: di layar agar tim langsung tahu sebelum menyimpan, dan di server sebelum draf dibuat.
 * Batas durasi akun TikTok yang sebenarnya dibaca lagi dari TikTok saat disetujui.
 */
class UploadRules
{
    public const VIDEO = 'video';

    public const FOTO = 'foto';

    public const CAROUSEL = 'carousel';

    public const CAMPURAN = 'campuran';

    public const TEKS = 'teks';

    public const KINDS = [self::VIDEO, self::FOTO, self::CAROUSEL, self::CAMPURAN, self::TEKS];

    public const KIND_LABELS = [
        self::VIDEO => 'Video',
        self::FOTO => 'Foto',
        self::CAROUSEL => 'Carousel foto',
        self::CAMPURAN => 'Carousel foto dan video',
        self::TEKS => 'Teks saja',
    ];

    public const VIDEO_MAX_MB = 200;

    public const IMAGE_MAX_MB = 8;

    public const CAROUSEL_MIN = 2;

    public const CAROUSEL_MAX = 10;

    /** Format yang bisa dipilih per jenis upload dan platform. Format pertama adalah bawaan. */
    public const FORMATS = [
        self::VIDEO => [
            SocialPost::FACEBOOK => ['reels', 'story'],
            SocialPost::INSTAGRAM => ['reels', 'story'],
            SocialPost::THREADS => ['feed'],
            SocialPost::TIKTOK => ['langsung', 'draf'],
        ],
        self::FOTO => [
            SocialPost::FACEBOOK => ['feed', 'story'],
            SocialPost::INSTAGRAM => ['feed', 'story'],
            SocialPost::THREADS => ['feed'],
            SocialPost::TIKTOK => ['langsung', 'draf'],
        ],
        self::CAROUSEL => [
            SocialPost::FACEBOOK => ['feed'],
            SocialPost::INSTAGRAM => ['feed'],
            SocialPost::THREADS => ['feed'],
            SocialPost::TIKTOK => ['langsung', 'draf'],
        ],
        self::CAMPURAN => [
            SocialPost::INSTAGRAM => ['feed'],
            SocialPost::THREADS => ['feed'],
        ],
        self::TEKS => [
            SocialPost::FACEBOOK => ['feed'],
            SocialPost::THREADS => ['feed'],
        ],
    ];

    public const FORMAT_LABELS = [
        'reels' => 'Reels',
        'feed' => 'Feed',
        'story' => 'Story',
        'langsung' => 'Posting langsung',
        'draf' => 'Kirim ke draf',
    ];

    /** Format yang bisa diberi komentar pertama setelah tayang. */
    public const COMMENT_FORMATS = ['reels', 'feed'];

    public const COMMENT_PLATFORMS = [SocialPost::INSTAGRAM, SocialPost::FACEBOOK];

    public const COMMENT_MAX = 2200;

    /**
     * Batas video per platform dan format. min dan max dalam detik.
     * min_short dan min_long dalam piksel, max_width dalam piksel.
     */
    public const VIDEO_LIMITS = [
        'facebook.reels' => ['min' => 3, 'max' => 90, 'min_short' => 540, 'min_long' => 960, 'vertical' => true],
        'facebook.story' => ['min' => 3, 'max' => 60, 'min_short' => 540, 'min_long' => 960, 'vertical' => true],
        'instagram.reels' => ['min' => 3, 'max' => 900, 'max_width' => 1920, 'vertical' => true],
        'instagram.story' => ['min' => 3, 'max' => 60, 'max_width' => 1920, 'max_mb' => 100, 'vertical' => true],
        'instagram.feed' => ['min' => 3, 'max' => 60, 'max_width' => 1920],
        'threads.feed' => ['min' => 1, 'max' => 300, 'max_width' => 1920],
        'tiktok.langsung' => ['min' => 3, 'max' => 600, 'vertical' => true],
        'tiktok.draf' => ['min' => 3, 'max' => 600, 'vertical' => true],
    ];

    public const TEXT_MAX = [
        SocialPost::FACEBOOK => 5000,
        SocialPost::THREADS => 500,
    ];

    /** @return list<string> */
    public static function formatsFor(string $kind, string $platform): array
    {
        return self::FORMATS[$kind][$platform] ?? [];
    }

    public static function defaultFormat(string $kind, string $platform): ?string
    {
        return self::formatsFor($kind, $platform)[0] ?? null;
    }

    public static function formatLabel(?string $format, string $platform = ''): string
    {
        if ($format === 'feed' && $platform === SocialPost::THREADS) {
            return 'Postingan';
        }

        return self::FORMAT_LABELS[$format ?? ''] ?? 'Postingan';
    }

    public static function canComment(string $platform, ?string $format): bool
    {
        return in_array($platform, self::COMMENT_PLATFORMS, true) && in_array($format ?? '', self::COMMENT_FORMATS, true);
    }

    /**
     * Masalah format untuk satu platform. level error menghentikan penyimpanan; warning hanya peringatan.
     *
     * @param  list<array{type: string, duration?: float|int|null, width?: int|null, height?: int|null, size?: int|null}>  $media
     * @return list<array{level: 'error'|'warning', text: string}>
     */
    public static function problems(string $kind, string $platform, string $format, array $media): array
    {
        $label = SocialPost::PLATFORM_LABELS[$platform] ?? $platform;
        $out = [];
        if (! in_array($format, self::formatsFor($kind, $platform), true)) {
            return [['level' => 'error', 'text' => $label.' tidak menerima '.strtolower(self::KIND_LABELS[$kind] ?? $kind).' sebagai '.self::formatLabel($format, $platform).'.']];
        }

        $videos = array_values(array_filter($media, fn (array $m): bool => ($m['type'] ?? '') === 'video'));
        $images = array_values(array_filter($media, fn (array $m): bool => ($m['type'] ?? '') === 'image'));
        $count = count($media);

        $needed = match ($kind) {
            self::VIDEO => count($videos) === 1 && $count === 1 ? null : 'Unggah satu video.',
            self::FOTO => count($images) === 1 && $count === 1 ? null : 'Unggah satu foto.',
            self::CAROUSEL => $videos === [] && $count >= self::CAROUSEL_MIN && $count <= self::CAROUSEL_MAX ? null : 'Carousel foto butuh 2 sampai 10 foto.',
            self::CAMPURAN => $videos !== [] && $count >= self::CAROUSEL_MIN && $count <= self::CAROUSEL_MAX ? null : 'Carousel campuran butuh 2 sampai 10 media dengan minimal satu video.',
            default => $count === 0 ? null : 'Postingan teks saja tidak memakai foto atau video.',
        };
        if ($needed !== null) {
            $out[] = ['level' => 'error', 'text' => $needed];
        }

        $limits = self::VIDEO_LIMITS[$platform.'.'.$format] ?? null;
        foreach ($videos as $i => $video) {
            $name = count($videos) > 1 ? 'Video '.($i + 1) : 'Video';
            $out = array_merge($out, self::videoProblems($label, self::formatLabel($format, $platform), $name, $video, $limits));
        }

        return $out;
    }

    /**
     * @param  array{duration?: float|int|null, width?: int|null, height?: int|null, size?: int|null}  $video
     * @param  array<string, int|bool>|null  $limits
     * @return list<array{level: 'error'|'warning', text: string}>
     */
    private static function videoProblems(string $label, string $formatLabel, string $name, array $video, ?array $limits): array
    {
        $out = [];
        $size = (int) ($video['size'] ?? 0);
        $maxMb = (int) ($limits['max_mb'] ?? self::VIDEO_MAX_MB);
        if ($size > $maxMb * 1024 * 1024) {
            $out[] = ['level' => 'error', 'text' => "{$name} ".self::mb($size)." MB. {$formatLabel} {$label} maksimal {$maxMb} MB."];
        }
        if ($limits === null) {
            return $out;
        }

        $duration = isset($video['duration']) && $video['duration'] !== null ? (float) $video['duration'] : null;
        if ($duration === null) {
            $out[] = ['level' => 'warning', 'text' => "Durasi {$name} tidak terbaca. Dicek lagi saat posting."];
        } elseif ($duration < $limits['min'] || $duration > $limits['max']) {
            $out[] = ['level' => 'error', 'text' => "{$name} ".self::seconds($duration).". {$formatLabel} {$label} hanya untuk ".self::seconds($limits['min']).' sampai '.self::seconds($limits['max']).'.'];
        }

        $w = (int) ($video['width'] ?? 0);
        $h = (int) ($video['height'] ?? 0);
        if ($w > 0 && $h > 0) {
            if (isset($limits['max_width']) && $w > $limits['max_width']) {
                $out[] = ['level' => 'error', 'text' => "Lebar {$name} {$w} piksel. {$formatLabel} {$label} maksimal {$limits['max_width']} piksel."];
            }
            if (isset($limits['min_short']) && (min($w, $h) < $limits['min_short'] || max($w, $h) < $limits['min_long'])) {
                $out[] = ['level' => 'error', 'text' => "Resolusi {$name} {$w}x{$h}. {$formatLabel} {$label} minimal {$limits['min_short']}x{$limits['min_long']}."];
            }
            if (($limits['vertical'] ?? false) && $w >= $h) {
                $out[] = ['level' => 'warning', 'text' => "{$name} tidak tegak 9:16, jadi akan tampil dengan bingkai di {$label}."];
            }
        }

        return $out;
    }

    /** Semua aturan untuk layar. @return array<string, mixed> */
    public static function forClient(): array
    {
        return [
            'kinds' => array_map(fn (string $k): array => ['key' => $k, 'label' => self::KIND_LABELS[$k]], self::KINDS),
            'formats' => self::FORMATS,
            'format_labels' => self::FORMAT_LABELS,
            'video_limits' => self::VIDEO_LIMITS,
            'video_max_mb' => self::VIDEO_MAX_MB,
            'image_max_mb' => self::IMAGE_MAX_MB,
            'carousel_min' => self::CAROUSEL_MIN,
            'carousel_max' => self::CAROUSEL_MAX,
            'text_max' => self::TEXT_MAX,
            'comment_max' => self::COMMENT_MAX,
            'comment_formats' => self::COMMENT_FORMATS,
            'comment_platforms' => self::COMMENT_PLATFORMS,
        ];
    }

    private static function seconds(float|int $s): string
    {
        $s = (int) round($s);

        return $s >= 60 ? intdiv($s, 60).' menit'.($s % 60 > 0 ? ' '.($s % 60).' detik' : '') : $s.' detik';
    }

    private static function mb(int $bytes): string
    {
        return number_format($bytes / 1048576, 0, ',', '.');
    }
}
