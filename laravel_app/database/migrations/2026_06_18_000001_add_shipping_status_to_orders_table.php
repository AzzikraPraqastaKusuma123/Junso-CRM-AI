<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Status pengiriman mentah dari agregator (Biteship) via webhook, mis.
 * "allocated", "picked", "dropping_off", "delivered". Dipisah dari kolom
 * `status` (alur bisnis pesanan) agar update kurir tidak menabrak guard
 * transisi OrderStatus. Lihat BiteshipWebhookController.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('shipping_status')->nullable()->after('shipping_tracking_id');
            $table->timestamp('shipping_status_updated_at')->nullable()->after('shipping_status');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['shipping_status', 'shipping_status_updated_at']);
        });
    }
};
