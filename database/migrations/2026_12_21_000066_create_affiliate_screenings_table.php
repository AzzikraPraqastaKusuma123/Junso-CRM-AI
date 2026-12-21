<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penilaian AI untuk pendaftar affiliate. Angka yang tidak terbaca disimpan kosong (belum tersedia),
 * bukan nol. Keputusan terima atau tolak tetap di tangan tim.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('affiliate_screenings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('affiliate_submission_id')->unique()->constrained('affiliate_submissions')->cascadeOnDelete();
            $table->unsignedInteger('followers')->nullable();
            $table->unsignedInteger('items_sold_30d')->nullable();
            $table->unsignedBigInteger('gmv_30d')->nullable();
            $table->unsignedInteger('videos_30d')->nullable();
            $table->string('username_read', 60)->nullable();
            $table->boolean('username_match')->nullable();
            $table->unsignedTinyInteger('niche_fit')->nullable();
            $table->unsignedTinyInteger('authenticity')->nullable();
            $table->json('scores')->nullable();
            $table->unsignedTinyInteger('total_percent')->nullable();
            $table->unsignedTinyInteger('coverage_percent')->default(0);
            $table->string('verdict', 20)->index();
            $table->json('reasons')->nullable();
            $table->text('ai_summary')->nullable();
            $table->string('ai_engine', 20)->default('rules');
            $table->string('decision', 12)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamp('screened_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('affiliate_screenings');
    }
};
