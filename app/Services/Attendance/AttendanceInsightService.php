<?php

namespace App\Services\Attendance;

use App\Models\AttendanceRecord;
use App\Models\User;
use App\Services\Assistant\GeminiAssistant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Analisis kehadiran. Angka dan skor dihitung dengan rumus tetap di sini, bukan oleh AI.
 * AI hanya dipakai saat tombol Analisis AI ditekan, untuk menulis ringkasan dari angka yang sudah jadi.
 * Yang dikirim ke AI hanya nama dan angka, tanpa foto dan tanpa lokasi.
 */
class AttendanceInsightService
{
    /** Bobot skor disiplin dalam persen. */
    public const WEIGHTS = ['tepat_waktu' => 45, 'hadir' => 25, 'absen_pulang' => 15, 'menit_telat' => 15];

    private const WEEKDAYS = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];

    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly GeminiAssistant $gemini,
    ) {}

    /**
     * Rekap satu bulan per akun, sampai hari ini bila bulan berjalan.
     *
     * @param  list<User>|null  $users
     * @return list<array<string, mixed>>
     */
    public function monthStats(Carbon $month, ?array $users = null): array
    {
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth();
        $today = $this->attendance->today();
        if ($end->gt($today)) {
            $end = $today->copy();
        }
        $users ??= $this->attendance->subjects()->all();
        if ($users === [] || $start->gt($end)) {
            return array_map(fn (User $u): array => $this->emptyRow($u), $users);
        }

        $records = AttendanceRecord::query()->whereIn('user_id', array_map(fn (User $u): int => (int) $u->id, $users))
            ->whereDate('attendance_date', '>=', $start->toDateString())->whereDate('attendance_date', '<=', $end->toDateString())
            ->get()->groupBy('user_id');

        $workdays = [];
        for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
            if ($this->attendance->isWorkday($d)) {
                $workdays[] = $d->toDateString();
            }
        }

        $rows = [];
        foreach ($users as $user) {
            $list = $records->get($user->id, collect());
            $byDate = $list->keyBy(fn (AttendanceRecord $r): string => $r->attendance_date->toDateString());
            $count = fn (string $status): int => $list->where('status', $status)->count();

            $onTime = $count(AttendanceRecord::ON_TIME);
            $late = $count(AttendanceRecord::LATE);
            $field = $count(AttendanceRecord::FIELD);
            $off = $count(AttendanceRecord::EXCUSED) + $count(AttendanceRecord::SICK) + $count(AttendanceRecord::LEAVE);
            $absent = $count(AttendanceRecord::ABSENT);
            $checkedIn = $list->whereNotNull('check_in_at');
            $checkedInPast = $checkedIn->filter(fn (AttendanceRecord $r): bool => $r->attendance_date->toDateString() < $today->toDateString());
            $missingOut = $checkedInPast->whereNull('check_out_at')->count();
            $lateMinutes = $list->where('status', AttendanceRecord::LATE)->avg('late_minutes');
            // Hanya hari yang tercatat dihitung: hari sebelum absensi dipakai tidak dianggap bolos.
            $present = $onTime + $late + $field;
            $expected = $present + $absent;

            $nearDeadline = $checkedIn->filter(function (AttendanceRecord $r) use ($user): bool {
                if ($r->status !== AttendanceRecord::ON_TIME) {
                    return false;
                }
                $start = Carbon::parse($r->attendance_date->toDateString().' '.$this->attendance->scheduleFor($user)['start'].':00', AttendanceService::TZ);
                $diff = $start->getTimestamp() - $r->check_in_at->getTimestamp();

                return $diff >= 0 && $diff <= 120;
            })->count();
            // Izin atau sakit yang menempel hari libur, misalnya Senin setelah Minggu atau Sabtu sebelum Minggu.
            $leavePattern = $list->whereIn('status', [AttendanceRecord::EXCUSED, AttendanceRecord::SICK])->filter(function (AttendanceRecord $r): bool {
                $d = Carbon::parse($r->attendance_date->toDateString(), AttendanceService::TZ);

                return ! $this->attendance->isWorkday($d->copy()->subDay()) || ! $this->attendance->isWorkday($d->copy()->addDay());
            })->count();
            $aiFails = (int) $list->sum(fn (AttendanceRecord $r): int => (int) (($r->ai_raw_json ?? [])['failed_attempts'] ?? 0))
                + $list->whereIn('ai_status', ['rejected', 'needs_review'])->count();

            $streak = 0;
            foreach (array_reverse($workdays) as $date) {
                $r = $byDate->get($date);
                if ($r === null && $date === $today->toDateString()) {
                    continue;
                }
                if ($r !== null && in_array($r->status, [AttendanceRecord::EXCUSED, AttendanceRecord::SICK, AttendanceRecord::LEAVE], true)) {
                    continue;
                }
                if ($r === null || ! in_array($r->status, [AttendanceRecord::ON_TIME, AttendanceRecord::FIELD], true)) {
                    break;
                }
                $streak++;
            }

            $score = null;
            if ($expected > 0) {
                $onTimeRate = min(1, ($onTime + $field) / $expected);
                $attendRate = min(1, $present / $expected);
                $outRate = $checkedInPast->count() > 0 ? ($checkedInPast->count() - $missingOut) / $checkedInPast->count() : 1;
                $lateScore = $late > 0 ? max(0, 1 - ((float) $lateMinutes) / 60) : 1;
                $score = (int) round(self::WEIGHTS['tepat_waktu'] * $onTimeRate + self::WEIGHTS['hadir'] * $attendRate
                    + self::WEIGHTS['absen_pulang'] * $outRate + self::WEIGHTS['menit_telat'] * $lateScore);
            }

            $rows[] = [
                'user_id' => (int) $user->id,
                'name' => (string) $user->name,
                'workdays' => count($workdays),
                'expected' => $expected,
                'on_time' => $onTime,
                'late' => $late,
                'field' => $field,
                'off' => $off,
                'absent' => $absent,
                'avg_late_minutes' => $late > 0 ? (int) round((float) $lateMinutes) : 0,
                'total_late_minutes' => (int) $list->where('status', AttendanceRecord::LATE)->sum('late_minutes'),
                'missing_checkout' => $missingOut,
                'near_deadline' => $nearDeadline,
                'ai_flags' => $aiFails,
                'pending_review' => $list->where('review_status', 'pending')->count(),
                'overtime_minutes' => (int) $list->sum('overtime_minutes'),
                'out_zone_minutes' => (int) $list->sum('out_zone_minutes'),
                'gps_off_minutes' => (int) $list->sum('gps_off_minutes'),
                'leave_pattern' => $leavePattern,
                'streak' => $streak,
                'score' => $score,
            ];
        }

        return $rows;
    }

    /**
     * Pola tim: hari paling sering telat, perubahan skor dari bulan lalu, dan anomali.
     *
     * @return array{weekday_late: list<array{day: string, count: int}>, trends: list<array<string, mixed>>, anomalies: list<string>}
     */
    public function patterns(Carbon $month): array
    {
        $now = $this->monthStats($month);
        $prev = collect($this->monthStats($month->copy()->subMonthNoOverflow()))->keyBy('user_id');

        $weekday = array_fill_keys(array_keys(self::WEEKDAYS), 0);
        AttendanceRecord::query()->where('status', AttendanceRecord::LATE)
            ->whereDate('attendance_date', '>=', $month->copy()->startOfMonth()->toDateString())
            ->whereDate('attendance_date', '<=', $month->copy()->endOfMonth()->toDateString())
            ->get(['attendance_date'])->each(function (AttendanceRecord $r) use (&$weekday): void {
                $weekday[(int) $r->attendance_date->isoWeekday()]++;
            });

        $trends = [];
        $anomalies = [];
        foreach ($now as $row) {
            $before = $prev->get($row['user_id']);
            if ($row['score'] !== null && $before !== null && $before['score'] !== null) {
                $trends[] = ['name' => $row['name'], 'score' => $row['score'], 'before' => $before['score'], 'change' => $row['score'] - $before['score']];
            }
            if ($row['near_deadline'] >= 3) {
                $anomalies[] = "{$row['name']} {$row['near_deadline']} kali absen di 2 menit terakhir sebelum jam masuk.";
            }
            if ($row['missing_checkout'] >= 3) {
                $anomalies[] = "{$row['name']} {$row['missing_checkout']} kali lupa absen pulang.";
            }
            if ($row['ai_flags'] >= 3) {
                $anomalies[] = "{$row['name']} {$row['ai_flags']} kali foto absen tidak lolos atau perlu dicek.";
            }
            if ($row['absent'] >= 2) {
                $anomalies[] = "{$row['name']} {$row['absent']} kali Alpha bulan ini.";
            }
            if (($row['leave_pattern'] ?? 0) >= 2) {
                $anomalies[] = "{$row['name']} {$row['leave_pattern']} kali izin atau sakit di hari yang menempel libur, seperti Senin atau Sabtu.";
            }
            if (($row['out_zone_minutes'] ?? 0) >= 120) {
                $anomalies[] = "{$row['name']} total ".self::duration((int) $row['out_zone_minutes']).' di luar zona kantor saat jam kerja bulan ini.';
            }
            if (($row['gps_off_minutes'] ?? 0) >= 60) {
                $anomalies[] = "{$row['name']} total ".self::duration((int) $row['gps_off_minutes']).' lokasi tidak terkirim saat jam kerja bulan ini.';
            }
        }
        usort($trends, fn (array $a, array $b): int => $a['change'] <=> $b['change']);

        return [
            'weekday_late' => array_values(array_map(fn (int $d): array => ['day' => self::WEEKDAYS[$d], 'count' => $weekday[$d]], array_keys(self::WEEKDAYS))),
            'trends' => $trends,
            'anomalies' => $anomalies,
        ];
    }

    /**
     * Ringkasan AI dari angka yang sudah dihitung. Disimpan 6 jam per bulan supaya tidak boros token.
     *
     * @return array{ringkasan: string, poin: list<string>, at: string}
     */
    public function aiSummary(Carbon $month, User $actor, bool $fresh = false): array
    {
        $key = 'attendance:ai-summary:'.$month->format('Y-m');
        if (! $fresh && is_array($cached = Cache::get($key))) {
            return $cached;
        }
        if (! $this->gemini->isConfigured()) {
            throw new RuntimeException('AI belum diatur. Minta Administrator mengisi kunci AI di Setelan API.');
        }

        $stats = $this->monthStats($month);
        $patterns = $this->patterns($month);
        $lines = array_map(fn (array $r): string => sprintf(
            '%s: skor %s, tepat waktu %d, terlambat %d (rata-rata %d menit), alpha %d, izin/sakit/cuti %d, izin atau sakit menempel libur %d, lupa pulang %d, absen mepet %d, foto bermasalah %d, di luar zona %d menit, lokasi mati %d menit, beruntun tepat waktu %d hari',
            $r['name'], $r['score'] ?? 'belum ada', $r['on_time'], $r['late'], $r['avg_late_minutes'], $r['absent'], $r['off'], $r['leave_pattern'] ?? 0, $r['missing_checkout'], $r['near_deadline'], $r['ai_flags'], $r['out_zone_minutes'] ?? 0, $r['gps_off_minutes'] ?? 0, $r['streak'],
        ), $stats);
        $weekday = implode(', ', array_map(fn (array $w): string => $w['day'].' '.$w['count'], $patterns['weekday_late']));
        $trend = implode(', ', array_map(fn (array $t): string => "{$t['name']} {$t['before']} ke {$t['score']}", $patterns['trends']));

        $system = 'Kamu Head of Operations dan HR untuk tim Junso. Tulis analisis kehadiran yang adil dan praktis dalam bahasa Indonesia. '
            .'Pakai hanya angka yang diberikan, jangan mengarang. Jangan menghakimi pribadi, fokus pada pola dan langkah perbaikan.';
        $prompt = 'Bulan '.$month->translatedFormat('F Y').". Jam masuk standar {$this->attendance->scheduleFor($actor)['start']} WIB.\n"
            ."Angka per karyawan:\n".implode("\n", $lines)."\n"
            ."Telat per hari: {$weekday}.\n"
            .'Perubahan skor dari bulan lalu: '.($trend !== '' ? $trend : 'belum ada data bulan lalu').".\n"
            .'Anomali: '.($patterns['anomalies'] !== [] ? implode(' ', $patterns['anomalies']) : 'tidak ada').".\n"
            .'Isi ringkasan dua sampai tiga kalimat, dan poin berisi tiga sampai lima temuan atau saran yang bisa langsung dijalankan.';

        $schema = [
            'type' => 'OBJECT',
            'properties' => [
                'ringkasan' => ['type' => 'STRING'],
                'poin' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
            ],
            'required' => ['ringkasan', 'poin'],
        ];
        $data = $this->gemini->structured($system, $prompt, $schema, 'attendance.insight', 900, null, $actor->id)['data'] ?? [];

        $result = [
            'ringkasan' => mb_substr(trim((string) ($data['ringkasan'] ?? '')), 0, 1200),
            'poin' => array_values(array_slice(array_filter(array_map(fn ($p): string => mb_substr(trim((string) $p), 0, 400), (array) ($data['poin'] ?? []))), 0, 6)),
            'at' => $this->attendance->now()->format('d M H.i').' WIB',
        ];
        Cache::put($key, $result, now()->addHours(6));

        return $result;
    }

    /** @return array<string, mixed> */
    private function emptyRow(User $u): array
    {
        return [
            'user_id' => (int) $u->id, 'name' => (string) $u->name, 'workdays' => 0, 'expected' => 0, 'on_time' => 0, 'late' => 0, 'field' => 0,
            'off' => 0, 'absent' => 0, 'avg_late_minutes' => 0, 'total_late_minutes' => 0, 'missing_checkout' => 0, 'near_deadline' => 0,
            'ai_flags' => 0, 'pending_review' => 0, 'overtime_minutes' => 0, 'out_zone_minutes' => 0, 'gps_off_minutes' => 0, 'leave_pattern' => 0, 'streak' => 0, 'score' => null,
        ];
    }

    /** Lama dalam jam dan menit, misalnya 2 jam 15 menit. */
    public static function duration(int $minutes): string
    {
        $h = intdiv(max(0, $minutes), 60);
        $m = max(0, $minutes) % 60;

        return trim(($h > 0 ? $h.' jam ' : '').($m > 0 || $h === 0 ? $m.' menit' : ''));
    }
}
