<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Absen pulang wajib foto di jam berapa pun dan fotonya ikut dicek AI.
 * Hasil cek foto pulang disimpan terpisah dari foto masuk.
 * Dua foto depan ruko Lion Parcel Permata Kota R-9 dipasang sebagai foto patokan,
 * hanya bila lokasi kantor itu belum punya foto patokan sama sekali.
 */
return new class extends Migration
{
    private const PHOTOS = ['patokan-lion-parcel-1.jpg', 'patokan-lion-parcel-2.jpg'];

    public function up(): void
    {
        Schema::table('attendance_records', function (Blueprint $table): void {
            if (! Schema::hasColumn('attendance_records', 'check_out_ai_status')) {
                $table->string('check_out_ai_status', 20)->nullable();
                $table->string('check_out_ai_summary', 500)->nullable();
                $table->json('check_out_ai_json')->nullable();
            }
        });

        if (! Schema::hasTable('attendance_locations') || ! Schema::hasColumn('attendance_locations', 'alt_texts')) {
            return;
        }

        $disk = Storage::disk('local');
        foreach (DB::table('attendance_locations')->get() as $location) {
            $alt = strtoupper((string) $location->alt_texts);
            $hasRefs = trim((string) ($location->reference_photos ?? '')) !== '' && trim((string) $location->reference_photos) !== '[]'
                || trim((string) ($location->reference_photo_path ?? '')) !== '';
            if ($hasRefs || ! str_contains($alt, 'LION PARCEL PERMATA KOTA')) {
                continue;
            }
            $paths = [];
            foreach (self::PHOTOS as $i => $name) {
                $source = database_path('data/attendance/'.$name);
                if (! is_file($source)) {
                    continue;
                }
                $target = 'attendance/reference/lokasi-'.$location->id.'-lion-parcel-'.($i + 1).'.jpg';
                $disk->put($target, (string) file_get_contents($source));
                $paths[] = $target;
            }
            if ($paths !== []) {
                DB::table('attendance_locations')->where('id', $location->id)->update([
                    'reference_photos' => json_encode($paths),
                    'reference_photo_path' => $paths[0],
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('attendance_records', function (Blueprint $table): void {
            if (Schema::hasColumn('attendance_records', 'check_out_ai_status')) {
                $table->dropColumn(['check_out_ai_status', 'check_out_ai_summary', 'check_out_ai_json']);
            }
        });
    }
};
