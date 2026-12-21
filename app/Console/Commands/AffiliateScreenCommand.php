<?php

namespace App\Console\Commands;

use App\Services\Agents\AffiliateScreeningService;
use Illuminate\Console\Command;

/**
 * Nilai pendaftar affiliate baru dari screenshot dengan AI. Hasil hanya rekomendasi;
 * tim yang menerima atau menolak di menu Operasional dan Affiliate.
 */
class AffiliateScreenCommand extends Command
{
    protected $signature = 'crm:affiliate-screen';

    protected $description = 'Nilai pendaftar affiliate baru dengan AI dan bunyikan lonceng untuk pendaftar Prioritas';

    public function handle(AffiliateScreeningService $service): int
    {
        $this->info('Pendaftar affiliate dinilai: '.$service->screenPending());

        return self::SUCCESS;
    }
}
