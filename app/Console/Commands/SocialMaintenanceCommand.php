<?php

namespace App\Console\Commands;

use App\Services\Social\MetaConnectionService;
use App\Services\Social\SocialVideoCleanup;
use App\Services\Social\ThreadsConnectionService;
use Illuminate\Console\Command;

/**
 * Perawatan posting otomatis, dijalankan tiap jam:
 * cek token Meta agar masalah ketahuan sebelum jam posting, lalu hapus file video
 * yang sudah tidak dibutuhkan agar ruang hosting tidak penuh.
 */
class SocialMaintenanceCommand extends Command
{
    protected $signature = 'crm:social-maintenance';

    protected $description = 'Cek token Meta dan Threads lalu hapus file video posting otomatis yang sudah tidak dibutuhkan';

    public function handle(MetaConnectionService $meta, ThreadsConnectionService $threads, SocialVideoCleanup $cleanup): int
    {
        $describe = fn (?bool $health): string => match ($health) {
            true => 'valid',
            false => 'DITOLAK, perlu sambungkan ulang',
            null => 'tidak dicek',
        };
        $label = $describe($meta->checkHealth());
        $threadsLabel = $describe($threads->checkHealth());

        $stats = $cleanup->run();
        $this->info("[social.maintenance] token_meta={$label} token_threads={$threadsLabel} video_selesai={$stats['finished']} file_yatim={$stats['orphans']} potongan={$stats['chunks']}");

        return self::SUCCESS;
    }
}
