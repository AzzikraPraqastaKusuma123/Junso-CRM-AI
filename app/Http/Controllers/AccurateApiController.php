<?php

namespace App\Http\Controllers;

use App\Services\AccurateApiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AccurateApiController extends Controller
{
    public function status(AccurateApiService $accurate): JsonResponse
    {
        return response()->json(['ok' => true] + $accurate->status());
    }

    public function redirect(AccurateApiService $accurate): RedirectResponse
    {
        $url = $accurate->authorizationUrl(url('/auth/accurate/callback'));
        if ($url === null) {
            return redirect()->to('/settings')->with('error', 'Isi Client ID dan Client Secret Accurate Online terlebih dahulu di Setelan API.');
        }

        return redirect()->away($url);
    }

    public function callback(Request $request, AccurateApiService $accurate): RedirectResponse
    {
        $code = trim((string) $request->query('code', ''));
        if ($code === '') {
            return redirect()->to('/accurate')->with('error', 'Kode otorisasi Accurate Online tidak ditemukan.');
        }

        $res = $accurate->exchangeCode($code, url('/auth/accurate/callback'));

        return redirect()->to('/accurate')->with($res['ok'] ? 'success' : 'error', $res['message']);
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
