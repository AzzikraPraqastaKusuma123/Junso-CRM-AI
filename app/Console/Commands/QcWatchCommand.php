<?php

namespace App\Console\Commands;

use App\Services\Agents\QcService;
use Illuminate\Console\Command;

/**
 * Peringatan QC untuk Elisya dan Neneng: pesanan menjelang cutoff,
 * serah-terima belum tercatat, dan komplain berulang pada SKU dan batch sama.
 */
class QcWatchCommand extends Command
{
    protected $signature = 'crm:qc-watch';

    protected $description = 'Tarik pesanan TikTok ke antrean QC, periksa paket QC menjelang cutoff dan komplain berulang, lalu bunyikan lonceng penerima';

    public function handle(QcService $qc): int
    {
        $import = $qc->importPlatformOrders();
        if ($import['created'] > 0 || $import['held'] > 0) {
            $this->info("Pesanan TikTok masuk antrean QC: {$import['created']}, ditahan karena batal: {$import['held']}");
        }
        $sent = $qc->notify();
        $this->info($sent === 0 ? 'Tidak ada peringatan QC baru.' : "Peringatan QC dikirim: {$sent}");

        return self::SUCCESS;
    }
}
