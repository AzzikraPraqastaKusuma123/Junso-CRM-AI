<?php

namespace App\Services\Attendance;

use App\Models\AttendancePing;
use App\Models\AttendanceRecord;
use App\Models\AttendanceRequest;
use App\Models\AttendanceWarning;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Story absensi: linimasa satu karyawan dalam satu hari, dari peringatan telat, absen masuk, keluar dan kembali ke zona,
 * sampai absen pulang. Juga akumulasi kehadiran per bulan dan per tahun.
 */
class AttendanceStoryService
{
    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly AttendanceSettings $settings,
    ) {}

    /** @return array<string, mixed> */
    public function story(User $user, Carbon $day): array
    {
        $tz = AttendanceService::TZ;
        $now = $this->attendance->now();
        $record = $this->attendance->recordFor($user, $day);
        $events = [];
        $add = function (?Carbon $at, string $kind, string $title, string $detail = '', array $extra = []) use (&$events, $tz): void {
            $events[] = ['at' => $at?->copy()->setTimezone($tz)->format('H.i'), 'sort' => $at?->getTimestamp() ?? PHP_INT_MAX, 'kind' => $kind, 'title' => $title, 'detail' => $detail, ...$extra];
        };

        $workday = $this->attendance->isWorkday($day);
        $sch = $this->attendance->scheduleFor($user);
        $start = Carbon::parse($day->toDateString().' '.$sch['start'].':00', $tz);
        $alertAt = $this->attendance->lateAlertAt($user, $day);
        $leave = $this->attendance->approvedRequestOn($user, $day);

        if ($leave !== null) {
            $label = AttendanceRequest::TYPES[$leave->type] ?? $leave->type;
            $add($leave->decided_at ? Carbon::parse($leave->decided_at)->setTimezone($tz) : null, 'request', "{$label} disetujui".($leave->decider ? ' oleh '.$leave->decider->name : ''), (string) $leave->reason, [
                'attachment_url' => $leave->attachment_path ? route('attendance.attachment', $leave) : null,
            ]);
        }

        $checkIn = $record?->check_in_at?->copy()->setTimezone($tz);
        if ($workday && $leave === null && $record?->status !== AttendanceRecord::FIELD) {
            if (($checkIn === null && $now->gt($start) && $day->isSameDay($now)) || ($checkIn !== null && $checkIn->gt($start))) {
                $add($start, 'late_start', 'Lewat jam masuk '.$start->format('H.i').' WIB', $checkIn === null ? 'Belum absen masuk.' : 'Absen masuk setelah jam masuk.');
            }
            if (($checkIn === null && $now->gte($alertAt) && $day->isSameDay($now)) || ($checkIn !== null && $checkIn->gte($alertAt))) {
                $add($alertAt, 'alert', 'Peringatan merah dikirim', 'Sudah lewat '.$alertAt->format('H.i').' WIB dan belum absen masuk.');
            }
        }

        if ($record !== null && $checkIn !== null) {
            $raw = $record->ai_raw_json ?? [];
            $detail = $record->status === AttendanceRecord::LATE ? "Terlambat {$record->late_minutes} menit" : (AttendanceRecord::STATUS_LABELS[$record->status] ?? $record->status);
            if ($record->check_in_distance_m !== null) {
                $detail .= ', '.number_format((int) $record->check_in_distance_m, 0, ',', '.').' m dari kantor';
            }
            if (isset($raw['evidence_score'])) {
                $detail .= ', skor bukti '.(int) $raw['evidence_score'].'%';
            }
            $add($checkIn, 'in', 'Absen masuk', $detail, [
                'photo' => $record->check_in_photo_path ? route('attendance.photo', [$record, 'in']) : null,
                'zone' => $record->check_in_zone,
                'heavy' => $record->status === AttendanceRecord::LATE && $record->late_minutes >= (int) $this->settings->get('late_alert_minutes'),
            ]);
        }

        $path = [];
        if ($record !== null) {
            $pings = AttendancePing::query()->where('attendance_record_id', $record->id)->orderBy('recorded_at')->get();
            $prev = $record->check_in_zone === 'out' ? 'out' : 'in';
            foreach ($pings as $p) {
                $path[] = ['lat' => $p->lat, 'lng' => $p->lng, 'at' => $p->recorded_at->copy()->setTimezone($tz)->format('H.i')];
                if ($p->zone !== null && $p->zone !== 'none' && $p->zone !== $prev) {
                    $add($p->recorded_at, $p->zone === 'out' ? 'exit' : 'enter', $p->zone === 'out' ? 'Keluar zona kantor' : 'Kembali ke zona kantor',
                        $p->distance_m !== null ? number_format($p->distance_m, 0, ',', '.').' m dari kantor' : '', ['point' => ['lat' => $p->lat, 'lng' => $p->lng]]);
                    $prev = $p->zone;
                }
                if ($p->mock === true) {
                    $add($p->recorded_at, 'mock', 'Lokasi palsu terdeteksi', 'HP memakai aplikasi lokasi palsu.');
                }
            }
            if (count($path) > 400) {
                $step = (int) ceil(count($path) / 400);
                $path = array_values(array_filter($path, fn ($p, int $i): bool => $i % $step === 0, ARRAY_FILTER_USE_BOTH));
            }
        }

        foreach (AttendanceWarning::query()->where('user_id', $user->id)->whereDate('created_at', $day->toDateString())->get() as $w) {
            $add(Carbon::parse($w->created_at)->setTimezone($tz), 'warning', "Peringatan telat ke-{$w->count}", $w->message);
        }

        if ($record?->check_out_at !== null) {
            $detail = match (true) {
                $record->early_leave_minutes > 0 => "Pulang {$record->early_leave_minutes} menit lebih awal",
                $record->overtime_minutes > 0 => "Lembur {$record->overtime_minutes} menit",
                default => 'Sesuai jam pulang',
            };
            if ($record->check_out_zone === 'out') {
                $detail .= ', di luar zona kantor'.($record->check_out_distance_m !== null ? ' '.number_format((int) $record->check_out_distance_m, 0, ',', '.').' m dari kantor' : '');
            }
            if ($record->check_out_ai_status === 'flagged') {
                $detail .= '. Foto pulang perlu dicek: '.rtrim((string) $record->check_out_ai_summary, '.');
            }
            $add($record->check_out_at->copy()->setTimezone($tz), 'out', 'Absen pulang', $detail, [
                'photo' => $record->check_out_photo_path ? route('attendance.photo', [$record, 'out']) : null,
            ]);
        }
        if ($record?->status === AttendanceRecord::ABSENT) {
            $add(null, 'absent', 'Alpha', (string) ($record->note ?? 'Tidak absen sampai akhir hari.'));
        }
        if ((int) $record?->out_zone_minutes > 0) {
            $add(null, 'exit', 'Total di luar zona kantor '.AttendanceInsightService::duration((int) $record->out_zone_minutes), 'Dihitung saat jam kerja, sejak absen masuk sampai absen pulang.');
        }
        if ((int) $record?->gps_off_minutes > 0) {
            $add(null, 'alert', 'Total lokasi tidak terkirim '.AttendanceInsightService::duration((int) $record->gps_off_minutes), 'GPS, data internet, atau HP mati saat jam kerja.');
        }
        if ($events === []) {
            $add(null, 'empty', $workday ? 'Belum ada kegiatan absen' : 'Bukan hari kerja', '');
        }

        usort($events, fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);

        return [
            'user_id' => (int) $user->id,
            'name' => (string) $user->name,
            'date' => $day->toDateString(),
            'date_label' => $day->translatedFormat('l, d F Y'),
            'status_label' => $record !== null ? (AttendanceRecord::STATUS_LABELS[$record->status] ?? $record->status) : null,
            'events' => array_map(function (array $e): array {
                unset($e['sort']);

                return $e;
            }, $events),
            'path' => $path,
            'office' => $record?->location ? ['name' => $record->location->name, 'lat' => $record->location->latitude, 'lng' => $record->location->longitude, 'radius' => $record->location->radius_meters] : null,
        ];
    }

    /**
     * Akumulasi per karyawan: bulan terpilih dan tahun berjalan sampai hari ini.
     *
     * @return list<array<string, mixed>>
     */
    public function accumulation(Carbon $month): array
    {
        $today = $this->attendance->today();
        $yearStart = $month->copy()->startOfYear();
        $yearEnd = $month->copy()->endOfYear()->min($today);
        $users = $this->attendance->subjects();
        if ($users->isEmpty() || $yearStart->gt($yearEnd)) {
            return [];
        }
        $heavy = (int) $this->settings->get('late_alert_minutes');
        $limit = (int) $this->settings->get('late_warning_limit');
        $records = AttendanceRecord::query()->whereIn('user_id', $users->pluck('id'))
            ->whereDate('attendance_date', '>=', $yearStart->toDateString())->whereDate('attendance_date', '<=', $yearEnd->toDateString())
            ->get(['user_id', 'attendance_date', 'status', 'late_minutes', 'check_in_at', 'check_out_at'])->groupBy('user_id');
        $warnings = AttendanceWarning::query()->whereIn('user_id', $users->pluck('id'))->where('period', 'like', $month->format('Y').'-%')
            ->get(['user_id', 'period'])->groupBy('user_id');
        $monthKey = $month->format('Y-m');

        $sum = function ($list) use ($heavy, $today): array {
            $late = $list->where('status', AttendanceRecord::LATE);

            return [
                'late' => $late->count(),
                'late_minutes' => (int) $late->sum('late_minutes'),
                'late_heavy' => $late->filter(fn ($r): bool => (int) $r->late_minutes >= $heavy)->count(),
                'on_time' => $list->where('status', AttendanceRecord::ON_TIME)->count(),
                'absent' => $list->where('status', AttendanceRecord::ABSENT)->count(),
                'excused' => $list->where('status', AttendanceRecord::EXCUSED)->count(),
                'sick' => $list->where('status', AttendanceRecord::SICK)->count(),
                'leave' => $list->where('status', AttendanceRecord::LEAVE)->count(),
                'field' => $list->where('status', AttendanceRecord::FIELD)->count(),
                'missing_checkout' => $list->filter(fn ($r): bool => $r->check_in_at !== null && $r->check_out_at === null && $r->attendance_date->toDateString() < $today->toDateString())->count(),
            ];
        };

        $rows = [];
        foreach ($users as $user) {
            $list = $records->get($user->id, collect());
            $inMonth = $list->filter(fn ($r): bool => $r->attendance_date->format('Y-m') === $monthKey);
            $w = $warnings->get($user->id, collect());
            $monthSum = $sum($inMonth);
            $rows[] = [
                'user_id' => (int) $user->id,
                'name' => (string) $user->name,
                'month' => [...$monthSum, 'warnings' => $w->where('period', $monthKey)->count()],
                'year' => [...$sum($list), 'warnings' => $w->count()],
                'over_limit' => $monthSum['late'] > $limit,
                'limit' => $limit,
            ];
        }
        usort($rows, fn (array $a, array $b): int => [$b['month']['late'], $b['month']['late_minutes']] <=> [$a['month']['late'], $a['month']['late_minutes']]);

        return $rows;
    }

    public const DAY_NAMES = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];

    public const MONTH_NAMES = [1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April', 5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'];

    /**
     * Rekap absen datang dan pulang satu karyawan per hari dalam satu bulan, dari tanggal 1 sampai hari ini.
     * Hari tanpa catatan ditandai Libur, pengajuan yang disetujui, Belum absen untuk hari ini, atau Tidak ada catatan.
     * Foto datang dan pulang ikut dikirim untuk story foto, termasuk saat telat.
     *
     * @return array<string, mixed>
     */
    public function recap(User $user, Carbon $month): array
    {
        $tz = AttendanceService::TZ;
        $today = $this->attendance->today();
        $first = $month->copy()->startOfMonth()->startOfDay();
        $last = $month->copy()->endOfMonth()->startOfDay()->min($today);
        $records = $first->gt($last) ? collect() : AttendanceRecord::query()->where('user_id', $user->id)
            ->whereDate('attendance_date', '>=', $first->toDateString())->whereDate('attendance_date', '<=', $last->toDateString())
            ->get()->keyBy(fn (AttendanceRecord $r): string => $r->attendance_date->toDateString());

        // Hari sebelum akun dibuat atau sebelum absensi mulai dipakai tidak dihitung, jadi tidak ditandai merah.
        $firstRecord = AttendanceRecord::query()->min('attendance_date');
        $since = max($user->created_at?->copy()->setTimezone($tz)->toDateString() ?? '0000-00-00', $firstRecord !== null ? substr((string) $firstRecord, 0, 10) : '9999-12-31');
        $days = [];
        $sum = ['present' => 0, 'on_time' => 0, 'late' => 0, 'late_minutes' => 0, 'leave' => 0, 'absent' => 0, 'no_checkout' => 0, 'work_minutes' => 0];
        for ($d = $last->copy(); $d->gte($first); $d->subDay()) {
            $key = $d->toDateString();
            $r = $records->get($key);
            $in = $r?->check_in_at?->copy()->setTimezone($tz);
            $out = $r?->check_out_at?->copy()->setTimezone($tz);
            $minutes = $in !== null && $out !== null ? max(0, (int) $in->diffInMinutes($out)) : null;
            $leave = $r === null ? $this->attendance->approvedRequestOn($user, $d) : null;
            $holiday = $r === null ? $this->attendance->holiday($d) : null;
            $state = match (true) {
                $r !== null => (string) $r->status,
                $leave !== null => 'request',
                ! $this->attendance->isWorkday($d) => 'off',
                $d->isSameDay($today) => 'pending',
                $key < $since => 'before',
                default => 'none',
            };
            $label = match ($state) {
                'request' => AttendanceRequest::TYPES[$leave->type] ?? 'Pengajuan',
                'off' => $holiday !== null ? 'Libur: '.$holiday->name : 'Libur',
                'pending' => 'Belum absen',
                'before' => 'Belum mulai absen',
                'none' => 'Tidak ada catatan',
                default => AttendanceRecord::STATUS_LABELS[$state] ?? $state,
            };
            if ($in !== null) {
                $sum['present']++;
                $sum['on_time'] += $state === AttendanceRecord::ON_TIME ? 1 : 0;
                if ($state === AttendanceRecord::LATE) {
                    $sum['late']++;
                    $sum['late_minutes'] += (int) $r->late_minutes;
                }
                if ($out === null && ! $d->isSameDay($today)) {
                    $sum['no_checkout']++;
                }
                $sum['work_minutes'] += $minutes ?? 0;
            }
            $sum['leave'] += in_array($state, ['request', AttendanceRecord::EXCUSED, AttendanceRecord::SICK, AttendanceRecord::LEAVE], true) ? 1 : 0;
            $sum['absent'] += $state === AttendanceRecord::ABSENT ? 1 : 0;
            $days[] = [
                'date' => $key,
                'day' => self::DAY_NAMES[(int) $d->isoWeekday()],
                'date_label' => $d->day.' '.self::MONTH_NAMES[(int) $d->month].' '.$d->year,
                'check_in' => $in?->format('H.i'),
                'check_out' => $out?->format('H.i'),
                'photo_in' => $r?->check_in_photo_path ? route('attendance.photo', [$r, 'in']) : null,
                'photo_out' => $r?->check_out_photo_path ? route('attendance.photo', [$r, 'out']) : null,
                'out_flag' => $r?->check_out_ai_status === 'flagged',
                'work_minutes' => $minutes,
                'state' => $state,
                'label' => $label,
                'late_minutes' => $state === AttendanceRecord::LATE ? (int) $r->late_minutes : 0,
                'mode' => $r?->mode,
                'location' => $r?->location?->name,
                'review' => $r !== null && $r->review_status === 'pending',
            ];
        }

        return [
            'user_id' => (int) $user->id,
            'name' => (string) $user->name,
            'month' => $month->format('Y-m'),
            'month_label' => self::MONTH_NAMES[(int) $month->month].' '.$month->year,
            'prev' => $month->copy()->subMonthNoOverflow()->format('Y-m'),
            'next' => $month->copy()->addMonthNoOverflow()->startOfMonth()->lte($today) ? $month->copy()->addMonthNoOverflow()->format('Y-m') : null,
            'summary' => $sum,
            'days' => $days,
        ];
    }
}
