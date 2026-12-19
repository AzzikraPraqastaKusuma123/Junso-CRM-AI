<?php

namespace App\Console\Commands\Super;

/**
 * Tampilkan catatan tindakan superadmin. Catatan ini hanya bisa dibaca lewat
 * perintah ini, tidak lewat aplikasi web, dan tidak bisa dihapus dari dalam aplikasi.
 */
class SuperLogCommand extends SuperCommand
{
    protected $signature = 'super:log {--lines=100 : Jumlah baris terakhir yang ditampilkan}';

    protected $description = 'Baca catatan tindakan superadmin';

    public function handle(): int
    {
        if (! $this->unlock()) {
            return self::FAILURE;
        }

        $lines = max(1, (int) $this->option('lines'));
        $rows = $this->vault()->readAudit($lines);

        $this->newLine();
        if ($rows === []) {
            $this->line('  (catatan masih kosong)');
        } else {
            foreach ($rows as $row) {
                $this->line('  '.$row);
            }
        }
        $this->newLine();

        return self::SUCCESS;
    }
}
