<?php

namespace App\Services;

use App\Services\Attendance\AttendanceService;
use App\Services\Attendance\AttendanceSettings;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Pembersihan data dan file sementara otomatis supaya database serta ruang disk hosting tetap ringan.
 *
 * Hanya log, token kedaluwarsa, sesi/cache kedaluwarsa, dan cache gambar sementara yang dibersihkan.
 * Pesanan, stok, pergerakan stok, keuangan, pelanggan, NOT, chat NOT, dan proyek Studio TIDAK PERNAH disentuh.
 */
class DataRetentionService
{
    private const CHUNK = 2000;

    private const MAX_LEGACY_LOG_BYTES = 10 * 1024 * 1024; // 10 MB

    private const KEEP_LEGACY_LOG_TAIL_BYTES = 2 * 1024 * 1024; // 2 MB

    /**
     * Aturan simpan: [tabel, keterangan, lama simpan (hari), kolom tanggal, syarat tambahan].
     *
     * @return list<array{table: string, label: string, days: int, column: string, where: ?Closure}>
     */
    public function policies(): array
    {
        return [
            ['table' => 'sync_logs', 'label' => 'Log sinkron berhasil', 'days' => 14, 'column' => 'created_at',
                'where' => fn (Builder $q) => $q->where('status', '!=', 'failed')],
            ['table' => 'sync_logs', 'label' => 'Log sinkron gagal', 'days' => 60, 'column' => 'created_at',
                'where' => fn (Builder $q) => $q->where('status', 'failed')],
            ['table' => 'activity_events', 'label' => 'Notifikasi perubahan', 'days' => 90, 'column' => 'created_at', 'where' => null],
            ['table' => 'record_histories', 'label' => 'Riwayat per data', 'days' => 365, 'column' => 'created_at', 'where' => null],
            ['table' => 'live_session_snapshots', 'label' => 'Rincian angka per menit saat LIVE', 'days' => 90, 'column' => 'captured_at', 'where' => null],
            ['table' => 'login_audit_logs', 'label' => 'Audit login', 'days' => 180, 'column' => 'created_at', 'where' => null],
            ['table' => 'system_alerts', 'label' => 'Alert sistem yang sudah selesai', 'days' => 90, 'column' => 'resolved_at',
                'where' => fn (Builder $q) => $q->where('status', 'resolved')],
            ['table' => 'assistant_actions', 'label' => 'Kartu ACC asisten yang sudah diproses', 'days' => 90, 'column' => 'updated_at',
                'where' => fn (Builder $q) => $q->where('status', '!=', 'pending')],
            ['table' => 'access_requests', 'label' => 'Permintaan akses yang sudah diputuskan', 'days' => 180, 'column' => 'decided_at',
                'where' => fn (Builder $q) => $q->where('status', '!=', 'pending')],
            ['table' => 'password_help_requests', 'label' => 'Permintaan lupa sandi yang selesai', 'days' => 180, 'column' => 'resolved_at',
                'where' => fn (Builder $q) => $q->where('status', 'resolved')],
            ['table' => 'studio_oauth_codes', 'label' => 'Kode OAuth Studio kedaluwarsa', 'days' => 1, 'column' => 'expires_at', 'where' => null],
            ['table' => 'studio_oauth_tokens', 'label' => 'Token OAuth Studio kedaluwarsa', 'days' => 7, 'column' => 'refresh_expires_at', 'where' => null],
        ];
    }

    /**
     * Jalankan (atau hitung saja bila $dryRun) pembersihan.
     *
     * @return list<array{label: string, days: int, count: int}>
     */
    public function prune(bool $dryRun = false): array
    {
        $report = [];

        foreach ($this->policies() as $p) {
            if (! Schema::hasTable($p['table']) || ! Schema::hasColumn($p['table'], $p['column'])) {
                continue;
            }

            $base = fn (): Builder => DB::table($p['table'])
                ->whereNotNull($p['column'])
                ->where($p['column'], '<', now()->subDays($p['days']))
                ->when($p['where'] !== null, $p['where']);

            if ($dryRun) {
                $count = $base()->count();
            } else {
                // Hapus bertahap supaya tabel tidak terkunci lama.
                $count = 0;
                do {
                    $ids = $base()->orderBy('id')->limit(self::CHUNK)->pluck('id');
                    if ($ids->isNotEmpty()) {
                        $count += DB::table($p['table'])->whereIn('id', $ids)->delete();
                    }
                } while ($ids->count() === self::CHUNK);
            }

            $report[] = ['label' => $p['label'], 'days' => $p['days'], 'count' => $count];
        }

        // Ringkas payload debug raw_sample lama pada sync_logs agar tabel tidak bengkak.
        $report[] = [
            'label' => 'Payload mentah sync_logs diringkas',
            'days' => 3,
            'count' => $this->compactLegacySyncPayloads($dryRun),
        ];

        // Bersihkan sesi dan cache database yang sudah kedaluwarsa.
        $report[] = [
            'label' => 'Sesi login kedaluwarsa',
            'days' => 2,
            'count' => $this->pruneExpiredSessions($dryRun),
        ];
        $report[] = [
            'label' => 'Cache database kedaluwarsa',
            'days' => 0,
            'count' => $this->pruneExpiredCache($dryRun),
        ];

        // Bersihkan cache gambar produk Studio yang sudah lama tidak dipakai (>30 hari).
        $report[] = [
            'label' => 'Cache foto produk Studio lama',
            'days' => 30,
            'count' => $this->pruneStaleStudioImageCache($dryRun, 30),
        ];

        // Bersihkan potongan unggah media Studio yang terputus/batal (>1 hari).
        $report[] = [
            'label' => 'Potongan upload-tmp Studio terputus',
            'days' => 1,
            'count' => $this->pruneAbandonedUploadTmp($dryRun, 1),
        ];

        // Jaga agar file log tunggal lama (laravel.log) tidak membengkak menghabiskan disk.
        $report[] = [
            'label' => 'Pemangkasan laravel.log berlebih (>10 MB)',
            'days' => 0,
            'count' => $this->trimOversizedLegacyLog($dryRun),
        ];

        // File foto absen lebih lama dari batas simpan di Kontrol Absensi. Angka absen tetap tersimpan.
        if (Schema::hasTable('attendance_records')) {
            $report[] = [
                'label' => 'Foto absensi lama',
                'days' => app(AttendanceSettings::class)->retentionDays(),
                'count' => app(AttendanceService::class)->prunePhotos($dryRun),
            ];
        }

        return $report;
    }

    private function compactLegacySyncPayloads(bool $dryRun): int
    {
        if (! Schema::hasTable('sync_logs') || ! Schema::hasColumn('sync_logs', 'payload')) {
            return 0;
        }

        $base = fn (): Builder => DB::table('sync_logs')
            ->whereIn('topic', ['analytics.sync', 'analytics.official_history'])
            ->where('status', 'success')
            ->whereNotNull('payload')
            ->where('payload', 'like', '%"raw_sample"%')
            ->where('created_at', '<', now()->subDays(3));

        if ($dryRun) {
            return $base()->count();
        }

        $compacted = 0;
        do {
            $rows = $base()->orderBy('id')->limit(500)->get(['id', 'payload']);
            foreach ($rows as $row) {
                $decoded = json_decode((string) $row->payload, true);
                if (is_array($decoded) && array_key_exists('raw_sample', $decoded)) {
                    unset($decoded['raw_sample']);
                    DB::table('sync_logs')
                        ->where('id', $row->id)
                        ->update(['payload' => $decoded === [] ? null : json_encode($decoded)]);
                    $compacted++;
                }
            }
        } while ($rows->count() === 500);

        return $compacted;
    }

    private function pruneExpiredSessions(bool $dryRun): int
    {
        if (! Schema::hasTable('sessions') || ! Schema::hasColumn('sessions', 'last_activity')) {
            return 0;
        }

        $cutoff = now()->subDays(2)->timestamp;
        $query = DB::table('sessions')->where('last_activity', '<', $cutoff);

        return $dryRun ? $query->count() : $query->delete();
    }

    private function pruneExpiredCache(bool $dryRun): int
    {
        if (! Schema::hasTable('cache') || ! Schema::hasColumn('cache', 'expiration')) {
            return 0;
        }

        $query = DB::table('cache')->where('expiration', '<', now()->timestamp);

        return $dryRun ? $query->count() : $query->delete();
    }

    private function pruneStaleStudioImageCache(bool $dryRun, int $days): int
    {
        $disk = Storage::disk('local');
        if (! $disk->exists('studio-gambar')) {
            return 0;
        }

        $cutoff = now()->subDays($days)->timestamp;
        $count = 0;
        foreach ($disk->files('studio-gambar') as $file) {
            if ($disk->lastModified($file) < $cutoff) {
                if (! $dryRun) {
                    $disk->delete($file);
                }
                $count++;
            }
        }

        return $count;
    }

    private function pruneAbandonedUploadTmp(bool $dryRun, int $days): int
    {
        $disk = Storage::disk('local');
        if (! $disk->exists('upload-tmp')) {
            return 0;
        }

        $cutoff = now()->subDays($days)->timestamp;
        $count = 0;
        foreach ($disk->allFiles('upload-tmp') as $file) {
            if ($disk->lastModified($file) < $cutoff) {
                if (! $dryRun) {
                    $disk->delete($file);
                }
                $count++;
            }
        }

        if (! $dryRun) {
            foreach ($disk->directories('upload-tmp') as $dir) {
                if ($disk->files($dir) === [] && $disk->directories($dir) === []) {
                    $disk->deleteDirectory($dir);
                }
            }
        }

        return $count;
    }

    private function trimOversizedLegacyLog(bool $dryRun): int
    {
        $logPath = storage_path('logs/laravel.log');
        if (! is_file($logPath)) {
            return 0;
        }

        $size = (int) @filesize($logPath);
        if ($size <= self::MAX_LEGACY_LOG_BYTES) {
            return 0;
        }

        if ($dryRun) {
            return 1;
        }

        $handle = @fopen($logPath, 'rb');
        if ($handle === false) {
            return 0;
        }
        fseek($handle, -self::KEEP_LEGACY_LOG_TAIL_BYTES, SEEK_END);
        $tail = (string) fread($handle, self::KEEP_LEGACY_LOG_TAIL_BYTES);
        fclose($handle);

        // Mulai tepat di awal baris baru supaya entri log tetap rapi.
        $nl = strpos($tail, "\n");
        if ($nl !== false) {
            $tail = substr($tail, $nl + 1);
        }

        return @file_put_contents($logPath, $tail, LOCK_EX) !== false ? 1 : 0;
    }
}
