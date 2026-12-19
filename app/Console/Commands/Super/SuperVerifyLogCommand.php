<?php

namespace App\Console\Commands\Super;

/**
 * Periksa keutuhan catatan tindakan. Karena tiap baris membawa sidik rantai
 * dari baris sebelumnya, perintah ini bisa memastikan tidak ada satu baris pun
 * yang diubah atau dihapus diam-diam. Inilah yang membuat "tercatat" sungguhan.
 */
class SuperVerifyLogCommand extends SuperCommand
{
    protected $signature = 'super:verify-log';

    protected $description = 'Periksa keutuhan catatan tindakan (rantai hash)';

    public function handle(): int
    {
        $this->banner('Periksa Catatan');

        if (! $this->unlock()) {
            return self::FAILURE;
        }

        $total = $this->vault()->auditCount();
        $problems = $this->vault()->verifyAudit();

        $this->newLine();
        $this->detail('Baris diperiksa', (string) $total);

        if ($problems === []) {
            $this->newLine();
            $this->components->info('Catatan utuh. Tidak ada tanda perubahan atau penghapusan.');

            $this->vault()->audit('PERIKSA_CATATAN', "baris={$total} hasil=utuh");

            return self::SUCCESS;
        }

        $this->newLine();
        $this->components->error('Catatan TIDAK utuh. Ada tanda perubahan atau penghapusan:');
        foreach ($problems as $p) {
            $this->line('  <fg=red>-</> '.$p);
        }
        $this->newLine();

        $this->vault()->audit('PERIKSA_CATATAN', "baris={$total} hasil=RUSAK masalah=".count($problems));

        return self::FAILURE;
    }
}
