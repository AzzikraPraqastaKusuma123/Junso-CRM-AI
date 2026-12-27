<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AiProductFact;
use App\Models\EditorAccessToken;
use App\Models\MasterSku;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EditorBridgeTest extends TestCase
{
    use RefreshDatabase;

    private function ticketFrom(string $location): string
    {
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return (string) $query['ticket'];
    }

    public function test_akun_aktif_dibawa_ke_editor_dengan_tiket_sekali_pakai(): void
    {
        $user = User::factory()->create(['role' => UserRole::Karyawan->value]);

        $response = $this->actingAs($user)->get('/editor/buka');
        $response->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertStringStartsWith(config('services.editor.url').'/masuk?ticket=', $location);

        $ticket = $this->ticketFrom($location);
        $this->postJson('/api/editor/exchange', ['ticket' => $ticket])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.role', 'karyawan')
            ->assertJsonMissingPath('user.password');

        // Tiket hangus setelah dipakai sekali.
        $this->postJson('/api/editor/exchange', ['ticket' => $ticket])->assertStatus(401);
    }

    public function test_tamu_tidak_bisa_membuka_editor_dan_tiket_palsu_ditolak(): void
    {
        $this->get('/editor/buka')->assertRedirect(route('login'));
        $this->postJson('/api/editor/exchange', ['ticket' => str_repeat('x', 64)])->assertStatus(401);
        $this->postJson('/api/editor/exchange', ['ticket' => 'pendek'])->assertStatus(422);
    }

    public function test_akun_dinonaktifkan_setelah_tiket_dibuat_ditolak(): void
    {
        $user = User::factory()->create(['role' => UserRole::Owner->value]);
        $ticket = $this->ticketFrom($this->actingAs($user)->get('/editor/buka')->headers->get('Location'));

        $user->forceFill(['is_active' => false])->save();
        $this->postJson('/api/editor/exchange', ['ticket' => $ticket])->assertStatus(401);
    }

    private function tokenFor(User $user): string
    {
        $ticket = $this->ticketFrom($this->actingAs($user)->get('/editor/buka')->headers->get('Location'));

        return (string) $this->postJson('/api/editor/exchange', ['ticket' => $ticket])->json('token');
    }

    private function makeSku(array $extra = []): MasterSku
    {
        return MasterSku::query()->create(array_merge([
            'sku' => 'SKU-'.fake()->unique()->numerify('####'),
            'name' => 'Sabun Uji',
            'product_name' => 'Sabun Uji',
            'price' => 25000,
            'cost_price' => 9000,
            'stock_on_hand' => 5,
            'is_active' => true,
            'is_sellable' => true,
        ], $extra));
    }

    public function test_tukar_tiket_memberi_token_dan_token_hanya_disimpan_hashnya(): void
    {
        $user = User::factory()->create(['role' => UserRole::Karyawan->value]);
        $token = $this->tokenFor($user);

        $this->assertGreaterThanOrEqual(40, strlen($token));
        $this->assertDatabaseHas('editor_access_tokens', ['user_id' => $user->id, 'token_hash' => hash('sha256', $token)]);
        $this->assertDatabaseMissing('editor_access_tokens', ['token_hash' => $token]);
    }

    public function test_daftar_produk_ringkas_tanpa_hpp_dan_butuh_token(): void
    {
        $user = User::factory()->create(['role' => UserRole::Karyawan->value]);
        $token = $this->tokenFor($user);
        $this->makeSku(['name' => 'Serum Kilau', 'product_name' => 'Serum Kilau']);
        $this->makeSku(['name' => 'Produk Nonaktif', 'product_name' => 'Produk Nonaktif', 'is_active' => false]);

        $this->getJson('/api/editor/products')->assertStatus(401);
        $this->getJson('/api/editor/products', ['Authorization' => 'Bearer '.str_repeat('z', 64)])->assertStatus(401);

        $response = $this->getJson('/api/editor/products?q=Kilau', ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Serum Kilau')
            ->assertJsonPath('data.0.in_stock', true);
        $this->assertStringNotContainsString('cost_price', $response->getContent());
        $this->assertStringNotContainsString('9000', $response->getContent());
    }

    public function test_detail_produk_membawa_fakta_produk_ai(): void
    {
        $user = User::factory()->create(['role' => UserRole::Karyawan->value]);
        $token = $this->tokenFor($user);
        $sku = $this->makeSku();
        AiProductFact::query()->create([
            'master_sku_id' => $sku->id,
            'bpom_number' => 'NA18230100001',
            'official_claims' => [['claim' => 'Membersihkan wajah', 'source' => 'Label']],
            'forbidden_claims' => ['Menyembuhkan jerawat'],
        ]);

        $this->getJson('/api/editor/products/'.$sku->id, ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('data.facts.bpom', 'NA18230100001')
            ->assertJsonPath('data.facts.claims.0', 'Membersihkan wajah')
            ->assertJsonPath('data.facts.forbidden.0', 'Menyembuhkan jerawat')
            ->assertJsonPath('data.facts.complete', true)
            ->assertJsonMissingPath('data.cost_price');
    }

    public function test_token_mati_saat_akun_nonaktif_kedaluwarsa_atau_keluar(): void
    {
        $user = User::factory()->create(['role' => UserRole::Karyawan->value]);
        $auth = ['Authorization' => 'Bearer '.$this->tokenFor($user)];
        $this->getJson('/api/editor/products', $auth)->assertOk();

        $user->forceFill(['is_active' => false])->save();
        $this->getJson('/api/editor/products', $auth)->assertStatus(401);
        $user->forceFill(['is_active' => true])->save();

        EditorAccessToken::query()->update(['expires_at' => now()->subMinute()]);
        $this->getJson('/api/editor/products', $auth)->assertStatus(401);
        EditorAccessToken::query()->update(['expires_at' => now()->addDay()]);

        $this->postJson('/api/editor/keluar', [], $auth)->assertOk();
        $this->getJson('/api/editor/products', $auth)->assertStatus(401);
        $this->assertSame(0, EditorAccessToken::query()->count());
    }
}
