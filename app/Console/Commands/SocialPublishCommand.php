<?php

namespace App\Console\Commands;

use App\Services\Social\SocialPublishService;
use Illuminate\Console\Command;

/**
 * Posting video terjadwal ke Instagram, Facebook, dan TikTok. Dijalankan tiap menit.
 * Hanya bekerja di server dengan SOCIAL_PUBLISH_ENABLED=true agar tidak terposting dua kali.
 */
class SocialPublishCommand extends Command
{
    protected $signature = 'crm:social-publish';

    protected $description = 'Posting video Content Planner ke Instagram, Facebook, dan TikTok sesuai jam jadwalnya';

    public function handle(SocialPublishService $publisher): int
    {
        if (! SocialPublishService::enabledHere()) {
            $this->info('[social.publish] dilewati: posting otomatis tidak diaktifkan di server ini (SOCIAL_PUBLISH_ENABLED).');

            return self::SUCCESS;
        }

        @set_time_limit(0);
        $stats = $publisher->run();
        $this->info("[social.publish] mulai={$stats['started']} tayang={$stats['published']} gagal={$stats['failed']} menunggu={$stats['waiting']} disiapkan={$stats['prepared']} ditahan={$stats['held']}");

        return self::SUCCESS;
    }
}
