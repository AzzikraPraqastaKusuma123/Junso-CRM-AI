<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Titik kantor untuk absen, dengan zona radius GPS dan foto patokan penanda kantor. */
class AttendanceLocation extends Model
{
    protected $fillable = [
        'name', 'address', 'latitude', 'longitude', 'radius_meters', 'reference_photo_path', 'reference_photos',
        'required_visual_marker', 'required_text', 'alt_texts', 'alt_min_parts', 'is_active', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'radius_meters' => 'integer',
            'is_active' => 'boolean',
            'reference_photos' => 'array',
            'alt_texts' => 'array',
            'alt_min_parts' => 'integer',
        ];
    }

    /** Foto patokan paling banyak delapan: pintu kantor dan depan ruko. */
    public const MAX_REFERENCES = 8;

    /**
     * Tanda pengenal kedua, misalnya LION PARCEL PERMATA KOTA, nomor telepon, dan R-9 di depan ruko.
     *
     * @return list<string>
     */
    public function altParts(): array
    {
        $list = is_array($this->alt_texts) ? $this->alt_texts : [];

        return array_values(array_slice(array_filter(array_map(fn ($t): string => trim((string) $t), $list), fn (string $t): bool => $t !== ''), 0, 5));
    }

    /** Berapa tanda pengenal kedua yang minimal harus terbaca persis. */
    public function altMin(): int
    {
        $parts = count($this->altParts());

        return $parts === 0 ? 0 : max(1, min($parts, (int) ($this->alt_min_parts ?: 2)));
    }

    /**
     * Semua foto patokan lokasi ini, paling banyak delapan. Foto lama di reference_photo_path ikut dihitung.
     *
     * @return list<string>
     */
    public function referencePaths(): array
    {
        $list = array_values(array_filter(is_array($this->reference_photos) ? $this->reference_photos : [], fn ($p): bool => is_string($p) && $p !== ''));
        if ($list === [] && is_string($this->reference_photo_path) && $this->reference_photo_path !== '') {
            $list = [$this->reference_photo_path];
        }

        return array_slice($list, 0, self::MAX_REFERENCES);
    }
}
