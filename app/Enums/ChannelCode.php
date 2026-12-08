<?php

namespace App\Enums;

enum ChannelCode: string
{
    case WebJunso = 'web_junso';
    case Shopee = 'shopee';
    case TikTok = 'tiktok';
    case OfflineEvent = 'offline_event';

    public function label(): string
    {
        return match ($this) {
            self::WebJunso => 'Website junso.id',
            self::Shopee => 'Shopee',
            self::TikTok => 'TikTok Shop',
            self::OfflineEvent => 'Event / Acara (Offline)',
        };
    }

    public function isOnlineApi(): bool
    {
        return $this !== self::OfflineEvent;
    }
}
