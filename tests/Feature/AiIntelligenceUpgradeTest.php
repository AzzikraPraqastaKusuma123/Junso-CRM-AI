<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\AssistantAction;
use App\Models\AssistantFile;
use App\Models\Channel;
use App\Models\ContentPost;
use App\Models\CrmSetting;
use App\Models\LiveSession;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\PurchaseOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class AiIntelligenceUpgradeTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(UserRole $role, string $email): User
    {
        return User::query()->create([
            'name' => ucfirst($role->value).' Test',
            'email' => $email,
            'role' => $role,
            'password' => 'Rahasia1234!',
            'is_active' => true,
        ]);
    }

    /**
     * @return array{channel: Channel, mainSku: MasterSku, thinSku: MasterSku, deadSku: MasterSku, lowSku: MasterSku}
     */
    private function seedScenario(): array
    {
        $channel = Channel::query()->create([
            'code' => ChannelCode::TikTok->value,
            'name' => 'TikTok Shop',
            'mode' => 'sandbox',
            'is_active' => true,
        ]);

        $mainSku = MasterSku::query()->create([
            'sku' => 'JUNSOSS',
            'name' => 'Sun Shield Spray',
            'product_name' => 'Sun Shield Spray',
            'price' => 100000,
            'cost_price' => 35000,
            'packaging_cost' => 5000,
            'stock_on_hand' => 25,
            'safety_buffer' => 5,
            'is_sellable' => true,
            'is_active' => true,
            'is_bundle' => false,
        ]);

        $thinSku = MasterSku::query()->create([
            'sku' => 'JUNSOTHIN',
            'name' => 'Toner Tipis',
            'product_name' => 'Toner Tipis',
            'price' => 100000,
            'cost_price' => 82000,
            'packaging_cost' => 3000,
            'stock_on_hand' => 40,
            'safety_buffer' => 5,
            'is_sellable' => true,
            'is_active' => true,
            'is_bundle' => false,
        ]);

        $deadSku = MasterSku::query()->create([
            'sku' => 'JUNSODEAD',
            'name' => 'Masker Lama',
            'product_name' => 'Masker Lama',
            'price' => 90000,
            'cost_price' => 30000,
            'stock_on_hand' => 60,
            'safety_buffer' => 5,
            'is_sellable' => true,
            'is_active' => true,
            'is_bundle' => false,
        ]);

        $lowSku = MasterSku::query()->create([
            'sku' => 'JUNSOLOW',
            'name' => 'Facewash Kritis',
            'product_name' => 'Facewash Kritis',
            'price' => 85000,
            'cost_price' => 30000,
            'stock_on_hand' => 2,
            'safety_buffer' => 10,
            'is_sellable' => true,
            'is_active' => true,
            'is_bundle' => false,
        ]);

        // Paid orders at 19:30 WIB (12:30 UTC) with official 10% platform fee
        $peakTimeUtc = Carbon::now('Asia/Jakarta')->subDays(2)->setTime(19, 30)->utc();
        for ($i = 1; $i <= 3; $i++) {
            $ord = OmnichannelOrder::query()->create([
                'channel_id' => $channel->id,
                'external_order_id' => "TT-PAID-{$i}",
                'order_number' => "TT-PAID-{$i}",
                'status_unified' => UnifiedOrderStatus::Completed,
                'status_raw' => 'COMPLETED',
                'subtotal' => 200000,
                'platform_fee' => 20000,
                'gross_amount' => 200000,
                'net_payout' => 180000,
                'fee_source' => 'tiktok_settled',
                'is_sample' => false,
                'buyer_name' => "Pembeli {$i}",
                'ordered_at' => $peakTimeUtc->copy()->addMinutes($i * 5),
            ]);
            $ord->items()->create([
                'master_sku_id' => $mainSku->id,
                'sku' => $mainSku->sku,
                'product_name' => $mainSku->name,
                'qty' => 2,
                'unit_price' => 100000,
                'line_total' => 200000,
            ]);
        }

        // Stuck shipment (> 3 days shipped)
        OmnichannelOrder::query()->create([
            'channel_id' => $channel->id,
            'external_order_id' => 'TT-STUCK-1',
            'order_number' => 'TT-STUCK-1',
            'status_unified' => UnifiedOrderStatus::Shipped,
            'status_raw' => 'IN_TRANSIT',
            'subtotal' => 100000,
            'gross_amount' => 100000,
            'net_payout' => 90000,
            'is_sample' => false,
            'buyer_name' => 'Pembeli Terhambat',
            'shipping_provider' => 'JNE',
            'ordered_at' => now()->subDays(6),
            'shipped_at' => now()->subDays(5),
        ]);

        // Viral content with 0 orders + winning content with orders
        ContentPost::query()->create([
            'platform' => 'tiktok',
            'external_id' => 'vid-viral-0',
            'title' => 'Tips atasi kulit kusam dalam 7 hari',
            'pillar' => 'edukasi',
            'posted_at' => now()->subDays(3),
            'views' => 5500,
            'likes' => 320,
            'orders_count' => 0,
            'account_type' => 'official',
        ]);

        ContentPost::query()->create([
            'platform' => 'tiktok',
            'external_id' => 'vid-win-1',
            'title' => 'Cara pakai Sun Shield anti lengket',
            'pillar' => 'review',
            'posted_at' => now()->subDays(2),
            'views' => 2000,
            'likes' => 180,
            'orders_count' => 12,
            'account_type' => 'official',
        ]);

        // Official LIVE session
        LiveSession::query()->create([
            'platform' => 'tiktok',
            'external_id' => 'live-1',
            'host_name' => 'Host Rina',
            'title' => 'Flash Sale Malam JUNSO',
            'started_at' => now()->subDays(1)->subHours(2),
            'ended_at' => now()->subDays(1),
            'viewers_total' => 850,
            'peak_viewers' => 145,
            'orders_count' => 18,
            'gmv' => 2700000,
            'account_type' => 'official',
        ]);

        return compact('channel', 'mainSku', 'thinSku', 'deadSku', 'lowSku');
    }

    public function test_anomaly_radar_detects_risks_and_enforces_owner_only_margin_privacy(): void
    {
        $this->seedScenario();
        $owner = $this->makeUser(UserRole::Owner, 'owner-radar@junso.test');
        $staff = $this->makeUser(UserRole::Karyawan, 'staff-radar@junso.test');

        $ownerRes = $this->actingAs($owner)
            ->postJson('/assistant/ask', ['message' => 'Cek radar anomali dan kebocoran margin hari ini', 'page' => '/orders'])
            ->assertOk()
            ->json();

        $ownerJson = json_encode($ownerRes, JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Kebocoran Margin', (string) $ownerJson);
        $this->assertStringContainsString('JUNSOTHIN', (string) $ownerJson);
        $this->assertStringContainsString('Pengiriman Terhambat', (string) $ownerJson);
        $this->assertStringContainsString('Stok Habis / Kritis', (string) $ownerJson);
        $this->assertStringContainsString('Dead Stock (>30 Hari)', (string) $ownerJson);
        $this->assertStringContainsString('Konten Viral 0 Order', (string) $ownerJson);

        $staffRes = $this->actingAs($staff)
            ->postJson('/assistant/ask', ['message' => 'Cek radar anomali operasional hari ini', 'page' => '/orders'])
            ->assertOk()
            ->json();

        $staffJson = json_encode($staffRes);
        $this->assertStringContainsString('Pengiriman Terhambat', (string) $staffJson);
        $this->assertStringContainsString('Dead Stock (>30 Hari)', (string) $staffJson);
        $this->assertStringNotContainsString('Kebocoran Margin', (string) $staffJson);
        $this->assertDoesNotMatchRegularExpression('/\bRp\s?\d/i', (string) $staffJson);
    }

    public function test_promo_and_target_simulator_computes_accurate_numbers_and_blocks_karyawan(): void
    {
        $this->seedScenario();
        $owner = $this->makeUser(UserRole::Owner, 'owner-sim@junso.test');
        $staff = $this->makeUser(UserRole::Karyawan, 'staff-sim@junso.test');

        // Promo simulator: price 100k, HPP+pack 40k, fee 10%, disc 15% => promoPrice 85k, mktFee 8.5k, aff 10% (8.5k) => net 28k (32.9%)
        $promoRes = $this->actingAs($owner)
            ->postJson('/assistant/ask', ['message' => 'Simulasi diskon 15% komisi affiliate 10% JUNSOSS', 'page' => '/finance'])
            ->assertOk()
            ->json();

        $promoJson = json_encode($promoRes);
        $this->assertStringContainsString('JUNSOSS', (string) $promoJson);
        $this->assertStringContainsString('Rp 85.000', (string) $promoJson);
        $this->assertStringContainsString('Rp 28.000', (string) $promoJson);
        $this->assertStringContainsString('32.9%', (string) $promoJson);

        // Target omzet simulator
        $targetRes = $this->actingAs($owner)
            ->postJson('/assistant/ask', ['message' => 'Simulasi target omzet bulan ini Rp 100 juta', 'page' => '/finance'])
            ->assertOk()
            ->json();

        $targetJson = json_encode($targetRes, JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Rp 100.000.000', (string) $targetJson);
        $this->assertStringContainsString('Target Order / Hari', (string) $targetJson);

        // Karyawan strictly blocked with zero rupiah leak
        $staffRes = $this->actingAs($staff)
            ->postJson('/assistant/ask', ['message' => 'Simulasi diskon 15% JUNSOSS', 'page' => '/'])
            ->assertOk()
            ->json();

        $staffJson = json_encode($staffRes);
        $this->assertStringContainsString('Owner', (string) $staffJson);
        $this->assertDoesNotMatchRegularExpression('/\bRp\s?\d/i', (string) $staffJson);
    }

    public function test_winning_formula_correlates_wib_peak_hour_host_and_pillars_with_rbac(): void
    {
        $this->seedScenario();
        $owner = $this->makeUser(UserRole::Owner, 'owner-formula@junso.test');
        $staff = $this->makeUser(UserRole::Karyawan, 'staff-formula@junso.test');

        $ownerRes = $this->actingAs($owner)
            ->postJson('/assistant/ask', ['message' => 'Analisis formula menang jam beli WIB, host LIVE, dan pilar konten', 'page' => '/live'])
            ->assertOk()
            ->json();

        $ownerJson = json_encode($ownerRes, JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('18-20 WIB', (string) $ownerJson);
        $this->assertStringContainsString('Host Rina', (string) $ownerJson);
        $this->assertStringContainsString('Review Produk', (string) $ownerJson);
        $this->assertStringContainsString('GMV', (string) $ownerJson);

        $staffRes = $this->actingAs($staff)
            ->postJson('/assistant/ask', ['message' => 'Analisis formula menang jam beli WIB, host LIVE, dan pilar konten', 'page' => '/live'])
            ->assertOk()
            ->json();

        $staffJson = json_encode($staffRes);
        $this->assertStringContainsString('18-20 WIB', (string) $staffJson);
        $this->assertStringContainsString('Host Rina', (string) $staffJson);
        $this->assertStringNotContainsString('GMV', (string) $staffJson);
        $this->assertDoesNotMatchRegularExpression('/\bRp\s?\d/i', (string) $staffJson);
    }

    public function test_weekly_executive_pack_generates_downloadable_docx_without_rupiah_for_karyawan(): void
    {
        Storage::fake('local');
        $this->seedScenario();
        $owner = $this->makeUser(UserRole::Owner, 'owner-pack@junso.test');
        $staff = $this->makeUser(UserRole::Karyawan, 'staff-pack@junso.test');

        $ownerRes = $this->actingAs($owner)
            ->postJson('/assistant/ask', ['message' => 'Buatkan paket bahan rapat mingguan dalam Word', 'page' => '/'])
            ->assertOk()
            ->json();

        $ownerFileBlock = collect($ownerRes['blocks'] ?? [])->firstWhere('type', 'file');
        $this->assertNotNull($ownerFileBlock);
        $this->assertStringEndsWith('.docx', (string) $ownerFileBlock['name']);
        $this->actingAs($owner)->get($ownerFileBlock['url'])->assertOk();

        $staffRes = $this->actingAs($staff)
            ->postJson('/assistant/ask', ['message' => 'Buatkan paket bahan rapat mingguan dalam Word', 'page' => '/'])
            ->assertOk()
            ->json();

        $staffJson = json_encode($staffRes);
        $this->assertDoesNotMatchRegularExpression('/\bRp\s?\d/i', (string) $staffJson);

        $staffFileBlock = collect($staffRes['blocks'] ?? [])->firstWhere('type', 'file');
        $this->assertNotNull($staffFileBlock);
        $fileRecord = AssistantFile::query()->findOrFail($staffFileBlock['id']);
        $absPath = Storage::disk('local')->path($fileRecord->path);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($absPath) === true);
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        $this->assertDoesNotMatchRegularExpression('/\bRp\s?\d/i', $xml);
    }

    public function test_one_click_confirmed_actions_create_po_push_stock_and_save_targets(): void
    {
        $this->seedScenario();
        $owner = $this->makeUser(UserRole::Owner, 'owner-act@junso.test');
        $staff = $this->makeUser(UserRole::Karyawan, 'staff-act@junso.test');
        $staff->syncPermissions([]);

        // 1. Draft PO restock (must NOT create PO until Owner presses ACC)
        $poPrompt = $this->actingAs($owner)
            ->postJson('/assistant/ask', ['message' => 'Buatkan draft PO restock untuk SKU kritis', 'page' => '/warehouse'])
            ->assertOk()
            ->json();

        $poActionBlock = collect($poPrompt['blocks'] ?? [])->firstWhere('type', 'action');
        $this->assertNotNull($poActionBlock);
        $this->assertSame('create_restock_po', $poActionBlock['kind']);
        $this->assertSame(0, PurchaseOrder::query()->count());

        $this->actingAs($owner)
            ->postJson("/assistant/actions/{$poActionBlock['id']}/approve")
            ->assertOk()
            ->assertJsonPath('action.status', 'approved');

        $this->assertSame(1, PurchaseOrder::query()->count());
        $po = PurchaseOrder::query()->with('items.masterSku')->firstOrFail();
        $this->assertSame('JUNSOLOW', $po->items->first()?->masterSku?->sku);

        // 2. Push marketplace stock (requires ACC)
        $pushPrompt = $this->actingAs($owner)
            ->postJson('/assistant/ask', ['message' => 'Dorong stok JUNSOSS ke marketplace', 'page' => '/inventory'])
            ->assertOk()
            ->json();

        $pushActionBlock = collect($pushPrompt['blocks'] ?? [])->firstWhere('type', 'action');
        $this->assertNotNull($pushActionBlock);
        $this->assertSame('push_marketplace_stock', $pushActionBlock['kind']);

        $this->actingAs($owner)
            ->postJson("/assistant/actions/{$pushActionBlock['id']}/approve")
            ->assertOk()
            ->assertJsonPath('action.status', 'approved');

        // 3. Save Business Targets (Owner-only, requires ACC)
        $targetPrompt = $this->actingAs($owner)
            ->postJson('/assistant/ask', ['message' => 'Atur standar target omzet Rp 120 juta margin minimal 30% safety stock 21 hari', 'page' => '/finance'])
            ->assertOk()
            ->json();

        $targetActionBlock = collect($targetPrompt['blocks'] ?? [])->firstWhere('type', 'action');
        $this->assertNotNull($targetActionBlock);
        $this->assertSame('save_business_targets', $targetActionBlock['kind']);

        $this->actingAs($owner)
            ->postJson("/assistant/actions/{$targetActionBlock['id']}/approve")
            ->assertOk()
            ->assertJsonPath('action.status', 'approved');

        $this->assertSame('120000000', CrmSetting::get('ai_business_target_monthly_revenue'));
        $this->assertSame('30', CrmSetting::get('ai_business_min_margin_pct'));
        $this->assertSame('21', CrmSetting::get('ai_business_safety_stock_days'));

        // 4. Karyawan without StockManage cannot create PO or save business targets
        $staffPoRes = $this->actingAs($staff)
            ->postJson('/assistant/ask', ['message' => 'Buatkan draft PO restock untuk SKU kritis', 'page' => '/warehouse'])
            ->assertOk()
            ->json();
        $this->assertNull(collect($staffPoRes['blocks'] ?? [])->firstWhere('type', 'action'));

        $staffTargetRes = $this->actingAs($staff)
            ->postJson('/assistant/ask', ['message' => 'Simpan target omzet Rp 100 juta', 'page' => '/'])
            ->assertOk()
            ->json();
        $this->assertNull(collect($staffTargetRes['blocks'] ?? [])->firstWhere('type', 'action'));
        $this->assertSame(3, AssistantAction::query()->count());
    }

    public function test_page_aware_suggestions_adapt_to_active_page_and_role(): void
    {
        $owner = $this->makeUser(UserRole::Owner, 'owner-page@junso.test');
        $staff = $this->makeUser(UserRole::Karyawan, 'staff-page@junso.test');
        $admin = $this->makeUser(UserRole::Administrator, 'admin-page@junso.test');

        $this->actingAs($owner)
            ->getJson('/assistant/suggestions?page=/finance')
            ->assertOk()
            ->assertJsonPath('page_label', 'Keuangan dan Laba')
            ->assertJsonFragment(['Simulasi target omzet bulanan Rp 100 juta']);

        $staffWarehouse = $this->actingAs($staff)
            ->getJson('/assistant/suggestions?page=/warehouse')
            ->assertOk()
            ->assertJsonPath('page_label', 'Gudang ERP')
            ->json();
        $this->assertStringNotContainsString('margin', strtolower(json_encode($staffWarehouse) ?: ''));

        $this->actingAs($admin)
            ->getJson('/assistant/suggestions?page=/admin/ai-usage')
            ->assertOk()
            ->assertJsonPath('page_label', 'Panel Admin')
            ->assertJsonFragment(['Analisis pemakaian token AI dan proyeksi kuota bulan ini']);
    }
}
