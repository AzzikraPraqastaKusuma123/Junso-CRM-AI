<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class UserAvatarTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_avatar_file_on_disk_does_not_return_broken_url(): void
    {
        Storage::fake('local');

        $user = User::factory()->create([
            'role' => UserRole::Karyawan,
            'avatar_path' => 'avatars/999/missing.jpg',
            'avatar_preset' => 'staff_casual',
        ]);

        $this->assertNull($user->avatarUrl());
    }

    public function test_existing_avatar_file_returns_url_and_can_switch_back_to_preset(): void
    {
        Storage::fake('local');

        $user = User::factory()->create([
            'role' => UserRole::Karyawan,
            'avatar_preset' => 'staff_casual',
        ]);

        $upload = UploadedFile::fake()->image('profil.png', 120, 120);

        $this->actingAs($user)
            ->post('/account/profile', [
                'name' => $user->name,
                'avatar_preset' => 'staff_casual',
                'avatar' => $upload,
                'remove_avatar' => false,
            ])
            ->assertRedirect();

        $user->refresh();
        $this->assertNotNull($user->avatar_path);
        $this->assertNotNull($user->avatarUrl());
        Storage::disk('local')->assertExists($user->avatar_path);

        $oldPath = $user->avatar_path;

        // Pilih karakter avatar (menghapus foto dan mengaktifkan karakter pilihan)
        $this->actingAs($user)
            ->post('/account/profile', [
                'name' => $user->name,
                'avatar_preset' => 'staff_cap',
                'remove_avatar' => true,
            ])
            ->assertRedirect();

        $user->refresh();
        $this->assertNull($user->avatar_path);
        $this->assertNull($user->avatarUrl());
        $this->assertSame('staff_cap', $user->avatar_preset);
        Storage::disk('local')->assertMissing($oldPath);
    }
}
