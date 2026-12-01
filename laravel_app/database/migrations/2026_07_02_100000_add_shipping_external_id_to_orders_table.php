<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // ID order di sistem agregator (mis. Biteship) — dipakai untuk
            // mengambil detail label (routing code) & pembatalan booking via API.
            // Terpisah dari tracking_id (id pelacakan) dan waybill (resi kurir).
            $table->string('shipping_external_id')->nullable()->after('shipping_tracking_id');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('shipping_external_id');
        });
    }
};
