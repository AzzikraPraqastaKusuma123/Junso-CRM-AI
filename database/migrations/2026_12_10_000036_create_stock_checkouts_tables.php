<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Checkout barang: rekap pembelian yang diambil dari satu gudang.
 * Stok ditahan saat checkout dibuat, lalu bagian gudang menandai Selesai.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_checkouts', function (Blueprint $table): void {
            $table->id();
            $table->string('checkout_number', 40)->unique();
            $table->string('buyer_name', 120);
            $table->string('buyer_phone', 40)->nullable();
            $table->foreignId('warehouse_id')->constrained('warehouses');
            $table->string('status', 20)->default('menunggu')->index();
            $table->string('note', 300)->nullable();
            $table->unsignedInteger('total_qty')->default(0);
            $table->unsignedBigInteger('total_amount')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_checkout_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('stock_checkout_id')->constrained('stock_checkouts')->cascadeOnDelete();
            $table->foreignId('master_sku_id')->constrained('master_skus');
            $table->unsignedInteger('qty');
            $table->unsignedBigInteger('unit_price')->default(0);
            $table->unsignedBigInteger('line_total')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_checkout_items');
        Schema::dropIfExists('stock_checkouts');
    }
};
