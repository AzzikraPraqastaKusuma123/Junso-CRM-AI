<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\AiMarketingJob;
use App\Models\Channel;
use App\Models\ContentBrief;
use App\Models\ContentPost;
use App\Models\CrmSetting;
use App\Models\MarketplaceProductStat;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\QcComplaint;
use App\Models\User;
use App\Services\Assistant\JunsoMarketingBrain;
use App\Services\Assistant\MarketingMetricsCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HeadOfMarketingBrainTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(UserRole $role, string $email): User
    {
        return User::query()->create([
            'name' => ucfirst($role->value).' HoM',
            'email' => $email,
            'role' => $role,
            'password' => 'Rahasia1234!',
            'is_active' => true,
        ]);
    }

    public function test_calculator_passes_all_head_of_marketing_acceptance_formulas_t01_to_t16(): void
    {
        $calc = new MarketingMetricsCalculator;

        // T01: Website decomposition R = T x q x a
        $t01 = $calc->decomposeRevenue(1200, 36, 5_040_000, 1500, 30, 4_500_000);
        $this->assertTrue($t01['valid']);
        $this->assertEquals(-540_000.0, $t01['delta_revenue']);
        $this->assertEquals(1_260_000.0, $t01['effects']['traffic']);
        $this->assertEquals(-2_100_000.0, $t01['effects']['order_per_session']);
        $this->assertEquals(300_000.0, $t01['effects']['aov']);
        $this->assertEquals(-540_000.0, $t01['effects']['sum_check']);
        $this->assertSame('order_per_session', $t01['largest_driver']);

        // T02: Promo 2+1 and 3+2 tiered comparison
        $t02 = $calc->compareTieredPromo(100_000, 40_000, 10.0, 10_000, 25_000, 100);
        $tiers = collect($t02['tiers'])->keyBy('code');
        $this->assertEquals(25_000.0, $tiers['b2g1']['k2']);
        $this->assertEquals(8_333.33, $tiers['b2g1']['k2_per_unit']);
        $this->assertSame(260, $tiers['b2g1']['breakeven_orders_vs_baseline']);
        $this->assertEquals(35_000.0, $tiers['b3g2']['k2']);
        $this->assertEquals(7_000.0, $tiers['b3g2']['k2_per_unit']);
        $this->assertSame(329, $tiers['b3g2']['breakeven_orders_vs_baseline']);

        // T03: Promo 2+1 with media 80k on net 200k => ROAS 2.5x, break-even 4x, K2 -30k
        $t03 = $calc->compareTieredPromo(100_000, 40_000, 10.0, 10_000, 80_000, 100);
        $b2g1HighMedia = collect($t03['tiers'])->firstWhere('code', 'b2g1');
        $this->assertEquals(2.5, $b2g1HighMedia['roas']);
        $this->assertEquals(4.0, $b2g1HighMedia['break_even_roas']);
        $this->assertEquals(-30_000.0, $b2g1HighMedia['k2']);

        // T06: Distinct CVR denominators (impresi 0.04%, klik 2%, pengunjung 4%)
        $t06 = $calc->funnelRates(30_000, 600, 300, 12);
        $this->assertEquals(0.04, $t06['cvr_impresi_pct']);
        $this->assertEquals(2.0, $t06['cvr_klik_pct']);
        $this->assertEquals(4.0, $t06['cvr_pengunjung_pct']);

        // T07: Weighted combined rate (1/2 + 9/98 => 10/100 = 10%, not 29.59%)
        $t07 = $calc->weightedRate([
            ['numerator' => 1, 'denominator' => 2],
            ['numerator' => 9, 'denominator' => 98],
        ]);
        $this->assertEquals(10.0, $t07['rate_pct']);

        // T08: Contribution economics R=250k, K1=108k, K2=48k
        $t08 = $calc->contributionEconomics(300_000, 20_000, 30_000, 125_000, 17_000, 60_000);
        $this->assertEquals(250_000.0, $t08['net_sales_r']);
        $this->assertEquals(108_000.0, $t08['k1']);
        $this->assertEquals(48_000.0, $t08['k2']);

        // T09: Zero spend & missing HPP (never substitute 0 for missing HPP)
        $t09 = $calc->contributionEconomics(200_000, 0, 0, null, 10_000, 0);
        $this->assertNull($t09['attributed_roas']);
        $this->assertNull($t09['k1']);
        $this->assertNotEmpty($t09['notes']);

        // T10: Content efficiency per 1.000 views
        $t10a = $calc->contentEfficiency(10_000, 200, 4);
        $t10b = $calc->contentEfficiency(2_500, 100, 5);
        $this->assertEquals(20.0, $t10a['clicks_per_1k_views']);
        $this->assertEquals(0.4, $t10a['orders_per_1k_views']);
        $this->assertEquals(40.0, $t10b['clicks_per_1k_views']);
        $this->assertEquals(2.0, $t10b['orders_per_1k_views']);

        // T12: LIVE contribution per hour
        $t12a = $calc->liveContributionPerHour(90, 120_000);
        $t12b = $calc->liveContributionPerHour(180, 150_000);
        $this->assertEquals(80_000.0, $t12a['per_hour']);
        $this->assertEquals(50_000.0, $t12b['per_hour']);
        $this->assertEquals(150_000.0, $t12b['total']);

        // T13: Mature cohort repeat rate (18 / 80 = 22.5%, 20 immature)
        $t13 = $calc->cohortRepeatRate(100, 80, 18);
        $this->assertEquals(22.5, $t13['repeat_rate_pct']);
        $this->assertSame(20, $t13['immature_buyers']);

        // T14: Basket affinity (support 20%, confidence 50%, lift 2x)
        $t14 = $calc->basketAffinity(100, 40, 25, 20);
        $this->assertEquals(20.0, $t14['support_pct']);
        $this->assertEquals(50.0, $t14['confidence_a_to_b_pct']);
        $this->assertEquals(2.0, $t14['lift']);

        // T15: Simple randomized lift & iROAS
        $t15 = $calc->simpleLift(1000, 5_000_000, 800, 3_200_000, 500_000);
        $this->assertEquals(5_000.0, $t15['treatment_avg']);
        $this->assertEquals(4_000.0, $t15['control_avg']);
        $this->assertEquals(1_000_000.0, $t15['incremental_sales']);
        $this->assertEquals(2.0, $t15['iroas']);

        // T16: Target gap & stock shortfall (80 orders, 4000 sessions, 240 units, 90 shortfall)
        $t16 = $calc->planTargetGap(12_000_000, 0, 10, 150_000, 0.02, 3, 150);
        $this->assertSame(80, $t16['extra_orders']);
        $this->assertSame(4000, $t16['extra_sessions']);
        $this->assertSame(240, $t16['units_needed']);
        $this->assertSame(90, $t16['stock_shortfall']);
        $this->assertFalse($t16['feasible_by_stock']);

        // D6: MAD anomaly detection
        $madFlag = $calc->madAnomaly([10, 11, 10, 12, 11, 10, 11], 50);
        $this->assertTrue($madFlag['is_signal']);
        $madZero = $calc->madAnomaly([10, 10, 10, 10], 15);
        $this->assertNull($madZero['modified_z']);
    }

    public function test_central_brain_selects_modules_enforces_rbac_and_supports_rollback_flag(): void
    {
        $ownerPrompt = JunsoMarketingBrain::assistantSystemPrompt(
            UserRole::Owner,
            'Asisten Junso',
            'Owner',
            '/finance',
            'Kamis, 24 Des 2026 09:00',
            'orders, skus',
            '',
            'Simulasi promo beli 2 gratis 1 dan evaluasi Meta Ads'
        );
        $this->assertStringContainsString('HEAD OF MARKETING', $ownerPrompt);
        $this->assertStringContainsString('[M06]', $ownerPrompt);
        $this->assertStringContainsString('[M11]', $ownerPrompt);
        $this->assertStringContainsString('PerBPOM', $ownerPrompt);

        $staffPrompt = JunsoMarketingBrain::assistantSystemPrompt(
            UserRole::Karyawan,
            'Asisten Junso',
            'Staf',
            '/live',
            'Kamis, 24 Des 2026 09:00',
            'live_sessions',
            '',
            'Evaluasi host live dan konten video'
        );
        $this->assertStringContainsString('DILARANG KERAS menampilkan atau menyiratkan nilai rupiah', $staffPrompt);
        $this->assertStringContainsString('[M13]', $staffPrompt);

        // Rollback switch check
        $this->assertTrue(JunsoMarketingBrain::isHeadOfMarketingActive());
        CrmSetting::set('ai_brain_version', 'legacy-v1');
        $this->assertFalse(JunsoMarketingBrain::isHeadOfMarketingActive());
        CrmSetting::set('ai_brain_version', JunsoMarketingBrain::PROMPT_VERSION);
        $this->assertTrue(JunsoMarketingBrain::isHeadOfMarketingActive());
    }

    public function test_unified_platform_hub_connects_all_platforms_with_funnel_and_diagrams_and_strict_rbac(): void
    {
        $owner = $this->makeUser(UserRole::Owner, 'owner-hub@junso.test');
        $staff = $this->makeUser(UserRole::Karyawan, 'staff-hub@junso.test');

        $sku = MasterSku::query()->create([
            'sku' => 'JUNSOFW',
            'name' => 'Daily Face Cleanser',
            'product_name' => 'Daily Face Cleanser',
            'price' => 100_000,
            'cost_price' => 40_000,
            'stock_on_hand' => 120,
            'safety_buffer' => 10,
            'is_sellable' => true,
            'is_active' => true,
            'is_bundle' => false,
        ]);

        $tiktok = Channel::query()->create(['code' => ChannelCode::TikTok->value, 'name' => 'TikTok Shop', 'mode' => 'live', 'is_active' => true]);
        $shopee = Channel::query()->create(['code' => ChannelCode::Shopee->value, 'name' => 'Shopee', 'mode' => 'live', 'is_active' => true]);

        $ord1 = OmnichannelOrder::query()->create([
            'channel_id' => $tiktok->id,
            'external_order_id' => 'HUB-TT-1',
            'order_number' => 'HUB-TT-1',
            'status_unified' => UnifiedOrderStatus::Completed,
            'status_raw' => 'COMPLETED',
            'subtotal' => 200_000,
            'platform_fee' => 20_000,
            'gross_amount' => 200_000,
            'net_payout' => 180_000,
            'fee_source' => 'tiktok_settled',
            'buyer_name' => 'Budi',
            'ordered_at' => now()->subDays(2),
        ]);
        $ord1->items()->create(['master_sku_id' => $sku->id, 'sku' => $sku->sku, 'product_name' => $sku->name, 'qty' => 2, 'unit_price' => 100_000, 'line_total' => 200_000]);

        $ord2 = OmnichannelOrder::query()->create([
            'channel_id' => $shopee->id,
            'external_order_id' => 'HUB-SH-1',
            'order_number' => 'HUB-SH-1',
            'status_unified' => UnifiedOrderStatus::Shipped,
            'status_raw' => 'SHIPPED',
            'subtotal' => 100_000,
            'gross_amount' => 100_000,
            'net_payout' => 92_000,
            'buyer_name' => 'Andi',
            'ordered_at' => now()->subDays(1),
        ]);
        $ord2->items()->create(['master_sku_id' => $sku->id, 'sku' => $sku->sku, 'product_name' => $sku->name, 'qty' => 1, 'unit_price' => 100_000, 'line_total' => 100_000]);

        ContentPost::query()->create([
            'platform' => 'instagram',
            'external_id' => 'ig-1',
            'title' => 'Reels cuci muka tanpa rasa ketarik',
            'pillar' => 'edukasi',
            'posted_at' => now()->subDays(3),
            'views' => 4200,
            'likes' => 210,
            'comments' => 18,
            'account_type' => 'official',
        ]);

        MarketplaceProductStat::query()->create([
            'channel_code' => 'tiktok',
            'master_sku_id' => $sku->id,
            'product_ref' => 'JUNSOFW',
            'product_name' => 'Daily Face Cleanser',
            'period_start' => now()->subDays(7)->toDateString(),
            'period_end' => now()->toDateString(),
            'impressions' => 10_000,
            'clicks' => 400,
            'orders_paid' => 20,
            'orders_completed' => 18,
            'units_sold' => 24,
        ]);

        ContentBrief::query()->create([
            'kind' => 'brief',
            'title' => 'Brief Reels Cleanser',
            'platform' => 'instagram',
            'is_wave' => false,
            'topic' => 'Rutinitas cuci muka',
            'body' => 'Isi brief',
            'status' => 'draf',
            'created_by' => $owner->id,
        ]);

        QcComplaint::query()->create([
            'sku' => 'JUNSOFW',
            'product_name' => 'Daily Face Cleanser',
            'channel' => 'tiktok',
            'category' => 'rusak',
            'description' => 'Tutup retak',
            'reported_on' => now()->toDateString(),
            'status' => 'baru',
            'is_dummy' => false,
            'created_by' => $owner->id,
        ]);

        AiMarketingJob::query()->create([
            'created_by' => $owner->id,
            'brief' => 'Buat ide konten Cleanser',
            'mode' => AiMarketingJob::MODE_IDE,
            'target_agent' => 'ari',
            'status' => AiMarketingJob::SENT,
            'next_agent' => 'ari',
        ]);

        // 1. All-platform Hub (Owner gets stats + bar + funnel + table + Head of Marketing headings)
        $hubOwner = $this->actingAs($owner)
            ->postJson('/assistant/ask', ['message' => 'Bandingkan seluruh platform (Website, TikTok, Shopee, Meta) beserta diagram', 'page' => '/owner'])
            ->assertOk()
            ->json();

        $blockTypes = collect($hubOwner['blocks'] ?? [])->pluck('type')->all();
        $this->assertContains('stats', $blockTypes);
        $this->assertContains('bar', $blockTypes);
        $this->assertContains('funnel', $blockTypes);
        $this->assertContains('table', $blockTypes);
        $this->assertStringContainsString('## Keputusan', (string) ($hubOwner['reply'] ?? ''));
        $this->assertStringContainsString('## Bukti', (string) ($hubOwner['reply'] ?? ''));
        $this->assertStringContainsString('Rp 300.000', json_encode($hubOwner, JSON_UNESCAPED_SLASHES) ?: '');

        // Karyawan gets full hub + funnel + bar WITHOUT any Rp!
        $hubStaff = $this->actingAs($staff)
            ->postJson('/assistant/ask', ['message' => 'Bandingkan seluruh platform (Website, TikTok, Shopee, Meta) beserta diagram', 'page' => '/staff'])
            ->assertOk()
            ->json();
        $this->assertContains('funnel', collect($hubStaff['blocks'] ?? [])->pluck('type')->all());
        $this->assertDoesNotMatchRegularExpression('/\bRp\s?\d/i', json_encode($hubStaff, JSON_UNESCAPED_SLASHES) ?: '');

        // 2. Meta Platform Analysis
        $metaRes = $this->actingAs($staff)
            ->postJson('/assistant/ask', ['message' => 'Bedah performa Meta Organik (IG, Facebook, Threads) dan Meta Ads 30 hari', 'page' => '/staff'])
            ->assertOk()
            ->json();
        $this->assertContains('bar', collect($metaRes['blocks'] ?? [])->pluck('type')->all());
        $this->assertStringContainsString('Instagram', json_encode($metaRes, JSON_UNESCAPED_SLASHES) ?: '');
        $this->assertDoesNotMatchRegularExpression('/\bRp\s?\d/i', json_encode($metaRes, JSON_UNESCAPED_SLASHES) ?: '');

        // 3. TikTok Shop vs Shopee + Seller Center Funnel
        $suiteRes = $this->actingAs($owner)
            ->postJson('/assistant/ask', ['message' => 'Bandingkan TikTok Shop vs Shopee dan funnel Seller Center beserta diagram', 'page' => '/agen/marketplace'])
            ->assertOk()
            ->json();
        $this->assertContains('funnel', collect($suiteRes['blocks'] ?? [])->pluck('type')->all());
        $this->assertStringContainsString('CTR 4%', json_encode($suiteRes, JSON_UNESCAPED_SLASHES) ?: '');

        // 4. Agen AI SOP & Tim AI Marketing Summary
        $agentsRes = $this->actingAs($owner)
            ->postJson('/assistant/ask', ['message' => 'Ringkas hasil semua Agen AI SOP dan Tim AI Marketing beserta diagram', 'page' => '/ai-marketing'])
            ->assertOk()
            ->json();
        $this->assertContains('funnel', collect($agentsRes['blocks'] ?? [])->pluck('type')->all());
        $this->assertStringContainsString('Tim AI Marketing', json_encode($agentsRes, JSON_UNESCAPED_SLASHES) ?: '');

        // 5. Tiered Promo (Owner gets K1/K2 table + bar, Karyawan blocked with 0 Rp)
        $promoOwner = $this->actingAs($owner)
            ->postJson('/assistant/ask', ['message' => 'Simulasi promo bertingkat Beli 2 Gratis 1 vs Beli 3 Gratis 2 JUNSOFW', 'page' => '/finance'])
            ->assertOk()
            ->json();
        $promoJson = json_encode($promoOwner, JSON_UNESCAPED_SLASHES) ?: '';
        $this->assertContains('bar', collect($promoOwner['blocks'] ?? [])->pluck('type')->all());
        $this->assertStringContainsString('260 order', $promoJson);
        $this->assertStringContainsString('329 order', $promoJson);

        $promoStaff = $this->actingAs($staff)
            ->postJson('/assistant/ask', ['message' => 'Simulasi promo bertingkat Beli 2 Gratis 1 vs Beli 3 Gratis 2', 'page' => '/'])
            ->assertOk()
            ->json();
        $this->assertStringContainsString('Owner', (string) ($promoStaff['reply'] ?? ''));
        $this->assertDoesNotMatchRegularExpression('/\bRp\s?\d/i', json_encode($promoStaff, JSON_UNESCAPED_SLASHES) ?: '');
    }
}
