<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Absensi lanjutan: titik karyawan real time selama jam kerja, peringatan telat lebih dari batas per bulan,
 * dan sampai empat foto patokan per lokasi untuk pencocokan AI yang presisi.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('attendance_pings')) {
            Schema::create('attendance_pings', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->foreignId('attendance_record_id')->nullable()->constrained('attendance_records')->nullOnDelete();
                $table->decimal('lat', 10, 7);
                $table->decimal('lng', 10, 7);
                $table->unsignedSmallInteger('accuracy_m')->nullable();
                $table->string('zone', 8)->nullable();
                $table->unsignedInteger('distance_m')->nullable();
                $table->string('source', 16)->nullable();
                $table->boolean('mock')->nullable();
                $table->timestamp('recorded_at');

                $table->index(['user_id', 'recorded_at']);
                $table->index('recorded_at');
            });
        }

        if (! Schema::hasTable('attendance_warnings')) {
            Schema::create('attendance_warnings', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->foreignId('attendance_record_id')->nullable()->constrained('attendance_records')->nullOnDelete();
                $table->string('period', 7);
                $table->string('kind', 16)->default('late');
                $table->unsignedSmallInteger('count');
                $table->unsignedSmallInteger('threshold');
                $table->unsignedInteger('total_minutes')->default(0);
                $table->string('message', 500);
                $table->text('ai_summary')->nullable();
                $table->foreignId('seen_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('seen_at')->nullable();
                $table->timestamps();

                $table->unique(['user_id', 'period', 'kind', 'count']);
                $table->index(['period', 'kind']);
            });
        }

        Schema::table('attendance_records', function (Blueprint $table): void {
            if (! Schema::hasColumn('attendance_records', 'live_lat')) {
                $table->decimal('live_lat', 10, 7)->nullable();
                $table->decimal('live_lng', 10, 7)->nullable();
                $table->unsignedSmallInteger('live_accuracy_m')->nullable();
                $table->string('live_zone', 8)->nullable();
                $table->unsignedInteger('live_distance_m')->nullable();
                $table->unsignedTinyInteger('live_out_streak')->default(0);
                $table->string('live_source', 16)->nullable();
                $table->timestamp('live_at')->nullable();
            }
        });

        Schema::table('attendance_locations', function (Blueprint $table): void {
            if (! Schema::hasColumn('attendance_locations', 'reference_photos')) {
                $table->json('reference_photos')->nullable()->after('reference_photo_path');
            }
        });
    }

    public function down(): void
    {
        Schema::table('attendance_locations', function (Blueprint $table): void {
            if (Schema::hasColumn('attendance_locations', 'reference_photos')) {
                $table->dropColumn('reference_photos');
            }
        });
        Schema::table('attendance_records', function (Blueprint $table): void {
            foreach (['live_lat', 'live_lng', 'live_accuracy_m', 'live_zone', 'live_distance_m', 'live_out_streak', 'live_source', 'live_at'] as $col) {
                if (Schema::hasColumn('attendance_records', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
        Schema::dropIfExists('attendance_warnings');
        Schema::dropIfExists('attendance_pings');
    }
};
