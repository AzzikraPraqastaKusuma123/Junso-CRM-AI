<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            // Iuran dikunci saat pendaftaran (lihat MembershipApplicationService::apply)
            // dari setting 'membership_fee' — supaya histori pendaftaran lama tidak
            // berubah kalau admin ganti setting ini belakangan (pola sama dengan
            // shipping_cost/shipping_free), dan nominal yang ditagih ke DOKU pasti
            // konsisten dengan yang ditampilkan ke pelanggan.
            $table->unsignedBigInteger('fee')->nullable()->after('shipping_free');

            // Gateway pembayaran otomatis (DOKU Checkout) — lihat MembershipPaymentService.
            // null = pendaftaran lama dari alur transfer manual (docs/business-rules.md §6).
            $table->string('invoice_number')->nullable()->unique()->after('fee');
            $table->string('payment_gateway')->nullable()->after('invoice_number');
            $table->string('payment_reference')->nullable()->after('payment_gateway'); // token_id DOKU
            $table->string('payment_url')->nullable()->after('payment_reference'); // halaman hosted DOKU, dipakai ulang selama belum kedaluwarsa
            $table->timestamp('payment_url_expires_at')->nullable()->after('payment_url');
            $table->timestamp('paid_at')->nullable()->after('payment_url_expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->dropColumn([
                'fee', 'invoice_number', 'payment_gateway', 'payment_reference',
                'payment_url', 'payment_url_expires_at', 'paid_at',
            ]);
        });
    }
};
