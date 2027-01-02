<?php

namespace App\Console\Commands;

use App\Services\ContentPlannerLinkService;
use Illuminate\Console\Command;

/** Isi link postingan Jadwal Konten NOT yang masih kosong, lalu antrekan analisis AI 24 jam setelah tayang. */
class ContentPlannerLinksCommand extends Command
{
    protected $signature = 'crm:content-planner-links';

    protected $description = 'Sambungkan Jadwal Konten dengan konten yang tayang dan antrekan analisis otomatis';

    public function handle(ContentPlannerLinkService $links): int
    {
        $done = $links->syncLinks();
        $queued = $links->queueAutoAnalyses();
        $this->info(sprintf('Link dari Upload Konten %d, dicocokkan otomatis %d, disambungkan %d, analisis otomatis %d.', $done['upload'], $done['auto'], $done['linked'], $queued));

        return self::SUCCESS;
    }
}
