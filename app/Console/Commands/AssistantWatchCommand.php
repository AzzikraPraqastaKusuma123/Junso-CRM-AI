<?php

namespace App\Console\Commands;

use App\Services\Assistant\AssistantWatchService;
use Illuminate\Console\Command;

/**
 * Peringatan proaktif AI asisten: transfer menunggu verifikasi, Skin Club
 * menunggu, grup WA belum dibalas, dan penjualan harian turun.
 */
class AssistantWatchCommand extends Command
{
    protected $signature = 'crm:assistant-watch';

    protected $description = 'Periksa hal yang perlu ditindak dan bunyikan lonceng Owner dan Admin';

    public function handle(AssistantWatchService $watch): int
    {
        $sent = $watch->run();
        $this->info($sent === [] ? 'Tidak ada peringatan baru.' : 'Peringatan dikirim: '.implode(', ', $sent));

        return self::SUCCESS;
    }
}
