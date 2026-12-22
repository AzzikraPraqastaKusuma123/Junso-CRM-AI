<?php

namespace App\Services\Social\Broadcast;

use App\Models\SocialBroadcast;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Gambar postingan: disimpan sebagai JPEG agar diterima semua platform (Instagram hanya JPEG),
 * dan dibuka platform lewat tautan bertanda tangan yang berlaku 3 jam.
 */
class BroadcastMedia
{
    public const MAX_IMAGES = 10;

    public const MAX_KB = 8 * 1024;

    /** Sisi terpanjang gambar setelah disimpan, sesuai batas Instagram dan Threads. */
    private const MAX_SIDE = 1440;

    /** Simpan satu gambar sebagai JPEG. Mengembalikan path di disk local. */
    public function store(UploadedFile $file, string $folder): string
    {
        $raw = (string) file_get_contents($file->getRealPath());
        $image = @imagecreatefromstring($raw);
        if ($image === false) {
            throw new RuntimeException('Gambar '.$file->getClientOriginalName().' tidak bisa dibaca. Pakai JPG, PNG, atau WebP.');
        }

        $w = imagesx($image);
        $h = imagesy($image);
        $scale = min(1, self::MAX_SIDE / max($w, $h));
        if ($scale < 1) {
            $resized = imagescale($image, (int) round($w * $scale), (int) round($h * $scale));
            if ($resized !== false) {
                imagedestroy($image);
                $image = $resized;
            }
        }

        // Latar putih agar gambar transparan tidak menjadi hitam.
        $canvas = imagecreatetruecolor(imagesx($image), imagesy($image));
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopy($canvas, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
        imagedestroy($image);

        ob_start();
        imagejpeg($canvas, null, 88);
        $jpeg = (string) ob_get_clean();
        imagedestroy($canvas);

        $path = trim($folder, '/').'/'.Str::random(32).'.jpg';
        Storage::disk('local')->put($path, $jpeg);

        return $path;
    }

    /** @return list<string> */
    public function publicUrls(SocialBroadcast $broadcast): array
    {
        $urls = [];
        foreach ($broadcast->imagePaths() as $i => $path) {
            $urls[] = URL::temporarySignedRoute('broadcast.image', now()->addHours(3), ['socialBroadcast' => $broadcast->id, 'index' => $i]);
        }
        if ($urls === [] && $broadcast->format !== SocialBroadcast::TEKS) {
            throw new RuntimeException('Gambar postingan tidak ditemukan.');
        }

        return $urls;
    }
}
