<?php

namespace App\Http\Controllers;

use App\Services\ShopeeContentLiveService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * OAuth & sinkronisasi khusus App terpisah Shopee Open Platform:
 * - Shopee Video Management (`v2.video.*`)
 * - Shopee Livestream Management (`v2.livestream.*`, User-type API dengan user_id)
 */
class ShopeeMediaController extends Controller
{
    private const VIDEO_STATE_KEY = 'shopee_video_oauth_state';

    private const LIVE_STATE_KEY = 'shopee_live_oauth_state';

    public function connectVideo(Request $request, ShopeeContentLiveService $media): RedirectResponse
    {
        $state = Str::random(40);
        $request->session()->put(self::VIDEO_STATE_KEY, $state);
        $url = $media->videoAuthorizeUrl($state);
        if ($url === null) {
            $request->session()->forget(self::VIDEO_STATE_KEY);

            return redirect()->route('settings.index')->with('error', 'Isi Partner ID dan Partner Key Shopee Video terlebih dahulu lalu Simpan Pengaturan.');
        }

        return redirect()->away($url);
    }

    public function callbackVideo(Request $request, ShopeeContentLiveService $media): RedirectResponse
    {
        $expectedState = (string) $request->session()->pull(self::VIDEO_STATE_KEY, '');
        $givenState = trim((string) $request->query('state', ''));
        if ($expectedState === '' || $givenState === '' || ! hash_equals($expectedState, $givenState)) {
            return redirect()->route('settings.index')->with('error', 'Sesi otorisasi Shopee Video tidak valid atau kedaluwarsa. Coba sambungkan ulang.');
        }

        $code = trim((string) $request->query('code', ''));
        $shopId = trim((string) $request->query('shop_id', ''));
        $userId = trim((string) ($request->query('main_account_id') ?? $request->query('user_id') ?? ''));

        if ($code === '') {
            return redirect()->route('settings.index')->with('error', 'Callback Shopee Video tidak menyertakan parameter code.');
        }

        $res = $media->exchangeVideoCode($code, $shopId !== '' ? $shopId : null, $userId !== '' ? $userId : null);
        if (! $res['ok']) {
            return redirect()->route('settings.index')->with('error', $res['message']);
        }

        $syncRes = $media->syncVideos();

        return redirect()->route('settings.index')->with(
            $syncRes['ok'] ? 'success' : 'error',
            $res['message'].' '.$syncRes['message']
        );
    }

    public function syncVideo(ShopeeContentLiveService $media): RedirectResponse
    {
        $res = $media->syncVideos();

        return back()->with($res['ok'] ? 'success' : 'error', $res['message']);
    }

    public function disconnectVideo(ShopeeContentLiveService $media): RedirectResponse
    {
        $media->disconnectVideo();

        return back()->with('success', 'Koneksi Shopee Video diputuskan. Data video yang sudah tersimpan tetap ada.');
    }

    public function connectLive(Request $request, ShopeeContentLiveService $media): RedirectResponse
    {
        $state = Str::random(40);
        $request->session()->put(self::LIVE_STATE_KEY, $state);
        $url = $media->liveAuthorizeUrl($state);
        if ($url === null) {
            $request->session()->forget(self::LIVE_STATE_KEY);

            return redirect()->route('settings.index')->with('error', 'Isi Partner ID dan Partner Key Shopee Live terlebih dahulu lalu Simpan Pengaturan.');
        }

        return redirect()->away($url);
    }

    public function callbackLive(Request $request, ShopeeContentLiveService $media): RedirectResponse
    {
        $expectedState = (string) $request->session()->pull(self::LIVE_STATE_KEY, '');
        $givenState = trim((string) $request->query('state', ''));
        if ($expectedState === '' || $givenState === '' || ! hash_equals($expectedState, $givenState)) {
            return redirect()->route('settings.index')->with('error', 'Sesi otorisasi Shopee Live tidak valid atau kedaluwarsa. Coba sambungkan ulang.');
        }

        $code = trim((string) $request->query('code', ''));
        $userId = trim((string) ($request->query('main_account_id') ?? $request->query('user_id') ?? ''));
        $shopId = trim((string) $request->query('shop_id', ''));

        if ($code === '') {
            return redirect()->route('settings.index')->with('error', 'Callback Shopee Live tidak menyertakan parameter code.');
        }

        $res = $media->exchangeLiveCode($code, $userId !== '' ? $userId : null, $shopId !== '' ? $shopId : null);

        return redirect()->route('settings.index')->with($res['ok'] ? 'success' : 'error', $res['message']);
    }

    public function syncLiveSession(Request $request, ShopeeContentLiveService $media): RedirectResponse
    {
        $validated = $request->validate([
            'session_id' => ['required', 'integer', 'min:1'],
        ]);

        $res = $media->syncLiveSession((int) $validated['session_id'], true);

        return back()->with($res['ok'] ? 'success' : 'error', $res['message']);
    }

    public function disconnectLive(ShopeeContentLiveService $media): RedirectResponse
    {
        $media->disconnectLive();

        return back()->with('success', 'Koneksi Shopee Live diputuskan. Riwayat sesi yang sudah tersimpan tetap ada.');
    }
}
