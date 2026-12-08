<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Http\Controllers\PasswordHelpController;
use App\Models\PasswordHelpRequest;
use App\Models\User;
use App\Services\ActivityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * "Lupa kata sandi? Hubungi Admin" dari halaman login.
 */
class PasswordHelpTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::query()->create(['name' => 'Admin Junso', 'email' => 'admin@example.test', 'role' => UserRole::Administrator, 'password' => 'Rahasia1234']);
        $this->staff = User::query()->create(['name' => 'Budi Staf', 'email' => 'budi@example.test', 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234']);
    }

    public function test_guest_can_ask_admin_for_password_help(): void
    {
        $this->from('/login')->post('/login/help', ['email' => 'BUDI@example.test', 'contact' => '0812-3456-7890', 'message' => 'Lupa sandi'])
            ->assertRedirect('/login')
            ->assertSessionHas('success', PasswordHelpController::SENT_MESSAGE);

        $req = PasswordHelpRequest::query()->sole();
        $this->assertSame('budi@example.test', $req->email);
        $this->assertSame($this->staff->id, $req->user_id);
        $this->assertSame('pending', $req->status);

        // Admin mendapat notifikasi; karyawan tidak.
        $this->assertStringContainsString('lupa kata sandi', app(ActivityService::class)->feedFor($this->admin)['items'][0]['message']);
        $this->assertSame(0, app(ActivityService::class)->feedFor($this->staff)['unread']);
        $this->assertDatabaseHas('login_audit_logs', ['event' => 'password_help_requested', 'email' => 'budi@example.test']);
    }

    public function test_response_does_not_reveal_whether_email_exists(): void
    {
        $this->from('/login')->post('/login/help', ['email' => 'tidakada@example.test'])
            ->assertSessionHas('success', PasswordHelpController::SENT_MESSAGE);

        $this->assertNull(PasswordHelpRequest::query()->sole()->user_id);
    }

    public function test_repeat_requests_are_merged_and_rate_limited(): void
    {
        $this->post('/login/help', ['email' => 'budi@example.test']);
        $this->post('/login/help', ['email' => 'budi@example.test', 'message' => 'Mohon dibantu']);
        $this->assertSame(1, PasswordHelpRequest::query()->count());
        $this->assertSame('Mohon dibantu', PasswordHelpRequest::query()->sole()->message);

        $this->post('/login/help', ['email' => 'budi@example.test']);
        $this->post('/login/help', ['email' => 'budi@example.test'])->assertStatus(429);
    }

    public function test_bot_trap_field_rejects_request(): void
    {
        $this->post('/login/help', ['email' => 'budi@example.test', 'website' => 'http://spam.test'])
            ->assertSessionHasErrors('website');

        $this->assertSame(0, PasswordHelpRequest::query()->count());
    }

    public function test_admin_sees_requests_and_reset_resolves_them(): void
    {
        $this->post('/login/help', ['email' => 'budi@example.test']);

        $this->actingAs($this->admin)->get('/users')
            ->assertInertia(fn (Assert $page) => $page
                ->where('passwordHelp.0.user', 'Budi Staf')
                ->where('navStats.passwordHelp', 1));

        $this->actingAs($this->admin)->post("/users/{$this->staff->id}/reset-password", [
            'password' => 'SandiBaru123',
            'password_confirmation' => 'SandiBaru123',
        ])->assertSessionHas('success');

        $req = PasswordHelpRequest::query()->sole();
        $this->assertSame('resolved', $req->status);
        $this->assertSame($this->admin->id, $req->resolved_by);
    }

    public function test_only_admin_can_resolve_and_logged_in_users_cannot_post(): void
    {
        $this->post('/login/help', ['email' => 'budi@example.test']);
        $req = PasswordHelpRequest::query()->sole();

        $this->actingAs($this->staff)->patch("/password-help/{$req->id}/resolve")->assertForbidden();
        $this->actingAs($this->admin)->patch("/password-help/{$req->id}/resolve")->assertSessionHas('success');
        $this->assertSame('resolved', $req->fresh()->status);
    }
}
