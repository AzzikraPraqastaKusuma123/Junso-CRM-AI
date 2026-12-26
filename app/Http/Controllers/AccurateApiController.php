<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Services\AccurateApiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AccurateApiController extends Controller
{
    private const OAUTH_STATE_KEY = 'accurate_oauth_state';

    public function status(AccurateApiService $accurate): JsonResponse
    {
        return response()->json(['ok' => true] + $accurate->status());
    }

    public function redirect(Request $request, AccurateApiService $accurate): RedirectResponse
    {
        $state = Str::random(40);
        $request->session()->put(self::OAUTH_STATE_KEY, $state);
        $url = $accurate->authorizationUrl(url('/auth/accurate/callback'));
        if ($url === null) {
            $request->session()->forget(self::OAUTH_STATE_KEY);

            return redirect()->to($this->landingPath($request))
                ->with('error', 'Isi Client ID dan Client Secret Accurate Online terlebih dahulu di Setelan API.');
        }

        $sep = str_contains($url, '?') ? '&' : '?';

        return redirect()->away($url.$sep.'state='.rawurlencode($state));
    }

    public function callback(Request $request, AccurateApiService $accurate): RedirectResponse
    {
        $target = $this->landingPath($request);
        $expectedState = (string) $request->session()->pull(self::OAUTH_STATE_KEY, '');
        $givenState = trim((string) $request->query('state', ''));
        if ($expectedState !== '' && ($givenState === '' || ! hash_equals($expectedState, $givenState))) {
            return redirect()->to($target)->with('error', 'Sesi otorisasi Accurate Online tidak valid atau kedaluwarsa. Coba sambungkan ulang.');
        }

        $code = trim((string) $request->query('code', ''));
        if ($code === '') {
            return redirect()->to($target)->with('error', 'Kode otorisasi Accurate Online tidak ditemukan.');
        }

        $res = $accurate->exchangeCode($code, url('/auth/accurate/callback'));

        return redirect()->to($target)->with($res['ok'] ? 'success' : 'error', $res['message']);
    }

    private function landingPath(Request $request): string
    {
        return $request->user()?->userRole() === UserRole::Administrator ? '/settings' : '/accurate';
    }

    public function pullCashBank(Request $request, AccurateApiService $accurate): JsonResponse
    {
        $res = $accurate->pullCashBankBalances($request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function pushInvoices(Request $request, AccurateApiService $accurate): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['required', 'date'],
        ]);

        $res = $accurate->pushDailySalesInvoices((string) $validated['date'], $request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }
}
