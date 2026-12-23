<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\LoginAuditLog;
use App\Models\User;
use App\Services\CaptchaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Aplikasi HP NOT Junso hanya untuk Owner dan Karyawan; Administrator diberi tahu, bukan tertahan. */
class NotAppAdminLoginTest extends TestCase
{
    use RefreshDatabase;

    private const ANDROID_UA = 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36 JunsoNotAndroid/1.0';

    private int $captchaSeq = 0;

    private function user(UserRole $role, string $email): User
    {
        return User::query()->create(['name' => $role->value, 'email' => $email, 'role' => $role, 'password' => 'Rahasia1234']);
    }

    private function login(User $user, array $headers = [])
    {
        $id = 'gambar-adminapp-'.str_pad((string) ++$this->captchaSeq, 7, '0', STR_PAD_LEFT);
        $code = app(CaptchaService::class)->issue($this->app['session.store'], 5, $id);

        return $this->withHeaders($headers)->post('/login', [
            'email' => $user->email, 'password' => 'Rahasia1234', 'captcha' => $code, 'captcha_id' => $id, 'remember' => true,
        ]);
    }

    public function test_administrator_from_the_old_not_app_gets_a_clear_message_instead_of_access_denied(): void
    {
        $admin = $this->user(UserRole::Administrator, 'admin@example.test');

        // APK lama membuka /not-app, yang hanya untuk Owner dan Karyawan.
        $this->get('/not-app')->assertRedirect(route('login'));
        $this->login($admin, ['User-Agent' => self::ANDROID_UA])
            ->assertSessionHasErrors(['email' => 'Aplikasi NOT Junso versi lama hanya untuk Owner dan Karyawan. Pasang versi terbaru aplikasi atau buka lewat website.']);

        $this->assertGuest();
        $this->assertSame(url('/not-app'), session('url.intended'));
        $this->assertTrue(LoginAuditLog::query()->where('event', 'not_app_blocked')->where('user_id', $admin->id)->exists());
        // Kata sandi benar tidak dihitung sebagai percobaan gagal.
        $this->assertFalse(LoginAuditLog::query()->where('event', 'login_failed')->exists());
    }

    public function test_administrator_in_the_new_full_app_signs_in_like_on_the_website(): void
    {
        $admin = $this->user(UserRole::Administrator, 'admin@example.test');

        // APK baru membuka website utuh mulai dari Beranda.
        $this->get('/')->assertRedirect(route('login'));
        $this->login($admin, ['User-Agent' => self::ANDROID_UA])->assertRedirect($admin->userRole()->homePath());
        $this->assertAuthenticatedAs($admin);
    }

    public function test_administrator_on_the_website_and_karyawan_in_the_app_still_sign_in(): void
    {
        $admin = $this->user(UserRole::Administrator, 'admin@example.test');
        $staff = $this->user(UserRole::Karyawan, 'staf@example.test');

        $this->login($admin)->assertRedirect($admin->userRole()->homePath());
        $this->assertAuthenticatedAs($admin);
        $this->post('/logout');

        $this->get('/not-app')->assertRedirect(route('login'));
        $this->login($staff, ['User-Agent' => self::ANDROID_UA])->assertRedirect('/not-app');
        $this->assertAuthenticatedAs($staff);
    }
}
