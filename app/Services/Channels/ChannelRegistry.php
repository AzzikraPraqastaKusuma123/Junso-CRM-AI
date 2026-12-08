<?php

namespace App\Services\Channels;

use App\Contracts\MarketplaceChannelInterface;
use App\Enums\ChannelCode;

class ChannelRegistry
{
    public function __construct(
        private readonly WebsiteJunsoAdapter $web,
        private readonly ShopeeAdapter $shopee,
        private readonly TikTokShopAdapter $tiktok,
        private readonly OfflineEventAdapter $offlineEvent,
    ) {}

    public function resolve(ChannelCode $code): MarketplaceChannelInterface
    {
        return match ($code) {
            ChannelCode::WebJunso => $this->web,
            ChannelCode::Shopee => $this->shopee,
            ChannelCode::TikTok => $this->tiktok,
            ChannelCode::OfflineEvent => $this->offlineEvent,
        };
    }
}
