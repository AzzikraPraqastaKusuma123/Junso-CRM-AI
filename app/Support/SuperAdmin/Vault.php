<?php

namespace App\Support\SuperAdmin;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Brankas superadmin.
 *
 * Menyimpan kunci rahasia dan catatan tindakan di folder tersembunyi
 * (storage/app/private/superadmin), BUKAN di database. Dengan begitu:
 *  - kunci tidak ikut terbaca oleh tool database maupun fitur web mana pun,
 *  - catatan tindakan tidak bisa dihapus lewat aplikasi web,
 *  - kunci dan catatan tetap selamat walau seluruh data database dihapus.
 *
 * Tidak ada satu pun rute web yang menyentuh kelas ini: superadmin hanya hidup
 * di CMD. Kode sengaja dibiarkan rapi dan terbaca; yang mengunci adalah KUNCI,
 * bukan kerumitan kode.
 */
class Vault
{
    public function dir(): string
    {
        $dir = (string) config('superadmin.path', storage_path('app/private/superadmin'));
        if (! File::isDirectory($dir)) {
            File::makeDirectory($dir, 0700, true);
        }

        return $dir;
    }

    public function keyPath(): string
    {
        return $this->dir().DIRECTORY_SEPARATOR.'key.hash';
    }

    public function auditPath(): string
    {
        return $this->dir().DIRECTORY_SEPARATOR.'audit.log';
    }

    public function isConfigured(): bool
    {
        return File::exists($this->keyPath()) && trim((string) File::get($this->keyPath())) !== '';
    }

    public function setKey(string $plain): void
    {
        File::put($this->keyPath(), Hash::make($plain));
        @chmod($this->keyPath(), 0600);
    }

    public function verify(string $plain): bool
    {
        if (! $this->isConfigured()) {
            return false;
        }

        return Hash::check($plain, trim((string) File::get($this->keyPath())));
    }

    /**
     * Tambah satu baris catatan (append-only). Tidak pernah menimpa isi lama.
     */
    public function audit(string $action, string $detail = ''): void
    {
        $line = sprintf(
            "[%s] %s | user=%s | host=%s%s\n",
            Carbon::now('Asia/Jakarta')->toDateTimeString(),
            $action,
            $this->osUser(),
            gethostname() ?: 'host',
            $detail !== '' ? ' | '.$detail : '',
        );

        File::append($this->auditPath(), $line);
        @chmod($this->auditPath(), 0600);
    }

    /**
     * @return list<string>
     */
    public function readAudit(int $lines = 200): array
    {
        if (! File::exists($this->auditPath())) {
            return [];
        }

        $all = preg_split('/\r?\n/', trim((string) File::get($this->auditPath()))) ?: [];
        $all = array_values(array_filter($all, static fn (string $l): bool => $l !== ''));

        return array_slice($all, -$lines);
    }

    public function currentDatabaseName(): string
    {
        $default = (string) config('database.default');

        return (string) config("database.connections.{$default}.database");
    }

    /**
     * Penjaga keras: tolak semua perintah merusak bila koneksi mengarah ke
     * database toko. Database toko TIDAK PERNAH boleh disentuh superadmin ini.
     */
    public function assertNotStoreDatabase(): void
    {
        $name = strtolower($this->currentDatabaseName());
        if ($name !== '' && str_contains($name, 'shop')) {
            throw new RuntimeException(
                'DITOLAK: koneksi mengarah ke database toko ("'.$this->currentDatabaseName().'"). Perintah dibatalkan demi keamanan.',
            );
        }
    }

    private function osUser(): string
    {
        $name = @get_current_user();

        return is_string($name) && $name !== '' ? $name : 'cli';
    }
}
