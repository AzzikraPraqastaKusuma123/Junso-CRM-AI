<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\CrmCustomer;
use App\Models\CrmSetting;
use App\Models\OmnichannelOrder;
use App\Models\User;
use App\Services\CrmSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MetaPlatformSuiteTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(UserRole $role, string $email): User
    {
        return User::query()->create([
            'name' => ucfirst($role->value).' Meta',
            'email' => $email,
            'role' => $role,
            'password' => 'MetaPass1234!',
        ]);
    }

    private function seedMetaAndThreadsConnections(): void
    {
        app(CrmSettingsService::class)->update([
            'meta_app_id' => '123456789012345',
            'meta_app_secret' => 'meta_secret_super',
            'meta_ad_account_id' => 'act_9876543210',
            'meta_pixel_id' => '112233445566',
            'meta_capi_access_token' => 'capi_secret_token_xyz',
            'meta_capi_enabled' => true,
            'threads_app_id' => '555666777888',
            'threads_app_secret' => 'threads_secret_abc',
        ]);

        CrmSetting::set('meta_connection', Crypt::encryptString((string) json_encode([
            'user_token' => 'user_meta_token_live',
            'user_token_expires_at' => now()->addDays(40)->toIso8601String(),
            'pages' => [[
                'id' => 'PAGE_1001',
                'name' => 'JUNSO Indonesia',
                'token' => 'page_meta_token_live',
                'ig_id' => 'IG_2002',
                'ig_username' => 'junsoofficial',
            ]],
            'selected_page_id' => 'PAGE_1001',
            'granted_scopes' => [
                'pages_manage_posts',
                'instagram_content_publish',
                'instagram_manage_insights',
                'instagram_manage_comments',
                'instagram_manage_messages',
                'pages_messaging',
                'ads_read',
                'ads_management',
            ],
            'connected_at' => now()->toIso8601String(),
        ])));

        CrmSetting::set('threads_connection', Crypt::encryptString((string) json_encode([
            'token' => 'threads_live_token',
            'user_id' => 'TH_3003',
            'username' => 'junso.id',
            'expires_at' => now()->addDays(40)->toIso8601String(),
            'connected_at' => now()->toIso8601String(),
        ])));
    }

    public function test_settings_encrypts_threads_and_capi_secrets_and_all_three_dashboards_render_meta_suite(): void
    {
        $this->seedMetaAndThreadsConnections();
        $owner = $this->makeUser(UserRole::Owner, 'owner-meta-dash@junso.id');
        $admin = $this->makeUser(UserRole::Administrator, 'admin-meta-dash@junso.id');
        $staff = $this->makeUser(UserRole::Karyawan, 'staff-meta-dash@junso.id');

        // Secret Threads dan CAPI tersimpan terenkripsi dan tidak pernah bocor di forDisplay()
        $rawThreadsSecret = (string) CrmSetting::query()->where('key', 'threads_app_secret')->value('value');
        $rawCapiToken = (string) CrmSetting::query()->where('key', 'meta_capi_access_token')->value('value');
        $this->assertStringStartsWith('enc:', $rawThreadsSecret);
        $this->assertStringStartsWith('enc:', $rawCapiToken);

        $display = app(CrmSettingsService::class)->forDisplay();
        $this->assertSame('', $display['settings']['threads_app_secret']);
        $this->assertSame('', $display['settings']['meta_capi_access_token']);
        $this->assertTrue($display['secrets_set']['threads_app_secret']);
        $this->assertTrue($display['secrets_set']['meta_capi_access_token']);

        // Beranda Owner, Karyawan, dan Admin seluruhnya memuat metaSuite dengan isolasi keuangan
        $this->actingAs($owner)->get('/owner')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('owner/dashboard')
                ->where('metaSuite.meta_connected', true)
                ->where('metaSuite.ig_username', 'junsoofficial')
                ->where('metaSuite.threads_connected', true)
                ->where('metaSuite.capi_enabled', true)
                ->where('metaSuite.can_view_financials', true)
            );

        $this->actingAs($staff)->get('/karyawan')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('karyawan/dashboard')
                ->where('metaSuite.meta_connected', true)
                ->where('metaSuite.can_view_financials', false)
                ->where('metaSuite.kpis.ads_spend_30d', null)
                ->where('metaSuite.kpis.ads_roas_30d', null)
            );

        $this->actingAs($admin)->get('/admin')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/dashboard')
                ->where('metaSuite.meta_connected', true)
                ->where('metaSuite.can_view_financials', false)
                ->where('metaSuite.kpis.ads_spend_30d', null)
            );
    }

    public function test_organic_feed_sync_analytics_comments_and_dm_inbox_with_crm_save(): void
    {
        $this->seedMetaAndThreadsConnections();
        $staff = $this->makeUser(UserRole::Karyawan, 'staff-meta-social@junso.id');

        $repliedComment = false;
        $hidComment = false;
        $sentDmBody = null;

        Http::fake(function (Request $req) use (&$repliedComment, &$hidComment, &$sentDmBody) {
            $url = $req->url();

            if (str_contains($url, '/IG_2002/media') && str_contains($url, 'comments.limit')) {
                return Http::response([
                    'data' => [[
                        'id' => 'IG_MEDIA_1',
                        'caption' => 'Sunscreen spray pria tidak lengket',
                        'permalink' => 'https://instagram.com/p/abc',
                        'comments' => [
                            'data' => [[
                                'id' => 'CMT_IG_1',
                                'text' => 'Kak ini aman buat kulit berminyak?',
                                'username' => 'rizky_putra',
                                'timestamp' => now()->subHour()->toIso8601String(),
                                'hidden' => false,
                                'like_count' => 3,
                            ]],
                        ],
                    ]],
                ]);
            }
            if (str_contains($url, '/IG_2002/media')) {
                return Http::response([
                    'data' => [[
                        'id' => 'IG_MEDIA_1',
                        'caption' => 'Sunscreen spray pria tidak lengket',
                        'media_type' => 'REELS',
                        'permalink' => 'https://instagram.com/reel/abc',
                        'timestamp' => now()->subDay()->toIso8601String(),
                        'like_count' => 145,
                        'comments_count' => 12,
                    ]],
                ]);
            }
            if (str_contains($url, '/IG_MEDIA_1/insights')) {
                return Http::response(['data' => [['name' => 'views', 'values' => [['value' => 5200]]]]]);
            }
            if (str_contains($url, '/PAGE_1001/posts')) {
                return Http::response([
                    'data' => [[
                        'id' => 'FB_POST_1',
                        'message' => 'Promo JUNSO Grooming Set',
                        'permalink_url' => 'https://facebook.com/junso/posts/1',
                        'created_time' => now()->subDays(2)->toIso8601String(),
                        'likes' => ['summary' => ['total_count' => 42]],
                        'comments' => ['summary' => ['total_count' => 5], 'data' => []],
                        'shares' => ['count' => 4],
                    ]],
                ]);
            }
            if (str_contains($url, 'graph.threads.net') && str_contains($url, '/TH_3003/threads')) {
                return Http::response([
                    'data' => [[
                        'id' => 'TH_POST_1',
                        'text' => 'Tips pilih face wash pria',
                        'permalink' => 'https://threads.net/@junso.id/post/1',
                        'timestamp' => now()->subDay()->toIso8601String(),
                    ]],
                ]);
            }
            if (str_contains($url, '/IG_2002/insights')) {
                return Http::response([
                    'data' => [
                        ['name' => 'reach', 'total_value' => ['value' => 18500]],
                        ['name' => 'profile_views', 'total_value' => ['value' => 640]],
                        ['name' => 'accounts_engaged', 'total_value' => ['value' => 920]],
                    ],
                ]);
            }
            if (str_contains($url, '/IG_2002?')) {
                return Http::response(['id' => 'IG_2002', 'username' => 'junsoofficial', 'followers_count' => 15400, 'media_count' => 88]);
            }
            if (str_contains($url, '/PAGE_1001?')) {
                return Http::response(['id' => 'PAGE_1001', 'name' => 'JUNSO Indonesia', 'followers_count' => 9200, 'fan_count' => 9000]);
            }
            if (str_contains($url, '/CMT_IG_1/replies')) {
                $repliedComment = true;

                return Http::response(['id' => 'REPLY_999']);
            }
            if (str_contains($url, '/CMT_IG_1') && $req->method() === 'POST') {
                $hidComment = true;

                return Http::response(['success' => true]);
            }
            if (str_contains($url, '/PAGE_1001/conversations')) {
                return Http::response([
                    'data' => [[
                        'id' => 'CONV_IG_1',
                        'updated_time' => now()->subMinutes(10)->toIso8601String(),
                        'unread_count' => 2,
                        'participants' => [
                            'data' => [
                                ['id' => 'IG_2002', 'username' => 'junsoofficial'],
                                ['id' => 'USER_IG_77', 'name' => 'Bima Pratama', 'username' => 'bima_p'],
                            ],
                        ],
                        'messages' => [
                            'data' => [[
                                'id' => 'MSG_1',
                                'message' => 'Halo kak, toner jerawat ready?',
                                'from' => ['id' => 'USER_IG_77', 'name' => 'Bima Pratama'],
                                'created_time' => now()->subMinutes(10)->toIso8601String(),
                            ]],
                        ],
                    ]],
                ]);
            }
            if (str_contains($url, '/CONV_IG_1/messages')) {
                return Http::response([
                    'data' => [[
                        'id' => 'MSG_1',
                        'message' => 'Halo kak, toner jerawat ready?',
                        'from' => ['id' => 'USER_IG_77', 'name' => 'Bima Pratama'],
                        'created_time' => now()->subMinutes(10)->toIso8601String(),
                    ]],
                ]);
            }
            if (str_contains($url, '/PAGE_1001/messages') && $req->method() === 'POST') {
                $sentDmBody = json_decode($req->body(), true);

                return Http::response(['message_id' => 'MSG_OUT_2']);
            }

            return Http::response(['data' => []]);
        });

        // 1. Sinkron Feed Organik IG + FB + Threads
        $this->actingAs($staff)->postJson('/meta-suite/sync-feeds')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('synced.instagram', 1)
            ->assertJsonPath('synced.facebook', 1)
            ->assertJsonPath('synced.threads', 1);

        $this->assertDatabaseHas('content_posts', ['platform' => 'instagram', 'external_id' => 'IG_MEDIA_1', 'views' => 5200]);
        $this->assertDatabaseHas('content_posts', ['platform' => 'facebook', 'external_id' => 'FB_POST_1']);
        $this->assertDatabaseHas('content_posts', ['platform' => 'threads', 'external_id' => 'TH_POST_1']);

        // 2. Analitik Akun + Diagnosis AI
        $this->actingAs($staff)->getJson('/meta-suite/analytics?days=30')
            ->assertOk()
            ->assertJsonPath('ig_profile.followers', 15400)
            ->assertJsonPath('ig_insights.reach', 18500);

        $this->actingAs($staff)->postJson('/meta-suite/analytics/diagnose', ['days' => 30])
            ->assertOk()
            ->assertJsonStructure(['diagnosis' => ['headline', 'strengths', 'bottlenecks', 'content_ideas']]);

        // 3. Komentar: baca, AI draft, balas, hide
        $this->actingAs($staff)->getJson('/meta-suite/comments?platform=instagram')
            ->assertOk()
            ->assertJsonPath('items.0.comment_id', 'CMT_IG_1');

        $this->actingAs($staff)->postJson('/meta-suite/comments/ai-reply', ['text' => 'Kak ini aman buat kulit berminyak?'])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->actingAs($staff)->postJson('/meta-suite/comments/CMT_IG_1/reply', [
            'platform' => 'instagram',
            'message' => 'Aman banget Kak, sudah BPOM!',
        ])->assertOk()->assertJsonPath('ok', true);
        $this->assertTrue($repliedComment);

        $this->actingAs($staff)->postJson('/meta-suite/comments/CMT_IG_1/hide', [
            'platform' => 'instagram',
            'hide' => true,
        ])->assertOk()->assertJsonPath('ok', true);
        $this->assertTrue($hidComment);

        // 4. Inbox DM IG + kirim balasan + simpan ke CRM Pelanggan
        $this->actingAs($staff)->getJson('/meta-suite/inbox/conversations?platform=instagram')
            ->assertOk()
            ->assertJsonPath('conversations.0.conversation_id', 'CONV_IG_1');

        $this->actingAs($staff)->getJson('/meta-suite/inbox/conversations/CONV_IG_1/messages')
            ->assertOk()
            ->assertJsonPath('messages.0.content', 'Halo kak, toner jerawat ready?');

        $this->actingAs($staff)->postJson('/meta-suite/inbox/messages/send', [
            'platform' => 'instagram',
            'recipient_id' => 'USER_IG_77',
            'content' => 'Ready stok Kak Bima, silakan checkout di junso.id ya!',
        ])->assertOk()->assertJsonPath('ok', true);
        $this->assertSame('USER_IG_77', $sentDmBody['recipient']['id']);

        $this->actingAs($staff)->postJson('/meta-suite/inbox/save-customer', [
            'name' => 'Bima Pratama',
            'platform' => 'instagram',
            'username' => '@bima_p',
            'phone' => '0812-3456-7890',
            'notes' => 'Tanya toner jerawat',
        ])->assertOk()->assertJsonPath('ok', true);

        $this->assertDatabaseHas('crm_customers', [
            'name' => 'Bima Pratama',
            'phone_normalized' => '6281234567890',
        ]);
    }

    public function test_meta_ads_financial_isolation_campaign_rbac_and_capi_hashed_dedup(): void
    {
        $this->seedMetaAndThreadsConnections();
        $owner = $this->makeUser(UserRole::Owner, 'owner-meta-ads@junso.id');
        $admin = $this->makeUser(UserRole::Administrator, 'admin-meta-ads@junso.id');
        $staff = $this->makeUser(UserRole::Karyawan, 'staff-meta-ads@junso.id');

        $webChannel = Channel::query()->create([
            'code' => ChannelCode::WebJunso,
            'name' => 'Website junso.id',
            'mode' => 'live',
            'is_active' => true,
        ]);
        $customer = CrmCustomer::query()->create([
            'name' => 'Andi Pembeli',
            'email' => 'Andi@Example.com',
            'phone_normalized' => '6281234567899',
        ]);
        $order = OmnichannelOrder::query()->create([
            'channel_id' => $webChannel->id,
            'crm_customer_id' => $customer->id,
            'external_order_id' => 'WEB-9001',
            'order_number' => 'JNS-9001',
            'status_unified' => UnifiedOrderStatus::Completed,
            'status_raw' => 'completed',
            'subtotal' => 250000,
            'gross_amount' => 250000,
            'net_payout' => 250000,
            'buyer_name' => 'Andi Pembeli',
            'buyer_phone' => '081234567899',
            'shipping_city' => 'Jakarta Selatan',
            'ordered_at' => now()->subHours(2),
        ]);

        $capturedCapi = null;
        $toggledCampaign = false;

        Http::fake(function (Request $req) use (&$capturedCapi, &$toggledCampaign) {
            $url = $req->url();
            if (str_contains($url, '/act_9876543210/insights')) {
                return Http::response([
                    'data' => [[
                        'spend' => '1500000',
                        'impressions' => '85000',
                        'reach' => '42000',
                        'clicks' => '1850',
                        'ctr' => '2.18',
                        'cpc' => '810',
                        'cpm' => '17647',
                        'frequency' => '2.02',
                        'actions' => [['action_type' => 'purchase', 'value' => '30']],
                        'action_values' => [['action_type' => 'purchase', 'value' => '6000000']],
                    ]],
                ]);
            }
            if (str_contains($url, '/act_9876543210/campaigns')) {
                return Http::response([
                    'data' => [[
                        'id' => 'CAMP_5001',
                        'name' => 'Conversion Face Wash Broad',
                        'status' => 'ACTIVE',
                        'effective_status' => 'ACTIVE',
                        'objective' => 'OUTCOME_SALES',
                        'daily_budget' => '100000',
                        'insights' => [
                            'data' => [[
                                'spend' => '1500000',
                                'impressions' => '85000',
                                'clicks' => '1850',
                                'ctr' => '2.18',
                                'frequency' => '2.02',
                                'actions' => [['action_type' => 'purchase', 'value' => '30']],
                                'action_values' => [['action_type' => 'purchase', 'value' => '6000000']],
                            ]],
                        ],
                    ]],
                ]);
            }
            if (str_contains($url, '/CAMP_5001') && $req->method() === 'POST') {
                $toggledCampaign = true;

                return Http::response(['success' => true]);
            }
            if (str_contains($url, '/112233445566/events')) {
                $capturedCapi = json_decode($req->body(), true);

                return Http::response(['events_received' => 1]);
            }

            return Http::response(['data' => []]);
        });

        // Owner melihat Spend, ROAS, CPA, dan boleh jeda kampanye
        $this->actingAs($owner)->getJson('/meta-suite/ads?days=30')
            ->assertOk()
            ->assertJsonPath('summary.spend', 1500000)
            ->assertJsonPath('summary.roas', 4)
            ->assertJsonPath('summary.purchases', 30)
            ->assertJsonPath('campaigns.0.spend', 1500000);

        $this->actingAs($owner)->postJson('/meta-suite/ads/campaigns/CAMP_5001/status', ['status' => 'PAUSED'])
            ->assertOk()
            ->assertJsonPath('ok', true);
        $this->assertTrue($toggledCampaign);

        // Karyawan dan Administrator nol Rupiah dan dilarang jeda/ubah kampanye iklan
        foreach ([$staff, $admin] as $nonOwner) {
            $this->actingAs($nonOwner)->getJson('/meta-suite/ads?days=30')
                ->assertOk()
                ->assertJsonPath('summary.clicks', 1850)
                ->assertJsonPath('summary.spend', null)
                ->assertJsonPath('summary.roas', null)
                ->assertJsonPath('summary.cpa', null)
                ->assertJsonPath('campaigns.0.spend', null)
                ->assertJsonPath('campaigns.0.daily_budget', null);

            $this->actingAs($nonOwner)->postJson('/meta-suite/ads/campaigns/CAMP_5001/status', ['status' => 'PAUSED'])
                ->assertForbidden();
        }

        // Meta CAPI: Karyawan dilarang, Owner/Admin kirim event Purchase terenkripsi SHA-256 tanpa duplikat
        $this->actingAs($staff)->postJson('/meta-suite/capi/sync')->assertForbidden();

        $this->actingAs($owner)->postJson('/meta-suite/capi/sync', ['days' => 7])
            ->assertOk()
            ->assertJsonPath('sent', 1)
            ->assertJsonPath('skipped', 0);

        $event = $capturedCapi['data'][0];
        $this->assertSame('Purchase', $event['event_name']);
        $this->assertSame('junso_order_'.$order->id, $event['event_id']);
        $this->assertSame(hash('sha256', 'andi@example.com'), $event['user_data']['em'][0]);
        $this->assertSame(hash('sha256', '6281234567899'), $event['user_data']['ph'][0]);

        // Sinkron CAPI kedua ter-deduplikasi (0 dikirim ulang)
        $this->actingAs($admin)->postJson('/meta-suite/capi/sync', ['days' => 7])
            ->assertOk()
            ->assertJsonPath('sent', 0)
            ->assertJsonPath('skipped', 1);
    }
}
