<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendancePet extends Model
{
    /** 8 spesies hewan unik sehingga setiap karyawan di tim mendapat hewan yang berbeda-beda. */
    public const SPECIES = [
        'cat' => ['label' => 'Kucing Pintar', 'default_name' => 'Moci'],
        'shiba' => ['label' => 'Anjing Shiba', 'default_name' => 'Bimo'],
        'fox' => ['label' => 'Rubah Emas', 'default_name' => 'Kiko'],
        'dragon' => ['label' => 'Naga Kecil', 'default_name' => 'Pao'],
        'owl' => ['label' => 'Burung Hantu Bijak', 'default_name' => 'Oli'],
        'panda' => ['label' => 'Panda Ceria', 'default_name' => 'Bubu'],
        'rabbit' => ['label' => 'Kelinci Lincah', 'default_name' => 'Lumi'],
        'lion' => ['label' => 'Singa Pemberani', 'default_name' => 'Leo'],
    ];

    /** Makanan favorit khas per spesies (harian dan spesial) tanpa gambar berat. */
    public const SPECIES_FOODS = [
        'cat' => ['icon' => 'fish', 'daily' => 'Ikan Tuna', 'feast' => 'Salmon Panggang'],
        'shiba' => ['icon' => 'bone', 'daily' => 'Tulang Renyah', 'feast' => 'Biskuit Daging'],
        'fox' => ['icon' => 'berry', 'daily' => 'Buah Beri', 'feast' => 'Tart Madu Emas'],
        'dragon' => ['icon' => 'flame', 'daily' => 'Permen Api', 'feast' => 'Kristal Bara'],
        'owl' => ['icon' => 'seed', 'daily' => 'Biji Kenari', 'feast' => 'Kacang Emas'],
        'panda' => ['icon' => 'bamboo', 'daily' => 'Bambu Segar', 'feast' => 'Tunas Bambu Madu'],
        'rabbit' => ['icon' => 'carrot', 'daily' => 'Wortel Manis', 'feast' => 'Kue Wortel'],
        'lion' => ['icon' => 'steak', 'daily' => 'Daging Panggang', 'feast' => 'Steak Raja'],
    ];

    /** @return array{icon: string, daily: string, feast: string} */
    public static function foodFor(string $species): array
    {
        return self::SPECIES_FOODS[$species] ?? self::SPECIES_FOODS['cat'];
    }

    /**
     * Aksesori khas yang berbeda untuk setiap spesies hewan (4 aksesori unik per hewan).
     *
     * @var array<string, array<string, array{label: string, cost: int}>>
     */
    public const SPECIES_ACCESSORIES = [
        'cat' => [
            'none' => ['label' => 'Tanpa Aksesori', 'cost' => 0],
            'bell_collar' => ['label' => 'Kalung Lonceng Emas', 'cost' => 40],
            'fish_pin' => ['label' => 'Jepit Ikan Tuna', 'cost' => 80],
            'beret' => ['label' => 'Topi Baret Seniman', 'cost' => 140],
            'royal_crown' => ['label' => 'Mahkota Kucing Raja', 'cost' => 240],
        ],
        'shiba' => [
            'none' => ['label' => 'Tanpa Aksesori', 'cost' => 0],
            'bandana' => ['label' => 'Bandana Merah JUNSO', 'cost' => 40],
            'bone_tag' => ['label' => 'Kalung Tulang Emas', 'cost' => 80],
            'sunglasses' => ['label' => 'Kacamata Keren', 'cost' => 140],
            'cap_gold' => ['label' => 'Topi Kapten Emas', 'cost' => 240],
        ],
        'fox' => [
            'none' => ['label' => 'Tanpa Aksesori', 'cost' => 0],
            'scarf' => ['label' => 'Syal Navy JUNSO', 'cost' => 40],
            'leaf_charm' => ['label' => 'Jepit Daun Ajaib', 'cost' => 80],
            'monocle' => ['label' => 'Monokel Detektif', 'cost' => 140],
            'star_tiara' => ['label' => 'Tiara Bintang Rubah', 'cost' => 240],
        ],
        'dragon' => [
            'none' => ['label' => 'Tanpa Aksesori', 'cost' => 0],
            'flame_gem' => ['label' => 'Permata Api Leher', 'cost' => 40],
            'goggles' => ['label' => 'Kacamata Pilot Naga', 'cost' => 80],
            'cape' => ['label' => 'Jubah Pahlawan Navy', 'cost' => 140],
            'dragon_crown' => ['label' => 'Mahkota Naga Emas', 'cost' => 240],
        ],
        'owl' => [
            'none' => ['label' => 'Tanpa Aksesori', 'cost' => 0],
            'bowtie' => ['label' => 'Dasi Kupu-Kupu Navy', 'cost' => 40],
            'round_glasses' => ['label' => 'Kacamata Profesor', 'cost' => 80],
            'grad_cap' => ['label' => 'Topi Wisuda Bijak', 'cost' => 140],
            'halo_gold' => ['label' => 'Lingkar Cahaya Emas', 'cost' => 240],
        ],
        'panda' => [
            'none' => ['label' => 'Tanpa Aksesori', 'cost' => 0],
            'bamboo_leaf' => ['label' => 'Ranting Bambu Segar', 'cost' => 40],
            'headband' => ['label' => 'Ikat Kepala Semangat', 'cost' => 80],
            'headphones' => ['label' => 'Headphone Santai', 'cost' => 140],
            'gold_medal' => ['label' => 'Medali Juara Panda', 'cost' => 240],
        ],
        'rabbit' => [
            'none' => ['label' => 'Tanpa Aksesori', 'cost' => 0],
            'ribbon' => ['label' => 'Pita Telinga Merah', 'cost' => 40],
            'carrot_pin' => ['label' => 'Bros Wortel Emas', 'cost' => 80],
            'flower_crown' => ['label' => 'Mahkota Bunga', 'cost' => 140],
            'star_glasses' => ['label' => 'Kacamata Bintang', 'cost' => 240],
        ],
        'lion' => [
            'none' => ['label' => 'Tanpa Aksesori', 'cost' => 0],
            'navy_tie' => ['label' => 'Dasi Eksekutif JUNSO', 'cost' => 40],
            'shield_pin' => ['label' => 'Lencana Perisai Emas', 'cost' => 80],
            'visor_cap' => ['label' => 'Topi Komandan', 'cost' => 140],
            'king_crown' => ['label' => 'Mahkota Raja Singa', 'cost' => 240],
        ],
    ];

    protected $fillable = [
        'user_id',
        'species',
        'pet_name',
        'hatched_at',
        'accessory',
        'unlocked_accessories',
        'coins_spent',
        'last_fed_date',
        'feed_count',
    ];

    protected function casts(): array
    {
        return [
            'hatched_at' => 'datetime',
            'unlocked_accessories' => 'array',
            'coins_spent' => 'integer',
            'last_fed_date' => 'date',
            'feed_count' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isHatched(): bool
    {
        return $this->hatched_at !== null;
    }

    /** @return array<string, array{label: string, cost: int}> */
    public static function accessoriesFor(string $species): array
    {
        return self::SPECIES_ACCESSORIES[$species] ?? self::SPECIES_ACCESSORIES['cat'];
    }

    /** @return list<string> */
    public function unlockedList(): array
    {
        $catalog = self::accessoriesFor($this->species);
        $list = is_array($this->unlocked_accessories) ? $this->unlocked_accessories : [];

        return array_values(array_unique(array_filter(
            array_merge(['none'], $list),
            fn (mixed $k): bool => is_string($k) && array_key_exists($k, $catalog)
        )));
    }
}
