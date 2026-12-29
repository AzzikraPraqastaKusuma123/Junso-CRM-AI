<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Data anti titip absen per karyawan: HP absen yang terdaftar dan foto acuan wajah. */
class AttendanceProfile extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'face_set_at' => 'datetime',
            'device_set_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
