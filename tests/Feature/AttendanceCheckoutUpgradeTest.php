<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\AttendanceLocation;
use App\Models\AttendanceRecord;
use App\Models\CrmSetting;
use App\Models\User;
use App\Services\Attendance\AttendancePhotoAiService;
use App\Services\Attendance\AttendanceService;
use App\Services\Attendance\AttendanceSettings;
use App\Services\CrmSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Absen pulang 1 Jan: foto wajib jam berapa pun, foto pulang dicek AI, kabar lewat jam pulang, dan foto patokan Lion Parcel. */
class AttendanceCheckoutUpgradeTest extends TestCase
{
    use RefreshDatabase;

    private const LAT = -6.2;

    private const LNG = 106.8;

    private array $aiAnswer = [];

    private bool $aiFaked = false;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['inertia.testing.ensure_pages_exist' => false]);
        $this->at('08:30:00');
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

    private function office(): AttendanceLocation
    {
        return AttendanceLocation::query()->create([
            'name' => 'PT Bangun Prima Makmur', 'latitude' => self::LAT, 'longitude' => self::LNG, 'radius_meters' => 100,
            'required_visual_marker' => 'Logo Lion Parcel', 'required_text' => null,
            'alt_texts' => ['LION PARCEL PERMATA KOTA', '08118181828', 'R-9'], 'alt_min_parts' => 2, 'is_active' => true,
        ]);
    }

    private function fakeAi(array $extra = [], string $text = 'LION PARCEL PERMATA KOTA | +628118181828'): void
    {
        app(CrmSettingsService::class)->update(['ai_provider' => 'gemini', 'ai_api_key' => 'kunci-uji', 'ai_model' => 'gemini-2.5-flash']);
        $this->aiAnswer = array_merge(['logo_detected' => true, 'face_detected' => true, 'spoof_suspected' => false, 'location_match_score' => 95, 'text_read' => $text, 'alasan' => 'Jelas.', 'gesture_done' => true], $extra);
        if ($this->aiFaked) {
            return;
        }
        $this->aiFaked = true;
        Http::fake(['generativelanguage.googleapis.com/*' => fn () => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($this->aiAnswer)]]]]],
            'usageMetadata' => ['promptTokenCount' => 300, 'candidatesTokenCount' => 40],
        ])]);
    }

    private function checkIn(User $user)
    {
        $this->actingAs($user)->getJson('/absensi/tantangan');

        return $this->actingAs($user)->post('/absensi/masuk', [
            'photo' => UploadedFile::fake()->image('absen.jpg', 600, 800),
            'lat' => self::LAT, 'lng' => self::LNG, 'accuracy' => 20, 'source' => 'browser',
        ], ['Accept' => 'application/json']);
    }

    private function checkOut(User $user, bool $photo = true)
    {
        return $this->actingAs($user)->post('/absensi/pulang', array_filter([
            'lat' => self::LAT, 'lng' => self::LNG, 'accuracy' => 20,
            'photo' => $photo ? UploadedFile::fake()->image('pulang.jpg', 600, 800) : null,
        ]), ['Accept' => 'application/json']);
    }

    private function events(string $action, ?User $target = null)
    {
        return ActivityEvent::query()->where('action', $action)->when($target, fn ($q) => $q->where('target_user_id', $target->id))->get();
    }

    public function test_absen_pulang_wajib_foto_jam_berapa_pun_walau_setelan_lama_mati(): void
    {
        $this->office();
        CrmSetting::set('attendance_require_logo_ai', '0');
        CrmSetting::set('attendance_checkout_photo', '0');
        $budi = $this->user();
        $this->checkIn($budi)->assertOk();

        foreach (['11:00:00', '17:00:00', '21:30:00'] as $time) {
            $this->at($time);
            $this->checkOut($budi, photo: false)->assertStatus(422)->assertJsonFragment(['message' => 'Absen pulang wajib foto selfie, jam berapa pun. Buka kamera lalu ambil foto dengan wajah dan tulisan kantor di belakang.']);
        }
        $this->checkOut($budi)->assertOk();
        $this->assertNotNull(AttendanceRecord::query()->sole()->check_out_photo_path);
        $this->assertTrue(app(AttendanceSettings::class)->all()['checkout_photo']);
    }

    public function test_pulang_lewat_jam_pulang_dikabarkan_ke_owner(): void
    {
        $this->office();
        CrmSetting::set('attendance_require_logo_ai', '0');
        $owner = $this->user(UserRole::Owner, 'Owner');
        $budi = $this->user();
        $siti = $this->user(name: 'Siti');
        $this->checkIn($budi)->assertOk();
        $this->checkIn($siti)->assertOk();

        // Lewat 10 menit belum dianggap perlu dikabarkan.
        $this->at('17:10:00');
        $this->checkOut($budi)->assertOk();
        $this->assertCount(0, $this->events('attendance.checkout.overtime', $owner));

        $this->at('18:20:00');
        $this->checkOut($siti)->assertOk()->assertJsonPath('record.overtime_minutes', 80);
        $note = $this->events('attendance.checkout.overtime', $owner)->sole();
        $this->assertStringContainsString('Siti absen pulang pukul 18.20 WIB, lewat 1 jam 20 menit dari jam pulang 17.00 WIB', $note->message);
    }

    public function test_pengingat_pulang_mengikuti_jam_masing_masing_lalu_owner_dikabari_setelah_satu_jam(): void
    {
        $this->office();
        CrmSetting::set('attendance_require_logo_ai', '0');
        $owner = $this->user(UserRole::Owner, 'Owner');
        $budi = $this->user();
        $siti = $this->user(name: 'Siti');
        app(AttendanceSettings::class)->saveOverride($siti->id, null, '08:00', '20:00');
        $this->checkIn($budi)->assertOk();
        $this->checkIn($siti)->assertOk();
        $attendance = app(AttendanceService::class);

        $this->at('17:05:00');
        $attendance->tick();
        $this->assertCount(1, $this->events('attendance.remind.out', $budi));
        // Siti pulang jam 20.00, jadi belum diingatkan.
        $this->assertCount(0, $this->events('attendance.remind.out', $siti));

        $this->at('17:30:00');
        $attendance->tick();
        $this->assertCount(1, $this->events('attendance.remind.out', $budi));

        $this->at('18:00:00');
        $attendance->tick();
        $this->assertCount(1, $this->events('attendance.remind.out.late', $budi));
        $missing = $this->events('attendance.checkout.missing', $owner)->sole();
        $this->assertStringContainsString('Budi belum absen pulang, sudah lewat 1 jam dari jam pulang 17.00 WIB', $missing->message);

        $this->at('18:30:00');
        $attendance->tick();
        $this->assertCount(1, $this->events('attendance.checkout.missing', $owner));

        $this->at('20:05:00');
        $attendance->tick();
        $this->assertCount(1, $this->events('attendance.remind.out', $siti));
    }

    public function test_foto_pulang_dicek_ai_dan_yang_tidak_sesuai_ditandai_tanpa_ditolak(): void
    {
        $this->office();
        $owner = $this->user(UserRole::Owner, 'Owner');
        $budi = $this->user();
        $siti = $this->user(name: 'Siti');
        $this->fakeAi();
        $this->checkIn($budi)->assertOk()->assertJsonPath('record.ai_text_match', true);
        $this->checkIn($siti)->assertOk();

        $this->at('17:01:00');
        $this->checkOut($budi)->assertOk();
        $this->assertSame('verified', AttendanceRecord::query()->where('user_id', $budi->id)->sole()->check_out_ai_status);

        // Foto pulang tanpa wajah dan tanpa tanda ruko tetap tersimpan, tapi ditandai dan Owner diberi tahu.
        $this->fakeAi(['face_detected' => false], 'Lion parcel');
        $this->checkOut($siti)->assertOk();
        $record = AttendanceRecord::query()->where('user_id', $siti->id)->sole();
        $this->assertNotNull($record->check_out_at);
        $this->assertSame('flagged', $record->check_out_ai_status);
        $this->assertStringContainsString('Wajah tidak terlihat', (string) $record->check_out_ai_summary);
        $note = $this->events('attendance.checkout.photo', $owner)->sole();
        $this->assertStringContainsString('Foto absen pulang Siti', $note->message);

        $story = $this->actingAs($owner)->getJson("/absensi/story/{$siti->id}?tanggal=2026-12-28")->assertOk();
        $this->assertStringContainsString('Foto pulang perlu dicek', implode(' ', array_column($story->json('events'), 'detail')));
    }

    public function test_cek_ai_foto_pulang_bisa_dimatikan_untuk_hemat_token(): void
    {
        $this->office();
        $budi = $this->user();
        $this->fakeAi();
        $this->checkIn($budi)->assertOk();
        CrmSetting::set('attendance_checkout_ai', '0');
        Http::fake(['generativelanguage.googleapis.com/*' => fn () => throw new \RuntimeException('AI tidak boleh dipanggil')]);

        $this->at('17:01:00');
        $this->checkOut($budi)->assertOk();
        $this->assertNull(AttendanceRecord::query()->sole()->check_out_ai_status);
    }

    public function test_tulisan_spanduk_lion_parcel_dari_foto_terbaca_sebagai_tanda_ruko(): void
    {
        $parts = ['LION PARCEL PERMATA KOTA', '08118181828', 'R-9'];
        foreach ([
            'Lion parcel PENGIRIMAN PAKET DAN DOKUMEN LIOLIO Virtual CEO Lion Parcel LION PARCEL PERMATA KOTA | +628118181828 R-9',
            'LION PARCEL PERMATA KOTA I +628118181828',
            'LION PARCEL PERMATA KOTA +62 811-8181-828',
            'R9 0811 8181 828',
        ] as $read) {
            $this->assertTrue(AttendancePhotoAiService::altMatches($parts, 2, $read, true)['ok'], $read);
        }
        // Logo Lion Parcel saja ada di semua cabang, jadi belum cukup.
        $this->assertFalse(AttendancePhotoAiService::altMatches($parts, 2, 'Lion parcel PENGIRIMAN PAKET DAN DOKUMEN', true)['ok']);
    }

    public function test_migrasi_memasang_foto_patokan_lion_parcel_hanya_bila_belum_ada(): void
    {
        $empty = $this->office();
        $filled = AttendanceLocation::query()->create([
            'name' => 'Gudang', 'latitude' => self::LAT, 'longitude' => self::LNG, 'radius_meters' => 100,
            'alt_texts' => ['LION PARCEL PERMATA KOTA'], 'alt_min_parts' => 1, 'is_active' => true,
            'reference_photos' => ['attendance/reference/lama.jpg'], 'reference_photo_path' => 'attendance/reference/lama.jpg',
        ]);

        $migration = require database_path('migrations/2027_01_01_000101_add_checkout_ai_and_lion_parcel_references.php');
        $migration->up();

        $paths = $empty->fresh()->referencePaths();
        $this->assertCount(2, $paths);
        foreach ($paths as $path) {
            Storage::disk('local')->assertExists($path);
        }
        $this->assertSame(['attendance/reference/lama.jpg'], $filled->fresh()->referencePaths());
        $this->assertTrue(DB::getSchemaBuilder()->hasColumn('attendance_records', 'check_out_ai_status'));
    }
}
