<?php

namespace App\Services;

use App\Contracts\PaymentGatewayInterface;
use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Lapisan domain pembayaran otomatis di atas {@see PaymentGatewayInterface}.
 * Generik — tanpa menyebut brand/gateway tertentu (CLAUDE.md "Reusability").
 */
class PaymentService
{
    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly OrderNotifier $notifier,
    ) {}

    /**
     * URL halaman pembayaran untuk sebuah pesanan. Sesi dipakai ulang selama
     * masih tersimpan, belum kedaluwarsa, dan pesanan masih menunggu
     * pembayaran — supaya reload halaman konfirmasi tidak membuat sesi baru
     * di gateway tiap kali.
     *
     * @return array{url: string, expires_at: Carbon|null}
     */
    public function checkoutUrlFor(Order $order): array
    {
        $reusable = $order->status === OrderStatus::AwaitingPayment
            && is_string($order->payment_url) && $order->payment_url !== ''
            && ($order->payment_url_expires_at === null || $order->payment_url_expires_at->isFuture());

        if ($reusable) {
            return ['url' => $order->payment_url, 'expires_at' => $order->payment_url_expires_at];
        }

        $checkout = $this->gateway->createCheckout($order);

        $order->update([
            'payment_gateway' => 'doku',
            'payment_reference' => $checkout['reference'],
            'payment_url' => $checkout['url'],
            'payment_url_expires_at' => $checkout['expires_at'],
        ]);

        return ['url' => $checkout['url'], 'expires_at' => $checkout['expires_at']];
    }

    /**
     * Tandai pesanan lunas dari notifikasi gateway: menunggu_pembayaran →
     * diproses LANGSUNG (skip menunggu_verifikasi — tidak ada lagi bukti
     * manual untuk dicek admin, docs/business-rules.md §5). Dikunci ulang
     * dalam transaksi & idempoten: return false bila pesanan sudah tidak di
     * menunggu_pembayaran (gateway boleh mengirim notifikasi berulang).
     *
     * SENGAJA tidak lewat OrderStatus::canTransitionTo() — jalur ini khusus
     * webhook gateway (invoice_number + signature valid), bukan aksi admin.
     * Aksi admin "Terima Pembayaran" manual tetap dijaga terpisah oleh
     * assertTransition() di OrderManagementService, yang hanya mengizinkan
     * AwaitingVerification → Processing.
     */
    public function markPaid(Order $order): bool
    {
        $paid = (bool) DB::transaction(function () use ($order): bool {
            $fresh = Order::query()->whereKey($order->id)->lockForUpdate()->first();

            if ($fresh === null || $fresh->status !== OrderStatus::AwaitingPayment) {
                return false;
            }

            $fresh->update([
                'status' => OrderStatus::Processing,
                'paid_at' => now(),
            ]);

            return true;
        });

        if ($paid) {
            $this->notifier->paymentVerified($order);
        }

        return $paid;
    }
}
