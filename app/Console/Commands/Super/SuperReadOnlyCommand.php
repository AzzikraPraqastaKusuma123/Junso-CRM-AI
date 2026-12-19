<?php

namespace App\Console\Commands\Super;

/**
 * Nyalakan mode baca-saja: pengguna tetap bisa membuka dan melihat halaman,
 * tetapi semua perubahan data (simpan, hapus, ubah) ditolak. Pilihan di tengah
 * antara terbuka penuh dan tertutup total. Dimatikan dengan super:write.
 */
class SuperReadOnlyCommand extends SuperCommand
{
    protected $signature = 'super:readonly {catatan? : Pesan yang ditampilkan saat ada yang mencoba mengubah data}';

    protected $description = 'Nyalakan mode baca-saja untuk seluruh aplikasi';

    public function handle(): int
    {
        $this->banner('Mode Baca-saja');

        if (! $this->unlock()) {
            return self::FAILURE;
        }

        $note = trim((string) ($this->argument('catatan') ?? ''));
        $this->vault()->setReadOnly($note);

        $this->record('MODE_BACA_SAJA_NYALA', $note !== '' ? 'catatan='.$note : '');
        $this->components->info('Mode baca-saja menyala. Pengguna bisa melihat tapi tidak bisa mengubah data. Matikan dengan: php artisan super:write');

        return self::SUCCESS;
    }
}
