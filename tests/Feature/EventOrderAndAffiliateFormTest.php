<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Http\Middleware\LockAffiliateFormVisitor;
use App\Models\AffiliateForm;
use App\Models\AffiliateSubmission;
use App\Models\Channel;
use App\Models\CrmSetting;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\TikTokAffiliateOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AffiliateFormService;
use App\Services\OmnichannelSyncService;
use App\Services\TikTokAffiliateSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EventOrderAndAffiliateFormTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(UserRole $role, array $permissions = []): User
    {
        $user = User::factory()->create([
            'role' => $role->value,
            'is_active' => true,
        ]);
        foreach ($permissions as $perm) {
            $user->permissions()->firstOrCreate(['permission' => $perm]);
        }

        return $user;
    }

    public function test_owner_can_record_multi_item_offline_event_order_and_deduct_stock(): void
    {
        $owner = $this->makeUser(UserRole::Owner, ['orders.manage']);
        app(OmnichannelSyncService::class)->ensureDefaultChannels();

        $eventChannel = Channel::query()->where('code', ChannelCode::OfflineEvent->value)->firstOrFail();

        $serum = MasterSku::query()->create([
            'sku' => 'JUNSO-SERUM',
            'name' => 'Junso Serum',
            'product_name' => 'Junso Serum',
            'price' => 150000,
            'stock_on_hand' => 30,
            'safety_buffer' => 5,
            'is_bundle' => false,
            'is_sellable' => true,
            'is_active' => true,
        ]);

        $wash = MasterSku::query()->create([
            'sku' => 'JUNSO-WASH',
            'name' => 'Junso Facial Wash',
            'product_name' => 'Junso Facial Wash',
            'price' => 100000,
            'stock_on_hand' => 20,
            'safety_buffer' => 5,
            'is_bundle' => false,
            'is_sellable' => true,
            'is_active' => true,
        ]);

        // Penjualan event memotong Gudang Event, jadi isi dulu stoknya.
        $eventWarehouse = Warehouse::event();
        $eventWarehouse->stocks()->create(['master_sku_id' => $serum->id, 'qty' => 5]);
        $eventWarehouse->stocks()->create(['master_sku_id' => $wash->id, 'qty' => 3]);

        $this->actingAs($owner)
            ->post('/orders/manual', [
                'channel_id' => $eventChannel->id,
                'status' => UnifiedOrderStatus::Completed->value,
                'event_name' => 'Jakarta X Beauty 2026',
                'payment_method' => 'QRIS',
                'discount_amount' => 25000,
                'buyer_name' => 'Nadia Booth',
                'buyer_phone' => '081234567899',
                'shipping_city' => 'Jakarta Pusat',
                'notes' => 'Booth Hall A',
                'items' => [
                    ['master_sku_id' => $serum->id, 'qty' => 2, 'unit_price' => 150000],
                    ['master_sku_id' => $wash->id, 'qty' => 1, 'unit_price' => 100000],
                ],
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $order = OmnichannelOrder::query()->where('channel_id', $eventChannel->id)->with('items')->firstOrFail();
        $this->assertStringStartsWith('EVT-', $order->order_number);
        $this->assertSame(400000, $order->subtotal);
        $this->assertSame(25000, $order->discount_amount);
        $this->assertSame(375000, $order->gross_amount);
        $this->assertSame(0, $order->platform_fee);
        $this->assertSame(375000, $order->net_payout);
        $this->assertCount(2, $order->items);
        $this->assertSame('Jakarta X Beauty 2026', $order->raw_payload['event_name'] ?? null);

        // Stok Gudang Event kedua produk berkurang otomatis, Online Shop tetap.
        $this->assertSame(3, $eventWarehouse->qtyFor($serum));
        $this->assertSame(2, $eventWarehouse->qtyFor($wash));
        $this->assertSame(30, $serum->fresh()->stock_on_hand);
        $this->assertSame(20, $wash->fresh()->stock_on_hand);
    }

    public function test_public_affiliate_form_is_isolated_from_crm_and_supports_access_code_and_host_lock(): void
    {
        $admin = $this->makeUser(UserRole::Administrator);

        // 1. Halaman publik standalone HTML mandiri (0 jejak CRM, 0 /login, 0 manifest PWA, 0 Inertia CRM).
        $this->actingAs($admin)
            ->get('/f/affiliate-junso')
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
            ->assertSee('Pendataan JUNSO Affiliate Program')
            ->assertSee('Umur (tahun)')
            ->assertDontSee('Junso CRM')
            ->assertDontSee('/login')
            ->assertDontSee('manifest.webmanifest')
            ->assertDontSee('navStats');

        // Staf CRM yang sudah login tetap bisa membuka dashboard setelah preview form publik.
        $this->actingAs($admin)->get('/admin')->assertOk();

        // 2. Pengunjung TAMU yang membuka /f/affiliate-junso langsung dikunci cookie form-only
        //    sehingga tidak bisa membuka /login maupun dashboard CRM bila menghapus URL.
        auth()->logout();
        $guestRes = $this->get('/f/affiliate-junso');
        $guestRes->assertOk()->assertCookie(LockAffiliateFormVisitor::COOKIE_NAME, 'affiliate-junso');

        $this->withCookie(LockAffiliateFormVisitor::COOKIE_NAME, 'affiliate-junso')
            ->get('/login')
            ->assertRedirect('/f/affiliate-junso');
        $this->withCookie(LockAffiliateFormVisitor::COOKIE_NAME, 'affiliate-junso')
            ->get('/owner')
            ->assertRedirect('/f/affiliate-junso');
        $this->withCookie(LockAffiliateFormVisitor::COOKIE_NAME, 'affiliate-junso')
            ->get('/')
            ->assertRedirect('/f/affiliate-junso');

        // 3. Host isolasi (PUBLIC_FORM_HOST=form.junso.id) memblokir total /login & dashboard menjadi 404.
        config(['services.public_forms.host' => 'form.junso.id']);
        $this->get('http://form.junso.id/')->assertRedirect('/f/affiliate-junso');
        $this->get('http://form.junso.id/f/affiliate-junso')->assertOk();
        $this->get('http://form.junso.id/login')->assertNotFound();
        $this->get('http://form.junso.id/owner')->assertNotFound();
        $this->get('http://form.junso.id/admin')->assertNotFound();
        config(['services.public_forms.host' => '']);

        // 3. Aktifkan Kode Undangan Khusus Anggota + uji Honeypot & Validasi Kode.
        $form = AffiliateForm::query()->where('slug', 'affiliate-junso')->firstOrFail();
        $form->update([
            'require_access_code' => true,
            'access_code' => 'JUNSO-VIP-26',
        ]);

        // Honeypot bot -> tidak tersimpan.
        $this->post('/f/affiliate-junso', [
            'website_url' => 'https://bot-spam.example',
            'answers' => ['full_name' => 'Bot Spam'],
        ])->assertRedirect();
        $this->assertSame(0, AffiliateSubmission::query()->count());

        // Kode salah -> ditolak.
        $this->post('/f/affiliate-junso', [
            'access_code' => 'SALAH',
            'answers' => [
                'full_name' => 'Rina Affiliate',
                'age' => 23,
                'whatsapp' => '081233344455',
                'tiktok_username' => '@rinaglow',
                'shopee_username' => 'rinaglow_shop',
                'consent' => true,
            ],
        ])->assertSessionHasErrors('access_code');
        $this->assertSame(0, AffiliateSubmission::query()->count());

        // Kode benar -> tersimpan lengkap & ternormalisasi!
        $this->post('/f/affiliate-junso', [
            'access_code' => 'JUNSO-VIP-26',
            'answers' => [
                'full_name' => 'Rina Affiliate',
                'age' => 23,
                'whatsapp' => '081233344455',
                'tiktok_username' => '@rinaglow',
                'shopee_username' => 'rinaglow_shop',
                'consent' => true,
            ],
        ])->assertRedirect()->assertSessionHas('success');

        $sub = AffiliateSubmission::query()->firstOrFail();
        $this->assertSame('Rina Affiliate', $sub->full_name);
        $this->assertSame(23, $sub->age);
        $this->assertSame('6281233344455', $sub->whatsapp_normalized);
        $this->assertSame('@rinaglow', $sub->tiktok_username);
        $this->assertSame('rinaglow_shop', $sub->shopee_username);
        $this->assertTrue($sub->consent_agreed);
    }

    public function test_karyawan_can_read_affiliate_data_while_owner_can_edit_questions_and_submissions(): void
    {
        $owner = $this->makeUser(UserRole::Owner);
        $staff = $this->makeUser(UserRole::Karyawan);

        $form = app(AffiliateFormService::class)->ensureDefaultForm();
        $sub = AffiliateSubmission::query()->create([
            'affiliate_form_id' => $form->id,
            'full_name' => 'Salsa Creator',
            'age' => 25,
            'whatsapp' => '085611223344',
            'whatsapp_normalized' => '6285611223344',
            'tiktok_username' => '@salsabeauty',
            'shopee_username' => 'salsa_id',
            'consent_agreed' => true,
            'answers' => ['full_name' => 'Salsa Creator', 'age' => 25],
            'status' => 'baru',
            'submitted_at' => now(),
        ]);

        // Karyawan bisa baca seluruh data akun affiliate & ekspor CSV, namun tidak bisa edit form/data.
        $this->actingAs($staff)
            ->get('/affiliates')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('affiliates/index')
                ->where('canManage', false)
                ->where('submissions.data.0.full_name', 'Salsa Creator')
                ->where('submissions.data.0.age', 25)
                ->where('submissions.data.0.tiktok_url', 'https://www.tiktok.com/@salsabeauty')
                ->where('forms.0.access_code', null)
            );

        $this->actingAs($staff)->get('/affiliates/export')->assertOk();
        // Karyawan boleh mengedit data affiliate, tetapi tidak boleh menghapusnya.
        $this->actingAs($staff)->put("/affiliates/submissions/{$sub->id}", [
            'full_name' => 'Salsa Creator',
            'age' => 25,
            'tiktok_username' => '@salsabeauty',
            'status' => 'aktif',
            'internal_notes' => 'Dicek staf',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Dicek staf', $sub->fresh()->internal_notes);
        $this->assertSame($staff->id, $sub->fresh()->updated_by);
        $this->actingAs($staff)->delete("/affiliates/submissions/{$sub->id}")->assertForbidden();
        // Semua Karyawan boleh membuat formulir affiliate baru tanpa izin tambahan.
        $this->actingAs($staff)->post('/affiliates/forms', ['title' => 'Form Staf'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('affiliate_forms', ['title' => 'Form Staf', 'created_by' => $staff->id]);

        // Owner bisa edit pertanyaan form (menambah pertanyaan domisili) & edit data affiliate.
        $updatedFields = [...$form->fields, [
            'key' => 'domisili',
            'label' => 'Kota Domisili',
            'type' => 'text',
            'placeholder' => 'Jakarta',
            'helper' => '',
            'required' => false,
            'options' => [],
            'system_map' => null,
        ]];

        $this->actingAs($owner)
            ->put("/affiliates/forms/{$form->id}", [
                'title' => 'Pendataan JUNSO Affiliate Program 2026',
                'slug' => 'affiliate-junso',
                'description' => 'Deskripsi baru',
                'thank_you_message' => 'Terima kasih!',
                'is_active' => true,
                'require_access_code' => false,
                'access_code' => null,
                'fields' => $updatedFields,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $form->refresh();
        $this->assertCount(8, $form->fields);

        $this->actingAs($owner)
            ->put("/affiliates/submissions/{$sub->id}", [
                'full_name' => 'Salsa Creator VIP',
                'age' => 26,
                'whatsapp' => '085611223344',
                'tiktok_username' => '@salsabeauty',
                'shopee_username' => 'salsa_id',
                'status' => 'vip',
                'internal_notes' => 'Sudah dikirim sample kit',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $sub->refresh();
        $this->assertSame('Salsa Creator VIP', $sub->full_name);
        $this->assertSame(26, $sub->age);
        $this->assertSame('vip', $sub->status);
    }

    public function test_tiktok_affiliate_sync_matches_creators_and_live_json_enforces_rbac(): void
    {
        $owner = $this->makeUser(UserRole::Owner);
        $staff = $this->makeUser(UserRole::Karyawan);

        app(OmnichannelSyncService::class)->ensureDefaultChannels();
        $tiktok = Channel::query()->where('code', ChannelCode::TikTok->value)->firstOrFail();
        $tiktok->update([
            'is_active' => true,
            'shop_name' => 'JUNSO STORE',
            'external_shop_id' => '7494241213238052647',
            'access_token' => 'fake_live_token',
            'credentials' => ['shop_cipher' => 'TTP_CIPHER_1'],
        ]);
        CrmSetting::set('tiktok_app_key', 'app_key_test');
        CrmSetting::set('tiktok_app_secret', 'app_secret_test');

        $form = app(AffiliateFormService::class)->ensureDefaultForm();
        $registered = AffiliateSubmission::query()->create([
            'affiliate_form_id' => $form->id,
            'full_name' => 'Dinda Skincare',
            'age' => 24,
            'whatsapp' => '081234567890',
            'whatsapp_normalized' => '6281234567890',
            'tiktok_username' => '@dindaglow',
            'shopee_username' => 'dindaglow_id',
            'consent_agreed' => true,
            'answers' => ['full_name' => 'Dinda Skincare', 'age' => 24],
            'status' => 'aktif',
            'submitted_at' => now(),
        ]);

        Http::fake([
            '*affiliate_seller/202410/orders/search*' => Http::response([
                'code' => 0,
                'message' => 'success',
                'data' => [
                    'orders' => [
                        [
                            'id' => 'TT-AFF-001',
                            'status' => 'COMPLETED',
                            'create_time' => now()->subHours(2)->timestamp,
                            'skus' => [
                                [
                                    'sku_id' => 'SKU-TT-1',
                                    'product_id' => 'PROD-TT-1',
                                    'product_name' => 'Junso Daily Brightening Serum',
                                    'creator_username' => 'DindaGlow',
                                    'content_type' => 'VIDEO',
                                    'quantity' => 2,
                                    'actual_commission_base' => ['amount' => '378000', 'currency' => 'IDR'],
                                    'commission_rate' => 1000,
                                    'estimated_paid_commission' => ['amount' => '37800', 'currency' => 'IDR'],
                                    'actual_paid_commission' => ['amount' => '37800', 'currency' => 'IDR'],
                                ],
                            ],
                        ],
                        [
                            'id' => 'TT-AFF-002',
                            'status' => 'COMPLETED',
                            'create_time' => now()->subHour()->timestamp,
                            'skus' => [
                                [
                                    'sku_id' => 'SKU-TT-2',
                                    'product_id' => 'PROD-TT-2',
                                    'product_name' => 'Junso Gentle Facial Wash',
                                    'creator_username' => 'bella_review',
                                    'content_type' => 'LIVE',
                                    'quantity' => 1,
                                    'actual_commission_base' => ['amount' => '150000', 'currency' => 'IDR'],
                                    'commission_rate' => 1500,
                                    'estimated_paid_commission' => ['amount' => '22500', 'currency' => 'IDR'],
                                ],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $res = app(TikTokAffiliateSyncService::class)->sync(30, true);
        $this->assertTrue($res['ok']);
        $this->assertSame(2, $res['synced']);
        $this->assertSame(1, $res['matched']);

        // 1. Halaman terpisah Kelola Form (/affiliates/forms) bisa diakses Owner & Karyawan.
        $this->actingAs($owner)
            ->get('/affiliates/forms')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('affiliates/forms')
                ->where('canManage', true)
                ->where('forms.0.slug', 'affiliate-junso')
            );

        // 2. Endpoint live JSON (/affiliates/live): Owner melihat GMV & Komisi, Karyawan nol Rupiah!
        $this->actingAs($owner)
            ->getJson('/affiliates/live')
            ->assertOk()
            ->assertJsonPath('canViewFinancials', true)
            ->assertJsonPath('tiktokPerformance.totals.orders_count', 2)
            ->assertJsonPath('tiktokPerformance.totals.units_sold', 3)
            ->assertJsonPath('tiktokPerformance.totals.gmv', 528000)
            ->assertJsonPath('tiktokPerformance.totals.matched_creators', 1)
            ->assertJsonPath('tiktokPerformance.totals.unregistered_creators', 1)
            ->assertJsonPath('tiktokPerformance.unregistered_creators.0.handle', '@bella_review')
            ->assertJsonPath('submissions.data.0.tiktok_perf.orders_count', 1)
            ->assertJsonPath('submissions.data.0.tiktok_perf.gmv', 378000);

        $this->actingAs($staff)
            ->getJson('/affiliates/live')
            ->assertOk()
            ->assertJsonPath('canViewFinancials', false)
            ->assertJsonPath('tiktokPerformance.totals.orders_count', 2)
            ->assertJsonPath('tiktokPerformance.totals.gmv', null)
            ->assertJsonPath('tiktokPerformance.totals.estimated_commission', null)
            ->assertJsonPath('submissions.data.0.tiktok_perf.orders_count', 1)
            ->assertJsonPath('submissions.data.0.tiktok_perf.gmv', null)
            ->assertJsonPath('submissions.data.0.tiktok_perf.commission', null);

        // 3. Ketika kreator @bella_review mengisi form publik /f/affiliate-junso, order lamanya otomatis tertaut!
        $this->post('/f/affiliate-junso', [
            'website_url' => '',
            'answers' => [
                'full_name' => 'Bella Review',
                'age' => 22,
                'whatsapp' => '081999888777',
                'tiktok_username' => '@bella_review',
                'shopee_username' => 'bella_shop',
                'consent' => true,
            ],
        ])->assertRedirect()->assertSessionHas('success');

        $bellaOrder = TikTokAffiliateOrder::query()->where('external_order_id', 'TT-AFF-002')->firstOrFail();
        $this->assertNotNull($bellaOrder->affiliate_submission_id);
    }

    public function test_tiktok_affiliate_sync_handles_missing_partner_scope_gracefully(): void
    {
        app(OmnichannelSyncService::class)->ensureDefaultChannels();
        $tiktok = Channel::query()->where('code', ChannelCode::TikTok->value)->firstOrFail();
        $tiktok->update([
            'is_active' => true,
            'shop_name' => 'JUNSO STORE',
            'external_shop_id' => '7494241213238052647',
            'access_token' => 'fake_live_token',
            'credentials' => ['shop_cipher' => 'TTP_CIPHER_1'],
        ]);
        CrmSetting::set('tiktok_app_key', 'app_key_test');
        CrmSetting::set('tiktok_app_secret', 'app_secret_test');

        Http::fake([
            '*affiliate_seller/*' => Http::response([
                'code' => 105002,
                'message' => 'No permission for this API scope',
            ], 200),
        ]);

        $scopeRes = app(TikTokAffiliateSyncService::class)->sync(30, true);
        $this->assertFalse($scopeRes['ok']);
        $this->assertTrue($scopeRes['scope_missing']);
        $this->assertSame(0, TikTokAffiliateOrder::query()->count());
        $this->assertSame('scope_missing', app(TikTokAffiliateSyncService::class)->statusSummary()['sync_status']);
    }

    public function test_tiktok_creator_marketplace_verifies_followers_viewers_and_enforces_rbac(): void
    {
        $owner = $this->makeUser(UserRole::Owner);
        $staff = $this->makeUser(UserRole::Karyawan);

        app(OmnichannelSyncService::class)->ensureDefaultChannels();
        $tiktok = Channel::query()->where('code', ChannelCode::TikTok->value)->firstOrFail();
        $tiktok->update([
            'is_active' => true,
            'shop_name' => 'JUNSO STORE',
            'external_shop_id' => '7494241213238052647',
            'access_token' => 'fake_live_token',
            'credentials' => ['shop_cipher' => 'TTP_CIPHER_1'],
        ]);
        CrmSetting::set('tiktok_app_key', 'app_key_test');
        CrmSetting::set('tiktok_app_secret', 'app_secret_test');

        $form = app(AffiliateFormService::class)->ensureDefaultForm();
        $validSub = AffiliateSubmission::query()->create([
            'affiliate_form_id' => $form->id,
            'full_name' => 'Nadia Glow',
            'age' => 24,
            'whatsapp' => '081277778888',
            'whatsapp_normalized' => '6281277778888',
            'tiktok_username' => '@nadiaglow',
            'shopee_username' => 'nadiaglow_id',
            'consent_agreed' => true,
            'answers' => ['full_name' => 'Nadia Glow', 'age' => 24],
            'status' => 'baru',
            'submitted_at' => now(),
        ]);
        $fakeSub = AffiliateSubmission::query()->create([
            'affiliate_form_id' => $form->id,
            'full_name' => 'Akun Salah Ketik',
            'age' => 21,
            'whatsapp' => '081200001111',
            'whatsapp_normalized' => '6281200001111',
            'tiktok_username' => '@tidak_ada_xyz',
            'shopee_username' => 'belum ada',
            'consent_agreed' => true,
            'answers' => ['full_name' => 'Akun Salah Ketik', 'age' => 21],
            'status' => 'baru',
            'submitted_at' => now()->subMinute(),
        ]);

        Http::fake([
            '*affiliate_seller/202508/marketplace_creators/search*' => function ($request) {
                $payload = json_decode((string) $request->body(), true);
                if (($payload['keyword'] ?? '') === 'nadiaglow') {
                    return Http::response([
                        'code' => 0,
                        'message' => 'success',
                        'data' => [
                            'creators' => [
                                [
                                    'creator_user_id' => 'CR-998877',
                                    'username' => 'nadiaglow',
                                    'nickname' => 'Nadia Skincare ID',
                                    'creator_level' => 3,
                                    'avatar' => ['url' => 'https://example.test/nadia.jpg'],
                                    'follower_count' => 23241,
                                    'avg_ec_video_view_count' => 8500,
                                    'avg_ec_live_uv' => 1331,
                                    'gmv' => ['amount' => '15000000', 'currency' => 'IDR'],
                                ],
                            ],
                        ],
                    ], 200);
                }

                return Http::response([
                    'code' => 0,
                    'message' => 'success',
                    'data' => ['creators' => []],
                ], 200);
            },
        ]);

        $this->actingAs($owner)
            ->post("/affiliates/submissions/{$validSub->id}/verify-tiktok")
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->actingAs($owner)
            ->post("/affiliates/submissions/{$fakeSub->id}/verify-tiktok")
            ->assertRedirect();

        $validSub->refresh();
        $fakeSub->refresh();

        $this->assertSame('verified', $validSub->tiktok_verify_status);
        $this->assertSame(23241, $validSub->tiktok_followers);
        $this->assertSame(8500, $validSub->tiktok_avg_video_views);
        $this->assertSame(1331, $validSub->tiktok_avg_live_views);
        $this->assertSame(15000000, $validSub->tiktok_creator_gmv);
        $this->assertSame('not_found', $fakeSub->tiktok_verify_status);

        // Live JSON: Owner melihat Followers, Viewers, DAN Est. GMV; Karyawan melihat Followers & Viewers TANPA GMV!
        $this->actingAs($owner)
            ->getJson('/affiliates/live?verify=verified')
            ->assertOk()
            ->assertJsonPath('summary.verified_tiktok', 1)
            ->assertJsonPath('submissions.data.0.tiktok_verify_status', 'verified')
            ->assertJsonPath('submissions.data.0.tiktok_followers', 23241)
            ->assertJsonPath('submissions.data.0.tiktok_avg_video_views', 8500)
            ->assertJsonPath('submissions.data.0.tiktok_avg_live_views', 1331)
            ->assertJsonPath('submissions.data.0.tiktok_creator_gmv', 15000000);

        $this->actingAs($staff)
            ->getJson('/affiliates/live?verify=verified')
            ->assertOk()
            ->assertJsonPath('submissions.data.0.tiktok_followers', 23241)
            ->assertJsonPath('submissions.data.0.tiktok_avg_video_views', 8500)
            ->assertJsonPath('submissions.data.0.tiktok_avg_live_views', 1331)
            ->assertJsonPath('submissions.data.0.tiktok_creator_gmv', null);

        // Karyawan tidak bisa memicu endpoint POST verify (khusus Owner & Admin).
        $this->actingAs($staff)
            ->post("/affiliates/submissions/{$validSub->id}/verify-tiktok")
            ->assertForbidden();
    }
}
