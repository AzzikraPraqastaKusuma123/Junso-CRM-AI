<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Tanggal merah atau libur kantor: tidak ada Alpha dan tidak ada pengingat absen. */
class AttendanceHoliday extends Model
{
    protected $fillable = ['holiday_date', 'name', 'created_by'];

    protected function casts(): array
    {
        return ['holiday_date' => 'date'];
    }
}
