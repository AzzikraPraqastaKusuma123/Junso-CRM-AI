<?php

namespace App\Services\Attendance;

use App\Models\AttendanceRecord;
use App\Models\AttendanceWarning;
use App\Models\User;
use App\Services\ActivityService;
use App\Services\Assistant\GeminiAssistant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Peringatan telat: setiap keterlambatan yang melewati batas per bulan, misalnya ke-6 bila batasnya 5,
 * langsung dicatat dan dikabarkan ke karyawan dan Owner dengan angka yang dihitung server.
 * Ringkasan pola dari AI ditulis menyusul oleh jadwal tiap menit, hanya dari angka, tanpa foto dan lokasi.
 */
class AttendanceWarningService
{
    private const WEEKDAYS = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];

    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly AttendanceSettings $settings,
        private readonly ActivityService $activity,
        private readonly GeminiAssistant $gemini,
    ) {}

    /** @return array{count: int, minutes: int, records: Collection<int, AttendanceRecord>} */
    public function lateInMonth(User $user, Carbon $month): array
    {
        $records = AttendanceRecord::query()->where('user_id', $user->id)->where('status', AttendanceRecord::LATE)
            ->whereDate('attendance_date', '>=', $month->copy()->startOfMonth()->toDateString())
            ->whereDate('attendance_date', '<=', $month->copy()->endOfMonth()->toDateString())
            ->orderBy('attendance_date')->get();

        return ['count' => $records->count(), 'minutes' => (int) $records->sum('late_minutes'), 'records' => $records];
    }

    /** Dipanggil setelah absen masuk terlambat. Mengembalikan peringatan baru, atau null bila belum melewati batas. */
    public function check(User $user, AttendanceRecord $record): ?AttendanceWarning
    {
        $limit = (int) $this->settings->get('late_warning_limit');
        $month = Carbon::parse($record->attendance_date->toDateString(), AttendanceService::TZ)->startOfMonth();
        $late = $this->lateInMonth($user, $month);
        if ($late['count'] <= $limit) {
            return null;
        }

        $monthLabel = $month->translatedFormat('F Y');
        $message = sprintf(
            '%s telat %d kali di %s, lebih dari batas %d kali. Total telat %d menit, terakhir %d menit pada %s.',
            $user->name, $late['count'], $monthLabel, $limit, $late['minutes'], (int) $record->late_minutes,
            $record->attendance_date->translatedFormat('l d M'),
        );

        $warning = DB::transaction(function () use ($user, $record, $month, $late, $limit, $message): ?AttendanceWarning {
            $exists = AttendanceWarning::query()->where('user_id', $user->id)->where('period', $month->format('Y-m'))
                ->where('kind', 'late')->where('count', $late['count'])->exists();
            if ($exists) {
                return null;
            }

            return AttendanceWarning::query()->create([
                'user_id' => $user->id,
                'attendance_record_id' => $record->id,
                'period' => $month->format('Y-m'),
                'kind' => 'late',
                'count' => $late['count'],
                'threshold' => $limit,
                'total_minutes' => $late['minutes'],
                'message' => mb_substr($message, 0, 500),
            ]);
        });
        if ($warning === null) {
            return null;
        }

        $start = $this->attendance->scheduleFor($user)['start'];
        $this->activity->record(null, AttendanceService::MODULE, sprintf(
            'Peringatan absensi: ini keterlambatan ke-%d Anda di %s, batasnya %d kali. Total telat %d menit. Usahakan absen sebelum %s WIB.',
            $late['count'], $monthLabel, $limit, $late['minutes'], $start,
        ), null, '/absensi', $user, null, 'attendance.warning.late');
        $this->attendance->notifyOwners(
            'Peringatan telat: '.$message.' Cek absensinya.',
            'attendance.warning.late',
            '/absensi?tab=tim&karyawan='.$user->id,
        );

        return $warning;
    }

    /** Fakta pola telat yang dihitung server untuk satu peringatan. */
    public function facts(AttendanceWarning $warning): string
    {
        $user = $warning->user;
        if ($user === null) {
            return $warning->message;
        }
        $month = Carbon::parse($warning->period.'-01', AttendanceService::TZ);
        $late = $this->lateInMonth($user, $month);
        $byDay = [];
        $times = [];
        foreach ($late['records'] as $r) {
            $byDay[self::WEEKDAYS[(int) $r->attendance_date->isoWeekday()]] = ($byDay[self::WEEKDAYS[(int) $r->attendance_date->isoWeekday()]] ?? 0) + 1;
            $times[] = $r->attendance_date->format('d').' '.$r->late_minutes.' menit';
        }
        arsort($byDay);
        $days = implode(', ', array_map(fn (string $d, int $n): string => "{$d} {$n} kali", array_keys($byDay), $byDay));
        $avg = $late['count'] > 0 ? (int) round($late['minutes'] / $late['count']) : 0;

        return sprintf(
            'Telat %d kali di %s, batas %d kali. Total %d menit, rata-rata %d menit. Per hari: %s. Rincian tanggal: %s.',
            $late['count'], $month->translatedFormat('F Y'), $warning->threshold, $late['minutes'], $avg, $days, implode(', ', $times),
        );
    }

    /** Isi ringkasan AI untuk peringatan yang belum punya. Bila AI belum diatur, fakta server dipakai sebagai ringkasan. */
    public function fillAiSummaries(int $max = 2): int
    {
        $rows = AttendanceWarning::query()->with('user')->whereNull('ai_summary')
            ->where('created_at', '>=', now()->subDays(3))->orderBy('id')->limit($max)->get();
        $done = 0;
        foreach ($rows as $warning) {
            $facts = $this->facts($warning);
            $summary = $facts;
            if ($this->gemini->isConfigured()) {
                try {
                    $data = $this->gemini->structured(
                        'Kamu HR yang adil untuk tim Junso. Tulis dalam bahasa Indonesia yang singkat dan sopan. Pakai hanya angka yang diberikan, jangan mengarang, jangan menghakimi pribadi.',
                        "Fakta keterlambatan karyawan:\n{$facts}\nTulis pola utama dalam satu kalimat, lalu satu saran yang bisa langsung dijalankan Owner.",
                        ['type' => 'OBJECT', 'properties' => ['pola' => ['type' => 'STRING'], 'saran' => ['type' => 'STRING']], 'required' => ['pola', 'saran']],
                        'attendance.warning',
                        300,
                    )['data'] ?? [];
                    $text = trim(trim((string) ($data['pola'] ?? '')).' '.trim((string) ($data['saran'] ?? '')));
                    if ($text !== '') {
                        $summary = 'Analisis AI: '.$text;
                    }
                } catch (Throwable) {
                    // Fakta server tetap dipakai.
                }
            }
            $warning->forceFill(['ai_summary' => mb_substr($summary, 0, 2000)])->save();
            $done++;
        }

        return $done;
    }
}
