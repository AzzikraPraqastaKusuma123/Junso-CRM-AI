<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\AttendanceCheckoutRequest;
use App\Models\AttendanceLocation;
use App\Models\AttendanceProfile;
use App\Models\AttendanceRecord;
use App\Models\CrmSetting;
use App\Models\User;
use App\Services\Attendance\AttendanceInsightService;
use App\Services\Attendance\AttendanceSecurityService;
use App\Services\CrmSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Penutup celah absensi: satu akun satu HP, foto acuan wajah, gerakan acak, lokasi palsu, wajib aplikasi,
 * batas Dinas Luar, absen pulang di luar zona, lupa absen pulang, keluar zona, lokasi mati, dan pola izin.
 */
class AttendanceAntiFraudTest extends TestCase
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

    private function fakeAi(array $extra = [], int $score = 90, string $text = ''): void
    {
        app(CrmSettingsService::class)->update(['ai_provider' => 'gemini', 'ai_api_key' => 'kunci-uji', 'ai_model' => 'gemini-2.5-flash']);
        $this->aiAnswer = array_merge(['logo_detected' => true, 'face_detected' => true, 'spoof_suspected' => false, 'location_match_score' => $score, 'text_read' => $text, 'alasan' => 'Jelas.'], $extra);
        if ($this->aiFaked) {
            return;
        }
        $this->aiFaked = true;
        Http::fake(['generativelanguage.googleapis.com/*' => fn () => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($this->aiAnswer)]]]]],
            'usageMetadata' => ['promptTokenCount' => 300, 'candidatesTokenCount' => 40],
        ])]);
    }

    private function checkIn(User $user, array $extra = [], bool $challenge = true, array $headers = [])
    {
        if ($challenge) {
            $this->actingAs($user)->getJson('/absensi/tantangan');
        }

        return $this->actingAs($user)->post('/absensi/masuk', array_merge([
            'photo' => UploadedFile::fake()->image('absen.jpg', 600, 800),
            'lat' => self::LAT, 'lng' => self::LNG, 'accuracy' => 20, 'source' => 'browser',
        ], $extra), ['Accept' => 'application/json', ...$headers]);
    }

    private function ping(User $user, float $lat, string $source = 'android')
    {
        return $this->actingAs($user)->postJson('/absensi/lokasi-langsung', ['lat' => $lat, 'lng' => self::LNG, 'accuracy' => 20, 'source' => $source, 'mock' => '0']);
    }

    public function test_satu_akun_satu_hp_hp_lain_dicek_owner_dan_bisa_didaftarkan(): void
    {
        $this->office();
        $this->aiOff();
        $budi = $this->user();
        $owner = $this->user(UserRole::Owner, 'Owner Junso');
        $hpBudi = 'hp-budi-1234567890abcdef';
        $hpTeman = 'hp-teman-1234567890abcdef';

        // Absen pertama: HP otomatis terdaftar dan langsung sah.
        $this->checkIn($budi, ['device' => $hpBudi])->assertOk()->assertJsonPath('record.review_status', 'approved');
        $profile = AttendanceProfile::query()->where('user_id', $budi->id)->sole();
        $this->assertSame(AttendanceSecurityService::hashDevice($hpBudi), $profile->device_hash);
        $this->assertNotSame($hpBudi, $profile->device_hash);

        // Hari berikutnya dari HP lain: tersimpan, tapi dicek Owner.
        $this->at('08:30:00', '2026-12-29');
        $res = $this->checkIn($budi, ['device' => $hpTeman])->assertOk()->assertJsonPath('record.review_status', 'pending');
        $record = AttendanceRecord::query()->findOrFail($res->json('record.id'));
        $this->assertStringContainsString('HP lain yang belum terdaftar', implode(' ', $record->review_reasons));
        $this->assertTrue(ActivityEvent::query()->where('target_user_id', $owner->id)->where('action', 'attendance.review.pending')->exists());

        // Karyawan tidak boleh mendaftarkan HP sendiri; Owner boleh.
        $this->actingAs($budi)->post("/absensi/keamanan/absen/{$record->id}", ['action' => 'register_device'])->assertForbidden();
        $this->actingAs($owner)->post("/absensi/keamanan/absen/{$record->id}", ['action' => 'register_device'])->assertSessionHas('success');
        $this->assertSame(AttendanceSecurityService::hashDevice($hpTeman), $profile->fresh()->device_hash);
        $this->assertArrayHasKey('device_registered_at', $record->fresh()->ai_raw_json);

        // Kartu review membawa tanda HP baru.
        $this->actingAs($owner)->get('/absensi?tab=tim')->assertInertia(fn (Assert $pg) => $pg->where('team.can_secure', true));

        // HP baru sah; tanpa kode HP padahal sudah terdaftar dicek Owner.
        $this->at('08:30:00', '2026-12-30');
        $this->checkIn($budi, ['device' => $hpTeman])->assertOk()->assertJsonPath('record.review_status', 'approved');
        $this->at('08:30:00', '2026-12-31');
        $this->checkIn($budi)->assertOk()->assertJsonPath('record.review_status', 'pending')->assertJsonPath('record.device_state', 'missing');

        // Reset HP dari Kontrol oleh Administrator.
        $admin = $this->user(UserRole::Administrator, 'Admin');
        $this->actingAs($admin)->post("/absensi/keamanan/akun/{$budi->id}", ['action' => 'reset_device'])->assertSessionHas('success');
        $this->assertNull($profile->fresh()->device_hash);
    }

    public function test_foto_acuan_wajah_otomatis_dan_wajah_berbeda_masuk_review(): void
    {
        $this->office();
        $budi = $this->user();
        $this->user(UserRole::Owner, 'Owner Junso');

        // Absen kantor pertama yang lolos AI menjadi foto acuan wajah.
        $this->fakeAi(['gesture_done' => true]);
        $this->checkIn($budi)->assertOk()->assertJsonPath('record.review_status', 'approved');
        $face = AttendanceProfile::query()->where('user_id', $budi->id)->value('face_photo_path');
        $this->assertNotNull($face);
        Storage::disk('local')->assertExists($face);

        // Absen berikutnya: AI membandingkan wajah dengan foto acuan.
        $this->at('08:30:00', '2026-12-29');
        $this->fakeAi(['same_person' => false, 'gesture_done' => true]);
        $res = $this->checkIn($budi)->assertOk()->assertJsonPath('record.review_status', 'pending')->assertJsonPath('record.face_same', false);
        $this->assertStringStartsWith('Wajah tidak sama dengan foto acuan', $res->json('record.review_reasons.0'));
        Http::assertSent(fn (ClientRequest $r): bool => str_contains($r->body(), 'same_person') && str_contains($r->body(), 'gesture_done'));

        // Foto acuan wajah hanya untuk pemiliknya dan reviewer.
        $siti = $this->user(name: 'Siti');
        $this->actingAs($siti)->get("/absensi/wajah/{$budi->id}")->assertForbidden();
        $this->actingAs($budi)->get("/absensi/wajah/{$budi->id}")->assertOk();
    }

    public function test_gerakan_acak_wajib_terlihat_dan_tanpa_tantangan_dicek_owner(): void
    {
        $budi = $this->user();
        $siti = $this->user(name: 'Siti');
        $this->user(UserRole::Owner, 'Owner Junso');

        // Tantangan diambil dari server dan berbeda-beda.
        $text = $this->actingAs($budi)->getJson('/absensi/tantangan')->assertOk()->json('text');
        $this->assertContains($text, AttendanceSecurityService::CHALLENGES);
        $this->actingAs($this->user(UserRole::Administrator, 'Admin'))->getJson('/absensi/tantangan')->assertForbidden();

        // Lokasi dengan tulisan wajib: gerakan tidak terlihat ditolak dan wajib foto ulang.
        $this->office(['required_text' => 'PT Bangun Prima Makmur']);
        $this->fakeAi(['gesture_done' => false], 95, 'PT BANGUN PRIMA MAKMUR');
        $fail = $this->checkIn($budi)->assertStatus(422)->assertJsonPath('reason', 'foto_ditolak');
        $this->assertStringContainsString('gerakan', $fail->json('message'));

        $this->fakeAi(['gesture_done' => true], 95, 'PT BANGUN PRIMA MAKMUR');
        $this->checkIn($budi)->assertOk()->assertJsonPath('record.review_status', 'approved')->assertJsonPath('record.gesture_done', true);

        // Tanpa mengambil tantangan: tersimpan tapi dicek Owner.
        $res = $this->checkIn($siti, challenge: false)->assertOk()->assertJsonPath('record.review_status', 'pending');
        $this->assertStringContainsString('tanpa tantangan gerakan', implode(' ', $res->json('record.review_reasons')));
    }

    public function test_lokasi_palsu_ditolak_owner_dikabari_dan_wajib_aplikasi(): void
    {
        $this->office();
        $this->aiOff();
        $budi = $this->user();
        $owner = $this->user(UserRole::Owner, 'Owner Junso');

        $this->checkIn($budi, ['mock' => '1', 'source' => 'android'])->assertStatus(422)->assertJsonPath('reason', 'lokasi_palsu');
        $this->assertSame(0, AttendanceRecord::query()->count());
        $this->assertTrue(ActivityEvent::query()->where('target_user_id', $owner->id)->where('action', 'attendance.mock.rejected')->exists());

        CrmSetting::set('attendance_require_app', '1');
        $this->checkIn($budi)->assertStatus(422)->assertJsonPath('reason', 'wajib_aplikasi');
        $this->checkIn($budi, headers: ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14) JunsoNotAndroid/1.3.7'])->assertOk();
    }

    public function test_batas_dinas_luar_per_bulan(): void
    {
        $this->office();
        $this->aiOff();
        $budi = $this->user();
        CrmSetting::set('attendance_field_monthly_limit', '1');
        $far = ['lat' => self::LAT + 0.05, 'mode' => 'field', 'reason' => 'Ambil stok di gudang Bekasi'];

        $this->checkIn($budi, $far)->assertOk()->assertJsonPath('record.mode', 'field');
        $this->at('08:30:00', '2026-12-29');
        $this->checkIn($budi, $far)->assertStatus(422)->assertJsonPath('reason', 'batas_dinas');
    }

    public function test_absen_pulang_di_luar_zona_tetap_tersimpan_dan_owner_dapat_notifikasi(): void
    {
        $this->office();
        $this->aiOff();
        $budi = $this->user();
        $owner = $this->user(UserRole::Owner, 'Owner Junso');
        $this->checkIn($budi)->assertOk();

        $this->at('17:05:00');
        $res = $this->actingAs($budi)->post('/absensi/pulang', ['lat' => self::LAT + 0.02, 'lng' => self::LNG, 'accuracy' => 15, 'photo' => UploadedFile::fake()->image('pulang.jpg', 600, 800)], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('record.checkout_zone', 'out');
        $this->assertStringContainsString('Owner sudah diberi tahu', $res->json('message'));
        $note = ActivityEvent::query()->where('target_user_id', $owner->id)->where('action', 'attendance.checkout.outside')->sole();
        $this->assertStringContainsString('di luar zona kantor', $note->message);
        $this->assertSame('Absensi', $note->module);
    }

    public function test_lupa_absen_pulang_diajukan_dan_disetujui_owner(): void
    {
        $this->office();
        $this->aiOff();
        $budi = $this->user();
        $owner = $this->user(UserRole::Owner, 'Owner Junso');
        $admin = $this->user(UserRole::Administrator, 'Admin');
        $this->checkIn($budi)->assertOk();
        $record = AttendanceRecord::query()->sole();

        // Besoknya muncul kartu lupa absen pulang.
        $this->at('08:00:00', '2026-12-29');
        $this->actingAs($budi)->get('/absensi')->assertInertia(fn (Assert $pg) => $pg->where('me.checkout_fixes.0.record_id', $record->id)->where('me.checkout_fixes.0.check_in', '08:30'));

        $this->actingAs($budi)->post('/absensi/jam-pulang', ['record_id' => $record->id, 'check_out' => '08:00', 'reason' => 'HP mati saat pulang'])->assertSessionHas('error');
        $this->actingAs($budi)->post('/absensi/jam-pulang', ['record_id' => $record->id, 'check_out' => '17:10', 'reason' => 'HP mati saat pulang'])->assertSessionHas('success');
        $this->actingAs($budi)->post('/absensi/jam-pulang', ['record_id' => $record->id, 'check_out' => '17:10', 'reason' => 'HP mati saat pulang'])->assertSessionHas('error');
        $req = AttendanceCheckoutRequest::query()->sole();
        $this->assertTrue(ActivityEvent::query()->where('target_user_id', $owner->id)->where('action', 'attendance.checkout-fix.pending')->exists());
        $this->actingAs($owner)->get('/absensi?tab=tim')->assertInertia(fn (Assert $pg) => $pg->where('team.checkout_fixes.0.id', $req->id)->where('team.checkout_fixes.0.check_out', '17.10'));

        // Hanya Owner yang memutuskan.
        $this->actingAs($admin)->post("/absensi/jam-pulang/{$req->id}/putuskan", ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($owner)->post("/absensi/jam-pulang/{$req->id}/putuskan", ['decision' => 'approve'])->assertSessionHas('success');
        $record->refresh();
        $this->assertSame('17.10', $record->check_out_at->copy()->setTimezone('Asia/Jakarta')->format('H.i'));
        $this->assertSame(10, $record->overtime_minutes);
        $this->assertSame(520, $record->work_minutes);
        $this->assertTrue(ActivityEvent::query()->where('target_user_id', $budi->id)->where('action', 'attendance.checkout-fix.decided')->exists());

        // Lebih dari 3 hari tidak bisa diajukan.
        $old = AttendanceRecord::query()->create(['user_id' => $budi->id, 'attendance_date' => '2026-12-22', 'status' => 'on_time', 'late_minutes' => 0, 'review_status' => 'approved',
            'check_in_at' => Carbon::parse('2026-12-22 08:40', 'Asia/Jakarta')->utc()]);
        $this->actingAs($budi)->post('/absensi/jam-pulang', ['record_id' => $old->id, 'check_out' => '17:00', 'reason' => 'Lupa absen pulang'])->assertSessionHas('error');
    }

    public function test_keluar_zona_lama_dan_lokasi_mati_mengabari_owner_dan_terhitung(): void
    {
        $this->office();
        $this->aiOff();
        $budi = $this->user();
        $siti = $this->user(name: 'Siti');
        $owner = $this->user(UserRole::Owner, 'Owner Junso');
        $security = app(AttendanceSecurityService::class);
        $this->checkIn($budi)->assertOk();
        $this->checkIn($siti)->assertOk();

        // Budi keluar zona sejak 09.00; Siti mengirim lokasi lalu HP-nya mati.
        $this->at('09:00:00');
        $this->ping($budi, self::LAT + 0.01)->assertOk();
        $this->ping($siti, self::LAT)->assertOk();
        $this->at('09:00:30');
        $this->ping($budi, self::LAT + 0.01)->assertOk()->assertJsonPath('zone', 'out');

        $this->at('09:01:00');
        $security->monitorLive(Carbon::now('Asia/Jakarta'));
        $this->assertSame(1, AttendanceRecord::query()->where('user_id', $budi->id)->value('out_zone_minutes'));
        $this->assertFalse(ActivityEvent::query()->where('action', 'attendance.live.out-zone')->exists());

        // HP Budi tetap mengirim titik tiap menit di luar zona.
        $this->at('09:30:10');
        $this->ping($budi, self::LAT + 0.01)->assertOk();
        $this->at('09:31:00');
        $done = $security->monitorLive(Carbon::now('Asia/Jakarta'));
        $this->assertSame(1, $done['out_alerts']);
        $alert = ActivityEvent::query()->where('target_user_id', $owner->id)->where('action', 'attendance.live.out-zone')->sole();
        $this->assertStringContainsString('Budi sudah 30 menit di luar zona kantor sejak 09.00', $alert->message);
        $this->assertSame(1, $done['gps_alerts']);
        $this->assertStringContainsString('Lokasi Siti tidak terkirim sejak 09.00', ActivityEvent::query()->where('target_user_id', $owner->id)->where('action', 'attendance.live.gps-off')->sole()->message);
        $this->assertTrue(ActivityEvent::query()->where('target_user_id', $siti->id)->where('action', 'attendance.live.gps-off-self')->exists());
        $this->assertGreaterThan(0, AttendanceRecord::query()->where('user_id', $siti->id)->value('gps_off_minutes'));

        // Menit yang sama tidak dihitung dua kali dan kabar tidak berulang.
        $again = $security->monitorLive(Carbon::now('Asia/Jakarta'));
        $this->assertSame(['out_alerts' => 0, 'gps_alerts' => 0], $again);

        // Story menampilkan total menit di luar zona.
        $story = $this->actingAs($owner)->getJson("/absensi/story/{$budi->id}?tanggal=2026-12-28")->assertOk();
        $this->assertStringContainsString('Total di luar zona kantor', implode(' ', array_column($story->json('events'), 'title')));
    }

    public function test_tanda_depan_ruko_tanpa_tulisan_utama_tetap_dicek(): void
    {
        $this->office(['required_text' => null, 'alt_texts' => ['LION PARCEL PERMATA KOTA', '08118181828', 'R-9'], 'alt_min_parts' => 2]);
        $budi = $this->user();
        $this->fakeAi(['gesture_done' => true], 95, 'LION PARCEL PERMATA KOTA R-9');
        $this->checkIn($budi)->assertOk()->assertJsonPath('record.review_status', 'approved')
            ->assertJsonPath('record.ai_text_match', true)->assertJsonPath('record.evidence.score', 100);
    }

    public function test_pola_izin_menempel_libur_masuk_anomali(): void
    {
        $budi = $this->user();
        foreach (['2026-12-21' => 'sick', '2026-12-26' => 'excused', '2026-12-23' => 'sick'] as $date => $status) {
            AttendanceRecord::query()->create(['user_id' => $budi->id, 'attendance_date' => $date, 'status' => $status, 'late_minutes' => 0, 'review_status' => 'approved']);
        }
        $insight = app(AttendanceInsightService::class);
        $row = $insight->monthStats(Carbon::parse('2026-12-01', 'Asia/Jakarta'), [$budi])[0];
        $this->assertSame(2, $row['leave_pattern']);
        $this->assertStringContainsString('Budi 2 kali izin atau sakit di hari yang menempel libur', implode(' ', $insight->patterns(Carbon::parse('2026-12-01', 'Asia/Jakarta'))['anomalies']));
    }
}
