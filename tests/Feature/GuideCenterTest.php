<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class GuideCenterTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_account_gets_welcome_once_then_manual_only(): void
    {
        $user = User::factory()->create(['role' => UserRole::Karyawan, 'is_active' => true]);

        $this->actingAs($user)->get('/karyawan')->assertInertia(fn (Assert $page) => $page
            ->where('auth.user.guide.welcome', true)
            ->where('auth.user.guide.release_seen', null));

        $this->actingAs($user)->postJson('/guide/seen', ['welcome' => true, 'release' => '2026.12.24'])
            ->assertOk()
            ->assertJson(['welcome' => false, 'release_seen' => '2026.12.24']);

        $this->actingAs($user->fresh())->get('/karyawan')->assertInertia(fn (Assert $page) => $page
            ->where('auth.user.guide.welcome', false)
            ->where('auth.user.guide.release_seen', '2026.12.24'));
    }

    public function test_existing_account_sees_each_new_release_once(): void
    {
        $user = User::factory()->create(['role' => UserRole::Owner, 'is_active' => true, 'guide_welcome_at' => now()->subMonth()]);

        $this->actingAs($user)->postJson('/guide/seen', ['release' => '2026.12.24'])->assertOk();
        $first = $user->fresh()->guide_welcome_at;
        $this->assertSame('2026.12.24', $user->fresh()->guide_release_seen);

        // Versi berikutnya diunggah: dicatat lagi, sapaan akun baru tidak berubah.
        $this->actingAs($user)->postJson('/guide/seen', ['welcome' => true, 'release' => '2027.01.10'])->assertOk();
        $this->assertSame('2027.01.10', $user->fresh()->guide_release_seen);
        $this->assertEquals($first, $user->fresh()->guide_welcome_at);
    }

    public function test_rejects_odd_version(): void
    {
        $user = User::factory()->create(['role' => UserRole::Administrator, 'is_active' => true]);

        $this->actingAs($user)->postJson('/guide/seen', ['release' => '<script>'])->assertStatus(422);
    }

    public function test_guest_cannot_mark_guide(): void
    {
        $this->postJson('/guide/seen', ['release' => '2026.12.24'])->assertStatus(401);
    }
}
