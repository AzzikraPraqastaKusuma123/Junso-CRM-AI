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
        $this->banner('Catatan Tindakan');

        if (! $this->unlock()) {
            return self::FAILURE;
        }

        $lines = max(1, (int) $this->option('lines'));
        $rows = $this->vault()->readAudit($lines);

        $this->newLine();
        if ($rows === []) {
            $this->line('  <fg=gray>(catatan masih kosong)</>');
        } else {
            foreach ($rows as $row) {
                $this->line('  <fg=gray>-</> '.$row);
            }
            $this->newLine();
            $this->components->info(count($rows).' baris terakhir');
        }
        $this->newLine();

        return self::SUCCESS;
    }
}
