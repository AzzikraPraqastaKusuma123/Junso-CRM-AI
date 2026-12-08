<?php

namespace App\Services\Channels;

use App\Contracts\MarketplaceChannelInterface;
use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\OmnichannelOrder;
use Illuminate\Support\Carbon;

/**
 * Adapter kanal Event / Acara / Booth Offline.
 * Tidak membutuhkan API eksternal: transaksi dicatat manual dari CRM
 * dan langsung memotong stok gudang serta tercatat di laporan omzet Owner.
 */
class OfflineEventAdapter implements MarketplaceChannelInterface
{
    public function code(): ChannelCode
    {
        return ChannelCode::OfflineEvent;
    }

    public function testConnection(Channel $channel): array
    {
        return [
            'ok' => true,
            'mode' => 'manual',
            'message' => 'Kanal Event / Acara (Offline) aktif dan siap untuk input pesanan manual.',
        ];
    }

    public function fetchProducts(Channel $channel): array
    {
        return [];
    }

    public function fetchOrders(Channel $channel, ?Carbon $since = null): array
    {
        return [];
    }

    public function pushStock(Channel $channel, ChannelListing $listing, int $availableStock): bool
    {
        return true;
    }

    public function shipOrder(Channel $channel, OmnichannelOrder $order, array $options = []): array
    {
        $awb = trim((string) ($options['airwaybill'] ?? $order->airwaybill_number ?? '')) ?: 'OFFLINE-HANDOVER';

        return [
            'ok' => true,
            'airwaybill' => $awb,
            'message' => "Pesanan Event / Acara {$order->order_number} ditandai diserahkan ({$awb}).",
        ];
    }
}
