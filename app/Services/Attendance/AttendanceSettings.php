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
        'attendance_checkout_photo' => '0',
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
            'checkout_photo' => $this->bool('attendance_checkout_photo'),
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
            'checkout_photo' => fn ($v) => $v ? '1' : '0',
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
        ];

        foreach ($values as $key => $value) {
            if (isset($map[$key])) {
                CrmSetting::set('attendance_'.$key, $map[$key]($value));
            }
        }
    }

    /**
     * Aturan khusus per akun: wajib absen atau tidak, dan jam masuk serta pulang sendiri.
     *
     * @return array<int, array{required: ?bool, start: ?string, end: ?string}>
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
            ];
        }

        return $out;
    }

    public function saveOverride(int $userId, ?bool $required, ?string $start, ?string $end): void
    {
        $all = $this->overrides();
        $row = ['required' => $required, 'start' => $this->validTime($start), 'end' => $this->validTime($end)];
        if ($row['required'] === null && $row['start'] === null && $row['end'] === null) {
            unset($all[$userId]);
        } else {
            $all[$userId] = $row;
        }
        CrmSetting::set('attendance_user_overrides_json', json_encode((object) $all));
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
