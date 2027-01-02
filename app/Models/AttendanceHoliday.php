<?php

namespace App\Models;

use App\Services\Attendance\AttendanceService;
use Illuminate\Database\Eloquent\Model;

/** Tanggal merah atau libur kantor: tidak ada Alpha dan tidak ada pengingat absen. */
class AttendanceHoliday extends Model
{
    protected $fillable = ['holiday_date', 'name', 'created_by'];

    protected static function booted(): void
    {
        static::saved(fn () => AttendanceService::clearHolidayCache());
        static::deleted(fn () => AttendanceService::clearHolidayCache());
    }

    protected function casts(): array
    {
        return ['holiday_date' => 'date'];
    }
}
