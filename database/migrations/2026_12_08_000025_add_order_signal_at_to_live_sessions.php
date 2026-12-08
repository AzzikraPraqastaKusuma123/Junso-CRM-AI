<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Waktu pesanan TikTok terakhir yang menyebut sesi LIVE ini (line_items[].room_id).
 * Dipakai untuk mendeteksi LIVE yang sedang berjalan, karena daftar LIVE Analytics
 * TikTok tidak punya status "sedang live".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('live_sessions', function (Blueprint $table): void {
            $table->timestamp('order_signal_at')->nullable()->after('last_seen_at');
        });
    }

    public function down(): void
    {
        Schema::table('live_sessions', function (Blueprint $table): void {
            $table->dropColumn('order_signal_at');
        });
    }
};
