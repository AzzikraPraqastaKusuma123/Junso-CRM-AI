<?php

namespace App\Contracts;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\OmnichannelOrder;
use Illuminate\Support\Carbon;

/**
 * Kontrak seragam seluruh kanal penjualan (Website junso.id, Shopee, TikTok Shop).
 */
interface MarketplaceChannelInterface
{
    public function code(): ChannelCode;

    /**
     * @return array{ok: bool, mode: string, message: string, details?: array<string, mixed>}
     */
    public function testConnection(Channel $channel): array;

    /**
     * @return array<int, array{
     *   external_product_id: string,
     *   external_variant_id: string,
     *   external_sku: string,
     *   name: string,
     *   product_name: string,
     *   variant_name: ?string,
     *   category_name: ?string,
     *   image_url: ?string,
     *   price: int,
     *   weight_grams: int,
     *   stock: int,
     *   is_active: bool,
     *   junso_variant_id: ?int
     * }>
     */
    public function fetchProducts(Channel $channel): array;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fetchOrders(Channel $channel, ?Carbon $since = null): array;

    public function pushStock(Channel $channel, ChannelListing $listing, int $availableStock): bool;

    /**
     * @param  array<string, mixed>  $options
     * @return array{ok: bool, airwaybill: ?string, message: string}
     */
    public function shipOrder(Channel $channel, OmnichannelOrder $order, array $options = []): array;
}
