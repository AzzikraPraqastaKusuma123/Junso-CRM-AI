<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\RfmSegment;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\AccurateSyncRecord;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\CrmCustomer;
use App\Models\CrmSetting;
use App\Models\ErpExpense;
use App\Models\InventoryMovement;
use App\Models\LiveSession;
use App\Models\LoyaltyClaim;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\OmnichannelOrderItem;
use App\Models\QcComplaint;
use App\Models\QcPackage;
use App\Models\RetentionCampaign;
use App\Models\ReturnInspection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EnterpriseGrowthOpsTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(UserRole $role, string $email): User
    {
        return User::query()->create([
            'name' => ucfirst($role->value).' User',
            'email' => $email,
            'role' => $role,
            'password' => 'StrongPass1234!',
        ]);
    }

    private function seedTikTokChannel(): Channel
    {
        CrmSetting::set('tiktok_app_key', 'tt_key');
        CrmSetting::set('tiktok_app_secret', 'tt_secret');

        return Channel::query()->create([
            'code' => ChannelCode::TikTok,
            'name' => 'TikTok Shop',
            'mode' => 'live',
            'is_active' => true,
            'shop_name' => 'JUNSO STORE',
            'external_shop_id' => '7495735912345678901',
            'access_token' => 'tt_access_token',
            'refresh_token' => 'tt_refresh_token',
            'token_expires_at' => now()->addDays(5),
            'credentials' => ['shop_cipher' => 'ROW_cipher_test'],
        ]);
    }

    private function seedShopeeChannel(): Channel
    {
        CrmSetting::set('shopee_partner_id', '2009999');
        CrmSetting::set('shopee_partner_key', 'shopee_secret_key');

        return Channel::query()->create([
            'code' => ChannelCode::Shopee,
            'name' => 'Shopee',
            'mode' => 'live',
            'is_active' => true,
            'shop_name' => 'JUNSO Official Shopee',
            'external_shop_id' => '99887766',
            'access_token' => 'sh_access_token',
            'refresh_token' => 'sh_refresh_token',
            'token_expires_at' => now()->addHours(4),
        ]);
    }

    public function test_flow1_omnichannel_cs_tiktok_shopee_wa_and_ai_reply(): void
    {
        $tt = $this->seedTikTokChannel();
        $this->seedShopeeChannel();
        $staff = $this->makeUser(UserRole::Karyawan, 'cs-staff@junso.id');

        OmnichannelOrder::query()->create([
            'channel_id' => $tt->id,
            'external_order_id' => 'TT-UNPAID-1',
            'order_number' => 'TT-UNPAID-1',
            'status_unified' => UnifiedOrderStatus::Unpaid,
            'status_raw' => 'UNPAID',
            'buyer_name' => 'Budi Santoso',
            'buyer_phone' => '081234567890',
            'gross_amount' => 129000,
            'net_payout' => 120000,
            'ordered_at' => now(),
        ]);

        Http::fake(function (Request $req) {
            $url = $req->url();
            if (str_contains($url, '/customer_service/202309/conversations/conv_tt_1/messages')) {
                if ($req->method() === 'POST') {
                    return Http::response(['code' => 0, 'data' => ['message_id' => 'msg_tt_out_1']]);
                }

                return Http::response([
                    'code' => 0,
                    'data' => [
                        'messages' => [[
                            'id' => 'msg_tt_in_1',
                            'sender' => ['role' => 'BUYER', 'name' => 'Andi'],
                            'content' => json_encode(['content' => 'Kak facewash ready?']),
                            'create_time' => now()->timestamp,
                        ]],
                    ],
                ]);
            }
            if (str_contains($url, '/customer_service/202309/conversations')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'conversations' => [[
                            'id' => 'conv_tt_1',
                            'participants' => [['role' => 'BUYER', 'user_id' => 'buyer_1', 'nickname' => 'Andi']],
                            'unread_count' => 1,
                            'latest_message' => ['content' => json_encode(['content' => 'Kak facewash ready?'])],
                            'update_time' => now()->timestamp,
                        ]],
                    ],
                ]);
            }
            if (str_contains($url, '/api/v2/sellerchat/get_conversation_list')) {
                return Http::response([
                    'error' => '',
                    'response' => [
                        'conversations' => [[
                            'conversation_id' => 'conv_sh_1',
                            'to_id' => 554433,
                            'to_name' => 'Rina Shopee',
                            'unread_count' => 2,
                            'latest_message_content' => ['text' => 'Bisa kirim hari ini?'],
                            'last_message_timestamp' => now()->timestamp,
                        ]],
                    ],
                ]);
            }
            if (str_contains($url, '/api/v2/sellerchat/get_message')) {
                return Http::response([
                    'error' => '',
                    'response' => [
                        'messages' => [[
                            'message_id' => 'sh_m_1',
                            'from_shop_id' => 0,
                            'content' => ['text' => 'Bisa kirim hari ini?'],
                            'created_timestamp' => now()->timestamp,
                        ]],
                    ],
                ]);
            }
            if (str_contains($url, '/api/v2/sellerchat/send_message')) {
                return Http::response(['error' => '', 'response' => ['message_id' => 'sh_out_1']]);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });

        $this->actingAs($staff)->getJson('/cs/tiktok/conversations')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('conversations.0.buyer_name', 'Andi');

        $this->actingAs($staff)->getJson('/cs/tiktok/conversations/conv_tt_1/messages')
            ->assertOk()
            ->assertJsonPath('messages.0.content', 'Kak facewash ready?');

        $this->actingAs($staff)->postJson('/cs/tiktok/conversations/conv_tt_1/reply', ['content' => 'Ready Kak, silakan checkout!'])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->actingAs($staff)->getJson('/cs/shopee/conversations')
            ->assertOk()
            ->assertJsonPath('conversations.0.buyer_name', 'Rina Shopee');

        $this->actingAs($staff)->postJson('/cs/shopee/reply', ['to_id' => '554433', 'content' => 'Bisa Kak sebelum jam 16.00 WIB.'])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->actingAs($staff)->getJson('/cs/whatsapp/queue?type=unpaid')
            ->assertOk()
            ->assertJsonPath('items.0.order_number', 'TT-UNPAID-1');

        $this->actingAs($staff)->postJson('/cs/ai-reply', [
            'channel' => 'TikTok Shop',
            'buyer_name' => 'Andi',
            'last_message' => 'Kak facewash ready?',
        ])->assertOk()->assertJsonPath('ok', true);
    }

    public function test_flow2_batch_shipping_labels_and_packing_scan_verification(): void
    {
        $tt = $this->seedTikTokChannel();
        $staff = $this->makeUser(UserRole::Karyawan, 'packer@junso.id');

        $sku = MasterSku::query()->create([
            'sku' => 'JUNSO-FW-100',
            'barcode' => '8991234567890',
            'name' => 'JUNSO Facewash 100ml',
            'product_name' => 'JUNSO Facewash 100ml',
            'stock_on_hand' => 50,
            'safety_buffer' => 5,
            'is_active' => true,
            'is_sellable' => true,
        ]);

        $order = OmnichannelOrder::query()->create([
            'channel_id' => $tt->id,
            'external_order_id' => 'ORD-SCAN-01',
            'order_number' => 'ORD-SCAN-01',
            'status_unified' => UnifiedOrderStatus::ReadyToShip,
            'status_raw' => 'AWAITING_COLLECTION',
            'buyer_name' => 'Dimas Pratama',
            'shipping_city' => 'Jakarta Selatan',
            'airwaybill_number' => 'JX9988776655',
            'gross_amount' => 180000,
            'net_payout' => 165000,
            'ordered_at' => now(),
        ]);

        OmnichannelOrderItem::query()->create([
            'omnichannel_order_id' => $order->id,
            'master_sku_id' => $sku->id,
            'sku' => 'JUNSO-FW-100',
            'product_name' => 'JUNSO Facewash 100ml',
            'qty' => 2,
            'unit_price' => 90000,
            'line_total' => 180000,
        ]);

        // Batch shipping labels page renders cleanly
        $this->actingAs($staff)->get('/orders/shipping-labels?ids='.$order->id)
            ->assertOk();

        // Scan lookup by AWB finds order and items
        $this->actingAs($staff)->getJson('/orders/packing-scan/lookup?code=JX9988776655')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('order.order_number', 'ORD-SCAN-01')
            ->assertJsonPath('order.items.0.qty', 2);

        // Wrong qty rejected (anti salah kirim)
        $this->actingAs($staff)->postJson("/orders/{$order->id}/packing-scan/verify", [
            'scanned_awb' => 'JX9988776655',
            'scanned_counts' => ['JUNSO-FW-100' => 1],
        ])->assertStatus(422)->assertJsonPath('ok', false);

        // Exact barcode count passes & creates QcPackage
        $this->actingAs($staff)->postJson("/orders/{$order->id}/packing-scan/verify", [
            'scanned_awb' => 'JX9988776655',
            'scanned_counts' => ['8991234567890' => 2],
        ])->assertOk()->assertJsonPath('ok', true);

        $this->assertDatabaseHas('qc_packages', [
            'omnichannel_order_id' => $order->id,
            'awb_scanned' => 'JX9988776655',
            'physical_check' => 'lolos',
        ]);
    }

    public function test_flow3_shopee_returns_sync_restock_writeoff_and_financial_isolation(): void
    {
        $this->seedShopeeChannel();
        $owner = $this->makeUser(UserRole::Owner, 'owner-ret@junso.id');
        $staff = $this->makeUser(UserRole::Karyawan, 'staff-ret@junso.id');

        $sku = MasterSku::query()->create([
            'sku' => 'JUNSO-TONER',
            'name' => 'JUNSO Calming Toner',
            'product_name' => 'JUNSO Calming Toner',
            'cost_price' => 35000,
            'stock_on_hand' => 20,
            'safety_buffer' => 5,
            'is_active' => true,
            'is_sellable' => true,
        ]);

        Http::fake(function (Request $req) {
            if (str_contains($req->url(), '/api/v2/returns/get_return_list')) {
                return Http::response([
                    'error' => '',
                    'response' => [
                        'more' => false,
                        'return' => [
                            [
                                'return_sn' => 'RET-SH-101',
                                'order_sn' => 'SH-ORD-101',
                                'status' => 'ACCEPTED',
                                'reason' => 'Berubah pikiran',
                                'refund_amount' => 95000,
                                'create_time' => now()->timestamp,
                                'item' => [['item_sku' => 'JUNSO-TONER', 'name' => 'JUNSO Calming Toner', 'amount' => 2]],
                            ],
                            [
                                'return_sn' => 'RET-SH-102',
                                'order_sn' => 'SH-ORD-102',
                                'status' => 'ACCEPTED',
                                'reason' => 'Botol bocor saat pengiriman',
                                'refund_amount' => 95000,
                                'create_time' => now()->timestamp,
                                'item' => [['item_sku' => 'JUNSO-TONER', 'name' => 'JUNSO Calming Toner', 'amount' => 1]],
                            ],
                        ],
                    ],
                ]);
            }

            return Http::response(['error' => '', 'response' => []]);
        });

        // Sync Shopee returns (and verify dedup on second call)
        $this->actingAs($staff)->postJson('/qc/returns/sync-shopee', ['days' => 14])
            ->assertOk()
            ->assertJsonPath('synced', 2);

        $this->actingAs($staff)->postJson('/qc/returns/sync-shopee', ['days' => 14])
            ->assertOk()
            ->assertJsonPath('synced', 0);

        $this->assertSame(2, QcComplaint::query()->count());
        $this->assertSame(2, ReturnInspection::query()->count());

        $retGood = ReturnInspection::query()->where('external_return_id', 'shopee:RET-SH-101')->firstOrFail();
        $retDamaged = ReturnInspection::query()->where('external_return_id', 'shopee:RET-SH-102')->firstOrFail();

        // 1. Layak jual (Restock) -> +2 pcs ke MasterSku + InventoryMovement
        $this->actingAs($staff)->postJson("/qc/returns/{$retGood->id}/decide", [
            'condition' => 'good',
            'disposition' => 'restocked',
            'notes' => 'Segel plastik masih utuh',
        ])->assertOk()->assertJsonPath('disposition', 'restocked');

        $this->assertSame(22, (int) $sku->fresh()->stock_on_hand);
        $this->assertDatabaseHas('inventory_movements', [
            'master_sku_id' => $sku->id,
            'delta' => 2,
            'source' => 'return_restock',
        ]);

        // Double inspection blocked
        $this->actingAs($staff)->postJson("/qc/returns/{$retGood->id}/decide", [
            'condition' => 'good',
            'disposition' => 'restocked',
        ])->assertStatus(422);

        // 2. Rusak (Write-Off) -> kerugian HPP 35.000 x 1 masuk ErpExpense
        $this->actingAs($staff)->postJson("/qc/returns/{$retDamaged->id}/decide", [
            'condition' => 'damaged',
            'disposition' => 'write_off',
            'notes' => 'Botol pecah',
        ])->assertOk()->assertJsonPath('disposition', 'write_off');

        $this->assertDatabaseHas('erp_expenses', [
            'category' => 'return_write_off',
            'amount' => 35000,
        ]);

        // 3. Financial isolation: Karyawan sees null HPP/loss, Owner sees 35000
        $this->actingAs($staff)->getJson('/qc/returns')
            ->assertOk()
            ->assertJsonPath('summary.total_loss', null)
            ->assertJsonPath('items.0.loss_amount', null);

        $this->actingAs($owner)->getJson('/qc/returns')
            ->assertOk()
            ->assertJsonPath('summary.total_loss', 35000);
    }

    public function test_flow4_shopee_store_suite_editor_rbac_analytics_and_ams(): void
    {
        $sh = $this->seedShopeeChannel();
        $owner = $this->makeUser(UserRole::Owner, 'owner-sh@junso.id');
        $staff = $this->makeUser(UserRole::Karyawan, 'staff-sh@junso.id');

        $sku = MasterSku::query()->create([
            'sku' => 'JUNSO-SERUM',
            'name' => 'JUNSO Acne Serum',
            'product_name' => 'JUNSO Acne Serum',
            'stock_on_hand' => 40,
            'safety_buffer' => 5,
            'is_active' => true,
            'is_sellable' => true,
        ]);
        ChannelListing::query()->create([
            'channel_id' => $sh->id,
            'master_sku_id' => $sku->id,
            'external_product_id' => '9001122',
            'external_sku' => 'JUNSO-SERUM',
            'external_name' => 'JUNSO Acne Serum',
            'is_active' => true,
        ]);

        $order = OmnichannelOrder::query()->create([
            'channel_id' => $sh->id,
            'external_order_id' => 'SH-PAID-1',
            'order_number' => 'SH-PAID-1',
            'status_unified' => UnifiedOrderStatus::Completed,
            'status_raw' => 'COMPLETED',
            'buyer_name' => 'Fajar',
            'gross_amount' => 250000,
            'net_payout' => 225000,
            'ordered_at' => now()->subDays(2),
        ]);
        OmnichannelOrderItem::query()->create([
            'omnichannel_order_id' => $order->id,
            'master_sku_id' => $sku->id,
            'sku' => 'JUNSO-SERUM',
            'product_name' => 'JUNSO Acne Serum',
            'qty' => 2,
            'unit_price' => 125000,
            'line_total' => 250000,
        ]);

        Http::fake(function (Request $req) {
            $url = $req->url();
            if (str_contains($url, '/api/v2/product/get_item_base_info')) {
                return Http::response([
                    'error' => '',
                    'response' => [
                        'item_list' => [[
                            'item_id' => 9001122,
                            'item_name' => 'JUNSO Acne Serum',
                            'description' => 'Serum wajah pria anti jerawat.',
                            'item_sku' => 'JUNSO-SERUM',
                            'item_status' => 'NORMAL',
                        ]],
                    ],
                ]);
            }
            if (str_contains($url, '/api/v2/product/update_item')) {
                return Http::response(['error' => '', 'response' => ['item_id' => 9001122]]);
            }
            if (str_contains($url, '/api/v2/ams/get_open_campaign_added_product')) {
                return Http::response([
                    'error' => '',
                    'response' => [
                        'list' => [[
                            'campaign_id' => 'AMS-1',
                            'campaign_name' => 'Komisi Terbuka JUNSO',
                            'status' => 'ONGOING',
                            'commission_rate' => 10,
                            'order_count' => 18,
                        ]],
                    ],
                ]);
            }

            return Http::response(['error' => '', 'response' => []]);
        });

        // Karyawan blocked from pushing edit to Shopee API (403)
        $this->actingAs($staff)->postJson('/shopee-suite/products/9001122', [
            'item_name' => 'JUNSO Acne Serum BPOM Pria',
            'description' => 'Deskripsi lengkap produk serum anti jerawat pria JUNSO resmi BPOM.',
        ])->assertForbidden();

        // Owner allowed to push edit to Shopee API (200)
        $this->actingAs($owner)->postJson('/shopee-suite/products/9001122', [
            'item_name' => 'JUNSO Acne Serum BPOM Pria',
            'description' => 'Deskripsi lengkap produk serum anti jerawat pria JUNSO resmi BPOM.',
        ])->assertOk()->assertJsonPath('ok', true);

        // Analytics financial isolation
        $this->actingAs($staff)->getJson('/shopee-suite/analytics?days=30')
            ->assertOk()
            ->assertJsonPath('summary.units', 2)
            ->assertJsonPath('summary.gmv', null);

        $this->actingAs($owner)->getJson('/shopee-suite/analytics?days=30')
            ->assertOk()
            ->assertJsonPath('summary.gmv', 250000);

        // AMS Affiliate campaigns
        $this->actingAs($owner)->getJson('/shopee-suite/affiliate')
            ->assertOk()
            ->assertJsonPath('campaigns.0.campaign_id', 'AMS-1');
    }

    public function test_flow5_tiktok_ads_api_and_blended_roas_owner_only(): void
    {
        $tt = $this->seedTikTokChannel();
        $owner = $this->makeUser(UserRole::Owner, 'owner-ads@junso.id');
        $staff = $this->makeUser(UserRole::Karyawan, 'staff-ads@junso.id');
        $admin = $this->makeUser(UserRole::Administrator, 'admin-ads@junso.id');

        CrmSetting::set('tiktok_ads_advertiser_id', '739000111222');
        CrmSetting::set('tiktok_ads_access_token', 'tt_ads_token_live');

        OmnichannelOrder::query()->create([
            'channel_id' => $tt->id,
            'external_order_id' => 'ORD-ADS-1',
            'order_number' => 'ORD-ADS-1',
            'status_unified' => UnifiedOrderStatus::Completed,
            'status_raw' => 'COMPLETED',
            'buyer_name' => 'Rizky',
            'gross_amount' => 1000000,
            'net_payout' => 900000,
            'ordered_at' => now()->subDay(),
        ]);

        Http::fake([
            'https://business-api.tiktok.com/open_api/v1.3/report/integrated/get/*' => Http::response([
                'code' => 0,
                'data' => [
                    'list' => [[
                        'dimensions' => [
                            'campaign_id' => 'camp_gmv_1',
                            'stat_time_day' => now()->toDateString().' 00:00:00',
                        ],
                        'metrics' => [
                            'campaign_name' => 'GMV Max JUNSO Facewash',
                            'spend' => '200000',
                            'impressions' => '25000',
                            'clicks' => '450',
                            'conversion' => '12',
                            'complete_payment_roas' => '4.5',
                        ],
                    ]],
                ],
            ]),
        ]);

        // Karyawan & Admin strictly forbidden from financial Blended ROAS endpoints
        $this->actingAs($staff)->getJson('/finance/blended-roas')->assertForbidden();
        $this->actingAs($admin)->getJson('/finance/blended-roas')->assertForbidden();

        // Owner syncs TikTok Ads & gets accurate Blended ROAS (1.000.000 / 200.000 = 5.0)
        $this->actingAs($owner)->postJson('/finance/tiktok-ads/sync', ['days' => 7])
            ->assertOk()
            ->assertJsonPath('synced', 1)
            ->assertJsonPath('total_spend', 200000);

        $this->actingAs($owner)->getJson('/finance/blended-roas?days=30')
            ->assertOk()
            ->assertJsonPath('summary.total_ad_spend', 200000)
            ->assertJsonPath('summary.blended_roas', 5)
            ->assertJsonPath('summary.net_after_ads', 700000);
    }

    public function test_flow6_retention_automation_dedup_and_public_loyalty_claim(): void
    {
        $tt = $this->seedTikTokChannel();
        $owner = $this->makeUser(UserRole::Owner, 'owner-retent@junso.id');

        CrmCustomer::query()->create([
            'name' => 'Dani Repeat',
            'phone_normalized' => '6281122334455',
            'orders_count' => 2,
            'total_spent' => 300000,
            'last_order_at' => now()->subDays(35),
            'rfm_segment' => RfmSegment::LoyalVip,
        ]);

        $this->actingAs($owner)->postJson('/customers/retention/campaigns', [
            'name' => 'Pengingat 30 Hari',
            'trigger_type' => 'repurchase_30d',
            'min_days_since_order' => 30,
            'max_days_since_order' => 60,
            'voucher_code' => 'JUNSO30',
            'discount_label' => 'diskon 10%',
            'message_template' => 'Halo {nama}, pakai kode {voucher} untuk {diskon}.',
            'channel' => 'log_only',
        ])->assertOk()->assertJsonPath('ok', true);

        $camp = RetentionCampaign::query()->firstOrFail();

        // First run queues 1 eligible customer
        $this->actingAs($owner)->postJson("/customers/retention/campaigns/{$camp->id}/run", ['dry_run' => false])
            ->assertOk()
            ->assertJsonPath('matched', 1)
            ->assertJsonPath('queued', 1);

        // Second run within 30 days deduplicates (0 matched)
        $this->actingAs($owner)->postJson("/customers/retention/campaigns/{$camp->id}/run", ['dry_run' => false])
            ->assertOk()
            ->assertJsonPath('matched', 0);

        // Public /klaim-poin page accessible without login
        $this->get('/klaim-poin')->assertOk();

        $paidOrder = OmnichannelOrder::query()->create([
            'channel_id' => $tt->id,
            'external_order_id' => 'TT-CLM-PAID',
            'order_number' => 'TT-CLM-PAID',
            'status_unified' => UnifiedOrderStatus::Completed,
            'status_raw' => 'COMPLETED',
            'buyer_name' => 'Hendra',
            'gross_amount' => 300000,
            'net_payout' => 270000,
            'ordered_at' => now()->subDays(3),
        ]);

        $unpaidOrder = OmnichannelOrder::query()->create([
            'channel_id' => $tt->id,
            'external_order_id' => 'TT-CLM-UNPAID',
            'order_number' => 'TT-CLM-UNPAID',
            'status_unified' => UnifiedOrderStatus::Unpaid,
            'status_raw' => 'UNPAID',
            'buyer_name' => 'Hendra',
            'gross_amount' => 100000,
            'net_payout' => 90000,
            'ordered_at' => now(),
        ]);

        // Unpaid order rejected
        $this->postJson('/klaim-poin', [
            'order_number' => $unpaidOrder->order_number,
            'phone' => '081399887766',
        ])->assertStatus(422);

        // Paid order approved -> 30 points (300.000 / 10.000) & voucher created
        $this->postJson('/klaim-poin', [
            'order_number' => $paidOrder->order_number,
            'phone' => '081399887766',
            'buyer_name' => 'Hendra Wijaya',
        ])->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('claim.points_awarded', 30);

        $this->assertSame(1, LoyaltyClaim::query()->count());

        // Duplicate claim on same order rejected
        $this->postJson('/klaim-poin', [
            'order_number' => $paidOrder->order_number,
            'phone' => '081399887766',
        ])->assertStatus(422);
    }

    public function test_flow7_sales_targets_and_host_live_commission_financial_isolation(): void
    {
        $owner = $this->makeUser(UserRole::Owner, 'owner-tgt@junso.id');
        $staff = $this->makeUser(UserRole::Karyawan, 'staff-tgt@junso.id');
        $ym = now('Asia/Jakarta')->format('Y-m');

        LiveSession::query()->create([
            'channel_code' => 'tiktok',
            'host_name' => 'Host Raka',
            'title' => 'LIVE Pagi JUNSO',
            'started_at' => now('Asia/Jakarta')->startOfMonth()->addDay(),
            'ended_at' => now('Asia/Jakarta')->startOfMonth()->addDay()->addHours(2),
            'duration_minutes' => 120,
            'units_sold' => 100,
            'orders_count' => 85,
            'gmv' => 10000000,
            'views_total' => 5000,
        ]);

        // Karyawan forbidden from creating targets
        $this->actingAs($staff)->postJson('/sales-targets', [
            'period_month' => $ym,
            'scope_type' => 'host',
            'scope_key' => 'Host Raka',
            'scope_label' => 'Host Raka',
            'target_units' => 100,
            'target_gmv' => 10000000,
            'commission_percent' => 2,
            'bonus_per_unit' => 1000,
            'min_achievement_pct' => 80,
        ])->assertForbidden();

        // Owner sets Host Raka target: 2% of 10jt (200.000) + 100 * 1.000 (100.000) = 300.000 bonus
        $this->actingAs($owner)->postJson('/sales-targets', [
            'period_month' => $ym,
            'scope_type' => 'host',
            'scope_key' => 'Host Raka',
            'scope_label' => 'Host Raka',
            'target_units' => 100,
            'target_gmv' => 10000000,
            'commission_percent' => 2,
            'bonus_per_unit' => 1000,
            'min_achievement_pct' => 80,
        ])->assertOk()->assertJsonPath('ok', true);

        // Owner sees full GMV and 300.000 commission
        $this->actingAs($owner)->getJson('/sales-targets?month='.$ym)
            ->assertOk()
            ->assertJsonPath('host_targets.0.actual_units', 100)
            ->assertJsonPath('host_targets.0.actual_gmv', 10000000)
            ->assertJsonPath('host_targets.0.estimated_bonus', 300000)
            ->assertJsonPath('total_host_bonus', 300000);

        // Karyawan sees units progress ONLY — zero GMV or Rupiah commission leaked!
        $this->actingAs($staff)->getJson('/sales-targets?month='.$ym)
            ->assertOk()
            ->assertJsonPath('host_targets.0.actual_units', 100)
            ->assertJsonPath('host_targets.0.target_gmv', null)
            ->assertJsonPath('host_targets.0.actual_gmv', null)
            ->assertJsonPath('host_targets.0.estimated_bonus', null)
            ->assertJsonPath('total_host_bonus', null);
    }

    public function test_flow8_accurate_oauth_pull_cashbank_and_idempotent_invoice_push(): void
    {
        $tt = $this->seedTikTokChannel();
        $owner = $this->makeUser(UserRole::Owner, 'owner-acc@junso.id');
        $staff = $this->makeUser(UserRole::Karyawan, 'staff-acc@junso.id');

        CrmSetting::set('accurate_client_id', 'acc_client_123');
        CrmSetting::set('accurate_client_secret', 'acc_secret_456');

        $sku = MasterSku::query()->create([
            'sku' => 'JUNSO-MIST',
            'accurate_code' => '100099',
            'name' => 'JUNSO Face Mist',
            'product_name' => 'JUNSO Face Mist',
            'stock_on_hand' => 30,
            'safety_buffer' => 5,
            'is_active' => true,
            'is_sellable' => true,
        ]);

        $today = now('Asia/Jakarta')->toDateString();
        $order = OmnichannelOrder::query()->create([
            'channel_id' => $tt->id,
            'external_order_id' => 'TT-ACC-1',
            'order_number' => 'TT-ACC-1',
            'status_unified' => UnifiedOrderStatus::Completed,
            'status_raw' => 'COMPLETED',
            'buyer_name' => 'Surya',
            'gross_amount' => 150000,
            'net_payout' => 135000,
            // Disimpan dalam UTC seperti hasil sinkron asli, supaya tes tidak gagal setelah pukul 17.00 WIB.
            'ordered_at' => now(),
        ]);
        OmnichannelOrderItem::query()->create([
            'omnichannel_order_id' => $order->id,
            'master_sku_id' => $sku->id,
            'sku' => 'JUNSO-MIST',
            'product_name' => 'JUNSO Face Mist',
            'qty' => 2,
            'unit_price' => 75000,
            'line_total' => 150000,
        ]);

        Http::fake([
            'https://account.accurate.id/oauth/token' => Http::response([
                'access_token' => 'acc_live_token',
                'refresh_token' => 'acc_live_refresh',
            ]),
            'https://account.accurate.id/api/db-list.do' => Http::response([
                'd' => [['id' => 7788, 'alias' => 'PT JUNSO INDONESIA']],
            ]),
            'https://account.accurate.id/api/open-db.do*' => Http::response([
                'host' => 'https://zeus.accurate.id',
                'session' => 'sess_xyz_99',
            ]),
            'https://zeus.accurate.id/accurate/api/glaccount/list.do*' => Http::response([
                's' => true,
                'd' => [
                    ['id' => 1, 'no' => '110101', 'name' => 'Bank BCA JUNSO', 'balance' => 125000000],
                    ['id' => 2, 'no' => '110102', 'name' => 'Kas Kecil', 'balance' => 5000000],
                ],
            ]),
            'https://zeus.accurate.id/accurate/api/sales-invoice/save.do' => Http::response([
                's' => true,
                'r' => ['id' => 99001],
            ]),
        ]);

        // Karyawan strictly forbidden from Accurate API
        $this->actingAs($staff)->getJson('/accurate/api/status')->assertForbidden();
        $this->actingAs($staff)->postJson('/accurate/api/push-invoices', ['date' => $today])->assertForbidden();

        // Owner exchanges OAuth callback -> saves DB host & session
        $this->actingAs($owner)
            ->withSession(['accurate_oauth_state' => 'state-accurate-test'])
            ->get('/auth/accurate/callback?code=auth_code_ok&state=state-accurate-test')
            ->assertRedirect('/accurate');

        $this->actingAs($owner)->getJson('/accurate/api/status')
            ->assertOk()
            ->assertJsonPath('connected', true)
            ->assertJsonPath('db_name', 'PT JUNSO INDONESIA');

        // Pull Cash & Bank balances
        $this->actingAs($owner)->postJson('/accurate/api/cash-bank')
            ->assertOk()
            ->assertJsonPath('total_balance', 130000000);

        // Push Daily Sales Invoices (1st push sends 1; 2nd push skips 1 for idempotency!)
        $this->actingAs($owner)->postJson('/accurate/api/push-invoices', ['date' => $today])
            ->assertOk()
            ->assertJsonPath('pushed', 1)
            ->assertJsonPath('skipped', 0);

        $this->actingAs($owner)->postJson('/accurate/api/push-invoices', ['date' => $today])
            ->assertOk()
            ->assertJsonPath('pushed', 0)
            ->assertJsonPath('skipped', 1);

        $this->assertDatabaseHas('accurate_sync_records', [
            'direction' => 'push_invoice',
            'reference_key' => "invoice:{$today}:tiktok",
            'accurate_id' => '99001',
            'status' => 'success',
        ]);
    }
}
