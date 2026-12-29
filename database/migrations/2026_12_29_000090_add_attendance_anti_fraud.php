<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penutup celah absensi: HP absen terdaftar dan foto acuan wajah per karyawan, pengajuan jam pulang yang lupa,
 * serta hitungan menit di luar zona dan menit lokasi mati per hari.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('attendance_profiles')) {
            Schema::create('attendance_profiles', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
                $table->string('face_photo_path')->nullable();
                $table->timestamp('face_set_at')->nullable();
                $table->foreignId('face_set_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('device_hash', 64)->nullable();
                $table->string('device_label', 120)->nullable();
                $table->timestamp('device_set_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('attendance_checkout_requests')) {
            Schema::create('attendance_checkout_requests', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->foreignId('attendance_record_id')->constrained('attendance_records')->cascadeOnDelete();
                $table->string('check_out_time', 5);
                $table->string('reason', 500);
                $table->string('status', 12)->default('pending')->index();
                $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('decided_at')->nullable();
                $table->string('decision_note', 500)->nullable();
                $table->timestamps();
            });
        }

        Schema::table('attendance_records', function (Blueprint $table): void {
            if (! Schema::hasColumn('attendance_records', 'check_in_device')) {
                $table->string('check_in_device', 64)->nullable();
            }
            if (! Schema::hasColumn('attendance_records', 'check_out_zone')) {
                $table->string('check_out_zone', 8)->nullable();
            }
            if (! Schema::hasColumn('attendance_records', 'out_zone_minutes')) {
                $table->unsignedSmallInteger('out_zone_minutes')->default(0);
            }
            if (! Schema::hasColumn('attendance_records', 'gps_off_minutes')) {
                $table->unsignedSmallInteger('gps_off_minutes')->default(0);
            }
            if (! Schema::hasColumn('attendance_records', 'live_seen_at')) {
                $table->timestamp('live_seen_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_checkout_requests');
        Schema::dropIfExists('attendance_profiles');
        Schema::table('attendance_records', function (Blueprint $table): void {
            foreach (['check_in_device', 'check_out_zone', 'out_zone_minutes', 'gps_off_minutes', 'live_seen_at'] as $col) {
                if (Schema::hasColumn('attendance_records', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
