<?php

namespace App\Console\Commands\Super;

use App\Models\User;
use App\Services\DatabaseBackupService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Ringkasan keadaan dalam satu layar: mode aplikasi, database, pengguna,
 * cadangan terakhir, antrean job, sisa disk, dan beberapa catatan terakhir.
 */
class SuperStatusCommand extends SuperCommand
{
    protected $signature = 'super:status';

    protected $description = 'Lihat keadaan superadmin, aplikasi, dan database';

    public function handle(DatabaseBackupService $backup): int
    {
        $this->banner('Status Sistem');

        if (! $this->unlock()) {
            return self::FAILURE;
        }

        $vault = $this->vault();
        $down = $this->laravel->isDownForMaintenance();
        $total = User::count();
        $active = User::where('is_active', true)->count();

        $this->newLine();
        $this->line('  <options=bold>Mode</>');
        $this->detail('Aplikasi', $this->badge(! $down, 'TERBUKA', 'TERTUTUP'));
        $this->detail('Mode tulis', $this->badge(! $vault->isReadOnly(), 'NORMAL', 'BACA-SAJA'));
        $this->detail('Login', $this->badge(! $vault->isFrozen(), 'NORMAL', 'DIBEKUKAN'));
        $this->newLine();

        $this->line('  <options=bold>Pengguna dan data</>');
        $this->detail('Database', '<options=bold>'.$vault->currentDatabaseName().'</>');
        $this->detail('Pengguna', $total.' total · <fg=green>'.$active.' aktif</> · <fg=red>'.($total - $active).' nonaktif</>');
        $this->detail('Ukuran database', $this->databaseSize());
        $this->detail('Antrean job', $this->jobCounts());
        $this->detail('Cadangan terakhir', $this->lastBackup($backup));
        $this->detail('Sisa disk', $this->freeDisk());
        $this->newLine();

        $this->line('  <options=bold>Gerbang superadmin</>');
        $this->detail('Kunci kedua', $this->badge($vault->hasSecondKey(), 'AKTIF', 'belum disetel'));
        $this->detail('Catatan utuh', $vault->verifyAudit() === []
            ? '<fg=green>ya</> ('.$vault->auditCount().' baris)'
            : '<fg=red;options=bold>TIDAK, periksa super:verify-log</>');
        $this->detail('Kunci', '<fg=gray>'.$vault->keyPath().'</>');
        $this->detail('Catatan', '<fg=gray>'.$vault->auditPath().'</>');
        $this->newLine();

        $recent = $vault->readAudit(5);
        $this->components->info('5 tindakan terakhir');
        if ($recent === []) {
            $this->line('  <fg=gray>(belum ada)</>');
        } else {
            foreach ($recent as $row) {
                $this->line('  <fg=gray>-</> '.$row);
            }
        }
        $this->newLine();

        $vault->audit('STATUS');

        return self::SUCCESS;
    }

    private function databaseSize(): string
    {
        try {
            if (DB::getDriverName() === 'mysql') {
                $row = DB::selectOne(
                    'SELECT SUM(data_length + index_length) AS bytes FROM information_schema.tables WHERE table_schema = ?',
                    [$this->vault()->currentDatabaseName()],
                );
                $bytes = (int) ($row->bytes ?? 0);
            } elseif (DB::getDriverName() === 'sqlite') {
                $db = DB::getConfig('database');
                $bytes = is_string($db) && is_file($db) ? (int) filesize($db) : 0;
            } else {
                return '<fg=gray>-</>';
            }

            return number_format($bytes / 1048576, 2).' MB';
        } catch (Throwable) {
            return '<fg=gray>?</>';
        }
    }

    private function jobCounts(): string
    {
        try {
            $antre = DB::table('jobs')->count();
            $gagal = DB::table('failed_jobs')->count();

            return $antre.' antre · '.($gagal > 0 ? '<fg=red>'.$gagal.' gagal</>' : '0 gagal');
        } catch (Throwable) {
            return '<fg=gray>-</>';
        }
    }

    private function lastBackup(DatabaseBackupService $backup): string
    {
        try {
            $list = $backup->listBackups();
            if ($list === []) {
                return '<fg=red>belum ada cadangan</>';
            }
            $latest = Carbon::parse($list[0]['created_at']);

            return $latest->timezone('Asia/Jakarta')->format('Y-m-d H:i').' ('.$latest->diffForHumans().')';
        } catch (Throwable) {
            return '<fg=gray>?</>';
        }
    }

    private function freeDisk(): string
    {
        $free = @disk_free_space(base_path());

        return $free === false ? '<fg=gray>?</>' : number_format($free / 1073741824, 2).' GB';
    }
}
