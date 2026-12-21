<?php

namespace App\Console\Commands;

use App\Services\Agents\AiScheduleService;
use Illuminate\Console\Command;

/**
 * Samakan status Jadwal AI dengan mesin posting, agar brief Asisten Konten
 * otomatis menjadi tayang begitu platform mengonfirmasi.
 */
class JadwalAiSyncCommand extends Command
{
    protected $signature = 'crm:jadwal-ai-sync';

    protected $description = 'Samakan status Jadwal AI dengan jadwal posting dan brief Asisten Konten';

    public function handle(AiScheduleService $service): int
    {
        $this->info('Rencana Jadwal AI dicek: '.$service->syncOpen());

        return self::SUCCESS;
    }
}
