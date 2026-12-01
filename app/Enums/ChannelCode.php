<?php

namespace App\Enums;

enum ChannelCode: string
{
    case WebJunso = 'web_junso';
    case Shopee = 'shopee';
    case TikTok = 'tiktok';

    public function label(): string
    {
        return match ($this) {
            self::WebJunso => 'Website junso.id',
            self::Shopee => 'Shopee',
            self::TikTok => 'TikTok Shop',
        };
    }
}
