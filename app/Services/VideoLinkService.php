<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Membuka link pendek video (vt.tiktok.com, vm.tiktok.com, tiktok.com/t/...)
 * menjadi link lengkap supaya videonya bisa diputar langsung di chat NOT.
 *
 * Demi keamanan hanya host pendek TikTok yang dibuka, dan hasilnya hanya
 * diterima bila tetap mengarah ke tiktok.com. Link lain tidak disentuh.
 */
class VideoLinkService
{
    private const SHORT_LINK = '~https?://(?:vt\.tiktok\.com|vm\.tiktok\.com|(?:www\.)?tiktok\.com/t)/[A-Za-z0-9_\-]+/?~i';

    private const MAX_LINKS = 3;

    private const MAX_HOPS = 4;

    public function expandShortLinks(string $text): string
    {
        if (! preg_match_all(self::SHORT_LINK, $text, $matches)) {
            return $text;
        }

        $links = array_slice(array_unique($matches[0]), 0, self::MAX_LINKS);
        foreach ($links as $short) {
            $full = $this->resolve($short);
            if ($full !== null && $full !== $short) {
                $text = str_replace($short, $full, $text);
            }
        }

        return $text;
    }

    private function resolve(string $url): ?string
    {
        return Cache::remember('video-link:'.sha1($url), now()->addDays(7), function () use ($url): ?string {
            $current = $url;
            try {
                for ($hop = 0; $hop < self::MAX_HOPS; $hop++) {
                    $response = Http::withoutRedirecting()
                        ->timeout(5)
                        ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; JunsoCRM/1.0)'])
                        ->get($current);

                    $location = $response->header('Location');
                    if (! $response->redirect() || $location === '') {
                        break;
                    }
                    if (str_starts_with($location, '/')) {
                        $location = 'https://www.tiktok.com'.$location;
                    }
                    if (! $this->isTikTok($location)) {
                        return null;
                    }
                    $current = $location;
                    // Sudah alamat lengkap: berhenti, halaman videonya tidak perlu diambil.
                    if (preg_match(self::SHORT_LINK, $current) !== 1) {
                        break;
                    }
                }
            } catch (Throwable) {
                return null;
            }

            if ($current === $url || ! $this->isTikTok($current)) {
                return null;
            }

            // Buang parameter pelacakan supaya link di chat tetap pendek dan rapi.
            return strtok($current, '?') ?: $current;
        });
    }

    private function isTikTok(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return parse_url($url, PHP_URL_SCHEME) === 'https'
            && ($host === 'tiktok.com' || str_ends_with($host, '.tiktok.com'));
    }
}
