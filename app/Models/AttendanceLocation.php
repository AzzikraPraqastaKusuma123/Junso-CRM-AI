<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Titik kantor untuk absen, dengan zona radius GPS dan foto patokan penanda kantor. */
class AttendanceLocation extends Model
{
    protected $fillable = [
        'name', 'address', 'latitude', 'longitude', 'radius_meters', 'reference_photo_path', 'reference_photos',
        'required_visual_marker', 'required_text', 'is_active', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'radius_meters' => 'integer',
            'is_active' => 'boolean',
            'reference_photos' => 'array',
        ];
    }

    /**
     * Semua foto patokan lokasi ini, paling banyak empat. Foto lama di reference_photo_path ikut dihitung.
     *
     * @return list<string>
     */
    public function referencePaths(): array
    {
        $list = array_values(array_filter(is_array($this->reference_photos) ? $this->reference_photos : [], fn ($p): bool => is_string($p) && $p !== ''));
        if ($list === [] && is_string($this->reference_photo_path) && $this->reference_photo_path !== '') {
            $list = [$this->reference_photo_path];
        }

        return array_slice($list, 0, 4);
    }
}
