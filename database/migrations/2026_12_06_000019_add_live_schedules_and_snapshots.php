<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jadwal LIVE (jam & link) dan potret angka selama LIVE berjalan
 * (penonton saat ini, total view, like, pesanan) untuk pantauan realtime.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('live_sessions', function (Blueprint $table): void {
            $table->string('live_url', 500)->nullable()->after('title');
            $table->unsignedInteger('current_viewers')->default(0)->after('peak_viewers');
            $table->timestamp('metrics_updated_at')->nullable()->after('last_seen_at');
        });

        Schema::create('live_schedules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('live_session_id')->nullable()->constrained('live_sessions')->nullOnDelete();
            $table->string('platform', 24)->default('tiktok');
            $table->string('host_name', 120);
            $table->string('title', 180)->nullable();
            $table->string('live_url', 500)->nullable();
            $table->dateTime('scheduled_at')->index();
            $table->unsignedSmallInteger('planned_minutes')->default(60);
            $table->string('status', 16)->default('scheduled')->index(); // scheduled|started|missed|cancelled
            $table->timestamp('reminded_at')->nullable();
            $table->timestamps();
        });

        Schema::create('live_session_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('live_session_id')->constrained('live_sessions')->cascadeOnDelete();
            $table->dateTime('captured_at')->index();
            $table->unsignedInteger('current_viewers')->default(0);
            $table->unsignedBigInteger('views_total')->default(0);
            $table->unsignedInteger('likes_count')->default(0);
            $table->unsignedInteger('orders_count')->default(0);
            $table->unsignedInteger('units_sold')->default(0);
            $table->unsignedBigInteger('gmv')->default(0);
            $table->string('source', 16)->default('manual');
            $table->timestamps();
            $table->index(['live_session_id', 'captured_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('live_session_snapshots');
        Schema::dropIfExists('live_schedules');
        Schema::table('live_sessions', function (Blueprint $table): void {
            $table->dropColumn(['live_url', 'current_viewers', 'metrics_updated_at']);
        });
    }
};
