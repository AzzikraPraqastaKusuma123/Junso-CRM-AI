<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\CrmSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Pengaturan toko junso.id dari Website Admin: semua isian diteruskan, bukan hanya rekening bank. */
class WebsiteAdminSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_semua_isian_pengaturan_toko_diteruskan_ke_junso_id(): void
    {
        app(CrmSettingsService::class)->update(['junso_web_base_url' => 'https://toko.test', 'junso_bridge_secret' => 'rahasia-uji']);
        $owner = User::query()->create(['name' => 'Owner Junso', 'email' => 'owner@example.test', 'role' => UserRole::Owner, 'password' => 'Rahasia1234']);
        Http::preventStrayRequests();
        Http::fake(['toko.test/api/bridge/admin/settings' => Http::response(['message' => 'Pengaturan toko disimpan.'])]);

        $this->actingAs($owner)->from('/website-admin')->post('/website-admin/settings', ['settings' => [
            'store_phone' => '08118181828',
            'free_shipping_min' => 200000,
            'bank_accounts' => [['bank' => 'BCA', 'number' => '123', 'name' => 'Junso']],
        ]])->assertRedirect('/website-admin')->assertSessionHas('success');

        Http::assertSent(function (ClientRequest $r): bool {
            $body = json_decode($r->body(), true);

            return $r->url() === 'https://toko.test/api/bridge/admin/settings'
                && ($body['store_phone'] ?? null) === '08118181828'
                && (int) ($body['free_shipping_min'] ?? 0) === 200000
                && ($body['bank_accounts'][0]['bank'] ?? null) === 'BCA';
        });

        // Tanpa rekening bank tidak lagi error.
        $this->actingAs($owner)->from('/website-admin')->post('/website-admin/settings', ['settings' => ['store_phone' => '0811']])
            ->assertRedirect('/website-admin')->assertSessionHas('success');
    }
}
