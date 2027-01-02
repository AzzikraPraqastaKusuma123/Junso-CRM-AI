<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\ContentPlannerItem;
use App\Models\ContentPlannerVideo;
use App\Models\CrmSetting;
use App\Models\SocialPost;
use App\Models\SyncLog;
use App\Services\OmnichannelSyncService;
use App\Services\Social\MetaConnectionService;
use App\Services\Social\SocialPublishService;
use App\Support\LocalConnectGuard;
use App\Support\PlatformCallGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EnterpriseHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow(Carbon::parse('2027-01-01 03:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_server_lokal_menolak_panggilan_ke_akun_perusahaan_tapi_tidak_ke_layanan_lain(): void
    {
        config(['services.platform_guard.enabled' => true]);
        Http::fake(['*' => Http::response(['ok' => true])]);

        foreach ([
            'https://graph.facebook.com/v21.0/me',
            'https://graph.threads.net/v1.0/me',
            'https://auth.tiktok-shops.com/api/v2/token/refresh',
            'https://partner.shopeemobile.com/api/v2/auth/access_token/get',
            'https://solo.wablas.com/api/send-message',
            'https://junso.id/api/bridge/orders',
        ] as $url) {
            try {
                Http::get($url);
                $this->fail("Panggilan ke {$url} seharusnya ditolak.");
            } catch (ConnectionException $e) {
                $this->assertStringContainsString('Server lokal tidak memanggil akun perusahaan', $e->getMessage());
            }
        }

        $this->assertTrue(Http::get('https://generativelanguage.googleapis.com/v1beta/models')->successful());
        $this->assertTrue(Http::get('https://junso.id/storage/produk.jpg')->successful());
        $this->assertTrue(Http::get('https://www.googleapis.com/youtube/v3/videos')->successful());
    }

    public function test_panggilan_yang_ditolak_pengaman_tidak_dicoba_ulang(): void
    {
        config(['services.platform_guard.enabled' => true]);
        Http::fake(['*' => Http::response(['ok' => true])]);

        $start = microtime(true);
        try {
            Http::retry(2, 1000, fn (\Throwable $e): bool => PlatformCallGuard::shouldRetry($e), throw: false)
                ->get('https://open-api.tiktokglobalshop.com/analytics/202509/shop/performance');
            $this->fail('Panggilan seharusnya ditolak.');
        } catch (ConnectionException $e) {
            $this->assertStringContainsString('Server lokal tidak memanggil akun perusahaan', $e->getMessage());
        }

        $this->assertLessThan(0.9, microtime(true) - $start, 'Penolakan pengaman tidak boleh menunggu jeda coba ulang.');
        $this->assertTrue(PlatformCallGuard::shouldRetry(new ConnectionException('cURL error 28: timeout')));
        $this->assertFalse(PlatformCallGuard::shouldRetry(new \RuntimeException('bukan koneksi')));
    }

    public function test_pengaman_mati_di_hosting_dan_pengujian(): void
    {
        config(['services.platform_guard.enabled' => false]);
        Http::fake(['graph.facebook.com/*' => Http::response(['id' => 'me'])]);

        $this->assertSame('me', Http::get('https://graph.facebook.com/v21.0/me')->json('id'));
        $this->assertFalse(PlatformCallGuard::blocks('graph.facebook.com'));
    }

    public function test_sambung_meta_dari_lokal_ditolak_walau_dikonfirmasi_saat_pengaman_aktif(): void
    {
        config(['services.platform_guard.enabled' => true]);
        $request = Request::create('/settings/meta/connect', 'GET', ['confirm_local' => 1]);

        $this->assertTrue(LocalConnectGuard::blocks($request));
        $this->assertStringContainsString('CRM_BLOCK_PLATFORM_API=false', LocalConnectGuard::message('Meta'));
    }

    public function test_sinkron_dan_perbarui_token_tidak_jalan_di_server_lokal(): void
    {
        config(['services.platform_guard.enabled' => true]);
        Http::fake();

        Artisan::call('crm:sync-all');
        Artisan::call('crm:refresh-marketplace-tokens');

        Http::assertNothingSent();
        $this->assertSame(0, SyncLog::query()->count());
    }

    private function connectMeta(): void
    {
        CrmSetting::set('meta_connection', Crypt::encryptString((string) json_encode([
            'user_token' => 'user-token',
            'pages' => [['id' => 'page1', 'name' => 'Junso', 'token' => 'page-token', 'ig_id' => 'ig1', 'ig_username' => 'junso']],
            'selected_page_id' => 'page1',
        ])));
    }

    private function socialPost(string $platform, int $minutesFromNow): SocialPost
    {
        $item = ContentPlannerItem::query()->create([
            'title' => 'Konten '.$platform.$minutesFromNow,
            'post_date' => '2027-01-01',
            'platforms' => ['INSTAGRAM'],
            'content_type' => 'REEL',
            'caption' => 'Caption',
            'approval_status' => 'APPROVED',
            'status' => 'SCHEDULED',
        ]);
        $path = "social-videos/{$item->id}/video.mp4";
        Storage::disk('local')->put($path, str_repeat('v', 2048));
        ContentPlannerVideo::query()->create([
            'content_planner_item_id' => $item->id,
            'path' => $path,
            'original_name' => 'video.mp4',
            'mime' => 'video/mp4',
            'size' => 2048,
            'duration_seconds' => 30,
        ]);

        return SocialPost::query()->create([
            'content_planner_item_id' => $item->id,
            'platform' => $platform,
            'scheduled_at' => now()->addMinutes($minutesFromNow),
            'caption' => 'Caption',
            'status' => SocialPost::SCHEDULED,
        ]);
    }

    public function test_posting_ditahan_saat_meta_bermasalah_lalu_jalan_lagi_setelah_pulih(): void
    {
        $this->connectMeta();
        app(MetaConnectionService::class)->markProblem('[Meta 200/5258005] API access blocked.');
        Http::fake(['*' => Http::response(['id' => 'x', 'status_code' => 'IN_PROGRESS'])]);

        $fresh = $this->socialPost(SocialPost::INSTAGRAM, -5);
        $stale = $this->socialPost(SocialPost::FACEBOOK, -(SocialPublishService::HOLD_MAX_HOURS * 60 + 5));

        $stats = app(SocialPublishService::class)->run();

        $this->assertSame(1, $stats['held']);
        $this->assertSame(0, $stats['started']);
        $fresh->refresh();
        $this->assertSame(SocialPost::SCHEDULED, $fresh->status);
        $this->assertStringStartsWith('Ditahan sampai sambungan', (string) $fresh->last_error);
        $this->assertStringContainsString('Solusi:', (string) $fresh->last_error);
        $this->assertSame(SocialPost::FAILED, $stale->refresh()->status);
        $this->assertStringContainsString('tidak tayang basi', (string) $stale->last_error);
        Http::assertNothingSent();

        $this->connectMeta();
        app(SocialPublishService::class)->run();

        $fresh->refresh();
        $this->assertNotSame(SocialPost::SCHEDULED, $fresh->status);
        $this->assertStringStartsNotWith('Ditahan', (string) $fresh->last_error);
    }

    public function test_sinkron_pesanan_tiktok_penuh_sekali_sehari_lalu_hanya_yang_berubah(): void
    {
        $sync = app(OmnichannelSyncService::class);
        $channel = Channel::query()->create([
            'code' => ChannelCode::TikTok->value,
            'name' => 'TikTok Shop',
            'is_active' => true,
        ]);

        $this->assertNull($sync->ordersSince($channel), 'Belum pernah tarik penuh: harus penuh.');

        CrmSetting::set('orders_full_sync_at_'.$channel->id, now()->subHours(2)->toIso8601String());
        SyncLog::query()->create([
            'channel_id' => $channel->id, 'direction' => 'inbound', 'topic' => 'orders.sync',
            'status' => 'success', 'message' => 'ok', 'payload' => [], 'created_at' => now()->subMinutes(5),
        ]);

        $since = $sync->ordersSince($channel);
        $this->assertNotNull($since);
        $this->assertTrue($since->equalTo(now()->subMinutes(5 + OmnichannelSyncService::ORDER_SYNC_OVERLAP_MINUTES)));

        CrmSetting::set('orders_full_sync_at_'.$channel->id, now()->subHours(OmnichannelSyncService::FULL_ORDER_SYNC_HOURS + 1)->toIso8601String());
        $this->assertNull($sync->ordersSince($channel), 'Lewat 24 jam: tarik penuh lagi.');

        $shopee = Channel::query()->create(['code' => ChannelCode::Shopee->value, 'name' => 'Shopee', 'is_active' => true]);
        $this->assertNull($sync->ordersSince($shopee), 'Shopee tetap memakai jendela 14 hari bawaannya.');
    }
}
