<?php

namespace App\Services\AiMarketing;

use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Membaca halaman publik video akun lain seperti yang dilihat browser: caption, angka, sampul,
 * dan file video bila tersedia. Dipakai hanya untuk platform yang tidak punya API resmi.
 * Bisa berhenti bekerja kapan saja bila platform mengubah halamannya atau memblokir server,
 * jadi semua pemanggil wajib punya cadangan.
 */
final class PublicPageReader
{
    private const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

    private const MAX_PAGE_BYTES = 6 * 1024 * 1024;

    public function __construct(private readonly LinkInspector $links) {}

    /**
     * @return array{data: array<string, mixed>, jar: CookieJar}|null
     */
    public function tiktok(string $canonical): ?array
    {
        if (! $this->links->isPlatformHost($canonical, 'tiktok')) {
            return null;
        }
        $jar = new CookieJar;
        $html = $this->page($canonical, $jar);
        if ($html === null || preg_match('#<script id="__UNIVERSAL_DATA_FOR_REHYDRATION__"[^>]*>(.*?)</script>#s', $html, $m) !== 1) {
            return null;
        }
        $json = json_decode($m[1], true);
        $it = is_array($json) ? ($json['__DEFAULT_SCOPE__']['webapp.video-detail']['itemInfo']['itemStruct'] ?? null) : null;
        if (! is_array($it)) {
            return null;
        }
        $stats = (array) ($it['statsV2'] ?? $it['stats'] ?? []);
        $video = (array) ($it['video'] ?? []);
        $music = (array) ($it['music'] ?? []);
        $tags = collect((array) ($it['textExtra'] ?? []))->pluck('hashtagName')->filter()->values()->all();

        return [
            'data' => [
                'caption' => (string) ($it['desc'] ?? ''),
                'author' => '@'.ltrim((string) data_get($it, 'author.uniqueId', ''), '@'),
                'followers' => $this->int(data_get($it, 'authorStatsV2.followerCount', data_get($it, 'authorStats.followerCount'))),
                'views' => $this->int($stats['playCount'] ?? null),
                'likes' => $this->int($stats['diggCount'] ?? null),
                'comments' => $this->int($stats['commentCount'] ?? null),
                'shares' => $this->int($stats['shareCount'] ?? null),
                'saves' => $this->int($stats['collectCount'] ?? null),
                'duration_seconds' => $this->int($video['duration'] ?? null),
                'music' => trim(((string) ($music['title'] ?? '')).' · '.((string) ($music['authorName'] ?? '')), ' ·'),
                'hashtags' => array_slice($tags, 0, 15),
                'posted_at' => isset($it['createTime']) ? date(DATE_ATOM, (int) $it['createTime']) : null,
                'cover' => $this->str($video['cover'] ?? $video['originCover'] ?? null),
                'video_url' => $this->str($video['playAddr'] ?? $video['downloadAddr'] ?? null),
            ],
            'jar' => $jar,
        ];
    }

    /**
     * Komentar teratas video TikTok, tanpa nama penulis. Kosong bila TikTok menolak.
     *
     * @return list<string>
     */
    public function tiktokComments(string $videoId, string $referer, CookieJar $jar, int $max = 30): array
    {
        if (! ctype_digit($videoId)) {
            return [];
        }
        try {
            $res = Http::timeout(12)
                ->withOptions(['cookies' => $jar])
                ->withHeaders(['User-Agent' => self::UA, 'Referer' => $referer, 'Accept' => 'application/json'])
                ->get('https://www.tiktok.com/api/comment/list/', ['aweme_id' => $videoId, 'count' => $max, 'cursor' => 0]);
        } catch (Throwable) {
            return [];
        }
        $list = $res->successful() ? (array) ($res->json('comments') ?? []) : [];

        return collect($list)
            ->map(fn ($c): string => mb_substr(trim((string) data_get($c, 'text', '')), 0, 300))
            ->filter()
            ->take($max)
            ->values()
            ->all();
    }

    /**
     * Data Open Graph halaman publik: judul, deskripsi, gambar, video. Instagram juga menuliskan
     * jumlah suka, komentar, dan nama akun di deskripsinya.
     *
     * @return array{title: ?string, description: ?string, image: ?string, video: ?string, author: ?string, likes: ?int, comments: ?int, caption: ?string}|null
     */
    public function openGraph(string $url, string $platform): ?array
    {
        if (! $this->links->isPlatformHost($url, $platform)) {
            return null;
        }
        $html = $this->page($url, new CookieJar);
        if ($html === null) {
            return null;
        }
        $meta = [];
        if (preg_match_all('#<meta\s+[^>]*>#i', $html, $tags) > 0) {
            foreach ($tags[0] as $tag) {
                $key = preg_match('#(?:property|name)\s*=\s*"([^"]+)"#i', $tag, $k) === 1 ? strtolower($k[1]) : null;
                $val = preg_match('#content\s*=\s*"([^"]*)"#i', $tag, $v) === 1 ? html_entity_decode($v[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
                if ($key !== null && $val !== null && ! isset($meta[$key])) {
                    $meta[$key] = trim($val);
                }
            }
        }
        $desc = $meta['og:description'] ?? $meta['description'] ?? null;
        $out = [
            'title' => $meta['og:title'] ?? null,
            'description' => $desc,
            'image' => $this->https($meta['og:image'] ?? null),
            'video' => $this->https($meta['og:video:secure_url'] ?? $meta['og:video'] ?? null),
            'author' => null,
            'likes' => null,
            'comments' => null,
            'caption' => $desc,
        ];

        // Contoh: "1,234 likes, 56 comments - namaakun on December 1, 2026: "caption"".
        if ($desc !== null && preg_match('/^([\d.,]+\s*[KMJjtrb]*)\s+(?:likes?|suka)\s*,\s*([\d.,]+\s*[KMJjtrb]*)\s+(?:comments?|komentar)\s*-\s*([A-Za-z0-9._]+)\b(.*)$/su', $desc, $m) === 1) {
            $out['likes'] = $this->count($m[1]);
            $out['comments'] = $this->count($m[2]);
            $out['author'] = '@'.$m[3];
            $out['caption'] = preg_match('/:\s*["“](.*)["”]\.?\s*$/su', $m[4], $c) === 1 ? trim($c[1]) : $desc;
        }

        if ($out['title'] === null && $out['description'] === null && $out['image'] === null) {
            return null;
        }

        return $out;
    }

    /**
     * Unduh file video publik ke disk dengan batas ukuran. File dihapus pemanggil setelah dianalisis.
     */
    public function download(string $url, string $fullPath, int $cap, ?CookieJar $jar = null, ?string $referer = null): void
    {
        $pin = $this->https($url) !== null ? $this->pin($url) : null;
        if ($pin === null) {
            throw new RuntimeException('Alamat video tidak aman.');
        }
        $res = Http::timeout(120)
            ->withOptions(['stream' => true, 'allow_redirects' => $this->redirectGuard(), ...$pin, ...($jar !== null ? ['cookies' => $jar] : [])])
            ->withHeaders(array_filter(['User-Agent' => self::UA, 'Referer' => $referer]))
            ->get($url);
        if ($res->failed()) {
            throw new RuntimeException('File video tidak bisa diambil.');
        }
        $body = $res->toPsrResponse()->getBody();
        $out = fopen($fullPath, 'wb');
        if ($out === false) {
            throw new RuntimeException('Gagal menyimpan video di server.');
        }
        $written = 0;
        try {
            while (! $body->eof()) {
                $chunk = $body->read(1024 * 1024);
                $written += strlen($chunk);
                if ($written > $cap) {
                    throw new RuntimeException('Video lebih dari 200 MB.');
                }
                fwrite($out, $chunk);
            }
        } finally {
            fclose($out);
            if ($written === 0 || $written > $cap) {
                @unlink($fullPath);
            }
        }
        if ($written === 0) {
            throw new RuntimeException('File video kosong.');
        }
    }

    public function publicHost(string $url): bool
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        if ($host === '' || app()->runningUnitTests()) {
            return $host !== '';
        }
        $ip = gethostbyname($host);

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * Setiap pengalihan alamat dicek lagi: hanya https dan hanya server publik, maksimal 5 kali.
     * Tanpa ini, halaman atau file video bisa mengalihkan server CRM ke alamat jaringan dalam.
     *
     * @return array<string, mixed>
     */
    private function redirectGuard(): array
    {
        return [
            'max' => 5,
            'protocols' => ['https'],
            'track_redirects' => true,
            'on_redirect' => function ($request, $response, $uri): void {
                if (! str_starts_with((string) $uri, 'https://') || ! $this->publicHost((string) $uri)) {
                    throw new RuntimeException('Alamat pengalihan tidak aman.');
                }
            },
        ];
    }

    /**
     * Alamat server dicek sekali lalu dikunci ke koneksi, supaya nama domain tidak bisa berganti
     * ke alamat jaringan dalam di antara pengecekan dan pengambilan. Null berarti tidak aman.
     *
     * @return array<string, mixed>|null
     */
    private function pin(string $url): ?array
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        if ($host === '') {
            return null;
        }
        if (app()->runningUnitTests() || ! defined('CURLOPT_RESOLVE')) {
            return $this->publicHost($url) ? [] : null;
        }
        $ip = gethostbyname($host);
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return null;
        }
        $port = (int) (parse_url($url, PHP_URL_PORT) ?: 443);

        return ['curl' => [CURLOPT_RESOLVE => [$host.':'.$port.':'.$ip]]];
    }

    private function page(string $url, CookieJar $jar): ?string
    {
        // Link yang ditempel dengan http:// dibaca lewat https, platform besar semuanya melayani https.
        $url = preg_replace('#^http://#i', 'https://', $url) ?? $url;
        $pin = $this->https($url) !== null ? $this->pin($url) : null;
        if ($pin === null) {
            return null;
        }
        try {
            $res = Http::timeout(15)
                ->withOptions(['cookies' => $jar, 'allow_redirects' => $this->redirectGuard(), ...$pin])
                ->withHeaders(['User-Agent' => self::UA, 'Accept-Language' => 'id-ID,id;q=0.9,en;q=0.8', 'Accept' => 'text/html'])
                ->get($url);
        } catch (Throwable) {
            return null;
        }
        $body = $res->body();
        if (! $res->successful() || $body === '' || strlen($body) > self::MAX_PAGE_BYTES) {
            return null;
        }
        // Halaman login berarti konten tidak terbuka untuk umum.
        $final = (string) ($res->effectiveUri() ?? $url);
        if (str_contains($final, '/login') || str_contains($final, 'accounts/login')) {
            return null;
        }

        return $body;
    }

    private function count(string $raw): ?int
    {
        $raw = strtolower(trim($raw));
        $mult = 1;
        if (preg_match('/(k|rb)$/', $raw) === 1) {
            $mult = 1000;
        } elseif (preg_match('/(m|jt)$/', $raw) === 1) {
            $mult = 1_000_000;
        }
        $num = preg_replace('/[^\d.,]/', '', $raw) ?? '';
        if ($mult > 1) {
            $num = str_replace(',', '.', $num);

            return (int) round((float) $num * $mult);
        }
        $num = str_replace([',', '.'], '', $num);

        return $num !== '' ? (int) $num : null;
    }

    private function int(mixed $v): ?int
    {
        return is_numeric($v) ? (int) $v : null;
    }

    private function str(mixed $v): ?string
    {
        return is_string($v) && $v !== '' ? $v : null;
    }

    private function https(?string $url): ?string
    {
        return is_string($url) && str_starts_with($url, 'https://') ? $url : null;
    }
}
