<?php

namespace App\Http\Controllers;

use App\Services\Social\MetaConnectionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sambungkan Halaman Facebook dan Instagram Bisnis Junso lewat Facebook Login (khusus Administrator).
 */
class MetaConnectionController extends Controller
{
    private const STATE_KEY = 'meta_oauth_state';

    public function connect(Request $request, MetaConnectionService $meta): RedirectResponse
    {
        if (! $meta->isConfigured()) {
            return redirect()->route('settings.index')->with('error', 'Isi App ID dan App Secret Meta di bagian "Meta: Facebook dan Instagram" lalu simpan terlebih dahulu.');
        }

        $state = Str::random(40);
        $request->session()->put(self::STATE_KEY, $state);

        return redirect()->away($meta->authorizeUrl($state));
    }

    public function callback(Request $request, MetaConnectionService $meta): RedirectResponse
    {
        $expected = (string) $request->session()->pull(self::STATE_KEY, '');
        $state = (string) $request->query('state', '');
        if ($expected === '' || ! hash_equals($expected, $state)) {
            return redirect()->route('settings.index')->with('error', 'Sesi login Meta tidak valid atau kedaluwarsa. Klik "Sambungkan Meta" lagi.');
        }

        if ($request->query('error')) {
            return redirect()->route('settings.index')->with('error', 'Meta membatalkan login: '.mb_substr((string) ($request->query('error_description') ?: $request->query('error')), 0, 200));
        }

        $code = trim((string) $request->query('code', ''));
        if ($code === '') {
            return redirect()->route('settings.index')->with('error', 'Callback Meta tidak menyertakan parameter code.');
        }

        try {
            $meta->exchangeCode($code);
        } catch (Throwable $e) {
            return redirect()->route('settings.index')->with('error', 'Gagal menyambungkan Meta: '.$e->getMessage());
        }

        $status = $meta->status();
        $msg = 'Meta tersambung ke Halaman '.$status['page_name'].'.';
        $msg .= $status['ig_username']
            ? ' Instagram @'.$status['ig_username'].' siap dipakai.'
            : ' Halaman ini belum terhubung ke akun Instagram Bisnis, jadi baru Facebook yang bisa diposting.';

        return redirect()->route('settings.index')->with('success', $msg);
    }

    public function selectPage(Request $request, MetaConnectionService $meta): RedirectResponse
    {
        $data = $request->validate(['page_id' => ['required', 'string', 'max:64']]);

        try {
            $meta->selectPage($data['page_id']);
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Halaman Facebook untuk posting otomatis diganti.');
    }

    public function disconnect(MetaConnectionService $meta): RedirectResponse
    {
        $meta->disconnect();

        return back()->with('success', 'Sambungan Meta diputuskan. Jadwal posting Facebook dan Instagram akan gagal sampai disambungkan lagi.');
    }
}
