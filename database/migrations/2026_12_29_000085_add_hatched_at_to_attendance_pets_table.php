<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tambah kolom hatched_at pada attendance_pets: karyawan memecahkan telur misteri terlebih dahulu
 * untuk mendapatkan hewan unik berbeda per karyawan dan mulai mengumpulkan poin disiplin.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('attendance_pets') || Schema::hasColumn('attendance_pets', 'hatched_at')) {
            return;
        }

        Schema::table('attendance_pets', function (Blueprint $table): void {
            $table->timestamp('hatched_at')->nullable()->after('pet_name');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('attendance_pets') && Schema::hasColumn('attendance_pets', 'hatched_at')) {
            Schema::table('attendance_pets', function (Blueprint $table): void {
                $table->dropColumn('hatched_at');
            });
        }
    }
};
