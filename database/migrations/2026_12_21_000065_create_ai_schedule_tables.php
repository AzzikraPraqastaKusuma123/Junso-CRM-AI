<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jadwal AI: satu video, draf caption dan jam tayang per platform dari AI,
 * disetujui tim, lalu diposting oleh mesin posting yang sudah ada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_schedule_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('content_planner_item_id')->constrained('content_planner_items')->cascadeOnDelete();
            $table->foreignId('content_brief_id')->nullable()->constrained('content_briefs')->nullOnDelete();
            $table->string('status', 20)->default('draf');
            $table->date('start_date');
            $table->string('ai_engine', 40)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        Schema::create('ai_schedule_slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_schedule_plan_id')->constrained('ai_schedule_plans')->cascadeOnDelete();
            $table->string('platform', 20);
            $table->text('caption')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->text('reason')->nullable();
            $table->string('status', 20)->default('draf');
            $table->foreignId('social_post_id')->nullable()->constrained('social_posts')->nullOnDelete();
            $table->unsignedBigInteger('views')->nullable();
            $table->unsignedBigInteger('likes')->nullable();
            $table->unsignedBigInteger('comments')->nullable();
            $table->timestamp('stats_checked_at')->nullable();
            $table->text('stats_error')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['ai_schedule_plan_id', 'platform']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_schedule_slots');
        Schema::dropIfExists('ai_schedule_plans');
    }
};
