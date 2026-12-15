<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Acara event: stok produk wajib diinput dulu sebelum acara dimulai,
 * lalu checkout COD di booth mengambil dari stok acara tersebut.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booth_events', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 150);
            $table->string('location', 150)->nullable();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->string('note', 300)->nullable();
            $table->string('status', 20)->default('persiapan')->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('booth_event_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('booth_event_id')->constrained('booth_events')->cascadeOnDelete();
            $table->foreignId('master_sku_id')->constrained('master_skus')->cascadeOnDelete();
            $table->unsignedInteger('qty_allocated')->default(0);
            $table->unsignedInteger('qty_sold')->nullable();
            $table->unsignedInteger('qty_returned')->nullable();
            $table->timestamps();
            $table->unique(['booth_event_id', 'master_sku_id']);
        });

        Schema::create('booth_event_stock_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('booth_event_id')->constrained('booth_events')->cascadeOnDelete();
            $table->foreignId('master_sku_id')->constrained('master_skus')->cascadeOnDelete();
            $table->integer('qty');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 200)->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::table('stock_checkouts', function (Blueprint $table): void {
            $table->foreignId('booth_event_id')->nullable()->after('warehouse_id')
                ->constrained('booth_events')->nullOnDelete();
            $table->string('payment_method', 20)->nullable()->after('status');
        });

        DB::table('warehouses')->where('code', 'online')->update(['name' => 'Toko Online', 'description' => 'Stok untuk pesanan marketplace dan toko online.']);
        DB::table('warehouses')->where('code', 'event')->update(['name' => 'Acara Event', 'description' => 'Stok untuk dibawa ke acara dan dijual COD di booth.']);
    }

    public function down(): void
    {
        Schema::table('stock_checkouts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('booth_event_id');
            $table->dropColumn('payment_method');
        });
        Schema::dropIfExists('booth_event_stock_logs');
        Schema::dropIfExists('booth_event_items');
        Schema::dropIfExists('booth_events');

        DB::table('warehouses')->where('code', 'online')->update(['name' => 'Gudang Online Shop']);
        DB::table('warehouses')->where('code', 'event')->update(['name' => 'Gudang Event']);
    }
};
