<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\CrmSetting;
use App\Models\User;
use App\Services\CrmSettingsService;
use App\Support\CsvSafe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role, string $email): User
    {
        return User::query()->create([
            'name' => 'User '.$role->value,
            'email' => $email,
            'role' => $role,
            'password' => 'Rahasia1234',
            'is_active' => true,
        ]);
    }

    public function test_api_secrets_are_encrypted_at_rest_but_readable_by_the_app(): void
    {
        $settings = app(CrmSettingsService::class);
        $settings->update(['ai_api_key' => 'kunci-uji-123', 'ai_model' => 'model-uji']);

        $raw = (string) CrmSetting::query()->where('key', 'ai_api_key')->value('value');
        $this->assertStringStartsWith(CrmSettingsService::ENC_PREFIX, $raw);
        $this->assertStringNotContainsString('kunci-uji-123', $raw);
        $this->assertSame('kunci-uji-123', $settings->get('ai_api_key'));
        // Bukan rahasia: tetap polos.
        $this->assertSame('model-uji', CrmSetting::query()->where('key', 'ai_model')->value('value'));
    }

    public function test_legacy_plaintext_secrets_are_migrated_once(): void
    {
        CrmSetting::set('tiktok_app_secret', 'rahasia-lama');
        $settings = app(CrmSettingsService::class);

        $this->assertSame(1, $settings->encryptStoredSecrets());
        $this->assertSame(0, $settings->encryptStoredSecrets());
        $this->assertSame('rahasia-lama', $settings->get('tiktok_app_secret'));
        $this->assertStringStartsWith('enc:', (string) CrmSetting::query()->where('key', 'tiktok_app_secret')->value('value'));
    }

    public function test_responses_carry_security_headers_and_no_store_for_signed_in_users(): void
    {
        $owner = $this->user(UserRole::Owner, 'owner-sec@junso.id');

        $res = $this->actingAs($owner)->get('/account/security');
        $res->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $res->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString("frame-ancestors 'self'", (string) $res->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
    }

    public function test_changing_password_signs_out_other_devices(): void
    {
        config(['session.driver' => 'database']); // sama seperti .env aplikasi
        $owner = $this->user(UserRole::Owner, 'owner-pw@junso.id');
        DB::table('sessions')->insert([
            'id' => 'sesi-perangkat-lain',
            'user_id' => $owner->id,
            'ip_address' => '10.0.0.1',
            'user_agent' => 'Lain',
            'payload' => '',
            'last_activity' => time(),
        ]);

        $this->actingAs($owner)->put('/account/password', [
            'current_password' => 'Rahasia1234',
            'password' => 'SandiBaru2026',
            'password_confirmation' => 'SandiBaru2026',
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('sessions', ['id' => 'sesi-perangkat-lain']);
    }

    public function test_csv_cells_cannot_become_excel_formulas(): void
    {
        $this->assertSame("'=HYPERLINK(\"x\")", CsvSafe::cell('=HYPERLINK("x")'));
        $this->assertSame("'@SUM(A1)", CsvSafe::cell('@SUM(A1)'));
        $this->assertSame('-1500', CsvSafe::cell('-1500'));
        $this->assertSame('Budi', CsvSafe::cell('Budi'));
        $this->assertSame(42, CsvSafe::cell(42));
    }
}
