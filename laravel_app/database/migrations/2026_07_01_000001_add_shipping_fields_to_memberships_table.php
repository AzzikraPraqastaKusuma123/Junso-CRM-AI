<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            // Terisi hanya saat promo facewash gratis aktif (lihat SettingsService
            // 'membership_facewash_promo_enabled'). Dipakai hitung & kunci ongkir
            // ke Biteship, sama seperti kolom shipping_* di tabel orders. Kolom
            // `address` yang sudah ada tetap dipakai sebagai baris detail alamat.
            $table->string('shipping_province')->nullable()->after('address');
            $table->string('shipping_city')->nullable()->after('shipping_province');
            $table->string('shipping_district')->nullable()->after('shipping_city');
            $table->string('shipping_postal_code', 10)->nullable()->after('shipping_district');
            $table->string('shipping_area_code', 60)->nullable()->after('shipping_postal_code');
            $table->string('shipping_service')->nullable()->after('shipping_area_code');
            $table->unsignedBigInteger('shipping_cost')->nullable()->after('shipping_service');
        });
    }

    public function down(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->dropColumn([
                'shipping_province',
                'shipping_city',
                'shipping_district',
                'shipping_postal_code',
                'shipping_area_code',
                'shipping_service',
                'shipping_cost',
            ]);
        });
    }
};
