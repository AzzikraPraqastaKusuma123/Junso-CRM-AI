<?php

namespace App\Services;

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Cache;

class CaptchaService
{
    private const SESSION_KEY = 'auth_captcha_challenge';

    private const ALPHABET = '2345679ABCDEFGHJKLMNPQRSTUVWXYZ';

    private const TTL_SECONDS = 600;

    /** Nomor gambar dari browser: setiap gambar punya kode sendiri, jadi tidak tertukar bila gambar dimuat ulang beberapa kali. */
    public const ID_PATTERN = '/^[A-Za-z0-9-]{16,64}$/';

    /**
     * Membuat kode tantangan acak baru, menyimpan hash-nya di session, dan mengembalikan kode untuk dirender sekali.
     */
    public function issue(Session $session, int $length = 5, ?string $id = null): string
    {
        $maxIndex = strlen(self::ALPHABET) - 1;
        $code = '';

        for ($i = 0; $i < $length; $i++) {
            $code .= self::ALPHABET[random_int(0, $maxIndex)];
        }

        $session->put(self::SESSION_KEY, [
            'hash' => $this->hashCode($code),
            'expires_at' => now()->addSeconds(self::TTL_SECONDS)->getTimestamp(),
        ]);
        if ($this->validId($id)) {
            Cache::put($this->cacheKey((string) $id), $this->hashCode($code), self::TTL_SECONDS);
        }

        return $code;
    }

    /**
     * Memvalidasi jawaban CAPTCHA dan langsung menghanguskan tantangan lama (sekali pakai).
     */
    public function verifyAndConsume(Session $session, string $input, ?string $id = null): bool
    {
        $normalizedInput = strtoupper(preg_replace('/\s+/', '', $input) ?? '');

        // Kode yang terikat ke nomor gambar dicek lebih dulu dan langsung hangus setelah dicoba.
        if ($this->validId($id)) {
            $hash = Cache::pull($this->cacheKey((string) $id));
            if (is_string($hash) && $hash !== '') {
                $session->forget(self::SESSION_KEY);

                return $normalizedInput !== '' && hash_equals($hash, $this->hashCode($normalizedInput));
            }
        }

        $stored = $session->pull(self::SESSION_KEY);
        if (! is_array($stored)) {
            return false;
        }

        $expiresAt = (int) ($stored['expires_at'] ?? 0);
        if ($expiresAt < now()->getTimestamp()) {
            return false;
        }

        $expectedHash = (string) ($stored['hash'] ?? '');
        $normalized = strtoupper(preg_replace('/\s+/', '', $input) ?? '');
        if ($normalized === '' || $expectedHash === '') {
            return false;
        }

        return hash_equals($expectedHash, $this->hashCode($normalized));
    }

    /**
     * Merender gambar PNG CAPTCHA dengan distorsi posisi, garis gangguan, dan noise titik via PHP GD.
     */
    public function renderPng(string $code): string
    {
        $width = 188;
        $height = 58;

        $img = imagecreatetruecolor($width, $height);
        $bg = imagecolorallocate($img, 245, 246, 251);
        $border = imagecolorallocate($img, 224, 227, 242);
        imagefill($img, 0, 0, $bg);
        imagerectangle($img, 0, 0, $width - 1, $height - 1, $border);

        $noiseColors = [
            imagecolorallocate($img, 186, 179, 242),
            imagecolorallocate($img, 244, 172, 206),
            imagecolorallocate($img, 198, 204, 224),
        ];

        for ($i = 0; $i < 6; $i++) {
            $color = $noiseColors[$i % count($noiseColors)];
            imageline(
                $img,
                random_int(0, (int) ($width * 0.35)),
                random_int(4, $height - 4),
                random_int((int) ($width * 0.65), $width),
                random_int(4, $height - 4),
                $color,
            );
        }

        for ($i = 0; $i < 160; $i++) {
            $color = $noiseColors[$i % count($noiseColors)];
            imagesetpixel($img, random_int(2, $width - 3), random_int(2, $height - 3), $color);
        }

        $textColors = [
            imagecolorallocate($img, 73, 58, 209),
            imagecolorallocate($img, 36, 40, 74),
            imagecolorallocate($img, 175, 42, 118),
        ];

        $ttf = $this->findSystemFont();
        $chars = str_split($code);
        $count = max(1, count($chars));
        $slot = ($width - 24) / $count;

        foreach ($chars as $idx => $char) {
            $color = $textColors[$idx % count($textColors)];

            if ($ttf !== null && function_exists('imagettftext')) {
                $x = (int) round(16 + $idx * $slot + random_int(-2, 3));
                $y = random_int(38, 45);
                $angle = random_int(-18, 18);
                imagettftext($img, random_int(20, 23), $angle, $x, $y, $color, $ttf, $char);
            } else {
                $this->drawScaledChar($img, $char, 16 + (int) round($idx * $slot), random_int(12, 20), $color);
            }
        }

        ob_start();
        imagepng($img);
        $binary = (string) ob_get_clean();
        imagedestroy($img);

        return $binary;
    }

    private function validId(?string $id): bool
    {
        return $id !== null && preg_match(self::ID_PATTERN, $id) === 1;
    }

    private function cacheKey(string $id): string
    {
        return 'auth-captcha:'.hash('sha256', $id);
    }

    private function hashCode(string $code): string
    {
        return hash_hmac('sha256', strtoupper($code), (string) config('app.key'));
    }

    private function findSystemFont(): ?string
    {
        $candidates = [
            'C:\\Windows\\Fonts\\segoeuib.ttf',
            'C:\\Windows\\Fonts\\arialbd.ttf',
            'C:\\Windows\\Fonts\\calibrib.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
            '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
        ];

        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Fallback tanpa font TTF eksternal: perbesar bitmap built-in GD 3x agar selalu tajam di semua host.
     */
    private function drawScaledChar(\GdImage $target, string $char, int $dx, int $dy, int $color): void
    {
        $cw = imagefontwidth(5);
        $ch = imagefontheight(5);
        $tmp = imagecreatetruecolor($cw, $ch);
        $bg = imagecolorallocate($tmp, 0, 0, 0);
        imagefill($tmp, 0, 0, $bg);
        $fg = imagecolorallocate($tmp, 255, 255, 255);
        imagechar($tmp, 5, 0, 0, $char, $fg);

        for ($y = 0; $y < $ch; $y++) {
            for ($x = 0; $x < $cw; $x++) {
                if (imagecolorat($tmp, $x, $y) !== $bg) {
                    imagefilledrectangle(
                        $target,
                        $dx + $x * 2,
                        $dy + $y * 2,
                        $dx + $x * 2 + 1,
                        $dy + $y * 2 + 1,
                        $color,
                    );
                }
            }
        }

        imagedestroy($tmp);
    }
}
