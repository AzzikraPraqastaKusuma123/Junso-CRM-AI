<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lokasi absen pertama: kantor PT Bangun Prima Makmur di Ruko Permata Kota, diminta user pada 28 Desember 2026.
 * Hanya diisi bila belum ada lokasi sama sekali, jadi lokasi yang sudah diatur Admin tidak tertimpa.
 * Titik diambil dari tengah kompleks Rukan Permata Kota di OpenStreetMap dengan radius 250 m yang mencakup seluruh
 * kompleks. Admin bisa mempersempitnya dengan Ambil lokasi saya di depan kantor.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->runningUnitTests() || DB::table('attendance_locations')->exists()) {
            return;
        }
        DB::table('attendance_locations')->insert([
            'name' => 'PT Bangun Prima Makmur',
            'address' => 'Kompleks Ruko Permata Kota Blok R No. 9, Jl. Pangeran Tubagus Angke No. 170, Jakarta Barat',
            'latitude' => -6.1410000,
            'longitude' => 106.7998000,
            'radius_meters' => 250,
            'required_visual_marker' => 'Logo Lion Parcel',
            'required_text' => 'PT Bangun Prima Makmur',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Lokasi kantor tidak dihapus otomatis karena bisa sudah dipakai di catatan absen.
    }
};
