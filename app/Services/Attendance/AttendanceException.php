<?php

namespace App\Services\Attendance;

use RuntimeException;

/** Absen ditolak dengan pesan yang langsung ditampilkan ke karyawan. */
class AttendanceException extends RuntimeException
{
    /** @param  array<string, mixed>  $context */
    public function __construct(string $message, public readonly string $reason = 'ditolak', public readonly array $context = [])
    {
        parent::__construct($message);
    }
}
