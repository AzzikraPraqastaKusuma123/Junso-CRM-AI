<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // Gateway pembayaran otomatis (DOKU Checkout) — lihat PaymentService.
            // null = pesanan lama dari alur transfer manual (docs/business-rules.md §5).
            $table->string('payment_gateway')->nullable()->after('is_first_order_free_shipping');
            $table->string('payment_reference')->nullable()->after('payment_gateway'); // token_id DOKU
            $table->string('payment_url')->nullable()->after('payment_reference'); // halaman hosted DOKU, dipakai ulang selama belum kedaluwarsa
            $table->timestamp('payment_url_expires_at')->nullable()->after('payment_url');
            $table->timestamp('paid_at')->nullable()->after('payment_url_expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['payment_gateway', 'payment_reference', 'payment_url', 'payment_url_expires_at', 'paid_at']);
        });
    }
};
