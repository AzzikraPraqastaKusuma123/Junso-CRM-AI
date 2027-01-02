<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\SystemAlert;
use App\Models\User;
use App\Services\ActivityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LivePulseRealtimeTest extends TestCase
{
    use RefreshDatabase;

    public function test_live_pulse_requires_auth_and_isolates_system_alerts_by_role(): void
    {
        Storage::fake('local');

        $this->getJson('/live/pulse')->assertUnauthorized();

        $owner = User::query()->create(['name' => 'Owner', 'email' => 'o-pulse@example.test', 'role' => UserRole::Owner, 'password' => 'Rahasia1234', 'is_active' => true]);
        $staff = User::query()->create(['name' => 'Staf', 'email' => 's-pulse@example.test', 'role' => UserRole::Karyawan, 'password' => 'Rahasia1234', 'is_active' => true]);
        $admin = User::query()->create(['name' => 'Admin', 'email' => 'a-pulse@example.test', 'role' => UserRole::Administrator, 'password' => 'Rahasia1234', 'is_active' => true]);

        $alert = SystemAlert::query()->create([
            'code' => 'test.alert',
            'severity' => SystemAlert::SEVERITY_CRITICAL,
            'title' => 'Gangguan uji',
            'message' => 'Detail uji',
            'status' => SystemAlert::STATUS_OPEN,
            'occurrences' => 1,
            'first_occurred_at' => now(),
            'last_occurred_at' => now(),
        ]);

        $ev = app(ActivityService::class)->record(
            actor: null,
            module: 'Pesanan',
            message: 'Pesanan baru #TEST-1 Rp 299.000',
            publicMessage: 'Pesanan baru #TEST-1 masuk.',
            link: '/orders',
            action: 'webhook.tiktok.order',
        );
        $this->assertNotNull($ev);

        // Owner menerima detak aktivitas bisnis, tetapi tidak menerima alert teknis API/Sistem khusus Admin.
        $this->actingAs($owner)->getJson('/live/pulse')
            ->assertOk()
            ->assertJsonStructure([
                'build_version',
                'latest_not_msg_id',
                'latest_task_id',
                'latest_activity_id',
                'latest_alert_id',
                'latest_wa_msg_id',
                'latest_briefing_at',
                'active_live_count',
                'apk_version_code',
            ])
            ->assertJsonPath('latest_activity_id', $ev->id)
            ->assertJsonPath('latest_alert_id', 0);

        // Hanya Administrator yang menerima alert sistem dan koneksi API.
        $this->actingAs($admin)->getJson('/live/pulse')
            ->assertOk()
            ->assertJsonPath('latest_alert_id', $alert->id);

        // Karyawan tidak pernah melihat alert sistem di /live/pulse.
        $this->actingAs($staff)->getJson('/live/pulse')
            ->assertOk()
            ->assertJsonPath('latest_activity_id', $ev->id)
            ->assertJsonPath('latest_alert_id', 0);
    }
}
