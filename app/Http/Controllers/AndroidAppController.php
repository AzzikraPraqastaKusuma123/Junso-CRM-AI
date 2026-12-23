<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AndroidApp\AndroidAppReleaseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Update otomatis aplikasi Android CRM Junso: cek versi terbaru, unduh APK, dan unggah rilis oleh Admin.
 */
class AndroidAppController extends Controller
{
    public function latest(Request $request, AndroidAppReleaseService $releases): JsonResponse
    {
        $package = $this->packageFrom($request);
        $meta = $releases->latest($package);

        if ($meta === null) {
            return response()->json(['available' => false, 'package' => $package]);
        }

        return response()->json([
            'available' => true,
            'package' => $package,
            'label' => $meta['label'],
            'version_code' => (int) $meta['version_code'],
            'version_name' => (string) $meta['version_name'],
            'notes' => (string) $meta['notes'],
            'size' => (int) $meta['size'],
            'sha256' => (string) $meta['sha256'],
            'uploaded_at' => (string) $meta['uploaded_at'],
            'download_url' => url('/app/android/download?package='.rawurlencode($package)),
        ]);
    }

    public function download(Request $request, AndroidAppReleaseService $releases): StreamedResponse
    {
        $package = $this->packageFrom($request);
        $meta = $releases->latest($package);
        abort_if($meta === null, 404, 'Belum ada APK yang diunggah.');

        $fileName = 'crm-junso-'.preg_replace('/[^0-9A-Za-z.\-]/', '', (string) $meta['version_name']).'.apk';

        return Storage::disk('local')->download($releases->apkPath($package), $fileName, [
            'Content-Type' => 'application/vnd.android.package-archive',
        ]);
    }

    public function store(Request $request, AndroidAppReleaseService $releases): RedirectResponse
    {
        $validated = $request->validate([
            'apk' => ['required', 'file', 'extensions:apk', 'max:204800'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [
            'apk.extensions' => 'File harus berupa APK.',
            'apk.max' => 'Ukuran APK paling besar 200 MB.',
        ]);

        /** @var User $user */
        $user = $request->user();

        try {
            $meta = $releases->publish($validated['apk'], $validated['notes'] ?? null, $user);
        } catch (RuntimeException $e) {
            return back()->withErrors(['apk' => $e->getMessage()]);
        }

        return back()->with('success', "{$meta['label']} versi {$meta['version_name']} diunggah. HP tim akan ditawari pembaruan saat aplikasi dibuka.");
    }

    private function packageFrom(Request $request): string
    {
        $package = (string) $request->query('package', AndroidAppReleaseService::DEFAULT_PACKAGE);

        return array_key_exists($package, AndroidAppReleaseService::PACKAGES) ? $package : AndroidAppReleaseService::DEFAULT_PACKAGE;
    }
}
