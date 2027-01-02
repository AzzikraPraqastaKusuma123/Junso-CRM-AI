<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\Channel;
use App\Models\CrmSetting;
use App\Models\MasterSku;
use App\Models\SystemAlert;
use App\Models\User;
use App\Services\ApiConnectionMonitorService;
use App\Services\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

class StockAndApiNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_stock_drop_triggers_low_stock_out_of_stock_and_auto_resolves_on_restock(): void
    {
        $sku = MasterSku::query()->create([
            'sku' => 'JNS-ALERT-01',
            'name' => 'Junso Cleanser 100ml',
            'product_name' => 'Junso Cleanser',
            'price' => 95000,
            'stock_on_hand' => 20,
            'safety_buffer' => 10,
            'is_sellable' => true,
            'is_active' => true,
        ]);

        $inventory = app(InventoryService::class);

        // Turun ke 8 pcs (<= safety_buffer 10) -> alert warning + notifikasi lonceng Owner & Karyawan
        $inventory->adjustStock($sku, -12, 'manual_test', 'ref-1', 'Pengujian stok menipis', pushToChannels: false);

        $lowAlert = SystemAlert::query()->where('code', "stock.low.{$sku->id}")->open()->first();
        $this->assertNotNull($lowAlert);
        $this->assertSame(SystemAlert::SEVERITY_WARNING, $lowAlert->severity);
        $this->assertSame(2, ActivityEvent::query()->where('action', "stock.low.{$sku->id}")->count());

        // Turun lagi ke 6 pcs (masih menipis dalam masa cooldown) -> tidak spam ActivityEvent baru
        $inventory->adjustStock($sku->fresh(), -2, 'manual_test', 'ref-2', 'Masih menipis', pushToChannels: false);
        $this->assertSame(2, ActivityEvent::query()->where('action', "stock.low.{$sku->id}")->count());

        // Turun sampai 0 pcs -> naik level menjadi CRITICAL (stock.out), alert low lama ditutup
        $inventory->adjustStock($sku->fresh(), -6, 'manual_test', 'ref-3', 'Habis terjual', pushToChannels: false);

        $outAlert = SystemAlert::query()->where('code', "stock.out.{$sku->id}")->open()->first();
        $this->assertNotNull($outAlert);
        $this->assertSame(SystemAlert::SEVERITY_CRITICAL, $outAlert->severity);
        $this->assertSame(0, SystemAlert::query()->where('code', "stock.low.{$sku->id}")->open()->count());
        $this->assertSame(2, ActivityEvent::query()->where('action', "stock.out.{$sku->id}")->count());

        // Restok +30 pcs -> semua alert stok otomatis resolved
        $inventory->adjustStock($sku->fresh(), 30, 'manual_test', 'ref-4', 'Restok gudang', pushToChannels: false);

        $this->assertSame(0, SystemAlert::query()->whereIn('code', ["stock.out.{$sku->id}", "stock.low.{$sku->id}"])->open()->count());
    }

    public function test_api_connection_monitor_notifies_when_incomplete_and_resolves_when_all_connected(): void
    {
        $monitor = app(ApiConnectionMonitorService::class);

        // Kondisi awal: belum ada API yang terhubung -> buka alert + kirim notifikasi Admin & Owner
        $snapIncomplete = $monitor->syncAlerts(true);
        $this->assertFalse($snapIncomplete['all_connected']);
        $this->assertSame(8, $snapIncomplete['total']);
        $this->assertGreaterThan(0, $snapIncomplete['disconnected_count']);

        $alert = SystemAlert::query()->where('code', ApiConnectionMonitorService::ALERT_CODE)->open()->first();
        $this->assertNotNull($alert);
        $apiEvents = ActivityEvent::query()->where('module', 'Koneksi API')->get();
        $this->assertCount(1, $apiEvents);
        $this->assertSame(UserRole::Administrator->value, $apiEvents->first()->target_role);

        // Konfigurasi & hubungkan seluruh 8 API
        foreach ([
            'junso_web_base_url' => 'https://junso.id',
            'junso_bridge_secret' => 'web_secret',
            'tiktok_app_key' => 'tt_key',
            'tiktok_app_secret' => 'tt_secret',
            'shopee_partner_id' => '2001234',
            'shopee_partner_key' => 'sp_secret',
            'tiktok_content_client_key' => 'ttc_key',
            'tiktok_content_client_secret' => 'ttc_secret',
            'shopee_video_partner_id' => '2002001',
            'shopee_video_partner_key' => 'spv_secret',
            'shopee_live_partner_id' => '2002002',
            'shopee_live_partner_key' => 'spl_secret',
            'meta_app_id' => 'meta_app_123',
            'meta_app_secret' => 'meta_secret_123',
            'ai_provider' => 'gemini',
            'ai_api_key' => 'gem_api_key',
        ] as $k => $v) {
            CrmSetting::set($k, $v);
        }

        Channel::query()->create([
            'code' => ChannelCode::TikTok->value,
            'name' => 'TikTok Shop',
            'external_shop_id' => '7495111',
            'access_token' => 'tt_tok',
            'token_expires_at' => now()->addDays(5),
            'mode' => 'live',
            'is_active' => true,
        ]);
        Channel::query()->create([
            'code' => ChannelCode::Shopee->value,
            'name' => 'Shopee',
            'external_shop_id' => '998877',
            'access_token' => 'sp_tok',
            'token_expires_at' => now()->addDays(5),
            'mode' => 'live',
            'is_active' => true,
        ]);

        CrmSetting::set('tiktok_content_tokens', Crypt::encryptString(json_encode(['refresh_token' => 'ttc_ref'])));
        CrmSetting::set('shopee_video_tokens', Crypt::encryptString(json_encode(['refresh_token' => 'spv_ref', 'shop_id' => '998877'])));
        CrmSetting::set('shopee_live_tokens', Crypt::encryptString(json_encode(['refresh_token' => 'spl_ref', 'user_id' => '554433'])));
        CrmSetting::set('meta_connection', Crypt::encryptString(json_encode([
            'selected_page_id' => '112233',
            'pages' => [[
                'id' => '112233',
                'name' => 'Junso Official',
                'token' => 'meta_page_tok',
                'ig_id' => '999',
                'ig_username' => 'junsoofficial',
            ]],
        ])));

        $snapComplete = $monitor->syncAlerts(true);
        $this->assertTrue($snapComplete['all_connected']);
        $this->assertSame(8, $snapComplete['connected_count']);
        $this->assertSame(0, $snapComplete['disconnected_count']);
        $this->assertSame(0, SystemAlert::query()->where('code', ApiConnectionMonitorService::ALERT_CODE)->open()->count());
    }

    public function test_shared_props_expose_stock_alerts_and_role_scoped_api_status(): void
    {
        MasterSku::query()->create([
            'sku' => 'JNS-LOW-01',
            'name' => 'Junso Toner',
            'product_name' => 'Junso Toner',
            'price' => 80000,
            'stock_on_hand' => 0,
            'safety_buffer' => 5,
            'is_sellable' => true,
            'is_active' => true,
        ]);

        $admin = User::factory()->create(['role' => UserRole::Administrator->value]);
        $owner = User::factory()->create(['role' => UserRole::Owner->value]);
        $karyawan = User::factory()->create(['role' => UserRole::Karyawan->value]);

        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('stockAlerts.out_of_stock_count', 1)
                ->where('stockAlerts.total_count', 1)
                ->where('apiConnectionStatus.all_connected', false)
                ->where('apiConnectionStatus.total', 8)
            );

        $this->actingAs($owner)
            ->get('/owner')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('stockAlerts.out_of_stock_count', 1)
                ->where('apiConnectionStatus', null)
                ->where('adminAlerts', null)
            );

        $this->actingAs($karyawan)
            ->get('/karyawan')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('stockAlerts.out_of_stock_count', 1)
                ->where('apiConnectionStatus', null)
                ->where('adminAlerts', null)
            );
    }

    public function test_console_commands_for_stock_and_api_alerts_run_cleanly(): void
    {
        $this->artisan('crm:check-stock-alerts')->assertSuccessful();
        $this->artisan('crm:check-api-connections --silent')->assertSuccessful();
    }

    public function test_bell_notifications_are_isolated_by_role_and_sanitize_api_wording_for_non_admins(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Administrator->value]);
        $owner = User::factory()->create(['role' => UserRole::Owner->value]);
        $karyawan = User::factory()->create(['role' => UserRole::Karyawan->value]);

        ActivityEvent::query()->create([
            'actor_id' => null,
            'module' => 'Koneksi API',
            'action' => 'api.incomplete.test',
            'message' => 'Koneksi API TikTok belum lengkap di Setelan API.',
            'link' => '/settings',
            'target_role' => UserRole::Administrator->value,
        ]);
        ActivityEvent::query()->create([
            'actor_id' => null,
            'module' => 'Keuangan',
            'action' => 'finance.expenses.store',
            'message' => 'Biaya iklan bulan ini tercatat Rp 2.500.000.',
            'link' => '/finance',
            'target_role' => UserRole::Owner->value,
        ]);
        ActivityEvent::query()->create([
            'actor_id' => null,
            'module' => 'Pesanan',
            'action' => 'orders.incoming',
            'message' => 'Pesanan baru masuk via API TikTok Shop.',
            'public_message' => 'Pesanan baru masuk via API TikTok Shop.',
            'link' => '/orders',
        ]);

        $adminModules = ActivityEvent::query()->visibleTo($admin)->pluck('module')->all();
        $ownerEvents = ActivityEvent::query()->visibleTo($owner)->get();
        $staffEvents = ActivityEvent::query()->visibleTo($karyawan)->get();

        // Admin hanya menerima notifikasi teknis/sistem, bukan broadcast pesanan atau keuangan Owner.
        $this->assertContains('Koneksi API', $adminModules);
        $this->assertNotContains('Keuangan', $adminModules);
        $this->assertNotContains('Pesanan', $adminModules);

        // Owner menerima Keuangan & Pesanan, tidak menerima Koneksi API, dan teks API disamarkan.
        $this->assertContains('Keuangan', $ownerEvents->pluck('module')->all());
        $this->assertContains('Pesanan', $ownerEvents->pluck('module')->all());
        $this->assertNotContains('Koneksi API', $ownerEvents->pluck('module')->all());
        foreach ($ownerEvents as $ev) {
            $this->assertStringNotContainsString('API', $ev->messageFor($owner));
            $this->assertStringNotContainsString('API', $ev->moduleFor($owner));
        }

        // Karyawan hanya menerima Pesanan, tidak menerima Koneksi API maupun Keuangan, dan bebas teks API.
        $this->assertContains('Pesanan', $staffEvents->pluck('module')->all());
        $this->assertNotContains('Keuangan', $staffEvents->pluck('module')->all());
        $this->assertNotContains('Koneksi API', $staffEvents->pluck('module')->all());
        foreach ($staffEvents as $ev) {
            $this->assertStringNotContainsString('API', $ev->messageFor($karyawan));
            $this->assertStringNotContainsString('API', $ev->moduleFor($karyawan));
        }
    }
}
