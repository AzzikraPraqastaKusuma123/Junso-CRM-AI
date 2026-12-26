<?php

namespace App\Http\Controllers;

use App\Services\AndroidApp\AndroidAppReleaseService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Halaman khusus unduh aplikasi Android CRM Junso di /unduh-aplikasi.
 * Halamannya terbuka untuk siapa saja agar tautannya mudah dibagikan ke tim,
 * tetapi file APK hanya bisa diunduh setelah masuk dengan akun CRM.
 */
class AppDownloadController extends Controller
{
    public function show(Request $request, AndroidAppReleaseService $releases): Response
    {
        $meta = $releases->latest(AndroidAppReleaseService::DEFAULT_PACKAGE);

        // Versi aplikasi yang sedang dipakai, bila halaman dibuka dari dalam aplikasi Android.
        $inAppVersion = null;
        if (preg_match('#JunsoNotAndroid/([0-9][0-9A-Za-z.\-]{0,19})#', (string) $request->userAgent(), $m) === 1) {
            $inAppVersion = $m[1];
        }

        return Inertia::render('public/app-download', [
            'release' => $meta === null ? null : [
                'label' => (string) $meta['label'],
                'version_name' => (string) $meta['version_name'],
                'version_code' => (int) $meta['version_code'],
                'size' => (int) $meta['size'],
                'notes' => (string) $meta['notes'],
                'uploaded_at' => (string) $meta['uploaded_at'],
            ],
            'loggedIn' => $request->user() !== null,
            'downloadUrl' => '/app/android/download',
            'inAppVersion' => $inAppVersion,
        ]);
    }

    /** Tombol "Masuk untuk mengunduh": setelah login, kembali ke halaman ini, bukan ke beranda. */
    public function login(Request $request): RedirectResponse
    {
        if ($request->user() !== null) {
            return redirect('/unduh-aplikasi');
        }
        $request->session()->put('url.intended', url('/unduh-aplikasi'));

        return redirect('/login');
    }
}
