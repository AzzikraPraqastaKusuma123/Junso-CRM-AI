<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateBrandingRequest;
use App\Services\ImageOptimizer;
use App\Services\SettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;

/**
 * Pengaturan branding: nama brand, logo, dan favicon yang diunggah admin.
 * File disimpan di disk publik (storage/app/public/branding) dan diakses
 * lewat /storage/... — pastikan `php artisan storage:link` sudah dijalankan.
 */
class BrandingController extends Controller
{
    private const DISK = 'public';

    private const DIR = 'branding';

    public function __construct(
        private SettingsService $settings,
        private ImageOptimizer $optimizer,
    ) {}

    public function update(UpdateBrandingRequest $request): RedirectResponse
    {
        $data = [
            'brand_name' => $request->validated('brand_name'),
            // SEO teks: judul & deskripsi pratinjau saat link dibagikan.
            'seo_title' => $request->validated('seo_title'),
            'seo_meta_description' => $request->validated('seo_meta_description'),
        ];

        // Logo dioptimasi ke WebP (jaga ketajaman, maks 800px). Favicon dibiarkan
        // apa adanya (.ico/.png) demi kompatibilitas browser & ukurannya kecil.
        $data['brand_logo_path'] = $this->resolveFile(
            $request, 'logo', 'remove_logo', 'brand_logo_path', optimize: true
        );

        $data['brand_favicon_path'] = $this->resolveFile(
            $request, 'favicon', 'remove_favicon', 'brand_favicon_path', optimize: false
        );

        // Gambar share (Open Graph) ideal 1200×630 — optimasi WebP maks 1200px.
        $data['seo_share_image_path'] = $this->resolveFile(
            $request, 'share_image', 'remove_share_image', 'seo_share_image_path',
            optimize: true, maxDimension: 1200
        );

        // Hanya kirim key file yang benar-benar berubah agar nilai lama tak tertimpa null.
        $textKeys = ['brand_name', 'seo_title', 'seo_meta_description'];
        $data = array_filter(
            $data,
            fn ($value, $key): bool => in_array($key, $textKeys, true) || $value !== false,
            ARRAY_FILTER_USE_BOTH
        );

        $this->settings->update($data);

        return back()->with('success', 'Branding tersimpan.');
    }

    /**
     * Kembalikan path baru (string), null bila dihapus, atau false bila tak berubah.
     */
    private function resolveFile(
        UpdateBrandingRequest $request,
        string $fileKey,
        string $removeKey,
        string $settingKey,
        bool $optimize,
        int $maxDimension = 800,
    ): string|null|false {
        if ($request->boolean($removeKey)) {
            $this->deleteExisting($settingKey);

            return null;
        }

        if ($request->hasFile($fileKey)) {
            $this->deleteExisting($settingKey);

            $file = $request->file($fileKey);

            return $optimize
                ? $this->optimizer->optimizeAndStore($file, self::DISK, self::DIR, $maxDimension, 85)
                : $file->store(self::DIR, self::DISK);
        }

        return false;
    }

    private function deleteExisting(string $settingKey): void
    {
        $path = $this->settings->get($settingKey);

        if (is_string($path) && $path !== '') {
            Storage::disk(self::DISK)->delete($path);
        }
    }
}
