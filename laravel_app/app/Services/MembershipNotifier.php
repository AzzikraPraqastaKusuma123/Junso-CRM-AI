<?php

namespace App\Services;

use App\Mail\MembershipActivatedMail;
use App\Mail\MembershipRejectedMail;
use App\Models\Membership;
use Illuminate\Support\Facades\Mail;

/**
 * Notifikasi email keanggotaan Junso Skin Club (aktivasi & penolakan).
 * Sejajar dengan OrderNotifier — dipanggil dari controller setelah perubahan.
 */
class MembershipNotifier
{
    public function activated(Membership $membership): void
    {
        $membership->loadMissing('user');
        Mail::to($membership->user->email)->send(new MembershipActivatedMail($membership));
    }

    public function rejected(Membership $membership, ?string $reason): void
    {
        $membership->loadMissing('user');
        Mail::to($membership->user->email)->send(new MembershipRejectedMail($membership, $reason));
    }
}
