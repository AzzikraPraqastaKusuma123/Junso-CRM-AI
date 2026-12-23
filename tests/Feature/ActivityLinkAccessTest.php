<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ActivityLinkAccessTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role, string $email): User
    {
        return User::query()->create([
            'name' => ucfirst($role->value).' Uji',
            'email' => $email,
            'role' => $role,
            'password' => 'Rahasia1234',
            'is_active' => true,
        ]);
    }

    public function test_activity_history_hides_links_the_viewer_role_cannot_open(): void
    {
        $owner = $this->user(UserRole::Owner, 'owner-link@junso.id');
        $admin = $this->user(UserRole::Administrator, 'admin-link@junso.id');

        ActivityEvent::query()->create(['actor_id' => $owner->id, 'module' => 'Keuangan', 'action' => 'finance.expense.store', 'message' => 'Catat biaya', 'link' => '/finance']);
        ActivityEvent::query()->create(['actor_id' => $owner->id, 'module' => 'Sistem', 'action' => 'settings.update', 'message' => 'Ubah setelan', 'link' => '/settings']);
        ActivityEvent::query()->create(['actor_id' => $owner->id, 'module' => 'Lama', 'action' => 'old.page', 'message' => 'Halaman lama', 'link' => '/halaman-sudah-dihapus']);

        $linksFor = function (User $viewer): array {
            $links = [];
            $this->actingAs($viewer)
                ->get('/riwayat-aktivitas')
                ->assertOk()
                ->assertInertia(function (Assert $page) use (&$links): void {
                    $links = collect($page->toArray()['props']['events']['data'])->pluck('link', 'message')->all();
                });

            return $links;
        };

        $adminLinks = $linksFor($admin);
        $this->assertNull($adminLinks['Catat biaya']);
        $this->assertSame('/settings', $adminLinks['Ubah setelan']);
        $this->assertNull($adminLinks['Halaman lama']);

        $ownerLinks = $linksFor($owner);
        $this->assertSame('/finance', $ownerLinks['Catat biaya']);
        $this->assertNull($ownerLinks['Ubah setelan']);
    }
}
