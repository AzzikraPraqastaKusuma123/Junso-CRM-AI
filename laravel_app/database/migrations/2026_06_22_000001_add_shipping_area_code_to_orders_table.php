<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kode area kurir tujuan (mis. Biteship area_id) yang dipilih pembeli saat
 * checkout — snapshot dari addresses.courier_area_code. Dipakai BiteshipClient
 * untuk pembuatan resi yang lebih presisi (kode pos bisa menaungi banyak
 * kelurahan dengan area berbeda).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('shipping_area_code', 60)->nullable()->after('shipping_postal_code');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('shipping_area_code');
        });
    }
};
