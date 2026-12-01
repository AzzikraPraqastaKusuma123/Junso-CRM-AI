<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentProofStatus;
use App\Models\Order;
use App\Models\PaymentProof;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Upload & penyimpanan bukti transfer manual. File disimpan privat di
 * storage/app/private/payment-proofs (disk 'local'); hanya diakses admin via
 * route ber-auth (docs/business-rules.md §5).
 */
class PaymentProofService
{
    private const DISK = 'local';

    private const DIR = 'payment-proofs';

    /**
     * Simpan bukti bayar lalu pindahkan pesanan ke "menunggu_verifikasi".
     * Hanya boleh saat pesanan masih "menunggu_pembayaran" (termasuk setelah
     * bukti sebelumnya ditolak admin).
     *
     * @throws ValidationException
     */
    public function upload(Order $order, UploadedFile $file): PaymentProof
    {
        if ($order->status !== OrderStatus::AwaitingPayment) {
            throw ValidationException::withMessages([
                'proof' => 'Bukti pembayaran tidak dapat diunggah untuk status pesanan ini.',
            ]);
        }

        $path = $file->store(self::DIR, self::DISK);

        $proof = $order->paymentProofs()->create([
            'file_path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'status' => PaymentProofStatus::Pending,
        ]);

        $order->update(['status' => OrderStatus::AwaitingVerification]);

        return $proof;
    }
}
