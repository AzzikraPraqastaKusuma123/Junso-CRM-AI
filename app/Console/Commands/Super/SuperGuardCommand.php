<?php

namespace App\Console\Commands\Super;

/**
 * Setel atau hapus KUNCI KEDUA, lapis tambahan khusus tindakan merusak
 * (super:wipe, super:restore, super:disable --all). Bila kunci kedua disetel,
 * tindakan merusak wajib mengetik kunci utama DAN kunci kedua.
 */
class SuperGuardCommand extends SuperCommand
{
    protected $signature = 'super:guard {--clear : Hapus kunci kedua}';

    protected $description = 'Setel atau hapus kunci kedua untuk tindakan merusak';

    public function handle(): int
    {
        $this->banner('Kunci Kedua');

        if (! $this->unlock()) {
            return self::FAILURE;
        }

        if ($this->option('clear')) {
            $this->vault()->clearSecondKey();
            $this->record('KUNCI_KEDUA_DIHAPUS', notify: false);
            $this->components->info('Kunci kedua dihapus. Tindakan merusak kembali cukup dengan kunci utama dan kalimat penegasan.');

            return self::SUCCESS;
        }

        $new = (string) $this->secret('Kunci kedua baru (minimal 8 karakter)');
        if (strlen($new) < 8) {
            $this->components->error('Kunci terlalu pendek. Minimal 8 karakter.');

            return self::FAILURE;
        }

        if ($new !== (string) $this->secret('Ulangi kunci kedua')) {
            $this->components->error('Kunci tidak sama. Dibatalkan.');

            return self::FAILURE;
        }

        $this->vault()->setSecondKey($new);
        $this->record('KUNCI_KEDUA_DISETEL', notify: false);
        $this->components->info('Kunci kedua tersimpan. Mulai sekarang tindakan merusak minta kunci ini juga.');

        return self::SUCCESS;
    }
}
