<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateHeroBannersRequest;
use App\Services\ImageOptimizer;
use App\Services\SettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;

/**
 * Banner hero halaman depan. Admin mengunggah beberapa gambar (carousel),
 * mengatur urutan, dan link tujuan opsional per banner. File disimpan di disk
 * publik (storage/app/public/hero-banners) dan diakses lewat /storage/...
 * — pastikan `php artisan storage:link` sudah dijalankan.
 */
class HeroBannerController extends Controller
{
    private const DISK = 'public';

    private const DIR = 'hero-banners';

    public function __construct(
        private SettingsService $settings,
        private ImageOptimizer $optimizer,
    ) {}

    public function update(UpdateHeroBannersRequest $request): RedirectResponse
    {
        $rows = (array) $request->validated('banners', []);
        $banners = [];
        $keptPaths = [];

        foreach (array_values($rows) as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $file = $request->file("banners.{$index}.image");
            $existing = trim((string) ($row['image_path'] ?? ''));

            if ($file !== null) {
                // Crop ke rasio carousel 16:6 (maks 1600×600) agar banner selalu
                // rapi apa pun ukuran asli unggahan — sejalan dengan tampilan home.
                $path = $this->optimizer->coverAndStore($file, self::DISK, self::DIR, 1600, 600, 80);
            } elseif ($existing !== '') {
                $path = $existing;
            } else {
                // Baris tanpa gambar (baru tapi belum diunggah) — lewati.
                continue;
            }

            $link = trim((string) ($row['link'] ?? ''));

            $keptPaths[] = $path;
            $banners[] = [
                'image' => $path,
                'link' => $link !== '' ? $link : null,
            ];
        }

        $this->deleteRemoved($keptPaths);

        $this->settings->update(['hero_banners' => $banners]);

        return back()->with('success', 'Banner hero tersimpan.');
    }

    /**
     * Hapus file banner lama yang tidak lagi dipakai (dihapus admin / diganti).
     *
     * @param  array<int, string>  $keptPaths
     */
    private function deleteRemoved(array $keptPaths): void
    {
        foreach ((array) $this->settings->get('hero_banners') as $old) {
            $path = is_array($old) ? ($old['image'] ?? null) : null;

            if (is_string($path) && $path !== '' && ! in_array($path, $keptPaths, true)) {
                Storage::disk(self::DISK)->delete($path);
            }
        }
    }
}
