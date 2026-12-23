<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\CrmSetting;
use App\Models\OmnichannelOrder;
use App\Models\SyncLog;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\CrmSettingsService;
use App\Services\OmnichannelSyncService;
use App\Services\SystemDiagnosticsService;
use App\Services\TikTokContentService;
use App\Services\TikTokFinanceSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class PlatformApiResilienceTest extends TestCase
{
    use RefreshDatabase;

    public function test_tiktok_safe_get_retries_transient_internal_error_36009003(): void
    {
        Sleep::fake();

        app(CrmSettingsService::class)->update([
            'tiktok_app_key' => 'tt_key',
            'tiktok_app_secret' => 'tt_secret',
        ]);

        $channel = Channel::query()->create([
            'code' => ChannelCode::TikTok->value,
            'name' => 'TikTok Shop',
            'mode' => 'live',
            'is_active' => true,
            'external_shop_id' => '749001',
            'access_token' => 'tok_live',
            'token_expires_at' => now()->addDays(5),
            'credentials' => ['shop_cipher' => 'CIPHER_1'],
        ]);

        $calls = 0;
        Http::fake(function (Request $req) use (&$calls) {
            $calls++;

            return $calls === 1
                ? Http::response(['code' => 36009003, 'message' => 'Internal error. Please try again.'], 200)
                : Http::response(['code' => 0, 'data' => [
                    'shops' => [['id' => '749001', 'cipher' => 'CIPHER_1', 'name' => 'JUNSO STORE']],
                ]], 200);
        });

        $res = app(TikTokShopAdapter::class)->testConnection($channel);

        $this->assertTrue($res['ok']);
        $this->assertSame(2, $calls);
        Sleep::assertSleptTimes(1);
    }

    public function test_tiktok_finance_does_not_misclassify_expired_token_105002_as_missing_scope(): void
    {
        app(CrmSettingsService::class)->update([
            'tiktok_app_key' => 'tt_key',
            'tiktok_app_secret' => 'tt_secret',
        ]);

        $channel = Channel::query()->create([
            'code' => ChannelCode::TikTok->value,
            'name' => 'TikTok Shop',
            'mode' => 'live',
            'is_active' => true,
            'external_shop_id' => '749001',
            'access_token' => 'tok_expired',
            'refresh_token' => '',
            'token_expires_at' => now()->addDays(2),
            'credentials' => ['shop_cipher' => 'CIPHER_1'],
        ]);

        OmnichannelOrder::query()->create([
            'channel_id' => $channel->id,
            'external_order_id' => 'ORD-EXP-1',
            'order_number' => 'TT-EXP-1',
            'buyer_name' => 'Pembeli Uji',
            'status_unified' => 'completed',
            'status_raw' => 'COMPLETED',
            'gross_amount' => 150000,
            'net_payout' => 150000,
            'ordered_at' => now()->subDay(),
            'fee_source' => 'pending',
        ]);

        Http::fake([
            '*finance/*' => Http::response([
                'code' => 105002,
                'message' => "Expired credentials. The 'access_token' has expired.",
            ]),
        ]);

        $res = app(TikTokFinanceSyncService::class)->sync();

        $this->assertFalse($res['ok']);
        $this->assertStringNotContainsString('membutuhkan izin scope "seller.finance.info"', $res['message']);
    }

    public function test_tiktok_content_video_list_retries_transient_internal_error(): void
    {
        Sleep::fake();

        app(CrmSettingsService::class)->update([
            'tiktok_content_client_key' => 'tt_client',
            'tiktok_content_client_secret' => 'tt_client_secret',
        ]);

        CrmSetting::set('tiktok_content_tokens', Crypt::encryptString(json_encode([
            'access_token' => 'tok_content',
            'refresh_token' => 'ref_content',
            'expires_at' => now()->addHours(12)->timestamp,
        ], JSON_THROW_ON_ERROR)));

        $calls = 0;
        Http::fake(function (Request $req) use (&$calls) {
            if (str_contains($req->url(), '/video/list/')) {
                $calls++;
                if ($calls === 1) {
                    return Http::response([
                        'data' => [],
                        'error' => ['code' => 'internal_error', 'message' => 'Something went wrong. Please try again later.'],
                    ]);
                }

                return Http::response([
                    'data' => ['videos' => [], 'has_more' => false],
                    'error' => ['code' => 'ok', 'message' => ''],
                ]);
            }

            return Http::response(['data' => [], 'error' => ['code' => 'ok', 'message' => '']]);
        });

        $res = app(TikTokContentService::class)->sync();

        $this->assertTrue($res['ok']);
        $this->assertSame(2, $calls);
        Sleep::assertSleptTimes(1);
    }

    public function test_shopee_call_auto_refreshes_token_when_api_returns_error_auth(): void
    {
        app(CrmSettingsService::class)->update([
            'shopee_partner_id' => '123456',
            'shopee_partner_key' => 'shopee_secret_key',
        ]);

        $channel = Channel::query()->create([
            'code' => ChannelCode::Shopee->value,
            'name' => 'Shopee',
            'mode' => 'live',
            'is_active' => true,
            'external_shop_id' => '987654',
            'access_token' => 'sp_old_tok',
            'refresh_token' => 'sp_refresh_valid',
            'token_expires_at' => now()->addHours(3),
        ]);

        $infoCalls = 0;
        Http::fake(function (Request $req) use (&$infoCalls) {
            if (str_contains($req->url(), '/api/v2/auth/access_token/get')) {
                return Http::response([
                    'access_token' => 'sp_new_tok',
                    'refresh_token' => 'sp_refresh_next',
                    'expire_in' => 14400,
                ]);
            }

            if (str_contains($req->url(), '/api/v2/shop/get_shop_info')) {
                $infoCalls++;

                return $infoCalls === 1
                    ? Http::response(['error' => 'error_auth', 'message' => 'Invalid access_token.'])
                    : Http::response(['error' => '', 'shop_name' => 'Junso Official Shopee']);
            }

            return Http::response(['error' => '']);
        });

        $res = app(ShopeeAdapter::class)->testConnection($channel);

        $this->assertTrue($res['ok']);
        $this->assertSame(2, $infoCalls);
        $this->assertSame('sp_new_tok', $channel->refresh()->access_token);
    }

    public function test_web_bridge_webhook_handles_ping_test_cleanly(): void
    {
        $res = app(OmnichannelSyncService::class)->handleWebBridgeWebhook('ping.test', ['event' => 'ping.test']);

        $this->assertTrue($res['handled']);
        $this->assertDatabaseHas('sync_logs', [
            'topic' => 'webhook.ping.test',
            'status' => 'success',
        ]);
    }

    public function test_system_diagnostics_covers_all_12_platform_and_system_checks(): void
    {
        Http::fake();

        $report = app(SystemDiagnosticsService::class)->runAll();

        $this->assertSame(12, $report['summary']['total']);
        $keys = array_column($report['checks'], 'key');
        foreach (['database', 'scheduler', 'web_junso', 'tiktok', 'tiktok_content', 'shopee', 'shopee_media', 'meta', 'threads', 'accurate', 'ai', 'alerts'] as $expectedKey) {
            $this->assertContains($expectedKey, $keys);
        }
    }
}
