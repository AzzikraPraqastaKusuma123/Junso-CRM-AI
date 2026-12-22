<?php

namespace App\Console\Commands;

use App\Services\Social\SocialInsightService;
use Illuminate\Console\Command;

/** Ambil angka performa konten Instagram, Facebook, dan Threads yang tayang lewat CRM. Hanya membaca, tiap jam. */
class SocialInsightsCommand extends Command
{
    protected $signature = 'crm:social-insights';

    protected $description = 'Ambil views, likes, komentar, dan share konten Instagram, Facebook, dan Threads';

    public function handle(SocialInsightService $insights): int
    {
        $r = $insights->sync();
        $blocked = $r['blocked'] === [] ? '-' : implode(',', $r['blocked']);
        $this->info("[social.insights] diperbarui={$r['synced']} gagal={$r['failed']} izin_belum_ada={$blocked}");

        return self::SUCCESS;
    }
}
