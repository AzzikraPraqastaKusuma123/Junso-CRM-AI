<?php

namespace App\Console\Commands\Super;

/**
 * Ganti kata sandi pengguna mana pun. Kata sandi baru diketik tersembunyi di
 * CMD dan TIDAK PERNAH ditampilkan atau dicatat.
 */
class SuperPasswordCommand extends SuperCommand
{
    protected $signature = 'super:password {user : ID atau email pengguna}';

    protected $description = 'Ganti kata sandi pengguna mana pun';

    public function handle(): int
    {
        if (! $this->unlock()) {
            return self::FAILURE;
        }

        $user = $this->resolveUser((string) $this->argument('user'));
        if ($user === null) {
            $this->error('Pengguna tidak ditemukan.');

            return self::FAILURE;
        }

        $new = (string) $this->secret("Kata sandi baru untuk {$user->email} (minimal 8 karakter)");
        if (strlen($new) < 8) {
            $this->error('Kata sandi terlalu pendek. Minimal 8 karakter.');

            return self::FAILURE;
        }

        if ($new !== (string) $this->secret('Ulangi kata sandi baru')) {
            $this->error('Kata sandi tidak sama. Dibatalkan.');

            return self::FAILURE;
        }

        $user->password = $new;
        $user->password_changed_at = now();
        $user->save();

        $this->vault()->audit('GANTI_SANDI', "user_id={$user->id} email={$user->email}");
        $this->info("Kata sandi {$user->email} berhasil diganti.");

        return self::SUCCESS;
    }
}
