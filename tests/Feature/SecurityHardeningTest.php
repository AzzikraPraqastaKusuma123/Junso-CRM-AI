<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\CrmSetting;
use App\Models\LoginAuditLog;
use App\Models\SystemAlert;
use App\Models\User;
use App\Services\CaptchaService;
use App\Services\CrmSettingsService;
use App\Support\CsvSafe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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

    public function test_user_model_defaults_to_karyawan_least_privilege(): void
    {
        $created = User::query()->create([
            'name' => 'Tanpa Role',
            'email' => 'default-role@junso.id',
            'password' => 'AmanStaff99',
        ]);

        $this->assertSame(UserRole::Karyawan, $created->userRole());
    }

    public function test_administrator_requires_strong_12_char_complex_password_and_step_up_confirmation(): void
    {
        $admin = $this->user(UserRole::Administrator, 'admin-hard@junso.id');
        $owner = $this->user(UserRole::Owner, 'owner-hard@junso.id');
        $staff = $this->user(UserRole::Karyawan, 'staff-hard@junso.id');

        // 1. Admin mengubah sandi sendiri: sandi < 12 atau tanpa simbol / sama dengan lama ditolak.
        $this->actingAs($admin)->put('/account/password', [
            'current_password' => 'Rahasia1234',
            'password' => 'Pendek123!',
            'password_confirmation' => 'Pendek123!',
        ])->assertSessionHasErrors('password');

        $this->actingAs($admin)->put('/account/password', [
            'current_password' => 'Rahasia1234',
            'password' => 'TanpaSimbol2026',
            'password_confirmation' => 'TanpaSimbol2026',
        ])->assertSessionHasErrors('password');

        $this->actingAs($admin)->put('/account/password', [
            'current_password' => 'Rahasia1234',
            'password' => 'AdminHard@2026',
            'password_confirmation' => 'AdminHard@2026',
        ])->assertSessionHasErrors('password');

        $this->actingAs($admin)->put('/account/password', [
            'current_password' => 'Rahasia1234',
            'password' => 'KunciUtama#2026!',
            'password_confirmation' => 'KunciUtama#2026!',
        ])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('KunciUtama#2026!', (string) $admin->fresh()->password));

        // 2. Membuat akun Administrator tanpa konfirmasi sandi Admin ditolak; dengan konfirmasi berhasil & tercatat audit.
        $this->actingAs($admin)->post('/users', [
            'name' => 'Admin Kedua',
            'email' => 'admin-dua@junso.id',
            'role' => 'administrator',
            'password' => 'Cadangan@2026!',
            'password_confirmation' => 'Cadangan@2026!',
        ])->assertSessionHasErrors('current_admin_password');

        $this->actingAs($admin)->post('/users', [
            'name' => 'Admin Kedua',
            'email' => 'admin-dua@junso.id',
            'role' => 'administrator',
            'password' => 'Cadangan@2026!',
            'password_confirmation' => 'Cadangan@2026!',
            'current_admin_password' => 'KunciUtama#2026!',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('login_audit_logs', ['event' => 'admin_user_created', 'email' => 'admin-dua@junso.id']);

        // 3. Reset sandi Owner & promosi staff ke Admin wajib verifikasi sandi Admin + menolak sandi umum.
        $this->actingAs($admin)->post("/users/{$owner->id}/reset-password", [
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
            'current_admin_password' => 'KunciUtama#2026!',
        ])->assertSessionHasErrors('password');

        $this->actingAs($admin)->post("/users/{$owner->id}/reset-password", [
            'password' => 'OwnerBaru#2026',
            'password_confirmation' => 'OwnerBaru#2026',
        ])->assertSessionHasErrors('current_admin_password');

        // Dengan konfirmasi sandi Admin, reset Owner & reset sandi Admin sendiri berhasil dan sesi Admin tetap aktif.
        $this->actingAs($admin)->post("/users/{$owner->id}/reset-password", [
            'password' => 'OwnerBaru#2026',
            'password_confirmation' => 'OwnerBaru#2026',
            'current_admin_password' => 'KunciUtama#2026!',
        ])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('OwnerBaru#2026', (string) $owner->fresh()->password));

        $this->actingAs($admin)->post("/users/{$admin->id}/reset-password", [
            'password' => 'KunciCadangan#99!',
            'password_confirmation' => 'KunciCadangan#99!',
            'current_admin_password' => 'KunciUtama#2026!',
        ])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('KunciCadangan#99!', (string) $admin->fresh()->password));
        $this->actingAs($admin->fresh())->get('/users')->assertOk();

        $this->actingAs($admin)->patch("/users/{$staff->id}", [
            'name' => $staff->name,
            'role' => 'administrator',
            'is_active' => true,
        ])->assertSessionHasErrors('current_admin_password');

        // 4. Menghapus akun tanpa sandi Admin ditolak; dengan sandi Admin berhasil & tercatat audit.
        $this->actingAs($admin)->delete("/users/{$staff->id}")->assertSessionHasErrors('current_admin_password');
        $this->actingAs($admin)->delete("/users/{$staff->id}", [
            'current_admin_password' => 'KunciUtama#2026!',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('users', ['id' => $staff->id]);
        $this->assertDatabaseHas('login_audit_logs', ['event' => 'admin_user_deleted', 'email' => 'staff-hard@junso.id']);
    }

    public function test_distributed_bruteforce_against_admin_triggers_global_lockout_and_system_alert(): void
    {
        $admin = $this->user(UserRole::Administrator, 'admin-bf@junso.id');
        $captcha = app(CaptchaService::class);

        for ($i = 0; $i < 6; $i++) {
            $code = $captcha->issue($this->app['session.store']);
            $this->post('/login', [
                'email' => $admin->email,
                'password' => 'TebakanSalah99',
                'captcha' => $code,
            ], ['REMOTE_ADDR' => "10.0.1.{$i}"])->assertSessionHasErrors('password');
        }

        // Percobaan ke-7 dari IP baru sekalipun tetap terkunci oleh global email limiter Admin.
        $code7 = $captcha->issue($this->app['session.store']);
        $this->post('/login', [
            'email' => $admin->email,
            'password' => 'Rahasia1234',
            'captcha' => $code7,
        ], ['REMOTE_ADDR' => '10.0.9.99'])->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertDatabaseHas('system_alerts', [
            'code' => 'admin_login_bruteforce',
            'status' => SystemAlert::STATUS_OPEN,
        ]);
        $this->assertGreaterThan(0, LoginAuditLog::query()->where('event', 'locked_out')->where('role', 'administrator')->count());
    }

    public function test_user_can_revoke_other_active_sessions(): void
    {
        config(['session.driver' => 'database']);
        $admin = $this->user(UserRole::Administrator, 'admin-sess@junso.id');
        DB::table('sessions')->insert([
            'id' => 'perangkat-asing-1',
            'user_id' => $admin->id,
            'ip_address' => '203.0.113.9',
            'user_agent' => 'Unknown Browser',
            'payload' => '',
            'last_activity' => time(),
        ]);

        $this->actingAs($admin)->post('/account/sessions/revoke-others')->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('sessions', ['id' => 'perangkat-asing-1']);
        $this->assertDatabaseHas('login_audit_logs', [
            'user_id' => $admin->id,
            'event' => 'sessions_revoked',
        ]);
    }

    public function test_only_administrator_can_check_passwords_across_all_roles(): void
    {
        $admin = $this->user(UserRole::Administrator, 'admin-chk@junso.id');
        $owner = $this->user(UserRole::Owner, 'owner-chk@junso.id');
        $owner->forceFill(['password' => 'Password'])->save();
        $staff = $this->user(UserRole::Karyawan, 'staff-chk@junso.id');

        // Owner & Karyawan dilarang (403).
        $this->actingAs($owner)->postJson("/users/{$staff->id}/check-password", [
            'current_admin_password' => 'Password',
        ])->assertForbidden();

        $this->actingAs($staff)->postJson("/users/{$owner->id}/check-password", [
            'current_admin_password' => 'Rahasia1234',
        ])->assertForbidden();

        // Admin tanpa konfirmasi sandi Admin ditolak (422).
        $this->actingAs($admin)->postJson("/users/{$owner->id}/check-password", [
            'current_admin_password' => 'Salah999',
            'candidate_password' => 'Password',
        ])->assertStatus(422)->assertJsonValidationErrors('current_admin_password');

        // Admin bisa mengecek akun Owner (terdeteksi memakai sandi lemah 'Password' & cocok) dan Karyawan (aman).
        $this->actingAs($admin)->postJson("/users/{$owner->id}/check-password", [
            'current_admin_password' => 'Rahasia1234',
            'candidate_password' => 'Password',
        ])->assertOk()
            ->assertJsonPath('uses_weak_common', true)
            ->assertJsonPath('matches', true);

        $this->actingAs($admin)->postJson("/users/{$staff->id}/check-password", [
            'current_admin_password' => 'Rahasia1234',
            'candidate_password' => 'TebakanSalah1',
        ])->assertOk()
            ->assertJsonPath('uses_weak_common', false)
            ->assertJsonPath('matches', false);

        $this->assertDatabaseHas('login_audit_logs', [
            'user_id' => $owner->id,
            'event' => 'admin_password_checked',
        ]);
    }
}
