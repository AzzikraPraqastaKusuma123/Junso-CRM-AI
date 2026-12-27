<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EditorAccessToken extends Model
{
    protected $fillable = ['user_id', 'token_hash', 'last_used_at', 'expires_at'];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Buat token baru dan kembalikan teks aslinya. Yang tersimpan hanya hash-nya. */
    public static function issue(User $user, int $days = 30): string
    {
        static::query()->where('expires_at', '<', now())->delete();
        $plain = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        static::query()->create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $plain),
            'expires_at' => now()->addDays($days),
        ]);

        return $plain;
    }

    /** Cari pemilik token yang masih berlaku dan akunnya aktif. */
    public static function resolve(?string $plain): ?self
    {
        if (! is_string($plain) || strlen($plain) < 40 || strlen($plain) > 128) {
            return null;
        }
        $token = static::query()->with('user')->where('token_hash', hash('sha256', $plain))->first();
        if ($token === null || $token->expires_at->isPast() || $token->user === null || ! $token->user->is_active) {
            return null;
        }
        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinutes(5))) {
            $token->forceFill(['last_used_at' => now()])->save();
        }

        return $token;
    }
}
