<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pencatatan sesi TikTok Live & performa konten video, ditautkan ke SKU master
 * agar penjualan per produk bisa dianalisis bersama data pesanan omnichannel.
 * Kolom rupiah (gmv, ad_spend) hanya diisi & dilihat Owner.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('live_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('platform', 24)->default('tiktok');
            $table->string('host_name', 120);
            $table->string('title', 180)->nullable();
            $table->dateTime('started_at')->index();
            $table->dateTime('ended_at');
            $table->unsignedInteger('viewers_total')->default(0);
            $table->unsignedInteger('peak_viewers')->default(0);
            $table->unsignedInteger('avg_watch_seconds')->default(0);
            $table->unsignedInteger('product_clicks')->default(0);
            $table->unsignedInteger('orders_count')->default(0);
            $table->unsignedInteger('units_sold')->default(0);
            $table->unsignedBigInteger('gmv')->default(0);
            $table->unsignedBigInteger('ad_spend')->default(0);
            $table->text('notes')->nullable();
            $table->string('source', 16)->default('manual');
            $table->timestamps();
        });

        Schema::create('live_session_products', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('live_session_id')->constrained('live_sessions')->cascadeOnDelete();
            $table->foreignId('master_sku_id')->constrained('master_skus')->cascadeOnDelete();
            $table->unsignedInteger('units_sold')->default(0);
            $table->unique(['live_session_id', 'master_sku_id']);
        });

        Schema::create('content_posts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('platform', 24)->default('tiktok');
            $table->string('title', 180);
            $table->string('url', 500)->nullable();
            $table->string('pillar', 32)->default('edukasi');
            $table->dateTime('posted_at')->index();
            $table->unsignedBigInteger('views')->default(0);
            $table->unsignedInteger('likes')->default(0);
            $table->unsignedInteger('comments')->default(0);
            $table->unsignedInteger('shares')->default(0);
            $table->unsignedInteger('product_clicks')->default(0);
            $table->unsignedInteger('orders_count')->default(0);
            $table->unsignedInteger('units_sold')->default(0);
            $table->unsignedBigInteger('gmv')->default(0);
            $table->unsignedBigInteger('ad_spend')->default(0);
            $table->text('notes')->nullable();
            $table->string('source', 16)->default('manual');
            $table->timestamps();
        });

        Schema::create('content_post_products', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('content_post_id')->constrained('content_posts')->cascadeOnDelete();
            $table->foreignId('master_sku_id')->constrained('master_skus')->cascadeOnDelete();
            $table->unsignedInteger('units_sold')->default(0);
            $table->unique(['content_post_id', 'master_sku_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_post_products');
        Schema::dropIfExists('content_posts');
        Schema::dropIfExists('live_session_products');
        Schema::dropIfExists('live_sessions');
    }
};
