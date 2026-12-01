<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Voucher potongan nominal tetap, dimasukkan pembeli saat checkout.
 *
 * Aturan (nominal, minimal belanja, masa berlaku) hidup di level BATCH supaya
 * ratusan kode sekali-pakai tidak perlu diatur satu per satu. Setiap kode
 * hanya bisa menempel ke SATU pesanan (vouchers.order_id); dilepas lagi bila
 * pesanan itu dibatalkan (docs/business-rules.md §3a).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voucher_batches', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            // Potongan nominal rupiah atas subtotal produk (bukan ongkir).
            $table->unsignedBigInteger('amount');
            // Minimal subtotal produk sebelum diskon apa pun. 0 = tanpa minimal.
            $table->unsignedBigInteger('min_purchase')->default(0);
            // Berlaku sampai akhir hari ini (WIB). null = tanpa batas.
            $table->date('expires_on')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('vouchers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('voucher_batch_id')->constrained()->cascadeOnDelete();
            // Disimpan HURUF BESAR tanpa spasi; input pembeli dinormalisasi sama.
            $table->string('code', 40)->unique();
            // Opsional: partner penerima kode, untuk laporan pemakaian per partner.
            $table->string('partner', 120)->nullable();
            // Pesanan yang sedang memakai kode ini. null = masih tersedia.
            $table->foreignId('order_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->timestamp('used_at')->nullable();
            $table->timestamps();

            $table->index(['voucher_batch_id', 'order_id']);
        });

        Schema::table('orders', function (Blueprint $table) {
            // Snapshot: tetap tercatat walau kode dilepas (pesanan batal) atau dihapus.
            $table->string('voucher_code', 40)->nullable()->after('member_discount');
            $table->unsignedBigInteger('voucher_discount')->default(0)->after('voucher_code');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['voucher_code', 'voucher_discount']);
        });

        Schema::dropIfExists('vouchers');
        Schema::dropIfExists('voucher_batches');
    }
};
