<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login_and_each_role_redirects_to_own_workspace(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->get('/login')->assertStatus(200);

        $admin = User::factory()->create(['role' => UserRole::Administrator]);
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $karyawan = User::factory()->create(['role' => UserRole::Karyawan]);

        $this->actingAs($admin)->get('/')->assertRedirect('/admin');
        $this->actingAs($owner)->get('/')->assertRedirect('/owner');
        $this->actingAs($karyawan)->get('/')->assertRedirect('/karyawan');
    }
}
