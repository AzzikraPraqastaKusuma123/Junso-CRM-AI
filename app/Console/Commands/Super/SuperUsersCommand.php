<?php

namespace App\Console\Commands\Super;

use App\Models\User;

/**
 * Daftar seluruh pengguna beserta peran, status aktif, dan login terakhir.
 */
class SuperUsersCommand extends SuperCommand
{
    protected $signature = 'super:users';

    protected $description = 'Tampilkan daftar semua pengguna';

    public function handle(): int
    {
        $this->banner('Daftar Pengguna');

        if (! $this->unlock()) {
            return self::FAILURE;
        }

        $users = User::orderBy('id')->get();

        $rows = $users->map(static fn (User $u): array => [
            $u->id,
            $u->name,
            $u->email,
            $u->userRole()->label(),
            $u->is_active
                ? '<fg=green;options=bold>aktif</>'
                : '<fg=red;options=bold>NONAKTIF</>',
            $u->last_login_at?->timezone('Asia/Jakarta')->format('Y-m-d H:i') ?? '<fg=gray>-</>',
        ])->all();

        $this->newLine();
        $this->table(['ID', 'Nama', 'Email', 'Peran', 'Status', 'Login terakhir'], $rows);
        $this->components->info($users->count().' pengguna · '.$users->where('is_active', true)->count().' aktif');

        $this->vault()->audit('LIHAT_PENGGUNA', 'jumlah='.$users->count());

        return self::SUCCESS;
    }
}
