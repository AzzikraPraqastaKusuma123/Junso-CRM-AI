<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\AffiliateForm;
use App\Models\AffiliateSubmission;
use App\Models\AiTokenUsage;
use App\Models\Channel;
use App\Models\ContentPost;
use App\Models\LiveSession;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\SystemAlert;
use App\Models\User;
use App\Services\Assistant\AssistantAnalyticsToolkit;
use App\Services\Assistant\DataCatalog;
use App\Services\CrmSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiAssistantUpgradeTest extends TestCase
{
    use RefreshDatabase;

    private function seedBusiness(): array
    {
        $owner = User::factory()->create(['role' => UserRole::Owner->value, 'is_active' => true]);
        $staff = User::factory()->create(['role' => UserRole::Karyawan->value, 'is_active' => true]);
        $admin = User::factory()->create(['role' => UserRole::Administrator->value, 'is_active' => true]);

        $sku = MasterSku::query()->create([
            'sku' => 'JUNSOSS',
            'name' => 'Sun Shield SPF 50',
            'product_name' => 'Sun Shield SPF 50',
            'price' => 120000,
            'cost_price' => 45000,
            'stock_on_hand' => 2,
            'safety_buffer' => 5,
            'is_sellable' => true,
            'is_active' => true,
        ]);

        $tiktok = Channel::query()->create([
            'code' => ChannelCode::TikTok->value,
            'name' => 'TikTok Shop',
            'mode' => 'live',
            'is_active' => true,
        ]);

        $order = OmnichannelOrder::query()->create([
            'channel_id' => $tiktok->id,
            'external_order_id' => 'TT-UPG-1',
            'order_number' => 'TT-UPG-1',
            'buyer_name' => 'Raka',
            'status_unified' => UnifiedOrderStatus::Completed,
            'status_raw' => 'COMPLETED',
            'subtotal' => 240000,
            'gross_amount' => 240000,
            'platform_fee' => 24000,
            'net_payout' => 216000,
            'fee_source' => 'tiktok_settled',
            'ordered_at' => now()->subDay(),
        ]);
        $order->items()->create([
            'master_sku_id' => $sku->id,
            'sku' => 'JUNSOSS',
            'product_name' => 'Sun Shield SPF 50',
            'qty' => 2,
            'unit_price' => 120000,
            'line_total' => 240000,
        ]);

        ContentPost::query()->create([
            'platform' => 'tiktok',
            'external_id' => 'ORG-1',
            'title' => 'Rutinitas Pagi Skincare Pria',
            'posted_at' => now()->subDays(2),
            'views' => 5800,
            'likes' => 240,
            'comments' => 10,
            'shares' => 25,
            'source' => 'tiktok',
            'account_type' => 'official',
            'from_tiktok_content' => true,
            'pillar' => 'edukasi',
        ]);

        LiveSession::query()->create([
            'platform' => 'tiktok',
            'external_id' => 'LIVE-1',
            'host_name' => 'Host Junso',
            'title' => 'Live Malam',
            'started_at' => now()->subDay(),
            'ended_at' => now()->subDay()->addHour(),
            'is_live' => false,
            'views_total' => 1500,
            'viewers_total' => 1500,
            'peak_viewers' => 45,
            'likes_count' => 300,
            'orders_count' => 2,
            'units_sold' => 2,
            'gmv' => 240000,
            'source' => 'tiktok',
            'account_type' => 'official',
        ]);

        $form = AffiliateForm::query()->create([
            'title' => 'Form Affiliate Uji',
            'slug' => 'form-affiliate-uji',
            'is_active' => true,
            'fields' => [],
        ]);

        AffiliateSubmission::query()->create([
            'affiliate_form_id' => $form->id,
            'full_name' => 'Titin Creator',
            'tiktok_username' => '@titin_sugiyarti',
            'tiktok_verify_status' => 'verified',
            'tiktok_followers' => 6115,
            'tiktok_creator_gmv' => 5000000,
            'whatsapp' => '08123456789',
            'status' => 'aktif',
            'submitted_at' => now()->subDays(3),
        ]);

        SystemAlert::query()->create([
            'channel_id' => $tiktok->id,
            'code' => 'tiktok.test_warn',
            'severity' => SystemAlert::SEVERITY_WARNING,
            'title' => 'Contoh Alert Uji',
            'message' => 'Pesan uji',
            'action_url' => '/channels',
            'status' => SystemAlert::STATUS_OPEN,
            'occurrences' => 1,
            'first_occurred_at' => now(),
            'last_occurred_at' => now(),
        ]);

        return compact('owner', 'staff', 'admin', 'sku', 'tiktok');
    }

    public function test_data_catalog_supports_new_tables_columns_and_safe_joins_with_strict_rbac(): void
    {
        ['owner' => $owner, 'staff' => $staff, 'admin' => $admin] = $this->seedBusiness();
        $catalog = app(DataCatalog::class);

        // Safe JOIN: omnichannel_orders -> channels dalam 1 query.
        $joined = $catalog->query($owner, [
            'table' => 'omnichannel_orders',
            'join' => 'channels',
            'columns' => ['order_number', 'fee_source', 'gross_amount'],
        ]);
        $this->assertSame('TikTok Shop', $joined['rows'][0]['channel_name']);
        $this->assertSame('tiktok_settled', $joined['rows'][0]['fee_source']);

        // Tabel baru: affiliate_submissions (Karyawan tidak boleh lihat GMV & WA).
        $staffAff = $catalog->query($staff, ['table' => 'affiliate_submissions']);
        $this->assertSame('@titin_sugiyarti', $staffAff['rows'][0]['tiktok_username']);
        $this->assertArrayNotHasKey('tiktok_creator_gmv', $staffAff['rows'][0]);
        $this->assertArrayNotHasKey('whatsapp', $staffAff['rows'][0]);

        // Tabel baru: system_alerts (Admin boleh lihat action_url, Owner tidak).
        $adminAlert = $catalog->query($admin, ['table' => 'system_alerts']);
        $ownerAlert = $catalog->query($owner, ['table' => 'system_alerts']);
        $this->assertArrayHasKey('action_url', $adminAlert['rows'][0]);
        $this->assertArrayNotHasKey('action_url', $ownerAlert['rows'][0]);

        // Tabel baru: ai_token_usages khusus Administrator.
        $this->assertNotEmpty($catalog->columns('ai_token_usages', UserRole::Administrator));
        $this->assertSame([], $catalog->columns('ai_token_usages', UserRole::Owner));
        $this->assertSame([], $catalog->columns('ai_token_usages', UserRole::Karyawan));

        // Kolom baru di content_posts & live_sessions terbaca.
        $posts = $catalog->query($staff, ['table' => 'content_posts', 'columns' => ['title', 'from_tiktok_content', 'account_type']]);
        $this->assertSame(1, (int) $posts['rows'][0]['from_tiktok_content']);
    }

    public function test_pre_aggregated_analytics_toolkit_enforces_rbac_and_returns_compact_summaries(): void
    {
        ['owner' => $owner, 'staff' => $staff, 'admin' => $admin] = $this->seedBusiness();
        $toolkit = app(AssistantAnalyticsToolkit::class);

        $ownerBiz = $toolkit->businessSummary($owner, '30d');
        $this->assertArrayHasKey('keuangan', $ownerBiz);
        $this->assertSame(240000, $ownerBiz['keuangan']['omzet_bruto_rp']);

        $staffBiz = $toolkit->businessSummary($staff, '30d');
        $this->assertArrayNotHasKey('keuangan', $staffBiz);
        $this->assertStringNotContainsString('omzet_rp', json_encode($staffBiz));

        $liveContent = $toolkit->liveContentReport($owner, '30d');
        $this->assertSame(1, $liveContent['konten']['tiktok_organik_total_sepanjang_waktu']);
        $this->assertSame(5800, $liveContent['konten']['tiktok_organik_total_views_sepanjang_waktu']);
        $this->assertSame(1500, $liveContent['live_resmi']['total_views']);

        $aff = $toolkit->affiliateReport($staff);
        $this->assertSame(1, $aff['kreator_terverifikasi']);
        $this->assertArrayNotHasKey('creator_gmv_rp', $aff['daftar_kreator'][0]);

        $sys = $toolkit->systemApiStatus($admin);
        $this->assertSame(1, $sys['alert_aktif_count']);
        $this->assertArrayHasKey('anggaran_token_ai', $sys);

        $this->expectException(\InvalidArgumentException::class);
        $toolkit->businessSummary($admin, '30d');
    }

    public function test_gemini_assistant_applies_thinking_budget_cap_and_aggregated_tools(): void
    {
        ['owner' => $owner] = $this->seedBusiness();
        app(CrmSettingsService::class)->update([
            'ai_provider' => 'gemini',
            'ai_api_key' => 'kunci-uji',
            'ai_model' => 'gemini-2.5-flash',
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push(['candidates' => [['content' => ['role' => 'model', 'parts' => [['functionCall' => ['name' => 'ringkasan_bisnis', 'args' => ['periode' => '30d']]]]]]]])
                ->push(['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'Omzet 30 hari **Rp 240.000** (net payout **Rp 216.000**).']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 450, 'candidatesTokenCount' => 40, 'thoughtsTokenCount' => 90, 'totalTokenCount' => 580]]),
        ]);

        $res = $this->actingAs($owner)
            ->postJson('/assistant/ask', ['message' => 'evaluasi bisnis 30 hari'])
            ->assertOk()
            ->json();

        $this->assertSame('gemini', $res['engine']);
        $this->assertStringContainsString('Rp 240.000', $res['reply']);

        Http::assertSent(function (Request $req): bool {
            $gen = $req['generationConfig'] ?? [];

            return ($gen['thinkingConfig']['thinkingBudget'] ?? null) === 1024
                && ($gen['maxOutputTokens'] ?? null) === 4096;
        });
    }

    public function test_gemini_3_5_uses_thinking_level_echoes_call_id_and_retries_503(): void
    {
        ['owner' => $owner] = $this->seedBusiness();
        app(CrmSettingsService::class)->update([
            'ai_provider' => 'gemini',
            'ai_api_key' => 'kunci-uji',
            'ai_model' => 'gemini-3.5-flash-lite',
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push(['error' => ['code' => 503, 'message' => 'High demand']], 503)
                ->push(['candidates' => [['content' => ['role' => 'model', 'parts' => [['functionCall' => ['id' => 'call_99', 'name' => 'ringkasan_bisnis', 'args' => ['periode' => '30d']]]]]]]])
                ->push(['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'Omzet 30 hari **Rp 240.000**.']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 300, 'candidatesTokenCount' => 25, 'totalTokenCount' => 325]]),
        ]);

        $res = $this->actingAs($owner)
            ->postJson('/assistant/ask', ['message' => 'cek omzet 30 hari'])
            ->assertOk()
            ->json();

        $this->assertSame('gemini', $res['engine']);
        $this->assertStringContainsString('Rp 240.000', $res['reply']);

        Http::assertSent(function (Request $req): bool {
            $gen = $req['generationConfig'] ?? [];
            $lastParts = $req['contents'][count($req['contents']) - 1]['parts'] ?? [];

            return ($gen['thinkingConfig']['thinkingLevel'] ?? null) === 'medium'
                && ! isset($gen['thinkingConfig']['thinkingBudget'])
                && ($lastParts[0]['functionResponse']['id'] ?? null) === 'call_99';
        });
    }

    public function test_openai_chat_provider_works_with_tool_calling_and_token_logging(): void
    {
        ['owner' => $owner] = $this->seedBusiness();
        app(CrmSettingsService::class)->update([
            'ai_provider' => 'openai',
            'ai_api_key' => 'sk-test-openai',
            'ai_model' => 'gpt-4o-mini',
        ]);

        Http::fake([
            'api.openai.com/v1/chat/completions' => Http::sequence()
                ->push([
                    'choices' => [[
                        'message' => [
                            'role' => 'assistant',
                            'content' => null,
                            'tool_calls' => [[
                                'id' => 'call_aff_1',
                                'type' => 'function',
                                'function' => ['name' => 'analisis_affiliate', 'arguments' => '{}'],
                            ]],
                        ],
                    ]],
                    'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 25, 'total_tokens' => 325],
                ])
                ->push([
                    'choices' => [[
                        'message' => [
                            'role' => 'assistant',
                            'content' => 'Saat ini ada **1 kreator terverifikasi** (`@titin_sugiyarti`, 6.115 followers).',
                        ],
                    ]],
                    'usage' => ['prompt_tokens' => 420, 'completion_tokens' => 35, 'total_tokens' => 455],
                ]),
        ]);

        $res = $this->actingAs($owner)
            ->postJson('/assistant/ask', ['message' => 'cek performa affiliate'])
            ->assertOk()
            ->json();

        $this->assertSame('openai', $res['engine']);
        $this->assertStringContainsString('@titin_sugiyarti', $res['reply']);
        $this->assertSame(2, AiTokenUsage::query()->where('provider', 'openai')->where('status', 'success')->count());
    }

    public function test_token_budget_exceeded_gracefully_falls_back_to_local_rules(): void
    {
        ['owner' => $owner] = $this->seedBusiness();
        app(CrmSettingsService::class)->update([
            'ai_provider' => 'gemini',
            'ai_api_key' => 'kunci-uji',
            'ai_daily_token_limit' => 100,
        ]);

        AiTokenUsage::query()->create([
            'provider' => 'gemini',
            'model' => 'gemini-2.5-flash',
            'feature' => 'assistant.chat',
            'status' => 'success',
            'prompt_tokens' => 120,
            'output_tokens' => 30,
            'thought_tokens' => 0,
            'total_tokens' => 150,
            'duration_ms' => 400,
            'created_at' => now(),
        ]);

        Http::fake();

        $res = $this->actingAs($owner)
            ->postJson('/assistant/ask', ['message' => 'produk terlaris'])
            ->assertOk()
            ->json();

        $this->assertSame('rules', $res['engine']);
        $this->assertArrayHasKey('notice', $res);
        Http::assertNothingSent();
    }

    public function test_daily_briefing_refresh_history_and_local_affiliate_strategy_intents(): void
    {
        ['owner' => $owner, 'staff' => $staff, 'admin' => $admin] = $this->seedBusiness();
        $this->travelTo(now('Asia/Jakarta')->setTime(9, 0));

        // Briefing awal + arsip history.
        $b = $this->actingAs($owner)->getJson('/assistant/briefing')->assertOk()->json();
        $this->assertNotNull($b['briefing']);
        $this->assertCount(1, $b['history']);
        $this->assertStringContainsString('Strategi', $b['briefing']['reply']);

        // Tombol refresh laporan hari ini untuk Owner, Karyawan & Admin (Karyawan tetap 0 Rupiah!).
        $refOwner = $this->actingAs($owner)->postJson('/assistant/briefing/refresh')->assertOk()->json('briefing');
        $refStaff = $this->actingAs($staff)->postJson('/assistant/briefing/refresh')->assertOk()->json('briefing');
        $refAdmin = $this->actingAs($admin)->postJson('/assistant/briefing/refresh')->assertOk()->json('briefing');

        $this->assertSame('07:00', $refOwner['schedule_time']);
        $this->assertStringContainsString('Total omzet semua kanal', json_encode($refOwner));
        $this->assertStringContainsString('Total data setiap platform', json_encode($refOwner));
        $this->assertStringContainsString('Tren views LIVE 7 hari terakhir', json_encode($refOwner));
        $this->assertStringContainsString('Host Junso', json_encode($refOwner));
        $ownerTypes = array_column($refOwner['blocks'], 'type');
        $this->assertContains('bar', $ownerTypes);
        $this->assertContains('line', $ownerTypes);
        $this->assertContains('table', $ownerTypes);

        $staffTypes = array_column($refStaff['blocks'], 'type');
        $this->assertContains('bar', $staffTypes);
        $this->assertContains('line', $staffTypes);
        $this->assertContains('table', $staffTypes);
        $this->assertStringContainsString('Tren views LIVE 7 hari terakhir', json_encode($refStaff));
        $this->assertStringContainsString('Host Junso', json_encode($refStaff));
        $this->assertStringNotContainsString('Rp', json_encode($refStaff, JSON_UNESCAPED_UNICODE));

        $adminTypes = array_column($refAdmin['blocks'], 'type');
        $this->assertContains('bar', $adminTypes);
        $this->assertContains('line', $adminTypes);
        $this->assertContains('table', $adminTypes);

        // Intent lokal baru: affiliate & strategi.
        $affRes = $this->actingAs($owner)->postJson('/assistant/ask', ['message' => 'performa kreator affiliate'])->assertOk()->json();
        $this->assertSame('rules', $affRes['engine']);
        $this->assertStringContainsString('titin_sugiyarti', json_encode($affRes));

        $stratRes = $this->actingAs($staff)->postJson('/assistant/ask', ['message' => 'strategi hari ini'])->assertOk()->json();
        $this->assertSame('rules', $stratRes['engine']);
        $this->assertStringNotContainsString('Rp', json_encode($stratRes, JSON_UNESCAPED_UNICODE));
    }
}
