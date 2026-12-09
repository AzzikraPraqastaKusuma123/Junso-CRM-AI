<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\AssistantBriefing;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BriefingNotificationTest extends TestCase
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

    public function test_scheduled_briefing_notifies_every_role_once_per_slot(): void
    {
        Http::fake();
        $this->travelTo(now('Asia/Jakarta')->setTime(7, 5));
        $this->user(UserRole::Owner, 'owner-brief@junso.id');
        $this->user(UserRole::Karyawan, 'staff-brief@junso.id');

        $this->artisan('crm:assistant-briefing --force --notify --slot=morning')->assertSuccessful();
        // Jadwal yang berjalan dua kali tidak boleh mengirim notifikasi ganda.
        $this->artisan('crm:assistant-briefing --force --notify --slot=morning')->assertSuccessful();

        foreach (UserRole::cases() as $role) {
            $this->assertSame(1, ActivityEvent::query()->where('target_role', $role->value)->where('action', 'like', 'assistant.briefing.morning.%')->count(), $role->value);
            $this->assertSame(1, AssistantBriefing::query()->where('role', $role->value)->count());
        }

        $owner = ActivityEvent::query()->where('target_role', 'owner')->firstOrFail();
        $staff = ActivityEvent::query()->where('target_role', 'karyawan')->firstOrFail();
        $this->assertStringContainsString('Strategi Bisnis', $owner->message);
        $this->assertStringContainsString('Marketing', $staff->message);
        $this->assertSame('#open-assistant-briefing', $owner->link);
    }

    public function test_staff_briefing_never_contains_rupiah(): void
    {
        Http::fake();
        $this->travelTo(now('Asia/Jakarta')->setTime(7, 5));
        $this->user(UserRole::Karyawan, 'staff-brief2@junso.id');

        $this->artisan('crm:assistant-briefing --force')->assertSuccessful();

        $b = AssistantBriefing::query()->where('role', 'karyawan')->firstOrFail();
        $this->assertDoesNotMatchRegularExpression('/Rp\s?\d/u', $b->reply.json_encode($b->blocks));
    }
}
