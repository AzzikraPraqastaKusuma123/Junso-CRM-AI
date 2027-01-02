<?php

namespace App\Http\Controllers;

use App\Services\TikTokContentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sambungkan akun TikTok (konten biasa) lewat Login Kit, lalu tarik semua videonya.
 */
class TikTokContentController extends Controller
{
    private const STATE_KEY = 'tiktok_content_oauth_state';

    public function connect(Request $request, TikTokContentService $content): RedirectResponse
    {
        if (! $content->isConfigured()) {
            return redirect()->route('settings.index')->with('error', 'Isi Client Key dan Client Secret aplikasi TikTok for Developers di bagian "Konten TikTok Organik" terlebih dahulu.');
        }

        $diag = $content->keyDiagnostic();
        if (! $diag['valid']) {
            return redirect()->route('settings.index')->with('error', 'Client Key TikTok belum valid: '.($diag['warning'] ?? 'Periksa ulang Client Key di Setelan API.'));
        }

        $state = Str::random(40);
        $request->session()->put(self::STATE_KEY, $state);

        return redirect()->away($content->authorizeUrl($state));
    }

    public function callback(Request $request, TikTokContentService $content): RedirectResponse
    {
        $expected = (string) $request->session()->pull(self::STATE_KEY, '');
        $state = (string) $request->query('state', '');
        if ($expected === '' || ! hash_equals($expected, $state)) {
            return redirect()->route('settings.index')->with('error', 'Sesi otorisasi TikTok tidak valid atau kedaluwarsa. Klik "Sambungkan Akun TikTok" lagi.');
        }

        if ($request->query('error')) {
            return redirect()->route('settings.index')->with('error', 'TikTok membatalkan otorisasi: '.mb_substr((string) ($request->query('error_description') ?: $request->query('error')), 0, 200));
        }

        $code = trim((string) $request->query('code', ''));
        if ($code === '') {
            return redirect()->route('settings.index')->with('error', 'Callback TikTok tidak menyertakan parameter code.');
        }

        try {
            $content->exchangeCode($code);
        } catch (Throwable $e) {
            return redirect()->route('settings.index')->with('error', 'Gagal menyambungkan akun TikTok: '.$e->getMessage());
        }

        $res = $content->sync();

        return redirect()->route('settings.index')->with($res['ok'] ? 'success' : 'error', 'Akun TikTok tersambung. '.$res['message']);
    }

    public function sync(TikTokContentService $content): RedirectResponse
    {
        $res = $content->sync(force: true);

        return back()->with($res['ok'] ? 'success' : 'error', $res['message']);
    }

    public function disconnect(TikTokContentService $content): RedirectResponse
    {
        $content->disconnect();

        return back()->with('success', 'Akun TikTok (konten) diputuskan. Data video yang sudah tersimpan tetap ada.');
    }
}
