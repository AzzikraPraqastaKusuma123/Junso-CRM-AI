<?php

namespace App\Services\AiMarketing;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Mengenali link video: platform, ID video, dan bentuk bakunya.
 * Link pendek seperti vt.tiktok.com atau fb.watch dibuka hanya ke domain platform itu sendiri,
 * jadi server tidak pernah diarahkan ke alamat lain.
 */
final class LinkInspector
{
    public const PLATFORMS = [
        'tiktok' => 'TikTok',
        'instagram' => 'Instagram',
        'facebook' => 'Facebook',
        'youtube' => 'YouTube',
        'shopee' => 'Shopee Video',
        'threads' => 'Threads',
    ];

    /** @var array<string, list<string>> domain per platform, termasuk subdomain */
    private const DOMAINS = [
        'tiktok' => ['tiktok.com'],
        'instagram' => ['instagram.com', 'instagr.am'],
        'facebook' => ['facebook.com', 'fb.watch', 'fb.com'],
        'youtube' => ['youtube.com', 'youtu.be'],
        'shopee' => ['shopee.co.id', 'shp.ee'],
        'threads' => ['threads.net', 'threads.com'],
    ];

    /**
     * @return array{platform: string, id: ?string, canonical: string, short: bool, user?: string}|null null bila bukan link platform yang dikenal
     */
    public function detect(string $url): ?array
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return null;
        }
        $host = $this->host((string) ($parts['host'] ?? ''));
        $platform = $this->platformForHost($host);
        if ($platform === null) {
            return null;
        }
        $path = (string) ($parts['path'] ?? '/');
        parse_str((string) ($parts['query'] ?? ''), $query);

        return match ($platform) {
            'youtube' => $this->youtube($host, $path, $query, $url),
            'tiktok' => $this->tiktok($host, $path, $url),
            'instagram' => $this->instagram($path, $url),
            'facebook' => $this->facebook($host, $path, $query, $url),
            'threads' => $this->threads($path, $url),
            default => $this->shopee($host, $url),
        };
    }

    /**
     * Buka link pendek sampai ketemu link asli, maksimal 5 langkah, tetap di domain platform yang sama.
     *
     * @return array{platform: string, id: ?string, canonical: string, short: bool}|null
     */
    public function resolve(string $url): ?array
    {
        $found = $this->detect($url);
        if ($found === null || ! $found['short']) {
            return $found;
        }

        $current = $url;
        for ($hop = 0; $hop < 5; $hop++) {
            try {
                $res = Http::withoutRedirecting()->timeout(8)
                    ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; JunsoCRM/1.0)'])
                    ->get($current);
            } catch (Throwable) {
                return $found;
            }
            $location = trim((string) $res->header('Location'));
            if ($location === '' || $res->status() < 300 || $res->status() >= 400) {
                break;
            }
            if (str_starts_with($location, '/')) {
                $base = parse_url($current);
                $location = ($base['scheme'] ?? 'https').'://'.($base['host'] ?? '').$location;
            }
            $next = $this->detect($location);
            if ($next === null || $next['platform'] !== $found['platform']) {
                break;
            }
            $current = $location;
            if (! $next['short']) {
                return $next;
            }
        }

        return $found;
    }

    /** Domain resmi platform, dipakai untuk membatasi alamat yang boleh dibuka server. */
    public function isPlatformHost(string $url, ?string $platform = null): bool
    {
        $found = $this->platformForHost($this->host((string) parse_url($url, PHP_URL_HOST)));

        return $found !== null && ($platform === null || $found === $platform);
    }

    public static function label(string $platform): string
    {
        return self::PLATFORMS[$platform] ?? 'Lainnya';
    }

    private function host(string $host): string
    {
        $host = strtolower(trim($host, '.'));
        foreach (['www.', 'm.', 'mobile.', 'web.'] as $prefix) {
            if (str_starts_with($host, $prefix)) {
                $host = substr($host, strlen($prefix));
            }
        }

        return $host;
    }

    private function platformForHost(string $host): ?string
    {
        foreach (self::DOMAINS as $platform => $domains) {
            foreach ($domains as $domain) {
                if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                    return $platform;
                }
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $query */
    private function youtube(string $host, string $path, array $query, string $url): array
    {
        $id = null;
        if ($host === 'youtu.be') {
            $id = trim($path, '/');
        } elseif (preg_match('#^/(shorts|live|embed)/([^/?]+)#', $path, $m) === 1) {
            $id = $m[2];
        } elseif (isset($query['v']) && is_string($query['v'])) {
            $id = $query['v'];
        }
        $id = is_string($id) && preg_match('/^[A-Za-z0-9_-]{11}$/', $id) === 1 ? $id : null;

        return [
            'platform' => 'youtube',
            'id' => $id,
            'canonical' => $id !== null ? 'https://www.youtube.com/watch?v='.$id : $url,
            'short' => false,
        ];
    }

    private function tiktok(string $host, string $path, string $url): array
    {
        if (preg_match('#/@([^/]+)/(video|photo)/(\d{6,25})#', $path, $m) === 1) {
            return ['platform' => 'tiktok', 'id' => $m[3], 'canonical' => "https://www.tiktok.com/@{$m[1]}/{$m[2]}/{$m[3]}", 'short' => false];
        }
        $short = in_array($host, ['vt.tiktok.com', 'vm.tiktok.com'], true) || str_starts_with($path, '/t/');

        return ['platform' => 'tiktok', 'id' => null, 'canonical' => $url, 'short' => $short];
    }

    private function instagram(string $path, string $url): array
    {
        if (preg_match('#^/(?:([A-Za-z0-9._]{1,30})/)?(reel|reels|p|tv)/([A-Za-z0-9_-]{5,40})#', $path, $m) === 1) {
            $kind = $m[2] === 'reels' ? 'reel' : $m[2];
            $found = ['platform' => 'instagram', 'id' => $m[3], 'canonical' => "https://www.instagram.com/{$kind}/{$m[3]}/", 'short' => false];
            if ($m[1] !== '') {
                $found['user'] = $m[1];
            }

            return $found;
        }

        return ['platform' => 'instagram', 'id' => null, 'canonical' => $url, 'short' => false];
    }

    /** @param  array<string, mixed>  $query */
    private function facebook(string $host, string $path, array $query, string $url): array
    {
        $id = null;
        if (preg_match('#/(?:reel|videos)/(\d{5,25})#', $path, $m) === 1) {
            $id = $m[1];
        } elseif (isset($query['v']) && is_string($query['v']) && ctype_digit($query['v'])) {
            $id = $query['v'];
        }
        if ($id !== null) {
            return ['platform' => 'facebook', 'id' => $id, 'canonical' => 'https://www.facebook.com/watch/?v='.$id, 'short' => false];
        }
        $short = $host === 'fb.watch' || str_starts_with($path, '/share/');

        return ['platform' => 'facebook', 'id' => null, 'canonical' => $url, 'short' => $short];
    }

    private function threads(string $path, string $url): array
    {
        if (preg_match('#/@([^/]+)/post/([A-Za-z0-9_-]{5,40})#', $path, $m) === 1) {
            return ['platform' => 'threads', 'id' => $m[2], 'canonical' => "https://www.threads.net/@{$m[1]}/post/{$m[2]}", 'short' => false];
        }

        return ['platform' => 'threads', 'id' => null, 'canonical' => $url, 'short' => false];
    }

    private function shopee(string $host, string $url): array
    {
        $short = in_array($host, ['shp.ee', 'id.shp.ee', 's.shopee.co.id'], true);

        return ['platform' => 'shopee', 'id' => null, 'canonical' => strtok($url, '#') ?: $url, 'short' => $short];
    }
}
