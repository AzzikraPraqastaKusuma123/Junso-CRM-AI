<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\AccurateInsight;
use App\Models\Channel;
use App\Models\ErpExpense;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\User;
use App\Services\AccurateInsightService;
use App\Services\CrmSettingsService;
use App\Services\OmnichannelSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AccurateInsightTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role): User
    {
        $user = User::factory()->create(['role' => $role->value, 'is_active' => true]);
        $user->permissions()->firstOrCreate(['permission' => 'products.edit']);

        return $user;
    }

    private function seedData(): MasterSku
    {
        app(OmnichannelSyncService::class)->ensureDefaultChannels();
        $event = Channel::query()->where('code', ChannelCode::OfflineEvent->value)->firstOrFail();
        $tiktok = Channel::query()->where('code', ChannelCode::TikTok->value)->firstOrFail();

        $wash = MasterSku::query()->create([
            'sku' => 'JUNSOFW', 'name' => 'Daily Face Cleanser', 'product_name' => 'Daily Face Cleanser',
            'price' => 200000, 'cost_price' => 50000, 'stock_on_hand' => 3, 'safety_buffer' => 5,
            'is_bundle' => false, 'is_sellable' => true, 'is_active' => true,
        ]);

        $make = function (Channel $channel, string $number, string $status, array $payload, string $date, int $qty, string $buyer) use ($wash): void {
            $order = OmnichannelOrder::query()->create([
                'channel_id' => $channel->id,
                'external_order_id' => $number,
                'order_number' => $number,
                'status_unified' => $status,
                'status_raw' => $status,
                'subtotal' => 200000 * $qty,
                'gross_amount' => 200000 * $qty,
                'net_payout' => 200000 * $qty,
                'buyer_name' => $buyer,
                'buyer_phone' => '081299990000',
                'shipping_city' => 'Jl. Rahasia No. 1',
                'ordered_at' => $date,
                'raw_payload' => $payload,
            ]);
            $order->items()->create([
                'master_sku_id' => $wash->id, 'sku' => 'JUNSOFW', 'product_name' => 'Daily Face Cleanser',
                'qty' => $qty, 'unit_price' => 200000, 'line_total' => 200000 * $qty,
            ]);
        };

        $accurate = ['source' => 'accurate_faktur'];
        $make($event, 'SI.2026.12.00001', UnifiedOrderStatus::Completed->value, $accurate, now()->subDays(3)->toDateTimeString(), 2, 'Sarah');
        $make($event, 'SI.2026.12.00002', UnifiedOrderStatus::Completed->value, $accurate, now()->subDays(2)->toDateTimeString(), 1, 'Sarah');
        $make($event, 'SI.2026.06.00001', UnifiedOrderStatus::Completed->value, $accurate, now()->subDays(200)->toDateTimeString(), 1, 'Tiffani');
        // Bukan dari Accurate dan faktur batal: tidak dihitung.
        $make($tiktok, 'TT-1', UnifiedOrderStatus::Completed->value, ['source' => 'tiktok_api'], now()->subDays(1)->toDateTimeString(), 5, 'Pembeli TikTok');
        $make($event, 'SI.2026.12.00003', UnifiedOrderStatus::Cancelled->value, $accurate, now()->subDays(1)->toDateTimeString(), 4, 'Batal');

        ErpExpense::query()->create([
            'expense_date' => now()->subDays(2)->toDateString(), 'category' => 'marketing',
            'title' => 'Iklan promosi', 'amount' => 120000, 'note' => '[Accurate BV-01] BCA',
        ]);
        ErpExpense::query()->create([
            'expense_date' => now()->subDays(2)->toDateString(), 'category' => 'operational',
            'title' => 'Biaya manual', 'amount' => 999000, 'note' => 'dicatat manual',
        ]);

        return $wash;
    }

    public function test_facts_only_count_accurate_invoices_and_bank_expenses(): void
    {
        $this->seedData();
        $service = app(AccurateInsightService::class);

        $all = $service->facts('all');
        $this->assertSame(3, $all['jumlah_faktur']);
        $this->assertSame(800000, $all['omzet']);
        $this->assertSame(4, $all['total_pcs']);
        $this->assertSame('Sarah', $all['pelanggan_teratas'][0]['nama']);
        $this->assertSame(600000, $all['pelanggan_teratas'][0]['omzet']);
        $this->assertSame(120000, $all['total_biaya_bank']);
        $this->assertSame(75.0, $all['margin_kotor_persen']);
        $this->assertSame('JUNSOFW', $all['stok_menipis'][0]['sku']);

        $recent = $service->facts('30');
        $this->assertSame(2, $recent['jumlah_faktur']);
        $this->assertSame(600000, $recent['omzet']);
    }

    public function test_owner_sees_accurate_page_and_karyawan_cannot(): void
    {
        $this->seedData();

        $this->actingAs($this->user(UserRole::Owner))
            ->get('/accurate?period=30')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('accurate/index')
                ->where('period', '30')
                ->where('facts.jumlah_faktur', 2)
                ->where('insight', null));

        $this->actingAs($this->user(UserRole::Karyawan))
            ->get('/accurate')
            ->assertForbidden();
    }

    public function test_analyze_sends_summary_without_phone_or_address_and_saves_result(): void
    {
        $this->seedData();
        app(CrmSettingsService::class)->update(['ai_provider' => 'gemini', 'ai_api_key' => 'kunci-uji', 'ai_model' => 'gemini-2.5-flash']);

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => "## Ringkasan\n- Omzet **Rp 800.000** dari 3 faktur & stabil."]]]]],
            'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 30],
        ])]);

        $owner = $this->user(UserRole::Owner);

        $this->actingAs($owner)
            ->post('/accurate/analyze', ['period' => 'all'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $insight = AccurateInsight::query()->sole();
        $this->assertSame('Semua data Accurate', $insight->period_label);
        $this->assertStringContainsString('Rp 800.000', $insight->content);
        $this->assertStringNotContainsString(' & ', $insight->content);
        $this->assertSame($owner->id, $insight->created_by);

        Http::assertSent(function ($request): bool {
            $body = json_encode($request->data());

            return str_contains($body, 'Daily Face Cleanser')
                && ! str_contains($body, '081299990000')
                && ! str_contains($body, 'Jl. Rahasia');
        });

        $this->actingAs($owner)
            ->get('/accurate?insight='.$insight->id)
            ->assertInertia(fn (Assert $page) => $page->where('insight.id', $insight->id));
    }

    public function test_analyze_reports_clear_error_when_ai_not_configured_or_no_data(): void
    {
        app(CrmSettingsService::class)->update(['ai_provider' => 'local', 'ai_api_key' => '']);
        $owner = $this->user(UserRole::Owner);

        $this->actingAs($owner)
            ->from('/accurate')
            ->post('/accurate/analyze', ['period' => 'all'])
            ->assertRedirect('/accurate')
            ->assertSessionHas('error');

        $this->assertSame(0, AccurateInsight::query()->count());
    }
}
