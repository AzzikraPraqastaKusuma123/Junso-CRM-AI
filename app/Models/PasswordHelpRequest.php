<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['email', 'user_id', 'contact', 'message', 'ip_address', 'status', 'resolved_by', 'resolved_at'])]
class PasswordHelpRequest extends Model
{
    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'pending',
    ];

    protected function casts(): array
    {
        return [
            'resolved_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /** Tutup semua permintaan yang masih menunggu untuk akun ini. */
    public static function resolveFor(User $user, ?User $admin): int
    {
        return static::query()
            ->where('status', 'pending')
            ->where(fn ($q) => $q->where('user_id', $user->id)->orWhere('email', mb_strtolower($user->email)))
            ->update(['status' => 'resolved', 'resolved_by' => $admin?->id, 'resolved_at' => now()]);
    }
}
