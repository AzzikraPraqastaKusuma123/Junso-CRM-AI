<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\AttendanceLocation;
use App\Models\AttendanceProfile;
use App\Models\AttendanceRecord;
use App\Models\CrmSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Satu HP dipakai absen dua akun: HP milik akun lain tidak boleh otomatis terdaftar,
 * dan absen kedua dari HP yang sama di hari yang sama masuk review Owner.
 */
class AttendanceSharedDeviceTest extends TestCase
{
    use RefreshDatabase;

    private const LAT = -6.2;

    private const LNG = 106.8;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['inertia.testing.ensure_pages_exist' => false]);
        $this->at('08:30:00');
        AttendanceLocation::query()->create([
            'name' => 'PT Bangun Prima Makmur', 'latitude' => self::LAT, 'longitude' => self::LNG, 'radius_meters' => 100,
            'required_visual_marker' => 'Logo Lion Parcel', 'is_active' => true,
        ]);
        CrmSetting::set('attendance_require_logo_ai', '0');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $time, string $date = '2026-12-28'): void
    {
        Carbon::setTestNow(Carbon::parse("{$date} {$time}", 'Asia/Jakarta'));
    }

    private function user(UserRole $role = UserRole::Karyawan, string $name = 'Budi'): User
    {
        return User::factory()->create(['role' => $role->value, 'name' => $name, 'is_active' => true]);
    }

    private function checkIn(User $user, string $device)
    {
        $this->actingAs($user)->getJson('/absensi/tantangan');

        return $this->actingAs($user)->post('/absensi/masuk', [
            'photo' => UploadedFile::fake()->image('absen.jpg', 600, 800),
            'lat' => self::LAT, 'lng' => self::LNG, 'accuracy' => 20, 'source' => 'browser', 'device' => $device,
        ], ['Accept' => 'application/json']);
    }

    public function test_hp_milik_akun_lain_tidak_terdaftar_otomatis_dan_dicek_owner(): void
    {
        $budi = $this->user();
        $sari = $this->user(name: 'Sari');
        $owner = $this->user(UserRole::Owner, 'Owner Junso');
        $hpBudi = 'hp-budi-1234567890abcdef';

        $this->checkIn($budi, $hpBudi)->assertOk()->assertJsonPath('record.review_status', 'approved');

        // Sari belum punya HP terdaftar dan memakai HP Budi: tidak didaftarkan, masuk review.
        $res = $this->checkIn($sari, $hpBudi)->assertOk()
            ->assertJsonPath('record.review_status', 'pending')
            ->assertJsonPath('record.device_state', 'shared');
        $this->assertNull(AttendanceProfile::query()->where('user_id', $sari->id)->value('device_hash'));
        $record = AttendanceRecord::query()->findOrFail($res->json('record.id'));
        $this->assertStringContainsString('HP ini juga dipakai absen oleh Budi', $record->review_reasons[0]);
        $this->assertSame(['Budi'], $record->ai_raw_json['device_shared_with']);
        $this->assertTrue(ActivityEvent::query()->where('target_user_id', $owner->id)->where('action', 'attendance.review.pending')->exists());

        // Karyawan sendiri tidak melihat nama akun lain; Owner melihatnya di data review.
        $this->assertSame([], $res->json('record.device_shared_with') ?? []);
    }

    public function test_dua_akun_terdaftar_di_satu_hp_tetap_dicek_owner(): void
    {
        $budi = $this->user();
        $sari = $this->user(name: 'Sari');
        $this->user(UserRole::Owner, 'Owner Junso');
        $hp = 'hp-bersama-1234567890abcdef';

        $this->checkIn($budi, $hp)->assertOk()->assertJsonPath('record.review_status', 'approved');
        // Owner sempat mendaftarkan HP yang sama untuk Sari.
        AttendanceProfile::query()->create(['user_id' => $sari->id, 'device_hash' => AttendanceProfile::query()->where('user_id', $budi->id)->value('device_hash'), 'device_label' => 'HP', 'device_set_at' => now()]);

        // Hari berikutnya keduanya absen dari HP yang sama: yang kedua dicek Owner.
        $this->at('08:30:00', '2026-12-29');
        $this->checkIn($budi, $hp)->assertOk();
        $this->at('08:35:00', '2026-12-29');
        $res = $this->checkIn($sari, $hp)->assertOk()->assertJsonPath('record.review_status', 'pending');
        $this->assertStringContainsString('Budi', AttendanceRecord::query()->findOrFail($res->json('record.id'))->review_reasons[0]);
    }

    public function test_hp_sendiri_tanpa_akun_lain_tetap_langsung_sah(): void
    {
        $budi = $this->user();
        $sari = $this->user(name: 'Sari');

        $this->checkIn($budi, 'hp-budi-1234567890abcdef')->assertOk()->assertJsonPath('record.review_status', 'approved');
        $this->checkIn($sari, 'hp-sari-1234567890abcdef')->assertOk()->assertJsonPath('record.review_status', 'approved')
            ->assertJsonPath('record.device_state', 'first');
    }
}
