<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('master_skus', function (Blueprint $table): void {
            $table->string('accurate_code', 64)->nullable()->index()->after('sku');
            $table->string('item_type', 24)->default('INV')->after('category_name');
            $table->string('unit', 24)->default('PCS')->after('item_type');
            $table->boolean('is_sellable')->default(true)->after('is_bundle');
            $table->json('accounting_codes')->nullable()->after('junso_variant_id');
        });
    }

    public function down(): void
    {
        Schema::table('master_skus', function (Blueprint $table): void {
            $table->dropColumn([
                'accurate_code',
                'item_type',
                'unit',
                'is_sellable',
                'accounting_codes',
            ]);
        });
    }
};
