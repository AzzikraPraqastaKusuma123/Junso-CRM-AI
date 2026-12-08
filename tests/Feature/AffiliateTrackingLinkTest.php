<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UserRole;
use App\Models\AffiliateForm;
use App\Models\AffiliateSubmission;
use App\Models\AffiliateTrackingLink;
use App\Models\Channel;
use App\Models\ContentPost;
use App\Models\CrmSetting;
use App\Models\LiveSession;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\OmnichannelOrderItem;
use App\Models\User;
use App\Services\AffiliateFormService;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\OmnichannelSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AffiliateTrackingLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_creates_tracking_link_and_public_clicks_are_tracked_realtime_with_rbac(): void
    {
        $owner = User::query()->create([
            'name' => 'Owner Junso',
            'email' => 'owner-link@junso.id',
            'role' => UserRole::Owner,
            'password' => 'Owner1234',
        ]);
        $staff = User::query()->create([
            'name' => 'Staf Affiliate',
            'email' => 'staf-link@junso.id',
            'role' => UserRole::Karyawan,
            'password' => 'Staff1234',
        ]);

        $form = AffiliateForm::query()->create([
            'slug' => 'affiliate-junso',
            'title' => 'Form Affiliate JUNSO',
            'is_active' => true,
            'fields' => [],
        ]);
        $member = AffiliateSubmission::query()->create([
            'affiliate_form_id' => $form->id,
            'full_name' => 'Rina Style',
            'whatsapp' => '081234567890',
            'whatsapp_normalized' => '6281234567890',
            'tiktok_username' => '@rina_style',
            'status' => 'aktif',
            'submitted_at' => now(),
        ]);

        // Karyawan tidak boleh membuat tracking link (khusus Owner & Administrator)
        $this->actingAs($staff)->post('/affiliates/tracking-links', [
            'title' => 'Tidak Boleh',
            'channel' => 'web_junso',
            'destination_url' => 'https://junso.id/promo',
        ])->assertForbidden();

        // Owner membuat tracking link untuk Rina
        $this->actingAs($owner)->post('/affiliates/tracking-links', [
            'affiliate_submission_id' => $member->id,
            'title' => 'Promo Running Rina',
            'channel' => 'web_junso',
            'destination_url' => 'https://junso.id/sepatu-running',
            'code' => 'rina-run',
            'utm_campaign' => 'desember',
        ])->assertRedirect();

        $link = AffiliateTrackingLink::query()->where('code', 'rina-run')->firstOrFail();
        $this->assertSame('@rina_style', $link->creator_username);
        $this->assertSame(0, $link->clicks_total);

        // Publik (tanpa login, bahkan jika sebelumnya membuka form publik) klik /t/rina-run
        $res1 = $this->withServerVariables(['REMOTE_ADDR' => '103.10.10.1'])
            ->get('/t/rina-run');
        $res1->assertStatus(302);
        $location = (string) $res1->headers->get('Location');
        $this->assertStringContainsString('https://junso.id/sepatu-running', $location);
        $this->assertStringContainsString('aff=rina-run', $location);
        $this->assertStringContainsString('utm_campaign=desember', $location);

        // Klik ke-2 dari IP sama -> clicks_total = 2, unique_clicks tetap 1
        $this->withServerVariables(['REMOTE_ADDR' => '103.10.10.1'])
            ->get('/t/rina-run')
            ->assertStatus(302);

        // Klik ke-3 dari IP berbeda -> clicks_total = 3, unique_clicks = 2
        $this->withServerVariables(['REMOTE_ADDR' => '103.10.10.2'])
            ->get('/t/rina-run')
            ->assertStatus(302);

        $link->refresh();
        $this->assertSame(3, $link->clicks_total);
        $this->assertSame(2, $link->unique_clicks);
        $this->assertNotNull($link->last_clicked_at);

        // Karyawan dapat melihat statistik klik live & link WA lewat /affiliates/live
        $this->actingAs($staff)
            ->getJson('/affiliates/live')
            ->assertOk()
            ->assertJsonPath('trackingLinks.summary.total_links', 1)
            ->assertJsonPath('trackingLinks.summary.total_clicks', 3)
            ->assertJsonPath('trackingLinks.summary.unique_clicks', 2)
            ->assertJsonPath('trackingLinks.links.0.code', 'rina-run');

        // Toggle nonaktif -> /t/rina-run mengembalikan 404
        $this->actingAs($owner)->patch("/affiliates/tracking-links/{$link->id}/toggle")->assertRedirect();
        $this->get('/t/rina-run')->assertNotFound();

        // Karyawan dilarang menghapus
        $this->actingAs($staff)->delete("/affiliates/tracking-links/{$link->id}")->assertForbidden();

        // Owner menghapus tracking link
        $this->actingAs($owner)->delete("/affiliates/tracking-links/{$link->id}")->assertRedirect();
        $this->assertDatabaseMissing('affiliate_tracking_links', ['id' => $link->id]);
    }

    public function test_tiktok_tracking_link_api_attaches_official_share_link_and_handles_scope_missing(): void
    {
        $owner = User::query()->create([
            'name' => 'Owner API',
            'email' => 'owner-ttlink@junso.id',
            'role' => UserRole::Owner,
            'password' => 'Owner1234',
        ]);

        CrmSetting::set('tiktok_app_key', 'k_test');
        CrmSetting::set('tiktok_app_secret', 's_test');
        CrmSetting::set('tiktok_env', 'production');

        Channel::query()->create([
            'code' => ChannelCode::TikTok,
            'name' => 'TikTok Shop',
            'is_active' => true,
            'mode' => 'live',
            'external_shop_id' => 'SHOP_123',
            'access_token' => 'tok_live',
            'refresh_token' => 'ref_live',
            'token_expires_at' => now()->addDays(5),
            'credentials' => ['shop_cipher' => 'CIPHER_ABC'],
        ]);

        // 1) Kasus sukses: endpoint resmi Generate Target Collaboration Link mengembalikan link undangan
        $inviteLink = 'https://affiliate-id.tokopedia.com/api/v1/oec/affiliate/seller/invitation_group/share/long_url/AJBNfIPZXGcc';
        Http::fake([
            'https://open-api.tiktokglobalshop.com/affiliate_seller/202509/target_collaboration/7300111222333/link*' => Http::response([
                'code' => 0,
                'data' => ['link' => $inviteLink],
            ], 200),
        ]);

        $this->actingAs($owner)->post('/affiliates/tracking-links', [
            'title' => 'Promo TikTok Resmi',
            'channel' => 'tiktok',
            'code' => 'tt-resmi',
            'tiktok_material_id' => '172999888777',
            'tiktok_collaboration_id' => '7300111222333',
            'generate_tiktok_link' => true,
        ])->assertRedirect();

        $official = AffiliateTrackingLink::query()->where('code', 'tt-resmi')->firstOrFail();
        $this->assertSame($inviteLink, $official->tiktok_share_link);
        $this->assertSame('synced', $official->tiktok_link_status);
        $this->assertSame('7300111222333', $official->tiktok_material_id);
        Http::assertSent(fn (Request $r): bool => $r->method() === 'POST'
            && str_contains($r->url(), '/affiliate_seller/202509/target_collaboration/7300111222333/link'));

        // Redirect /t/tt-resmi langsung mengarah ke link resmi TikTok tanpa merusak query
        $this->get('/t/tt-resmi')->assertRedirect($inviteLink);

        // Tanpa ID Target Collaboration: tidak memanggil API palsu, catatan jujur, link JUNSO tetap aktif.
        $this->actingAs($owner)->post('/affiliates/tracking-links', [
            'title' => 'Promo Tanpa Kolaborasi',
            'channel' => 'tiktok',
            'code' => 'tt-tanpa',
            'tiktok_material_id' => '172999888777',
            'generate_tiktok_link' => true,
        ])->assertRedirect();
        $noCollab = AffiliateTrackingLink::query()->where('code', 'tt-tanpa')->firstOrFail();
        $this->assertNull($noCollab->tiktok_share_link);
        $this->assertSame('missing_product', $noCollab->tiktok_link_status);
        $this->assertStringContainsString('Target Collaboration', (string) $noCollab->tiktok_link_note);
        $this->get('/t/tt-tanpa')->assertRedirect('https://shop.tiktok.com/view/product/172999888777');
    }

    public function test_tiktok_tracking_link_api_handles_scope_missing_while_keeping_junso_link_active(): void
    {
        $owner = User::query()->create([
            'name' => 'Owner Scope Missing',
            'email' => 'owner-ttscope@junso.id',
            'role' => UserRole::Owner,
            'password' => 'Owner1234',
        ]);

        CrmSetting::set('tiktok_app_key', 'k_test');
        CrmSetting::set('tiktok_app_secret', 's_test');
        CrmSetting::set('tiktok_env', 'production');

        Channel::query()->create([
            'code' => ChannelCode::TikTok,
            'name' => 'TikTok Shop',
            'is_active' => true,
            'mode' => 'live',
            'external_shop_id' => 'SHOP_123',
            'access_token' => 'tok_live',
            'refresh_token' => 'ref_live',
            'token_expires_at' => now()->addDays(5),
            'credentials' => ['shop_cipher' => 'CIPHER_ABC'],
        ]);

        // Kasus scope belum aktif: link pelacak JUNSO tetap dibuat & aktif penuh, dengan catatan jujur
        Http::fake([
            'https://open-api.tiktokglobalshop.com/*' => Http::response([
                'code' => 105002,
                'message' => 'scope permission not authorized',
            ], 200),
        ]);

        $this->actingAs($owner)->post('/affiliates/tracking-links', [
            'title' => 'Promo TikTok Fallback',
            'channel' => 'tiktok',
            'code' => 'tt-fallback',
            'destination_url' => 'https://shop.tiktok.com/view/product/172999888777',
            'tiktok_material_id' => '172999888777',
            'tiktok_collaboration_id' => '7300111222333',
            'generate_tiktok_link' => true,
        ])->assertRedirect();

        $fallback = AffiliateTrackingLink::query()->where('code', 'tt-fallback')->firstOrFail();
        $this->assertNull($fallback->tiktok_share_link);
        $this->assertSame('scope_missing', $fallback->tiktok_link_status);
        $this->assertStringContainsString('Affiliate Seller', (string) $fallback->tiktok_link_note);
        $this->assertStringContainsString('105002', (string) $fallback->tiktok_link_note);
        $this->get('/t/tt-fallback')
            ->assertRedirect('https://shop.tiktok.com/view/product/172999888777');
    }

    public function test_lookup_creator_returns_followers_views_and_owner_only_gmv_and_clamps_analytics_range(): void
    {
        $owner = User::query()->create([
            'name' => 'Owner Lookup',
            'email' => 'owner-lookup@junso.id',
            'role' => UserRole::Owner,
            'password' => 'Owner1234',
        ]);
        $admin = User::query()->create([
            'name' => 'Admin Lookup',
            'email' => 'admin-lookup@junso.id',
            'role' => UserRole::Administrator,
            'password' => 'Admin1234',
        ]);
        $staff = User::query()->create([
            'name' => 'Staff Lookup',
            'email' => 'staff-lookup@junso.id',
            'role' => UserRole::Karyawan,
            'password' => 'Staff1234',
        ]);

        CrmSetting::set('tiktok_app_key', 'k_test');
        CrmSetting::set('tiktok_app_secret', 's_test');
        CrmSetting::set('tiktok_env', 'production');

        $channel = Channel::query()->create([
            'code' => ChannelCode::TikTok,
            'name' => 'TikTok Shop',
            'is_active' => true,
            'mode' => 'live',
            'external_shop_id' => 'SHOP_123',
            'access_token' => 'tok_live',
            'refresh_token' => 'ref_live',
            'token_expires_at' => now()->addDays(5),
            'credentials' => ['shop_cipher' => 'CIPHER_ABC'],
        ]);

        Http::fake([
            'https://open-api.tiktokglobalshop.com/affiliate_seller/202508/marketplace_creators/search*' => Http::response([
                'code' => 0,
                'data' => [
                    'creators' => [
                        [
                            'username' => 'junsoofficial',
                            'nickname' => 'JUNSO Official',
                            'follower_count' => 15400,
                            'avg_ec_video_view_count' => 8200,
                            'avg_ec_live_uv' => 340,
                            'gmv' => ['amount' => '12500000'],
                            'creator_level' => 4,
                        ],
                    ],
                ],
            ], 200),
            'https://open-api.tiktokglobalshop.com/analytics/202605/shop_videos/performance*' => Http::response([
                'code' => 0,
                'data' => ['videos' => []],
            ], 200),
        ]);

        // Karyawan dilarang akses lookup-creator (Owner & Admin saja)
        $this->actingAs($staff)->postJson('/affiliates/lookup-creator', ['username' => '@junsoofficial'])->assertForbidden();

        // Owner melihat Followers, Avg Views, DAN GMV
        $this->actingAs($owner)
            ->postJson('/affiliates/lookup-creator', ['username' => '@junsoofficial'])
            ->assertOk()
            ->assertJsonPath('found', true)
            ->assertJsonPath('creator.followers', 15400)
            ->assertJsonPath('creator.avg_video_views', 8200)
            ->assertJsonPath('creator.avg_live_views', 340)
            ->assertJsonPath('creator.creator_gmv', 12500000);

        // Administrator melihat Followers & Avg Views, tapi GMV wajib NULL (strict RBAC!)
        $this->actingAs($admin)
            ->postJson('/affiliates/lookup-creator', ['username' => 'junsoofficial'])
            ->assertOk()
            ->assertJsonPath('found', true)
            ->assertJsonPath('creator.followers', 15400)
            ->assertJsonPath('creator.creator_gmv', null)
            ->assertJsonPath('creator.local_gmv', null);

        // Pastikan fetchVideoPerformance memotong rentang 60 hari menjadi <= 29 hari (tidak pernah kena 28001022)
        app(TikTokShopAdapter::class)->fetchVideoPerformance(
            $channel,
            now('Asia/Jakarta')->subDays(60),
            now('Asia/Jakarta')->addDay()
        );

        Http::assertSent(function (Request $req): bool {
            if (! str_contains($req->url(), '/analytics/202605/shop_videos/performance')) {
                return false;
            }
            parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);
            $diff = Carbon::parse($q['start_date_ge'])->diffInDays(Carbon::parse($q['end_date_lt']));

            return $diff <= 29;
        });
    }

    public function test_detected_tiktok_analytics_affiliate_creators_and_one_click_import_and_raw_scope_error(): void
    {
        $owner = User::query()->create([
            'name' => 'Owner Detected',
            'email' => 'owner-detected@junso.id',
            'role' => UserRole::Owner,
            'password' => 'Owner1234',
        ]);
        $staff = User::query()->create([
            'name' => 'Staff Detected',
            'email' => 'staff-detected@junso.id',
            'role' => UserRole::Karyawan,
            'password' => 'Staff1234',
        ]);

        CrmSetting::set('tiktok_app_key', 'k_test');
        CrmSetting::set('tiktok_app_secret', 's_test');
        CrmSetting::set('tiktok_env', 'production');

        $channel = Channel::query()->create([
            'code' => ChannelCode::TikTok,
            'name' => 'TikTok Shop',
            'shop_name' => 'JUNSO STORE',
            'is_active' => true,
            'mode' => 'live',
            'external_shop_id' => 'SHOP_123',
            'access_token' => 'tok_live',
            'refresh_token' => 'ref_live',
            'token_expires_at' => now()->addDays(5),
            'credentials' => ['shop_cipher' => 'CIPHER_ABC'],
        ]);

        // Video akun toko resmi (@junsoofficial) harus dikecualikan dari daftar kreator affiliate
        ContentPost::query()->create([
            'platform' => 'tiktok',
            'source' => 'api',
            'external_id' => '7700001',
            'title' => 'Video Resmi Toko',
            'url' => 'https://www.tiktok.com/@junsoofficial/video/7700001',
            'posted_at' => now()->subDays(2),
            'views' => 999,
            'likes' => 50,
            'gmv' => 500000,
        ]);

        // Video kreator affiliate asli (@engjoyyyy & @pmodsrezonsion)
        ContentPost::query()->create([
            'platform' => 'tiktok',
            'source' => 'api',
            'external_id' => '7700002',
            'title' => 'Review Sunscreen JUNSO',
            'url' => 'https://www.tiktok.com/@engjoyyyy/video/7700002',
            'posted_at' => now()->subDays(1),
            'views' => 450,
            'likes' => 30,
            'comments' => 3,
            'shares' => 1,
            'gmv' => 250000,
        ]);
        ContentPost::query()->create([
            'platform' => 'tiktok',
            'source' => 'api',
            'external_id' => '7700003',
            'title' => 'Face Wash Pria',
            'url' => 'https://www.tiktok.com/@pmodsrezonsion/video/7700003',
            'posted_at' => now()->subDays(3),
            'views' => 25,
            'likes' => 3,
            'gmv' => 0,
        ]);

        // Owner melihat 2 kreator affiliate terdeteksi + GMV
        $this->actingAs($owner)
            ->getJson('/affiliates/live')
            ->assertOk()
            ->assertJsonPath('tiktokStatus.analytics_connected', true)
            ->assertJsonPath('tiktokStatus.analytics_creators_count', 2)
            ->assertJsonPath('tiktokStatus.analytics_videos_count', 2)
            ->assertJsonPath('tiktokPerformance.totals.analytics_creators_count', 2)
            ->assertJsonPath('tiktokPerformance.totals.analytics_views_total', 475)
            ->assertJsonPath('tiktokPerformance.analytics_creators.0.handle', '@engjoyyyy')
            ->assertJsonPath('tiktokPerformance.analytics_creators.0.gmv', 250000);

        // Karyawan melihat kreator & views, tapi GMV wajib NULL (strict RBAC)
        $this->actingAs($staff)
            ->getJson('/affiliates/live')
            ->assertOk()
            ->assertJsonPath('tiktokPerformance.analytics_creators.0.handle', '@engjoyyyy')
            ->assertJsonPath('tiktokPerformance.analytics_creators.0.gmv', null);

        // Karyawan tidak boleh impor kreator
        $this->actingAs($staff)->post('/affiliates/import-creator', ['handle' => '@engjoyyyy'])->assertForbidden();
        $this->actingAs($staff)->post('/affiliates/import-all-detected')->assertForbidden();

        // Owner impor 1 kreator secara idempoten lalu impor semua sisanya
        $this->actingAs($owner)->post('/affiliates/import-creator', ['handle' => '@engjoyyyy'])->assertRedirect();
        $this->actingAs($owner)->post('/affiliates/import-creator', ['handle' => '@engjoyyyy'])->assertRedirect();
        $this->assertSame(1, AffiliateSubmission::query()->where('tiktok_username', '@engjoyyyy')->count());

        $this->actingAs($owner)->post('/affiliates/import-all-detected')->assertRedirect();
        $this->assertSame(2, AffiliateSubmission::query()->count());

        // Pastikan kode error mentah TikTok (105005) ikut tersimpan di hasil fetchAffiliateOrders
        Http::fake([
            'https://open-api.tiktokglobalshop.com/affiliate_seller/202410/orders/search*' => Http::response([
                'code' => 105005,
                'message' => 'access denied: missing seller.affiliate_collaboration.read scope',
            ], 200),
        ]);

        $errRes = app(TikTokShopAdapter::class)->fetchAffiliateOrders($channel, now()->subDays(7));
        $this->assertFalse($errRes['ok']);
        $this->assertTrue($errRes['scope_missing']);
        $this->assertSame(105005, $errRes['raw_code']);
        $this->assertStringContainsString('105005', $errRes['message']);
    }

    public function test_historical_tiktok_affiliate_backfill_fetches_older_videos_and_affiliate_lives(): void
    {
        $owner = User::query()->create([
            'name' => 'Owner History',
            'email' => 'owner-history@junso.id',
            'role' => UserRole::Owner,
            'password' => 'Owner1234',
        ]);

        CrmSetting::set('tiktok_app_key', 'k_test');
        CrmSetting::set('tiktok_app_secret', 's_test');
        CrmSetting::set('tiktok_env', 'production');

        $channel = Channel::query()->create([
            'code' => ChannelCode::TikTok,
            'name' => 'TikTok Shop',
            'shop_name' => 'JUNSO STORE',
            'is_active' => true,
            'mode' => 'live',
            'external_shop_id' => 'SHOP_123',
            'access_token' => 'tok_live',
            'refresh_token' => 'ref_live',
            'token_expires_at' => now()->addDays(5),
            'credentials' => ['shop_cipher' => 'CIPHER_ABC'],
        ]);

        Http::fake([
            'https://open-api.tiktokglobalshop.com/analytics/202605/shop_videos/performance*' => Http::response([
                'code' => 0,
                'data' => [
                    'videos' => [
                        [
                            'id' => '7799001',
                            'title' => 'Review Lama Bulan Lalu',
                            'username' => 'kreatorlama99',
                            'video_post_time' => now()->subDays(45)->timestamp,
                            'views' => 1200,
                            'likes' => 88,
                        ],
                    ],
                ],
            ], 200),
            'https://open-api.tiktokglobalshop.com/analytics/202509/shop_lives/performance*' => Http::response([
                'code' => 0,
                'data' => [
                    'live_stream_sessions' => [
                        [
                            'id' => '8899001',
                            'title' => 'LIVE Promo Junso',
                            'username' => 'hostaffiliatelive',
                            'start_time' => now()->subDays(40)->timestamp,
                            'end_time' => now()->subDays(40)->addHour()->timestamp,
                            'views' => 640,
                            'likes' => 45,
                        ],
                    ],
                ],
            ], 200),
        ]);

        $hist = app(OmnichannelSyncService::class)->syncTikTokAffiliateHistory($channel, 58);
        $this->assertSame(2, $hist['chunks_scanned']);
        $this->assertGreaterThanOrEqual(1, $hist['videos_synced']);
        $this->assertGreaterThanOrEqual(1, $hist['lives_synced']);

        Http::assertSent(fn (Request $req): bool => str_contains($req->url(), 'account_type=AFFILIATE_ACCOUNTS'));

        $livePayload = $this->actingAs($owner)->getJson('/affiliates/live')->assertOk()->json();
        $handles = array_column($livePayload['tiktokPerformance']['analytics_creators'], 'handle');
        $this->assertContains('@kreatorlama99', $handles);
        $this->assertContains('@hostaffiliatelive', $handles);
    }

    public function test_live_and_content_pages_strictly_show_only_official_junso_account_for_owner_and_karyawan(): void
    {
        $owner = User::query()->create([
            'name' => 'Owner Live',
            'email' => 'owner-live-sep@junso.id',
            'role' => UserRole::Owner,
            'password' => 'Owner1234',
        ]);
        $staff = User::query()->create([
            'name' => 'Karyawan Live',
            'email' => 'staff-live-sep@junso.id',
            'role' => UserRole::Karyawan,
            'password' => 'Staff1234',
        ]);

        // Konten resmi @junsoofficial
        ContentPost::query()->create([
            'platform' => 'tiktok',
            'source' => 'api',
            'account_type' => 'official',
            'external_id' => '77120001',
            'title' => 'Video Resmi JUNSO Cleanser',
            'url' => 'https://www.tiktok.com/@junsoofficial/video/77120001',
            'posted_at' => now()->subDays(2),
            'views' => 500,
            'likes' => 40,
        ]);

        // Konten kreator affiliate (TIDAK boleh muncul di /live atau /live/monitor)
        ContentPost::query()->create([
            'platform' => 'tiktok',
            'source' => 'api',
            'account_type' => 'affiliate',
            'external_id' => '77120002',
            'title' => 'Video Orang Lain Pmods',
            'url' => 'https://www.tiktok.com/@pmodsrezonsion/video/77120002',
            'posted_at' => now()->subDay(),
            'views' => 9999,
            'likes' => 500,
        ]);

        // LIVE resmi @junsoofficial
        LiveSession::query()->create([
            'platform' => 'tiktok',
            'source' => 'api',
            'account_type' => 'official',
            'external_id' => '99110001',
            'host_name' => 'junsoofficial',
            'title' => 'PRECISION SKINCARE FOR MEN',
            'live_url' => 'https://www.tiktok.com/@junsoofficial/live',
            'started_at' => now()->subDays(2),
            'ended_at' => now()->subDays(2)->addHour(),
            'is_live' => false,
            'views_total' => 250,
            'likes_count' => 1000,
        ]);

        // LIVE affiliate orang lain (TIDAK boleh muncul di /live atau /live/monitor)
        LiveSession::query()->create([
            'platform' => 'tiktok',
            'source' => 'api',
            'account_type' => 'affiliate',
            'external_id' => '99110002',
            'host_name' => 'titin_sugiyarti',
            'title' => 'Promo Glad 2 Glow Diskon Live',
            'live_url' => 'https://www.tiktok.com/@titin_sugiyarti/live',
            'started_at' => now()->subDay(),
            'ended_at' => now()->subDay()->addHour(),
            'is_live' => false,
            'views_total' => 888,
        ]);

        // Baik Owner maupun Karyawan di /live-monitor HANYA melihat akun resmi @junsoofficial
        foreach ([$owner, $staff] as $actor) {
            $mon = $this->actingAs($actor)->getJson('/live-monitor')->assertOk()->json();
            $this->assertSame('junsoofficial', $mon['latest_live']['host_name']);
            $this->assertSame('Video Resmi JUNSO Cleanser', $mon['latest_content']['title']);
            $recentHosts = array_column($mon['recent_sessions'], 'host_name');
            $this->assertContains('junsoofficial', $recentHosts);
            $this->assertNotContains('titin_sugiyarti', $recentHosts);

            // Halaman /live?tab=content hanya memuat 1 konten resmi (total views 500, bukan 10499)
            $this->actingAs($actor)
                ->get('/live?tab=content')
                ->assertOk()
                ->assertSee('Video Resmi JUNSO Cleanser')
                ->assertDontSee('Video Orang Lain Pmods')
                ->assertDontSee('Promo Glad 2 Glow');
        }

        // Sementara /affiliates/live TETAP menampilkan @pmodsrezonsion & @titin_sugiyarti
        $affLive = $this->actingAs($owner)->getJson('/affiliates/live')->assertOk()->json();
        $affHandles = array_column($affLive['tiktokPerformance']['analytics_creators'], 'handle');
        $this->assertContains('@pmodsrezonsion', $affHandles);
        $this->assertContains('@titin_sugiyarti', $affHandles);
        $this->assertNotContains('@junsoofficial', $affHandles);
    }

    public function test_official_history_backfill_sums_non_overlapping_windows_for_junso_official(): void
    {
        CrmSetting::set('tiktok_app_key', 'k_test');
        CrmSetting::set('tiktok_app_secret', 's_test');
        CrmSetting::set('tiktok_env', 'production');

        $channel = Channel::query()->create([
            'code' => ChannelCode::TikTok,
            'name' => 'TikTok Shop',
            'shop_name' => 'JUNSO STORE',
            'is_active' => true,
            'mode' => 'live',
            'external_shop_id' => 'SHOP_123',
            'access_token' => 'tok_live',
            'refresh_token' => 'ref_live',
            'token_expires_at' => now()->addDays(5),
            'credentials' => ['shop_cipher' => 'CIPHER_ABC'],
        ]);

        Http::fake([
            'https://open-api.tiktokglobalshop.com/analytics/202605/shop_videos/performance*' => function (Request $req) {
                parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);
                if (($q['account_type'] ?? '') !== 'OFFICIAL_ACCOUNTS') {
                    return Http::response(['code' => 0, 'data' => ['videos' => []]], 200);
                }

                return Http::response([
                    'code' => 0,
                    'data' => [
                        'videos' => [
                            [
                                'id' => '7665567393745292565',
                                'title' => 'Video Resmi Lama JUNSO',
                                'username' => 'junsoofficial',
                                'video_post_time' => now()->subDays(50)->format('Y-m-d H:i:s'),
                                'views' => 120,
                            ],
                        ],
                    ],
                ], 200);
            },
            'https://open-api.tiktokglobalshop.com/analytics/202609/shop_videos/batch_performance*' => Http::response([
                'code' => 0,
                'data' => ['videos' => [[
                    'performance' => ['intervals' => [[
                        'traffic' => ['views' => 310, 'likes' => 24, 'comments' => 5, 'shares' => 3],
                        'sales' => ['overall' => ['items_sold' => 0, 'gmv' => ['amount' => '0.00']]],
                    ]]],
                    'video' => ['id' => '7665567393745292565', 'title' => 'Video Resmi Lama JUNSO', 'username' => 'junsoofficial'],
                ]]],
            ], 200),
            'https://open-api.tiktokglobalshop.com/analytics/202509/shop_lives/performance*' => Http::response([
                'code' => 0,
                'data' => ['live_stream_sessions' => []],
            ], 200),
        ]);

        $res = app(OmnichannelSyncService::class)->syncTikTokOfficialHistory($channel, 58);
        $this->assertSame(2, $res['chunks_scanned']);
        $this->assertSame(1, $res['videos_synced']);

        $post = ContentPost::query()->where('external_id', '7665567393745292565')->firstOrFail();
        $this->assertSame('official', $post->account_type);
        $this->assertSame(310, $post->views);
        $this->assertSame(24, $post->likes);
        $this->assertSame(5, $post->comments);
        $this->assertSame(3, $post->shares);
    }

    public function test_extra_tiktok_metrics_live_product_linking_rbac_and_form_delete(): void
    {
        $owner = User::query()->create([
            'name' => 'Owner Extra',
            'email' => 'owner-extra@junso.id',
            'role' => UserRole::Owner,
            'password' => 'Owner1234',
        ]);
        $staff = User::query()->create([
            'name' => 'Staff Extra',
            'email' => 'staff-extra@junso.id',
            'role' => UserRole::Karyawan,
            'password' => 'Staff1234',
        ]);

        // 1) Uji parsing metrik ekstra (CTR persen & desimal, impresi, avg_price, durasi, GPM) + tautan produk LIVE dari order
        CrmSetting::set('tiktok_app_key', 'k_test');
        CrmSetting::set('tiktok_app_secret', 's_test');
        CrmSetting::set('tiktok_env', 'production');

        $channel = Channel::query()->create([
            'code' => ChannelCode::TikTok,
            'name' => 'TikTok Shop',
            'shop_name' => 'JUNSO STORE',
            'is_active' => true,
            'mode' => 'live',
            'external_shop_id' => 'SHOP_123',
            'access_token' => 'tok_live',
            'refresh_token' => 'ref_live',
            'token_expires_at' => now()->addDays(5),
            'credentials' => ['shop_cipher' => 'CIPHER_ABC'],
        ]);

        $sku = MasterSku::query()->create([
            'sku' => 'JUNSOFW',
            'name' => 'Junso Daily Face Cleanser',
            'product_name' => 'Junso Daily Face Cleanser',
            'sell_price' => 150000,
            'stock_on_hand' => 100,
            'is_active' => true,
            'is_sellable' => true,
        ]);

        $liveStart = now()->subDays(2)->setTime(13, 0, 0);
        $liveEnd = $liveStart->copy()->addHours(2);

        $order = OmnichannelOrder::query()->create([
            'channel_id' => $channel->id,
            'external_order_id' => 'TT-LIVE-ORD-01',
            'order_number' => 'TT-LIVE-ORD-01',
            'buyer_name' => 'Pembeli LIVE',
            'status_unified' => 'completed',
            'status_raw' => 'COMPLETED',
            'gross_amount' => 281891,
            'ordered_at' => $liveStart->copy()->addMinutes(40),
        ]);
        OmnichannelOrderItem::query()->create([
            'omnichannel_order_id' => $order->id,
            'master_sku_id' => $sku->id,
            'sku' => 'JUNSOFW',
            'product_name' => $sku->name,
            'qty' => 2,
            'unit_price' => 140945,
            'line_total' => 281890,
        ]);

        $adapter = app(TikTokShopAdapter::class);
        $normLive = $adapter->normalizeLiveSession([
            'id' => '7675260800245025556',
            'title' => 'SPECIAL PROMO',
            'username' => 'junsoofficial',
            'start_time' => $liveStart->timestamp,
            'end_time' => $liveEnd->timestamp,
            'sales_performance' => [
                'gmv' => ['amount' => '281891', 'currency' => 'IDR'],
                'avg_price' => ['amount' => '281891', 'currency' => 'IDR'],
                'items_sold' => 2,
                'sku_orders' => 1,
                'products_added' => 7,
                'click_to_order_rate' => '3.57%',
            ],
            'interaction_performance' => [
                'views' => 367,
                'viewers' => 304,
                'likes' => 21383,
                'comments' => 58,
                'shares' => 147,
                'product_clicks' => 28,
                'product_impressions' => 638,
                'click_through_rate' => '4.39%',
            ],
        ]);
        $this->assertSame(638, $normLive['product_impressions']);
        $this->assertSame(7, $normLive['products_pinned']);
        $this->assertSame(4.39, $normLive['ctr_pct']);
        $this->assertSame(3.57, $normLive['click_to_order_pct']);
        $this->assertSame(281891, $normLive['avg_price']);

        $normVid = $adapter->normalizeVideoPost([
            'id' => '7707222727278644501',
            'title' => 'Video Junso',
            'username' => 'junsoofficial',
            'duration' => 35,
            'views' => 91,
            'click_through_rate' => '0.0220',
            'gpm' => ['amount' => '12500.00', 'currency' => 'IDR'],
            'avg_customers' => 3,
            'video_post_time' => now()->subDays(3)->format('Y-m-d H:i:s'),
        ]);
        $this->assertSame(35, $normVid['duration_seconds']);
        $this->assertSame(2.2, $normVid['ctr_pct']);
        $this->assertSame(12500, $normVid['gpm']);
        $this->assertSame(3, $normVid['avg_customers']);

        $session = LiveSession::query()->create([
            'platform' => 'tiktok',
            'source' => 'api',
            'account_type' => 'official',
            'external_id' => $normLive['external_id'],
            'host_name' => $normLive['host_name'],
            'title' => $normLive['title'],
            'started_at' => $liveStart,
            'ended_at' => $liveEnd,
            'is_live' => false,
            'views_total' => 367,
            'product_clicks' => 28,
            'product_impressions' => 638,
            'products_pinned' => 7,
            'ctr_pct' => 4.39,
            'click_to_order_pct' => 3.57,
            'orders_count' => 1,
            'units_sold' => 2,
            'gmv' => 281891,
            'avg_price' => 281891,
        ]);

        $linked = app(OmnichannelSyncService::class)->linkLiveProductsFromOrders($session, $channel);
        $this->assertSame(1, $linked);

        // Owner melihat avg_price + products, Karyawan melihat metrik operasional tapi avg_price wajib NULL (strict RBAC)
        $this->actingAs($owner)
            ->getJson("/live/sessions/{$session->id}")
            ->assertOk()
            ->assertJsonPath('product_impressions', 638)
            ->assertJsonPath('ctr_pct', 4.39)
            ->assertJsonPath('click_to_order_pct', 3.57)
            ->assertJsonPath('avg_price', 281891)
            ->assertJsonPath('products.0.sku', 'JUNSOFW')
            ->assertJsonPath('products.0.units', 2);

        $this->actingAs($staff)
            ->getJson("/live/sessions/{$session->id}")
            ->assertOk()
            ->assertJsonPath('product_impressions', 638)
            ->assertJsonPath('ctr_pct', 4.39)
            ->assertJsonPath('avg_price', null)
            ->assertJsonPath('gmv', null);

        // 2) Uji hapus form tambahan (Owner boleh hapus form kosong tambahan, tidak boleh hapus form terakhir; Karyawan 403)
        $f1 = AffiliateForm::query()->create([
            'slug' => 'form-utama',
            'title' => 'Form Utama',
            'is_active' => true,
            'fields' => AffiliateFormService::defaultFields(),
        ]);
        $f2 = AffiliateForm::query()->create([
            'slug' => 'form-ekstra',
            'title' => 'Form Ekstra',
            'is_active' => true,
            'fields' => AffiliateFormService::defaultFields(),
        ]);

        $this->actingAs($staff)->delete("/affiliates/forms/{$f2->id}")->assertForbidden();
        $this->actingAs($owner)->delete("/affiliates/forms/{$f2->id}")->assertRedirect();
        $this->assertDatabaseMissing('affiliate_forms', ['id' => $f2->id]);

        // Form terakhir dilindungi agar minimal 1 tetap ada
        $this->actingAs($owner)->delete("/affiliates/forms/{$f1->id}")->assertRedirect();
        $this->assertDatabaseHas('affiliate_forms', ['id' => $f1->id]);
    }
}
