<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UserRole;
use App\Models\AffiliateForm;
use App\Models\AffiliateSubmission;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\CrmSetting;
use App\Models\MasterSku;
use App\Models\TikTokAffiliateOrder;
use App\Models\User;
use App\Services\Channels\TikTokShopAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TikTokAffiliatePlatformTest extends TestCase
{
    use RefreshDatabase;

    private function seedTikTokChannel(): Channel
    {
        CrmSetting::set('tiktok_app_key', 'test_app_key_junso');
        CrmSetting::set('tiktok_app_secret', 'test_app_secret_junso');

        return Channel::query()->create([
            'code' => ChannelCode::TikTok,
            'name' => 'TikTok Shop',
            'mode' => 'live',
            'is_active' => true,
            'shop_name' => 'JUNSO STORE',
            'external_shop_id' => '7495735912345678901',
            'access_token' => 'old_expired_token_123',
            'refresh_token' => 'valid_refresh_token_456',
            'token_expires_at' => now()->addDays(2),
            'credentials' => [
                'shop_cipher' => 'ROW_test_cipher',
                'granted_scopes' => [
                    'seller.affiliate_collaboration.read',
                    'seller.affiliate_collaboration.write',
                    'seller.creator_marketplace.read',
                    'seller.affiliate_messages.write',
                    'data.shop_analytics.public.read',
                ],
            ],
        ]);
    }

    private function createUser(UserRole $role, string $email): User
    {
        return User::query()->create([
            'name' => ucfirst($role->value).' Test',
            'email' => $email,
            'role' => $role,
            'password' => 'TestPass1234!',
        ]);
    }

    public function test_tiktok_code_105002_auto_refreshes_token_and_never_marks_scope_missing(): void
    {
        $channel = $this->seedTikTokChannel();

        $openCalls = 0;
        Http::fake(function (Request $req) use (&$openCalls) {
            if (str_contains($req->url(), '/api/v2/token/refresh')) {
                return Http::response([
                    'code' => 0,
                    'message' => 'Success',
                    'data' => [
                        'access_token' => 'brand_new_access_token_999',
                        'refresh_token' => 'brand_new_refresh_token_888',
                        'access_token_expire_in' => now()->addDays(7)->timestamp,
                    ],
                ], 200);
            }

            if (str_contains($req->url(), '/open_collaborations/search')) {
                $openCalls++;
                $token = $req->header('x-tts-access-token')[0] ?? '';
                if ($token === 'old_expired_token_123') {
                    return Http::response([
                        'code' => 105002,
                        'message' => 'Expired credentials',
                    ], 200);
                }

                return Http::response([
                    'code' => 0,
                    'message' => 'Success',
                    'data' => [
                        'open_collaborations' => [
                            [
                                'id' => 'oc_1001',
                                'product' => [
                                    'id' => '1732000111222',
                                    'title' => 'JUNSO Acne Calming Face Wash',
                                    'price' => ['amount' => '89000'],
                                ],
                                'current_commission' => ['rate' => 1500],
                                'require_seller_approve_creator' => false,
                                'creator_count' => 12,
                                'units_sold' => 45,
                            ],
                        ],
                    ],
                ], 200);
            }

            return Http::response(['code' => 0, 'data' => []], 200);
        });

        $adapter = app(TikTokShopAdapter::class);
        $res = $adapter->fetchOpenCollaborations($channel);

        $this->assertTrue($res['ok']);
        $this->assertFalse($res['scope_missing']);
        $this->assertSame(2, $openCalls);
        $this->assertCount(1, $res['items']);
        $this->assertSame(15.0, $res['items'][0]['commission_percent']);

        $channel->refresh();
        $this->assertSame('brand_new_access_token_999', $channel->access_token);
    }

    public function test_dashboard_widgets_isolate_financial_metrics_between_owner_and_karyawan(): void
    {
        $channel = $this->seedTikTokChannel();
        $owner = $this->createUser(UserRole::Owner, 'owner-aff-dash@junso.id');
        $admin = $this->createUser(UserRole::Administrator, 'admin-aff-dash@junso.id');
        $staff = $this->createUser(UserRole::Karyawan, 'staff-aff-dash@junso.id');

        $form = AffiliateForm::query()->create([
            'slug' => 'affiliate-junso',
            'title' => 'Form Affiliate JUNSO',
            'is_active' => true,
            'fields' => [],
        ]);
        $submission = AffiliateSubmission::query()->create([
            'affiliate_form_id' => $form->id,
            'full_name' => 'Raka Grooming',
            'tiktok_username' => '@rakagrooming',
            'tiktok_verify_status' => 'verified',
            'status' => 'aktif',
            'submitted_at' => now(),
        ]);

        TikTokAffiliateOrder::query()->create([
            'channel_id' => $channel->id,
            'affiliate_submission_id' => $submission->id,
            'external_order_id' => 'TT-AFF-001',
            'external_line_id' => 'LINE-1',
            'creator_username' => '@rakagrooming',
            'creator_username_normalized' => 'rakagrooming',
            'product_id' => '1732000111222',
            'product_name' => 'JUNSO Hair Powder',
            'order_status' => 'COMPLETED',
            'quantity' => 3,
            'gross_amount' => 270000,
            'commission_rate_bps' => 1500,
            'estimated_commission' => 40500,
            'actual_commission' => 40500,
            'ordered_at' => now()->subDays(2),
        ]);

        // Owner melihat GMV dan Komisi Affiliate 30 hari di Beranda Owner
        $this->actingAs($owner)
            ->get('/owner')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('owner/dashboard')
                ->where('tiktokAffiliate.connected', true)
                ->where('tiktokAffiliate.can_view_financials', true)
                ->where('tiktokAffiliate.scopes.collaboration_read', true)
                ->where('tiktokAffiliate.scopes.messages_write', true)
                ->where('tiktokAffiliate.kpis.orders_30d', 1)
                ->where('tiktokAffiliate.kpis.units_30d', 3)
                ->where('tiktokAffiliate.kpis.gmv_30d', 270000)
                ->where('tiktokAffiliate.kpis.commission_30d', 40500)
            );

        // Karyawan melihat order & pcs, tetapi nol Rupiah (gmv_30d & commission_30d wajib null)
        $this->actingAs($staff)
            ->get('/karyawan')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('karyawan/dashboard')
                ->where('tiktokAffiliate.connected', true)
                ->where('tiktokAffiliate.can_view_financials', false)
                ->where('tiktokAffiliate.kpis.orders_30d', 1)
                ->where('tiktokAffiliate.kpis.units_30d', 3)
                ->where('tiktokAffiliate.kpis.gmv_30d', null)
                ->where('tiktokAffiliate.kpis.commission_30d', null)
            );

        // Administrator juga memiliki Pusat TikTok Shop Affiliate di Beranda Admin (tetap nol Rupiah)
        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/dashboard')
                ->where('tiktokAffiliate.connected', true)
                ->where('tiktokAffiliate.can_view_financials', false)
                ->where('tiktokAffiliate.kpis.orders_30d', 1)
                ->where('tiktokAffiliate.kpis.units_30d', 3)
                ->where('tiktokAffiliate.kpis.gmv_30d', null)
                ->where('tiktokAffiliate.kpis.commission_30d', null)
            );
    }

    public function test_open_and_target_collaboration_rbac_and_api_payloads(): void
    {
        $channel = $this->seedTikTokChannel();
        $owner = $this->createUser(UserRole::Owner, 'owner-collab@junso.id');
        $staff = $this->createUser(UserRole::Karyawan, 'staff-collab@junso.id');

        $sku = MasterSku::query()->create([
            'sku' => 'JUNSO-FW-01',
            'name' => 'JUNSO Face Wash',
            'product_name' => 'JUNSO Face Wash',
            'stock_on_hand' => 100,
            'safety_buffer' => 10,
            'is_active' => true,
            'is_sellable' => true,
        ]);
        ChannelListing::query()->create([
            'channel_id' => $channel->id,
            'master_sku_id' => $sku->id,
            'external_product_id' => '1732999888777',
            'external_sku' => 'JUNSO-FW-01',
            'external_name' => 'JUNSO Face Wash Official',
            'is_active' => true,
        ]);

        $form = AffiliateForm::query()->create([
            'slug' => 'affiliate-junso',
            'title' => 'Form Affiliate JUNSO',
            'is_active' => true,
            'fields' => [],
        ]);
        AffiliateSubmission::query()->create([
            'affiliate_form_id' => $form->id,
            'full_name' => 'Dina Skincare',
            'tiktok_username' => '@dinaskincare',
            'tiktok_creator_id' => 'open_id_dina_1234567890',
            'tiktok_verify_status' => 'verified',
            'status' => 'aktif',
            'submitted_at' => now(),
        ]);

        $capturedOpenPayload = null;
        $capturedTargetPayload = null;

        Http::fake(function (Request $req) use (&$capturedOpenPayload, &$capturedTargetPayload) {
            $url = $req->url();
            if (str_contains($url, '/open_collaborations/search')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'open_collaborations' => [
                            [
                                'id' => 'oc_555',
                                'product' => [
                                    'id' => '1732999888777',
                                    'title' => 'JUNSO Face Wash Official',
                                    'price' => ['amount' => '75000'],
                                ],
                                'commission_rate' => 1200,
                            ],
                        ],
                    ],
                ]);
            }
            if (str_contains($url, '/open_collaborations/products/1732999888777') && $req->method() === 'DELETE') {
                return Http::response(['code' => 0, 'message' => 'Success']);
            }
            if (str_contains($url, '/open_collaborations') && $req->method() === 'POST') {
                $capturedOpenPayload = json_decode($req->body(), true);

                return Http::response([
                    'code' => 0,
                    'data' => ['open_collaboration' => ['id' => 'oc_555']],
                ]);
            }
            if (str_contains($url, '/target_collaboration/7400999888777/link')) {
                return Http::response([
                    'code' => 0,
                    'data' => ['link' => 'https://shop.tiktok.com/target/invite/abc123'],
                ]);
            }
            if (str_contains($url, '/target_collaborations') && $req->method() === 'POST') {
                $capturedTargetPayload = json_decode($req->body(), true);

                return Http::response([
                    'code' => 0,
                    'data' => ['target_collaboration' => ['id' => '7400999888777']],
                ]);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });

        // Karyawan tidak boleh ubah komisi Open Collaboration atau buat Target Collaboration
        $this->actingAs($staff)->postJson('/affiliates/tiktok-platform/open-collaborations', [
            'product_id' => '1732999888777',
            'commission_percent' => 15,
        ])->assertForbidden();

        $this->actingAs($staff)->postJson('/affiliates/tiktok-platform/target-collaborations', [
            'name' => 'Tidak Boleh',
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(14)->toDateString(),
            'products' => [['product_id' => '1732999888777', 'commission_percent' => 15]],
        ])->assertForbidden();

        // Karyawan bisa baca daftar Open Collab, namun harga (Rupiah) di-strip menjadi null
        $this->actingAs($staff)->getJson('/affiliates/tiktok-platform/open-collaborations')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('items.0.commission_percent', 12)
            ->assertJsonPath('items.0.price', null);

        // Owner menyimpan Open Collab 15% -> dikirim sebagai 1500 bps ke TikTok API
        $this->actingAs($owner)->postJson('/affiliates/tiktok-platform/open-collaborations', [
            'product_id' => '1732999888777',
            'commission_percent' => 15,
            'require_approval' => true,
        ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame('1732999888777', $capturedOpenPayload['product_id']);
        $this->assertSame(1500, $capturedOpenPayload['commission_rate']);
        $this->assertTrue($capturedOpenPayload['require_seller_approve_creator']);

        // Owner menghapus produk dari Open Collab
        $this->actingAs($owner)->deleteJson('/affiliates/tiktok-platform/open-collaborations/1732999888777')
            ->assertOk()
            ->assertJsonPath('ok', true);

        // Owner membuat Target Collaboration dan @dinaskincare otomatis ter-resolve ke creator_open_id
        $this->actingAs($owner)->postJson('/affiliates/tiktok-platform/target-collaborations', [
            'name' => 'Kampanye VIP Desember',
            'start_date' => '2026-12-23',
            'end_date' => '2027-01-22',
            'has_free_sample' => true,
            'products' => [['product_id' => '1732999888777', 'commission_percent' => 20]],
            'creators' => ['@dinaskincare'],
        ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('collaboration_id', '7400999888777')
            ->assertJsonPath('share_link', 'https://shop.tiktok.com/target/invite/abc123');

        $this->assertSame(2000, $capturedTargetPayload['products'][0]['commission_rate']);
        $this->assertSame(['open_id_dina_1234567890'], $capturedTargetPayload['creator_user_open_ids']);
    }

    public function test_sample_review_creator_discovery_import_and_affiliate_inbox_chat(): void
    {
        $this->seedTikTokChannel();
        $staff = $this->createUser(UserRole::Karyawan, 'staff-ops-aff@junso.id');

        $sentMessageBody = null;
        $sentMessageUrl = null;

        Http::fake(function (Request $req) use (&$sentMessageBody, &$sentMessageUrl) {
            $url = $req->url();
            if (str_contains($url, '/sample_applications/search')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'sample_applications' => [
                            [
                                'id' => 'sa_9001',
                                'status' => 'PENDING',
                                'creator' => [
                                    'username' => 'budi_review',
                                    'user_open_id' => 'open_budi_9999999999',
                                    'follower_count' => 24500,
                                    'avg_ec_video_view_count' => 8200,
                                    'gmv' => ['amount' => '15000000'],
                                ],
                                'product' => [
                                    'id' => '1732999888777',
                                    'title' => 'JUNSO Acne Toner Serum',
                                ],
                                'quantity' => 1,
                            ],
                        ],
                    ],
                ]);
            }
            if (str_contains($url, '/sample_applications/sa_9001/review')) {
                return Http::response(['code' => 0, 'message' => 'Success']);
            }
            if (str_contains($url, '/marketplace_creators/search')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'creators' => [
                            [
                                'creator_open_id' => 'open_siti_1234567890123',
                                'username' => 'siti_glow',
                                'nickname' => 'Siti Glow Beauty',
                                'follower_count' => 52000,
                                'avg_ec_video_view_count' => 14000,
                                'avg_ec_live_uv' => 650,
                                'gmv' => ['amount' => '32000000'],
                                'creator_level' => 5,
                            ],
                        ],
                    ],
                ]);
            }
            if (str_contains($url, '/conversations') && $req->method() === 'GET' && ! str_contains($url, '/messages')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'conversations' => [
                            [
                                'id' => 'conv_101',
                                'creator' => [
                                    'user_open_id' => 'open_siti_1234567890123',
                                    'username' => 'siti_glow',
                                ],
                                'unread_count' => 1,
                                'latest_message' => [
                                    'content' => '{"content":"Halo kak, produk toner masih ready sampelnya?"}',
                                    'create_time' => now()->subMinutes(5)->timestamp,
                                ],
                            ],
                        ],
                    ],
                ]);
            }
            if (str_contains($url, '/conversation/conv_101/messages')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'messages' => [
                            [
                                'id' => 'm_1',
                                'sender' => ['role' => 'CREATOR', 'username' => 'siti_glow'],
                                'type' => 'TEXT',
                                'content' => '{"content":"Halo kak, produk toner masih ready sampelnya?"}',
                                'create_time' => now()->subMinutes(5)->timestamp,
                            ],
                        ],
                    ],
                ]);
            }
            if ($req->method() === 'POST' && preg_match('#/affiliate_seller/202412/conversations/[^/?]+/messages#', $url) === 1) {
                $sentMessageBody = json_decode($req->body(), true);
                $sentMessageUrl = $url;

                return Http::response([
                    'code' => 0,
                    'data' => ['message_id' => 'm_2'],
                ]);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });

        // 1. Karyawan melihat pengajuan sampel: creator_gmv wajib null (privasi keuangan!)
        $this->actingAs($staff)->getJson('/affiliates/tiktok-platform/sample-applications?status=PENDING')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('items.0.application_id', 'sa_9001')
            ->assertJsonPath('items.0.creator_gmv', null);

        // 2. Karyawan menyetujui pengajuan sampel
        $this->actingAs($staff)->postJson('/affiliates/tiktok-platform/sample-applications/sa_9001/review', [
            'decision' => 'APPROVE',
        ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        // 3. Karyawan mencari kreator di Creator Marketplace (GMV di-strip) dan menyimpan ke CRM
        $this->actingAs($staff)->getJson('/affiliates/tiktok-platform/creators/discover?keyword=skincare&min_followers=10000')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('creators.0.username', '@siti_glow')
            ->assertJsonPath('creators.0.gmv', null);

        $this->actingAs($staff)->postJson('/affiliates/tiktok-platform/creators/import', [
            'username' => '@siti_glow',
            'nickname' => 'Siti Glow Beauty',
            'creator_open_id' => 'open_siti_1234567890123',
            'followers' => 52000,
            'avg_video_views' => 14000,
            'avg_live_views' => 650,
        ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('created', true);

        $this->assertDatabaseHas('affiliate_submissions', [
            'tiktok_username' => '@siti_glow',
            'tiktok_creator_id' => 'open_siti_1234567890123',
            'tiktok_verify_status' => 'verified',
        ]);

        // 4. Karyawan membaca Inbox Kreator dan membalas DM TikTok Affiliate
        $this->actingAs($staff)->getJson('/affiliates/tiktok-platform/conversations?status=ALL')
            ->assertOk()
            ->assertJsonPath('conversations.0.conversation_id', 'conv_101')
            ->assertJsonPath('conversations.0.last_message_preview', 'Halo kak, produk toner masih ready sampelnya?');

        $this->actingAs($staff)->getJson('/affiliates/tiktok-platform/conversations/conv_101/messages')
            ->assertOk()
            ->assertJsonPath('messages.0.content', 'Halo kak, produk toner masih ready sampelnya?');

        $this->actingAs($staff)->postJson('/affiliates/tiktok-platform/conversations/conv_101/messages', [
            'content' => 'Halo Kak Siti, sampel ready ya! Sudah kami setujui.',
        ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('message_id', 'm_2');

        $this->assertStringContainsString('/affiliate_seller/202412/conversations/conv_101/messages', (string) $sentMessageUrl);
        $this->assertSame('TEXT', $sentMessageBody['msg_type']);

        // 5. Endpoint live-counts untuk badge real-time langsung di semua Beranda Dashboard
        $this->actingAs($staff)->getJson('/affiliates/tiktok-platform/live-counts?fresh=1')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('samples_total', 1)
            ->assertJsonPath('samples_pending', 1)
            ->assertJsonPath('inbox_total', 1)
            ->assertJsonPath('inbox_unread', 1);
    }

    public function test_open_sample_rules_open_creator_content_and_remove_creator_rbac(): void
    {
        $this->seedTikTokChannel();
        $owner = $this->createUser(UserRole::Owner, 'owner-open-ext@junso.id');
        $staff = $this->createUser(UserRole::Karyawan, 'staff-open-ext@junso.id');

        $savedRuleBody = null;
        $removedCreatorBody = null;

        Http::fake(function (Request $req) use (&$savedRuleBody, &$removedCreatorBody) {
            $url = $req->url();
            if (str_contains($url, '/open_collaborations/sample_rules') && $req->method() === 'GET') {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'sample_rules' => [
                            [
                                'product_id' => '1732999888777',
                                'status' => 'ACTIVE',
                                'sample_quota' => 25,
                                'is_sample_time_unlimited' => true,
                                'thresholds' => [
                                    'minimum_follower_count' => 5000,
                                    'minimum_avg_ec_video_views' => 1500,
                                    'predicted_fulfillment_rank' => 'MEDIUM',
                                ],
                                'refundable_sample_rule' => [
                                    'is_enrolled' => true,
                                    'min_sale_count' => 5,
                                ],
                            ],
                        ],
                    ],
                ]);
            }
            if (str_contains($url, '/open_collaborations/sample_rules') && $req->method() === 'POST') {
                $savedRuleBody = json_decode($req->body(), true);

                return Http::response(['code' => 0, 'message' => 'Success']);
            }
            if (str_contains($url, '/open_collaborations/creator_content_details')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'total_count' => 1,
                        'creator_content_details' => [
                            [
                                'creator_profile' => [
                                    'creator_open_id' => 'open_creator_777',
                                    'username' => 'andi_grooming',
                                    'nickname' => 'Andi Grooming',
                                    'follower_count' => 18500,
                                    'avatar' => ['url' => 'https://cdn.example.com/andi.jpg'],
                                ],
                                'video_count' => 4,
                                'live_count' => 2,
                                'promotion_status' => 'NORMAL',
                            ],
                        ],
                    ],
                ]);
            }
            if (str_contains($url, '/open_collaborations/oc_555/remove_creator')) {
                $removedCreatorBody = json_decode($req->body(), true);

                return Http::response(['code' => 0, 'message' => 'Success']);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });

        // Karyawan boleh membaca aturan sampel dan daftar kreator Open Collaboration
        $this->actingAs($staff)
            ->getJson('/affiliates/tiktok-platform/open-collaborations/sample-rules?product_ids=1732999888777')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('rules.1732999888777.sample_quota', 25)
            ->assertJsonPath('rules.1732999888777.refundable_enabled', true);

        $this->actingAs($staff)
            ->getJson('/affiliates/tiktok-platform/open-collaborations/creators?product_id=1732999888777')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('total_count', 1)
            ->assertJsonPath('creators.0.username', '@andi_grooming')
            ->assertJsonPath('creators.0.video_count', 4);

        // Karyawan dilarang mengubah aturan sampel atau mencabut kreator
        $this->actingAs($staff)
            ->postJson('/affiliates/tiktok-platform/open-collaborations/sample-rules', [
                'product_id' => '1732999888777',
                'sample_quota' => 30,
            ])
            ->assertForbidden();

        $this->actingAs($staff)
            ->postJson('/affiliates/tiktok-platform/open-collaborations/oc_555/remove-creator', [
                'creator_open_id' => 'open_creator_777',
            ])
            ->assertForbidden();

        // Owner berhasil menyimpan aturan sampel dan mencabut kreator
        $this->actingAs($owner)
            ->postJson('/affiliates/tiktok-platform/open-collaborations/sample-rules', [
                'product_id' => '1732999888777',
                'sample_quota' => 30,
                'is_sample_time_unlimited' => true,
                'min_follower_count' => 10000,
                'refundable_enabled' => true,
                'refundable_min_sales' => 4,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame('1732999888777', $savedRuleBody['product_id']);
        $this->assertSame(30, $savedRuleBody['sample_rules'][0]['sample_quota']);

        $this->actingAs($owner)
            ->postJson('/affiliates/tiktok-platform/open-collaborations/oc_555/remove-creator', [
                'creator_open_id' => 'open_creator_777',
                'product_id' => '1732999888777',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame('open_creator_777', $removedCreatorBody['creator_user_open_id']);
    }

    public function test_target_filters_detail_link_update_delete_and_sample_fulfillments(): void
    {
        $this->seedTikTokChannel();
        $owner = $this->createUser(UserRole::Owner, 'owner-target-ext@junso.id');
        $staff = $this->createUser(UserRole::Karyawan, 'staff-target-ext@junso.id');

        $capturedSearchQuery = null;
        $capturedSearchBody = null;
        $capturedUpdateBody = null;

        Http::fake(function (Request $req) use (&$capturedSearchQuery, &$capturedSearchBody, &$capturedUpdateBody) {
            $url = $req->url();
            if (str_contains($url, '/target_collaborations/search')) {
                $capturedSearchQuery = parse_url($url, PHP_URL_QUERY);
                $capturedSearchBody = json_decode($req->body(), true);

                return Http::response([
                    'code' => 0,
                    'data' => [
                        'target_collaborations' => [
                            [
                                'id' => '7400999888777',
                                'name' => 'Kampanye VIP Desember',
                                'status' => 'COMPLETED',
                                'creator_inivited_count' => 42,
                                'product_count' => 2,
                                'free_sample_rule' => ['has_free_sample' => true],
                                'products' => [],
                            ],
                        ],
                    ],
                ]);
            }
            if (str_contains($url, '/target_collaboration/7400999888777/link')) {
                return Http::response([
                    'code' => 0,
                    'data' => ['link' => 'https://shop.tiktok.com/target/invite/xyz999'],
                ]);
            }
            if (str_contains($url, '/target_collaborations/7400999888777') && $req->method() === 'GET') {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'target_collaboration' => [
                            'id' => '7400999888777',
                            'name' => 'Kampanye VIP Desember',
                            'status' => 'ONGOING',
                            'creator_inivited_count' => 2,
                            'content_creator_count' => 1,
                            'free_sample_rule' => ['has_free_sample' => true, 'is_sample_approval_exempt' => false],
                            'products' => [
                                ['id' => '1732999888777', 'title' => 'JUNSO Face Wash', 'commission_rate' => 2000],
                            ],
                            'creators' => [
                                [
                                    'creator_open_id' => 'open_id_vip_1',
                                    'username' => 'reza_style',
                                    'nickname' => 'Reza Style',
                                    'collaboration_status' => 'NORMAL',
                                    'showcase_product_count' => 1,
                                    'content_product_count' => 1,
                                ],
                            ],
                        ],
                    ],
                ]);
            }
            if (str_contains($url, '/target_collaborations/7400999888777') && $req->method() === 'PUT') {
                $capturedUpdateBody = json_decode($req->body(), true);

                return Http::response(['code' => 0, 'message' => 'Success']);
            }
            if (str_contains($url, '/target_collaborations/7400999888777') && $req->method() === 'DELETE') {
                return Http::response(['code' => 0, 'message' => 'Success']);
            }
            if (str_contains($url, '/sample_applications/sa_done/fulfillments/search')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'fulfillments' => [
                            [
                                'status' => 'FULFILLED',
                                'content' => [
                                    'id' => 'vid_9901',
                                    'format' => 'VIDEO',
                                    'description' => 'Review JUNSO Acne Toner Serum',
                                    'url' => 'https://www.tiktok.com/@reza/video/9901',
                                    'view_count' => 12500,
                                    'like_count' => 840,
                                    'paid_order_count' => 14,
                                ],
                            ],
                        ],
                    ],
                ]);
            }
            if (str_contains($url, '/sample_applications/sa_empty/fulfillments/search')) {
                return Http::response(['code' => 98001004, 'message' => 'Requested Record Not Found']);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });

        // 1. Filter Target Collaboration (status, keyword, free_sample) + penanganan typo `creator_inivited_count`
        $this->actingAs($staff)
            ->getJson('/affiliates/tiktok-platform/target-collaborations?status=COMPLETED&keyword=Desember&free_sample=WITH_FREE_SAMPLE')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('items.0.creator_count', 42);

        $this->assertStringContainsString('page_size=20', (string) $capturedSearchQuery);
        $this->assertSame('COMPLETED', $capturedSearchBody['collaboration_status']);
        $this->assertSame('WITH_FREE_SAMPLE', $capturedSearchBody['free_sample_setting']);
        $this->assertSame('Desember', $capturedSearchBody['search_param']['keyword']);

        // 2. Detail 50 kreator dan generate link undangan
        $this->actingAs($staff)
            ->getJson('/affiliates/tiktok-platform/target-collaborations/7400999888777')
            ->assertOk()
            ->assertJsonPath('detail.creators.0.username', '@reza_style')
            ->assertJsonPath('detail.products.0.commission_percent', 20);

        $this->actingAs($staff)
            ->postJson('/affiliates/tiktok-platform/target-collaborations/7400999888777/link')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('link', 'https://shop.tiktok.com/target/invite/xyz999');

        // 3. RBAC Edit dan Hapus Target Collaboration
        $this->actingAs($staff)->putJson('/affiliates/tiktok-platform/target-collaborations/7400999888777', ['name' => 'Dilarang'])->assertForbidden();
        $this->actingAs($staff)->deleteJson('/affiliates/tiktok-platform/target-collaborations/7400999888777')->assertForbidden();

        $this->actingAs($owner)
            ->putJson('/affiliates/tiktok-platform/target-collaborations/7400999888777', [
                'name' => 'Kampanye VIP Diperpanjang',
                'end_date' => '2027-02-28',
                'has_free_sample' => true,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);
        $this->assertSame('Kampanye VIP Diperpanjang', $capturedUpdateBody['name']);

        $this->actingAs($owner)
            ->deleteJson('/affiliates/tiktok-platform/target-collaborations/7400999888777')
            ->assertOk()
            ->assertJsonPath('ok', true);

        // 4. Pemenuhan konten sampel (terisi & 98001004 kosong elegan)
        $this->actingAs($staff)
            ->getJson('/affiliates/tiktok-platform/sample-applications/sa_done/fulfillments')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('fulfillments.0.views', 12500)
            ->assertJsonPath('fulfillments.0.orders', 14);

        $this->actingAs($staff)
            ->getJson('/affiliates/tiktok-platform/sample-applications/sa_empty/fulfillments')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonCount(0, 'fulfillments');
    }

    public function test_creator_performance_inbox_rich_cards_and_affiliate_orders_financial_isolation(): void
    {
        $channel = $this->seedTikTokChannel();
        $owner = $this->createUser(UserRole::Owner, 'owner-orders-ext@junso.id');
        $staff = $this->createUser(UserRole::Karyawan, 'staff-orders-ext@junso.id');

        TikTokAffiliateOrder::query()->create([
            'channel_id' => $channel->id,
            'external_order_id' => 'TT-ORD-8801',
            'external_line_id' => 'L-1',
            'creator_username' => '@bima_skincare',
            'creator_username_normalized' => 'bima_skincare',
            'product_id' => '1732999888777',
            'product_name' => 'JUNSO Hair Powder',
            'seller_sku' => 'JUNSO-HP-01',
            'content_type' => 'VIDEO',
            'collaboration_type' => 'OPEN',
            'order_status' => 'COMPLETED',
            'quantity' => 2,
            'gross_amount' => 190000,
            'commission_rate_bps' => 1500,
            'estimated_commission' => 28500,
            'actual_commission' => 28500,
            'ordered_at' => now()->subDay(),
        ]);

        $sentPayloads = [];
        $capturedDiscoverBody = null;
        $capturedDiscoverQuery = null;
        $capturedMessagesQuery = null;

        Http::fake(function (Request $req) use (&$sentPayloads, &$capturedDiscoverBody, &$capturedDiscoverQuery, &$capturedMessagesQuery) {
            $url = $req->url();
            if (str_contains($url, '/marketplace_creators/search')) {
                $capturedDiscoverQuery = parse_url($url, PHP_URL_QUERY);
                $capturedDiscoverBody = json_decode($req->body(), true);

                return Http::response([
                    'code' => 0,
                    'data' => [
                        'next_page_token' => 'tok_page_2',
                        'search_key' => 'skey_abc',
                        'creators' => [
                            [
                                'creator_user_id' => 'u_creator_1',
                                'creator_open_id' => 'open_creator_1',
                                'username' => 'bima_skincare',
                                'follower_count' => 88000,
                                'avg_ec_video_view_count' => 21000,
                                'gmv' => ['amount' => '45000000'],
                            ],
                        ],
                    ],
                ]);
            }
            if (str_contains($url, '/marketplace_creators/u_creator_1')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'creator' => [
                            'creator_user_id' => 'u_creator_1',
                            'creator_open_id' => 'open_creator_1',
                            'username' => 'bima_skincare',
                            'follower_count' => 88000,
                            'avg_ec_video_view_count' => 21000,
                            'avg_ec_video_engagement_rate' => 0.065,
                            'sample_fulfillment_rate' => 0.92,
                            'brand_collaboration_count' => 18,
                            'gmv' => ['amount' => '45000000'],
                            'video_gpm' => ['amount' => '180000'],
                        ],
                    ],
                ]);
            }
            if ($req->method() === 'POST' && preg_match('#/affiliate_seller/202412/conversations/[^/?]+/messages#', $url) === 1) {
                $sentPayloads[] = json_decode($req->body(), true);

                return Http::response(['code' => 0, 'data' => ['message_id' => 'm_card_1']]);
            }
            if (str_contains($url, '/202412/conversatons/read')) {
                return Http::response(['code' => 0, 'message' => 'Success']);
            }
            if (str_contains($url, '/conversation/conv_101/messages')) {
                $capturedMessagesQuery = parse_url($url, PHP_URL_QUERY);

                return Http::response([
                    'code' => 0,
                    'data' => [
                        'messages' => [
                            [
                                'id' => 'm_sys',
                                'message_body' => [
                                    'id' => 'm_sys',
                                    'type' => 'NOTIFICATION',
                                    'content' => '{"content":"im_threshold_seller_five_before_respond"}',
                                    'create_time' => now()->timestamp,
                                ],
                            ],
                        ],
                    ],
                ]);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });

        // 1. Cari Kreator dengan filter demografi + paginasi (page_size wajib 20, GMV di-strip untuk Karyawan)
        $this->actingAs($staff)
            ->getJson('/affiliates/tiktok-platform/creators/discover?keyword=skincare&gender=MALE&age_segment=25-34&sort_by=GMV')
            ->assertOk()
            ->assertJsonPath('next_page_token', 'tok_page_2')
            ->assertJsonPath('search_key', 'skey_abc')
            ->assertJsonPath('creators.0.gmv', null);

        $this->assertStringContainsString('page_size=20', (string) $capturedDiscoverQuery);
        $this->assertSame([1], $capturedDiscoverBody['follower_demographics']['genders']);
        $this->assertSame(['25-34'], $capturedDiscoverBody['follower_demographics']['age_segments']);

        // 2. Detail Performa Kreator: Owner melihat GMV dan GPM; Karyawan nol Rupiah
        $this->actingAs($owner)
            ->getJson('/affiliates/tiktok-platform/creators/u_creator_1/performance')
            ->assertOk()
            ->assertJsonPath('creator.gmv', 45000000)
            ->assertJsonPath('creator.gpm', 180000)
            ->assertJsonPath('creator.engagement_rate_pct', 6.5);

        $this->actingAs($staff)
            ->getJson('/affiliates/tiktok-platform/creators/u_creator_1/performance')
            ->assertOk()
            ->assertJsonPath('creator.gmv', null)
            ->assertJsonPath('creator.gpm', null)
            ->assertJsonPath('creator.engagement_rate_pct', 6.5);

        // 3. Inbox: PRODUCT_CARD, TARGET_COLLABORATION_CARD, Mark Read, terjemahan kode sistem, dan Bantu Tulis AI
        $this->actingAs($staff)
            ->postJson('/affiliates/tiktok-platform/conversations/conv_101/messages', [
                'type' => 'PRODUCT_CARD',
                'product_id' => '1732999888777',
            ])
            ->assertOk();

        $this->actingAs($staff)
            ->postJson('/affiliates/tiktok-platform/conversations/conv_101/messages', [
                'type' => 'TARGET_COLLABORATION_CARD',
                'target_collaboration_id' => '7400999888777',
            ])
            ->assertOk();

        $this->assertSame('PRODUCT_CARD', $sentPayloads[0]['msg_type']);
        $this->assertSame('TARGET_COLLABORATION_CARD', $sentPayloads[1]['msg_type']);

        $this->actingAs($staff)
            ->postJson('/affiliates/tiktok-platform/conversations/conv_101/read')
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->actingAs($staff)
            ->getJson('/affiliates/tiktok-platform/conversations/conv_101/messages')
            ->assertOk()
            ->assertJsonPath('messages.0.sender_role', 'SYSTEM')
            ->assertJsonPath('messages.0.content', 'Info TikTok: Anda dapat mengirim hingga 5 pesan awal sebelum kreator membalas.');

        $this->assertStringContainsString('page_size=20', (string) $capturedMessagesQuery);

        $this->actingAs($staff)
            ->postJson('/affiliates/tiktok-platform/inbox/ai-reply', [
                'creator_name' => '@bima_skincare',
                'goal' => 'outreach',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        // 4. Tab 6 Pesanan Affiliate: Isolasi keuangan ketat antara Owner dan Karyawan
        $this->actingAs($owner)
            ->getJson('/affiliates/tiktok-platform/orders?status=COMPLETED&search=bima')
            ->assertOk()
            ->assertJsonPath('summary.total_orders', 1)
            ->assertJsonPath('summary.total_units', 2)
            ->assertJsonPath('summary.gmv', 190000)
            ->assertJsonPath('summary.commission', 28500)
            ->assertJsonPath('orders.0.gross_amount', 190000);

        $this->actingAs($staff)
            ->getJson('/affiliates/tiktok-platform/orders?status=COMPLETED&search=bima')
            ->assertOk()
            ->assertJsonPath('summary.total_orders', 1)
            ->assertJsonPath('summary.total_units', 2)
            ->assertJsonPath('summary.gmv', null)
            ->assertJsonPath('summary.commission', null)
            ->assertJsonPath('orders.0.gross_amount', null)
            ->assertJsonPath('orders.0.estimated_commission', null)
            ->assertJsonPath('orders.0.actual_commission', null);
    }

    public function test_affiliate_inbox_paginates_all_conversations_detects_seller_vs_creator_and_parses_rich_cards(): void
    {
        $channel = $this->seedTikTokChannel();
        $sku = MasterSku::query()->create([
            'sku' => 'JUNSO-FW-100',
            'name' => 'Junso Daily Face Cleanser',
            'product_name' => 'Junso Daily Face Cleanser',
            'is_active' => true,
            'is_sellable' => true,
            'stock_on_hand' => 40,
        ]);
        ChannelListing::query()->create([
            'channel_id' => $channel->id,
            'master_sku_id' => $sku->id,
            'external_product_id' => '1732555666777',
            'external_sku' => 'JUNSO-FW-100',
            'external_name' => 'Junso Daily Face Cleanser 100ml',
            'is_active' => true,
        ]);
        $staff = $this->createUser(UserRole::Karyawan, 'inbox-fix@junso.id');

        Http::fake(function (Request $req) {
            $url = $req->url();

            if (str_contains($url, '/conversations') && $req->method() === 'GET' && ! str_contains($url, '/messages')) {
                if (str_contains($url, 'page_token=tok_page_2')) {
                    return Http::response([
                        'code' => 0,
                        'data' => [
                            'has_more' => false,
                            'next_page_token' => '',
                            'conversations' => [
                                [
                                    'id' => 'conv_rich_2',
                                    'username' => 'haikal_creator',
                                    'creator_im_id' => '5847427805107077385',
                                    'avatar' => 'https://cdn.tiktok.test/av2.webp',
                                    'unread_count' => 1,
                                ],
                            ],
                        ],
                    ]);
                }

                return Http::response([
                    'code' => 0,
                    'data' => [
                        'has_more' => true,
                        'next_page_token' => 'tok_page_2',
                        'conversations' => [
                            [
                                'id' => 'conv_empty_1',
                                'username' => 'bladestore.id',
                                'creator_im_id' => '8681930733149556650',
                                'avatar' => 'https://cdn.tiktok.test/av1.webp',
                                'unread_count' => 0,
                            ],
                        ],
                    ],
                ]);
            }

            if (str_contains($url, '/conv_empty_1/messages')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'has_more' => false,
                        'next_page_token' => '',
                        'messages' => [
                            [
                                'conversation_index' => '1797912404348031',
                                'message_body' => [
                                    'id' => 'm_noti_1',
                                    'type' => 'NOTIFICATION',
                                    'sender_id' => '8681930733149556650',
                                    'content' => '{"content":"im_threshold_seller_five_before_respond"}',
                                    'create_time' => 1797912404,
                                ],
                            ],
                        ],
                    ],
                ]);
            }

            if (str_contains($url, '/conv_rich_2/messages')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'has_more' => true,
                        'next_page_token' => 'older_tok_1',
                        'messages' => [
                            [
                                'conversation_index' => '1786008583807304',
                                'message_body' => [
                                    'id' => 'm_sys',
                                    'type' => 'NOTIFICATION',
                                    'sender_id' => '5847427805107077385',
                                    'content' => '{"content":"im_threshold_seller_five_before_respond"}',
                                    'create_time' => 1786008583,
                                ],
                            ],
                            [
                                'conversation_index' => '1786008627881122',
                                'message_body' => [
                                    'id' => 'm_img',
                                    'type' => 'IMAGE',
                                    'sender_id' => '3078124394043966799',
                                    'content' => '{"height":"1350","url":"https://p16-oec-sg.ibyteimg.com/sample.jpeg","width":"1080"}',
                                    'create_time' => 1786008627,
                                ],
                            ],
                            [
                                'conversation_index' => '1786008628000001',
                                'message_body' => [
                                    'id' => 'm_collab',
                                    'type' => 'TARGET_COLLABORATION_CARD',
                                    'sender_id' => '3078124394043966799',
                                    'content' => '{"invitation_group_id":"7721973581912213269"}',
                                    'create_time' => 1786008628,
                                ],
                            ],
                            [
                                'conversation_index' => '1786008629000001',
                                'message_body' => [
                                    'id' => 'm_prod',
                                    'type' => 'PRODUCT_CARD',
                                    'sender_id' => '3078124394043966799',
                                    'content' => '{"product_id":"1732555666777"}',
                                    'create_time' => 1786008629,
                                ],
                            ],
                            [
                                'conversation_index' => '1786008632747940',
                                'message_body' => [
                                    'id' => 'm_reply',
                                    'type' => 'TEXT',
                                    'sender_id' => '5847427805107077385',
                                    'content' => '{"content":"Halo kak, boleh banget kirim sampelnya ya!"}',
                                    'create_time' => 1786008632,
                                ],
                            ],
                        ],
                    ],
                ]);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });

        // 1. Memuat seluruh halaman percakapan (page 1 + page 2).
        $this->actingAs($staff)
            ->getJson('/affiliates/tiktok-platform/conversations?status=ALL')
            ->assertOk()
            ->assertJsonPath('total_count', 2)
            ->assertJsonPath('conversations.0.creator_username', '@bladestore.id')
            ->assertJsonPath('conversations.1.creator_username', '@haikal_creator')
            ->assertJsonPath('conversations.1.creator_im_id', '5847427805107077385');

        // 2. Hydrate pratinjau pesan terakhir untuk kedua percakapan.
        $this->actingAs($staff)
            ->postJson('/affiliates/tiktok-platform/conversations/hydrate-previews', [
                'conversation_ids' => ['conv_empty_1', 'conv_rich_2'],
            ])
            ->assertOk()
            ->assertJsonPath('previews.conv_empty_1.has_real_messages', false)
            ->assertJsonPath('previews.conv_rich_2.has_real_messages', true)
            ->assertJsonPath('previews.conv_rich_2.creator_replied', true)
            ->assertJsonPath('previews.conv_rich_2.last_sender_role', 'CREATOR')
            ->assertJsonPath('previews.conv_rich_2.message_count', 4);

        // 3. Baca isi chat lengkap: deteksi SELLER vs CREATOR via sender_id, parsing IMAGE, TARGET_COLLABORATION_CARD, PRODUCT_CARD + SKU.
        $this->actingAs($staff)
            ->getJson('/affiliates/tiktok-platform/conversations/conv_rich_2/messages')
            ->assertOk()
            ->assertJsonPath('has_more', true)
            ->assertJsonPath('next_page_token', 'older_tok_1')
            ->assertJsonPath('messages.0.sender_role', 'SYSTEM')
            ->assertJsonPath('messages.1.sender_role', 'SELLER')
            ->assertJsonPath('messages.1.image_url', 'https://p16-oec-sg.ibyteimg.com/sample.jpeg')
            ->assertJsonPath('messages.2.sender_role', 'SELLER')
            ->assertJsonPath('messages.2.card.kind', 'target_collaboration')
            ->assertJsonPath('messages.2.card.id', '7721973581912213269')
            ->assertJsonPath('messages.3.sender_role', 'SELLER')
            ->assertJsonPath('messages.3.card.kind', 'product')
            ->assertJsonPath('messages.3.card.title', 'Junso Daily Face Cleanser 100ml')
            ->assertJsonPath('messages.3.card.sku', 'JUNSO-FW-100')
            ->assertJsonPath('messages.4.sender_role', 'CREATOR')
            ->assertJsonPath('messages.4.content', 'Halo kak, boleh banget kirim sampelnya ya!');
    }
}
