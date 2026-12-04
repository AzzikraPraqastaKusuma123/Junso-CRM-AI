<?php

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\OmnichannelSyncService;
use App\Services\RfmAnalyzerService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('crm:sync-all', function (OmnichannelSyncService $sync): void {
    $sync->ensureDefaultChannels();

    foreach (Channel::query()->where('is_active', true)->get() as $channel) {
        try {
            if ($channel->code === ChannelCode::WebJunso) {
                $sync->syncProducts($channel);
                $sync->syncCustomersFromWeb($channel);
            }
            $res = $sync->syncOrders($channel);
            $this->info("[{$channel->code->value}] synced {$res['synced']} orders.");
        } catch (Throwable $e) {
            $this->warn("[{$channel->code->value}] failed: {$e->getMessage()}");
        }
    }
})->purpose('Tarik produk, pelanggan, dan pesanan dari seluruh kanal aktif');

Artisan::command('crm:recalculate-rfm', function (RfmAnalyzerService $rfm): void {
    $count = $rfm->recalculateAll();
    $this->info("RFM recalculated for {$count} customers.");
})->purpose('Hitung ulang metrik dan segmen RFM seluruh pelanggan CRM');

Artisan::command('crm:refresh-marketplace-tokens', function (ShopeeAdapter $shopee, TikTokShopAdapter $tiktok): void {
    $channels = Channel::query()
        ->whereIn('code', [ChannelCode::Shopee->value, ChannelCode::TikTok->value])
        ->where('is_active', true)
        ->get();

    foreach ($channels as $channel) {
        if ((string) $channel->refresh_token === '') {
            continue;
        }

        if ($channel->code === ChannelCode::Shopee) {
            $shopee->ensureFreshToken($channel);
        } else {
            $tiktok->ensureFreshToken($channel);
        }

        $channel->refresh();
        $this->info("[{$channel->code->value}] token berlaku sampai {$channel->token_expires_at}");
    }
})->purpose('Perbarui access token Shopee & TikTok Shop sebelum kedaluwarsa');

Schedule::command('crm:refresh-marketplace-tokens')->everyThirtyMinutes()->withoutOverlapping();
Schedule::command('crm:sync-all')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('crm:recalculate-rfm')->dailyAt('02:00');
