<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AffiliateContact;
use App\Models\LiveSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DataReminderTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role): User
    {
        return User::factory()->create(['role' => $role->value, 'is_active' => true]);
    }

    public function test_empty_parts_are_listed_for_owner_and_karyawan(): void
    {
        LiveSession::query()->create([
            'platform' => 'tiktok', 'source' => 'api', 'account_type' => 'official', 'external_id' => 'L1',
            'host_name' => 'junsoofficial', 'started_at' => now()->subDays(2), 'ended_at' => now()->subDays(2)->addHour(), 'is_live' => false,
        ]);

        $keys = collect($this->actingAs($this->user(UserRole::Owner))->getJson('/agen/pengingat-data')->assertOk()->json('items'))->pluck('key')->all();
        $this->assertSame(['qc', 'affiliate', 'host'], $keys);

        $this->actingAs($this->user(UserRole::Karyawan))->getJson('/agen/pengingat-data')->assertOk()->assertJsonCount(3, 'items');
        $this->actingAs($this->user(UserRole::Administrator))->getJson('/agen/pengingat-data')->assertForbidden();
    }

    public function test_reminder_disappears_once_data_is_filled(): void
    {
        $owner = $this->user(UserRole::Owner);
        AffiliateContact::query()->create([
            'handle' => 'creatorjunso', 'handle_key' => 'creatorjunso', 'platform' => 'tiktok',
            'contact_channel' => 'dm', 'pic_user_id' => $owner->id, 'first_contacted_at' => now(), 'created_by' => $owner->id,
        ]);

        $keys = collect($this->actingAs($owner)->getJson('/agen/pengingat-data')->assertOk()->json('items'))->pluck('key')->all();
        $this->assertNotContains('affiliate', $keys);
        $this->assertContains('qc', $keys);
        $this->assertNotContains('host', $keys);
    }
}
