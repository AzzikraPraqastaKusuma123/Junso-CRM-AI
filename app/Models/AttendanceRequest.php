<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Pengajuan izin, sakit, cuti, atau dinas luar yang menunggu keputusan Owner atau Administrator. */
class AttendanceRequest extends Model
{
    public const TYPES = [
        'excused' => 'Izin',
        'sick' => 'Sakit',
        'leave' => 'Cuti',
        'field' => 'Dinas Luar',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'decided_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
