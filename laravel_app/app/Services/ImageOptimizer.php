<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\ImageManager;

/**
 * Optimasi gambar yang diunggah: perkecil dimensi + konversi ke WebP agar
 * hemat ruang (mis. foto 1 MB → puluhan KB) tanpa kehilangan ketajaman di layar.
 * Pakai driver GD (sudah terpasang di server, tidak butuh Imagick/Node).
 *
 * Catatan: hanya untuk gambar yang DITAMPILKAN (foto produk, logo). Bukti
 * pembayaran sengaja TIDAK dilewatkan ke sini — bisa berupa PDF & merupakan
 * dokumen bukti yang harus disimpan apa adanya.
 */
class ImageOptimizer
{
    private ImageManager $manager;

    public function __construct()
    {
        $this->manager = new ImageManager(new Driver);
    }

    /**
     * Konversi gambar ke WebP (resize bila lebih besar dari $maxDimension +
     * kompresi kualitas $quality), simpan ke disk, lalu kembalikan path relatif
     * hasil (mis. "products/ab12....webp").
     */
    public function optimizeAndStore(
        UploadedFile $file,
        string $disk,
        string $dir,
        int $maxDimension = 1280,
        int $quality = 72,
    ): string {
        $image = $this->manager->decodePath($file->getRealPath());

        // scaleDown hanya mengecilkan bila melebihi kotak, aspek rasio terjaga,
        // dan tidak pernah memperbesar gambar kecil.
        $image->scaleDown($maxDimension, $maxDimension);

        // strip: buang metadata EXIF (hemat ukuran + privasi lokasi kamera).
        $binary = (string) $image->encode(new WebpEncoder(quality: $quality, strip: true));

        $path = trim($dir, '/').'/'.Str::random(40).'.webp';
        Storage::disk($disk)->put($path, $binary);

        return $path;
    }

    /**
     * Pas-kan gambar ke rasio/dimensi target (crop tengah, seperti object-cover
     * di CSS) lalu simpan sebagai WebP. Dipakai untuk banner agar apa pun yang
     * diunggah admin selalu rapi dengan rasio carousel — tanpa gepeng/terpotong
     * aneh. coverDown: hanya mengecilkan, tidak memperbesar gambar kecil
     * (rasio target tetap dijaga walau hasil lebih kecil dari $width×$height).
     */
    public function coverAndStore(
        UploadedFile $file,
        string $disk,
        string $dir,
        int $width,
        int $height,
        int $quality = 80,
    ): string {
        $image = $this->manager->decodePath($file->getRealPath());

        $image->coverDown($width, $height);

        $binary = (string) $image->encode(new WebpEncoder(quality: $quality, strip: true));

        $path = trim($dir, '/').'/'.Str::random(40).'.webp';
        Storage::disk($disk)->put($path, $binary);

        return $path;
    }
}
