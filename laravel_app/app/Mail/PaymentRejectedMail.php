<?php

namespace App\Mail;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PaymentRejectedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public Order $order, public ?string $reason = null) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Bukti Pembayaran Ditolak: Pesanan {$this->order->order_number}",
        );
    }

    public function content(): Content
    {
        return new Content(view: 'mail.orders.payment-rejected');
    }
}
