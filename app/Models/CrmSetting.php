<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class CrmSetting extends Model
{
    private const CACHE_KEY = 'crm_settings:all';

    private const MEMO_KEY = 'crm_settings.request_memo';

    protected $fillable = ['key', 'value'];

    protected static function booted(): void
    {
        static::saved(fn () => static::clearMemo());
        static::deleted(fn () => static::clearMemo());
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return static::allCached()[$key] ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => $value === null ? null : (string) $value]);
        Cache::forget(self::CACHE_KEY);
        static::clearMemo();
    }

    public static function clearMemo(): void
    {
        if (app()->bound(self::MEMO_KEY)) {
            app()->forgetInstance(self::MEMO_KEY);
        }
    }

    /**
     * @return array<string, string|null>
     */
    private static function allCached(): array
    {
        if (app()->bound(self::MEMO_KEY)) {
            /** @var array<string, string|null> $memo */
            $memo = app(self::MEMO_KEY);

            return $memo;
        }

        $all = Cache::rememberForever(
            self::CACHE_KEY,
            fn (): array => static::query()->pluck('value', 'key')->all()
        );

        app()->instance(self::MEMO_KEY, $all);

        return $all;
    }
}
