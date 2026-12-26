<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\CrmSetting;
use App\Models\SyncLog;
use App\Services\ApiConnectionMonitorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

/**
 * Pemeriksa koneksi: kunci lengkap belum tentu jalan. Sinkron yang gagal terus
 * ditandai "Sinkron Gagal", gangguan sesaat tidak, dan integrasi tambahan ikut tampil.
 */
class ApiConnectionSyncHealthTest extends TestCase
{
    use RefreshDatabase;

    private function tiktokShop(): Channel
    {
        CrmSetting::set('tiktok_app_key', 'tt_key');
        CrmSetting::set('tiktok_app_secret', 'tt_secret');

        return Channel::query()->create([
            'code' => ChannelCode::TikTok->value,
            'name' => 'TikTok Shop',
            'external_shop_id' => '7495111',
            'access_token' => 'tt_tok',
            'token_expires_at' => now()->addDays(5),
            'mode' => 'live',
            'is_active' => true,
        ]);
    }

    private function log(?int $channelId, string $topic, string $status, int $minutesAgo, string $message = 'x'): void
    {
        $log = SyncLog::query()->create([
            'channel_id' => $channelId,
            'direction' => 'inbound',
            'topic' => $topic,
            'status' => $status,
            'message' => $message,
        ]);
        $log->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();
    }

    private function item(array $snap, string $key): array
    {
        return collect($snap['items'])->firstWhere('key', $key);
    }

    public function test_toko_yang_sinkronnya_gagal_terus_ditandai_sinkron_gagal(): void
    {
        $ch = $this->tiktokShop();
        $this->log($ch->id, 'orders.sync', 'success', 600);
        foreach ([300, 200, 100, 10] as $ago) {
            $this->log($ch->id, 'orders.sync', 'failed', $ago, 'Token ditolak: abcdefghijklmnopqrstuvwxyz0123456789');
        }

        $snap = app(ApiConnectionMonitorService::class)->snapshot();
        $item = $this->item($snap, 'tiktok_shop');

        $this->assertSame('sync_error', $item['status']);
        $this->assertFalse($item['connected']);
        $this->assertContains('TikTok Shop', $snap['disconnected_names']);
        $this->assertStringContainsString('gagal terus: 4 kali', $item['detail']);
        // Deretan karakter panjang seperti token disamarkan.
        $this->assertStringNotContainsString('abcdefghijklmnopqrstuvwxyz0123456789', $item['detail']);
    }

    public function test_gangguan_sesaat_yang_sudah_pulih_tidak_ditandai(): void
    {
        $ch = $this->tiktokShop();
        foreach ([120, 110, 100] as $ago) {
            $this->log($ch->id, 'products.sync', 'failed', $ago);
        }
        $this->log($ch->id, 'products.sync', 'success', 5);

        $snap = app(ApiConnectionMonitorService::class)->snapshot();

        $this->assertSame('connected', $this->item($snap, 'tiktok_shop')['status']);
    }

    public function test_gagal_beberapa_menit_setelah_sukses_dianggap_gangguan_sesaat(): void
    {
        $ch = $this->tiktokShop();
        $this->log($ch->id, 'analytics.sync', 'success', 60);
        foreach ([50, 40, 30] as $ago) {
            $this->log($ch->id, 'analytics.sync', 'failed', $ago);
        }

        $this->assertSame('connected', $this->item(app(ApiConnectionMonitorService::class)->snapshot(), 'tiktok_shop')['status']);
    }

    public function test_kegagalan_konten_tiktok_dicatat_di_konten_bukan_di_toko(): void
    {
        $ch = $this->tiktokShop();
        CrmSetting::set('tiktok_content_client_key', 'k');
        CrmSetting::set('tiktok_content_client_secret', 's');
        CrmSetting::set('tiktok_content_tokens', Crypt::encryptString(json_encode(['refresh_token' => 'r'])));
        foreach ([200, 100, 20] as $ago) {
            $this->log($ch->id, 'tiktok_content.sync', 'failed', $ago, 'Refresh token is invalid or expired');
        }

        $snap = app(ApiConnectionMonitorService::class)->snapshot();

        $this->assertSame('connected', $this->item($snap, 'tiktok_shop')['status']);
        $content = $this->item($snap, 'tiktok_content');
        $this->assertSame('sync_error', $content['status']);
        $this->assertSame('Sambungkan Ulang', $content['action_label']);
    }

    public function test_topik_pengisian_riwayat_dan_webhook_diabaikan(): void
    {
        $ch = $this->tiktokShop();
        foreach ([200, 100, 20] as $ago) {
            $this->log($ch->id, 'analytics.official_history', 'failed', $ago);
            $this->log($ch->id, 'webhook.tiktok.order', 'failed', $ago);
        }

        $this->assertSame('connected', $this->item(app(ApiConnectionMonitorService::class)->snapshot(), 'tiktok_shop')['status']);
    }

    public function test_integrasi_tambahan_tampil_tanpa_memengaruhi_hitungan_utama(): void
    {
        CrmSetting::set('tiktok_ads_advertiser_id', '123');
        CrmSetting::set('tiktok_ads_access_token', 'tok');

        $snap = app(ApiConnectionMonitorService::class)->snapshot();

        $this->assertSame(8, $snap['total']);
        $keys = array_column($snap['optional_items'], 'key');
        foreach (['threads', 'meta_ads', 'meta_capi', 'tiktok_ads', 'tiktok_warehouse', 'shopee_warehouse', 'accurate', 'wa_gateway', 'telegram'] as $k) {
            $this->assertContains($k, $keys);
        }
        $ads = collect($snap['optional_items'])->firstWhere('key', 'tiktok_ads');
        $this->assertTrue($ads['connected']);
        $this->assertNotContains('TikTok Ads', $snap['disconnected_names']);
    }

    protected function tearDown(): void
    {
        Cache::flush();
        parent::tearDown();
    }
}
