<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('order_number')->unique(); // JNS-YYYYMMDD-XXXX
            $table->string('status')->default('menunggu_pembayaran')->index();

            // Semua nominal integer rupiah: subtotal − diskon member + ongkir = total
            $table->unsignedBigInteger('subtotal');
            $table->unsignedBigInteger('member_discount')->default(0);
            $table->unsignedBigInteger('shipping_cost')->default(0);
            $table->unsignedBigInteger('total');
            $table->boolean('is_first_order_free_shipping')->default(false);

            $table->timestamp('payment_deadline_at')->nullable();

            // Snapshot alamat saat checkout — jangan join ke addresses untuk
            // data historis (docs/business-rules.md §3)
            $table->string('shipping_recipient_name');
            $table->string('shipping_phone');
            $table->string('shipping_province');
            $table->string('shipping_city');
            $table->string('shipping_district');
            $table->string('shipping_postal_code', 10);
            $table->text('shipping_address_line');

            $table->string('shipping_provider')->default('biteship');
            $table->string('shipping_service')->nullable(); // mis. jne:reg
            $table->string('airwaybill_number')->nullable(); // nomor resi (waybill) untuk pembeli
            $table->string('shipping_tracking_id')->nullable(); // id internal agregator (Biteship) untuk endpoint tracking

            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->timestamps();
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained()->nullOnDelete();

            // Snapshot saat beli (docs/business-rules.md §3)
            $table->string('product_name');
            $table->string('variant_name')->nullable();
            $table->string('sku');
            $table->unsignedBigInteger('price'); // harga satuan saat beli
            $table->unsignedInteger('qty');
            $table->unsignedInteger('weight_grams');
            $table->unsignedBigInteger('line_total');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
    }
};
