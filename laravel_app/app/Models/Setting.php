<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Pengaturan toko yang bisa diubah admin. Fallback default per key
 * ada di config/store.php — gunakan Setting::value() agar konsisten.
 *
 * @property int $id
 * @property string $key
 * @property string|null $value
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['key', 'value'])]
class Setting extends Model
{
    private const CACHE_KEY = 'settings:all';

    /**
     * Ambil nilai setting; fallback ke default bila belum pernah disimpan.
     *
     * Seluruh tabel di-cache sebagai satu array (bukan per-key) karena satu
     * request bisa memanggil get() belasan kali (branding, mail, membership,
     * dll — lihat AppServiceProvider & HandleInertiaRequests) — tanpa ini,
     * tiap panggilan jadi satu query DB terpisah.
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        return static::allCached()[$key] ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => $value]);
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * @return array<string, string|null>
     */
    private static function allCached(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, fn (): array => static::query()->pluck('value', 'key')->all());
    }
}
