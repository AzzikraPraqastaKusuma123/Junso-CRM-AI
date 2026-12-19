<?php

namespace App\Console\Commands\Super;

use App\Models\User;

/**
 * Ringkasan keadaan: aplikasi terbuka atau tertutup, nama database, jumlah
 * pengguna aktif, dan beberapa catatan tindakan terakhir.
 */
class SuperStatusCommand extends SuperCommand
{
    protected $signature = 'super:status';

    protected $description = 'Lihat keadaan superadmin, aplikasi, dan database';

    public function handle(): int
    {
        if (! $this->unlock()) {
            return self::FAILURE;
        }

        $vault = $this->vault();
        $down = $this->laravel->isDownForMaintenance();

        $this->newLine();
        $this->line('  Aplikasi   : '.($down ? 'TERTUTUP (mode tutup aktif)' : 'terbuka'));
        $this->line('  Database   : '.$vault->currentDatabaseName());
        $this->line('  Pengguna   : '.User::count().' total, '.User::where('is_active', true)->count().' aktif');
        $this->line('  Kunci      : tersimpan di '.$vault->keyPath());
        $this->line('  Catatan    : '.$vault->auditPath());

        $recent = $vault->readAudit(5);
        $this->newLine();
        $this->line('  5 tindakan terakhir:');
        if ($recent === []) {
            $this->line('    (belum ada)');
        } else {
            foreach ($recent as $row) {
                $this->line('    '.$row);
            }
        }
        $this->newLine();

        $vault->audit('STATUS');

        return self::SUCCESS;
    }
}
