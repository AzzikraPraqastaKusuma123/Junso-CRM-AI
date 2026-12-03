<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('master_skus', function (Blueprint $table): void {
            $table->unsignedBigInteger('cost_price')->default(0)->after('price');
            $table->unsignedBigInteger('packaging_cost')->default(0)->after('cost_price');
        });

        Schema::create('erp_expenses', function (Blueprint $table): void {
            $table->id();
            $table->date('expense_date')->index();
            $table->string('category', 40)->index();
            $table->foreignId('channel_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title', 180);
            $table->unsignedBigInteger('amount');
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('purchase_orders', function (Blueprint $table): void {
            $table->id();
            $table->string('po_number', 40)->unique();
            $table->string('supplier_name', 150);
            $table->string('status', 24)->default('ordered')->index(); // draft | ordered | received | cancelled
            $table->date('expected_date')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->unsignedBigInteger('total_cost')->default(0);
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('purchase_order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->cascadeOnDelete();
            $table->foreignId('master_sku_id')->constrained('master_skus')->cascadeOnDelete();
            $table->unsignedInteger('qty_ordered');
            $table->unsignedInteger('qty_received')->default(0);
            $table->unsignedBigInteger('unit_cost')->default(0);
            $table->string('batch_code', 80)->nullable();
            $table->date('expired_at')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('master_sku_id')->constrained('master_skus')->cascadeOnDelete();
            $table->foreignId('purchase_order_id')->nullable()->constrained('purchase_orders')->nullOnDelete();
            $table->string('batch_code', 80);
            $table->date('expired_at')->nullable()->index();
            $table->unsignedInteger('qty_initial');
            $table->unsignedInteger('qty_remaining');
            $table->timestamp('received_at')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_opnames', function (Blueprint $table): void {
            $table->id();
            $table->string('opname_number', 40)->unique();
            $table->string('status', 24)->default('open')->index(); // open | submitted | approved
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_opname_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('stock_opname_id')->constrained('stock_opnames')->cascadeOnDelete();
            $table->foreignId('master_sku_id')->constrained('master_skus')->cascadeOnDelete();
            $table->integer('system_qty');
            $table->integer('physical_qty')->nullable();
            $table->integer('variance')->default(0);
            $table->string('reason', 200)->nullable();
            $table->timestamps();

            $table->unique(['stock_opname_id', 'master_sku_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_opname_items');
        Schema::dropIfExists('stock_opnames');
        Schema::dropIfExists('stock_batches');
        Schema::dropIfExists('purchase_order_items');
        Schema::dropIfExists('purchase_orders');
        Schema::dropIfExists('erp_expenses');

        Schema::table('master_skus', function (Blueprint $table): void {
            $table->dropColumn(['cost_price', 'packaging_cost']);
        });
    }
};
