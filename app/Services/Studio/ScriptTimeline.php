<?php

namespace App\Services\Studio;

use Illuminate\Support\Str;

/**
 * Mengubah skrip Tim AI Marketing, atau skrip yang ditulis Claude lewat connector, menjadi video animasi siap edit.
 * Murni aturan tetap, tanpa memanggil AI, jadi tidak memakai token sama sekali.
 *
 * Tiap adegan mendapat latar warna bergerak dengan transisi, foto produk yang terus bergerak,
 * judul adegan dan subtitle naskah yang muncul kata demi kata, lalu kartu ajakan di akhir.
 * Hook di adegan pertama tampil besar di tengah dan bergoyang untuk menahan jempol.
 * Video rekaman yang nanti diisi per adegan menutup latar dan foto, teksnya tetap di atas.
 */
class ScriptTimeline
{
    public const CTA_SECONDS = 3.0;

    /** Pasangan warna gradasi latar, bergantian per adegan. */
    private const PALETTES = [
        ['#f59e0b', '#b45309'],
        ['#1e3a8a', '#0f172a'],
        ['#0f766e', '#042f2e'],
        ['#7c2d92', '#2e1065'],
        ['#be123c', '#4c0519'],
    ];

    private const TRANSITIONS = ['slide-up', 'zoom', 'wipe', 'slide-left', 'fade'];

    private const MOTIONS = ['zoom-in', 'float', 'pan-left', 'zoom-out', 'pan-right'];

    private const HIGHLIGHT = '#ffd54a';

    /**
     * @param  array<string, mixed>  $konten  satu skrip dari Nara atau dari Claude, dengan bentuk yang sama
     * @param  array{id: int, name: string, image_url: string|null}|null  $product
     * @param  array{src: string, name: string}|null  $rawVideo
     * @param  'tim-ai'|'claude'  $source
     * @return array{data: array<string, mixed>, meta: array<string, mixed>, duration: float}
     */
    public function build(array $konten, ?array $product, ?array $rawVideo, ?int $jobId, ?int $index, string $source = 'tim-ai'): array
    {
        $duration = max(5, min(180, (int) ($konten['durasi_detik'] ?? 30)));
        $scenes = $this->timedScenes((array) ($konten['adegan'] ?? []), $duration);
        $sceneEnd = $scenes === [] ? (float) $duration : end($scenes)['end'];
        $cta = trim((string) ($konten['cta'] ?? ''));
        $hook = trim((string) ($konten['hook'] ?? ''));
        $judul = trim((string) ($konten['judul'] ?? ''));
        $total = round($sceneEnd + ($cta !== '' ? self::CTA_SECONDS : 0), 2);

        $textTrack = $this->track('visual', 'Teks');
        $subTrack = $this->track('visual', 'Subtitle');
        $ctaTrack = $this->track('visual', 'Ajakan');
        $videoTrack = $this->track('visual', 'Video');
        $bgTrack = $this->track('visual', 'Latar');
        $audioTrack = $this->track('audio', 'Musik');
        $assets = [];
        $clips = [];

        $photo = null;
        if ($product !== null && ! empty($product['image_url'])) {
            $photo = [
                'id' => $this->id(),
                'name' => $product['name'],
                'kind' => 'image',
                'duration' => 3,
                'size' => 0,
                'src' => '/studio/crm-gambar?u='.rawurlencode($product['image_url']),
                'productId' => $product['id'],
            ];
            $assets[] = $photo;
        }
        if ($rawVideo !== null) {
            $asset = ['id' => $this->id(), 'name' => $rawVideo['name'], 'kind' => 'video', 'duration' => $sceneEnd, 'size' => 0, 'src' => $rawVideo['src']];
            $assets[] = $asset;
            $clips[] = $this->clip($videoTrack['id'], 'video', 0, $sceneEnd, ['assetId' => $asset['id']]);
        }

        $segments = $scenes !== [] ? $scenes : [['start' => 0.0, 'end' => $sceneEnd, 'naskah' => '', 'teks_layar' => '']];
        $count = count($segments);
        $lastPhotoEnd = null;
        foreach ($segments as $i => $scene) {
            $start = (float) $scene['start'];
            $length = (float) $scene['end'] - $start;
            $isHook = $i === 0 && $count > 1;
            [$c1, $c2] = self::PALETTES[$i % count(self::PALETTES)];

            $clips[] = $this->clip($bgTrack['id'], 'shape', $start, $length, [
                'color' => $c1,
                'color2' => $c2,
                'transition' => $i > 0 ? self::TRANSITIONS[($i - 1) % count(self::TRANSITIONS)] : 'none',
                'transitionDuration' => 0.4,
            ]);

            $showPhoto = $photo !== null && $rawVideo === null && ! $isHook;
            if ($showPhoto) {
                $joined = $lastPhotoEnd !== null && abs($lastPhotoEnd - $start) < 0.05;
                $clips[] = $this->clip($videoTrack['id'], 'image', $start, $length, [
                    'assetId' => $photo['id'],
                    'fit' => 'contain',
                    'y' => 0.53,
                    'scale' => 0.62,
                    'card' => true,
                    'motion' => self::MOTIONS[$i % count(self::MOTIONS)],
                    'animIn' => $joined ? 'none' : 'zoom',
                    'transition' => $joined ? self::TRANSITIONS[$i % count(self::TRANSITIONS)] : 'none',
                    'transitionDuration' => 0.4,
                ]);
                $lastPhotoEnd = $start + $length;
            }

            $headline = trim((string) $scene['teks_layar']);
            if ($headline === '' && $i === 0) {
                $headline = $hook !== '' ? $hook : $judul;
            }
            if ($headline !== '') {
                $centered = $isHook || ($photo === null && $rawVideo === null);
                $style = $this->textStyle($headline, $centered ? 0.42 : 0.2, 'outline', $isHook ? 'pop' : 'slide-up');
                if ($centered) {
                    $style['fontSize'] += 12;
                }
                $clips[] = $this->clip($textTrack['id'], 'text', $start, $length, $style + [
                    'reveal' => 'word',
                    'color2' => self::HIGHLIGHT,
                    'motion' => $isHook ? 'shake' : 'none',
                    'animOut' => 'fade',
                ]);
            }

            $naskah = trim((string) $scene['naskah']);
            if ($naskah !== '' && $this->plain($naskah) !== $this->plain($headline)) {
                foreach ($this->chunks($naskah, $start, $length) as [$text, $at, $span]) {
                    $clips[] = $this->clip($subTrack['id'], 'text', $at, $span, [
                        'text' => $text,
                        'y' => 0.8,
                        'fontSize' => 50,
                        'color' => '#ffffff',
                        'textStyle' => 'box',
                        'boxColor' => 'rgba(0,0,0,0.55)',
                        'bold' => true,
                        'reveal' => 'word',
                        'color2' => self::HIGHLIGHT,
                        'animIn' => 'fade',
                    ]);
                }
            }
        }

        if ($cta !== '') {
            $clips[] = $this->clip($bgTrack['id'], 'shape', $sceneEnd, self::CTA_SECONDS, [
                'color' => self::PALETTES[0][0],
                'color2' => self::PALETTES[0][1],
                'transition' => 'zoom',
                'transitionDuration' => 0.4,
            ]);
            if ($photo !== null) {
                $clips[] = $this->clip($videoTrack['id'], 'image', $sceneEnd, self::CTA_SECONDS, [
                    'assetId' => $photo['id'],
                    'fit' => 'contain',
                    'y' => 0.42,
                    'scale' => 0.55,
                    'card' => true,
                    'motion' => 'float',
                    'animIn' => $lastPhotoEnd !== null && abs($lastPhotoEnd - $sceneEnd) < 0.05 ? 'none' : 'pop',
                    'transition' => $lastPhotoEnd !== null && abs($lastPhotoEnd - $sceneEnd) < 0.05 ? 'zoom' : 'none',
                    'transitionDuration' => 0.4,
                ]);
            }
            $clips[] = $this->clip($ctaTrack['id'], 'text', $sceneEnd, self::CTA_SECONDS, $this->textStyle($cta, $photo !== null ? 0.78 : 0.5, 'box', 'pop') + [
                'color' => self::HIGHLIGHT,
                'boxColor' => '#111827',
                'motion' => 'pulse',
            ]);
        }

        $hashtags = array_values(array_filter(array_map('strval', (array) ($konten['hashtag'] ?? []))));

        return [
            'data' => [
                'version' => 1,
                'tracks' => [$textTrack, $subTrack, $ctaTrack, $videoTrack, $bgTrack, $audioTrack],
                'clips' => $clips,
                'assets' => $assets,
            ],
            'meta' => [
                'source' => $source,
                'job_id' => $jobId,
                'konten' => $index,
                'judul' => $judul,
                'platform' => (string) ($konten['platform'] ?? ''),
                'hook' => $hook,
                'cta' => $cta,
                'caption' => (string) ($konten['caption'] ?? ''),
                'hashtag' => $hashtags,
                'product' => $product === null ? null : ['id' => $product['id'], 'name' => $product['name']],
                'raw_video' => $rawVideo !== null,
                'adegan' => array_map(fn (array $s): array => [
                    'start' => $s['start'],
                    'end' => $s['end'],
                    'waktu' => $s['waktu'],
                    'visual' => $s['visual'],
                    'naskah' => $s['naskah'],
                    'teks_layar' => $s['teks_layar'],
                ], $scenes),
            ],
            'duration' => $total,
        ];
    }

    /**
     * Naskah dipecah jadi potongan pendek, paling banyak lima kata, dibagi rata sepanjang adegan.
     * Potongan tidak dibuat lebih singkat dari 0,9 detik supaya tetap terbaca.
     *
     * @return list<array{0: string, 1: float, 2: float}>
     */
    private function chunks(string $text, float $start, float $length): array
    {
        $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return [];
        }
        $parts = (int) ceil(count($words) / 5);
        $parts = max(1, min($parts, (int) floor($length / 0.9)));
        $size = (int) ceil(count($words) / $parts);
        $groups = array_chunk($words, $size);
        $span = $length / count($groups);
        $out = [];
        foreach ($groups as $i => $group) {
            $out[] = [mb_substr(implode(' ', $group), 0, 200), round($start + $i * $span, 2), round($span, 2)];
        }

        return $out;
    }

    private function plain(string $text): string
    {
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text)) ?? '');
    }

    /**
     * Waktu tiap adegan dari kolom "waktu" seperti "0-3 detik" atau "00:03 - 00:07".
     * Bila waktunya tidak terbaca atau tidak berurutan, durasi dibagi rata.
     *
     * @param  array<int, mixed>  $raw
     * @return list<array{start: float, end: float, waktu: string, visual: string, naskah: string, teks_layar: string}>
     */
    public function timedScenes(array $raw, int $duration): array
    {
        $scenes = [];
        foreach (array_slice(array_values(array_filter($raw, 'is_array')), 0, 12) as $s) {
            $scenes[] = [
                'waktu' => mb_substr((string) ($s['waktu'] ?? ''), 0, 30),
                'visual' => mb_substr((string) ($s['visual'] ?? ''), 0, 400),
                'naskah' => mb_substr((string) ($s['naskah'] ?? ''), 0, 500),
                'teks_layar' => mb_substr((string) ($s['teks_layar'] ?? ''), 0, 160),
            ];
        }
        if ($scenes === []) {
            return [];
        }

        $parsed = [];
        $cursor = 0.0;
        foreach ($scenes as $s) {
            $range = $this->parseRange($s['waktu']);
            if ($range === null || $range[0] < $cursor - 0.01 || $range[1] - $range[0] < 0.5 || $range[1] > 600) {
                $parsed = null;
                break;
            }
            $parsed[] = $range;
            $cursor = $range[1];
        }

        $out = [];
        if ($parsed !== null) {
            foreach ($scenes as $i => $s) {
                $out[] = ['start' => round($parsed[$i][0], 2), 'end' => round($parsed[$i][1], 2)] + $s;
            }

            return $out;
        }

        $step = $duration / count($scenes);
        foreach ($scenes as $i => $s) {
            $out[] = ['start' => round($i * $step, 2), 'end' => round(($i + 1) * $step, 2)] + $s;
        }

        return $out;
    }

    /** @return array{0: float, 1: float}|null */
    private function parseRange(string $text): ?array
    {
        $text = str_replace(',', '.', mb_strtolower($text));
        $time = '(\d{1,2}:\d{2}(?:\.\d+)?|\d+(?:\.\d+)?)';
        if (preg_match('/'.$time.'\s*(?:-|–|—|sampai|s\.?\s?d\.?|hingga|to)\s*'.$time.'/u', $text, $m) !== 1) {
            return null;
        }
        $a = $this->seconds($m[1]);
        $b = $this->seconds($m[2]);

        return $b > $a ? [$a, $b] : null;
    }

    private function seconds(string $value): float
    {
        if (str_contains($value, ':')) {
            [$min, $sec] = explode(':', $value);

            return (int) $min * 60 + (float) $sec;
        }

        return (float) $value;
    }

    /** @return array<string, mixed> */
    private function track(string $kind, string $name): array
    {
        return ['id' => $this->id(), 'kind' => $kind, 'name' => $name, 'muted' => false, 'hidden' => false];
    }

    /** @return array<string, mixed> */
    private function textStyle(string $text, float $y, string $style, string $anim): array
    {
        $length = mb_strlen($text);

        return [
            'text' => mb_substr($text, 0, 200),
            'y' => $y,
            'fontSize' => $length > 60 ? 56 : ($length > 30 ? 68 : 84),
            'color' => '#ffffff',
            'textStyle' => $style,
            'bold' => true,
            'animIn' => $anim,
        ];
    }

    /** @return array<string, mixed> */
    private function clip(string $trackId, string $kind, float $start, float $duration, array $extra = []): array
    {
        return array_merge([
            'id' => $this->id(),
            'trackId' => $trackId,
            'kind' => $kind,
            'start' => round($start, 2),
            'duration' => round(max(0.1, $duration), 2),
            'offset' => 0,
            'x' => 0.5,
            'y' => 0.5,
            'scale' => 1,
            'rotation' => 0,
            'opacity' => 1,
            'fit' => 'cover',
            'volume' => 1,
            'animIn' => 'none',
            'animOut' => 'none',
        ], $extra);
    }

    private function id(): string
    {
        return Str::lower(Str::random(10));
    }
}
