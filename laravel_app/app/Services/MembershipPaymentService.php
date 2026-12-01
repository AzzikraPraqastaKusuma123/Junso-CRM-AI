<?php

namespace App\Services;

use App\Contracts\PaymentGatewayInterface;
use App\Enums\MembershipStatus;
use App\Models\Membership;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Lapisan domain pembayaran otomatis untuk iuran Skin Club, di atas
 * {@see PaymentGatewayInterface} — mirror {@see PaymentService} (untuk Order),
 * dipisah karena "apa yang terjadi setelah lunas" beda (aktifkan keanggotaan,
 * bukan ubah status pesanan). Lihat CLAUDE.md "Reusability".
 */
class MembershipPaymentService
{
    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly MembershipApplicationService $applications,
        private readonly MembershipNotifier $notifier,
    ) {}

    /**
     * @return array{url: string, expires_at: Carbon|null}
     */
    public function checkoutUrlFor(Membership $membership): array
    {
        $reusable = $membership->status === MembershipStatus::Pending
            && is_string($membership->payment_url) && $membership->payment_url !== ''
            && ($membership->payment_url_expires_at === null || $membership->payment_url_expires_at->isFuture());

        if ($reusable) {
            return ['url' => $membership->payment_url, 'expires_at' => $membership->payment_url_expires_at];
        }

        $checkout = $this->gateway->createCheckout($membership);

        $membership->update([
            'payment_gateway' => 'doku',
            'payment_reference' => $checkout['reference'],
            'payment_url' => $checkout['url'],
            'payment_url_expires_at' => $checkout['expires_at'],
        ]);

        return ['url' => $checkout['url'], 'expires_at' => $checkout['expires_at']];
    }

    /**
     * Tandai iuran lunas dari notifikasi gateway & aktifkan keanggotaan
     * langsung (skip verifikasi admin manual) — mirror
     * {@see PaymentService::markPaid()}. Idempoten: return false bila
     * keanggotaan sudah tidak pending (gateway boleh mengirim notifikasi
     * berulang).
     */
    public function markPaid(Membership $membership): bool
    {
        $paid = (bool) DB::transaction(function () use ($membership): bool {
            $fresh = Membership::query()->whereKey($membership->id)->lockForUpdate()->first();

            if ($fresh === null || $fresh->status !== MembershipStatus::Pending) {
                return false;
            }

            $fresh->paid_at = now();
            $this->applications->activateFromPayment($fresh);

            return true;
        });

        if ($paid) {
            $this->notifier->activated($membership->fresh());
        }

        return $paid;
    }
}
