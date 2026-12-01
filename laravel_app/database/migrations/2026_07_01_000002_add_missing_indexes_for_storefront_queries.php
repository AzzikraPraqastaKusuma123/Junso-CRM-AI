<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // is_active difilter di hampir semua query storefront (home, katalog,
        // detail produk) lewat Product::scopeActive() — belum ada index sama
        // sekali sebelumnya.
        Schema::table('products', function (Blueprint $table) {
            $table->index('is_active');
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->index('is_active');
            // Kombinasi ini yang dipakai relasi defaultVariant() & sort katalog.
            $table->index(['product_id', 'is_default']);
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['is_active']);
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropIndex(['is_active']);
            $table->dropIndex(['product_id', 'is_default']);
        });
    }
};
