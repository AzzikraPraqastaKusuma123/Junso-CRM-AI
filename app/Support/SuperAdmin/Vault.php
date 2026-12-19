<?php

namespace App\Support\SuperAdmin;

use App\Models\SystemAlert;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Throwable;

/**
 * Brankas superadmin.
 *
 * Menyimpan kunci rahasia, catatan tindakan, dan penanda keadaan di folder
 * tersembunyi (storage/app/private/superadmin), BUKAN di database. Dengan begitu:
 *  - kunci tidak ikut terbaca oleh tool database maupun fitur web mana pun,
 *  - catatan tindakan tidak bisa dihapus lewat aplikasi web,
 *  - kunci dan catatan tetap selamat walau seluruh data database dihapus.
 *
 * Tidak ada satu pun rute web yang menyentuh kelas ini: superadmin hanya hidup
 * di CMD. Kode sengaja dibiarkan rapi dan terbaca; yang mengunci adalah KUNCI,
 * bukan kerumitan kode.
 *
 * Catatan tindakan memakai RANTAI HASH: tiap baris memuat sidik baris
 * sebelumnya, sehingga bila ada satu baris diubah atau dihapus diam-diam,
 * langsung ketahuan lewat super:verify-log. Kuat karena terpantau, bukan sembunyi.
 */
class Vault
{
    /** Genesis rantai hash catatan. */
    private const GENESIS = '0000000000000000';

    /** Batas salah kunci sebelum gerbang dikunci sementara. */
    public const MAX_ATTEMPTS = 5;

    /** Lama gerbang terkunci setelah batas tercapai (detik). */
    public const LOCKOUT_SECONDS = 300;

    public function dir(): string
    {
        $dir = (string) config('superadmin.path', storage_path('app/private/superadmin'));
        if (! File::isDirectory($dir)) {
            File::makeDirectory($dir, 0700, true);
        }

        return $dir;
    }

    private function path(string $file): string
    {
        return $this->dir().DIRECTORY_SEPARATOR.$file;
    }

    public function keyPath(): string
    {
        return $this->path('key.hash');
    }

    public function secondKeyPath(): string
    {
        return $this->path('guard.hash');
    }

    public function auditPath(): string
    {
        return $this->path('audit.log');
    }

    public function attemptsPath(): string
    {
        return $this->path('attempts.json');
    }

    public function freezePath(): string
    {
        return $this->path('freeze.json');
    }

    public function readonlyPath(): string
    {
        return $this->path('readonly.flag');
    }

    // ---- Kunci utama -------------------------------------------------------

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

    // ---- Kunci kedua (penjaga tindakan merusak) ---------------------------

    public function hasSecondKey(): bool
    {
        return File::exists($this->secondKeyPath()) && trim((string) File::get($this->secondKeyPath())) !== '';
    }

    public function setSecondKey(string $plain): void
    {
        File::put($this->secondKeyPath(), Hash::make($plain));
        @chmod($this->secondKeyPath(), 0600);
    }

    public function clearSecondKey(): void
    {
        File::delete($this->secondKeyPath());
    }

    public function verifySecond(string $plain): bool
    {
        if (! $this->hasSecondKey()) {
            return false;
        }

        return Hash::check($plain, trim((string) File::get($this->secondKeyPath())));
    }

    // ---- Jeda anti-tebak ---------------------------------------------------

    /**
     * Sisa detik gerbang masih terkunci, atau null bila tidak terkunci.
     */
    public function lockedFor(): ?int
    {
        if (! File::exists($this->attemptsPath())) {
            return null;
        }

        $data = json_decode((string) File::get($this->attemptsPath()), true);
        $until = is_array($data) ? (int) ($data['locked_until'] ?? 0) : 0;
        $remaining = $until - time();

        return $remaining > 0 ? $remaining : null;
    }

    public function recordFailedAttempt(): void
    {
        $data = File::exists($this->attemptsPath())
            ? (array) json_decode((string) File::get($this->attemptsPath()), true)
            : [];
        $count = (int) ($data['count'] ?? 0) + 1;

        if ($count >= self::MAX_ATTEMPTS) {
            $data = ['count' => 0, 'locked_until' => time() + self::LOCKOUT_SECONDS];
        } else {
            $data = ['count' => $count, 'locked_until' => 0];
        }

        File::put($this->attemptsPath(), json_encode($data));
        @chmod($this->attemptsPath(), 0600);
    }

    public function clearAttempts(): void
    {
        File::delete($this->attemptsPath());
    }

    // ---- Mode bekukan login ------------------------------------------------

    public function isFrozen(): bool
    {
        return File::exists($this->freezePath());
    }

    /**
     * @param  list<int>  $previouslyActiveIds
     */
    public function setFreeze(array $previouslyActiveIds): void
    {
        File::put($this->freezePath(), json_encode([
            'ids' => array_values($previouslyActiveIds),
            'at' => Carbon::now('Asia/Jakarta')->toDateTimeString(),
        ]));
        @chmod($this->freezePath(), 0600);
    }

    /**
     * @return list<int>
     */
    public function clearFreeze(): array
    {
        $ids = [];
        if (File::exists($this->freezePath())) {
            $data = json_decode((string) File::get($this->freezePath()), true);
            $ids = is_array($data) ? array_map('intval', (array) ($data['ids'] ?? [])) : [];
        }
        File::delete($this->freezePath());

        return array_values($ids);
    }

    // ---- Mode baca-saja ----------------------------------------------------

    public function isReadOnly(): bool
    {
        return File::exists($this->readonlyPath());
    }

    public function setReadOnly(string $note = ''): void
    {
        File::put($this->readonlyPath(), $note !== '' ? $note : 'Aplikasi dalam mode baca-saja oleh superadmin.');
        @chmod($this->readonlyPath(), 0600);
    }

    public function readOnlyNote(): string
    {
        return $this->isReadOnly()
            ? trim((string) File::get($this->readonlyPath()))
            : '';
    }

    public function clearReadOnly(): void
    {
        File::delete($this->readonlyPath());
    }

    // ---- Catatan tindakan (rantai hash, append-only) -----------------------

    /**
     * Tambah satu baris catatan. Tidak pernah menimpa isi lama. Tiap baris
     * membawa sidik rantai dari baris sebelumnya.
     */
    public function audit(string $action, string $detail = ''): void
    {
        $content = sprintf(
            '[%s] %s | user=%s | host=%s%s',
            Carbon::now('Asia/Jakarta')->toDateTimeString(),
            $action,
            $this->osUser(),
            gethostname() ?: 'host',
            $detail !== '' ? ' | '.$detail : '',
        );

        $prev = $this->lastHash();
        $hash = substr(hash('sha256', $prev.'|'.$content), 0, 16);

        File::append($this->auditPath(), $content.' | #'.$hash."\n");
        @chmod($this->auditPath(), 0600);
    }

    /**
     * @return list<string>
     */
    public function readAudit(int $lines = 200): array
    {
        $all = $this->allAuditLines();

        return array_slice($all, -$lines);
    }

    /**
     * Periksa keutuhan rantai catatan. Kembalikan daftar masalah yang
     * ditemukan; kosong berarti catatan utuh dan tidak pernah diutak-atik.
     *
     * @return list<string>
     */
    public function verifyAudit(): array
    {
        $problems = [];
        $prev = self::GENESIS;

        foreach ($this->allAuditLines() as $i => $line) {
            $marker = strrpos($line, ' | #');
            if ($marker === false) {
                $problems[] = 'Baris '.($i + 1).': tanpa sidik rantai.';
                $prev = substr(hash('sha256', $prev.'|'.$line), 0, 16);

                continue;
            }

            $content = substr($line, 0, $marker);
            $stored = substr($line, $marker + 4);
            $expected = substr(hash('sha256', $prev.'|'.$content), 0, 16);

            if (! hash_equals($expected, $stored)) {
                $problems[] = 'Baris '.($i + 1).': sidik tidak cocok (catatan diubah atau ada baris dihapus).';
            }

            $prev = $stored;
        }

        return $problems;
    }

    public function auditCount(): int
    {
        return count($this->allAuditLines());
    }

    /**
     * @return list<string>
     */
    private function allAuditLines(): array
    {
        if (! File::exists($this->auditPath())) {
            return [];
        }

        $all = preg_split('/\r?\n/', trim((string) File::get($this->auditPath()))) ?: [];

        return array_values(array_filter($all, static fn (string $l): bool => $l !== ''));
    }

    private function lastHash(): string
    {
        $lines = $this->allAuditLines();
        if ($lines === []) {
            return self::GENESIS;
        }

        $last = end($lines);
        $marker = strrpos($last, ' | #');

        return $marker === false ? self::GENESIS : substr($last, $marker + 4);
    }

    // ---- Notifikasi Owner --------------------------------------------------

    /**
     * Beri tahu Owner lewat SystemAlert bahwa ada tindakan superadmin. Bersifat
     * terbaik-berusaha: kegagalan di sini tidak boleh menggagalkan perintah,
     * karena catatan asli tetap tersimpan di audit.log.
     */
    public function notifyOwners(string $action, string $detail = ''): void
    {
        try {
            $now = Carbon::now('Asia/Jakarta');
            SystemAlert::query()->create([
                'code' => 'superadmin.action',
                'severity' => SystemAlert::SEVERITY_WARNING,
                'title' => 'Tindakan superadmin dijalankan',
                'message' => $action.($detail !== '' ? ' — '.$detail : '').' (lewat CMD, '.$now->toDateTimeString().' WIB)',
                'status' => SystemAlert::STATUS_OPEN,
                'occurrences' => 1,
                'first_occurred_at' => $now,
                'last_occurred_at' => $now,
                'context' => ['source' => 'superadmin-cli', 'action' => $action],
            ]);
        } catch (Throwable) {
            // Sengaja diabaikan: audit.log adalah catatan yang mengikat.
        }
    }

    // ---- Database ----------------------------------------------------------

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
