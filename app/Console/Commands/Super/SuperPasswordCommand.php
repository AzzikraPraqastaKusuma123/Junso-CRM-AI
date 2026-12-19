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
        $this->banner('Ganti Kata Sandi');

        if (! $this->unlock()) {
            return self::FAILURE;
        }

        $user = $this->resolveUser((string) $this->argument('user'));
        if ($user === null) {
            $this->components->error('Pengguna tidak ditemukan.');

            return self::FAILURE;
        }

        $this->newLine();
        $this->detail('Pengguna', '<options=bold>'.$user->name.'</>');
        $this->detail('Email', $user->email);
        $this->newLine();

        $new = (string) $this->secret("Kata sandi baru untuk {$user->email} (minimal 8 karakter)");
        if (strlen($new) < 8) {
            $this->components->error('Kata sandi terlalu pendek. Minimal 8 karakter.');

            return self::FAILURE;
        }

        if ($new !== (string) $this->secret('Ulangi kata sandi baru')) {
            $this->components->error('Kata sandi tidak sama. Dibatalkan.');

            return self::FAILURE;
        }

        $user->password = $new;
        $user->password_changed_at = now();
        $user->save();

        $this->record('GANTI_SANDI', "user_id={$user->id} email={$user->email}");
        $this->components->info("Kata sandi {$user->email} berhasil diganti.");

        return self::SUCCESS;
    }
}
