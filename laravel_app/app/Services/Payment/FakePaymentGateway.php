<?php

namespace App\Services\Payment;

use App\Contracts\Payable;
use App\Contracts\PaymentGatewayInterface;
use App\Services\Shipping\FakeShippingProvider;
use Illuminate\Support\Carbon;

/**
 * Provider tiruan untuk pengembangan & test SEBELUM kredensial DOKU tersedia
 * (mirror {@see FakeShippingProvider}). Sesi pembayaran
 * dibuat deterministik tanpa memanggil API asli — pembayaran tetap perlu
 * ditandai lunas lewat webhook (atau manual di test), gateway ini TIDAK
 * menandai order lunas dengan sendirinya.
 */
class FakePaymentGateway implements PaymentGatewayInterface
{
    public function createCheckout(Payable $payable): array
    {
        $invoice = $payable->paymentInvoiceNumber();

        return [
            'url' => url('/dev/fake-payment/'.$invoice),
            'reference' => 'FAKE-'.$invoice,
            // Ikut batas yang sama seperti gateway asli supaya perilaku dev
            // tidak berbeda dari production (DOKU default 60 menit).
            'expires_at' => Carbon::now()->addMinutes($payable->paymentDueMinutes() ?? 60),
        ];
    }

    public function verifyNotificationSignature(string $rawBody, array $headers, string $requestPath): bool
    {
        return false;
    }

    public function parseNotification(string $rawBody): array
    {
        return ['invoice_number' => null, 'paid' => false, 'raw_status' => null];
    }
}
