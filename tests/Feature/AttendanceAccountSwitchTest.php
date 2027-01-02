<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AttendanceLocation;
use App\Models\AttendanceRecord;
use App\Models\CrmSetting;
use App\Models\User;
use App\Services\CaptchaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Inertia\Support\SessionKey;
use Tests\TestCase;

/** Absen tetap di akun yang benar walau di HP yang sama orang keluar lalu masuk akun lain. */
class AttendanceAccountSwitchTest extends TestCase
{
    use RefreshDatabase;

    private const LAT = -6.2;

    private const LNG = 106.8;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['inertia.testing.ensure_pages_exist' => false]);
        Carbon::setTestNow(Carbon::parse('2026-12-28 08:30:00', 'Asia/Jakarta'));
        AttendanceLocation::query()->create([
            'name' => 'Kantor', 'latitude' => self::LAT, 'longitude' => self::LNG, 'radius_meters' => 100,
            'required_visual_marker' => 'Logo kantor', 'required_text' => null, 'is_active' => true,
        ]);
        CrmSetting::set('attendance_require_logo_ai', '0');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $name): User
    {
        return User::factory()->create(['role' => UserRole::Karyawan->value, 'name' => $name, 'is_active' => true]);
    }

    private function checkIn(User $session, ?int $shown)
    {
        return $this->actingAs($session)->post('/absensi/masuk', array_filter([
            'photo' => UploadedFile::fake()->image('absen.jpg', 600, 800),
            'lat' => self::LAT, 'lng' => self::LNG, 'accuracy' => 20, 'source' => 'browser',
            'as_user' => $shown,
        ], fn ($v) => $v !== null), ['Accept' => 'application/json']);
    }

    public function test_absen_masuk_ditolak_bila_sesi_hp_sudah_milik_akun_lain(): void
    {
        $budi = $this->user('Budi');
        $siti = $this->user('Siti');

        // Layar masih menampilkan Budi, tetapi sesi di HP ini sudah milik Siti.
        $this->checkIn($siti, $budi->id)->assertStatus(409)->assertJsonPath('reason', 'akun_berganti');
        $this->assertSame(0, AttendanceRecord::query()->count());

        $this->checkIn($budi, $budi->id)->assertOk();
        $this->assertSame([$budi->id], AttendanceRecord::query()->pluck('user_id')->all());
    }

    public function test_absen_pulang_ditolak_bila_sesi_hp_sudah_milik_akun_lain(): void
    {
        $budi = $this->user('Budi');
        $siti = $this->user('Siti');
        $this->checkIn($budi, $budi->id)->assertOk();
        $this->checkIn($siti, $siti->id)->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-12-28 17:05:00', 'Asia/Jakarta'));

        $this->actingAs($siti)->post('/absensi/pulang', [
            'lat' => self::LAT, 'lng' => self::LNG, 'accuracy' => 20, 'as_user' => $budi->id,
            'photo' => UploadedFile::fake()->image('pulang.jpg', 600, 800),
        ], ['Accept' => 'application/json'])->assertStatus(409)->assertJsonPath('reason', 'akun_berganti');

        $this->assertNull(AttendanceRecord::query()->where('user_id', $siti->id)->sole()->check_out_at);
        $this->assertNull(AttendanceRecord::query()->where('user_id', $budi->id)->sole()->check_out_at);
    }

    public function test_absen_tanpa_keterangan_akun_tetap_bisa_untuk_aplikasi_lama(): void
    {
        $budi = $this->user('Budi');
        $this->checkIn($budi, null)->assertOk();
        $this->assertSame(1, AttendanceRecord::query()->where('user_id', $budi->id)->count());
    }

    public function test_keluar_dan_masuk_akun_menghapus_riwayat_halaman_dan_halaman_dienkripsi(): void
    {
        $budi = $this->user('Budi');

        $version = (string) app(HandleInertiaRequests::class)->version(request());
        $this->actingAs($budi)->get('/absensi', ['X-Inertia' => 'true', 'X-Inertia-Version' => $version])
            ->assertOk()->assertJsonPath('encryptHistory', true);

        $this->actingAs($budi)->post('/logout')->assertRedirect(route('login'));
        $this->assertTrue(session()->get(SessionKey::CLEAR_HISTORY));
        $this->assertGuest();

        $user = User::query()->create(['name' => 'Owner', 'email' => 'owner@example.test', 'role' => UserRole::Owner, 'is_active' => true, 'password' => 'Aman12345']);
        $code = app(CaptchaService::class)->issue($this->app['session.store'], 5, 'gambar-aaaaaaaaaaaa-1');
        session()->forget(SessionKey::CLEAR_HISTORY);
        $this->post('/login', [
            'email' => $user->email, 'password' => 'Aman12345', 'captcha' => $code, 'captcha_id' => 'gambar-aaaaaaaaaaaa-1',
        ])->assertRedirect();
        $this->assertAuthenticatedAs($user);
        $this->assertTrue(session()->get(SessionKey::CLEAR_HISTORY));
    }
}
