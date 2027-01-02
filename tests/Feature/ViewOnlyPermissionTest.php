<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\AttendanceLocation;
use App\Models\AttendanceRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Izin lihat saja yang diberikan Admin: Lihat absensi tim dan Lihat semua Riwayat Aktivitas. */
class ViewOnlyPermissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['inertia.testing.ensure_pages_exist' => false]);
        Carbon::setTestNow(Carbon::parse('2026-12-28 10:00:00', 'Asia/Jakarta'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(UserRole $role, string $name): User
    {
        return User::factory()->create(['role' => $role->value, 'name' => $name, 'is_active' => true]);
    }

    public function test_izin_lihat_absensi_tim_membuka_tab_tim_tanpa_hak_memutuskan(): void
    {
        $budi = $this->user(UserRole::Karyawan, 'Budi');
        $siti = $this->user(UserRole::Karyawan, 'Siti');
        $location = AttendanceLocation::query()->create(['name' => 'Kantor', 'latitude' => -6.2, 'longitude' => 106.8, 'radius_meters' => 100, 'required_visual_marker' => 'Logo', 'is_active' => true]);
        $record = AttendanceRecord::query()->create([
            'user_id' => $budi->id, 'attendance_date' => '2026-12-28', 'status' => 'on_time', 'mode' => 'office',
            'review_status' => 'pending', 'check_in_at' => now(), 'check_in_photo_path' => 'attendance/x.jpg', 'attendance_location_id' => $location->id,
        ]);
        Storage::disk('local')->put('attendance/x.jpg', 'foto');

        // Tanpa izin: hanya absen sendiri.
        $this->actingAs($siti)->get('/absensi?tab=tim')->assertInertia(fn (Assert $p) => $p->where('tab', 'saya')->where('team', null));
        $this->actingAs($siti)->getJson("/absensi/story/{$budi->id}")->assertForbidden();

        $siti->grantPermission(Permission::AttendanceView);
        $siti = $siti->fresh();
        $this->actingAs($siti)->get('/absensi?tab=tim')->assertInertia(fn (Assert $p) => $p
            ->where('tab', 'tim')
            ->where('access.review', false)
            ->where('access.team', true)
            ->where('team.can_review', false)
            ->where('team.pending', [])
            ->where('team.requests', []));
        $this->actingAs($siti)->getJson("/absensi/story/{$budi->id}")->assertOk();
        $this->actingAs($siti)->getJson("/absensi/rekap/{$budi->id}")->assertOk();
        $this->actingAs($siti)->get("/absensi/foto/{$record->id}/in")->assertOk();

        // Tetap tidak bisa memutuskan apa pun.
        $this->actingAs($siti)->post("/absensi/review/{$record->id}", ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($siti)->postJson('/absensi/analisis-ai')->assertForbidden();
        $this->assertSame('pending', $record->fresh()->review_status);
    }

    public function test_izin_hanya_untuk_karyawan(): void
    {
        $this->assertSame([UserRole::Karyawan], Permission::AttendanceView->eligibleRoles());
        $this->assertSame([UserRole::Karyawan], Permission::ActivityViewAll->eligibleRoles());
        $this->assertNotContains(Permission::AttendanceView, Permission::legacyDefaults(UserRole::Karyawan));
    }

    public function test_izin_lihat_semua_riwayat_aktivitas(): void
    {
        $owner = $this->user(UserRole::Owner, 'Owner');
        $budi = $this->user(UserRole::Karyawan, 'Budi');
        $siti = $this->user(UserRole::Karyawan, 'Siti');
        ActivityEvent::query()->create(['actor_id' => $owner->id, 'module' => 'NOT', 'action' => 'not.task', 'message' => 'Tugas untuk Budi', 'target_user_id' => $budi->id]);
        ActivityEvent::query()->create(['actor_id' => $owner->id, 'module' => 'Sistem', 'action' => 'system.alert', 'message' => 'Kabar khusus Admin', 'target_role' => UserRole::Administrator->value]);
        ActivityEvent::query()->create(['actor_id' => $owner->id, 'module' => 'NOT', 'action' => 'not.note', 'message' => 'Catatan umum']);

        $messages = function (User $viewer): array {
            $list = [];
            $this->actingAs($viewer)->get('/riwayat-aktivitas')->assertOk()
                ->assertInertia(function (Assert $page) use (&$list): void {
                    $list = collect($page->toArray()['props']['events']['data'])->pluck('message')->all();
                });

            return $list;
        };

        $this->assertEqualsCanonicalizing(['Catatan umum'], $messages($siti));

        $siti->grantPermission(Permission::ActivityViewAll);
        $this->assertEqualsCanonicalizing(['Catatan umum', 'Tugas untuk Budi'], $messages($siti->fresh()));
    }
}
