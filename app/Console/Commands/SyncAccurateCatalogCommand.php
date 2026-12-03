<?php

namespace App\Console\Commands;

use App\Services\AccurateInventoryService;
use Illuminate\Console\Command;

class SyncAccurateCatalogCommand extends Command
{
    protected $signature = 'accurate:sync-catalog';

    protected $description = 'Selaraskan Master SKU CRM dengan data katalog Accurate Online (PT Prima Indah Esthera).';

    public function handle(AccurateInventoryService $accurate): int
    {
        $res = $accurate->syncScreenshotBaseline();
        $this->info("Sinkron katalog Accurate selesai: {$res['updated']} SKU diperbarui, {$res['created']} item baru ditambahkan.");

        return self::SUCCESS;
    }
}
