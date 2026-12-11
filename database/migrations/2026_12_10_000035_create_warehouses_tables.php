<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dua gudang: Gudang Online Shop dan Gudang Event.
 *
 * Stok Gudang Online Shop tetap memakai master_skus.stock_on_hand, jadi semua
 * alur lama seperti pesanan marketplace, push stok, opname dan impor Accurate
 * tidak berubah. Stok gudang lain disimpan di warehouse_stocks.
 * Tidak ada angka stok yang diubah oleh migrasi ini: Gudang Event mulai dari 0.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouses', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 80);
            $table->string('description', 255)->nullable();
            $table->boolean('is_primary')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('warehouse_stocks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('warehouse_id')->constrained('warehouses')->cascadeOnDelete();
            $table->foreignId('master_sku_id')->constrained('master_skus')->cascadeOnDelete();
            $table->unsignedInteger('qty')->default(0);
            $table->timestamps();
            $table->unique(['warehouse_id', 'master_sku_id']);
        });

        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->foreignId('warehouse_id')->nullable()->after('master_sku_id')
                ->constrained('warehouses')->nullOnDelete();
        });

        $now = now();
        DB::table('warehouses')->insert([
            [
                'code' => 'online',
                'name' => 'Gudang Online Shop',
                'description' => 'Stok untuk pesanan Shopee, TikTok dan website. Angka ini yang dikirim ke marketplace.',
                'is_primary' => true,
                'sort_order' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'event',
                'name' => 'Gudang Event',
                'description' => 'Stok untuk dijual di acara dan booth. Tidak dikirim ke marketplace.',
                'is_primary' => false,
                'sort_order' => 2,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('warehouse_id');
        });
        Schema::dropIfExists('warehouse_stocks');
        Schema::dropIfExists('warehouses');
    }
};
