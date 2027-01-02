<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\AttendanceHoliday;
use App\Models\AttendanceLocation;
use App\Models\AttendanceRecord;
use App\Models\AttendanceRequest;
use App\Models\CrmSetting;
use App\Models\RecordHistory;
use App\Models\User;
use App\Services\Attendance\AttendancePhotoAiService;
use App\Services\Attendance\AttendanceService;
use App\Services\Attendance\AttendanceSettings;
use App\Services\CrmSettingsService;
use App\Services\DataRetentionService;
use App\Services\RecordHistoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Absensi: jam server WIB, zona GPS, foto AI, pengajuan, review, kontrol Administrator, dan pengingat. */
class AttendanceTest extends TestCase
{
    use RefreshDatabase;

    /** Titik kantor uji. 0,0009 derajat lintang sekitar 100 m. */
    private const LAT = -6.2;

    private const LNG = 106.8;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['inertia.testing.ensure_pages_exist' => false]);
        // Senin 28 Desember 2026.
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
            'name' => 'Kantor Junso', 'latitude' => self::LAT, 'longitude' => self::LNG, 'radius_meters' => 100,
            'required_visual_marker' => 'Logo Lion Parcel', 'is_active' => true,
        ], $extra));
    }

    private function aiOff(): void
    {
        CrmSetting::set('attendance_require_logo_ai', '0');
    }

    /** Jawaban AI uji yang bisa diganti di tengah tes. */
    private array $aiAnswer = [];

    private bool $aiFaked = false;

    private function fakeAi(int $score, bool $logo = true, bool $face = true, bool $spoof = false, string $text = ''): void
    {
        app(CrmSettingsService::class)->update(['ai_provider' => 'gemini', 'ai_api_key' => 'kunci-uji', 'ai_model' => 'gemini-2.5-flash']);
        $this->aiAnswer = ['logo_detected' => $logo, 'face_detected' => $face, 'spoof_suspected' => $spoof, 'location_match_score' => $score, 'text_read' => $text, 'alasan' => 'Logo terlihat di belakang.'];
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

    public function test_jam_server_tepat_0900_tepat_waktu_dan_0900_01_terlambat_satu_menit(): void
    {
        $this->office();
        $this->aiOff();
        $budi = $this->user();
        $siti = $this->user(name: 'Siti');

        $this->at('09:00:00');
        $this->checkIn($budi)->assertOk()->assertJsonPath('record.status', 'on_time')->assertJsonPath('record.check_in', '09.00.00');

        $this->at('09:00:01');
        $this->checkIn($siti)->assertOk()->assertJsonPath('record.status', 'late')->assertJsonPath('record.late_minutes', 1)
            ->assertJsonFragment(['message' => 'Absen masuk tersimpan pukul 09.00.01 WIB. Terlambat 1 menit.']);

        // Absen kedua di hari yang sama ditolak.
        $this->checkIn($siti)->assertStatus(422)->assertJsonPath('reason', 'sudah_absen');

        // Toleransi dan jam khusus per karyawan.
        $this->at('09:14:00', '2026-12-29');
        CrmSetting::set('attendance_grace_minutes', '15');
        $this->checkIn($budi)->assertOk()->assertJsonPath('record.status', 'on_time');
        app(AttendanceSettings::class)->saveOverride($siti->id, null, '08:00', '16:00');
        $this->checkIn($siti)->assertOk()->assertJsonPath('record.status', 'late')->assertJsonPath('record.late_minutes', 74);
    }

    public function test_zona_gps_luar_zona_ditolak_tepi_zona_dan_lokasi_palsu_masuk_review(): void
    {
        $this->office();
        $this->aiOff();
        $budi = $this->user();

        // 320 m di luar kantor.
        $this->checkIn($budi, ['lat' => self::LAT + 0.00288])->assertStatus(422)->assertJsonPath('reason', 'luar_zona')
            ->assertJsonPath('context.distance', 320);
        // GPS tidak akurat.
        $this->checkIn($budi, ['accuracy' => 180])->assertStatus(422)->assertJsonPath('reason', 'akurasi');
        // GPS mati.
        $this->checkIn($budi, ['lat' => null, 'lng' => null, 'accuracy' => null])->assertStatus(422)->assertJsonPath('reason', 'gps');
        $this->assertSame(0, AttendanceRecord::query()->count());

        // 111 m dengan akurasi 30 m: tepi zona, tersimpan dan menunggu review.
        $this->checkIn($budi, ['lat' => self::LAT + 0.001, 'accuracy' => 30])->assertOk()
            ->assertJsonPath('record.zone', 'gray')->assertJsonPath('record.review_status', 'pending');

        $siti = $this->user(name: 'Siti');
        // Bawaan: lokasi palsu langsung ditolak. Bila diatur Simpan dan review, tersimpan dan dicek Owner.
        $this->checkIn($siti, ['mock' => '1', 'source' => 'android'])->assertStatus(422)->assertJsonPath('reason', 'lokasi_palsu');
        CrmSetting::set('attendance_mock_action', 'review');
        $this->checkIn($siti, ['mock' => '1', 'source' => 'android'])->assertOk()
            ->assertJsonPath('record.review_status', 'pending')->assertJsonPath('record.mock', true);
        $this->assertStringContainsString('lokasi palsu', implode(' ', AttendanceRecord::query()->where('user_id', $siti->id)->sole()->review_reasons));

        // Dinas luar wajib alasan dan masuk review.
        $andi = $this->user(name: 'Andi');
        $this->checkIn($andi, ['lat' => self::LAT + 0.05, 'mode' => 'field'])->assertStatus(422);
        $this->checkIn($andi, ['lat' => self::LAT + 0.05, 'mode' => 'field', 'reason' => 'Ambil stok di gudang Bekasi'])->assertOk()
            ->assertJsonPath('record.mode', 'field')->assertJsonPath('record.review_status', 'pending');

        // Wi-Fi kantor dicatat bila diatur.
        CrmSetting::set('attendance_office_ips', '127.0.0.1');
        $dewi = $this->user(name: 'Dewi');
        $this->checkIn($dewi)->assertOk()->assertJsonPath('record.office_network', true);
    }

    public function test_foto_ai_tiga_tingkat_dan_cadangan_saat_ai_mati(): void
    {
        $this->office();
        $budi = $this->user();

        // Ditolak: tanpa logo, foto dihapus dan karyawan diminta foto ulang.
        $this->fakeAi(30, logo: false);
        $this->checkIn($budi)->assertStatus(422)->assertJsonPath('reason', 'foto_ditolak')->assertJsonPath('context.attempts', 1);
        $this->assertSame(0, AttendanceRecord::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('attendance/2026'));

        // Lolos: skor 90.
        $this->fakeAi(90);
        $this->checkIn($budi)->assertOk()->assertJsonPath('record.ai_status', 'verified')->assertJsonPath('record.review_status', 'approved')
            ->assertJsonPath('record.failed_attempts', 1);
        $record = AttendanceRecord::query()->sole();
        Storage::disk('local')->assertExists($record->check_in_photo_path);

        // Perlu review: skor 65.
        $siti = $this->user(name: 'Siti');
        $this->fakeAi(65);
        $this->checkIn($siti)->assertOk()->assertJsonPath('record.ai_status', 'needs_review')->assertJsonPath('record.review_status', 'pending');

        // Mode catat ke review: foto yang ditolak tetap tersimpan sebagai review.
        CrmSetting::set('attendance_ai_fail_action', 'review');
        $andi = $this->user(name: 'Andi');
        $this->fakeAi(80, spoof: true);
        $this->checkIn($andi)->assertOk()->assertJsonPath('record.ai_status', 'rejected')->assertJsonPath('record.review_status', 'pending');

        // AI mati: absen tetap tersimpan dan menunggu dicek manual.
        app(CrmSettingsService::class)->update(['ai_provider' => 'local', 'ai_api_key' => '']);
        $dewi = $this->user(name: 'Dewi');
        $this->checkIn($dewi)->assertOk()->assertJsonPath('record.ai_status', 'manual_fallback')->assertJsonPath('record.review_status', 'pending');
    }

    public function test_skor_bukti_lokasi_60_dan_tulisan_pt_bangun_prima_makmur_100(): void
    {
        $this->office(['name' => 'PT Bangun Prima Makmur', 'required_text' => 'PT Bangun Prima Makmur']);

        // Pencocokan tulisan: huruf besar kecil, titik, awalan PT, dan salah baca satu huruf diterima.
        $this->assertTrue(AttendancePhotoAiService::textMatches('PT Bangun Prima Makmur', 'PT. BANGUN PRIMA MAKMUR General Contractor'));
        $this->assertTrue(AttendancePhotoAiService::textMatches('PT Bangun Prima Makmur', 'Kantor Bangun Prima Makmur Lt 2'));
        $this->assertTrue(AttendancePhotoAiService::textMatches('PT Bangun Prima Makmur', 'BANGUN PRIMA MAKMVR'));
        $this->assertFalse(AttendancePhotoAiService::textMatches('PT Bangun Prima Makmur', 'PT Bangun Jaya Abadi'));
        $this->assertFalse(AttendancePhotoAiService::textMatches('PT Bangun Prima Makmur', 'SEDANG KE TOILET MOHON MENUNGGU'));
        $this->assertFalse(AttendancePhotoAiService::textMatches('PT Bangun Prima Makmur', ''));

        // Di dalam radius, wajah terlihat, dan tulisan terbaca: 100%, terverifikasi tanpa dicek.
        $budi = $this->user();
        $this->fakeAi(90, logo: false, text: 'PT. BANGUN PRIMA MAKMUR General Contractor');
        $this->checkIn($budi)->assertOk()
            ->assertJsonPath('record.evidence', ['score' => 100, 'location' => 60, 'text' => 40])
            ->assertJsonPath('record.ai_status', 'verified')->assertJsonPath('record.review_status', 'approved')
            ->assertJsonPath('record.ai_text_match', true)
            ->assertJsonPath('record.point', ['lat' => self::LAT, 'lng' => self::LNG])
            ->assertJsonPath('record.office', ['name' => 'PT Bangun Prima Makmur', 'lat' => self::LAT, 'lng' => self::LNG, 'radius' => 100])
            ->assertJsonFragment(['message' => 'Absen masuk tersimpan pukul 08.30.00 WIB. Tepat waktu. Skor bukti 100%: lokasi dan tulisan kantor sesuai.']);

        // Tulisan tidak terbaca: foto ditolak dan wajib foto ulang, paling banyak 3 kali.
        $siti = $this->user(name: 'Siti');
        $this->fakeAi(90, logo: true, text: 'SEDANG KE TOILET MOHON MENUNGGU');
        $first = $this->checkIn($siti)->assertStatus(422)->assertJsonPath('reason', 'foto_ditolak')->assertJsonPath('context.attempts', 1);
        $this->assertStringContainsString('tulisan "PT Bangun Prima Makmur" belum terbaca persis', $first->json('message'));
        $this->assertStringContainsString('Sisa 2 kali foto ulang', $first->json('message'));
        $this->checkIn($siti)->assertStatus(422)->assertJsonPath('context.attempts', 2);
        $third = $this->checkIn($siti)->assertStatus(422)->assertJsonPath('context.attempts', 3);
        $this->assertStringContainsString('Foto berikutnya langsung dikirim ke Owner', $third->json('message'));
        $this->assertSame(0, AttendanceRecord::query()->where('user_id', $siti->id)->count());
        // Foto keempat disimpan dan diputuskan Owner.
        $this->checkIn($siti)->assertOk()->assertJsonPath('record.review_status', 'pending')->assertJsonPath('record.failed_attempts', 3)
            ->assertJsonPath('record.evidence', ['score' => 60, 'location' => 60, 'text' => 0]);
        $this->assertStringContainsString('Foto sudah ditolak AI 3 kali, jadi dicek Owner',
            implode(' ', AttendanceRecord::query()->where('user_id', $siti->id)->sole()->review_reasons));

        // Wajah wajib: tulisan terbaca tetapi wajah tidak terlihat tetap ditolak.
        $yudi = $this->user(name: 'Yudi');
        $this->fakeAi(90, face: false, text: 'PT Bangun Prima Makmur');
        $noFace = $this->checkIn($yudi)->assertStatus(422)->assertJsonPath('reason', 'foto_ditolak');
        $this->assertStringContainsString('wajah tidak terlihat', $noFace->json('message'));

        // AI belum diatur: absen tersimpan, tetapi Owner yang memeriksa wajah dan tulisan.
        app(CrmSettingsService::class)->update(['ai_provider' => 'local', 'ai_api_key' => '']);
        $andi = $this->user(name: 'Andi');
        $this->checkIn($andi)->assertOk()->assertJsonPath('record.evidence.score', 60)
            ->assertJsonPath('record.ai_status', 'manual_fallback')->assertJsonPath('record.review_status', 'pending');
        $this->assertStringContainsString('Foto belum dicek AI',
            implode(' ', AttendanceRecord::query()->where('user_id', $andi->id)->sole()->review_reasons));

        // Di tepi zona dan tulisan terbaca: 30 + 40 = 70, dicek karena di tepi zona.
        $dewi = $this->user(name: 'Dewi');
        $this->fakeAi(90, text: 'PT Bangun Prima Makmur');
        $this->checkIn($dewi, ['lat' => self::LAT + 0.001, 'accuracy' => 30])->assertOk()
            ->assertJsonPath('record.evidence', ['score' => 70, 'location' => 30, 'text' => 40])
            ->assertJsonPath('record.review_status', 'pending');

        // Foto dari layar ditolak walau tulisannya terbaca.
        $rina = $this->user(name: 'Rina');
        $this->fakeAi(90, spoof: true, text: 'PT Bangun Prima Makmur');
        $spoof = $this->checkIn($rina)->assertStatus(422)->assertJsonPath('reason', 'foto_ditolak');
        $this->assertStringContainsString('foto curiga diambil dari layar HP atau kertas', $spoof->json('message'));

        // Admin memilih simpan dan masuk review: tanpa tulisan tidak ditolak, tetapi tidak sah sebelum dicek Owner.
        CrmSetting::set('attendance_ai_fail_action', 'review');
        CrmSetting::set('attendance_evidence_min_score', '100');
        $tono = $this->user(name: 'Tono');
        $this->fakeAi(90, text: '');
        $this->checkIn($tono)->assertOk()->assertJsonPath('record.review_status', 'pending');
        $this->assertStringContainsString('Skor bukti 60%, di bawah batas sah 100%. Tulisan "PT Bangun Prima Makmur" belum terbaca',
            implode(' ', AttendanceRecord::query()->where('user_id', $tono->id)->sole()->review_reasons));
        CrmSetting::set('attendance_ai_fail_action', 'reject');
        CrmSetting::set('attendance_evidence_min_score', '60');

        // Wajah wajib tidak bisa dimatikan dari setelan.
        CrmSetting::set('attendance_require_face', '0');

        // Karyawan melihat kantor tujuan, tulisan wajib, dan skor buktinya di halaman.
        $this->actingAs($budi)->get('/absensi')->assertInertia(fn ($page) => $page
            ->where('rules.evidence_min_score', 60)
            ->where('rules.require_face', true)
            ->where('rules.locations.0.name', 'PT Bangun Prima Makmur')
            ->where('rules.locations.0.text', 'PT Bangun Prima Makmur')
            ->where('me.today.evidence.score', 100));

        // Admin menyimpan tulisan wajib dan aturan skor dari Kontrol.
        $admin = $this->user(UserRole::Administrator, 'Admin');
        $loc = AttendanceLocation::query()->sole();
        $this->actingAs($admin)->post('/absensi/kontrol/lokasi/'.$loc->id, [
            'name' => 'PT Bangun Prima Makmur', 'latitude' => self::LAT, 'longitude' => self::LNG, 'radius_meters' => 250,
            'required_visual_marker' => 'Logo Lion Parcel', 'required_text' => 'PT Bangun Prima Makmur', 'is_active' => true,
        ])->assertSessionHasNoErrors();
        $this->assertSame(250, $loc->fresh()->radius_meters);
    }

    public function test_absen_pulang_menghitung_jam_kerja_pulang_awal_dan_lembur(): void
    {
        $this->office();
        $this->aiOff();
        $budi = $this->user();
        $siti = $this->user(name: 'Siti');

        $this->actingAs($budi)->post('/absensi/pulang', [], ['Accept' => 'application/json'])->assertStatus(422);
        $this->at('08:50:00');
        $this->checkIn($budi)->assertOk();
        $this->checkIn($siti)->assertOk();

        $this->at('16:30:00');
        $this->actingAs($budi)->post('/absensi/pulang', ['lat' => self::LAT, 'lng' => self::LNG, 'photo' => UploadedFile::fake()->image('pulang.jpg', 600, 800)], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('record.early_leave_minutes', 30)->assertJsonPath('record.work_minutes', 460);
        $this->assertSame(0, AttendanceRecord::query()->where('user_id', $budi->id)->sole()->check_out_distance_m);
        $this->at('18:00:00');
        $this->actingAs($siti)->post('/absensi/pulang', ['photo' => UploadedFile::fake()->image('pulang.jpg', 600, 800)], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('record.overtime_minutes', 60);
        $this->actingAs($siti)->post('/absensi/pulang', ['photo' => UploadedFile::fake()->image('pulang.jpg', 600, 800)], ['Accept' => 'application/json'])->assertStatus(422);

        // Foto pulang wajib di jam berapa pun, walau setelan lama dimatikan.
        CrmSetting::set('attendance_checkout_photo', '0');
        $this->at('08:00:00', '2026-12-29');
        $this->checkIn($budi)->assertOk();
        $this->actingAs($budi)->post('/absensi/pulang', [], ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_pengajuan_izin_hanya_diputuskan_owner_dan_sakit_wajib_surat(): void
    {
        $this->office();
        $this->aiOff();
        $budi = $this->user();
        $siti = $this->user(name: 'Siti');
        $owner = $this->user(UserRole::Owner, 'Owner Junso');
        $admin = $this->user(UserRole::Administrator, 'Admin Junso');

        // Sakit tanpa surat sakit ditolak.
        $this->actingAs($budi)->post('/absensi/pengajuan', [
            'type' => 'sick', 'start_date' => '2026-12-29', 'end_date' => '2027-01-03', 'reason' => 'Demam tinggi',
        ])->assertSessionHasErrors('attachment');
        $this->assertSame(0, AttendanceRequest::query()->count());

        $this->actingAs($budi)->post('/absensi/pengajuan', [
            'type' => 'sick', 'start_date' => '2026-12-29', 'end_date' => '2027-01-03', 'reason' => 'Demam tinggi',
            'attachment' => UploadedFile::fake()->image('surat.jpg'),
        ])->assertSessionHas('success');
        $req = AttendanceRequest::query()->sole();
        $this->assertTrue(ActivityEvent::query()->where('target_user_id', $owner->id)->where('action', 'attendance.request.pending')->exists());
        // Kabar pengajuan hanya ke Owner.
        $this->assertFalse(ActivityEvent::query()->where('target_user_id', $admin->id)->where('action', 'attendance.request.pending')->exists());

        // Pengajuan bertabrakan ditolak.
        $this->actingAs($budi)->post('/absensi/pengajuan', ['type' => 'excused', 'start_date' => '2026-12-30', 'end_date' => '2026-12-30', 'reason' => 'Urusan keluarga'])
            ->assertSessionHas('error');

        $this->actingAs($siti)->post("/absensi/pengajuan/{$req->id}/putuskan", ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($siti)->get("/absensi/lampiran/{$req->id}")->assertForbidden();
        $this->actingAs($owner)->get("/absensi/lampiran/{$req->id}")->assertOk();

        // 29 Des sampai 3 Jan: Minggu 3 Jan bukan hari kerja dan 1 Jan libur, jadi 4 hari.
        AttendanceHoliday::query()->create(['holiday_date' => '2027-01-01', 'name' => 'Tahun Baru']);
        $this->actingAs($owner)->post("/absensi/pengajuan/{$req->id}/putuskan", ['decision' => 'approve'])->assertSessionHas('success');
        $this->assertSame(4, AttendanceRecord::query()->where('user_id', $budi->id)->where('status', 'sick')->count());
        $this->assertTrue(ActivityEvent::query()->where('target_user_id', $budi->id)->where('action', 'attendance.request.decided')->exists());

        // Hari sakit yang disetujui: tidak perlu absen.
        $this->at('08:30:00', '2026-12-29');
        $this->checkIn($budi)->assertStatus(422);

        // Staf HR dengan izin review dan Administrator tidak bisa memutuskan, hanya Owner.
        $siti->grantPermission(Permission::AttendanceReview);
        $this->actingAs($budi)->post('/absensi/pengajuan', ['type' => 'leave', 'start_date' => '2027-01-11', 'end_date' => '2027-01-11', 'reason' => 'Cuti tahunan'])->assertSessionHas('success');
        $next = AttendanceRequest::query()->where('type', 'leave')->sole();
        $this->actingAs($siti->fresh())->post("/absensi/pengajuan/{$next->id}/putuskan", ['decision' => 'reject', 'note' => 'Sedang ramai'])->assertForbidden();
        $this->actingAs($admin)->post("/absensi/pengajuan/{$next->id}/putuskan", ['decision' => 'reject', 'note' => 'Sedang ramai'])->assertForbidden();
        $this->assertSame('pending', $next->fresh()->status);
        $this->actingAs($owner)->post("/absensi/pengajuan/{$next->id}/putuskan", ['decision' => 'reject', 'note' => 'Sedang ramai'])->assertSessionHas('success');
        $this->assertSame('rejected', $next->fresh()->status);
    }

    public function test_review_foto_dan_hak_lihat_foto(): void
    {
        $this->office();
        $this->aiOff();
        $budi = $this->user();
        $siti = $this->user(name: 'Siti');
        $owner = $this->user(UserRole::Owner, 'Owner Junso');

        $this->checkIn($budi, ['lat' => self::LAT + 0.001, 'accuracy' => 30])->assertOk();
        $record = AttendanceRecord::query()->sole();
        $this->assertTrue(ActivityEvent::query()->where('target_user_id', $owner->id)->where('action', 'attendance.review.pending')->exists());

        $this->actingAs($budi)->get("/absensi/foto/{$record->id}/in")->assertOk();
        $this->actingAs($siti)->get("/absensi/foto/{$record->id}/in")->assertForbidden();
        $this->actingAs($owner)->get("/absensi/foto/{$record->id}/in")->assertOk();

        $this->actingAs($siti)->post("/absensi/review/{$record->id}", ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($owner)->post("/absensi/review/{$record->id}", ['decision' => 'reject'])->assertSessionHas('error');
        $this->actingAs($owner)->post("/absensi/review/{$record->id}", ['decision' => 'reject', 'note' => 'Bukan di kantor'])->assertSessionHas('success');
        $this->assertSame('absent', $record->fresh()->status);
        $this->assertSame('rejected', $record->fresh()->review_status);
        $this->actingAs($owner)->post("/absensi/review/{$record->id}", ['decision' => 'approve'])->assertSessionHas('error');
    }

    public function test_kontrol_hanya_administrator_atau_izin_kelola_dan_koreksi_tercatat(): void
    {
        $admin = $this->user(UserRole::Administrator, 'Admin');
        $owner = $this->user(UserRole::Owner, 'Owner Junso');
        $budi = $this->user();
        $hr = $this->user(name: 'HR Junso');

        $location = ['name' => 'Kantor Junso', 'latitude' => self::LAT, 'longitude' => self::LNG, 'radius_meters' => 100, 'required_visual_marker' => 'Logo Lion Parcel', 'is_active' => true];
        $this->actingAs($owner)->post('/absensi/kontrol/lokasi', $location)->assertForbidden();
        $this->actingAs($budi)->post('/absensi/kontrol/lokasi', $location)->assertForbidden();
        $this->actingAs($admin)->post('/absensi/kontrol/lokasi', [...$location, 'reference_photo' => UploadedFile::fake()->image('plang.jpg')])->assertSessionHas('success');
        $loc = AttendanceLocation::query()->sole();
        Storage::disk('local')->assertExists($loc->reference_photo_path);

        $hr->grantPermission(Permission::AttendanceManage);
        $this->actingAs($hr->fresh())->post('/absensi/kontrol/libur', ['holiday_date' => '2026-12-31', 'name' => 'Libur toko'])->assertSessionHas('success');

        $settings = [
            'start_time' => '08:30', 'end_time' => '17:30', 'grace_minutes' => 5, 'work_days' => [1, 2, 3, 4, 5],
            'require_gps' => true, 'max_accuracy_m' => 80, 'gray_zone_review' => true, 'allow_field_mode' => false,
            'office_ips' => '203.0.113.7, 198.51.100.0/24', 'require_logo_ai' => true, 'ai_pass_score' => 85, 'ai_review_score' => 55,
            'ai_fail_action' => 'review', 'anti_spoof' => true, 'checkout_photo' => false, 'notify_enabled' => true,
            'reminder_in' => '08:15', 'recap_time' => '08:35', 'reminder_out' => '17:35', 'photo_retention_days' => 90,
        ];
        $this->actingAs($admin)->post('/absensi/kontrol/aturan', [...$settings, 'ai_review_score' => 90])->assertSessionHasErrors('ai_review_score');
        $this->actingAs($admin)->post('/absensi/kontrol/aturan', [...$settings, 'office_ips' => 'bukan-ip'])->assertSessionHas('error');
        $this->actingAs($admin)->post('/absensi/kontrol/aturan', $settings)->assertSessionHas('success');
        $s = app(AttendanceSettings::class)->all();
        $this->assertSame('08:30', $s['start_time']);
        $this->assertSame([1, 2, 3, 4, 5], $s['work_days']);
        $this->assertSame(['203.0.113.7', '198.51.100.0/24'], $s['office_ips']);
        $this->assertSame(90, $s['photo_retention_days']);

        // Owner dibebaskan dari absen secara bawaan, bisa diwajibkan.
        $service = app(AttendanceService::class);
        $this->assertFalse($service->isSubject($owner));
        $this->actingAs($admin)->post('/absensi/kontrol/jadwal-khusus', ['user_id' => $owner->id, 'required' => 'yes', 'start' => '10:00', 'end' => '18:00'])->assertSessionHas('success');
        $this->assertTrue($service->isSubject($owner->fresh()));
        $this->actingAs($admin)->post('/absensi/kontrol/jadwal-khusus', ['user_id' => $budi->id, 'required' => 'no'])->assertSessionHas('success');
        $this->assertFalse($service->isSubject($budi->fresh()));
        $this->actingAs($admin)->post('/absensi/kontrol/jadwal-khusus', ['user_id' => $budi->id, 'required' => 'default'])->assertSessionHas('success');

        // Koreksi manual: alasan wajib, status dihitung dari jam, tercatat di riwayat.
        $this->actingAs($admin)->post('/absensi/kontrol/koreksi', ['user_id' => $budi->id, 'date' => '2026-12-28', 'status' => 'on_time', 'check_in' => '08:45'])
            ->assertSessionHasErrors('reason');
        $this->actingAs($admin)->post('/absensi/kontrol/koreksi', [
            'user_id' => $budi->id, 'date' => '2026-12-28', 'status' => 'on_time', 'check_in' => '08:45', 'check_out' => '17:40', 'reason' => 'HP Budi mati, absen dari buku tamu',
        ])->assertSessionHas('success');
        $record = AttendanceRecord::query()->where('user_id', $budi->id)->sole();
        $this->assertSame('late', $record->status);
        $this->assertSame(15, $record->late_minutes);
        $this->assertTrue($record->is_manual);
        $history = RecordHistory::query()->where('auditable_type', 'absensi')->sole();
        $this->assertSame('HP Budi mati, absen dari buku tamu', $history->changes['alasan']['new']);

        $records = app(RecordHistoryService::class);
        $this->assertTrue($records->canSeeType($owner, 'absensi'));
        $this->assertFalse($records->canSeeType($budi, 'absensi'));
        $this->assertSame(0, $records->paginated($budi, [])['total'] ?? count($records->paginated($budi, [])['data'] ?? []));
    }

    public function test_pengingat_rekap_dan_alpha_sekali_sehari(): void
    {
        $this->office();
        $this->aiOff();
        $budi = $this->user();
        $siti = $this->user(name: 'Siti');
        $owner = $this->user(UserRole::Owner, 'Owner Junso');
        $admin = $this->user(UserRole::Administrator, 'Admin');
        $service = app(AttendanceService::class);

        $this->at('08:40:00');
        $this->checkIn($siti)->assertOk();
        $this->assertSame([], $service->tick());

        $this->at('08:45:10');
        $this->assertSame(1, $service->tick()['remind_in']);
        $this->assertArrayNotHasKey('remind_in', $service->tick());
        $this->assertTrue(ActivityEvent::query()->where('target_user_id', $budi->id)->where('action', 'attendance.remind.in')->exists());
        $this->assertFalse(ActivityEvent::query()->where('target_user_id', $siti->id)->where('action', 'attendance.remind.in')->exists());

        $this->at('09:05:00');
        $this->assertSame(1, $service->tick()['recap']);
        $recap = ActivityEvent::query()->where('target_user_id', $owner->id)->where('action', 'attendance.recap')->sole();
        $this->assertStringContainsString('1 tepat waktu', $recap->message);
        $this->assertStringContainsString('1 belum absen (Budi)', $recap->message);
        $this->assertTrue(ActivityEvent::query()->where('target_user_id', $admin->id)->where('action', 'attendance.recap')->exists());

        $this->at('17:05:30');
        $this->assertSame(1, $service->tick()['remind_out']);

        $this->at('23:55:00');
        $this->assertSame(1, $service->tick()['alpha']);
        $this->assertSame('absent', AttendanceRecord::query()->where('user_id', $budi->id)->sole()->status);

        // Hari libur: tidak ada pengingat dan tidak ada Alpha.
        AttendanceHoliday::query()->create(['holiday_date' => '2026-12-31', 'name' => 'Libur toko']);
        $this->at('08:45:00', '2026-12-31');
        $this->assertSame([], $service->tick());
        $this->at('23:56:00', '2026-12-31');
        $this->assertSame(0, $service->tick()['alpha']);
    }

    public function test_halaman_per_peran_ringkasan_skor_ekspor_dan_analisis_ai(): void
    {
        $this->office();
        $this->aiOff();
        $budi = $this->user();
        $owner = $this->user(UserRole::Owner, 'Owner Junso');
        $admin = $this->user(UserRole::Administrator, 'Admin');

        $this->at('08:55:00');
        $this->checkIn($budi)->assertOk();
        $this->at('17:10:00');
        $this->actingAs($budi)->post('/absensi/pulang', ['photo' => UploadedFile::fake()->image('pulang.jpg', 600, 800)], ['Accept' => 'application/json'])->assertOk();

        $this->actingAs($budi)->get('/absensi')->assertOk()->assertInertia(fn (Assert $page) => $page->component('attendance/index')
            ->where('tabs', ['saya'])->where('me.today.status', 'on_time')->where('me.stats.score', 100)->where('team', null));
        $this->actingAs($budi)->get('/absensi?tab=kontrol')->assertInertia(fn (Assert $page) => $page->where('tab', 'saya')->where('control', null));
        $this->actingAs($owner)->get('/absensi')->assertInertia(fn (Assert $page) => $page->where('tabs', ['tim'])
            ->where('team.board.0.name', 'Budi')->where('team.stats.0.score', 100)->etc());
        $this->actingAs($admin)->get('/absensi?tab=kontrol')->assertInertia(fn (Assert $page) => $page->where('tabs', ['tim', 'kontrol'])
            ->where('control.locations.0.name', 'Kantor Junso')->etc());

        $this->actingAs($budi)->getJson('/absensi/ringkas')->assertJsonPath('required', true)->assertJsonPath('record.status', 'on_time');
        $this->actingAs($owner)->getJson('/absensi/ringkas')->assertJsonPath('required', false);

        $csv = $this->actingAs($owner)->get('/absensi/ekspor?bulan=2026-12')->assertOk()->streamedContent();
        $this->assertStringContainsString('Budi', $csv);
        $this->assertStringContainsString('08:55:00', $csv);
        $this->actingAs($budi)->get('/absensi/ekspor')->assertForbidden();

        $this->fakeAi(0);
        $this->aiAnswer = ['ringkasan' => 'Tim disiplin.', 'poin' => ['Pertahankan.']];
        $this->actingAs($owner)->postJson('/absensi/analisis-ai', ['bulan' => '2026-12'])->assertOk()->assertJsonPath('ringkasan', 'Tim disiplin.');
        $this->actingAs($budi)->postJson('/absensi/analisis-ai')->assertForbidden();
    }

    public function test_foto_lama_dihapus_sesuai_batas_simpan_dan_angka_tetap(): void
    {
        $this->office();
        $this->aiOff();
        $budi = $this->user();
        $this->at('08:30:00', '2026-06-01');
        $this->checkIn($budi)->assertOk();
        $old = AttendanceRecord::query()->sole();
        $path = $old->check_in_photo_path;

        $this->at('08:30:00', '2026-12-28');
        CrmSetting::set('attendance_photo_retention_days', '180');
        app(DataRetentionService::class)->prune();
        Storage::disk('local')->assertMissing($path);
        $this->assertNull($old->fresh()->check_in_photo_path);
        $this->assertSame('on_time', $old->fresh()->status);
    }

    public function test_baca_titik_dari_link_google_maps(): void
    {
        $admin = $this->user(UserRole::Administrator, 'Admin');
        $this->actingAs($admin)->postJson('/absensi/kontrol/baca-maps', ['url' => 'https://www.google.com/maps/place/Lion+Parcel/@-6.1754,106.8272,17z/data=!3m1!4b1!4m6!3m5!8m2!3d-6.1751!4d106.8650'])
            ->assertOk()->assertJsonPath('lat', -6.1751)->assertJsonPath('lng', 106.865);
        $this->actingAs($admin)->postJson('/absensi/kontrol/baca-maps', ['url' => '-6.2001, 106.8166'])->assertOk()->assertJsonPath('lat', -6.2001);
        $this->actingAs($admin)->postJson('/absensi/kontrol/baca-maps', ['url' => 'https://contoh.com/bukan-maps'])->assertStatus(422);
        $this->actingAs($this->user())->postJson('/absensi/kontrol/baca-maps', ['url' => '-6.2, 106.8'])->assertForbidden();
    }

    public function test_dinas_luar_tidak_ditolak_ai_logo_dan_telat_mengirim_notifikasi_ke_owner(): void
    {
        $this->office();
        $budi = $this->user();
        $siti = $this->user(name: 'Siti');
        $owner = $this->user(UserRole::Owner, 'Owner Junso');

        // AI Logo aktif dan mode tolak aktif, tetapi Dinas Luar di luar kantor tetap tersimpan masuk review.
        $this->fakeAi(10, logo: false, face: true);
        $this->checkIn($budi, ['lat' => self::LAT + 0.05, 'mode' => 'field', 'reason' => 'Ambil stok gudang Bekasi'])
            ->assertOk()
            ->assertJsonPath('record.mode', 'field')
            ->assertJsonPath('record.review_status', 'pending')
            ->assertJsonPath('record.ai_status', null);

        // Karyawan absen terlambat dengan foto AI lolos langsung mengirim notifikasi ke Owner/reviewer.
        $this->at('09:12:00');
        $this->fakeAi(95, logo: true, face: true);
        $this->checkIn($siti)->assertOk()->assertJsonPath('record.status', 'late')->assertJsonPath('record.review_status', 'approved');
        $this->assertTrue(ActivityEvent::query()->where('target_user_id', $owner->id)->where('action', 'attendance.checkin.late')->exists());
    }
}
