<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\CrmSetting;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\OmnichannelOrderItem;
use App\Models\QcComplaint;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TikTokSellerUpgradeTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    private User $staff;

    private Channel $tiktok;

    protected function setUp(): void
    {
        parent::setUp();

        CrmSetting::set('tiktok_app_key', 'seller_app_key');
        CrmSetting::set('tiktok_app_secret', 'seller_app_secret');

        $this->owner = User::factory()->create(['name' => 'Owner Junso', 'role' => UserRole::Owner->value, 'is_active' => true]);
        $this->admin = User::factory()->create(['name' => 'Admin Junso', 'role' => UserRole::Administrator->value, 'is_active' => true]);
        $this->staff = User::factory()->create(['name' => 'Zikra Staf', 'role' => UserRole::Karyawan->value, 'is_active' => true]);

        $this->tiktok = Channel::query()->create([
            'code' => ChannelCode::TikTok->value,
            'name' => 'TikTok Shop',
            'mode' => 'live',
            'is_active' => true,
            'shop_name' => 'JUNSO STORE',
            'external_shop_id' => '7495735912345678901',
            'access_token' => 'tok_seller_live',
            'refresh_token' => 'ref_seller_live',
            'token_expires_at' => now()->addDays(7),
            'credentials' => [
                'shop_cipher' => 'ROW_seller_cipher',
                'granted_scopes' => [
                    'seller.order.info',
                    'seller.fulfillment.basic',
                    'seller.product.basic',
                    'seller.product.write',
                    'seller.return_refund.basic',
                    'seller.customer_service',
                ],
            ],
        ]);
    }

    public function test_buyer_cs_inbox_supports_pagination_rich_cards_image_upload_order_context_sla_and_ai_reply(): void
    {
        $sku = MasterSku::query()->create([
            'sku' => 'JUNSO-FW-100',
            'name' => 'JUNSO Daily Face Cleanser',
            'product_name' => 'JUNSO Daily Face Cleanser',
            'stock_on_hand' => 60,
            'is_active' => true,
            'is_sellable' => true,
        ]);
        ChannelListing::query()->create([
            'channel_id' => $this->tiktok->id,
            'master_sku_id' => $sku->id,
            'external_product_id' => '1732000555111',
            'external_sku' => 'JUNSO-FW-100',
            'external_name' => 'JUNSO Daily Face Cleanser 100ml',
            'is_active' => true,
        ]);

        $order = OmnichannelOrder::query()->create([
            'channel_id' => $this->tiktok->id,
            'external_order_id' => '5770011223344',
            'order_number' => '5770011223344',
            'status_unified' => UnifiedOrderStatus::Shipped,
            'status_raw' => 'IN_TRANSIT',
            'buyer_name' => 'Rizky Pratama',
            'shipping_provider' => 'J&T Express',
            'airwaybill_number' => 'JX7788990011',
            'gross_amount' => 149000,
            'net_payout' => 135000,
            'ordered_at' => now()->subDay(),
            'raw_payload' => ['buyer_uid' => 'buyer_uid_rizky_99'],
        ]);
        OmnichannelOrderItem::query()->create([
            'omnichannel_order_id' => $order->id,
            'master_sku_id' => $sku->id,
            'sku' => 'JUNSO-FW-100',
            'product_name' => 'JUNSO Daily Face Cleanser 100ml',
            'qty' => 2,
            'unit_price' => 74500,
            'line_total' => 149000,
        ]);

        $sentMessages = [];
        $readMarked = false;

        Http::fake(function (Request $req) use (&$sentMessages, &$readMarked) {
            $url = $req->url();

            if (str_contains($url, '/customer_service/202309/conversations') && $req->method() === 'POST' && ! str_contains($url, '/messages') && ! str_contains($url, '/read')) {
                return Http::response(['code' => 0, 'data' => ['conversation_id' => 'conv_rizky_1']]);
            }
            if (str_contains($url, '/customer_service/202309/conversations/conv_rizky_1/read') && $req->method() === 'POST') {
                $readMarked = true;

                return Http::response(['code' => 0, 'message' => 'Success']);
            }
            if (str_contains($url, '/customer_service/202309/images/upload') && $req->method() === 'POST') {
                return Http::response([
                    'code' => 0,
                    'data' => ['url' => 'https://cdn.tiktok.test/cs-proof.jpg', 'width' => 800, 'height' => 600],
                ]);
            }
            if (str_contains($url, '/customer_service/202309/conversations/conv_rizky_1/messages') && $req->method() === 'POST') {
                $sentMessages[] = json_decode($req->body(), true);

                return Http::response(['code' => 0, 'data' => ['message_id' => 'msg_sent_'.count($sentMessages)]]);
            }
            if (str_contains($url, '/customer_service/202309/conversations/conv_rizky_1/messages') && $req->method() === 'GET') {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'next_page_token' => 'older_msg_tok',
                        'messages' => [
                            [
                                'id' => 'm_1',
                                'type' => 'PRODUCT_CARD',
                                'sender' => ['role' => 'BUYER', 'nickname' => 'Rizky Pratama'],
                                'content' => json_encode(['product_id' => '1732000555111']),
                                'create_time' => now()->subMinutes(10)->timestamp,
                            ],
                            [
                                'id' => 'm_2',
                                'type' => 'IMAGE',
                                'sender' => ['role' => 'BUYER', 'nickname' => 'Rizky Pratama'],
                                'content' => json_encode(['url' => 'https://cdn.tiktok.test/buyer-photo.jpg', 'width' => 640, 'height' => 480]),
                                'create_time' => now()->subMinutes(5)->timestamp,
                            ],
                            [
                                'id' => 'm_3',
                                'type' => 'TEXT',
                                'sender' => ['role' => 'BUYER', 'nickname' => 'Rizky Pratama'],
                                'content' => json_encode(['content' => 'Kak resi paket aku sampai mana ya?']),
                                'create_time' => now()->subMinutes(2)->timestamp,
                            ],
                        ],
                    ],
                ]);
            }
            if (str_contains($url, '/customer_service/202309/conversations') && $req->method() === 'GET') {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'next_page_token' => '',
                        'conversations' => [[
                            'id' => 'conv_rizky_1',
                            'participants' => [
                                ['role' => 'BUYER', 'user_id' => 'buyer_uid_rizky_99', 'nickname' => 'Rizky Pratama'],
                            ],
                            'unread_count' => 2,
                            'can_send_message' => true,
                            'latest_message' => [
                                'type' => 'TEXT',
                                'content' => json_encode(['content' => 'Kak resi paket aku sampai mana ya?']),
                                'create_time' => now()->subMinutes(2)->timestamp,
                            ],
                        ]],
                    ],
                ]);
            }
            if (str_contains($url, '/customer_service/202309/performance')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'performance' => [
                            'support_session_count' => 42,
                            'response_percentage' => '98.5%',
                            'response_time_mins' => 4.2,
                            'satisfaction_percentage' => '96.0%',
                        ],
                    ],
                ]);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });

        // 1. Daftar percakapan + cocok order otomatis + katalog produk
        $this->actingAs($this->staff)
            ->getJson('/cs/tiktok/conversations')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('unread_total', 2)
            ->assertJsonPath('conversations.0.buyer_name', 'Rizky Pratama')
            ->assertJsonPath('conversations.0.latest_order_number', '5770011223344')
            ->assertJsonPath('conversations.0.can_send_message', true)
            ->assertJsonPath('catalog_products.0.sku', 'JUNSO-FW-100');

        // 2. Pesan lengkap (PRODUCT_CARD enriched SKU, IMAGE, TEXT) + isolasi finansial konteks pesanan untuk Karyawan vs Owner
        $this->actingAs($this->staff)
            ->getJson('/cs/tiktok/conversations/conv_rizky_1/messages?buyer_name=Rizky+Pratama&buyer_id=buyer_uid_rizky_99')
            ->assertOk()
            ->assertJsonPath('has_more', true)
            ->assertJsonPath('messages.0.card.kind', 'product')
            ->assertJsonPath('messages.0.card.sku', 'JUNSO-FW-100')
            ->assertJsonPath('messages.1.image_url', 'https://cdn.tiktok.test/buyer-photo.jpg')
            ->assertJsonPath('buyer_context.orders.0.order_number', '5770011223344')
            ->assertJsonPath('buyer_context.orders.0.gross_amount', null);

        $this->actingAs($this->owner)
            ->getJson('/cs/tiktok/conversations/conv_rizky_1/messages?buyer_name=Rizky+Pratama&buyer_id=buyer_uid_rizky_99')
            ->assertOk()
            ->assertJsonPath('buyer_context.orders.0.gross_amount', 149000);

        // 3. Tandai sudah dibaca, kirim PRODUCT_CARD, kirim ORDER_CARD, kirim LOGISTICS_CARD, upload IMAGE
        $this->actingAs($this->staff)->postJson('/cs/tiktok/conversations/conv_rizky_1/read')->assertOk()->assertJsonPath('ok', true);
        $this->assertTrue($readMarked);

        $this->actingAs($this->staff)->postJson('/cs/tiktok/conversations/conv_rizky_1/reply', [
            'type' => 'PRODUCT_CARD',
            'product_id' => '1732000555111',
        ])->assertOk();

        $this->actingAs($this->staff)->postJson('/cs/tiktok/conversations/conv_rizky_1/reply', [
            'type' => 'ORDER_CARD',
            'order_id' => '5770011223344',
        ])->assertOk();

        $this->actingAs($this->staff)->postJson('/cs/tiktok/conversations/conv_rizky_1/reply', [
            'type' => 'LOGISTICS_CARD',
            'order_id' => '5770011223344',
            'tracking_number' => 'JX7788990011',
        ])->assertOk();

        $fakeImg = UploadedFile::fake()->image('bukti-paket.jpg', 400, 400);
        $this->actingAs($this->staff)->post('/cs/tiktok/conversations/conv_rizky_1/image', [
            'image' => $fakeImg,
        ])->assertOk()->assertJsonPath('image_url', 'https://cdn.tiktok.test/cs-proof.jpg');

        $this->assertSame('PRODUCT_CARD', $sentMessages[0]['type']);
        $this->assertSame('ORDER_CARD', $sentMessages[1]['type']);
        $this->assertSame('LOGISTICS_CARD', $sentMessages[2]['type']);
        $this->assertSame('IMAGE', $sentMessages[3]['type']);

        // 4. Mulai chat langsung dari pesanan CRM
        $this->actingAs($this->staff)->postJson('/cs/tiktok/conversations/start', [
            'order_id' => $order->id,
        ])->assertOk()->assertJsonPath('conversation_id', 'conv_rizky_1');

        // 5. SLA CS Performance & AI CS Reply sadar resi pesanan
        $this->actingAs($this->staff)->getJson('/cs/tiktok/performance')
            ->assertOk()
            ->assertJsonPath('performance.response_percentage', '98.5%');

        $aiRes = $this->actingAs($this->staff)->postJson('/cs/ai-reply', [
            'channel' => 'TikTok Shop',
            'buyer_name' => 'Rizky Pratama',
            'last_message' => 'Kak resi paket aku sampai mana ya?',
            'order_number' => '5770011223344',
            'status_label' => 'Dikirim',
            'airwaybill_number' => 'JX7788990011',
        ])->assertOk()->json();

        $this->assertStringContainsString('5770011223344', (string) $aiRes['reply']);
        $this->assertStringContainsString('JX7788990011', (string) $aiRes['reply']);
    }

    public function test_order_tracking_product_diagnosis_return_review_rbac_and_cs_webhook(): void
    {
        $order = OmnichannelOrder::query()->create([
            'channel_id' => $this->tiktok->id,
            'external_order_id' => '577999888777',
            'order_number' => '577999888777',
            'status_unified' => UnifiedOrderStatus::Shipped,
            'status_raw' => 'IN_TRANSIT',
            'buyer_name' => 'Bima Adi',
            'shipping_provider' => 'JNE',
            'airwaybill_number' => 'JNE00112233',
            'gross_amount' => 99000,
            'net_payout' => 90000,
            'ordered_at' => now()->subDay(),
        ]);

        QcComplaint::query()->create([
            'sku' => 'JUNSO-FW-100',
            'product_name' => 'JUNSO Face Cleanser',
            'batch_code' => 'TT-RET-RET_12345',
            'channel' => 'tiktok',
            'category' => 'rusak',
            'description' => 'Retur TikTok Order #577999888777',
            'reported_on' => now()->toDateString(),
            'status' => 'terbuka',
            'is_dummy' => false,
        ]);

        Http::fake(function (Request $req) {
            $url = $req->url();
            if (str_contains($url, '/fulfillment/202309/orders/577999888777/tracking')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'tracking' => [
                            ['update_time_millis' => now()->subHours(5)->getTimestampMs(), 'description' => 'Paket dijemput kurir dari gudang JUNSO', 'status' => 'PICKED_UP'],
                            ['update_time_millis' => now()->subHour()->getTimestampMs(), 'description' => 'Paket tiba di hub Jakarta Selatan', 'status' => 'IN_TRANSIT'],
                        ],
                    ],
                ]);
            }
            if (str_contains($url, '/product/202405/products/diagnoses')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'products' => [[
                            'id' => '1732000555111',
                            'listing_quality' => ['current_tier' => 'FAIR', 'remaining_recommendations' => 1],
                            'diagnoses' => [[
                                'field' => 'TITLE',
                                'diagnosis_results' => [[
                                    'code' => 'TITLE_NEEDS_KEYWORDS',
                                    'how_to_solve' => 'Tambahkan kata kunci utama skincare pria.',
                                    'quality_tier' => 'FAIR',
                                ]],
                            ]],
                        ]],
                    ],
                ]);
            }
            if (str_contains($url, '/product/202309/products/1732000555111')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'id' => '1732000555111',
                        'title' => 'Facewash',
                        'description' => '<p>Sabun muka</p>',
                        'status' => 'ACTIVATE',
                        'main_images' => [['urls' => ['https://cdn.tiktok.test/p1.jpg']]],
                    ],
                ]);
            }
            if (str_contains($url, '/return_refund/202309/returns/RET_12345/approve')) {
                return Http::response(['code' => 0, 'message' => 'Success']);
            }
            if (str_contains($url, '/return_refund/202309/cancellations/CAN_999/reject')) {
                return Http::response(['code' => 0, 'message' => 'Success']);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });

        // 1. Lacak Paket Real-Time TikTok
        $this->actingAs($this->staff)
            ->getJson("/cs/tiktok/orders/{$order->id}/tracking")
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('tracking.0.status', 'PICKED_UP')
            ->assertJsonPath('tracking.1.description', 'Paket tiba di hub Jakarta Selatan');

        // 2. Diagnosa Kualitas Listing Produk (API resmi + audit lokal BPOM/foto/SEO)
        $diag = $this->actingAs($this->staff)
            ->getJson('/tiktok-suite/products/1732000555111/diagnose')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->json();

        $this->assertGreaterThanOrEqual(2, (int) $diag['diagnosis']['issues_count']);

        // 3. RBAC Keputusan Retur & Pembatalan: Karyawan 403, Owner/Admin 200 & perbarui QC
        $this->actingAs($this->staff)
            ->postJson('/tiktok-suite/returns/RET_12345/review', ['action' => 'approve'])
            ->assertForbidden();

        $this->actingAs($this->owner)
            ->postJson('/tiktok-suite/returns/RET_12345/review', ['action' => 'approve', 'decision' => 'APPROVE_RETURN'])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseHas('qc_complaints', [
            'batch_code' => 'TT-RET-RET_12345',
            'status' => 'proses',
        ]);

        $this->actingAs($this->admin)
            ->postJson('/tiktok-suite/cancellations/CAN_999/review', [
                'action' => 'reject',
                'reject_reason' => 'seller_reject_apply_package_has_been_packed',
                'comment' => 'Paket sudah dikemas dan siap diserahkan ke kurir.',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        // 4. Webhook Customer Service NEW_MESSAGE (type 13) memicu ActivityEvent real-time
        $rawBody = json_encode([
            'type' => 13,
            'shop_id' => '7495735912345678901',
            'tts_notification_id' => 'notif_cs_live_1',
            'data' => ['conversation_id' => 'conv_live_777'],
        ]);
        $sig = hash_hmac('sha256', 'seller_app_key'.$rawBody, 'seller_app_secret');

        $this->call('POST', '/webhooks/tiktok', [], [], [], [
            'HTTP_X-TikTok-Signature' => $sig,
            'CONTENT_TYPE' => 'application/json',
        ], $rawBody)->assertOk()->assertJsonPath('handled', 'cs_notification');

        $this->assertTrue(
            ActivityEvent::query()
                ->where('action', 'webhook.tiktok.cs_message')
                ->where('link', '/web-chat?channel=tiktok&conversation=conv_live_777')
                ->exists(),
        );
    }
}
