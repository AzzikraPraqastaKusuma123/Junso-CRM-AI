<?php

namespace App\Mail;

use App\Models\Membership;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class MembershipRejectedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public Membership $membership, public ?string $reason) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Pendaftaran Junso Skin Club',
        );
    }

    public function content(): Content
    {
        return new Content(view: 'mail.membership.rejected');
    }
}
