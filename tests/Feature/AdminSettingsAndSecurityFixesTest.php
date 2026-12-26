<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\CrmSetting;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\ReturnInspection;
use App\Models\User;
use App\Services\CaptchaService;
use App\Services\ReturnInspectionService;
use App\Services\Social\MetaPlatformSuiteService;
use App\Services\TikTokStoreIntelligenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use Tests\TestCase;

class AdminSettingsAndSecurityFixesTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(UserRole $role, string $email): User
    {
        return User::query()->create([
            'name' => ucfirst($role->value).' Test',
            'email' => $email,
            'role' => $role,
            'password' => 'Aman12345',
            'is_active' => true,
        ]);
    }

    private function makeConnectedTikTokChannel(array $scopes = ['seller.order.info']): Channel
    {
        CrmSetting::set('tiktok_app_key', 'test_app_key');
        CrmSetting::set('tiktok_app_secret', 'test_app_secret');

        return Channel::query()->create([
            'code' => ChannelCode::TikTok,
            'name' => 'TikTok Shop',
            'mode' => 'live',
            'is_active' => true,
            'external_shop_id' => '74960011223344',
            'shop_name' => 'JUNSO STORE',
            'access_token' => 'tt_access_token_test',
            'refresh_token' => 'tt_refresh_token_test',
            'credentials' => [
                'app_key' => 'test_app_key',
                'app_secret' => 'test_app_secret',
                'shop_cipher' => 'ROW_CIPHER_TEST',
                'granted_scopes' => $scopes,
            ],
        ]);
    }

    public function test_admin_can_check_and_register_tiktok_webhooks_from_settings_ui(): void
    {
        $admin = $this->makeUser(UserRole::Administrator, 'admin-wh@junso.id');
        $owner = $this->makeUser(UserRole::Owner, 'owner-wh@junso.id');
        $this->makeConnectedTikTokChannel(['seller.order.info', 'seller.customer_service']);

        // Non-admin ditolak 403
        $this->actingAs($owner)->postJson('/settings/tiktok-webhooks/check')->assertForbidden();
        $this->actingAs($owner)->postJson('/settings/tiktok-webhooks/register')->assertForbidden();

        $registeredTopics = [];
        Http::fake([
            'https://open-api.tiktokglobalshop.com/event/202309/webhooks*' => function ($request) use (&$registeredTopics) {
                if ($request->method() === 'PUT') {
                    $body = $request->data();
                    $eventType = (string) ($body['event_type'] ?? '');
                    $address = (string) ($body['address'] ?? '');
                    if ($eventType !== '') {
                        $registeredTopics[$eventType] = ['event_type' => $eventType, 'address' => $address];
                    }

                    return Http::response(['code' => 0, 'message' => 'Success', 'data' => []], 200);
                }

                return Http::response([
                    'code' => 0,
                    'message' => 'Success',
                    'data' => ['webhooks' => array_values($registeredTopics)],
                ], 200);
            },
        ]);

        // Cek awal: 0/10 terdaftar
        $this->actingAs($admin)
            ->postJson('/settings/tiktok-webhooks/check')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('registered_count', 0)
            ->assertJsonPath('cs_scope_granted', true);

        // Di localhost HTTP, pendaftaran ditolak aman dengan pesan jelas
        config(['app.url' => 'http://localhost:8000']);
        $this->actingAs($admin)
            ->postJson('http://localhost:8000/settings/tiktok-webhooks/register')
            ->assertStatus(422)
            ->assertJsonPath('ok', false);

        // Di domain produksi HTTPS, seluruh 10 topik utama + NEW_MESSAGE (karena scope CS aktif) terdaftar
        config(['app.url' => 'https://crm.junso.id']);
        $this->actingAs($admin)
            ->postJson('https://crm.junso.id/settings/tiktok-webhooks/register')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('registered_count', 10)
            ->assertJsonPath('cs_webhook_registered', true);

        $this->assertArrayHasKey('ORDER_STATUS_CHANGE', $registeredTopics);
        $this->assertArrayHasKey('NEW_MESSAGE', $registeredTopics);
        $this->assertSame('https://crm.junso.id/webhooks/tiktok', $registeredTopics['ORDER_STATUS_CHANGE']['address']);
    }

    public function test_meta_ids_form_url_and_tiktok_html_sanitizer_are_hardened(): void
    {
        $owner = $this->makeUser(UserRole::Owner, 'owner-sec@junso.id');

        // 1. Route constraint menolak ID Meta yang tidak valid / path traversal
        $this->actingAs($owner)
            ->postJson('/meta-suite/ads/campaigns/bad.traversal..id/status', ['status' => 'PAUSED'])
            ->assertNotFound();

        $this->actingAs($owner)
            ->postJson('/meta-suite/inbox/messages/send', [
                'platform' => 'instagram',
                'recipient_id' => '../../me/accounts',
                'content' => 'Halo',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('recipient_id');

        // 2. Service Meta menolak traversal ID secara langsung
        $metaSuite = app(MetaPlatformSuiteService::class);
        $this->assertFalse($metaSuite->replyComment('instagram', '../me?x=1', 'Halo', $owner)['ok']);
        $this->assertFalse($metaSuite->listInboxMessages('bad/../../id')['ok']);
        $this->assertFalse($metaSuite->toggleCampaignStatus('1234/evil', 'PAUSED', $owner)['ok']);

        // 3. Affiliate Auto-Chat form_url menolak skema javascript:
        $this->actingAs($owner)
            ->putJson('/affiliates/auto-chat/settings', [
                'brand_name' => 'JUNSO Official',
                'form_url' => 'javascript:alert(1)',
                'whatsapp_contact' => '081234567890',
                'commission_summary' => 'Komisi 15%',
                'sample_policy' => 'Sampel gratis syarat 1k followers',
                'template_outreach' => 'Halo Kak {nama}, yuk gabung affiliate JUNSO lewat {link_form}',
                'template_followup' => 'Halo Kak {nama}, sekadar follow-up kolaborasi JUNSO ya',
                'template_sample_reminder' => 'Halo Kak {nama}, apakah sampel produk sudah diterima?',
                'daily_outreach_limit' => 30,
                'max_initial_messages' => 2,
                'human_pause_hours' => 12,
                'active_hours_start' => '08:00',
                'active_hours_end' => '21:00',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('form_url');

        // 4. sanitizeTikTokHtml membersihkan <script>, <style>, dan atribut berbahaya on*/style
        $service = app(TikTokStoreIntelligenceService::class);
        $method = new ReflectionMethod(TikTokStoreIntelligenceService::class, 'sanitizeTikTokHtml');
        $method->setAccessible(true);
        $dirty = '<script>alert(1)</script><style>body{display:none}</style><p onclick="alert(1)" style="color:red">Halo <strong onmouseover="evil()">JUNSO</strong></p>';
        $cleaned = (string) $method->invoke($service, $dirty);

        $this->assertSame('<p>Halo <strong>JUNSO</strong></p>', $cleaned);
    }

    public function test_klaim_poin_verifies_ownership_and_hides_claim_code_on_duplicate(): void
    {
        $tt = $this->makeConnectedTikTokChannel();

        $orderWithPhone = OmnichannelOrder::query()->create([
            'channel_id' => $tt->id,
            'external_order_id' => 'TT-OWN-PHONE',
            'order_number' => 'TT-OWN-PHONE',
            'status_unified' => UnifiedOrderStatus::Completed,
            'status_raw' => 'COMPLETED',
            'buyer_name' => 'Budi Santoso',
            'buyer_phone' => '081234569988',
            'gross_amount' => 200000,
            'net_payout' => 180000,
            'ordered_at' => now()->subDay(),
        ]);

        // 4 digit terakhir HP salah -> ditolak 422
        $this->postJson('/klaim-poin', [
            'order_number' => $orderWithPhone->order_number,
            'phone' => '081234560000',
            'buyer_name' => 'Budi Santoso',
        ])->assertStatus(422);

        // 4 digit terakhir HP cocok -> berhasil
        $okRes = $this->postJson('/klaim-poin', [
            'order_number' => $orderWithPhone->order_number,
            'phone' => '081234569988',
            'buyer_name' => 'Budi Santoso',
        ])->assertOk()->assertJsonPath('ok', true);

        $claimCode = (string) $okRes->json('claim.claim_code');
        $this->assertNotSame('', $claimCode);

        // Klaim ganda tidak membocorkan claim_code milik pembeli asli
        $dupRes = $this->postJson('/klaim-poin', [
            'order_number' => $orderWithPhone->order_number,
            'phone' => '081234569988',
        ])->assertStatus(422);
        $this->assertStringNotContainsString($claimCode, (string) $dupRes->json('message'));

        // Order tanpa HP (disensor marketplace) -> wajib cocok nama penerima
        $maskedOrder = OmnichannelOrder::query()->create([
            'channel_id' => $tt->id,
            'external_order_id' => 'TT-OWN-NAME',
            'order_number' => 'TT-OWN-NAME',
            'status_unified' => UnifiedOrderStatus::Completed,
            'status_raw' => 'COMPLETED',
            'buyer_name' => 'Raka Pratama',
            'buyer_phone' => '0812****88',
            'gross_amount' => 150000,
            'net_payout' => 135000,
            'ordered_at' => now()->subDay(),
        ]);

        // Nama salah -> ditolak
        $this->postJson('/klaim-poin', [
            'order_number' => $maskedOrder->order_number,
            'phone' => '081299998888',
            'buyer_name' => 'Orang Lain',
        ])->assertStatus(422);

        // Nama cocok dan 2 digit akhir cocok -> diterima
        $this->postJson('/klaim-poin', [
            'order_number' => $maskedOrder->order_number,
            'phone' => '081299998888',
            'buyer_name' => 'Raka Pratama',
        ])->assertOk()->assertJsonPath('ok', true);

        // Order yang disensor total oleh marketplace -> wajib ditolak (fail-closed)
        $fullyRedactedOrder = OmnichannelOrder::query()->create([
            'channel_id' => $tt->id,
            'external_order_id' => 'TT-OWN-REDACTED',
            'order_number' => 'TT-OWN-REDACTED',
            'status_unified' => UnifiedOrderStatus::Completed,
            'status_raw' => 'COMPLETED',
            'buyer_name' => '***',
            'buyer_phone' => '****',
            'gross_amount' => 150000,
            'net_payout' => 135000,
            'ordered_at' => now()->subDay(),
        ]);

        $this->postJson('/klaim-poin', [
            'order_number' => $fullyRedactedOrder->order_number,
            'phone' => '081299998888',
            'buyer_name' => 'Siapa Saja',
        ])->assertStatus(422);
    }

    public function test_role_isolation_accurate_callback_and_return_inspection_lock_hardening(): void
    {
        $admin = $this->makeUser(UserRole::Administrator, 'admin-iso@junso.id');
        $owner = $this->makeUser(UserRole::Owner, 'owner-iso@junso.id');
        $staff = $this->makeUser(UserRole::Karyawan, 'staff-iso@junso.id');

        // 1. Admin ditolak 403 dari /customers/retention (PII pelanggan khusus Owner & Karyawan)
        $this->actingAs($admin)->get('/customers/retention')->assertForbidden();
        $this->actingAs($owner)->get('/customers/retention')->assertOk();
        $this->actingAs($staff)->get('/customers/retention')->assertOk();

        // 2. Callback OAuth Accurate mengarahkan Administrator ke /settings (bukan 403 /accurate)
        //    dan menolak state OAuth yang tidak cocok (proteksi CSRF).
        $this->actingAs($admin)
            ->withSession(['accurate_oauth_state' => 'expected_state_token'])
            ->get('/auth/accurate/callback?code=abc&state=wrong_state_token')
            ->assertRedirect('/settings')
            ->assertSessionHas('error');

        $this->actingAs($owner)
            ->withSession(['accurate_oauth_state' => 'expected_state_token'])
            ->get('/auth/accurate/callback?code=abc&state=wrong_state_token')
            ->assertRedirect('/accurate')
            ->assertSessionHas('error');

        // 3. ReturnInspectionService::decide aman terhadap pemanggilan ganda (lockForUpdate di dalam transaksi)
        $sku = MasterSku::query()->create([
            'sku' => 'JUNSO-RET-LOCK-01',
            'name' => 'Facial Wash Retur Test',
            'product_name' => 'Facial Wash Retur Test',
            'cost_price' => 30000,
            'price' => 99000,
            'stock_on_hand' => 10,
            'safety_stock' => 2,
            'is_active' => true,
        ]);

        $inspection = ReturnInspection::query()->create([
            'order_number' => 'SHP-RET-LOCK-1',
            'master_sku_id' => $sku->id,
            'sku' => $sku->sku,
            'product_name' => $sku->name,
            'qty' => 2,
            'condition' => 'good',
            'disposition' => 'pending',
            'unit_cost_hpp' => 30000,
            'loss_amount' => 0,
        ]);

        $svc = app(ReturnInspectionService::class);
        $first = $svc->decide($inspection, 'good', 'restocked', 'Segel utuh', $staff);
        $second = $svc->decide($inspection, 'good', 'restocked', 'Klik ganda', $staff);

        $this->assertTrue($first['ok']);
        $this->assertFalse($second['ok']);
        $this->assertSame(12, (int) $sku->fresh()->stock_on_hand);
    }

    public function test_login_returns_uniform_anti_enumeration_error_message(): void
    {
        $this->makeUser(UserRole::Owner, 'anti-enum@junso.id');
        $captcha = app(CaptchaService::class);

        $code1 = $captcha->issue($this->app['session.store']);
        $resMissing = $this->post('/login', [
            'email' => 'tidak-ada-sama-sekali@junso.id',
            'password' => 'SalahPass123',
            'captcha' => $code1,
        ]);
        $resMissing->assertSessionHasErrors('email');
        $msgMissing = (string) session('errors')->first('email');

        $code2 = $captcha->issue($this->app['session.store']);
        $resWrongPass = $this->post('/login', [
            'email' => 'anti-enum@junso.id',
            'password' => 'SalahPass123',
            'captcha' => $code2,
        ]);
        $resWrongPass->assertSessionHasErrors('email');
        $msgWrongPass = (string) session('errors')->first('email');

        $this->assertSame($msgMissing, $msgWrongPass);
        $this->assertStringNotContainsString('belum terdaftar', strtolower($msgMissing));
    }
}
