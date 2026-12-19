<?php

namespace App\Console\Commands\Super;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Lihat siapa saja yang sedang login saat ini berdasarkan tabel sessions.
 */
class SuperSessionsCommand extends SuperCommand
{
    protected $signature = 'super:sessions';

    protected $description = 'Lihat sesi yang sedang aktif (siapa yang sedang login)';

    public function handle(): int
    {
        $this->banner('Sesi Aktif');

        if (! $this->unlock()) {
            return self::FAILURE;
        }

        $sessions = DB::table('sessions')->orderByDesc('last_activity')->get();
        $names = User::whereIn('id', $sessions->pluck('user_id')->filter()->unique())
            ->pluck('email', 'id');

        $rows = $sessions->map(static function (object $s) use ($names): array {
            $agent = (string) ($s->user_agent ?? '');

            return [
                $s->user_id ? (string) $s->user_id : '<fg=gray>tamu</>',
                $s->user_id ? ($names[$s->user_id] ?? '<fg=gray>?</>') : '<fg=gray>-</>',
                (string) ($s->ip_address ?? '-'),
                Carbon::createFromTimestamp((int) $s->last_activity, 'Asia/Jakarta')->format('Y-m-d H:i'),
                mb_strlen($agent) > 32 ? mb_substr($agent, 0, 32).'…' : $agent,
            ];
        })->all();

        $this->newLine();
        if ($rows === []) {
            $this->components->info('Tidak ada sesi aktif.');
        } else {
            $this->table(['User ID', 'Email', 'IP', 'Aktivitas terakhir', 'Perangkat'], $rows);
            $this->components->info($sessions->count().' sesi · '.$sessions->pluck('user_id')->filter()->unique()->count().' pengguna login');
        }

        $this->vault()->audit('LIHAT_SESI', 'jumlah='.$sessions->count());

        return self::SUCCESS;
    }
}
