<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Satu catatan absen per karyawan per hari. Jam selalu dari server. */
class AttendanceRecord extends Model
{
    public const ON_TIME = 'on_time';

    public const LATE = 'late';

    public const EXCUSED = 'excused';

    public const SICK = 'sick';

    public const LEAVE = 'leave';

    public const FIELD = 'field';

    public const ABSENT = 'absent';

    public const STATUS_LABELS = [
        self::ON_TIME => 'Tepat Waktu',
        self::LATE => 'Terlambat',
        self::EXCUSED => 'Izin',
        self::SICK => 'Sakit',
        self::LEAVE => 'Cuti',
        self::FIELD => 'Dinas Luar',
        self::ABSENT => 'Alpha',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'attendance_date' => 'date',
            'check_in_at' => 'datetime',
            'check_out_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'late_minutes' => 'integer',
            'work_minutes' => 'integer',
            'early_leave_minutes' => 'integer',
            'overtime_minutes' => 'integer',
            'check_in_lat' => 'float',
            'check_in_lng' => 'float',
            'check_out_lat' => 'float',
            'check_out_lng' => 'float',
            'check_in_accuracy_m' => 'integer',
            'check_in_distance_m' => 'integer',
            'check_out_distance_m' => 'integer',
            'check_out_ai_json' => 'array',
            'check_in_mock' => 'boolean',
            'check_in_office_network' => 'boolean',
            'ai_score' => 'integer',
            'ai_logo_detected' => 'boolean',
            'ai_face_detected' => 'boolean',
            'ai_spoof_suspected' => 'boolean',
            'ai_raw_json' => 'array',
            'review_reasons' => 'array',
            'is_manual' => 'boolean',
            'live_lat' => 'float',
            'live_lng' => 'float',
            'live_accuracy_m' => 'integer',
            'live_distance_m' => 'integer',
            'live_out_streak' => 'integer',
            'live_at' => 'datetime',
            'live_seen_at' => 'datetime',
            'out_zone_minutes' => 'integer',
            'gps_off_minutes' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(AttendanceLocation::class, 'location_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
