<?php

namespace App\Console\Commands;

use App\Services\Social\GoogleSheetsSyncService;
use Illuminate\Console\Command;

/** Isi ulang Google Sheets jadwal konten, tab Meta dan TikTok. Tidak melakukan apa pun bila belum disambungkan. */
class JadwalSheetCommand extends Command
{
    protected $signature = 'crm:jadwal-sheet';

    protected $description = 'Perbarui Google Sheets jadwal konten dari CRM';

    public function handle(GoogleSheetsSyncService $sync): int
    {
        if (! $sync->ready()) {
            $this->line('Google Sheets jadwal konten belum disambungkan.');

            return self::SUCCESS;
        }
        if ($sync->push()) {
            $this->info('Google Sheets jadwal konten diperbarui.');

            return self::SUCCESS;
        }
        $this->error('Gagal: '.($sync->status()['error'] ?? 'tidak diketahui'));

        return self::FAILURE;
    }
}
