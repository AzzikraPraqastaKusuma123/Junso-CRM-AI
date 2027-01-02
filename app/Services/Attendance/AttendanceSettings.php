<?php

namespace App\Services\Attendance;

use App\Models\CrmSetting;

/**
 * Aturan absensi yang diatur Administrator dari halaman Kontrol Absensi, disimpan di crm_settings.
 * Semua nilai punya bawaan, jadi absensi langsung bisa dipakai tanpa mengisi apa pun selain lokasi kantor.
 */
class AttendanceSettings
{
    /** @var array<string, string> */
    public const DEFAULTS = [
        'attendance_start_time' => '09:00',
        'attendance_end_time' => '17:00',
        'attendance_grace_minutes' => '0',
        'attendance_work_days' => '1,2,3,4,5,6',
        'attendance_require_gps' => '1',
        'attendance_max_accuracy_m' => '100',
        'attendance_gray_zone_review' => '1',
        'attendance_allow_field_mode' => '1',
        'attendance_office_ips' => '',
        'attendance_require_logo_ai' => '1',
        'attendance_ai_pass_score' => '80',
        'attendance_ai_review_score' => '50',
        'attendance_ai_fail_action' => 'reject',
        'attendance_anti_spoof' => '1',
        'attendance_marker_rule' => 'any',
        'attendance_evidence_min_score' => '60',
        'attendance_require_face' => '0',
        'attendance_checkout_photo' => '1',
        'attendance_checkout_ai' => '1',
        'attendance_notify_enabled' => '1',
        'attendance_reminder_in' => '08:45',
        'attendance_recap_time' => '09:05',
        'attendance_reminder_out' => '17:05',
        'attendance_photo_retention_days' => '180',
        'attendance_user_overrides_json' => '{}',
        'attendance_late_alert_minutes' => '30',
        'attendance_late_warning_limit' => '5',
        'attendance_live_tracking' => '1',
        'attendance_ai_strict' => '1',
        'attendance_photo_match_min' => '85',
        'attendance_gamification_enabled' => '1',
        'attendance_device_lock' => '1',
        'attendance_face_match' => '1',
        'attendance_liveness_challenge' => '1',
        'attendance_mock_action' => 'reject',
        'attendance_require_app' => '0',
        'attendance_out_zone_alert_minutes' => '30',
        'attendance_gps_off_alert_minutes' => '30',
        'attendance_field_monthly_limit' => '0',
        'attendance_excel_export_owner' => '0',
        'attendance_excel_export_employee' => '0',
        'attendance_excel_cutoff_start_day' => '26',
        'attendance_excel_cutoff_end_day' => '25',
        'attendance_fine_late_per_hour' => '10000',
        'attendance_fine_absent_per_day' => '10000',
    ];

    public const RETENTION_CHOICES = [30, 90, 180, 365];

    /** @return array<string, mixed> */
    public function all(): array
    {
        return [
            'start_time' => $this->time('attendance_start_time'),
            'end_time' => $this->time('attendance_end_time'),
            'grace_minutes' => $this->int('attendance_grace_minutes', 0, 120),
            'work_days' => $this->workDays(),
            'require_gps' => $this->bool('attendance_require_gps'),
            'max_accuracy_m' => $this->int('attendance_max_accuracy_m', 10, 500),
            'gray_zone_review' => $this->bool('attendance_gray_zone_review'),
            'allow_field_mode' => $this->bool('attendance_allow_field_mode'),
            'office_ips' => $this->officeIps(),
            'require_logo_ai' => $this->bool('attendance_require_logo_ai'),
            'ai_pass_score' => $this->int('attendance_ai_pass_score', 1, 100),
            'ai_review_score' => $this->int('attendance_ai_review_score', 0, 99),
            'ai_fail_action' => $this->raw('attendance_ai_fail_action') === 'review' ? 'review' : 'reject',
            'anti_spoof' => $this->bool('attendance_anti_spoof'),
            'marker_rule' => $this->raw('attendance_marker_rule') === 'all' ? 'all' : 'any',
            'evidence_min_score' => $this->raw('attendance_evidence_min_score') === '100' ? 100 : 60,
            // Wajah wajib terlihat di foto absen masuk, tidak bisa dimatikan.
            'require_face' => true,
            // Foto absen pulang wajib di jam berapa pun, tidak bisa dimatikan.
            'checkout_photo' => true,
            'checkout_ai' => $this->bool('attendance_checkout_ai'),
            'notify_enabled' => $this->bool('attendance_notify_enabled'),
            'reminder_in' => $this->time('attendance_reminder_in'),
            'recap_time' => $this->time('attendance_recap_time'),
            'reminder_out' => $this->time('attendance_reminder_out'),
            'photo_retention_days' => $this->retentionDays(),
            'late_alert_minutes' => $this->int('attendance_late_alert_minutes', 5, 240),
            'late_warning_limit' => $this->int('attendance_late_warning_limit', 1, 30),
            'live_tracking' => $this->bool('attendance_live_tracking'),
            'ai_strict' => $this->bool('attendance_ai_strict'),
            'photo_match_min' => $this->int('attendance_photo_match_min', 50, 100),
            'gamification_enabled' => $this->bool('attendance_gamification_enabled'),
            // Anti kecurangan: satu akun satu HP, wajah dicocokkan dengan foto acuan, dan gerakan acak saat foto.
            'device_lock' => $this->bool('attendance_device_lock'),
            'face_match' => $this->bool('attendance_face_match'),
            'liveness_challenge' => $this->bool('attendance_liveness_challenge'),
            'mock_action' => $this->raw('attendance_mock_action') === 'review' ? 'review' : 'reject',
            'require_app' => $this->bool('attendance_require_app'),
            // 0 berarti notifikasinya dimatikan.
            'out_zone_alert_minutes' => $this->int('attendance_out_zone_alert_minutes', 0, 240),
            'gps_off_alert_minutes' => $this->int('attendance_gps_off_alert_minutes', 0, 240),
            // 0 berarti Dinas Luar dan WFH tanpa batas per bulan.
            'field_monthly_limit' => $this->int('attendance_field_monthly_limit', 0, 31),
            // Ekspor Excel payroll (format 26 s/d 25): nonaktif sampai dimunculkan Admin.
            'excel_export_owner' => $this->bool('attendance_excel_export_owner'),
            'excel_export_employee' => $this->bool('attendance_excel_export_employee'),
            'excel_cutoff_start_day' => $this->int('attendance_excel_cutoff_start_day', 1, 28),
            'excel_cutoff_end_day' => $this->int('attendance_excel_cutoff_end_day', 1, 31),
            'fine_late_per_hour' => $this->int('attendance_fine_late_per_hour', 0, 5000000),
            'fine_absent_per_day' => $this->int('attendance_fine_absent_per_day', 0, 5000000),
        ];
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key] ?? null;
    }

    /** @param  array<string, mixed>  $values  kunci pendek seperti start_time */
    public function save(array $values): void
    {
        $map = [
            'start_time' => fn ($v) => $this->cleanTime($v, '09:00'),
            'end_time' => fn ($v) => $this->cleanTime($v, '17:00'),
            'grace_minutes' => fn ($v) => (string) max(0, min(120, (int) $v)),
            'work_days' => fn ($v) => implode(',', array_values(array_unique(array_filter(array_map('intval', (array) $v), fn (int $d): bool => $d >= 1 && $d <= 7)))),
            'require_gps' => fn ($v) => $v ? '1' : '0',
            'max_accuracy_m' => fn ($v) => (string) max(10, min(500, (int) $v)),
            'gray_zone_review' => fn ($v) => $v ? '1' : '0',
            'allow_field_mode' => fn ($v) => $v ? '1' : '0',
            'office_ips' => fn ($v) => implode(',', array_slice(array_values(array_filter(array_map('trim', is_array($v) ? $v : explode(',', (string) $v)))), 0, 20)),
            'require_logo_ai' => fn ($v) => $v ? '1' : '0',
            'ai_pass_score' => fn ($v) => (string) max(1, min(100, (int) $v)),
            'ai_review_score' => fn ($v) => (string) max(0, min(99, (int) $v)),
            'ai_fail_action' => fn ($v) => $v === 'review' ? 'review' : 'reject',
            'anti_spoof' => fn ($v) => $v ? '1' : '0',
            'marker_rule' => fn ($v) => $v === 'all' ? 'all' : 'any',
            'evidence_min_score' => fn ($v) => (int) $v === 100 ? '100' : '60',
            'require_face' => fn ($v) => $v ? '1' : '0',
            'checkout_photo' => fn ($v) => '1',
            'checkout_ai' => fn ($v) => $v ? '1' : '0',
            'notify_enabled' => fn ($v) => $v ? '1' : '0',
            'reminder_in' => fn ($v) => $this->cleanTime($v, '08:45'),
            'recap_time' => fn ($v) => $this->cleanTime($v, '09:05'),
            'reminder_out' => fn ($v) => $this->cleanTime($v, '17:05'),
            'photo_retention_days' => fn ($v) => (string) (in_array((int) $v, self::RETENTION_CHOICES, true) ? (int) $v : 180),
            'late_alert_minutes' => fn ($v) => (string) max(5, min(240, (int) $v)),
            'late_warning_limit' => fn ($v) => (string) max(1, min(30, (int) $v)),
            'live_tracking' => fn ($v) => $v ? '1' : '0',
            'ai_strict' => fn ($v) => $v ? '1' : '0',
            'photo_match_min' => fn ($v) => (string) max(50, min(100, (int) $v)),
            'gamification_enabled' => fn ($v) => $v ? '1' : '0',
            'device_lock' => fn ($v) => $v ? '1' : '0',
            'face_match' => fn ($v) => $v ? '1' : '0',
            'liveness_challenge' => fn ($v) => $v ? '1' : '0',
            'mock_action' => fn ($v) => $v === 'review' ? 'review' : 'reject',
            'require_app' => fn ($v) => $v ? '1' : '0',
            'out_zone_alert_minutes' => fn ($v) => (string) max(0, min(240, (int) $v)),
            'gps_off_alert_minutes' => fn ($v) => (string) max(0, min(240, (int) $v)),
            'field_monthly_limit' => fn ($v) => (string) max(0, min(31, (int) $v)),
            'excel_export_owner' => fn ($v) => $v ? '1' : '0',
            'excel_export_employee' => fn ($v) => $v ? '1' : '0',
            'excel_cutoff_start_day' => fn ($v) => (string) max(1, min(28, (int) $v)),
            'excel_cutoff_end_day' => fn ($v) => (string) max(1, min(31, (int) $v)),
            'fine_late_per_hour' => fn ($v) => (string) max(0, min(5000000, (int) $v)),
            'fine_absent_per_day' => fn ($v) => (string) max(0, min(5000000, (int) $v)),
        ];

        foreach ($values as $key => $value) {
            if (isset($map[$key])) {
                CrmSetting::set('attendance_'.$key, $map[$key]($value));
            }
        }
    }

    /**
     * Aturan khusus per akun: wajib absen atau tidak, jam masuk dan pulang sendiri,
     * serta tarif denda keterlambatan/alpha khusus (bila kosong mengikuti tarif bawaan).
     *
     * @return array<int, array{required: ?bool, start: ?string, end: ?string, fine_late_per_hour: ?int, fine_absent_per_day: ?int}>
     */
    public function overrides(): array
    {
        $raw = json_decode((string) $this->raw('attendance_user_overrides_json'), true);
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $id => $row) {
            if (! is_array($row)) {
                continue;
            }
            $out[(int) $id] = [
                'required' => array_key_exists('required', $row) && $row['required'] !== null ? (bool) $row['required'] : null,
                'start' => $this->validTime($row['start'] ?? null),
                'end' => $this->validTime($row['end'] ?? null),
                'fine_late_per_hour' => $this->validFine($row['fine_late_per_hour'] ?? null),
                'fine_absent_per_day' => $this->validFine($row['fine_absent_per_day'] ?? null),
            ];
        }

        return $out;
    }

    public function saveOverride(
        int $userId,
        ?bool $required,
        ?string $start,
        ?string $end,
        ?int $fineLatePerHour = null,
        ?int $fineAbsentPerDay = null,
    ): void {
        $all = $this->overrides();
        $row = [
            'required' => $required,
            'start' => $this->validTime($start),
            'end' => $this->validTime($end),
            'fine_late_per_hour' => $this->validFine($fineLatePerHour),
            'fine_absent_per_day' => $this->validFine($fineAbsentPerDay),
        ];
        if (
            $row['required'] === null
            && $row['start'] === null
            && $row['end'] === null
            && $row['fine_late_per_hour'] === null
            && $row['fine_absent_per_day'] === null
        ) {
            unset($all[$userId]);
        } else {
            $all[$userId] = $row;
        }
        CrmSetting::set('attendance_user_overrides_json', json_encode((object) $all));
    }

    /**
     * Tarif denda keterlambatan (per jam dibulatkan ke atas) dan alpha untuk satu karyawan.
     *
     * @return array{late_per_hour: int, absent_per_day: int}
     */
    public function finesFor(int $userId): array
    {
        $override = $this->overrides()[$userId] ?? null;

        return [
            'late_per_hour' => $override['fine_late_per_hour'] ?? $this->int('attendance_fine_late_per_hour', 0, 5000000),
            'absent_per_day' => $override['fine_absent_per_day'] ?? $this->int('attendance_fine_absent_per_day', 0, 5000000),
        ];
    }

    private function validFine(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_numeric($value)) {
            return null;
        }

        return max(0, min(5000000, (int) $value));
    }

    /** @return list<int> */
    public function workDays(): array
    {
        $days = array_values(array_filter(array_map('intval', explode(',', (string) $this->raw('attendance_work_days'))), fn (int $d): bool => $d >= 1 && $d <= 7));

        return $days === [] ? [1, 2, 3, 4, 5, 6] : $days;
    }

    /** @return list<string> */
    public function officeIps(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $this->raw('attendance_office_ips')))));
    }

    public function retentionDays(): int
    {
        $days = (int) $this->raw('attendance_photo_retention_days');

        return in_array($days, self::RETENTION_CHOICES, true) ? $days : 180;
    }

    private function raw(string $key): string
    {
        return (string) CrmSetting::get($key, self::DEFAULTS[$key] ?? '');
    }

    private function bool(string $key): bool
    {
        return $this->raw($key) === '1';
    }

    private function int(string $key, int $min, int $max): int
    {
        return max($min, min($max, (int) $this->raw($key)));
    }

    private function time(string $key): string
    {
        return $this->validTime($this->raw($key)) ?? self::DEFAULTS[$key];
    }

    private function cleanTime(mixed $value, string $fallback): string
    {
        return $this->validTime(is_string($value) ? $value : null) ?? $fallback;
    }

    private function validTime(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', trim($value)) !== 1) {
            return null;
        }

        return trim($value);
    }
}
