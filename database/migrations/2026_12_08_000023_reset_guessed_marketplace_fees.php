<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Buang potongan tebakan lama (8% TikTok / 6,5% Shopee) dari pesanan marketplace.
 * Pesanan yang dulu sudah direkonsiliasi dari statement TikTok ditandai tiktok_settled;
 * sisanya menjadi "pending" sampai Finance API memberi angka resmi.
 */
return new class extends Migration
{
    public function up(): void
    {
        $channelIds = DB::table('channels')->whereIn('code', ['tiktok', 'shopee'])->pluck('id');
        if ($channelIds->isEmpty()) {
            return;
        }

        DB::table('omnichannel_orders')
            ->whereIn('channel_id', $channelIds)
            ->whereNull('fee_source')
            ->orderBy('id')
            ->select(['id', 'status_unified', 'gross_amount', 'raw_payload'])
            ->chunkById(200, function ($orders): void {
                foreach ($orders as $order) {
                    $raw = json_decode((string) $order->raw_payload, true);
                    $reconciled = is_array($raw) && ($raw['finance_reconciled'] ?? false);

                    if ($reconciled) {
                        DB::table('omnichannel_orders')->where('id', $order->id)->update(['fee_source' => 'tiktok_settled']);

                        continue;
                    }

                    $cancelled = $order->status_unified === 'cancelled';
                    DB::table('omnichannel_orders')->where('id', $order->id)->update([
                        'platform_fee' => 0,
                        'net_payout' => $cancelled ? 0 : (int) $order->gross_amount,
                        'fee_source' => $cancelled ? 'none' : 'pending',
                    ]);
                }
            });
    }

    public function down(): void
    {
        // Angka tebakan lama sengaja tidak dikembalikan.
    }
};
