<?php

namespace App\Enums;

enum TaskStatus: string
{
    case Pending = 'pending';
    case InProgress = 'in_progress';
    case Submitted = 'submitted';
    case Completed = 'completed';
    case Revision = 'revision';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Menunggu',
            self::InProgress => 'Dikerjakan',
            self::Submitted => 'Dilaporkan Selesai',
            self::Completed => 'Disetujui Selesai',
            self::Revision => 'Perlu Revisi',
        };
    }
}
