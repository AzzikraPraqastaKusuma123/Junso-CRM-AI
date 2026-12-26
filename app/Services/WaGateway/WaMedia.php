<?php

namespace App\Services\WaGateway;

/**
 * Mengenali lampiran pesan WhatsApp dari webhook gerbang: foto, voice note, video, dokumen, dan stiker.
 * Nama data tiap gerbang bisa berbeda antar versi, jadi dibaca defensif.
 */
class WaMedia
{
    public const IMAGE = 'image';

    public const AUDIO = 'audio';

    public const VIDEO = 'video';

    public const DOCUMENT = 'document';

    public const STICKER = 'sticker';

    private const LABEL = [
        self::IMAGE => 'Foto',
        self::AUDIO => 'Voice note',
        self::VIDEO => 'Video',
        self::DOCUMENT => 'Dokumen',
        self::STICKER => 'Stiker',
    ];

    /** @param  array<string, mixed>  $payload */
    public static function fromFonnte(array $payload): ?string
    {
        $type = self::normalize((string) ($payload['type'] ?? $payload['messageType'] ?? ''));
        if ($type !== null) {
            return $type;
        }

        $url = trim((string) ($payload['url'] ?? ''));
        $file = trim((string) ($payload['filename'] ?? ''));
        $ext = strtolower(trim((string) ($payload['extension'] ?? ''), ". \t"));
        if ($ext === '' && $file !== '') {
            $ext = strtolower((string) pathinfo($file, PATHINFO_EXTENSION));
        }
        if ($ext === '' && $url !== '') {
            $ext = strtolower((string) pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        }
        if ($url === '' && $file === '' && $ext === '') {
            return null;
        }

        return self::fromExtension($ext);
    }

    /** @param  array<string, mixed>  $payload */
    public static function fromWablas(array $payload): ?string
    {
        $type = self::normalize((string) ($payload['messageType'] ?? $payload['type'] ?? ''));
        if ($type !== null) {
            return $type;
        }

        $file = trim((string) ($payload['file'] ?? $payload['url'] ?? ''));
        if ($file === '') {
            return null;
        }

        return self::fromExtension(strtolower((string) pathinfo((string) parse_url($file, PHP_URL_PATH), PATHINFO_EXTENSION)));
    }

    /** Isi pesan yang disimpan: penanda lampiran ditambah keterangan foto bila ada. */
    public static function body(?string $media, string $caption): string
    {
        if ($media === null) {
            return $caption;
        }

        $label = '['.self::LABEL[$media].']';

        return $caption !== '' ? $label.' '.$caption : $label;
    }

    public static function label(string $media): string
    {
        return self::LABEL[$media] ?? 'Lampiran';
    }

    private static function normalize(string $type): ?string
    {
        return match (strtolower(trim($type))) {
            'image', 'imagemessage', 'photo', 'gambar' => self::IMAGE,
            'audio', 'audiomessage', 'ptt', 'voice', 'vn' => self::AUDIO,
            'video', 'videomessage' => self::VIDEO,
            'document', 'documentmessage', 'file' => self::DOCUMENT,
            'sticker', 'stickermessage' => self::STICKER,
            default => null,
        };
    }

    private static function fromExtension(string $ext): string
    {
        return match (true) {
            $ext === 'webp' => self::STICKER,
            in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'heic'], true) => self::IMAGE,
            in_array($ext, ['ogg', 'opus', 'mp3', 'm4a', 'aac', 'wav', 'amr'], true) => self::AUDIO,
            in_array($ext, ['mp4', '3gp', 'mov', 'mkv', 'webm'], true) => self::VIDEO,
            default => self::DOCUMENT,
        };
    }
}
