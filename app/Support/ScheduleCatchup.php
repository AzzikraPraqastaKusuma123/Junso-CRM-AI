<?php

namespace App\Support;

use App\Models\CrmSetting;
use Cron\CronExpression;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Jadwal susulan untuk tugas harian dan mingguan.
 *
 * Scheduler Laravel hanya menjalankan tugas pada menit yang tepat, jadi bila Cron Job hosting
 * mati atau hanya hidup pada jam tertentu, backup database, laporan, dan ringkasan harian
 * tidak pernah jalan. Kelas ini mencatat kapan tiap tugas terakhir berjalan, lalu
 * menjalankan tugas yang terlewat satu per satu begitu cron hidup lagi.
 */
class ScheduleCatchup
{
    private const RUNS_KEY = 'schedule_catchup_runs';

    private const HOURS_KEY = 'scheduler_heartbeat_hours';

    private const SPECS_KEY = 'schedule_catchup_specs';

    /** Jeda setelah jam jadwal supaya scheduler biasa mendapat giliran lebih dulu. */
    private const GRACE_MINUTES = 5;

    /** Tugas terlewat lebih lama dari ini tidak disusulkan lagi. */
    private const MAX_LATE_HOURS = 24;

    /**
     * Laporan dan pesan yang hanya masuk akal pada hari yang sama. Laporan sore tidak dikirim
     * keesokan paginya; tugas lain seperti backup tetap disusulkan walau sudah berganti hari.
     */
    private const SAME_DAY_ONLY = [
        'crm:assistant-briefing',
        'crm:not-groups',
        'crm:tiktok-sample-reminders',
        'crm:retention-run',
        'crm:weekly-recap',
        'crm:wa-group-community',
    ];

    private const LABELS = [
        'crm:backup-database' => 'Backup database',
        'crm:recalculate-rfm' => 'Hitung ulang segmen pelanggan',
        'crm:prune-logs' => 'Bersih-bersih log lama',
        'crm:tiktok-daily-stats' => 'Ringkasan harian TikTok Shop',
        'crm:assistant-briefing' => 'Briefing Asisten AI',
        'crm:not-groups' => 'Laporan grup NOT',
        'crm:tiktok-sample-reminders' => 'Pengingat sampel TikTok',
        'crm:retention-run' => 'Otomasi retensi pelanggan',
        'crm:weekly-recap' => 'Rekap mingguan',
        'crm:wa-group-community' => 'Pesan grup komunitas WA',
    ];

    /** Pasang pencatat waktu jalan pada setiap tugas harian dan mingguan. */
    public static function register(Schedule $schedule): void
    {
        $specs = [];
        foreach (self::dailyEvents($schedule) as $key => $event) {
            $event->before(static fn () => self::markRan($key));
            $specs[$key] = [$event->expression, (string) ($event->timezone ?: config('app.timezone'))];
        }

        // Disimpan supaya dasbor web, yang tidak memuat daftar jadwal, tetap tahu tugas mana yang tertinggal.
        try {
            $encoded = json_encode($specs);
            if ($specs !== [] && CrmSetting::get(self::SPECS_KEY) !== $encoded) {
                CrmSetting::set(self::SPECS_KEY, $encoded);
            }
        } catch (Throwable) {
        }
    }

    /**
     * Tugas harian dan mingguan yang terdaftar, dengan kunci berupa perintah artisan-nya.
     *
     * @return array<string, Event>
     */
    public static function dailyEvents(Schedule $schedule): array
    {
        $events = [];
        foreach ($schedule->events() as $event) {
            $command = self::commandOf($event);
            if ($command === null || preg_match('/^\d+ \d+ \* \* [\d*,\-]+$/', $event->expression) !== 1) {
                continue;
            }
            $events[$command] = $event;
        }

        return $events;
    }

    public static function markRan(string $command): void
    {
        $runs = self::runs();
        $runs[$command] = now()->toIso8601String();
        CrmSetting::set(self::RUNS_KEY, json_encode($runs));
    }

    /**
     * Jalankan paling banyak satu tugas yang terlewat. Dipanggil tiap menit.
     *
     * @return string|null perintah yang disusulkan
     */
    public static function runDue(Schedule $schedule): ?string
    {
        $runs = self::runs();
        $seeded = false;

        foreach (self::dailyEvents($schedule) as $command => $event) {
            // Tugas yang belum pernah tercatat dianggap sudah jalan, supaya pemasangan pertama
            // tidak mengirim ulang laporan yang mungkin sudah terkirim hari ini.
            if (! isset($runs[$command])) {
                $runs[$command] = now()->toIso8601String();
                $seeded = true;

                continue;
            }

            $due = self::previousDue($event->expression, $event->timezone);
            if ($due === null || ! self::shouldCatchUp($command, $due, Carbon::parse($runs[$command]), $event->timezone)) {
                continue;
            }

            if ($seeded) {
                CrmSetting::set(self::RUNS_KEY, json_encode($runs));
            }
            self::markRan($command);
            Log::info("[schedule.catchup] menyusulkan {$command} yang terlewat pada {$due->toIso8601String()}");
            try {
                Artisan::call($command);
            } catch (Throwable $e) {
                Log::warning("[schedule.catchup] {$command} gagal: ".$e->getMessage());
            }

            return $command;
        }

        if ($seeded) {
            CrmSetting::set(self::RUNS_KEY, json_encode($runs));
        }

        return null;
    }

    public static function shouldCatchUp(string $command, Carbon $due, Carbon $lastRun, mixed $timezone = null): bool
    {
        $now = now();
        if ($lastRun->greaterThanOrEqualTo($due)) {
            return false;
        }
        if ($due->diffInMinutes($now, true) < self::GRACE_MINUTES || $due->diffInHours($now, true) >= self::MAX_LATE_HOURS) {
            return false;
        }
        $tz = is_string($timezone) && $timezone !== '' ? $timezone : 'Asia/Jakarta';
        foreach (self::SAME_DAY_ONLY as $prefix) {
            if (str_starts_with($command, $prefix) && $due->copy()->timezone($tz)->toDateString() !== $now->copy()->timezone($tz)->toDateString()) {
                return false;
            }
        }

        return true;
    }

    /** Catat jam-jam yang punya detak cron, untuk mengenali cron yang hanya hidup sebagian hari. */
    public static function recordHeartbeat(): void
    {
        $stamp = now()->utc()->format('Y-m-d H');
        $hours = self::hours();
        if (in_array($stamp, $hours, true)) {
            return;
        }
        $hours[] = $stamp;
        CrmSetting::set(self::HOURS_KEY, json_encode(array_values(array_slice($hours, -72))));
    }

    /**
     * Kesehatan cron untuk dasbor Administrator.
     *
     * @return array{known: bool, partial: bool, hours_24: int, last_heartbeat: string|null, missed: list<string>}
     */
    public static function health(): array
    {
        $hours = self::hours();
        $cutoff = now()->utc()->subHours(24)->format('Y-m-d H');
        $recent = array_filter($hours, static fn (string $h): bool => $h > $cutoff);
        $known = $hours !== [] && $hours[0] <= $cutoff;
        $count = count($recent);

        $missed = [];
        $runs = self::runs();
        $specs = json_decode((string) CrmSetting::get(self::SPECS_KEY, '[]'), true);
        foreach (is_array($specs) ? $specs : [] as $command => $spec) {
            $due = is_array($spec) ? self::previousDue((string) ($spec[0] ?? ''), $spec[1] ?? null) : null;
            if ($due === null || ! isset($runs[$command]) || $due->diffInMinutes(now(), true) < 60) {
                continue;
            }
            if (Carbon::parse($runs[$command])->lessThan($due)) {
                $name = strtok($command, ' ') ?: $command;
                $label = self::LABELS[$name] ?? $name;
                $missed[$label] = $label;
            }
        }

        $last = CrmSetting::get('scheduler_last_heartbeat_at');

        return [
            'known' => $known,
            'partial' => $known && $count < 20,
            'hours_24' => $count,
            'last_heartbeat' => is_string($last) && $last !== '' ? $last : null,
            'missed' => array_values($missed),
        ];
    }

    private static function previousDue(string $expression, mixed $timezone): ?Carbon
    {
        try {
            $tz = $timezone ?: config('app.timezone');
            $date = (new CronExpression($expression))->getPreviousRunDate(now(), 0, true, is_string($tz) ? $tz : null);

            return Carbon::instance($date);
        } catch (Throwable) {
            return null;
        }
    }

    private static function commandOf(Event $event): ?string
    {
        $raw = (string) $event->command;
        if (preg_match('/artisan[\'"]?\s+(crm:.+)$/', $raw, $m) !== 1) {
            return null;
        }

        return trim($m[1]);
    }

    /** @return array<string, string> */
    private static function runs(): array
    {
        $decoded = json_decode((string) CrmSetting::get(self::RUNS_KEY, '[]'), true);

        return is_array($decoded) ? array_filter($decoded, 'is_string') : [];
    }

    /** @return list<string> */
    private static function hours(): array
    {
        $decoded = json_decode((string) CrmSetting::get(self::HOURS_KEY, '[]'), true);

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
    }
}
