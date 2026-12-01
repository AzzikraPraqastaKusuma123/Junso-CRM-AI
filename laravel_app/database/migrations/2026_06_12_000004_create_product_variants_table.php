<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cart & order SELALU mereferensikan variant, bukan product —
     * Junso 1 varian/produk tapi skema wajib multi-variant
     * (docs/business-rules.md §1, CLAUDE.md "Reusability").
     */
    public function up(): void
    {
        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('name')->nullable(); // label varian, mis. "100 ml / 3.4 fl oz"
            $table->string('sku')->unique();
            $table->string('barcode')->nullable();
            $table->unsignedBigInteger('price'); // integer rupiah, tanpa desimal
            $table->unsignedInteger('weight_grams');
            $table->decimal('length_cm', 5, 1)->nullable();
            $table->decimal('width_cm', 5, 1)->nullable();
            $table->decimal('height_cm', 5, 1)->nullable();
            $table->unsignedInteger('stock')->default(0);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_variants');
    }
};
