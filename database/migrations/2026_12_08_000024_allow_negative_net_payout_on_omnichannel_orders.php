<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Settlement TikTok bisa negatif (mis. pesanan sampel gratis: penjual menanggung ongkir),
 * jadi dana cair harus bisa disimpan sebagai angka minus apa adanya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('omnichannel_orders', function (Blueprint $table): void {
            $table->bigInteger('net_payout')->default(0)->change();
        });
    }

    public function down(): void
    {
        Schema::table('omnichannel_orders', function (Blueprint $table): void {
            $table->unsignedBigInteger('net_payout')->default(0)->change();
        });
    }
};
