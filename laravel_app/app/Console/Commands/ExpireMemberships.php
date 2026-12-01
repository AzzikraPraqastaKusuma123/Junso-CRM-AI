<?php

namespace App\Console\Commands;

use App\Enums\MembershipStatus;
use App\Models\Membership;
use Illuminate\Console\Command;

/**
 * Tandai keanggotaan Junso Skin Club yang sudah lewat masa berlaku sebagai
 * `expired`. Benefit (diskon/kartu) sudah otomatis mati lewat cek expires_at,
 * command ini menjaga status di DB tetap akurat. Dijadwalkan harian.
 */
class ExpireMemberships extends Command
{
    protected $signature = 'memberships:expire';

    protected $description = 'Tandai keanggotaan Skin Club yang melewati masa berlaku sebagai kedaluwarsa';

    public function handle(): int
    {
        $count = Membership::query()
            ->where('status', MembershipStatus::Active->value)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->update(['status' => MembershipStatus::Expired->value]);

        $this->info("Keanggotaan kedaluwarsa: {$count}.");

        return self::SUCCESS;
    }
}
