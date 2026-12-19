<?php

namespace App\Console\Commands\Super;

/**
 * Setel kunci superadmin pertama kali, atau ganti kunci lama dengan yang baru.
 * Untuk mengganti, kunci lama harus diketahui dulu.
 */
class SuperSetupCommand extends SuperCommand
{
    protected $signature = 'super:setup';

    protected $description = 'Setel atau ganti kunci rahasia superadmin';

    public function handle(): int
    {
        $vault = $this->vault();
        $first = ! $vault->isConfigured();

        $this->banner($first ? 'Setel Kunci Pertama' : 'Ganti Kunci');

        if (! $first) {
            $this->components->warn('Superadmin sudah pernah disiapkan. Masukkan kunci lama untuk menggantinya.');
            if (! $this->unlock()) {
                return self::FAILURE;
            }
        }

        $new = (string) $this->secret('Kunci baru superadmin (minimal 8 karakter)');
        if (strlen($new) < 8) {
            $this->components->error('Kunci terlalu pendek. Minimal 8 karakter.');

            return self::FAILURE;
        }

        if ($new !== (string) $this->secret('Ulangi kunci baru')) {
            $this->components->error('Kunci tidak sama. Dibatalkan.');

            return self::FAILURE;
        }

        $vault->setKey($new);
        $vault->audit($first ? 'SETUP' : 'GANTI_KUNCI');

        $this->newLine();
        $this->components->info('Kunci superadmin tersimpan.');
        $this->components->warn('Simpan baik-baik. Kalau lupa, kunci tidak bisa dipulihkan dan harus disetel ulang lewat akses server.');

        return self::SUCCESS;
    }
}
