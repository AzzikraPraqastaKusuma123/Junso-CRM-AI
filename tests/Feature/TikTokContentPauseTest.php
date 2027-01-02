<?php

namespace Tests\Feature;

use App\Models\CrmSetting;
use App\Services\ApiConnectionMonitorService;
use App\Services\TikTokContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Bila TikTok menolak Client Key atau Secret, sinkron otomatis harus berhenti mencoba
 * sampai Administrator mengganti kunci atau menyambung ulang, bukan mengulang tiap 5 menit.
 */
class TikTokContentPauseTest extends TestCase
{
    use RefreshDatabase;

    private function seedExpiredTokens(): void
    {
        CrmSetting::set('tiktok_content_client_key', 'awkeyuji123');
        CrmSetting::set('tiktok_content_client_secret', 'secretuji');
        CrmSetting::set('tiktok_content_tokens', Crypt::encryptString((string) json_encode([
            'access_token' => 'lama',
            'refresh_token' => 'rt-lama',
            'open_id' => 'o1',
            'scope' => 'video.list',
            'expires_at' => now()->subDay()->toIso8601String(),
            'refresh_expires_at' => now()->addMonths(5)->toIso8601String(),
        ])));
    }

    public function test_kunci_salah_menjeda_sinkron_otomatis(): void
    {
        $this->seedExpiredTokens();
        Http::fake([
            TikTokContentService::TOKEN_URL => Http::response(['error' => 'invalid_client', 'error_description' => 'Client key or secret is incorrect.'], 400),
            '*' => Http::response(['data' => ['videos' => [], 'has_more' => false]]),
        ]);
        $service = app(TikTokContentService::class);

        $first = $service->sync();
        $this->assertFalse($first['ok']);
        $this->assertTrue($service->needsReconnect());

        $second = $service->sync();
        $this->assertFalse($second['ok']);
        $this->assertStringContainsString('dijeda', $second['message']);
        Http::assertSentCount(1);

        // Pemantau koneksi tidak boleh lagi menampilkan Terhubung.
        $item = collect(app(ApiConnectionMonitorService::class)->snapshot()['items'])->firstWhere('key', 'tiktok_content');
        $this->assertFalse($item['connected']);
        $this->assertSame('Kunci Ditolak', $item['status_label']);
    }
}
