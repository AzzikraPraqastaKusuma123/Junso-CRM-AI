<?php

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\UploadPaymentProofRequest;
use App\Models\Order;
use App\Services\PaymentProofService;
use Illuminate\Http\RedirectResponse;

class PaymentController extends Controller
{
    public function __construct(private PaymentProofService $proofs) {}

    public function store(UploadPaymentProofRequest $request, Order $order): RedirectResponse
    {
        $this->proofs->upload($order, $request->file('proof'));

        return redirect()
            ->route('checkout.confirmation', $order)
            ->with('success', 'Bukti pembayaran terkirim. Pesanan Anda sedang diverifikasi.');
    }
}
