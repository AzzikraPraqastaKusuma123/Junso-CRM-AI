<?php

namespace App\Support;

/**
 * Cegah "CSV/formula injection": teks dari luar (nama pembeli, isian form publik
 * affiliate) yang diawali = + - @ bisa dijalankan Excel sebagai formula saat file dibuka.
 */
final class CsvSafe
{
    /**
     * @param  array<int, mixed>  $row
     * @return array<int, mixed>
     */
    public static function row(array $row): array
    {
        return array_map(self::cell(...), $row);
    }

    public static function cell(mixed $value): mixed
    {
        if (! is_string($value) || $value === '' || is_numeric($value)) {
            return $value;
        }

        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }
}
