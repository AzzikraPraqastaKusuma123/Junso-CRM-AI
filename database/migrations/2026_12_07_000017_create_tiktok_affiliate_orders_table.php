<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tiktok_affiliate_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('channel_id')->constrained('channels')->cascadeOnDelete();
            $table->foreignId('affiliate_submission_id')->nullable()->constrained('affiliate_submissions')->nullOnDelete();
            $table->foreignId('master_sku_id')->nullable()->constrained('master_skus')->nullOnDelete();
            $table->string('external_order_id', 80);
            $table->string('external_line_id', 80)->default('0');
            $table->string('creator_username', 120)->nullable();
            $table->string('creator_username_normalized', 120)->nullable()->index();
            $table->string('creator_open_id', 120)->nullable();
            $table->string('product_id', 80)->nullable();
            $table->string('product_name', 255)->nullable();
            $table->string('sku_id', 80)->nullable();
            $table->string('seller_sku', 120)->nullable();
            $table->string('content_type', 40)->nullable()->index();
            $table->string('content_id', 80)->nullable();
            $table->string('collaboration_type', 40)->nullable();
            $table->string('order_status', 40)->default('UNKNOWN')->index();
            $table->unsignedInteger('quantity')->default(1);
            $table->unsignedBigInteger('gross_amount')->default(0);
            $table->unsignedInteger('commission_rate_bps')->default(0);
            $table->unsignedBigInteger('estimated_commission')->default(0);
            $table->unsignedBigInteger('actual_commission')->default(0);
            $table->timestamp('ordered_at')->nullable()->index();
            $table->json('raw_payload')->nullable();
            $table->timestamps();

            $table->unique(['channel_id', 'external_order_id', 'external_line_id'], 'tt_aff_order_line_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tiktok_affiliate_orders');
    }
};
