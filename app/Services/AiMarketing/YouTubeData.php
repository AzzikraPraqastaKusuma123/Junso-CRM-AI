<?php

namespace App\Services\AiMarketing;

use App\Services\CrmSettingsService;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * YouTube Data API v3 resmi untuk video publik siapa pun: judul, kanal, angka, dan komentar.
 * Kunci diisi Administrator di Setelan API. Tanpa kunci, Analisis Link tetap menonton videonya.
 */
final class YouTubeData
{
    private const BASE = 'https://www.googleapis.com/youtube/v3/';

    public function __construct(private readonly CrmSettingsService $settings) {}

    public function configured(): bool
    {
        return $this->key() !== '';
    }

    /**
     * @return array{title: string, description: string, channel: string, cover: ?string, views: int, likes: ?int, comments: ?int, duration_seconds: ?int}|null
     */
    public function video(string $id): ?array
    {
        if (! $this->configured()) {
            return null;
        }
        try {
            $res = Http::timeout(12)->acceptJson()->get(self::BASE.'videos', [
                'part' => 'snippet,statistics,contentDetails',
                'id' => $id,
                'key' => $this->key(),
            ]);
        } catch (Throwable) {
            return null;
        }
        $item = $res->successful() ? ($res->json('items.0') ?? null) : null;
        if (! is_array($item)) {
            return null;
        }
        $s = (array) ($item['snippet'] ?? []);
        $st = (array) ($item['statistics'] ?? []);
        $thumbs = (array) ($s['thumbnails'] ?? []);
        $cover = $thumbs['maxres']['url'] ?? $thumbs['high']['url'] ?? $thumbs['medium']['url'] ?? null;

        return [
            'title' => (string) ($s['title'] ?? ''),
            'description' => mb_substr((string) ($s['description'] ?? ''), 0, 1500),
            'channel' => (string) ($s['channelTitle'] ?? ''),
            'cover' => is_string($cover) ? $cover : null,
            'views' => (int) ($st['viewCount'] ?? 0),
            'likes' => isset($st['likeCount']) ? (int) $st['likeCount'] : null,
            'comments' => isset($st['commentCount']) ? (int) $st['commentCount'] : null,
            'duration_seconds' => $this->seconds((string) ($item['contentDetails']['duration'] ?? '')),
        ];
    }

    /**
     * Komentar teratas tanpa nama penulis.
     *
     * @return list<string>
     */
    public function comments(string $id, int $max = 40): array
    {
        if (! $this->configured()) {
            return [];
        }
        try {
            $res = Http::timeout(12)->acceptJson()->get(self::BASE.'commentThreads', [
                'part' => 'snippet',
                'videoId' => $id,
                'order' => 'relevance',
                'maxResults' => max(1, min(100, $max)),
                'textFormat' => 'plainText',
                'key' => $this->key(),
            ]);
        } catch (Throwable) {
            return [];
        }
        if (! $res->successful()) {
            return [];
        }

        return collect((array) $res->json('items'))
            ->map(fn ($i): string => trim((string) data_get($i, 'snippet.topLevelComment.snippet.textOriginal', '')))
            ->filter()
            ->map(fn (string $t): string => mb_substr($t, 0, 300))
            ->values()
            ->all();
    }

    private function key(): string
    {
        return trim((string) $this->settings->get('youtube_api_key'));
    }

    private function seconds(string $iso): ?int
    {
        if (preg_match('/^PT(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?$/', $iso, $m) !== 1) {
            return null;
        }

        return ((int) ($m[1] ?? 0)) * 3600 + ((int) ($m[2] ?? 0)) * 60 + (int) ($m[3] ?? 0);
    }
}
