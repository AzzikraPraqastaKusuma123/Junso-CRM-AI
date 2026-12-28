<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Absensi kehadiran karyawan: lokasi kantor dengan zona GPS, catatan absen harian,
| pengajuan izin, sakit, cuti, dan dinas luar, serta tanggal libur kantor.
| Hanya menambah tabel baru, tidak mengubah data lama. Aturan jam dan AI disimpan di crm_settings.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_locations', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('address', 500)->nullable();
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->unsignedSmallInteger('radius_meters')->default(100);
            $table->string('reference_photo_path')->nullable();
            $table->string('required_visual_marker', 120)->default('Logo Lion Parcel');
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('attendance_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('attendance_date');
            $table->foreignId('location_id')->nullable()->constrained('attendance_locations')->nullOnDelete();
            $table->string('mode', 16)->default('office');
            $table->string('status', 16);
            $table->timestamp('check_in_at')->nullable();
            $table->timestamp('check_out_at')->nullable();
            $table->unsignedSmallInteger('late_minutes')->default(0);
            $table->unsignedSmallInteger('work_minutes')->nullable();
            $table->unsignedSmallInteger('early_leave_minutes')->default(0);
            $table->unsignedSmallInteger('overtime_minutes')->default(0);
            $table->decimal('check_in_lat', 10, 7)->nullable();
            $table->decimal('check_in_lng', 10, 7)->nullable();
            $table->unsignedSmallInteger('check_in_accuracy_m')->nullable();
            $table->unsignedInteger('check_in_distance_m')->nullable();
            $table->string('check_in_zone', 16)->nullable();
            $table->boolean('check_in_mock')->nullable();
            $table->string('check_in_source', 16)->nullable();
            $table->string('check_in_ip', 45)->nullable();
            $table->boolean('check_in_office_network')->nullable();
            $table->string('check_in_photo_path')->nullable();
            $table->decimal('check_out_lat', 10, 7)->nullable();
            $table->decimal('check_out_lng', 10, 7)->nullable();
            $table->unsignedInteger('check_out_distance_m')->nullable();
            $table->string('check_out_photo_path')->nullable();
            $table->string('ai_status', 20)->nullable();
            $table->unsignedTinyInteger('ai_score')->nullable();
            $table->boolean('ai_logo_detected')->nullable();
            $table->boolean('ai_face_detected')->nullable();
            $table->boolean('ai_spoof_suspected')->nullable();
            $table->string('ai_summary', 500)->nullable();
            $table->json('ai_raw_json')->nullable();
            $table->string('review_status', 16)->default('approved');
            $table->json('review_reasons')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->string('note', 500)->nullable();
            $table->boolean('is_manual')->default(false);
            $table->timestamps();

            $table->unique(['user_id', 'attendance_date']);
            $table->index(['attendance_date', 'status']);
            $table->index('review_status');
        });

        Schema::create('attendance_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 16);
            $table->date('start_date');
            $table->date('end_date');
            $table->string('reason', 1000);
            $table->string('attachment_path')->nullable();
            $table->string('status', 16)->default('pending');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['start_date', 'end_date']);
        });

        Schema::create('attendance_holidays', function (Blueprint $table): void {
            $table->id();
            $table->date('holiday_date')->unique();
            $table->string('name', 120);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_holidays');
        Schema::dropIfExists('attendance_requests');
        Schema::dropIfExists('attendance_records');
        Schema::dropIfExists('attendance_locations');
    }
};
