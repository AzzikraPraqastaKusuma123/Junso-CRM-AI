<?php

namespace App\Services\AndroidApp;

use App\Models\User;
use App\Services\ActivityService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Rilis APK CRM Junso yang dipakai fitur update otomatis di aplikasi Android.
 * Admin mengunggah APK, nomor versi dibaca dari APK, lalu aplikasi di HP tim menawarkan pembaruan.
 * File disimpan di disk local (tidak publik) dan hanya bisa diunduh akun yang login.
 */
class AndroidAppReleaseService
{
    /** Paket yang boleh diunggah, beserta nama aplikasinya di HP. */
    public const PACKAGES = [
        'id.junso.notapp' => 'CRM Junso',
        'id.junso.notapp.debug' => 'CRM Junso Lokal',
    ];

    public const DEFAULT_PACKAGE = 'id.junso.notapp';

    private const DIR = 'android';

    public function __construct(
        private readonly ApkManifestReader $reader,
        private readonly ActivityService $activity,
    ) {}

    /**
     * @return array{package: string, label: string, version_code: int, version_name: string, notes: string, size: int, sha256: string, uploaded_at: string, uploaded_by: string}|null
     */
    public function latest(string $package): ?array
    {
        if (! array_key_exists($package, self::PACKAGES)) {
            return null;
        }

        $disk = Storage::disk('local');
        $metaPath = $this->metaPath($package);
        if (! $disk->exists($metaPath) || ! $disk->exists($this->apkPath($package))) {
            if (! app()->runningUnitTests() && $this->syncBundledRelease($package)) {
                $meta = json_decode((string) $disk->get($metaPath), true);

                return is_array($meta) && (int) ($meta['version_code'] ?? 0) > 0 ? $meta : null;
            }

            return null;
        }

        $meta = json_decode((string) $disk->get($metaPath), true);
        if (! is_array($meta) || (int) ($meta['version_code'] ?? 0) <= 0) {
            return null;
        }

        // Jika paket deploy baru membawa APK bawaan dengan version_code lebih tinggi,
        // otomatis promosikan ke disk aktif tanpa menunggu script installer ulang.
        if (! app()->runningUnitTests()) {
            $bundledMetaPath = resource_path('android/'.$package.'.json');
            if (is_file($bundledMetaPath)) {
                $bundled = json_decode((string) @file_get_contents($bundledMetaPath), true);
                if (is_array($bundled) && (int) ($bundled['version_code'] ?? 0) > (int) $meta['version_code']) {
                    if ($this->syncBundledRelease($package)) {
                        $refreshed = json_decode((string) $disk->get($metaPath), true);
                        if (is_array($refreshed) && (int) ($refreshed['version_code'] ?? 0) > 0) {
                            return $refreshed;
                        }
                    }
                }
            }
        }

        return $meta;
    }

    /**
     * Salin APK bawaan dari `resources/android/{package}.apk` ke penyimpanan aktif
     * hanya jika belum ada rilis terpasang atau versi bawaan lebih baru (tidak pernah menurunkan versi).
     */
    public function syncBundledRelease(string $package = self::DEFAULT_PACKAGE): bool
    {
        if (! array_key_exists($package, self::PACKAGES)) {
            return false;
        }

        $bundledApk = resource_path('android/'.$package.'.apk');
        $bundledMeta = resource_path('android/'.$package.'.json');
        if (! is_file($bundledApk) || ! is_file($bundledMeta)) {
            return false;
        }

        $meta = json_decode((string) file_get_contents($bundledMeta), true);
        if (! is_array($meta) || (int) ($meta['version_code'] ?? 0) <= 0) {
            return false;
        }

        $disk = Storage::disk('local');
        $metaPath = $this->metaPath($package);
        $apkPath = $this->apkPath($package);

        if ($disk->exists($metaPath) && $disk->exists($apkPath)) {
            $current = json_decode((string) $disk->get($metaPath), true);
            if (is_array($current) && (int) ($current['version_code'] ?? 0) >= (int) $meta['version_code']) {
                return false;
            }
        }

        $bytes = file_get_contents($bundledApk);
        if ($bytes === false || $bytes === '') {
            return false;
        }

        $meta['package'] = $package;
        $meta['label'] = self::PACKAGES[$package];
        $meta['size'] = strlen($bytes);
        $meta['sha256'] = hash('sha256', $bytes);

        $disk->put($apkPath, $bytes);
        $disk->put($metaPath, (string) json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return true;
    }

    public function apkPath(string $package): string
    {
        return self::DIR.'/'.$package.'.apk';
    }

    /**
     * @return array{package: string, label: string, version_code: int, version_name: string, notes: string, size: int, sha256: string, uploaded_at: string, uploaded_by: string}
     */
    public function publish(UploadedFile $file, ?string $notes, User $actor): array
    {
        $manifest = $this->reader->read((string) $file->getRealPath());
        $package = $manifest['package'];

        if (! array_key_exists($package, self::PACKAGES)) {
            throw new RuntimeException("APK ini bukan aplikasi CRM Junso (paket {$package}).");
        }

        $current = $this->latest($package);
        if ($current !== null && $manifest['version_code'] <= (int) $current['version_code']) {
            throw new RuntimeException(sprintf(
                'Versi APK harus lebih baru dari versi yang sudah ada: %s, nomor %d. APK ini nomor %d.',
                $current['version_name'],
                $current['version_code'],
                $manifest['version_code'],
            ));
        }

        $disk = Storage::disk('local');
        $disk->putFileAs(self::DIR, $file, $package.'.apk');

        $absolute = $disk->path($this->apkPath($package));
        $meta = [
            'package' => $package,
            'label' => self::PACKAGES[$package],
            'version_code' => $manifest['version_code'],
            'version_name' => $manifest['version_name'] !== '' ? $manifest['version_name'] : (string) $manifest['version_code'],
            'notes' => mb_substr(trim((string) $notes), 0, 1000),
            'size' => (int) filesize($absolute),
            'sha256' => (string) hash_file('sha256', $absolute),
            'uploaded_at' => now()->toIso8601String(),
            'uploaded_by' => $actor->name,
        ];
        $disk->put($this->metaPath($package), (string) json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $this->activity->record(
            actor: $actor,
            module: 'Aplikasi Android',
            message: "Versi baru {$meta['label']} {$meta['version_name']} tersedia. Buka aplikasi di HP untuk memperbarui.",
            link: '/',
            action: 'android_app.release',
        );

        return $meta;
    }

    private function metaPath(string $package): string
    {
        return self::DIR.'/'.$package.'.json';
    }
}
