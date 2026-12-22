<?php

namespace App\Console\Commands;

use App\Services\Social\Broadcast\BroadcastPublishService;
use App\Services\Social\SocialPublishService;
use Illuminate\Console\Command;

/** Posting foto, carousel, teks, dan pengumuman LIVE tepat pada jamnya. Hanya di server SOCIAL_PUBLISH_ENABLED=true. */
class BroadcastPublishCommand extends Command
{
    protected $signature = 'crm:broadcast-publish';

    protected $description = 'Posting foto, carousel, teks, dan pengumuman LIVE yang sudah disetujui tim';

    public function handle(BroadcastPublishService $publisher): int
    {
        if (! SocialPublishService::enabledHere()) {
            $this->info('[broadcast.publish] dilewati: posting otomatis tidak diaktifkan di server ini (SOCIAL_PUBLISH_ENABLED).');

            return self::SUCCESS;
        }

        @set_time_limit(0);
        $stats = $publisher->run();
        $this->info("[broadcast.publish] mulai={$stats['started']} tayang={$stats['published']} gagal={$stats['failed']} menunggu={$stats['waiting']}");

        return self::SUCCESS;
    }
}
