<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\AttendanceLocation;
use App\Models\AttendancePing;
use App\Models\AttendanceRecord;
use App\Models\AttendanceWarning;
use App\Models\CrmSetting;
use App\Models\User;
use App\Services\Attendance\AttendanceLiveService;
use App\Services\Attendance\AttendancePhotoAiService;
use App\Services\Attendance\AttendanceService;
use App\Services\Attendance\AttendanceSettings;
use App\Services\CrmSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Absensi lanjutan: peringatan merah 09.30, peringatan telat lebih dari batas, titik real time, Story, akumulasi, dan AI presisi. */
class AttendanceLiveTest extends TestCase
{
    use RefreshDatabase;

    /** 0,0009 derajat lintang sekitar 100 m. */
    private const LAT = -6.2;

    private const LNG = 106.8;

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

    private function office(array $extra = []): AttendanceLocation
    {
        return AttendanceLocation::query()->create(array_merge([
            'name' => 'PT Bangun Prima Makmur', 'latitude' => self::LAT, 'longitude' => self::LNG, 'radius_meters' => 100,
            'required_visual_marker' => 'Logo Lion Parcel', 'is_active' => true,
        ], $extra));
    }

    private function aiOff(): void
    {
        CrmSetting::set('attendance_require_logo_ai', '0');
    }

    private array $aiAnswer = [];

    private bool $aiFaked = false;

    private function fakeAi(int $score, string $text = ''): void
    {
        app(CrmSettingsService::class)->update(['ai_provider' => 'gemini', 'ai_api_key' => 'kunci-uji', 'ai_model' => 'gemini-2.5-flash']);
        $this->aiAnswer = ['logo_detected' => true, 'face_detected' => true, 'spoof_suspected' => false, 'location_match_score' => $score, 'text_read' => $text, 'alasan' => 'Pintu kantor terlihat.'];
        if ($this->aiFaked) {
            return;
        }
        $this->aiFaked = true;
        Http::fake(['generativelanguage.googleapis.com/*' => fn () => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($this->aiAnswer)]]]]],
            'usageMetadata' => ['promptTokenCount' => 300, 'candidatesTokenCount' => 40],
        ])]);
    }

    private function checkIn(User $user, array $extra = [])
    {
        // Seperti HP sungguhan: tantangan gerakan diambil saat kamera dibuka.
        $this->actingAs($user)->getJson('/absensi/tantangan');

        return $this->actingAs($user)->post('/absensi/masuk', array_merge([
            'photo' => UploadedFile::fake()->image('absen.jpg', 600, 800),
            'lat' => self::LAT, 'lng' => self::LNG, 'accuracy' => 20, 'source' => 'browser',
        ], $extra), ['Accept' => 'application/json']);
    }

    private function ping(User $user, float $lat, int $accuracy = 20, string $source = 'android')
    {
        return $this->actingAs($user)->postJson('/absensi/lokasi-langsung', ['lat' => $lat, 'lng' => self::LNG, 'accuracy' => $accuracy, 'source' => $source, 'mock' => '0']);
    }

    public function test_lewat_0930_belum_absen_dapat_peringatan_merah_dan_owner_dapat_daftar(): void
    {
        $this->office();
        $this->aiOff();
        $budi = $this->user();
        $siti = $this->user(name: 'Siti');
        $owner = $this->user(UserRole::Owner, 'Owner Junso');
        $service = app(AttendanceService::class);

        $this->at('09:10:00');
        $this->assertSame('late', $service->alertState($budi));
        $this->actingAs($budi)->getJson('/absensi/ringkas')->assertJsonPath('alert', 'late')->assertJsonPath('alert_at', '09.30');
        $this->checkIn($siti)->assertOk()->assertJsonPath('record.late_heavy', false);
        $this->assertArrayNotHasKey('late_alert', $service->tick());

        $this->at('09:31:00');
        $this->assertSame(1, $service->tick()['late_alert']);
        $this->assertArrayNotHasKey('late_alert', $service->tick());
        $this->assertSame(1, ActivityEvent::query()->where('target_user_id', $budi->id)->where('action', 'attendance.alert.late')->count());
        $this->assertFalse(ActivityEvent::query()->where('target_user_id', $siti->id)->where('action', 'attendance.alert.late')->exists());
        $ownerAlert = ActivityEvent::query()->where('target_user_id', $owner->id)->where('action', 'attendance.alert.missing')->sole();
        $this->assertStringContainsString('Budi', $ownerAlert->message);

        $this->actingAs($budi)->getJson('/absensi/ringkas')->assertJsonPath('alert', 'late_missing');
        $this->actingAs($owner)->getJson('/absensi/ringkas')->assertJsonPath('owner.missing', 1);
        $this->actingAs($budi)->get('/absensi')->assertInertia(fn (Assert $p) => $p->where('me.alert', 'late_missing')->where('rules.late_alert_minutes', 30));

        // Absen setelah 09.30 ditandai telat berat, lalu tanda merah hilang.
        $this->at('09:40:00');
        $this->checkIn($budi)->assertOk()->assertJsonPath('record.late_minutes', 40)->assertJsonPath('record.late_heavy', true);
        $this->actingAs($budi)->getJson('/absensi/ringkas')->assertJsonPath('alert', null);
    }

    public function test_telat_lebih_dari_5_kali_dalam_sebulan_memberi_peringatan_ke_karyawan_dan_owner(): void
    {
        $this->office();
        $this->aiOff();
        $budi = $this->user();
        $owner = $this->user(UserRole::Owner, 'Owner Junso');
        foreach (['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-07'] as $i => $date) {
            AttendanceRecord::query()->create(['user_id' => $budi->id, 'attendance_date' => $date, 'status' => 'late', 'late_minutes' => 10 + $i, 'review_status' => 'approved']);
        }

        // Telat ke-5: belum lebih dari batas.
        $this->at('09:05:00', '2026-12-28');
        $this->checkIn($budi)->assertOk();
        $this->assertSame(0, AttendanceWarning::query()->count());

        // Telat ke-6: peringatan.
        $this->at('09:20:00', '2026-12-29');
        $this->checkIn($budi)->assertOk();
        $warning = AttendanceWarning::query()->sole();
        $this->assertSame(6, $warning->count);
        $this->assertSame(5, $warning->threshold);
        $this->assertSame(10 + 11 + 12 + 13 + 5 + 20, $warning->total_minutes);
        $this->assertTrue(ActivityEvent::query()->where('target_user_id', $budi->id)->where('action', 'attendance.warning.late')->exists());
        $ownerNote = ActivityEvent::query()->where('target_user_id', $owner->id)->where('action', 'attendance.warning.late')->sole();
        $this->assertStringContainsString('telat 6 kali', $ownerNote->message);

        // Ringkasan dari angka server terisi lewat jadwal tiap menit, juga tanpa AI.
        app(AttendanceService::class)->tick();
        $this->assertStringContainsString('Telat 6 kali', (string) $warning->fresh()->ai_summary);

        $this->actingAs($owner)->get('/absensi?tab=tim&bulan=2026-12')->assertInertia(fn (Assert $p) => $p
            ->where('team.can_decide', true)
            ->where('team.warnings.0.count', 6)
            ->where('team.accumulation.0.name', 'Budi')
            ->where('team.accumulation.0.month.late', 6)
            ->where('team.accumulation.0.month.warnings', 1)
            ->where('team.accumulation.0.over_limit', true)
            ->where('team.accumulation.0.year.late', 6));
        $this->actingAs($budi)->get('/absensi?bulan=2026-12')->assertInertia(fn (Assert $p) => $p->where('me.warnings.0.count', 6));
    }

    public function test_titik_real_time_dengan_histeresis_peta_owner_story_dan_berhenti_setelah_pulang(): void
    {
        $this->office();
        $this->aiOff();
        $budi = $this->user();
        $siti = $this->user(name: 'Siti');
        $owner = $this->user(UserRole::Owner, 'Owner Junso');

        $this->ping($siti, self::LAT)->assertOk()->assertJsonPath('tracking', false)->assertJsonPath('reason', 'belum_masuk');
        $this->checkIn($budi)->assertOk()->assertJsonPath('live', true);
        $this->actingAs($budi)->getJson('/absensi/ringkas')->assertJsonPath('live', true);

        $this->at('08:31:00');
        $this->ping($budi, self::LAT)->assertOk()->assertJsonPath('tracking', true)->assertJsonPath('zone', 'in');
        $this->assertSame(1, AttendancePing::query()->count());

        // Sekitar 150 m: bacaan pertama di luar belum mengubah zona, bacaan kedua baru keluar.
        $far = self::LAT - 0.00135;
        $this->at('08:32:00');
        $this->ping($budi, $far)->assertJsonPath('zone', 'in');
        $this->at('08:33:00');
        $this->ping($budi, $far)->assertJsonPath('zone', 'out');
        // Akurasi buruk dibuang.
        $this->at('08:33:30');
        $this->ping($budi, self::LAT, 900)->assertJsonPath('ignored', 'akurasi');
        $this->at('08:34:00');
        $this->ping($budi, self::LAT + 0.0001)->assertJsonPath('zone', 'in');
        // Kiriman beruntun tanpa gerak diabaikan.
        $this->ping($budi, self::LAT + 0.0001)->assertJsonPath('ignored', 'terlalu_rapat');

        $this->actingAs($budi)->getJson('/absensi/peta-langsung')->assertForbidden();
        $board = $this->actingAs($owner)->getJson('/absensi/peta-langsung')->assertOk()->json();
        $row = collect($board['people'])->firstWhere('name', 'Budi');
        $this->assertSame('tracking', $row['state']);
        $this->assertTrue($row['live']);
        $this->assertSame('in', $row['zone']);
        $this->assertSame('08.34', $row['at']);
        $this->assertSame('none', collect($board['people'])->firstWhere('name', 'Siti')['state']);
        $this->assertSame(100, $board['offices'][0]['radius']);

        $this->actingAs($siti)->getJson("/absensi/story/{$budi->id}")->assertForbidden();
        $story = $this->actingAs($owner)->getJson("/absensi/story/{$budi->id}")->assertOk()->json();
        $kinds = array_column($story['events'], 'kind');
        $this->assertSame(['in', 'exit', 'enter'], $kinds);
        $this->assertNotEmpty($story['path']);
        $this->actingAs($budi)->getJson("/absensi/story/{$budi->id}")->assertOk();

        // Setelah absen pulang, HP diminta berhenti mengirim titik.
        $this->at('17:01:00');
        $this->actingAs($budi)->post('/absensi/pulang', ['lat' => self::LAT, 'lng' => self::LNG, 'accuracy' => 20, 'photo' => UploadedFile::fake()->image('pulang.jpg', 600, 800)], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('live', false);
        $this->ping($budi, self::LAT)->assertJsonPath('tracking', false)->assertJsonPath('reason', 'sudah_pulang');

        // Jejak lebih dari 30 hari dihapus.
        AttendancePing::query()->first()->forceFill(['recorded_at' => now()->subDays(31)])->save();
        $this->assertSame(1, app(AttendanceLiveService::class)->prune());

        // Pelacakan bisa dimatikan Administrator.
        CrmSetting::set('attendance_live_tracking', '0');
        $this->at('08:30:00', '2026-12-29');
        $this->checkIn($budi)->assertOk()->assertJsonPath('live', false);
        $this->ping($budi, self::LAT)->assertJsonPath('tracking', false)->assertJsonPath('reason', 'dimatikan');
    }

    public function test_ai_presisi_tulisan_persis_dan_foto_sama_dengan_foto_patokan(): void
    {
        $this->assertTrue(AttendancePhotoAiService::textMatches('PT Bangun Prima Makmur', 'PT. BANGUN PRIMA MAKMUR General Contractor', true));
        $this->assertFalse(AttendancePhotoAiService::textMatches('PT Bangun Prima Makmur', 'BANGUN PRIMA MAKMUR', true));
        $this->assertFalse(AttendancePhotoAiService::textMatches('PT Bangun Prima Makmur', 'PT BANGUN PRlMA MAKMUR', true));
        $this->assertFalse(AttendancePhotoAiService::textMatches('PT Bangun Prima Makmur', 'PT BANGUN PRIMA MAKMURAN', true));
        $this->assertTrue(AttendancePhotoAiService::textMatches('PT Bangun Prima Makmur', 'BANGUN PRIMA MAKMUR'));

        $loc = $this->office(['required_text' => 'PT Bangun Prima Makmur']);
        $admin = $this->user(UserRole::Administrator, 'Admin');
        $owner = $this->user(UserRole::Owner, 'Owner Junso');
        $budi = $this->user();
        $siti = $this->user(name: 'Siti');
        $rina = $this->user(name: 'Rina');

        $this->actingAs($budi)->post("/absensi/kontrol/lokasi/{$loc->id}/patokan", ['photo' => UploadedFile::fake()->image('pintu.jpg')])->assertForbidden();
        foreach (range(1, 8) as $i) {
            $this->actingAs($admin)->post("/absensi/kontrol/lokasi/{$loc->id}/patokan", ['photo' => UploadedFile::fake()->image("pintu-{$i}.jpg")])->assertSessionHas('success');
        }
        $this->actingAs($admin)->post("/absensi/kontrol/lokasi/{$loc->id}/patokan", ['photo' => UploadedFile::fake()->image('pintu-9.jpg')])->assertSessionHas('error');
        $this->assertCount(8, $loc->fresh()->referencePaths());
        foreach ([7, 6, 5, 3] as $i) {
            $this->actingAs($admin)->delete("/absensi/kontrol/lokasi/{$loc->id}/patokan/{$i}")->assertSessionHas('success');
        }
        $this->assertCount(4, $loc->fresh()->referencePaths());
        $this->actingAs($admin)->delete("/absensi/kontrol/lokasi/{$loc->id}/patokan/3")->assertSessionHas('success');
        $this->assertCount(3, $loc->fresh()->referencePaths());
        $this->actingAs($owner)->get("/absensi/patokan/{$loc->id}?i=2")->assertOk();
        $this->actingAs($budi)->get("/absensi/patokan/{$loc->id}?i=0")->assertForbidden();

        // Tulisan persis dan foto sama dengan patokan: 100%.
        $this->fakeAi(92, 'PT. BANGUN PRIMA MAKMUR');
        $this->checkIn($budi)->assertOk()
            ->assertJsonPath('record.evidence', ['score' => 100, 'location' => 60, 'text' => 40])
            ->assertJsonPath('record.ai_photo_match', true)
            ->assertJsonPath('record.ai_strict', true)
            ->assertJsonPath('record.ai_status', 'verified');

        // Tulisan persis tetapi foto tidak sama dengan patokan: ditolak dan foto ulang.
        $this->fakeAi(60, 'PT BANGUN PRIMA MAKMUR');
        $other = $this->checkIn($siti)->assertStatus(422)->assertJsonPath('reason', 'foto_ditolak');
        $this->assertStringContainsString('tempatnya tidak sama dengan foto patokan kantor', $other->json('message'));

        // Foto sama tetapi tulisan tidak lengkap: ditolak dengan alasan jelas.
        $this->fakeAi(95, 'BANGUN PRIMA MAKMUR');
        $partial = $this->checkIn($rina)->assertStatus(422)->assertJsonPath('reason', 'foto_ditolak');
        $this->assertStringContainsString('belum terbaca persis', $partial->json('message'));

        // Bila admin memilih simpan dan masuk review, foto itu tersimpan dan menunggu Owner.
        CrmSetting::set('attendance_ai_fail_action', 'review');
        CrmSetting::set('attendance_evidence_min_score', '100');
        $this->checkIn($rina)->assertOk()->assertJsonPath('record.evidence.score', 60)->assertJsonPath('record.review_status', 'pending');
        $this->assertStringContainsString('belum terbaca persis', implode(' ', AttendanceRecord::query()->where('user_id', $rina->id)->sole()->review_reasons));

        $this->actingAs($owner)->get('/absensi?tab=tim')->assertInertia(fn (Assert $p) => $p->has('team.board.0.record.references', 3));
    }

    public function test_depan_ruko_sah_bila_minimal_dua_dari_tiga_tanda_terbaca_persis(): void
    {
        $p = ['LION PARCEL PERMATA KOTA', '08118181828', 'R-9'];
        $this->assertTrue(AttendancePhotoAiService::altMatches($p, 2, 'LION PARCEL PERMATA KOTA | +628118181828', true)['ok']);
        $this->assertTrue(AttendancePhotoAiService::altMatches($p, 2, 'LION PARCEL PERMATA KOTA R.9', true)['ok']);
        $this->assertTrue(AttendancePhotoAiService::altMatches($p, 2, 'PENGIRIMAN PAKET 0811-8181-828 R9', true)['ok']);
        $this->assertFalse(AttendancePhotoAiService::altMatches($p, 2, 'PERMATA KOTA 0811818182 R9', true)['ok']);
        $this->assertFalse(AttendancePhotoAiService::altMatches($p, 2, 'LION PARCEL PERMATA KOT 08118181828', true)['ok']);
        $this->assertFalse(AttendancePhotoAiService::partMatches('R-9', 'R-90 LION'));
        $this->assertFalse(AttendancePhotoAiService::partMatches('08118181828', '08118181829'));

        $admin = $this->user(UserRole::Administrator, 'Admin');
        $loc = $this->office(['required_text' => 'PT Bangun Prima Makmur']);
        $this->actingAs($admin)->post("/absensi/kontrol/lokasi/{$loc->id}", [
            'name' => 'PT Bangun Prima Makmur', 'latitude' => self::LAT, 'longitude' => self::LNG, 'radius_meters' => 100,
            'required_visual_marker' => 'Logo Lion Parcel', 'required_text' => 'PT Bangun Prima Makmur', 'is_active' => true,
            'alt_texts' => [' LION PARCEL PERMATA KOTA ', '08118181828', 'R-9', ''], 'alt_min_parts' => 2,
        ])->assertSessionHas('success');
        $this->assertSame($p, $loc->fresh()->altParts());
        $this->assertSame(2, $loc->fresh()->altMin());

        $budi = $this->user();
        $siti = $this->user(name: 'Siti');
        $rina = $this->user(name: 'Rina');

        // Tanpa tulisan PT, nama ruko dan nomor telepon sudah cukup: nilainya 100% sama seperti tulisan PT.
        $this->fakeAi(90, 'LION PARCEL PERMATA KOTA | +628118181828');
        $this->checkIn($budi)->assertOk()
            ->assertJsonPath('record.evidence', ['score' => 100, 'location' => 60, 'text' => 40])
            ->assertJsonPath('record.ai_status', 'verified')
            ->assertJsonPath('record.ai_marker_used', 'kedua')
            ->assertJsonPath('record.ai_alt_found', ['LION PARCEL PERMATA KOTA' => true, '08118181828' => true, 'R-9' => false]);

        // Hanya satu tanda yang terbaca: ditolak dan pesannya menyebut pilihan depan ruko.
        $this->fakeAi(90, 'PERMATA KOTA R-9');
        $one = $this->checkIn($siti)->assertStatus(422)->assertJsonPath('reason', 'foto_ditolak');
        $this->assertStringContainsString('minimal 2 dari 3 tanda depan ruko', $one->json('message'));
        $this->assertStringContainsString('atau di depan ruko', $one->json('message'));

        // Tulisan PT tetap sah seperti biasa.
        $this->fakeAi(90, 'PT BANGUN PRIMA MAKMUR GENERAL CONTRACTOR');
        $this->checkIn($rina)->assertOk()->assertJsonPath('record.ai_marker_used', 'utama')->assertJsonPath('record.evidence.score', 100);

        // Halaman absen mengirim tanda depan ruko ke kamera.
        $this->actingAs($siti)->get('/absensi')->assertInertia(fn (Assert $pg) => $pg->where('rules.locations.0.alt_texts', $p)->where('rules.locations.0.alt_min', 2));
    }

    public function test_rekap_datang_dan_pulang_per_hari_untuk_story_di_akun_tim(): void
    {
        $owner = $this->user(UserRole::Owner, 'Owner Junso');
        $admin = $this->user(UserRole::Administrator, 'Admin');
        $budi = $this->user();
        $siti = $this->user(name: 'Siti');
        $this->at('16:00:00', '2026-12-10');
        $tz = 'Asia/Jakarta';
        AttendanceRecord::query()->create(['user_id' => $budi->id, 'attendance_date' => '2026-12-08', 'status' => 'on_time', 'late_minutes' => 0, 'review_status' => 'approved',
            'check_in_at' => Carbon::parse('2026-12-08 08:50', $tz)->utc(), 'check_out_at' => Carbon::parse('2026-12-08 17:05', $tz)->utc()]);
        AttendanceRecord::query()->create(['user_id' => $budi->id, 'attendance_date' => '2026-12-09', 'status' => 'late', 'late_minutes' => 25, 'review_status' => 'pending', 'check_in_photo_path' => 'attendance/2026/12/telat.jpg',
            'check_in_at' => Carbon::parse('2026-12-09 09:25', $tz)->utc()]);

        $res = $this->actingAs($owner)->getJson("/absensi/rekap/{$budi->id}?bulan=2026-12")->assertOk()
            ->assertJsonPath('month_label', 'Desember 2026')
            ->assertJsonPath('next', null)
            ->assertJsonPath('summary.present', 2)
            ->assertJsonPath('summary.late', 1)
            ->assertJsonPath('summary.late_minutes', 25)
            ->assertJsonPath('summary.no_checkout', 1)
            ->assertJsonPath('summary.work_minutes', 495);
        $days = collect($res->json('days'))->keyBy('date');
        $this->assertCount(10, $days);
        $this->assertSame(['Selasa', '08.50', '17.05', 495, 'Tepat Waktu'], [$days['2026-12-08']['day'], $days['2026-12-08']['check_in'], $days['2026-12-08']['check_out'], $days['2026-12-08']['work_minutes'], $days['2026-12-08']['label']]);
        $this->assertSame(['Rabu', '09.25', null, 25, true], [$days['2026-12-09']['day'], $days['2026-12-09']['check_in'], $days['2026-12-09']['check_out'], $days['2026-12-09']['late_minutes'], $days['2026-12-09']['review']]);
        // Story foto: hari telat tetap membawa foto datang; foto pulang kosong karena belum pulang.
        $this->assertStringContainsString('/in', (string) $days['2026-12-09']['photo_in']);
        $this->assertNull($days['2026-12-09']['photo_out']);
        $this->assertNull($days['2026-12-08']['photo_in']);
        $this->assertSame('Belum absen', $days['2026-12-10']['label']);
        $this->assertSame('Libur', $days['2026-12-06']['label']);
        // Sebelum absensi pertama dipakai tidak dihitung bolos, jadi tidak merah.
        $this->assertSame('Belum mulai absen', $days['2026-12-07']['label']);
        $this->assertSame('before', $days['2026-12-07']['state']);

        $this->actingAs($admin)->getJson("/absensi/rekap/{$budi->id}?bulan=2026-11")->assertOk()->assertJsonPath('next', '2026-12')->assertJsonCount(30, 'days');
        $this->actingAs($budi)->getJson("/absensi/rekap/{$budi->id}")->assertOk();
        $this->actingAs($siti)->getJson("/absensi/rekap/{$budi->id}")->assertForbidden();
    }

    public function test_setelan_baru_disimpan_administrator(): void
    {
        $admin = $this->user(UserRole::Administrator, 'Admin');
        $settings = [
            'start_time' => '09:00', 'end_time' => '17:00', 'grace_minutes' => 0, 'work_days' => [1, 2, 3, 4, 5, 6],
            'require_gps' => true, 'max_accuracy_m' => 100, 'gray_zone_review' => true, 'allow_field_mode' => true,
            'office_ips' => '', 'require_logo_ai' => true, 'ai_pass_score' => 80, 'ai_review_score' => 50,
            'ai_fail_action' => 'reject', 'anti_spoof' => true, 'checkout_photo' => false, 'notify_enabled' => true,
            'reminder_in' => '08:45', 'recap_time' => '09:05', 'reminder_out' => '17:05', 'photo_retention_days' => 180,
            'late_alert_minutes' => 45, 'late_warning_limit' => 3, 'live_tracking' => false, 'ai_strict' => true, 'photo_match_min' => 90,
        ];
        $this->actingAs($admin)->post('/absensi/kontrol/aturan', $settings)->assertSessionHas('success');
        $s = app(AttendanceSettings::class)->all();
        $this->assertSame(45, $s['late_alert_minutes']);
        $this->assertSame(3, $s['late_warning_limit']);
        $this->assertFalse($s['live_tracking']);
        $this->assertSame(90, $s['photo_match_min']);
    }
}
