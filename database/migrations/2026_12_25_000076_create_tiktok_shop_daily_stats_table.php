<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ringkasan harian analitik resmi TikTok Shop: satu baris per tanggal.
 * Diisi penjadwal tiap pagi supaya Asisten AI membaca tren tanpa menunggu API TikTok.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tiktok_shop_daily_stats')) {
            return;
        }

        Schema::create('tiktok_shop_daily_stats', function (Blueprint $table): void {
            $table->id();
            $table->date('stat_date')->unique();
            $table->unsignedBigInteger('impressions')->default(0);
            $table->unsignedBigInteger('page_views')->default(0);
            $table->unsignedInteger('visitors')->default(0);
            $table->unsignedInteger('buyers')->default(0);
            $table->unsignedInteger('orders')->default(0);
            $table->unsignedInteger('units_sold')->default(0);
            $table->unsignedBigInteger('gmv')->default(0);
            $table->unsignedBigInteger('gmv_live')->default(0);
            $table->unsignedBigInteger('gmv_video')->default(0);
            $table->unsignedBigInteger('gmv_product_card')->default(0);
            $table->unsignedBigInteger('views_live')->default(0);
            $table->unsignedBigInteger('views_video')->default(0);
            $table->unsignedBigInteger('views_product_card')->default(0);
            $table->unsignedBigInteger('refund_amount')->default(0);
            $table->unsignedInteger('cancellations_and_returns')->default(0);
            $table->decimal('ctr_pct', 6, 2)->default(0);
            $table->decimal('conversion_pct', 6, 2)->default(0);
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tiktok_shop_daily_stats');
    }
};
