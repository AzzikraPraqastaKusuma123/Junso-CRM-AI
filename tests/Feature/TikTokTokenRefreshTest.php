<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\CrmSetting;
use App\Models\SyncLog;
use App\Models\SystemAlert;
use App\Services\Channels\TikTokShopAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TikTokTokenRefreshTest extends TestCase
{
    use RefreshDatabase;

    private function tiktokChannel(\DateTimeInterface $expiresAt): Channel
    {
        CrmSetting::set('tiktok_app_key', 'app_key_live');
        CrmSetting::set('tiktok_app_secret', 'app_secret_live');
        CrmSetting::set('tiktok_env', 'production');

        return Channel::query()->create([
            'code' => ChannelCode::TikTok->value,
            'name' => 'TikTok Shop',
            'shop_name' => 'Junso Official TikTok',
            'external_shop_id' => '749001122',
            'mode' => 'live',
            'credentials' => ['shop_cipher' => 'CIPHER_JUNSO_01'],
            'access_token' => 'tts_access_lama',
            'refresh_token' => 'tts_refresh_valid',
            'token_expires_at' => $expiresAt,
            'is_active' => true,
        ]);
    }

    public function test_token_is_refreshed_a_day_before_expiry_and_logged(): void
    {
        $channel = $this->tiktokChannel(now()->addHours(20));

        Http::fake([
            'https://auth.tiktok-shops.com/api/v2/token/refresh*' => Http::response(['code' => 0, 'data' => [
                'access_token' => 'tts_access_baru',
                'refresh_token' => 'tts_refresh_valid',
                'access_token_expire_in' => now()->addDays(7)->timestamp,
            ]]),
            'https://open-api.tiktokglobalshop.com/*' => Http::response(['code' => 0, 'data' => ['shops' => [['id' => '749001122', 'cipher' => 'CIPHER_JUNSO_01', 'name' => 'Junso']]]]),
        ]);

        app(TikTokShopAdapter::class)->testConnection($channel);

        $channel->refresh();
        $this->assertSame('tts_access_baru', $channel->access_token);
        $this->assertTrue($channel->token_expires_at->gt(now()->addDays(6)));
        $this->assertDatabaseHas('sync_logs', [
            'channel_id' => $channel->id,
            'topic' => 'channel.token_refresh',
            'status' => 'success',
        ]);
        Http::assertSent(fn (Request $req): bool => str_contains($req->url(), '/authorization/202309/shops')
            && $req->header('x-tts-access-token')[0] === 'tts_access_baru');
    }

    public function test_failed_refresh_is_logged_alerted_and_not_retried_on_every_call(): void
    {
        $channel = $this->tiktokChannel(now()->addHours(5));

        Http::fake([
            'https://auth.tiktok-shops.com/api/v2/token/refresh*' => Http::response(['code' => 36004004, 'message' => 'Internal error']),
            'https://open-api.tiktokglobalshop.com/*' => Http::response(['code' => 0, 'data' => ['shops' => []]]),
        ]);

        $adapter = app(TikTokShopAdapter::class);
        $adapter->testConnection($channel);
        $adapter->testConnection($channel->refresh());

        $this->assertDatabaseHas('system_alerts', [
            'code' => 'tiktok.token_refresh_failed',
            'status' => SystemAlert::STATUS_OPEN,
        ]);
        $this->assertSame(1, SyncLog::query()
            ->where('topic', 'channel.token_refresh')
            ->where('status', 'failed')
            ->count());
        Http::assertSentCount(3);
    }

    public function test_token_with_more_than_a_day_left_is_not_refreshed(): void
    {
        $channel = $this->tiktokChannel(now()->addDays(3));

        Http::fake([
            'https://open-api.tiktokglobalshop.com/*' => Http::response(['code' => 0, 'data' => ['shops' => []]]),
        ]);

        app(TikTokShopAdapter::class)->testConnection($channel);

        Http::assertNotSent(fn (Request $req): bool => str_contains($req->url(), '/token/refresh'));
        $this->assertSame('tts_access_lama', $channel->refresh()->access_token);
    }
}
