<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('channels', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 32)->unique(); // web_junso | shopee | tiktok
            $table->string('name');
            $table->string('shop_name')->nullable();
            $table->string('external_shop_id')->nullable();
            $table->string('mode', 20)->default('sandbox'); // live | sandbox
            $table->text('credentials')->nullable(); // encrypted json
            $table->text('access_token')->nullable(); // encrypted
            $table->text('refresh_token')->nullable(); // encrypted
            $table->timestamp('token_expires_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('master_skus', function (Blueprint $table): void {
            $table->id();
            $table->string('sku')->unique();
            $table->string('barcode')->nullable();
            $table->string('name');
            $table->string('product_name');
            $table->string('variant_name')->nullable();
            $table->string('category_name')->nullable();
            $table->string('image_url')->nullable();
            $table->unsignedBigInteger('price')->default(0);
            $table->unsignedInteger('weight_grams')->default(0);
            $table->integer('stock_on_hand')->default(0);
            $table->unsignedInteger('safety_buffer')->default(2);
            $table->boolean('is_bundle')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('junso_variant_id')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('sku_bundle_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('bundle_sku_id')->constrained('master_skus')->cascadeOnDelete();
            $table->foreignId('component_sku_id')->constrained('master_skus')->cascadeOnDelete();
            $table->unsignedInteger('qty')->default(1);
            $table->timestamps();

            $table->unique(['bundle_sku_id', 'component_sku_id']);
        });

        Schema::create('channel_listings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('channel_id')->constrained()->cascadeOnDelete();
            $table->foreignId('master_sku_id')->constrained('master_skus')->cascadeOnDelete();
            $table->string('external_product_id');
            $table->string('external_variant_id')->default('');
            $table->string('external_sku')->nullable();
            $table->string('external_name')->nullable();
            $table->unsignedBigInteger('channel_price')->nullable();
            $table->boolean('sync_stock')->default(true);
            $table->integer('last_synced_stock')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['channel_id', 'external_product_id', 'external_variant_id'], 'channel_listing_ext_unique');
        });

        Schema::create('inventory_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('master_sku_id')->constrained('master_skus')->cascadeOnDelete();
            $table->integer('delta');
            $table->integer('stock_after');
            $table->string('source', 40)->index();
            $table->string('reference_id')->nullable();
            $table->string('note')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('crm_customers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('junso_user_id')->nullable()->unique();
            $table->string('name');
            $table->string('phone_normalized', 32)->nullable()->unique();
            $table->string('email')->nullable()->index();
            $table->string('city')->nullable();
            $table->string('province')->nullable();
            $table->string('skin_type')->nullable();
            $table->json('goals')->nullable();
            $table->string('interest')->nullable();
            $table->string('member_no')->nullable();
            $table->string('membership_status')->nullable();
            $table->integer('points_balance')->default(0);
            $table->unsignedInteger('orders_count')->default(0);
            $table->unsignedBigInteger('total_spent')->default(0);
            $table->timestamp('last_order_at')->nullable()->index();
            $table->string('rfm_segment', 32)->default('new')->index();
            $table->text('ai_notes')->nullable();
            $table->timestamps();
        });

        Schema::create('omnichannel_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('channel_id')->constrained()->cascadeOnDelete();
            $table->foreignId('crm_customer_id')->nullable()->constrained('crm_customers')->nullOnDelete();
            $table->string('external_order_id');
            $table->string('order_number')->index();
            $table->string('status_unified', 32)->index();
            $table->string('status_raw', 64);
            $table->unsignedBigInteger('subtotal')->default(0);
            $table->unsignedBigInteger('discount_amount')->default(0);
            $table->unsignedBigInteger('platform_fee')->default(0);
            $table->unsignedBigInteger('shipping_cost')->default(0);
            $table->unsignedBigInteger('gross_amount')->default(0);
            $table->unsignedBigInteger('net_payout')->default(0);
            $table->string('voucher_code')->nullable();
            $table->string('shipping_provider')->nullable();
            $table->string('shipping_service')->nullable();
            $table->string('airwaybill_number')->nullable();
            $table->string('buyer_name');
            $table->string('buyer_phone', 32)->nullable();
            $table->string('shipping_city')->nullable();
            $table->timestamp('ordered_at')->index();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->json('raw_payload')->nullable();
            $table->timestamps();

            $table->unique(['channel_id', 'external_order_id']);
        });

        Schema::create('omnichannel_order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('omnichannel_order_id')->constrained('omnichannel_orders')->cascadeOnDelete();
            $table->foreignId('master_sku_id')->nullable()->constrained('master_skus')->nullOnDelete();
            $table->string('sku');
            $table->string('product_name');
            $table->string('variant_name')->nullable();
            $table->unsignedInteger('qty');
            $table->unsignedBigInteger('unit_price');
            $table->unsignedBigInteger('line_total');
            $table->timestamps();
        });

        Schema::create('sync_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('channel_id')->nullable()->constrained()->nullOnDelete();
            $table->string('direction', 16); // inbound | outbound
            $table->string('topic', 64)->index();
            $table->string('external_id')->nullable();
            $table->string('status', 20)->index(); // success | failed | skipped
            $table->text('message')->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('crm_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_settings');
        Schema::dropIfExists('sync_logs');
        Schema::dropIfExists('omnichannel_order_items');
        Schema::dropIfExists('omnichannel_orders');
        Schema::dropIfExists('crm_customers');
        Schema::dropIfExists('inventory_movements');
        Schema::dropIfExists('channel_listings');
        Schema::dropIfExists('sku_bundle_items');
        Schema::dropIfExists('master_skus');
        Schema::dropIfExists('channels');
    }
};
