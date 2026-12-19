<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\ContentPlannerItem;
use App\Models\ContentPlannerLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;
use ZipArchive;

class ContentPlannerTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role, array $permissions = []): User
    {
        $user = User::factory()->create(['role' => $role->value, 'is_active' => true]);
        if ($role === UserRole::Karyawan) {
            $user->syncPermissions($permissions);
        }

        return $user;
    }

    private function makePlannerWorkbook(): UploadedFile
    {
        $tmp = tempnam(sys_get_temp_dir(), 'cp').'.xlsx';
        $zip = new ZipArchive();
        $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'</Types>');

        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>');

        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets>'
            .'<sheet name="Kalender" sheetId="1" r:id="rId1"/>'
            .'<sheet name="Planner" sheetId="2" r:id="rId2"/>'
            .'</sheets>'
            .'</workbook>');

        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>'
            .'</Relationships>');

        $rowXml = static function (int $rNum, array $values): string {
            $cols = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
            $cells = '';
            foreach ($values as $idx => $val) {
                $col = $cols[$idx];
                if (is_int($val) || is_float($val)) {
                    $cells .= "<c r=\"{$col}{$rNum}\"><v>{$val}</v></c>";
                } else {
                    $esc = htmlspecialchars((string) $val, ENT_XML1);
                    $cells .= "<c r=\"{$col}{$rNum}\" t=\"inlineStr\"><is><t>{$esc}</t></is></c>";
                }
            }

            return "<row r=\"{$rNum}\">{$cells}</row>";
        };

        $sheet1 = '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            .$rowXml(1, ['KALENDER POSTING'])
            .$rowXml(3, ['TANGGAL', 'HARI', 'CREATOR', 'KONTEN', 'PRODUCT', 'PLATFORM', 'LINK VIDEO', 'LINK POST', 'STATUS', 'NOTE'])
            .$rowXml(5, [46200, 'SABTU', 'RESTI', 'HAIR ROUTINE', 'HC', 'INSTAGRAM, TIKTOK, YT SHORT, FACEBOOK, SHOPPE', 'https://drive.google.com/vid1', 'https://www.instagram.com/p/DaDBg4STynZ/', 'POSTED', 'KOLABORASI INSTAGRAM'])
            .$rowXml(6, ['', '', 'MATTHEW', 'ALAT GYM KOTOR', 'FW', 'INSTAGRAM, TIKTOK', '', '', 'SCHEDULED', ''])
            .'</sheetData></worksheet>';

        $sheet2 = '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            .$rowXml(1, ['DATE POST', 'DATE PENGERJAAN', 'PLATFORM', 'CONTENT PILAR', 'CONTENT TYPE', 'PRODUK', 'HOOK', 'KEY MASSAGE', 'CTA (Call To Action)', 'SCRIPT LINK', 'VISUAL REFERENCE', 'VOICE OVER', 'ASSET NEDEED', 'APPROVAL STATUS', 'REVISI NOTES', 'CAPTION', 'LINK POST', 'STATUS'])
            .$rowXml(2, [46371, 46368, 'INSTAGRAM, TIKTOK, YT SHORT', 'EDUKASI, ENGAGEMENT', 'REEL', 'FW, SS', 'Muka lu kelihatan bersih, tapi yakin bersih?', 'Edukasi cuci muka yang lembut', 'Cek keranjang kuning', 'Scene 1: Hook depan cermin', 'https://vt.tiktok.com/ZSpyPt8FT/', 'VO narasi 15 detik', 'Botol FW + handuk putih', 'APPROVED', '', 'Mulai hari dengan wajah bersih', 'https://vt.tiktok.com/ZSpyPt8FT/', 'POSTED'])
            .'</sheetData></worksheet>';

        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet1);
        $zip->addFromString('xl/worksheets/sheet2.xml', $sheet2);
        $zip->close();

        return new UploadedFile($tmp, 'CALENDAR PLANNER FAHMI.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    public function test_all_karyawan_can_view_but_only_owner_or_granted_karyawan_can_edit(): void
    {
        ContentPlannerItem::query()->create([
            'post_date' => '2026-12-18',
            'creator_name' => 'MATTHEW',
            'title' => 'Routine Pagi',
            'products' => ['FW', 'SS'],
            'platforms' => ['INSTAGRAM', 'TIKTOK'],
            'content_pillars' => ['EDUKASI'],
            'content_type' => 'REEL',
            'status' => 'SCHEDULED',
        ]);

        // Karyawan tanpa izin tetap bisa melihat seluruh jadwal konten di NOT (read-only).
        $this->actingAs($this->user(UserRole::Karyawan))
            ->get('/tasks?mode=content')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('contentPlanner.can_edit', false)
                ->has('contentPlanner.items', 1)
                ->where('contentPlanner.items.0.creator_name', 'MATTHEW')
                ->where('contentPlanner.items.0.title', 'Routine Pagi'));

        // Owner selalu boleh mengelola.
        $this->actingAs($this->user(UserRole::Owner))
            ->get('/tasks?mode=content')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('contentPlanner.can_edit', true));

        // Karyawan yang diberi izin Admin juga boleh mengelola.
        $this->actingAs($this->user(UserRole::Karyawan, [Permission::ContentPlannerManage]))
            ->get('/tasks?mode=content')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('contentPlanner.can_edit', true));
    }

    public function test_karyawan_without_permission_cannot_mutate_content_planner(): void
    {
        $item = ContentPlannerItem::query()->create([
            'post_date' => '2026-12-18',
            'creator_name' => 'RESTI',
            'title' => 'Hair Routine',
            'status' => 'SCHEDULED',
        ]);

        $plainKaryawan = $this->user(UserRole::Karyawan);

        $this->actingAs($plainKaryawan)
            ->postJson('/tasks/content-planner/items', [
                'title' => 'Konten Ilegal',
            ])
            ->assertStatus(403)
            ->assertJsonPath('permission', Permission::ContentPlannerManage->value);

        $this->actingAs($plainKaryawan)
            ->patchJson("/tasks/content-planner/items/{$item->id}/status", [
                'status' => 'POSTED',
            ])
            ->assertStatus(403);

        $this->actingAs($plainKaryawan)
            ->deleteJson("/tasks/content-planner/items/{$item->id}")
            ->assertStatus(403);

        $this->actingAs($plainKaryawan)
            ->postJson('/tasks/content-planner/import', [
                'file' => $this->makePlannerWorkbook(),
            ])
            ->assertStatus(403);
    }

    public function test_granted_karyawan_and_owner_follow_content_planner_approval_and_posting_flow(): void
    {
        $fahmi = $this->user(UserRole::Karyawan, [Permission::ContentPlannerManage]);
        $owner = $this->user(UserRole::Owner);

        // 1. Karyawan berizin membuat jadwal + brief konten lengkap.
        $this->actingAs($fahmi)
            ->post('/tasks/content-planner/items', [
                'post_date' => '2026-12-20',
                'post_time' => '15:00',
                'work_date' => '2026-12-18',
                'creator_name' => 'EGI',
                'title' => 'Skin Barrier Education',
                'products' => ['FW', 'TS'],
                'platforms' => ['INSTAGRAM', 'TIKTOK', 'YT SHORT'],
                'content_pillars' => ['EDUKASI', 'ENGAGEMENT'],
                'content_type' => 'REEL',
                'hook' => 'Muka ketarik habis cuci muka? Ini salah pilih face wash!',
                'key_message' => 'Pilih face wash lembut dengan niacinamide.',
                'cta' => 'Cek keranjang kuning sekarang',
                'script_text' => 'Scene 1 -> pegang FW -> demonstrasi',
                'voice_over' => 'Jangan tunggu skin barrier rusak...',
                'asset_needed' => 'Botol FW dan cermin',
                'status' => 'SCHEDULE POST',
            ])
            ->assertRedirect();

        $item = ContentPlannerItem::query()->firstOrFail();
        $this->assertSame('EGI', $item->creator_name);
        $this->assertSame('15:00', $item->post_time);
        $this->assertSame($fahmi->id, $item->created_by);

        // 2. Owner menandai BUTUH REVISI dulu dengan catatan revisi.
        $this->actingAs($owner)
            ->patch("/tasks/content-planner/items/{$item->id}/status", [
                'approval_status' => 'BUTUH REVISI',
                'status' => 'BUTUH DIREVISI',
                'revision_notes' => 'Perbesar teks hook di 2 detik awal.',
            ])
            ->assertRedirect();

        $item->refresh();
        $this->assertSame('BUTUH REVISI', $item->approval_status);
        $this->assertSame('BUTUH DIREVISI', $item->status);

        // 3. Karyawan berizin menandai SUDAH DIREVISI, lalu Owner APPROVED & POSTED.
        $this->actingAs($fahmi)
            ->patch("/tasks/content-planner/items/{$item->id}/status", [
                'status' => 'SUDAH DIREVISI',
            ])
            ->assertRedirect();

        $this->actingAs($owner)
            ->patch("/tasks/content-planner/items/{$item->id}/status", [
                'approval_status' => 'APPROVED',
                'status' => 'POSTED',
                'post_link' => 'https://www.instagram.com/reel/JunsoExample/',
            ])
            ->assertRedirect();

        $item->refresh();
        $this->assertSame('APPROVED', $item->approval_status);
        $this->assertSame('POSTED', $item->status);
        $this->assertSame($owner->id, $item->approved_by);
        $this->assertSame('https://www.instagram.com/reel/JunsoExample/', $item->post_link);
        $this->assertGreaterThanOrEqual(4, ContentPlannerLog::query()->count());
    }

    public function test_excel_import_and_export_match_calendar_planner_fahmi_format(): void
    {
        $fahmi = $this->user(UserRole::Karyawan, [Permission::ContentPlannerManage]);
        $viewer = $this->user(UserRole::Karyawan);

        $this->actingAs($fahmi)
            ->post('/tasks/content-planner/import', [
                'file' => $this->makePlannerWorkbook(),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        // 2 item dari Kalender Posting (termasuk sub-baris yang mewarisi tanggal 46200 -> 2026-06-27) + 1 item dari Content Planner.
        $this->assertSame(3, ContentPlannerItem::query()->count());

        $resti = ContentPlannerItem::query()->where('creator_name', 'RESTI')->firstOrFail();
        $this->assertSame('2026-06-27', $resti->post_date?->toDateString());
        $this->assertSame(['HC'], $resti->products);
        $this->assertSame('POSTED', $resti->status);

        $matthew = ContentPlannerItem::query()->where('creator_name', 'MATTHEW')->firstOrFail();
        $this->assertSame('2026-06-27', $matthew->post_date?->toDateString());

        $planner = ContentPlannerItem::query()->where('source_sheet', 'planner')->firstOrFail();
        $this->assertSame('2026-12-15', $planner->post_date?->toDateString());
        $this->assertSame('2026-12-12', $planner->work_date?->toDateString());
        $this->assertSame('APPROVED', $planner->approval_status);
        $this->assertSame(['EDUKASI', 'ENGAGEMENT'], $planner->content_pillars);
        $this->assertSame(['FW', 'SS'], $planner->products);

        // Semua karyawan (termasuk yang tidak punya izin edit) tetap boleh melihat & mengunduh Excel rekap.
        $this->actingAs($viewer)
            ->get('/tasks/content-planner/export')
            ->assertOk();
    }
}
