<?php

namespace App\Mail;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OrderCreatedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * @param  list<array{bank: string, account_number: string, account_holder: string}>  $bankAccounts
     */
    public function __construct(public Order $order, public array $bankAccounts) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Pesanan {$this->order->order_number} Diterima: Instruksi Pembayaran",
        );
    }

    public function content(): Content
    {
        return new Content(view: 'mail.orders.created');
    }
}
