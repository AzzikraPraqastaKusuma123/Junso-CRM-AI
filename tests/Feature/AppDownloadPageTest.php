<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\CaptchaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Halaman khusus unduh aplikasi Android di /unduh-aplikasi. */
class AppDownloadPageTest extends TestCase
{
    use RefreshDatabase;

    private function publishRelease(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('android/id.junso.notapp.apk', 'apk-bytes');
        Storage::disk('local')->put('android/id.junso.notapp.json', json_encode([
            'package' => 'id.junso.notapp', 'label' => 'CRM Junso', 'version_code' => 16, 'version_name' => '1.2.9',
            'notes' => 'Ikon suara notifikasi', 'size' => 1003365, 'sha256' => str_repeat('a', 64),
            'uploaded_at' => '2026-12-25T04:00:00+00:00', 'uploaded_by' => 'Admin',
        ]));
    }

    public function test_guest_sees_the_page_but_must_log_in_to_download(): void
    {
        $this->publishRelease();

        $this->get('/unduh-aplikasi')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('public/app-download')
            ->where('release.version_name', '1.2.9')
            ->where('release.size', 1003365)
            ->where('loggedIn', false)
            ->where('inAppVersion', null)
            ->missing('release.sha256')
            ->missing('release.uploaded_by'));

        // Tautan unduh langsung yang dibuka tamu diarahkan ke halaman khusus, bukan ke login.
        $this->get('/app/android/download')->assertRedirect('/unduh-aplikasi');
        $this->get('/settings')->assertRedirect('/login');
    }

    public function test_page_works_before_any_apk_is_uploaded(): void
    {
        Storage::fake('local');

        $this->get('/unduh-aplikasi')->assertOk()->assertInertia(fn (Assert $page) => $page->where('release', null));
    }

    public function test_login_from_the_page_returns_to_the_page_for_every_role(): void
    {
        $this->get('/unduh-aplikasi/masuk')->assertRedirect('/login');
        $this->assertSame(url('/unduh-aplikasi'), session('url.intended'));

        foreach ([UserRole::Owner, UserRole::Karyawan, UserRole::Administrator] as $i => $role) {
            $user = User::query()->create(['name' => 'U'.$i, 'email' => "u{$i}@example.test", 'role' => $role, 'password' => 'Rahasia1234']);
            $this->actingAs($user)->get('/unduh-aplikasi/masuk')->assertRedirect('/unduh-aplikasi');
        }
    }

    public function test_real_login_from_the_page_goes_back_to_the_page(): void
    {
        $admin = User::query()->create(['name' => 'Admin', 'email' => 'a@example.test', 'role' => UserRole::Administrator, 'password' => 'Aman12345']);
        $this->get('/unduh-aplikasi/masuk')->assertRedirect('/login');
        $code = app(CaptchaService::class)->issue($this->app['session.store'], 5, 'gambar-dddddddddddd-4');

        $this->post('/login', [
            'email' => $admin->email, 'password' => 'Aman12345',
            'captcha' => strtolower($code), 'captcha_id' => 'gambar-dddddddddddd-4',
        ])->assertRedirect('/unduh-aplikasi');
    }

    public function test_logged_in_user_sees_download_button_and_app_version(): void
    {
        $this->publishRelease();
        $user = User::query()->create(['name' => 'Budi', 'email' => 'b@example.test', 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234']);

        $this->actingAs($user)
            ->withHeader('User-Agent', 'Mozilla/5.0 (Linux; Android 14) JunsoNotAndroid/1.2.8')
            ->get('/unduh-aplikasi')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('loggedIn', true)
                ->where('downloadUrl', '/app/android/download')
                ->where('inAppVersion', '1.2.8'));

        $this->actingAs($user)->get('/app/android/download')->assertOk();
    }
}
