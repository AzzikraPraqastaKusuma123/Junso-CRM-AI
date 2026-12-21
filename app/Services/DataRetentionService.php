<?php

namespace App\Services;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pembersihan data otomatis supaya database tetap ringan.
 *
 * Hanya log & catatan sementara yang dibersihkan. Pesanan, stok, pergerakan
 * stok, keuangan, pelanggan, NOT, dan chat NOT TIDAK PERNAH disentuh di sini.
 */
class DataRetentionService
{
    private const CHUNK = 2000;

    /**
     * Aturan simpan: [tabel, keterangan, lama simpan (hari), kolom tanggal, syarat tambahan].
     *
     * @return list<array{table: string, label: string, days: int, column: string, where: ?Closure}>
     */
    public function policies(): array
    {
        return [
            ['table' => 'sync_logs', 'label' => 'Log sinkron berhasil', 'days' => 30, 'column' => 'created_at',
                'where' => fn (Builder $q) => $q->where('status', '!=', 'failed')],
            ['table' => 'sync_logs', 'label' => 'Log sinkron gagal', 'days' => 90, 'column' => 'created_at',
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

        return $report;
    }
}
