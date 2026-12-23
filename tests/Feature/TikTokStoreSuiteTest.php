<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\ContentPost;
use App\Models\CrmSetting;
use App\Models\DailyTaskMessage;
use App\Models\MasterSku;
use App\Models\QcComplaint;
use App\Models\User;
use App\Services\Not\NotGroupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TikTokStoreSuiteTest extends TestCase
{
    use RefreshDatabase;

    private function seedTikTokChannel(): Channel
    {
        CrmSetting::set('tiktok_app_key', 'suite_key');
        CrmSetting::set('tiktok_app_secret', 'suite_secret');

        return Channel::query()->create([
            'code' => ChannelCode::TikTok,
            'name' => 'TikTok Shop',
            'mode' => 'live',
            'is_active' => true,
            'shop_name' => 'JUNSO STORE',
            'external_shop_id' => '7495735912345678901',
            'access_token' => 'live_token_suite',
            'refresh_token' => 'live_refresh_suite',
            'token_expires_at' => now()->addDays(5),
            'credentials' => [
                'shop_cipher' => 'ROW_suite_cipher',
                'granted_scopes' => [
                    'seller.product.basic',
                    'seller.product.write',
                    'data.shop_analytics.public.read',
                    'data.bestselling.public.read',
                    'seller.return_refund.basic',
                    'seller.affiliate_collaboration.read',
                ],
            ],
        ]);
    }

    private function makeUser(UserRole $role, string $email): User
    {
        return User::query()->create([
            'name' => ucfirst($role->value).' Suite',
            'email' => $email,
            'role' => $role,
            'password' => 'SuitePass1234!',
        ]);
    }

    public function test_product_editor_ai_copywriter_and_rbac_on_tiktok_partial_edit(): void
    {
        $channel = $this->seedTikTokChannel();
        $owner = $this->makeUser(UserRole::Owner, 'owner-suite-prod@junso.id');
        $staff = $this->makeUser(UserRole::Karyawan, 'staff-suite-prod@junso.id');

        $sku = MasterSku::query()->create([
            'sku' => 'JUNSO-SUN-50',
            'name' => 'Junso Sun Shield Spray 50ml',
            'product_name' => 'Junso Sun Shield Spray 50ml',
            'stock_on_hand' => 80,
            'safety_buffer' => 10,
            'is_active' => true,
            'is_sellable' => true,
        ]);
        ChannelListing::query()->create([
            'channel_id' => $channel->id,
            'master_sku_id' => $sku->id,
            'external_product_id' => '1734839973084890919',
            'external_sku' => 'JUNSO-SUN-50',
            'external_name' => 'Junso Sun Shield Spray 50ml',
            'is_active' => true,
        ]);

        $capturedEdit = null;
        Http::fake(function (Request $req) use (&$capturedEdit) {
            $url = $req->url();
            if (str_contains($url, '/product/202309/products/1734839973084890919/partial_edit')) {
                $capturedEdit = json_decode($req->body(), true);

                return Http::response(['code' => 0, 'message' => 'Success']);
            }
            if (str_contains($url, '/product/202309/products/1734839973084890919')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'id' => '1734839973084890919',
                        'title' => 'Junso Sun Shield Spray 50ml',
                        'description' => '<p>Sunscreen spray ringan untuk pria aktif.</p>',
                        'status' => 'ACTIVATE',
                        'is_cod_allowed' => true,
                        'brand' => ['name' => 'JUNSO'],
                        'package_weight' => ['value' => '120', 'unit' => 'GRAM'],
                        'skus' => [
                            [
                                'id' => 'sku_1',
                                'seller_sku' => 'JUNSO-SUN-50',
                                'price' => ['sale_price' => '129000'],
                                'inventory' => [['quantity' => 80]],
                            ],
                        ],
                    ],
                ]);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });

        // Karyawan bisa membaca detail produk namun harga SKU wajib null, dan tidak boleh push edit
        $this->actingAs($staff)->getJson('/tiktok-suite/products/1734839973084890919')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('product.title', 'Junso Sun Shield Spray 50ml')
            ->assertJsonPath('product.skus.0.price', null);

        $this->actingAs($staff)->postJson('/tiktok-suite/products/1734839973084890919', [
            'title' => 'Tidak Boleh',
        ])->assertForbidden();

        // Bantu Tulis AI menyusun judul SEO, HTML deskripsi, poin keunggulan, dan hook video
        $this->actingAs($owner)->postJson('/tiktok-suite/products/ai-copy', [
            'title' => 'Junso Sun Shield Spray 50ml',
            'focus_notes' => 'tahan keringat dan tidak lengket untuk motoran',
        ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonStructure(['seo_title', 'description_html', 'bullet_highlights', 'video_hooks']);

        // Owner menyimpan perubahan judul dan deskripsi -> dikirim via partial_edit & sinkron nama listing lokal
        $this->actingAs($owner)->postJson('/tiktok-suite/products/1734839973084890919', [
            'title' => 'JUNSO Sun Shield Spray SPF 50 50ml Anti Lengket',
            'description' => '<p>Perlindungan UV harian khusus pria aktif.</p><script>alert(1)</script>',
            'package_weight_value' => 125,
            'package_weight_unit' => 'GRAM',
            'is_cod_allowed' => true,
        ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame('JUNSO Sun Shield Spray SPF 50 50ml Anti Lengket', $capturedEdit['title']);
        $this->assertStringNotContainsString('<script>', (string) $capturedEdit['description']);
        $this->assertDatabaseHas('channel_listings', [
            'external_product_id' => '1734839973084890919',
            'external_name' => 'JUNSO Sun Shield Spray SPF 50 50ml Anti Lengket',
        ]);
    }

    public function test_shop_and_product_analytics_with_ai_diagnosis_and_financial_isolation(): void
    {
        $channel = $this->seedTikTokChannel();
        $owner = $this->makeUser(UserRole::Owner, 'owner-suite-an@junso.id');
        $staff = $this->makeUser(UserRole::Karyawan, 'staff-suite-an@junso.id');

        $sku = MasterSku::query()->create([
            'sku' => 'JUNSO-FW-100',
            'name' => 'JUNSO Face Wash 100ml',
            'product_name' => 'JUNSO Face Wash 100ml',
            'stock_on_hand' => 50,
            'safety_buffer' => 10,
            'is_active' => true,
            'is_sellable' => true,
        ]);
        ChannelListing::query()->create([
            'channel_id' => $channel->id,
            'master_sku_id' => $sku->id,
            'external_product_id' => '1738755737885968167',
            'external_sku' => 'JUNSO-FW-100',
            'external_name' => 'JUNSO Face Wash 100ml',
            'is_active' => true,
        ]);

        Http::fake([
            '*/analytics/202405/shop/performance*' => Http::response([
                'code' => 0,
                'data' => [
                    'latest_available_date' => '2026-12-22',
                    'performance' => [
                        'intervals' => [[
                            'start_date' => '2026-12-09',
                            'end_date' => '2026-12-22',
                            'product_impressions' => 3829,
                            'product_page_views' => 101,
                            'avg_product_page_visitors' => 8,
                            'buyers' => 2,
                            'orders' => 2,
                            'units_sold' => 3,
                            'gmv' => ['amount' => '1211430.00', 'currency' => 'IDR'],
                            'avg_order_value' => ['amount' => '605715.00', 'currency' => 'IDR'],
                            'refunds' => ['amount' => '0.00', 'currency' => 'IDR'],
                            'cancellations_and_returns' => 0,
                            'product_impression_breakdowns' => [
                                ['type' => 'LIVE', 'amount' => 1995],
                                ['type' => 'VIDEO', 'amount' => 99],
                                ['type' => 'PRODUCT_CARD', 'amount' => 1735],
                            ],
                            'product_page_view_breakdowns' => [
                                ['type' => 'LIVE', 'amount' => 45],
                                ['type' => 'VIDEO', 'amount' => 5],
                                ['type' => 'PRODUCT_CARD', 'amount' => 51],
                            ],
                            'gmv_breakdowns' => [
                                ['type' => 'LIVE', 'amount' => '1211430.00'],
                                ['type' => 'VIDEO', 'amount' => '0.00'],
                                ['type' => 'PRODUCT_CARD', 'amount' => '0.00'],
                            ],
                        ]],
                        'comparison_intervals' => [],
                    ],
                ],
            ]),
            '*/analytics/202405/shop_products/performance*' => Http::response([
                'code' => 0,
                'data' => [
                    'products' => [[
                        'id' => 1738755737885968167,
                        'click_through_rate' => '0.0123',
                        'orders' => 2,
                        'units_sold' => 3,
                        'gmv' => ['amount' => '548430.00', 'currency' => 'IDR'],
                    ]],
                ],
            ]),
        ]);

        // Owner melihat GMV toko dan GMV produk
        $this->actingAs($owner)->getJson('/tiktok-suite/analytics?days=14')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('shop.impressions', 3829)
            ->assertJsonPath('shop.gmv', 1211430)
            ->assertJsonPath('products.0.click_through_rate_pct', 1.23)
            ->assertJsonPath('products.0.gmv', 548430);

        // Karyawan melihat trafik dan CTR, nol Rupiah (gmv wajib null)
        $this->actingAs($staff)->getJson('/tiktok-suite/analytics?days=14')
            ->assertOk()
            ->assertJsonPath('shop.impressions', 3829)
            ->assertJsonPath('shop.gmv', null)
            ->assertJsonPath('shop.avg_order_value', null)
            ->assertJsonPath('shop.gmv_by_source', null)
            ->assertJsonPath('products.0.gmv', null);

        // Diagnosis AI berjalan sukses dan menghasilkan rencana aksi
        $this->actingAs($owner)->postJson('/tiktok-suite/analytics/diagnose', ['days' => 14])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonStructure(['diagnosis' => ['headline', 'strengths', 'bottlenecks', 'action_plan']]);
    }

    public function test_returns_sync_to_qc_without_duplicates_and_creator_sample_reminder_to_asisten_junso(): void
    {
        $this->seedTikTokChannel();
        $owner = $this->makeUser(UserRole::Owner, 'owner-suite-qc@junso.id');
        $staff = $this->makeUser(UserRole::Karyawan, 'staff-suite-qc@junso.id');

        // 1 kreator yang sudah mengunggah video promosi di TikTok
        ContentPost::query()->create([
            'platform' => 'tiktok',
            'source' => 'api',
            'title' => 'Review JUNSO Face Wash',
            'url' => 'https://www.tiktok.com/@kreator_rajin/video/7400111222333',
            'views' => 4500,
            'likes' => 120,
            'posted_at' => now()->subDays(2),
        ]);

        Http::fake([
            '*/return_refund/202309/returns/search*' => Http::response([
                'code' => 0,
                'data' => [
                    'return_orders' => [[
                        'return_id' => 'RET99001',
                        'order_id' => '5771000222333',
                        'return_status' => 'AWAITING_SELLER_RESPONSE',
                        'return_type' => 'RETURN_AND_REFUND',
                        'return_reason_text' => 'Botol rusak bocor saat diterima',
                        'create_time' => now()->subDay()->timestamp,
                        'refund_amount' => ['refund_total' => '89000'],
                        'return_line_items' => [[
                            'seller_sku' => 'JUNSO-FW-100',
                            'product_name' => 'JUNSO Face Wash 100ml',
                            'quantity' => 1,
                        ]],
                    ]],
                ],
            ]),
            '*/return_refund/202309/cancellations/search*' => Http::response([
                'code' => 0,
                'data' => [
                    'cancellations' => [[
                        'cancel_id' => 'CAN88001',
                        'order_id' => '5771000222444',
                        'cancel_status' => 'CANCELLATION_REQUEST_COMPLETE',
                        'cancel_reason_text' => 'Buyer changed mind',
                        'create_time' => now()->subDays(2)->timestamp,
                        'refund_amount' => ['refund_total' => '75000'],
                        'cancel_line_items' => [[
                            'seller_sku' => 'JUNSO-HP-01',
                            'product_name' => 'JUNSO Hair Powder',
                            'quantity' => 1,
                        ]],
                    ]],
                ],
            ]),
            '*/sample_applications/search*' => Http::response([
                'code' => 0,
                'data' => [
                    'sample_applications' => [
                        [
                            'id' => 'SA_OVERDUE_1',
                            'status' => 'CONTENT_PENDING',
                            'create_time' => now()->subDays(10)->timestamp,
                            'creator' => [
                                'username' => 'kreator_telat',
                                'creator_open_id' => 'open_telat_123',
                                'follower_count' => 12000,
                                'ec_video_view' => 900,
                            ],
                            'product' => [
                                'id' => '1734839973084890919',
                                'title' => 'JUNSO Sun Shield Spray 50ml',
                            ],
                        ],
                        [
                            'id' => 'SA_DONE_2',
                            'status' => 'SHIPPED',
                            'create_time' => now()->subDays(5)->timestamp,
                            'creator' => [
                                'username' => 'kreator_rajin',
                                'creator_open_id' => 'open_rajin_456',
                                'follower_count' => 25000,
                                'ec_video_view' => 4500,
                            ],
                            'product' => [
                                'id' => '1738755737885968167',
                                'title' => 'JUNSO Face Wash 100ml',
                            ],
                        ],
                    ],
                ],
            ]),
        ]);

        // Retur list: refund_amount null untuk Karyawan, tampil untuk Owner
        $this->actingAs($staff)->getJson('/tiktok-suite/returns?days=30')
            ->assertOk()
            ->assertJsonPath('items.0.refund_amount', null);

        $this->actingAs($owner)->getJson('/tiktok-suite/returns?days=30')
            ->assertOk()
            ->assertJsonPath('items.0.refund_amount', 89000);

        // Sinkron pertama masuk 2 baris ke qc_complaints (rusak & lainnya)
        $this->actingAs($staff)->postJson('/tiktok-suite/returns/sync-qc', ['days' => 30])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('created', 2)
            ->assertJsonPath('skipped', 0);

        $this->assertDatabaseHas('qc_complaints', [
            'batch_code' => 'TT-RET-RET99001',
            'channel' => 'tiktok',
            'category' => 'rusak',
            'status' => 'terbuka',
        ]);

        // Sinkron kedua tidak menduplikasi data
        $this->actingAs($staff)->postJson('/tiktok-suite/returns/sync-qc', ['days' => 30])
            ->assertOk()
            ->assertJsonPath('created', 0)
            ->assertJsonPath('skipped', 2);
        $this->assertSame(2, QcComplaint::query()->where('channel', 'tiktok')->count());

        // Pantauan Konten Kreator: kreator_telat terdeteksi content_pending + overdue, kreator_rajin completed (1 video cocok)
        $this->actingAs($staff)->getJson('/tiktok-suite/creator-content')
            ->assertOk()
            ->assertJsonPath('summary.content_pending', 1)
            ->assertJsonPath('summary.overdue_content', 1)
            ->assertJsonPath('summary.completed', 1)
            ->assertJsonPath('items.0.creator_username', '@kreator_telat')
            ->assertJsonPath('items.0.overdue', true);

        // Kirim pengingat sampel belum upload video ke grup NOT Asisten Junso
        $this->actingAs($owner)->postJson('/tiktok-suite/creator-content/remind')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('sent', true)
            ->assertJsonPath('pending_count', 1);

        $dailyRoom = app(NotGroupService::class)->room(NotGroupService::DAILY);
        $this->assertNotNull($dailyRoom);
        $this->assertTrue(
            DailyTaskMessage::query()
                ->where('daily_task_id', $dailyRoom->id)
                ->where('message', 'like', '%@kreator_telat%')
                ->exists()
        );
    }
}
