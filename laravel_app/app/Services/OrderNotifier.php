<?php

namespace App\Services;

use App\Mail\AdminNewOrderMail;
use App\Mail\OrderCreatedMail;
use App\Mail\OrderShippedMail;
use App\Mail\PaymentRejectedMail;
use App\Mail\PaymentVerifiedMail;
use App\Models\Order;
use Illuminate\Support\Facades\Mail;

/**
 * Satu tempat untuk seluruh notifikasi email siklus pesanan
 * (docs/business-rules.md §9). Dipanggil SETELAH transaksi DB commit agar
 * email tidak terkirim untuk perubahan yang batal.
 */
class OrderNotifier
{
    public function __construct(private SettingsService $settings) {}

    public function created(Order $order): void
    {
        $order->loadMissing('user', 'items');

        Mail::to($order->user->email)->send(
            new OrderCreatedMail($order, $this->settings->get('bank_accounts'))
        );

        $adminEmail = $this->settings->get('admin_notification_email');

        if (is_string($adminEmail) && $adminEmail !== '') {
            Mail::to($adminEmail)->send(new AdminNewOrderMail($order));
        }
    }

    public function paymentVerified(Order $order): void
    {
        $order->loadMissing('user', 'items');
        Mail::to($order->user->email)->send(new PaymentVerifiedMail($order));
    }

    public function paymentRejected(Order $order, ?string $reason): void
    {
        $order->loadMissing('user');
        Mail::to($order->user->email)->send(new PaymentRejectedMail($order, $reason));
    }

    public function shipped(Order $order): void
    {
        $order->loadMissing('user');
        Mail::to($order->user->email)->send(new OrderShippedMail($order));
    }
}
