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

        Http::fake(function (Request $req) use (&$sentMessageBody) {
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
            if (str_contains($url, '/messages/send')) {
                $sentMessageBody = json_decode($req->body(), true);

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

        $this->assertSame('conv_101', $sentMessageBody['conversation_id']);
        $this->assertSame('TEXT', $sentMessageBody['type']);

        // 5. Endpoint live-counts untuk badge real-time langsung di semua Beranda Dashboard
        $this->actingAs($staff)->getJson('/affiliates/tiktok-platform/live-counts?fresh=1')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('samples_total', 1)
            ->assertJsonPath('samples_pending', 1)
            ->assertJsonPath('inbox_total', 1)
            ->assertJsonPath('inbox_unread', 1);
    }
}
