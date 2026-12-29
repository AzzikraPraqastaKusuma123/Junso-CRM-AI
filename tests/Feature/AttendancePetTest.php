<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AttendanceHoliday;
use App\Models\AttendancePet;
use App\Models\AttendanceRecord;
use App\Models\AttendanceRequest;
use App\Models\CrmSetting;
use App\Models\User;
use App\Services\Attendance\AttendanceException;
use App\Services\Attendance\AttendancePetService;
use App\Services\Attendance\AttendanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AttendancePetTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(UserRole $role, string $name = 'Karyawan Uji'): User
    {
        return User::factory()->create([
            'name' => $name,
            'role' => $role->value,
            'is_active' => true,
        ]);
    }

    private function seedDays(User $user, int $count, string $endDate = '2026-12-28'): void
    {
        $end = Carbon::parse($endDate, AttendanceService::TZ);
        for ($i = $count - 1; $i >= 0; $i--) {
            $day = $end->copy()->subDays($i)->toDateString();
            AttendanceRecord::query()->create([
                'user_id' => $user->id,
                'attendance_date' => $day,
                'status' => AttendanceRecord::ON_TIME,
                'mode' => 'office',
                'check_in_at' => Carbon::parse("{$day} 08:40:00", AttendanceService::TZ)->utc(),
                'check_out_at' => Carbon::parse("{$day} 17:05:00", AttendanceService::TZ)->utc(),
                'check_in_zone' => 'in',
                'ai_status' => 'verified',
                'ai_raw_json' => ['text_match' => true],
                'review_status' => 'approved',
            ]);
        }
    }

    private function makeHatchedPet(
        User $user,
        string $hatchedDate,
        ?string $lastFedDate,
        string $species = 'cat',
        int $coinsSpent = 0,
    ): AttendancePet {
        return AttendancePet::query()->create([
            'user_id' => $user->id,
            'species' => $species,
            'pet_name' => AttendancePet::SPECIES[$species]['default_name'],
            'hatched_at' => Carbon::parse("{$hatchedDate} 08:30:00", AttendanceService::TZ)->utc(),
            'last_fed_date' => $lastFedDate,
            'accessory' => 'none',
            'unlocked_accessories' => ['none'],
            'coins_spent' => $coinsSpent,
            'feed_count' => 0,
        ]);
    }

    public function test_telur_hari_menetas_makan_harian_spesial_dan_aksesori_khas(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-28 08:40:00', AttendanceService::TZ));
        $staff = $this->makeUser(UserRole::Karyawan, 'Zikra');
        $service = app(AttendancePetService::class);

        // Telur tidak bisa lapar atau sakit
        $p0 = $service->profile($staff, Carbon::parse('2026-12-01', AttendanceService::TZ));
        $this->assertFalse($p0['hatched']);
        $this->assertSame('egg', $p0['health']);
        $this->assertSame('warm', $p0['egg_stage']);
        $this->assertSame([], $p0['species_options']);
        $this->actingAs($staff)->post('/absensi/pet/tetaskan')->assertRedirect()->assertSessionHas('error');

        // 4 hari hadir -> tahap "almost" (Mau Menetas), tetap bukan lapar/sakit
        $this->seedDays($staff, 4, '2026-12-26');
        $p4 = $service->profile($staff, Carbon::parse('2026-12-01', AttendanceService::TZ));
        $this->assertSame('almost', $p4['egg_stage']);
        $this->assertSame('egg', $p4['health']);
        $this->assertFalse($p4['hatch_ready']);

        // Total 6 hari hadir (1 minggu kerja) -> siap pecah
        $this->seedDays($staff, 2, '2026-12-28');
        $p6 = $service->profile($staff, Carbon::parse('2026-12-01', AttendanceService::TZ));
        $this->assertSame('ready', $p6['egg_stage']);
        $this->assertTrue($p6['hatch_ready']);

        // Pecahkan telur di hari Senin 2026-12-28 -> hari menetas dihitung sudah makan (Kenyang)
        $this->actingAs($staff)->post('/absensi/pet/tetaskan')->assertRedirect()->assertSessionHas('success');
        $hatchDay = $service->profile($staff, Carbon::parse('2026-12-01', AttendanceService::TZ));
        $this->assertTrue($hatchDay['hatched']);
        $this->assertTrue($hatchDay['fed_today']);
        $this->assertSame('full', $hatchDay['health']);
        $this->assertSame(100, $hatchDay['energy']);
        $this->assertSame("{$hatchDay['pet_name']} sudah kenyang", $hatchDay['speech']);
        $this->assertSame(50, $hatchDay['coins']);
        $this->assertSame(35, $hatchDay['feast_cost']);
        $this->assertIsArray($hatchDay['food']);

        // Tidak boleh makan dua kali di hari menetas
        $this->actingAs($staff)->post('/absensi/pet/makan', ['meal' => 'daily'])->assertRedirect()->assertSessionHas('error');

        // Besok Selasa 2026-12-29 -> lapar (belum sakit karena Senin sudah menetas/makan)
        Carbon::setTestNow(Carbon::parse('2026-12-29 08:40:00', AttendanceService::TZ));
        $this->seedDays($staff, 1, '2026-12-29');
        $tue = $service->profile($staff, Carbon::parse('2026-12-01', AttendanceService::TZ));
        $this->assertSame('hungry', $tue['health']);
        $this->assertSame("{$tue['pet_name']} lapar, beri makan hari ini supaya besok tidak sakit", $tue['speech']);
        $this->assertTrue($tue['free_feed_today']);

        // Makan harian gratis hari Selasa -> Kenyang (+5 XP, koin tetap 90)
        $this->actingAs($staff)->post('/absensi/pet/makan', ['meal' => 'daily'])->assertRedirect()->assertSessionHas('success');
        $afterTue = $service->profile($staff, Carbon::parse('2026-12-01', AttendanceService::TZ));
        $this->assertTrue($afterTue['fed_today']);
        $this->assertSame('full', $afterTue['health']);
        $this->assertSame(100, $afterTue['energy']);
        $this->assertSame(90, $afterTue['coins']);
        $this->assertSame(95, $afterTue['xp']);

        // Makan dua kali di hari yang sama ditolak
        $this->actingAs($staff)->post('/absensi/pet/makan', ['meal' => 'feast'])->assertRedirect()->assertSessionHas('error');

        // Rabu 2026-12-30 -> lapar, beri porsi spesial (35 koin, +20 XP)
        Carbon::setTestNow(Carbon::parse('2026-12-30 08:40:00', AttendanceService::TZ));
        $this->actingAs($staff)->post('/absensi/pet/makan', ['meal' => 'feast'])->assertRedirect()->assertSessionHas('success');
        $afterWed = $service->profile($staff, Carbon::parse('2026-12-01', AttendanceService::TZ));
        $this->assertSame('full', $afterWed['health']);
        $this->assertSame(55, $afterWed['coins']);
        $this->assertSame(115, $afterWed['xp']);

        // Aksesori khas spesies: beli yang 40 koin berhasil, spesies lain & terlalu mahal ditolak
        $pet = AttendancePet::query()->where('user_id', $staff->id)->firstOrFail();
        $catalogKeys = array_keys(AttendancePet::accessoriesFor($pet->species));
        $this->actingAs($staff)->post('/absensi/pet', [
            'pet_name' => 'Partner Keren',
            'accessory' => $catalogKeys[1],
        ])->assertRedirect()->assertSessionHas('success');

        $pet->refresh();
        $this->assertSame('Partner Keren', $pet->pet_name);
        $this->assertSame($catalogKeys[1], $pet->accessory);
        $this->assertSame(75, $pet->coins_spent);

        $otherSpecies = collect(array_keys(AttendancePet::SPECIES))->first(fn (string $s): bool => $s !== $pet->species);
        $foreignAcc = array_keys(AttendancePet::accessoriesFor((string) $otherSpecies))[1];
        $this->actingAs($staff)->post('/absensi/pet', ['accessory' => $foreignAcc])->assertRedirect()->assertSessionHas('error');
        $this->actingAs($staff)->post('/absensi/pet', ['accessory' => $catalogKeys[4]])->assertRedirect()->assertSessionHas('error');

        Carbon::setTestNow();
    }

    public function test_terlewat_satu_hari_kerja_sakit_dan_akhir_pekan_libur_cuti_tidak_sakit(): void
    {
        CrmSetting::set('attendance_work_days', '1,2,3,4,5'); // Senin-Jumat
        CrmSetting::set(AttendancePetService::HEALTH_SINCE_SETTING, '2026-12-01');
        $service = app(AttendancePetService::class);

        // 1) Terlewat 1 hari kerja: Senin (14 Des) makan, Selasa (15 Des) tidak -> Rabu (16 Des) SAKIT
        $u1 = $this->makeUser(UserRole::Karyawan, 'Andi');
        $this->makeHatchedPet($u1, '2026-12-10', '2026-12-14', 'shiba');
        Carbon::setTestNow(Carbon::parse('2026-12-16 08:30:00', AttendanceService::TZ));
        $sickProfile = $service->profile($u1, Carbon::parse('2026-12-01', AttendanceService::TZ));
        $this->assertSame('sick', $sickProfile['health']);
        $this->assertSame(15, $sickProfile['energy']);
        $this->assertSame('Bimo sakit karena kemarin belum makan', $sickProfile['speech']);
        // Tidak mengurangi XP/koin & lencana profil tetap normal (tidak mempermalukan)
        $this->assertSame(10, $sickProfile['xp']);
        $this->assertSame(10, $sickProfile['coins']);
        $badge = $service->profileBadge($u1);
        $this->assertNotNull($badge);
        $this->assertArrayNotHasKey('health', $badge);

        // 2) Terlewat akhir pekan: Jumat (11 Des) makan, Sabtu-Minggu off -> Senin (14 Des) LAPAR (tidak sakit)
        $u2 = $this->makeUser(UserRole::Karyawan, 'Budi');
        $this->makeHatchedPet($u2, '2026-12-08', '2026-12-11', 'fox');
        Carbon::setTestNow(Carbon::parse('2026-12-14 08:30:00', AttendanceService::TZ));
        $monProfile = $service->profile($u2, Carbon::parse('2026-12-01', AttendanceService::TZ));
        $this->assertSame('hungry', $monProfile['health']);

        // 3) Terlewat hari libur dari Kontrol: Senin (14 Des) makan, Selasa (15 Des) Libur -> Rabu (16 Des) LAPAR
        AttendanceHoliday::query()->create(['holiday_date' => '2026-12-15', 'name' => 'Hari Libur Uji']);
        $u3 = $this->makeUser(UserRole::Karyawan, 'Citra');
        $this->makeHatchedPet($u3, '2026-12-10', '2026-12-14', 'owl');
        Carbon::setTestNow(Carbon::parse('2026-12-16 08:30:00', AttendanceService::TZ));
        $afterHoliday = $service->profile($u3, Carbon::parse('2026-12-01', AttendanceService::TZ));
        $this->assertSame('hungry', $afterHoliday['health']);

        // 4) Cuti disetujui Owner: Rabu (16 Des) makan, Kamis (17 Des) cuti disetujui -> Jumat (18 Des) LAPAR
        $u4 = $this->makeUser(UserRole::Karyawan, 'Dina');
        $owner = $this->makeUser(UserRole::Owner, 'Owner Uji');
        $this->makeHatchedPet($u4, '2026-12-10', '2026-12-16', 'panda');
        AttendanceRequest::query()->create([
            'user_id' => $u4->id,
            'type' => 'leave',
            'start_date' => '2026-12-17',
            'end_date' => '2026-12-17',
            'reason' => 'Cuti tahunan keluarga',
            'status' => 'approved',
            'decided_by' => $owner->id,
            'decided_at' => now(),
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-18 08:30:00', AttendanceService::TZ));
        $afterLeave = $service->profile($u4, Carbon::parse('2026-12-01', AttendanceService::TZ));
        $this->assertSame('hungry', $afterLeave['health']);

        Carbon::setTestNow();
    }

    public function test_pemasangan_pertama_tidak_membuat_hewan_lama_langsung_sakit(): void
    {
        CrmSetting::set('attendance_work_days', '1,2,3,4,5,6');
        $service = app(AttendancePetService::class);
        $staff = $this->makeUser(UserRole::Karyawan, 'Eko');
        // Hewan sudah menetas 10 hari lalu dengan last_fed_date null sebelum fitur dipasang
        $this->makeHatchedPet($staff, '2026-12-19', null, 'dragon');

        // Hari pemasangan pertama: 2026-12-29 -> TIDAK langsung sakit!
        Carbon::setTestNow(Carbon::parse('2026-12-29 09:00:00', AttendanceService::TZ));
        $day1 = $service->profile($staff, Carbon::parse('2026-12-01', AttendanceService::TZ));
        $this->assertSame('hungry', $day1['health']);
        $this->assertSame('2026-12-29', CrmSetting::get(AttendancePetService::HEALTH_SINCE_SETTING));

        // Jika pada 2026-12-29 tetap tidak makan, barulah besok 2026-12-30 menjadi sakit
        Carbon::setTestNow(Carbon::parse('2026-12-30 09:00:00', AttendanceService::TZ));
        $day2 = $service->profile($staff, Carbon::parse('2026-12-01', AttendanceService::TZ));
        $this->assertSame('sick', $day2['health']);
        $this->assertSame(15, $day2['energy']);

        Carbon::setTestNow();
    }

    public function test_sembuh_dengan_tiap_jenis_makanan_koin_kurang_dan_permintaan_bersamaan(): void
    {
        Cache::flush();
        CrmSetting::set('attendance_work_days', '1,2,3,4,5,6');
        CrmSetting::set(AttendancePetService::HEALTH_SINCE_SETTING, '2026-12-01');
        $service = app(AttendancePetService::class);

        // A) Sembuh dengan Porsi Harian berbayar (15 koin, +5 XP)
        $uDaily = $this->makeUser(UserRole::Karyawan, 'Fajar');
        $this->makeHatchedPet($uDaily, '2026-12-10', '2026-12-14', 'cat');
        $this->seedDays($uDaily, 1, '2026-12-14'); // total koin 50
        Carbon::setTestNow(Carbon::parse('2026-12-16 08:30:00', AttendanceService::TZ));
        $this->assertSame('sick', $service->profile($uDaily, Carbon::parse('2026-12-01', AttendanceService::TZ))['health']);
        $this->actingAs($uDaily)->post('/absensi/pet/makan', ['meal' => 'daily'])->assertRedirect()->assertSessionHas('success');
        $pDaily = $service->profile($uDaily, Carbon::parse('2026-12-01', AttendanceService::TZ));
        $this->assertSame('recovered', $pDaily['health']);
        $this->assertSame(100, $pDaily['energy']);
        $this->assertSame('Moci sudah sembuh', $pDaily['speech']);
        $this->assertSame(35, $pDaily['coins']);
        $this->assertSame(55, $pDaily['xp']);

        // B) Sembuh dengan Porsi Spesial (35 koin, +20 XP)
        $uFeast = $this->makeUser(UserRole::Karyawan, 'Gita');
        $this->makeHatchedPet($uFeast, '2026-12-10', '2026-12-14', 'lion');
        $this->seedDays($uFeast, 1, '2026-12-14'); // total koin 50
        $this->actingAs($uFeast)->post('/absensi/pet/makan', ['meal' => 'feast'])->assertRedirect()->assertSessionHas('success');
        $pFeast = $service->profile($uFeast, Carbon::parse('2026-12-01', AttendanceService::TZ));
        $this->assertSame('recovered', $pFeast['health']);
        $this->assertSame(100, $pFeast['energy']);
        $this->assertSame(15, $pFeast['coins']);
        $this->assertSame(70, $pFeast['xp']);

        // C) Koin kurang (< 15) dan tidak absen tepat waktu hari ini -> daily & feast ditolak, Bubur Hangat gratis (0 XP) menyembuhkan!
        $uPorridge = $this->makeUser(UserRole::Karyawan, 'Hana');
        $this->makeHatchedPet($uPorridge, '2026-12-10', '2026-12-14', 'rabbit'); // koin hanya 10 (welcome bonus)
        $beforePorridge = $service->profile($uPorridge, Carbon::parse('2026-12-01', AttendanceService::TZ));
        $this->assertSame('sick', $beforePorridge['health']);
        $this->assertTrue($beforePorridge['porridge_available']);

        $this->actingAs($uPorridge)->post('/absensi/pet/makan', ['meal' => 'daily'])->assertRedirect()->assertSessionHas('error');
        $this->actingAs($uPorridge)->post('/absensi/pet/makan', ['meal' => 'feast'])->assertRedirect()->assertSessionHas('error');

        $this->actingAs($uPorridge)->post('/absensi/pet/makan', ['meal' => 'porridge'])->assertRedirect()->assertSessionHas('success');
        $afterPorridge = $service->profile($uPorridge, Carbon::parse('2026-12-01', AttendanceService::TZ));
        $this->assertSame('recovered', $afterPorridge['health']);
        $this->assertSame(100, $afterPorridge['energy']);
        $this->assertSame('Lumi sudah sembuh', $afterPorridge['speech']);
        $this->assertSame(10, $afterPorridge['coins']); // gratis
        $this->assertSame(10, $afterPorridge['xp']); // 0 XP
        $this->assertTrue($afterPorridge['fed_today']);

        // D) Dua permintaan bersamaan tidak boleh memotong koin dua kali
        $uRace = $this->makeUser(UserRole::Karyawan, 'Indra');
        $racePet = $this->makeHatchedPet($uRace, '2026-12-10', '2026-12-15', 'owl');
        $this->seedDays($uRace, 2, '2026-12-15'); // cukup untuk 2x feast (90 koin)

        // 1) Uji guard atomik mid-flight: jika baris berubah di antara SELECT dan UPDATE, permintaan ditolak & rollback
        $injected = false;
        $raceRejected = false;
        DB::listen(function ($query) use (&$injected, $racePet): void {
            if (! $injected && str_contains($query->sql, 'attendance_pets') && str_contains(strtolower($query->sql), 'select')) {
                $injected = true;
                AttendancePet::query()->whereKey($racePet->id)->update([
                    'last_fed_date' => '2026-12-16',
                    'coins_spent' => 35,
                    'feed_count' => 4,
                ]);
            }
        });

        try {
            $service->feed($uRace, 'feast');
            $this->fail('Permintaan bersamaan yang bertabrakan seharusnya ditolak.');
        } catch (AttendanceException) {
            $raceRejected = true;
        }
        $this->assertTrue($raceRejected);
        $racePet->refresh();
        $this->assertSame(0, $racePet->coins_spent); // transaksi yang kalah rollback utuh tanpa potong koin

        // 2) Permintaan sah pertama berhasil memotong 35 koin, permintaan kedua langsung ditolak (tidak jadi 70)
        $service->feed($uRace, 'feast');
        try {
            $service->feed($uRace, 'feast');
            $this->fail('Permintaan kedua pada hari yang sama seharusnya ditolak.');
        } catch (AttendanceException) {
            // Ditolak dengan aman
        }

        $racePet->refresh();
        $this->assertSame(35, $racePet->coins_spent);
        $this->assertSame(4, $racePet->feed_count);

        Carbon::setTestNow();
    }

    public function test_setiap_karyawan_mendapat_hewan_berbeda_dan_admin_bisa_matikan_gamifikasi(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-29 08:50:00', AttendanceService::TZ));
        $service = app(AttendancePetService::class);
        $speciesGot = [];

        foreach (['Andi', 'Budi', 'Citra', 'Dina', 'Eko', 'Fajar'] as $name) {
            $u = $this->makeUser(UserRole::Karyawan, $name);
            $this->seedDays($u, 6, '2026-12-29');
            $res = $service->hatch($u);
            $speciesGot[] = $res['species'];
        }
        $this->assertCount(6, array_unique($speciesGot));

        $top = $service->leaderboard(Carbon::parse('2026-12-01', AttendanceService::TZ));
        $this->assertCount(3, $top);
        $this->assertArrayHasKey('avatar_preset', $top[0]);

        CrmSetting::set('attendance_gamification_enabled', '0');
        $this->assertFalse($service->enabled());
        $any = User::query()->where('name', 'Andi')->firstOrFail();
        $this->assertNull($service->profileBadge($any));
        $this->actingAs($any)->post('/absensi/pet/makan')->assertRedirect()->assertSessionHas('error');

        Carbon::setTestNow();
    }
}
