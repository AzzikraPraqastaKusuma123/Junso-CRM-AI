<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jadwal Host Live di NOT: daftar crew (host dan operator), shift bulanan,
 * dan blok jadwal live per jam untuk TikTok FEVES, Shopee FEVES, konten,
 * istirahat, operator, serta live di luar studio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('live_crews', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 60)->unique();
            $table->string('role', 20)->default('host');
            $table->boolean('is_freelance')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('live_crew_shifts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('live_crew_id')->constrained('live_crews')->cascadeOnDelete();
            $table->date('shift_date');
            $table->string('code', 10);
            $table->string('starts_at', 5)->nullable();
            $table->string('ends_at', 5)->nullable();
            $table->string('note', 120)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['live_crew_id', 'shift_date']);
            $table->index('shift_date');
        });

        Schema::create('live_host_slots', function (Blueprint $table): void {
            $table->id();
            $table->date('slot_date');
            $table->unsignedTinyInteger('start_hour');
            $table->unsignedTinyInteger('end_hour');
            $table->string('lane', 20);
            $table->foreignId('live_crew_id')->nullable()->constrained('live_crews')->nullOnDelete();
            $table->string('location', 80)->nullable();
            $table->string('note', 160)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['slot_date', 'lane']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('live_host_slots');
        Schema::dropIfExists('live_crew_shifts');
        Schema::dropIfExists('live_crews');
    }
};
