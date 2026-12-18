<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\CaptchaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Kode CAPTCHA terikat ke nomor gambar, jadi tidak tertukar walau gambar dimuat ulang beberapa kali.
 */
class LoginCaptchaIdTest extends TestCase
{
    use RefreshDatabase;

    public function test_code_of_the_displayed_image_still_works_after_another_image_was_loaded(): void
    {
        $user = User::query()->create(['name' => 'Owner', 'email' => 'owner@example.test', 'role' => UserRole::Owner, 'is_active' => true, 'password' => 'Aman12345']);
        $captcha = app(CaptchaService::class);
        $session = $this->app['session.store'];

        // Gambar A tampil di layar, lalu gambar B dimuat di belakang dan menimpa kode sesi.
        $codeA = $captcha->issue($session, 5, 'gambar-aaaaaaaaaaaa-1');
        $captcha->issue($session, 5, 'gambar-bbbbbbbbbbbb-2');

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'Aman12345',
            'captcha' => strtolower($codeA),
            'captcha_id' => 'gambar-aaaaaaaaaaaa-1',
        ])->assertRedirect('/owner');
        $this->assertAuthenticatedAs($user);
    }

    public function test_code_is_single_use_and_wrong_code_is_rejected(): void
    {
        User::query()->create(['name' => 'Owner', 'email' => 'owner@example.test', 'role' => UserRole::Owner, 'is_active' => true, 'password' => 'Aman12345']);
        $captcha = app(CaptchaService::class);
        $code = $captcha->issue($this->app['session.store'], 5, 'gambar-cccccccccccc-3');

        $this->post('/login', [
            'email' => 'owner@example.test', 'password' => 'Aman12345',
            'captcha' => 'ZZZZZ', 'captcha_id' => 'gambar-cccccccccccc-3',
        ])->assertSessionHasErrors('captcha');

        // Setelah dicoba sekali, kode yang benar pun sudah hangus.
        $this->post('/login', [
            'email' => 'owner@example.test', 'password' => 'Aman12345',
            'captcha' => $code, 'captcha_id' => 'gambar-cccccccccccc-3',
        ])->assertSessionHasErrors('captcha');
        $this->assertGuest();
    }

    public function test_image_endpoint_accepts_id(): void
    {
        $this->get('/auth/captcha?id=gambar-dddddddddddd-4')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');
    }
}
