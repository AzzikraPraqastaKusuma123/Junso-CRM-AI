<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UserRole;
use App\Models\AiTokenUsage;
use App\Models\Channel;
use App\Models\CrmCustomer;
use App\Models\CrmSetting;
use App\Models\User;
use App\Services\AiInsightService;
use App\Services\Assistant\GeminiAssistant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminTokenMonitorTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(UserRole $role, string $email): User
    {
        return User::query()->create([
            'name' => ucfirst($role->value).' User',
            'email' => $email,
            'role' => $role,
            'password' => 'Rahasia1234',
            'is_active' => true,
        ]);
    }

    public function test_only_administrator_can_access_token_monitor_and_zero_dummy_data_exists(): void
    {
        $admin = $this->createUser(UserRole::Administrator, 'admin-tk@junso.id');
        $owner = $this->createUser(UserRole::Owner, 'owner-tk@junso.id');
        $staff = $this->createUser(UserRole::Karyawan, 'staff-tk@junso.id');

        CrmSetting::set('tiktok_app_key', 'tk_app_key');
        CrmSetting::set('tiktok_app_secret', 'tk_app_secret');
        Channel::query()->create([
            'code' => ChannelCode::TikTok->value,
            'name' => 'TikTok Shop',
            'shop_name' => 'JUNSO STORE',
            'external_shop_id' => '7494241213238052647',
            'mode' => 'live',
            'access_token' => 'live_token',
            'refresh_token' => 'live_refresh',
            'token_expires_at' => now()->addDays(6)->addHours(4),
            'is_active' => true,
        ]);

        // Owner & Karyawan ditolak 403.
        $this->actingAs($owner)->get('/admin/tokens')->assertForbidden();
        $this->actingAs($owner)->getJson('/admin/tokens/live')->assertForbidden();
        $this->actingAs($staff)->post('/admin/tokens/check-ai')->assertForbidden();

        // Admin melihat data riil: 0 token AI (tanpa dummy) & sisa durasi token TikTok aktif.
        $this->actingAs($admin)
            ->get('/admin/tokens')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/tokens')
                ->where('monitor.ai_usage.today.total_tokens', 0)
                ->where('monitor.ai_usage.all_time.requests', 0)
                ->where('monitor.channel_tokens.0.code', 'tiktok')
                ->where('monitor.channel_tokens.0.status', 'active')
                ->where('monitor.channel_tokens.0.has_refresh_token', true));
    }

    public function test_gemini_and_openai_calls_record_exact_real_token_counts_and_live_check_works(): void
    {
        $admin = $this->createUser(UserRole::Administrator, 'admin-ai@junso.id');

        CrmSetting::set('ai_provider', 'gemini');
        CrmSetting::set('ai_api_key', 'AIza-real-test-key');
        CrmSetting::set('ai_model', 'gemini-2.5-flash');

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash' => Http::response([
                'name' => 'models/gemini-2.5-flash',
                'displayName' => 'Gemini 2.5 Flash',
                'inputTokenLimit' => 1048576,
                'outputTokenLimit' => 65536,
            ]),
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => 'ok']]],
                ]],
                'usageMetadata' => [
                    'promptTokenCount' => 120,
                    'candidatesTokenCount' => 35,
                    'thoughtsTokenCount' => 15,
                    'totalTokenCount' => 170,
                ],
            ]),
        ]);

        // 1. Admin klik "Cek Token & Koneksi AI" -> cek model limit + catat 170 token riil.
        $this->actingAs($admin)
            ->post('/admin/tokens/check-ai')
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('ai_token_usages', [
            'provider' => 'gemini',
            'model' => 'gemini-2.5-flash',
            'feature' => 'token.check',
            'status' => 'success',
            'prompt_tokens' => 120,
            'output_tokens' => 35,
            'thought_tokens' => 15,
            'total_tokens' => 170,
            'http_status' => 200,
        ]);

        // 2. Panggilan GeminiAssistant::write (misalnya Analisis LIVE) ikut mencatat token riil.
        $text = app(GeminiAssistant::class)->write('Ringkas LIVE hari ini', 'live.insight');
        $this->assertSame('ok', $text);
        $this->assertDatabaseHas('ai_token_usages', [
            'provider' => 'gemini',
            'feature' => 'live.insight',
            'total_tokens' => 170,
        ]);

        // 3. Panggilan OpenAI melalui AiInsightService mencatat usage riil OpenAI.
        CrmSetting::set('ai_provider', 'openai');
        CrmSetting::set('ai_api_key', 'sk-real-test-key');
        CrmSetting::set('ai_model', 'gpt-4o-mini');

        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'summary' => 'Pelanggan aktif.',
                            'next_best_action' => 'Tawarkan paket rutin.',
                            'product_recommendations' => ['JUNSOSS'],
                            'whatsapp_script' => 'Halo Kak!',
                        ]),
                    ],
                ]],
                'usage' => [
                    'prompt_tokens' => 310,
                    'completion_tokens' => 90,
                    'total_tokens' => 400,
                ],
            ]),
        ]);

        $customer = CrmCustomer::query()->create(['name' => 'Budi'])->refresh();
        app(AiInsightService::class)->generateCustomerInsight($customer, true);

        $this->assertDatabaseHas('ai_token_usages', [
            'provider' => 'openai',
            'model' => 'gpt-4o-mini',
            'feature' => 'customer.insight',
            'prompt_tokens' => 310,
            'output_tokens' => 90,
            'total_tokens' => 400,
        ]);

        // 4. Endpoint JSON /admin/tokens/live menjumlahkan total token riil tepat 170 + 170 + 400 = 740.
        $this->assertSame(3, AiTokenUsage::query()->count());
        $this->actingAs($admin)
            ->getJson('/admin/tokens/live')
            ->assertOk()
            ->assertJsonPath('ai_usage.today.requests', 3)
            ->assertJsonPath('ai_usage.today.prompt_tokens', 550)
            ->assertJsonPath('ai_usage.today.output_tokens', 160)
            ->assertJsonPath('ai_usage.today.thought_tokens', 30)
            ->assertJsonPath('ai_usage.today.total_tokens', 740)
            ->assertJsonPath('ai_config.last_check.input_token_limit', 1048576)
            ->assertJsonPath('ai_config.last_check.output_token_limit', 65536);
    }
}
