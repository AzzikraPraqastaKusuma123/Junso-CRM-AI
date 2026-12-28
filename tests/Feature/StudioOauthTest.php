<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Http\Middleware\HandleStudioInertia;
use App\Models\StudioClaudeKey;
use App\Models\User;
use App\Services\CaptchaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Connector Claude lewat tombol Connect: login OAuth dengan pendaftaran dinamis dan PKCE. */
class StudioOauthTest extends TestCase
{
    use RefreshDatabase;

    private const CALLBACK = 'https://claude.ai/api/mcp/auth_callback';

    protected function setUp(): void
    {
        parent::setUp();
        config(['inertia.testing.ensure_pages_exist' => false]);
    }

    private function user(): User
    {
        return User::factory()->create(['role' => UserRole::Karyawan->value]);
    }

    private function inertia(): array
    {
        return ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleStudioInertia::class)->version(request())];
    }

    private function verifier(): string
    {
        return str_repeat('a1B2-c3D4_', 5);
    }

    private function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    private function client(string $callback = self::CALLBACK): string
    {
        return $this->postJson('/studio/oauth/register', [
            'client_name' => 'Claude',
            'redirect_uris' => [$callback],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_method' => 'none',
        ])->assertCreated()->json('client_id');
    }

    private function authorizeQuery(string $clientId, array $extra = []): string
    {
        return http_build_query(array_merge([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::CALLBACK,
            'code_challenge' => $this->challenge($this->verifier()),
            'code_challenge_method' => 'S256',
            'state' => 'acak123',
            'resource' => url('/studio/mcp'),
        ], $extra));
    }

    /** Jalankan login sampai Claude memegang kode. */
    private function code(User $user, string $clientId): string
    {
        $rid = $this->actingAs($user)->get('/studio/oauth/authorize?'.$this->authorizeQuery($clientId), $this->inertia())
            ->assertOk()->assertJsonPath('component', 'izinkan')->json('props.request.rid');
        $location = $this->actingAs($user)->post('/studio/oauth/authorize', ['rid' => $rid, 'decision' => 'izinkan'])
            ->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith(self::CALLBACK.'?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $q);
        $this->assertSame('acak123', $q['state']);

        return $q['code'];
    }

    private function exchange(string $clientId, string $code, ?string $verifier = null)
    {
        return $this->post('/studio/oauth/token', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => $clientId,
            'redirect_uri' => self::CALLBACK,
            'code_verifier' => $verifier ?? $this->verifier(),
        ]);
    }

    private function mcp(string $token)
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/studio/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
    }

    public function test_claude_menemukan_pintu_login_dari_jawaban_401_dan_alamat_well_known(): void
    {
        $this->postJson('/studio/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'])
            ->assertStatus(401)
            ->assertHeader('WWW-Authenticate', 'Bearer resource_metadata="'.url('/.well-known/oauth-protected-resource/studio/mcp').'"');

        foreach (['/.well-known/oauth-protected-resource/studio/mcp', '/.well-known/oauth-protected-resource'] as $url) {
            $this->getJson($url)->assertOk()
                ->assertJsonPath('resource', url('/studio/mcp'))
                ->assertJsonPath('authorization_servers.0', url('/'));
        }

        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()
            ->assertJsonPath('issuer', url('/'))
            ->assertJsonPath('authorization_endpoint', url('/studio/oauth/authorize'))
            ->assertJsonPath('token_endpoint', url('/studio/oauth/token'))
            ->assertJsonPath('registration_endpoint', url('/studio/oauth/register'))
            ->assertJsonPath('code_challenge_methods_supported', ['S256'])
            ->assertJsonPath('token_endpoint_auth_methods_supported', ['none']);
    }

    public function test_alur_lengkap_connect_izinkan_token_lalu_alat_studio_terbuka(): void
    {
        $user = $this->user();
        $clientId = $this->client();
        $this->assertSame('belum', StudioClaudeKey::status($user));

        $code = $this->code($user, $clientId);
        $tokens = $this->exchange($clientId, $code)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('expires_in', 3600)
            ->json();

        $this->mcp($tokens['access_token'])->assertOk()->assertJsonPath('result.tools.0.name', 'cari_produk');
        $this->assertSame('tersambung', StudioClaudeKey::status($user));

        // Kode hanya sekali pakai.
        $this->exchange($clientId, $code)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        // Semua kode dan token hanya disimpan sebagai hash.
        $this->assertDatabaseMissing('studio_oauth_tokens', ['access_hash' => $tokens['access_token']]);
        $this->assertSame(0, DB::table('studio_oauth_codes')->count());
    }

    public function test_token_diperbarui_bergilir_dan_token_lama_yang_dipakai_ulang_memutus_sambungan(): void
    {
        $user = $this->user();
        $clientId = $this->client();
        $first = $this->exchange($clientId, $this->code($user, $clientId))->json();

        $second = $this->post('/studio/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => $clientId])
            ->assertOk()->json();
        $this->assertNotSame($first['refresh_token'], $second['refresh_token']);
        $this->mcp($first['access_token'])->assertStatus(401);
        $this->mcp($second['access_token'])->assertOk();

        // Token pembaruan lama muncul lagi: dianggap bocor, sambungan diputus.
        $this->post('/studio/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => $clientId])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->mcp($second['access_token'])->assertStatus(401);
        $this->assertSame('belum', StudioClaudeKey::status($user));
    }

    public function test_serangan_ditolak_pkce_salah_alamat_kembali_asing_dan_token_kedaluwarsa(): void
    {
        $user = $this->user();
        $clientId = $this->client();

        // Alamat kembali selain Claude tidak bisa didaftarkan.
        $this->postJson('/studio/oauth/register', ['redirect_uris' => ['https://penipu.example/callback']])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');

        // Alamat kembali yang tidak didaftarkan tidak pernah diberi redirect.
        $this->actingAs($user)->get('/studio/oauth/authorize?'.$this->authorizeQuery($clientId, ['redirect_uri' => 'https://penipu.example/cb']), $this->inertia())
            ->assertOk()->assertJsonPath('props.request', null);

        // Tanpa PKCE S256 ditolak.
        $this->actingAs($user)->get('/studio/oauth/authorize?'.$this->authorizeQuery($clientId, ['code_challenge_method' => 'plain']))
            ->assertRedirect(self::CALLBACK.'?error=invalid_request&state=acak123');

        // Kode dicuri tanpa code_verifier yang benar tidak berguna.
        $code = $this->code($user, $clientId);
        $this->exchange($clientId, $code, str_repeat('z', 50))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        // Aplikasi lain tidak bisa menukar kode milik aplikasi ini.
        $other = $this->client();
        $this->exchange($other, $this->code($user, $clientId))->assertStatus(400);

        // Token akses kedaluwarsa ditolak dengan petunjuk agar Claude memperbarui.
        $tokens = $this->exchange($clientId, $this->code($user, $clientId))->json();
        $this->travel(61)->minutes();
        $this->mcp($tokens['access_token'])->assertStatus(401)->assertHeader('WWW-Authenticate');
    }

    public function test_tolak_dan_putuskan_sambungan_dan_akun_nonaktif(): void
    {
        $user = $this->user();
        $clientId = $this->client();

        $rid = $this->actingAs($user)->get('/studio/oauth/authorize?'.$this->authorizeQuery($clientId), $this->inertia())->json('props.request.rid');
        $this->actingAs($user)->post('/studio/oauth/authorize', ['rid' => $rid, 'decision' => 'tolak'])
            ->assertRedirect(self::CALLBACK.'?error=access_denied&state=acak123');

        // Halaman izin hanya bisa dipakai sekali.
        $this->actingAs($user)->post('/studio/oauth/authorize', ['rid' => $rid, 'decision' => 'izinkan'], $this->inertia())
            ->assertJsonPath('props.request', null);

        $tokens = $this->exchange($clientId, $this->code($user, $clientId))->json();
        $this->actingAs($user)->deleteJson('/studio/claude/kunci')->assertOk();
        $this->mcp($tokens['access_token'])->assertStatus(401);
        $this->assertSame('belum', StudioClaudeKey::status($user));

        $tokens = $this->exchange($clientId, $this->code($user, $clientId))->json();
        $user->forceFill(['is_active' => false])->save();
        $this->mcp($tokens['access_token'])->assertStatus(401);
    }

    public function test_belum_login_crm_diarahkan_login_lalu_kembali_ke_halaman_izinkan(): void
    {
        $clientId = $this->client();
        $url = '/studio/oauth/authorize?'.$this->authorizeQuery($clientId);

        $this->get($url)->assertRedirect(route('login'));
        $intended = (string) session('url.intended');
        $this->assertStringStartsWith(url('/studio/oauth/authorize?'), $intended);
        parse_str((string) parse_url($intended, PHP_URL_QUERY), $saved);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $sent);
        $this->assertEquals($sent, $saved);

        // Login sungguhan dari halaman login kembali ke halaman izinkan, bukan ke dasbor.
        $user = User::query()->create(['name' => 'Rina', 'email' => 'rina@example.test', 'role' => UserRole::Karyawan, 'password' => 'Aman12345']);
        $captcha = app(CaptchaService::class)->issue($this->app['session.store'], 5, 'gambar-dddddddddddd-4');
        $this->post('/login', [
            'email' => $user->email, 'password' => 'Aman12345',
            'captcha' => strtolower($captcha), 'captcha_id' => 'gambar-dddddddddddd-4',
        ])->assertRedirect($intended);
    }

    public function test_claude_code_boleh_memakai_alamat_loopback_dengan_port_berbeda(): void
    {
        $user = $this->user();
        $clientId = $this->client('http://127.0.0.1/callback');

        $rid = $this->actingAs($user)->get('/studio/oauth/authorize?'.$this->authorizeQuery($clientId, ['redirect_uri' => 'http://127.0.0.1:53682/callback']), $this->inertia())
            ->json('props.request.rid');
        $this->assertNotNull($rid);
    }
}
