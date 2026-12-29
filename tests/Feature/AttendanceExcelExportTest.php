<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AttendanceLocation;
use App\Models\AttendanceRecord;
use App\Models\User;
use App\Services\Attendance\AttendanceExcelExportService;
use App\Services\Attendance\AttendanceService;
use App\Services\Attendance\AttendanceSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;
use ZipArchive;

class AttendanceExcelExportTest extends TestCase
{
    use RefreshDatabase;

    private function makeOffice(): AttendanceLocation
    {
        return AttendanceLocation::query()->create([
            'name' => 'PT Bangun Prima Makmur',
            'address' => 'Jakarta Barat',
            'latitude' => -6.1436,
            'longitude' => 106.7945,
            'radius_meters' => 150,
            'required_visual_marker' => 'Logo Lion Parcel',
            'required_text' => 'PT Bangun Prima Makmur',
            'is_active' => true,
        ]);
    }

    public function test_excel_export_hidden_from_owner_and_employee_until_admin_enables(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-29 10:00:00', AttendanceService::TZ));
        $this->makeOffice();

        $admin = User::factory()->create(['role' => UserRole::Administrator, 'name' => 'Admin Junso']);
        $owner = User::factory()->create(['role' => UserRole::Owner, 'name' => 'Owner Junso']);
        $zikra = User::factory()->create(['role' => UserRole::Karyawan, 'name' => 'Zikra']);

        // Bawaan: Admin bisa unduh pratinjau, Owner & Karyawan diblokir (403).
        $this->actingAs($admin)->get('/absensi/ekspor-excel?bulan=2026-12')->assertOk();
        $this->actingAs($owner)->get('/absensi/ekspor-excel?bulan=2026-12')->assertForbidden();
        $this->actingAs($zikra)->get('/absensi/ekspor-excel?bulan=2026-12')->assertForbidden();

        // Admin memunculkan khusus untuk Owner dulu.
        $settings = app(AttendanceSettings::class);
        $this->actingAs($admin)->post('/absensi/kontrol/aturan', [
            ...$settings->all(),
            'office_ips' => '',
            'excel_export_owner' => true,
            'excel_export_employee' => false,
        ])->assertRedirect();

        $this->actingAs($owner)->get('/absensi/ekspor-excel?bulan=2026-12')->assertOk();
        $this->actingAs($zikra)->get('/absensi/ekspor-excel?bulan=2026-12')->assertForbidden();

        // Admin memunculkan juga untuk Karyawan.
        $this->actingAs($admin)->post('/absensi/kontrol/aturan', [
            ...$settings->all(),
            'office_ips' => '',
            'excel_export_owner' => true,
            'excel_export_employee' => true,
        ])->assertRedirect();

        $this->actingAs($zikra)->get('/absensi/ekspor-excel?bulan=2026-12')->assertOk();
    }

    public function test_excel_matches_payroll_3_sheet_format_cutoff_fines_and_employee_privacy(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-29 10:00:00', AttendanceService::TZ));
        $office = $this->makeOffice();

        $admin = User::factory()->create(['role' => UserRole::Administrator, 'name' => 'Admin Junso']);
        $owner = User::factory()->create(['role' => UserRole::Owner, 'name' => 'Owner Junso']);
        $fahmi = User::factory()->create(['role' => UserRole::Karyawan, 'name' => 'Fahmi']);
        $zikra = User::factory()->create(['role' => UserRole::Karyawan, 'name' => 'Zikra']);
        $jaka = User::factory()->create(['role' => UserRole::Karyawan, 'name' => 'Pak Jaka']);
        $siti = User::factory()->create(['role' => UserRole::Karyawan, 'name' => 'Siti']);

        // Atur tarif khusus Zikra 20.000/jam lewat endpoint Kontrol Absensi.
        $this->actingAs($admin)->post('/absensi/kontrol/jadwal-khusus', [
            'user_id' => $zikra->id,
            'required' => 'default',
            'start' => null,
            'end' => null,
            'fine_late_per_hour' => 20000,
            'fine_absent_per_day' => null,
        ])->assertRedirect();

        // Aktifkan ekspor Excel di Owner dan Karyawan.
        $settings = app(AttendanceSettings::class);
        $settings->save([
            'excel_export_owner' => true,
            'excel_export_employee' => true,
            'excel_cutoff_start_day' => 26,
            'excel_cutoff_end_day' => 25,
            'fine_late_per_hour' => 10000,
            'fine_absent_per_day' => 10000,
        ]);

        // 1. Fahmi telat 32 menit di 28 Nov 2026 (masuk cut-off 26 Nov s/d 25 Des) -> -1 jam = 10.000
        AttendanceRecord::query()->create([
            'user_id' => $fahmi->id,
            'attendance_date' => '2026-11-28',
            'status' => AttendanceRecord::LATE,
            'mode' => 'office',
            'location_id' => $office->id,
            'check_in_at' => Carbon::parse('2026-11-28 09:32:31', AttendanceService::TZ),
            'check_out_at' => Carbon::parse('2026-11-28 17:02:26', AttendanceService::TZ),
            'late_minutes' => 32,
            'work_minutes' => 450,
            'review_status' => 'approved',
        ]);

        // 2. Zikra telat 7 menit di 4 Des (-1 jam = 20.000) dan telat 168 menit di 17 Des (-3 jam = 60.000)
        AttendanceRecord::query()->create([
            'user_id' => $zikra->id,
            'attendance_date' => '2026-12-04',
            'status' => AttendanceRecord::LATE,
            'mode' => 'office',
            'location_id' => $office->id,
            'check_in_at' => Carbon::parse('2026-12-04 09:07:00', AttendanceService::TZ),
            'check_out_at' => Carbon::parse('2026-12-04 17:00:00', AttendanceService::TZ),
            'late_minutes' => 7,
            'work_minutes' => 473,
            'review_status' => 'approved',
        ]);
        AttendanceRecord::query()->create([
            'user_id' => $zikra->id,
            'attendance_date' => '2026-12-17',
            'status' => AttendanceRecord::LATE,
            'mode' => 'office',
            'location_id' => $office->id,
            'check_in_at' => Carbon::parse('2026-12-17 11:48:00', AttendanceService::TZ),
            'check_out_at' => Carbon::parse('2026-12-17 17:10:00', AttendanceService::TZ),
            'late_minutes' => 168,
            'work_minutes' => 322,
            'review_status' => 'approved',
        ]);

        // 3. Pak Jaka TIDAK ABSEN di 3 Des 2026 -> denda 10.000 + masuk Rekap Izin/Alpha
        AttendanceRecord::query()->create([
            'user_id' => $jaka->id,
            'attendance_date' => '2026-12-03',
            'status' => AttendanceRecord::ABSENT,
            'mode' => 'office',
            'late_minutes' => 0,
            'review_status' => 'approved',
            'note' => 'Tanpa keterangan',
        ]);

        // 4. Siti sakit di 10 Des 2026 -> masuk Rekap Izin/Tidak Masuk/Sakit (tanpa denda)
        AttendanceRecord::query()->create([
            'user_id' => $siti->id,
            'attendance_date' => '2026-12-10',
            'status' => AttendanceRecord::SICK,
            'mode' => 'office',
            'late_minutes' => 0,
            'review_status' => 'approved',
            'note' => 'Demam tinggi',
        ]);

        // 5. Catatan di luar periode cut-off (27 Des 2026) tidak boleh ikut ke periode 26 Nov s/d 25 Des
        AttendanceRecord::query()->create([
            'user_id' => $fahmi->id,
            'attendance_date' => '2026-12-27',
            'status' => AttendanceRecord::LATE,
            'mode' => 'office',
            'location_id' => $office->id,
            'check_in_at' => Carbon::parse('2026-12-27 09:40:00', AttendanceService::TZ),
            'late_minutes' => 40,
            'review_status' => 'approved',
        ]);

        // Verifikasi hasil workbook 3 sheet milik Owner (semua karyawan).
        $exporter = app(AttendanceExcelExportService::class);
        $period = $exporter->resolvePeriod(Carbon::create(2026, 12, 1, 0, 0, 0, AttendanceService::TZ));
        $this->assertSame('2026-11-26', $period['from']->toDateString());
        $this->assertSame('2026-12-25', $period['to']->toDateString());
        $this->assertSame('26 Nov 2026 s/d 25 Des 2026', $period['label']);

        $tmpAll = tempnam(sys_get_temp_dir(), 'testattall').'.xlsx';
        $exporter->save($tmpAll, [$fahmi, $zikra, $jaka, $siti], $period['from'], $period['to']);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($tmpAll) === true);
        $workbookXml = (string) $zip->getFromName('xl/workbook.xml');
        $sheet1 = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $sheet2 = (string) $zip->getFromName('xl/worksheets/sheet2.xml');
        $sheet3 = (string) $zip->getFromName('xl/worksheets/sheet3.xml');
        $zip->close();
        @unlink($tmpAll);

        $this->assertStringContainsString('name="ABSEN"', $workbookXml);
        $this->assertStringContainsString('name="REKAP ABSEN"', $workbookXml);
        $this->assertStringContainsString('name="MASTER DATA"', $workbookXml);

        // Sheet 1: ABSEN
        $this->assertStringContainsString('Rekap Denda Keterlambatan Karyawan', $sheet1);
        $this->assertStringContainsString('Rekap Izin/Tidak Masuk/Sakit Karyawan', $sheet1);
        $this->assertStringContainsString('26 Nov 2026 s/d 25 Des 2026', $sheet1);
        $this->assertStringContainsString('FAHMI', $sheet1);
        $this->assertStringContainsString('ZIKRA', $sheet1);
        $this->assertStringContainsString('PAK JAKA', $sheet1);
        $this->assertStringContainsString('SITI', $sheet1);
        $this->assertStringContainsString('-1 jam', $sheet1);
        $this->assertStringContainsString('-3 jam', $sheet1);
        $this->assertStringContainsString('TIDAK ABSEN', $sheet1);
        $this->assertStringContainsString('Sakit', $sheet1);
        $this->assertStringContainsString('Izin/Alpha', $sheet1);
        $this->assertStringContainsString('SUM(E4:E7)', $sheet1);
        $this->assertStringContainsString('SUMIF(', $sheet1);
        // Total denda: Fahmi 10.000 + Zikra 80.000 + Pak Jaka 10.000 = 100.000
        $this->assertStringContainsString('<v>100000</v>', $sheet1);
        // Tanggal di luar cut-off (12/27/2026) tidak muncul
        $this->assertStringNotContainsString('12/27/2026', $sheet1);

        // Sheet 2: REKAP ABSEN
        $this->assertStringContainsString('TANGGAL', $sheet2);
        $this->assertStringContainsString('DENDA', $sheet2);
        $this->assertStringContainsString('s="11"', $sheet2); // subtotal oranye #FF6600
        $this->assertStringContainsString('<v>80000</v>', $sheet2); // subtotal Zikra
        $this->assertStringContainsString('<v>100000</v>', $sheet2); // grand total

        // Sheet 3: MASTER DATA
        $this->assertStringContainsString('Attendance Records (Master Data)', $sheet3);
        $this->assertStringContainsString('2026-11-26 -- 2026-12-25', $sheet3);
        $this->assertStringContainsString('C/In', $sheet3);
        $this->assertStringContainsString('C/Out', $sheet3);
        $this->assertStringContainsString('TELAT', $sheet3);
        $this->assertStringContainsString('s="12"', $sheet3); // banner oranye nama
        $this->assertStringContainsString('s="13"', $sheet3); // highlight kuning TELAT

        // Verifikasi isolasi privasi Karyawan: Zikra mencoba meminta ?user=fahmi -> tetap hanya berisi ZIKRA!
        $resp = $this->actingAs($zikra)->get('/absensi/ekspor-excel?bulan=2026-12&user='.$fahmi->id);
        $resp->assertOk();
        $file = $resp->getFile();
        $z2 = new ZipArchive;
        $this->assertTrue($z2->open($file->getPathname()) === true);
        $zikraSheet1 = (string) $z2->getFromName('xl/worksheets/sheet1.xml');
        $zikraSheet3 = (string) $z2->getFromName('xl/worksheets/sheet3.xml');
        $z2->close();

        $this->assertStringContainsString('ZIKRA', $zikraSheet1);
        $this->assertStringNotContainsString('FAHMI', $zikraSheet1);
        $this->assertStringNotContainsString('PAK JAKA', $zikraSheet1);
        $this->assertStringNotContainsString('FAHMI', $zikraSheet3);

        // Owner bisa unduh 1 orang spesifik (?user=zikra)
        $this->actingAs($owner)->get('/absensi/ekspor-excel?bulan=2026-12&user='.$zikra->id)->assertOk();
    }
}
