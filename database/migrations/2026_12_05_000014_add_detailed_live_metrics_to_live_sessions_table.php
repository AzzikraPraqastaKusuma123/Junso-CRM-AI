<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Melengkapi metrik TikTok LIVE agar setara 100% dengan Analitik LIVE TikTok Seller Center:
 * Total Views Live, Penonton Unik (UV), Pembeli Unik, Pengikut Baru, Likes, Komentar, dan Shares.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('live_sessions', function (Blueprint $table): void {
            $table->unsignedBigInteger('views_total')->default(0)->after('ended_at');
            $table->unsignedInteger('unique_viewers')->default(0)->after('views_total');
            $table->unsignedInteger('buyers_count')->default(0)->after('orders_count');
            $table->unsignedInteger('new_followers')->default(0)->after('avg_watch_seconds');
            $table->unsignedInteger('likes_count')->default(0)->after('new_followers');
            $table->unsignedInteger('comments_count')->default(0)->after('likes_count');
            $table->unsignedInteger('shares_count')->default(0)->after('comments_count');
        });
    }

    public function down(): void
    {
        Schema::table('live_sessions', function (Blueprint $table): void {
            $table->dropColumn([
                'views_total',
                'unique_viewers',
                'buyers_count',
                'new_followers',
                'likes_count',
                'comments_count',
                'shares_count',
            ]);
        });
    }
};
