<?php

namespace App\Console\Commands;

use App\Services\Not\NotGroupService;
use App\Services\Not\NotReportService;
use Illuminate\Console\Command;

/**
 * Grup NOT otomatis. Tiap menit: pastikan grup ada, jadikan video baru di grup Konten Video Baru sebagai
 * draf Content Planner, dan kirim link konten serta LIVE ke grup Laporan Konten dan Live.
 * Laporan terjadwal: --report untuk Masalah Teknis harian, --daily untuk Laporan Harian Junso, --evening untuk rekap sore, --weekly untuk Masalah Teknis mingguan.
 */
class NotGroupsCommand extends Command
{
    protected $signature = 'crm:not-groups
        {--report : Kirim laporan Masalah Teknis & kesehatan sistem harian (07.00 WIB)}
        {--daily : Kirim Laporan Harian Junso (pagi 08.00 WIB)}
        {--evening : Kirim rekap aktivitas harian sore (18.00 WIB) ke Laporan Harian Junso}
        {--weekly : Kirim laporan Masalah Teknis mingguan (Senin 08.00 WIB)}
        {--force : Kirim walau sudah terkirim pada periode ini}';

    protected $description = 'Kelola grup NOT otomatis: Asisten Harian (LIVE, konten, aktivitas), Masalah Teknis real-time, video konten baru, dan rekap rutin';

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
        if ($this->option('evening')) {
            $this->info($reports->sendEvening($force) ? 'Rekap aktivitas sore Laporan Harian Junso terkirim.' : 'Rekap aktivitas sore sudah terkirim hari ini atau grup belum ada.');

            return self::SUCCESS;
        }
        if ($this->option('weekly')) {
            $this->info($reports->sendWeeklyIt($force) ? 'Laporan IT mingguan terkirim.' : 'Laporan IT mingguan sudah terkirim minggu ini atau grup belum ada.');

            return self::SUCCESS;
        }

        $this->info('Video masuk Content Planner: '.$groups->importVideos());
        $this->info('Kabar konten dan LIVE terkirim: '.$reports->contentFeed());
        $this->info('Asisten Harian (LIVE, konten & aktivitas) terkirim: '.$reports->dailyLiveFeed());

        return self::SUCCESS;
    }
}
