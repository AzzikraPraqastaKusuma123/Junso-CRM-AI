<?php

namespace App\Console\Commands\Super;

use App\Models\User;
use App\Support\SuperAdmin\Vault;
use Illuminate\Console\Command;

/**
 * Induk semua perintah superadmin.
 *
 * Menyediakan gerbang kunci rahasia, pencarian pengguna, dan helper tampilan
 * (banner berbingkai, baris detail, label status). Perintah superadmin HANYA
 * berjalan di CMD; tidak ada rute web yang memanggilnya.
 */
abstract class SuperCommand extends Command
{
    protected function vault(): Vault
    {
        return app(Vault::class);
    }

    /**
     * Banner berbingkai di atas setiap perintah, supaya jelas bahwa ini
     * konsol superadmin.
     */
    protected function banner(string $title): void
    {
        // Pakai aturan garis "=" ASCII: selalu tampil di CMD, PowerShell, dan
        // Terminal apa pun. Karakter garis kotak Unicode bisa rontok di code
        // page Windows lama, jadi sengaja dihindari.
        $rule = str_repeat('=', 54);

        $this->newLine();
        $this->line('  <fg=bright-red;options=bold>'.$rule.'</>');
        $this->line('  <fg=bright-red;options=bold>  SUPERADMIN</>   <options=bold>'.$title.'</>');
        $this->line('  <fg=bright-red;options=bold>'.$rule.'</>');
        $this->line('  <fg=gray>  kendali penuh lewat CMD · setiap tindakan tercatat</>');
        $this->newLine();
    }

    /**
     * Baris detail label–nilai yang rapi dengan titik penyambung.
     */
    protected function detail(string $label, string $value): void
    {
        $this->components->twoColumnDetail('  '.$label, $value);
    }

    /**
     * Label status berwarna yang seragam.
     */
    protected function badge(bool $ok, string $yes, string $no): string
    {
        return $ok
            ? '<fg=black;bg=green;options=bold> '.$yes.' </>'
            : '<fg=white;bg=red;options=bold> '.$no.' </>';
    }

    /**
     * Minta kunci rahasia (ketikan tersembunyi) lalu verifikasi. Menerapkan
     * jeda anti-tebak: setelah beberapa kali salah, gerbang dikunci sementara.
     * Kembalikan false bila belum disiapkan, sedang terkunci, atau kunci salah.
     */
    protected function unlock(): bool
    {
        $vault = $this->vault();

        if (! $vault->isConfigured()) {
            $this->components->error('Superadmin belum disiapkan. Jalankan dulu: php artisan super:setup');

            return false;
        }

        if (($sisa = $vault->lockedFor()) !== null) {
            $vault->audit('AKSES_TERKUNCI', 'perintah='.static::class." sisa={$sisa}s");
            $this->components->error("Gerbang terkunci karena percobaan salah berulang. Coba lagi dalam {$sisa} detik.");

            return false;
        }

        $key = (string) $this->secret('Masukkan kunci superadmin');

        if (! $vault->verify($key)) {
            $vault->recordFailedAttempt();
            $vault->audit('AKSES_DITOLAK', 'perintah='.static::class);
            $sisa = $vault->lockedFor();
            $this->components->error($sisa !== null
                ? "Kunci salah terlalu sering. Gerbang dikunci {$sisa} detik."
                : 'Kunci salah. Dibatalkan.');

            return false;
        }

        $vault->clearAttempts();

        return true;
    }

    /**
     * Lapis kedua untuk tindakan merusak (wipe, restore, nonaktif semua).
     * Bila kunci kedua disetel lewat super:guard, kunci itu wajib diketik lagi.
     * Bila belum disetel, lolos (kunci utama + kalimat penegasan dianggap cukup).
     */
    protected function confirmSecond(): bool
    {
        $vault = $this->vault();

        if (! $vault->hasSecondKey()) {
            return true;
        }

        $key = (string) $this->secret('Masukkan kunci kedua (penjaga tindakan merusak)');
        if (! $vault->verifySecond($key)) {
            $vault->audit('KUNCI_KEDUA_DITOLAK', 'perintah='.static::class);
            $this->components->error('Kunci kedua salah. Dibatalkan.');

            return false;
        }

        return true;
    }

    /**
     * Catat ke audit sekaligus beri tahu Owner lewat SystemAlert.
     */
    protected function record(string $action, string $detail = '', bool $notify = true): void
    {
        $this->vault()->audit($action, $detail);
        if ($notify) {
            $this->vault()->notifyOwners($action, $detail);
        }
    }

    /**
     * Cari pengguna lewat ID angka atau alamat email.
     */
    protected function resolveUser(string $needle): ?User
    {
        $needle = trim($needle);

        if ($needle === '') {
            return null;
        }

        if (ctype_digit($needle)) {
            return User::find((int) $needle);
        }

        return User::where('email', $needle)->first();
    }
}
