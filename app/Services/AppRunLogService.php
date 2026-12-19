<?php

namespace App\Services;

use App\Models\ActivityEvent;
use App\Models\CrmSetting;
use App\Models\SyncLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Membaca log runtime aplikasi (storage/logs/*.log), status server/DB/scheduler,
 * serta riwayat eksekusi sinkron dan aktivitas sistem terbaru secara aman (rahasia disensor).
 */
class AppRunLogService
{
    private const MAX_READ_BYTES = 327_680; // 320 KB tail agar cepat & hemat RAM di shared hosting

    private const MAX_ENTRIES = 150;

    private const MAX_TRACE_CHARS = 2400;

    /**
     * Susun ringkasan lengkap status runtime + log aplikasi untuk halaman Log Run Aplikasi (Admin).
     *
     * @return array<string, mixed>
     */
    public function buildSnapshot(
        string $level = 'all',
        string $env = 'runtime',
        string $search = '',
        ?string $file = null,
    ): array {
        $files = $this->listLogFiles();
        $selectedFile = $this->resolveSelectedFile($file, $files);
        $parsed = $selectedFile !== null
            ? $this->parseLogFile($selectedFile['path'])
            : ['entries' => [], 'truncated' => false, 'size_bytes' => 0, 'updated_at' => null];

        $allEntries = $parsed['entries'];
        $summary = [
            'total' => count($allEntries),
            'errors' => 0,
            'warnings' => 0,
            'infos' => 0,
            'debugs' => 0,
            'testing_hidden' => 0,
        ];

        foreach ($allEntries as $row) {
            if ($row['env'] === 'testing') {
                $summary['testing_hidden']++;
            }
            match ($row['severity']) {
                'error' => $summary['errors']++,
                'warning' => $summary['warnings']++,
                'info' => $summary['infos']++,
                default => $summary['debugs']++,
            };
        }

        $needle = mb_strtolower(trim($search));
        $filtered = array_values(array_filter($allEntries, function (array $entry) use ($level, $env, $needle): bool {
            if ($env === 'runtime' && $entry['env'] === 'testing') {
                return false;
            }
            if ($env !== 'all' && $env !== 'runtime' && $entry['env'] !== $env) {
                return false;
            }
            if ($level !== 'all' && $entry['severity'] !== $level) {
                return false;
            }
            if ($needle !== '') {
                $haystack = mb_strtolower($entry['message'].' '.$entry['trace'].' '.$entry['level'].' '.$entry['env']);
                if (! str_contains($haystack, $needle)) {
                    return false;
                }
            }

            return true;
        }));

        return [
            'runtime' => $this->runtimeHealth(),
            'files' => array_map(fn (array $f): array => [
                'name' => $f['name'],
                'size_bytes' => $f['size_bytes'],
                'updated_at' => $f['updated_at'],
            ], $files),
            'selected_file' => $selectedFile['name'] ?? 'laravel.log',
            'file_meta' => [
                'size_bytes' => $parsed['size_bytes'],
                'updated_at' => $parsed['updated_at'],
                'truncated' => $parsed['truncated'],
                'tail_kb' => (int) round(self::MAX_READ_BYTES / 1024),
            ],
            'summary' => $summary,
            'entries' => array_slice($filtered, 0, self::MAX_ENTRIES),
            'total_matched' => count($filtered),
            'recent_syncs' => $this->recentSyncLogs(),
            'recent_activities' => $this->recentActivities(),
            'schedules' => $this->scheduledJobsOverview(),
            'generated_at' => now('Asia/Jakarta')->toIso8601String(),
        ];
    }

    /**
     * Bersihkan file log terpilih dengan aman dan tulis 1 baris penanda audit.
     */
    public function clearLog(?string $file, string $actorName): array
    {
        $files = $this->listLogFiles();
        $selected = $this->resolveSelectedFile($file, $files);
        $path = $selected['path'] ?? storage_path('logs/laravel.log');
        $name = $selected['name'] ?? 'laravel.log';

        if (! is_file($path)) {
            return ['ok' => false, 'message' => "File log {$name} tidak ditemukan."];
        }

        if (@file_put_contents($path, '', LOCK_EX) === false) {
            return ['ok' => false, 'message' => "Tidak bisa membersihkan {$name} (cek izin tulis folder storage/logs)."];
        }

        Log::info("File log {$name} dibersihkan oleh Administrator ({$actorName}).");

        return ['ok' => true, 'message' => "File log {$name} berhasil dibersihkan."];
    }

    /**
     * Ambil isi potongan terakhir file log yang sudah disensor rahasianya untuk diunduh.
     */
    public function sanitizedDownloadContent(?string $file): ?array
    {
        $files = $this->listLogFiles();
        $selected = $this->resolveSelectedFile($file, $files);
        if ($selected === null || ! is_file($selected['path'])) {
            return null;
        }

        $raw = $this->readTail($selected['path'], 1_048_576)['content'];

        return [
            'filename' => pathinfo($selected['name'], PATHINFO_FILENAME).'-'.now('Asia/Jakarta')->format('Ymd-His').'.log',
            'content' => $this->sanitizeText($raw),
        ];
    }

    /**
     * Sensor kredensial, token, password, dan cookie agar tidak pernah bocor di halaman log.
     */
    public function sanitizeText(string $text): string
    {
        $patterns = [
            '/(Bearer\s+)[A-Za-z0-9._~+\/-]+=*/i' => '$1[REDACTED]',
            '/((?:password|passwd|secret|token|access_token|refresh_token|api_key|apikey|app_key|private_key|authorization|cookie|set-cookie|x-api-key|client_secret)["\']?\s*[:=]\s*["\']?)([^"\'\s,;&}\]]+)/i' => '$1[REDACTED]',
            '/(base64:)[A-Za-z0-9+\/=]{16,}/' => '$1[REDACTED]',
            '/(https?:\/\/[^:\s\/]+:)([^@\s\/]+)(@)/i' => '$1[REDACTED]$3',
            '/((?:mysql|pgsql|redis):\/\/[^:\s\/]+:)([^@\s\/]+)(@)/i' => '$1[REDACTED]$3',
        ];

        return (string) preg_replace(array_keys($patterns), array_values($patterns), $text);
    }

    /**
     * @return list<array{name: string, path: string, size_bytes: int, updated_at: string|null}>
     */
    private function listLogFiles(): array
    {
        $dir = storage_path('logs');
        if (! is_dir($dir)) {
            return [];
        }

        $items = [];
        foreach (glob($dir.DIRECTORY_SEPARATOR.'*.log') ?: [] as $fullPath) {
            if (! is_file($fullPath)) {
                continue;
            }
            $name = basename($fullPath);
            if (! preg_match('/^[A-Za-z0-9._-]+\.log$/', $name)) {
                continue;
            }
            $mtime = @filemtime($fullPath);
            $items[] = [
                'name' => $name,
                'path' => $fullPath,
                'size_bytes' => (int) (@filesize($fullPath) ?: 0),
                'updated_at' => $mtime ? Carbon::createFromTimestamp($mtime, 'Asia/Jakarta')->toIso8601String() : null,
                '_mtime' => (int) ($mtime ?: 0),
            ];
        }

        usort($items, static function (array $a, array $b): int {
            if ($a['name'] === 'laravel.log') {
                return -1;
            }
            if ($b['name'] === 'laravel.log') {
                return 1;
            }

            return $b['_mtime'] <=> $a['_mtime'];
        });

        return array_map(static function (array $item): array {
            unset($item['_mtime']);

            return $item;
        }, $items);
    }

    /**
     * @param  list<array{name: string, path: string, size_bytes: int, updated_at: string|null}>  $files
     * @return array{name: string, path: string, size_bytes: int, updated_at: string|null}|null
     */
    private function resolveSelectedFile(?string $requested, array $files): ?array
    {
        if ($files === []) {
            return null;
        }
        $clean = is_string($requested) ? basename(trim($requested)) : '';
        if ($clean !== '') {
            foreach ($files as $f) {
                if ($f['name'] === $clean) {
                    return $f;
                }
            }
        }

        return $files[0];
    }

    /**
     * @return array{content: string, truncated: bool, size_bytes: int, updated_at: string|null}
     */
    private function readTail(string $path, int $maxBytes): array
    {
        $size = (int) (@filesize($path) ?: 0);
        $mtime = @filemtime($path);
        $updatedAt = $mtime ? Carbon::createFromTimestamp($mtime, 'Asia/Jakarta')->toIso8601String() : null;

        if ($size === 0) {
            return ['content' => '', 'truncated' => false, 'size_bytes' => 0, 'updated_at' => $updatedAt];
        }

        $fp = @fopen($path, 'rb');
        if ($fp === false) {
            return ['content' => '', 'truncated' => false, 'size_bytes' => $size, 'updated_at' => $updatedAt];
        }

        $truncated = $size > $maxBytes;
        if ($truncated) {
            fseek($fp, -$maxBytes, SEEK_END);
            // Lewati potongan baris pertama yang terpotong di tengah
            fgets($fp);
        }

        $content = (string) stream_get_contents($fp);
        fclose($fp);

        return [
            'content' => $content,
            'truncated' => $truncated,
            'size_bytes' => $size,
            'updated_at' => $updatedAt,
        ];
    }

    /**
     * @return array{entries: list<array<string, mixed>>, truncated: bool, size_bytes: int, updated_at: string|null}
     */
    private function parseLogFile(string $path): array
    {
        $tail = $this->readTail($path, self::MAX_READ_BYTES);
        $raw = str_replace("\r\n", "\n", $tail['content']);

        if (trim($raw) === '') {
            return [
                'entries' => [],
                'truncated' => $tail['truncated'],
                'size_bytes' => $tail['size_bytes'],
                'updated_at' => $tail['updated_at'],
            ];
        }

        $lines = explode("\n", $raw);
        $entries = [];
        $current = null;
        $headerRegex = '/^\[(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?)\]\s+([A-Za-z0-9_-]+)\.([A-Z]+):\s*(.*)$/';

        foreach ($lines as $line) {
            if (preg_match($headerRegex, $line, $m) === 1) {
                if ($current !== null) {
                    $entries[] = $this->finalizeEntry($current);
                }
                $current = [
                    'timestamp' => $m[1],
                    'env' => strtolower($m[2]),
                    'level' => strtoupper($m[3]),
                    'message' => $m[4],
                    'trace_lines' => [],
                ];
            } elseif ($current !== null && trim($line) !== '') {
                $current['trace_lines'][] = $line;
            }
        }

        if ($current !== null) {
            $entries[] = $this->finalizeEntry($current);
        }

        // Terbaru di paling atas
        $entries = array_reverse($entries);

        return [
            'entries' => $entries,
            'truncated' => $tail['truncated'],
            'size_bytes' => $tail['size_bytes'],
            'updated_at' => $tail['updated_at'],
        ];
    }

    /**
     * @param  array{timestamp: string, env: string, level: string, message: string, trace_lines: list<string>}  $raw
     * @return array<string, mixed>
     */
    private function finalizeEntry(array $raw): array
    {
        $severity = match ($raw['level']) {
            'EMERGENCY', 'ALERT', 'CRITICAL', 'ERROR' => 'error',
            'WARNING' => 'warning',
            'NOTICE', 'INFO' => 'info',
            default => 'debug',
        };

        $msg = $this->sanitizeText(trim($raw['message']));
        $traceRaw = implode("\n", $raw['trace_lines']);
        $trace = $traceRaw !== '' ? $this->sanitizeText($traceRaw) : '';
        if (mb_strlen($trace) > self::MAX_TRACE_CHARS) {
            $trace = mb_substr($trace, 0, self::MAX_TRACE_CHARS)."\n... (stack trace dipotong agar tetap ringan)";
        }

        // Jika pesan utama sangat panjang (mis. konteks JSON besar), pecah ringkasan & detail
        $summaryMsg = $msg;
        if (mb_strlen($msg) > 360) {
            $summaryMsg = mb_substr($msg, 0, 360).'…';
            $trace = trim($msg.($trace !== '' ? "\n\n".$trace : ''));
            if (mb_strlen($trace) > self::MAX_TRACE_CHARS) {
                $trace = mb_substr($trace, 0, self::MAX_TRACE_CHARS)."\n... (detail dipotong)";
            }
        }

        $wibLabel = $raw['timestamp'];
        try {
            $tz = (string) config('app.timezone', 'UTC');
            $wibLabel = Carbon::parse($raw['timestamp'], $tz)
                ->setTimezone('Asia/Jakarta')
                ->format('d M Y, H:i:s').' WIB';
        } catch (Throwable) {
            // Biarkan format mentah jika tidak valid
        }

        return [
            'id' => substr(sha1($raw['timestamp'].'|'.$raw['level'].'|'.$msg), 0, 14),
            'timestamp' => $raw['timestamp'],
            'timestamp_wib' => $wibLabel,
            'env' => $raw['env'],
            'level' => $raw['level'],
            'severity' => $severity,
            'message' => $summaryMsg,
            'trace' => $trace,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function runtimeHealth(): array
    {
        $dbOk = false;
        $dbLatencyMs = null;
        $dbDriver = (string) config('database.default', 'mysql');
        $start = microtime(true);
        try {
            DB::select('SELECT 1');
            $dbOk = true;
            $dbLatencyMs = round((microtime(true) - $start) * 1000, 1);
        } catch (Throwable) {
            $dbOk = false;
        }

        $heartbeatRaw = null;
        $heartbeatAgeMinutes = null;
        try {
            $heartbeatRaw = CrmSetting::get('scheduler_last_heartbeat_at');
            if (is_string($heartbeatRaw) && $heartbeatRaw !== '') {
                $heartbeatAgeMinutes = (int) round(Carbon::parse($heartbeatRaw)->diffInMinutes(now(), true));
            }
        } catch (Throwable) {
            $heartbeatRaw = null;
        }

        $failedJobs = 0;
        $queuedJobs = 0;
        try {
            if (Schema::hasTable('failed_jobs')) {
                $failedJobs = (int) DB::table('failed_jobs')->count();
            }
            if (Schema::hasTable('jobs')) {
                $queuedJobs = (int) DB::table('jobs')->count();
            }
        } catch (Throwable) {
            // Abaikan bila tabel belum ada
        }

        $diskFree = @disk_free_space(storage_path());
        $diskTotal = @disk_total_space(storage_path());

        return [
            'app_env' => (string) config('app.env', 'production'),
            'app_debug' => (bool) config('app.debug', false),
            'php_version' => PHP_VERSION,
            'laravel_version' => app()->version(),
            'timezone' => 'Asia/Jakarta (WIB)',
            'server_time_wib' => now('Asia/Jakarta')->format('d M Y, H:i:s').' WIB',
            'memory_usage_mb' => round(memory_get_usage(true) / 1_048_576, 1),
            'memory_limit' => (string) ini_get('memory_limit'),
            'db_ok' => $dbOk,
            'db_driver' => $dbDriver,
            'db_latency_ms' => $dbLatencyMs,
            'scheduler_last_heartbeat_at' => $heartbeatRaw,
            'scheduler_age_minutes' => $heartbeatAgeMinutes,
            'scheduler_healthy' => $heartbeatAgeMinutes !== null && $heartbeatAgeMinutes <= 5,
            'failed_jobs_count' => $failedJobs,
            'queued_jobs_count' => $queuedJobs,
            'disk_free_gb' => is_numeric($diskFree) ? round(((float) $diskFree) / 1_073_741_824, 2) : null,
            'disk_total_gb' => is_numeric($diskTotal) ? round(((float) $diskTotal) / 1_073_741_824, 2) : null,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recentSyncLogs(): array
    {
        try {
            return SyncLog::query()
                ->with('channel:id,code,name')
                ->latest('id')
                ->limit(25)
                ->get()
                ->map(fn (SyncLog $log): array => [
                    'id' => $log->id,
                    'channel_name' => $log->channel?->name ?? 'Sistem',
                    'direction' => $log->direction,
                    'topic' => $log->topic,
                    'status' => $log->status,
                    'message' => $this->sanitizeText((string) ($log->message ?? '')),
                    'created_at' => $log->created_at?->setTimezone('Asia/Jakarta')->format('d M, H:i:s').' WIB',
                ])
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recentActivities(): array
    {
        try {
            return ActivityEvent::query()
                ->with('actor:id,name')
                ->latest('id')
                ->limit(20)
                ->get()
                ->map(fn (ActivityEvent $ev): array => [
                    'id' => $ev->id,
                    'module' => $ev->module,
                    'action' => $ev->action ?? 'system',
                    'actor_name' => $ev->actor?->name ?? 'Sistem Otomatis',
                    'message' => $this->sanitizeText($ev->message),
                    'created_at' => $ev->created_at?->setTimezone('Asia/Jakarta')->format('d M, H:i:s').' WIB',
                ])
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Daftar tugas background scheduler CRM Junso agar Admin tahu proses apa saja yang jalan otomatis.
     *
     * @return list<array{command: string, cadence: string, purpose: string}>
     */
    private function scheduledJobsOverview(): array
    {
        return [
            ['command' => 'crm:scheduler-heartbeat', 'cadence' => 'Setiap 1 menit', 'purpose' => 'Detak jantung scheduler agar status real-time terpantau'],
            ['command' => 'crm:social-publish', 'cadence' => 'Setiap 1 menit', 'purpose' => 'Upload otomatis video terjadwal ke TikTok, IG & Facebook'],
            ['command' => 'crm:ai-marketing-run', 'cadence' => 'Setiap 1 menit', 'purpose' => 'Jalankan antrean tugas Tim AI Marketing di latar belakang'],
            ['command' => 'crm:live-watch', 'cadence' => 'Setiap 1 menit', 'purpose' => 'Pengingat jadwal LIVE & penutupan otomatis sesi selesai'],
            ['command' => 'crm:sync-tiktok-analytics --days=3', 'cadence' => 'Setiap 2 menit', 'purpose' => 'Sinkron cepat data LIVE & video TikTok Shop 3 hari terakhir'],
            ['command' => 'crm:sync-all', 'cadence' => 'Setiap 5 menit', 'purpose' => 'Sinkron pesanan, produk, pelanggan & stok semua kanal aktif'],
            ['command' => 'crm:sync-tiktok-content', 'cadence' => 'Setiap 5 menit', 'purpose' => 'Tarik video organik akun resmi TikTok'],
            ['command' => 'crm:sync-shopee-media', 'cadence' => 'Setiap 5 menit', 'purpose' => 'Tarik data LIVE & video Shopee'],
            ['command' => 'crm:refresh-marketplace-tokens', 'cadence' => 'Setiap 30 menit', 'purpose' => 'Perpanjang token OAuth TikTok & Shopee sebelum kedaluwarsa'],
            ['command' => 'crm:backup-database', 'cadence' => 'Harian 02:30 WIB', 'purpose' => 'Backup database SQL terkompresi (.sql.gz), retensi 14 hari'],
            ['command' => 'crm:prune-logs', 'cadence' => 'Harian 03:00 WIB', 'purpose' => 'Bersihkan log sinkron & audit lama agar database ringan'],
        ];
    }
}
