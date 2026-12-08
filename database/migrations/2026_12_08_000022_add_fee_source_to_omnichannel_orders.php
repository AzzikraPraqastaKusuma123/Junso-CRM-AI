<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sumber angka potongan marketplace per pesanan, agar laporan tidak pernah
 * mencampur angka tebakan dengan angka resmi:
 * - tiktok_settled  : dari laporan settlement TikTok (sudah cair)
 * - tiktok_estimate : perkiraan resmi TikTok untuk pesanan yang belum cair
 * - pending         : TikTok belum memberi angka (potongan belum diketahui)
 * - none            : kanal tanpa potongan (website/offline) atau pesanan batal
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('omnichannel_orders', function (Blueprint $table): void {
            $table->string('fee_source', 20)->nullable()->after('net_payout');
            $table->timestamp('fee_synced_at')->nullable()->after('fee_source');
            $table->boolean('is_sample')->default(false)->after('fee_synced_at');
        });
    }

    public function down(): void
    {
        Schema::table('omnichannel_orders', function (Blueprint $table): void {
            $table->dropColumn(['fee_source', 'fee_synced_at', 'is_sample']);
        });
    }
};
