<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pantauan LIVE & konten harian:
 * - live_sessions.is_live + ended_at nullable → sesi yang sedang berjalan.
 * - content_daily_stats → potret view/like konten per hari (WIB) agar
 *   kenaikan view harian bisa dihitung (angka API/manual bersifat kumulatif).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('live_sessions', function (Blueprint $table): void {
            $table->dateTime('ended_at')->nullable()->change();
            $table->boolean('is_live')->default(false)->index()->after('ended_at');
            $table->timestamp('last_seen_at')->nullable()->after('is_live');
        });

        Schema::create('content_daily_stats', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('content_post_id')->constrained('content_posts')->cascadeOnDelete();
            $table->date('stat_date');
            $table->unsignedBigInteger('views')->default(0);
            $table->unsignedInteger('likes')->default(0);
            $table->unsignedInteger('comments')->default(0);
            $table->unsignedInteger('shares')->default(0);
            $table->unsignedInteger('orders_count')->default(0);
            $table->timestamps();
            $table->unique(['content_post_id', 'stat_date']);
            $table->index('stat_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_daily_stats');
        Schema::table('live_sessions', function (Blueprint $table): void {
            $table->dropColumn(['is_live', 'last_seen_at']);
        });
    }
};
