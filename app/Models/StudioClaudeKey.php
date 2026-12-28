<?php

namespace App\Models;

use App\Services\Studio\StudioOauth;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Kunci connector Claude Desktop ke Studio Editor AI, satu per akun.
 * Yang disimpan hanya hash SHA-256; kunci asli hanya tampil sekali saat dibuat.
 */
class StudioClaudeKey extends Model
{
    protected $fillable = ['user_id', 'key_hash', 'used_at'];

    protected $hidden = ['key_hash'];

    protected function casts(): array
    {
        return ['used_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Buat kunci baru untuk akun ini. Kunci lama langsung tidak berlaku. */
    public static function issue(User $user): string
    {
        $key = 'jse_'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        self::query()->updateOrCreate(['user_id' => $user->id], ['key_hash' => hash('sha256', $key), 'used_at' => null]);

        return $key;
    }

    /**
     * Status sambungan akun ini: belum punya kunci, kunci dibuat tapi Claude belum pernah menyambung,
     * atau Claude sudah benar-benar tersambung.
     *
     * @return 'belum'|'menunggu'|'tersambung'
     */
    public static function status(User $user): string
    {
        // Login lewat tombol Connect di Claude: kode sudah ditukar Claude, berarti benar-benar tersambung.
        if (app(StudioOauth::class)->activeGrant($user) !== null) {
            return 'tersambung';
        }
        $row = self::query()->where('user_id', $user->id)->first(['used_at']);

        return match (true) {
            $row === null => 'belum',
            $row->used_at === null => 'menunggu',
            default => 'tersambung',
        };
    }

    /** True bila Studio mewajibkan Claude dan akun ini belum tersambung. */
    public static function blocks(User $user): bool
    {
        return (bool) config('services.studio.require_claude') && self::status($user) !== 'tersambung';
    }

    /** Putus semua sambungan akun ini: kunci dan login lewat tombol Connect. */
    public static function revoke(User $user): void
    {
        self::query()->where('user_id', $user->id)->delete();
        app(StudioOauth::class)->revokeAll($user);
    }

    /** Akun aktif pemilik kunci, atau null bila kunci salah atau akun dinonaktifkan. */
    public static function findUser(?string $key): ?User
    {
        $key = trim((string) $key);
        if (! str_starts_with($key, 'jse_') || strlen($key) < 40 || strlen($key) > 80) {
            return null;
        }
        $row = self::query()->with('user')->where('key_hash', hash('sha256', $key))->first();
        $user = $row?->user;
        if ($user === null || ! $user->is_active) {
            return null;
        }
        if ($row->used_at === null || $row->used_at->lt(now()->subMinutes(5))) {
            $row->forceFill(['used_at' => now()])->saveQuietly();
        }

        return $user;
    }
}
