<?php

namespace App\Console\Commands;

use App\Services\Not\NotGroupService;
use App\Services\Not\NotReportService;
use Illuminate\Console\Command;

/**
 * Grup NOT otomatis. Tiap menit: pastikan grup ada, jadikan video baru di grup Konten Video Baru sebagai
 * draf Content Planner, dan kirim link konten serta LIVE ke grup Laporan Konten dan Live.
 * Laporan terjadwal: --report untuk Maintenance IT harian, --daily untuk Laporan Harian Junso, --weekly untuk IT mingguan.
 */
class NotGroupsCommand extends Command
{
    protected $signature = 'crm:not-groups
        {--report : Kirim laporan Maintenance IT harian}
        {--daily : Kirim Laporan Harian Junso}
        {--weekly : Kirim laporan Maintenance IT mingguan}
        {--force : Kirim walau sudah terkirim pada periode ini}';

    protected $description = 'Kelola grup NOT otomatis: laporan harian, konten dan LIVE, video konten baru, dan Maintenance IT';

    public function handle(NotGroupService $groups, NotReportService $reports): int
    {
        $groups->ensure();
        $force = (bool) $this->option('force');

        if ($this->option('report')) {
            $this->info($groups->sendItReport($force) ? 'Laporan IT harian terkirim.' : 'Laporan IT harian sudah terkirim hari ini atau grup belum ada.');

            return self::SUCCESS;
        }
        if ($this->option('daily')) {
            $this->info($reports->sendDaily($force) ? 'Laporan Harian Junso terkirim.' : 'Laporan Harian Junso sudah terkirim hari ini atau grup belum ada.');

            return self::SUCCESS;
        }
        if ($this->option('weekly')) {
            $this->info($reports->sendWeeklyIt($force) ? 'Laporan IT mingguan terkirim.' : 'Laporan IT mingguan sudah terkirim minggu ini atau grup belum ada.');

            return self::SUCCESS;
        }

        $this->info('Video masuk Content Planner: '.$groups->importVideos());
        $this->info('Kabar konten dan LIVE terkirim: '.$reports->contentFeed());

        return self::SUCCESS;
    }
}
