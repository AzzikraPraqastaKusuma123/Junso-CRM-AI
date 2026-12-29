<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pengenal kedua lokasi absen: tanda di depan ruko, dipakai bila tulisan utama tidak terlihat di foto.
 * Diminta user 28 Desember 2026: depan ruko Lion Parcel Permata Kota R-9 sah bila minimal 2 dari 3 tanda terbaca persis,
 * yaitu tulisan LION PARCEL PERMATA KOTA, nomor 08118181828, dan papan R-9.
 * Kantor PT Bangun Prima Makmur yang sudah ada langsung diisi, hanya bila pengenal keduanya masih kosong.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('attendance_locations', 'alt_texts')) {
            Schema::table('attendance_locations', function (Blueprint $table): void {
                $table->json('alt_texts')->nullable()->after('required_text');
                $table->unsignedTinyInteger('alt_min_parts')->default(2)->after('alt_texts');
            });
        }
        if (app()->runningUnitTests()) {
            return;
        }
        DB::table('attendance_locations')->whereNull('alt_texts')
            ->whereRaw('UPPER(TRIM(required_text)) = ?', ['PT BANGUN PRIMA MAKMUR'])
            ->update([
                'alt_texts' => json_encode(['LION PARCEL PERMATA KOTA', '08118181828', 'R-9']),
                'alt_min_parts' => 2,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('attendance_locations', 'alt_texts')) {
            Schema::table('attendance_locations', function (Blueprint $table): void {
                $table->dropColumn(['alt_texts', 'alt_min_parts']);
            });
        }
    }
};
