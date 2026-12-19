<?php

namespace App\Console\Commands\Super;

/**
 * Matikan mode baca-saja: aplikasi kembali bisa menyimpan perubahan data.
 */
class SuperWriteCommand extends SuperCommand
{
    protected $signature = 'super:write';

    protected $description = 'Matikan mode baca-saja (aplikasi bisa mengubah data lagi)';

    public function handle(): int
    {
        $this->banner('Matikan Baca-saja');

        if (! $this->unlock()) {
            return self::FAILURE;
        }

        if (! $this->vault()->isReadOnly()) {
            $this->components->warn('Mode baca-saja memang tidak sedang menyala.');

            return self::SUCCESS;
        }

        $this->vault()->clearReadOnly();
        $this->record('MODE_BACA_SAJA_MATI');
        $this->components->info('Mode baca-saja dimatikan. Aplikasi bisa mengubah data lagi.');

        return self::SUCCESS;
    }
}
