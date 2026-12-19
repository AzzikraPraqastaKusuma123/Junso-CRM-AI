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
        if (! $this->unlock()) {
            return self::FAILURE;
        }

        $rows = User::orderBy('id')->get()->map(static fn (User $u): array => [
            $u->id,
            $u->name,
            $u->email,
            $u->userRole()->label(),
            $u->is_active ? 'aktif' : 'NONAKTIF',
            $u->last_login_at?->timezone('Asia/Jakarta')->format('Y-m-d H:i') ?? '-',
        ])->all();

        $this->table(['ID', 'Nama', 'Email', 'Peran', 'Status', 'Login terakhir'], $rows);
        $this->vault()->audit('LIHAT_PENGGUNA', 'jumlah='.count($rows));

        return self::SUCCESS;
    }
}
