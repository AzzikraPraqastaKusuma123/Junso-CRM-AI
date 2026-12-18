<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\DatabaseBackupService;
use App\Support\CleanText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

class BackupAndCleanTextTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $created = [];

    protected function tearDown(): void
    {
        $dir = app(DatabaseBackupService::class)->directory();
        foreach ($this->created as $name) {
            File::delete($dir.DIRECTORY_SEPARATOR.$name);
        }
        parent::tearDown();
    }

    private function user(UserRole $role, string $email): User
    {
        return User::query()->create([
            'name' => 'User '.$role->value,
            'email' => $email,
            'role' => $role,
            'password' => 'Rahasia1234',
            'is_active' => true,
        ]);
    }

    public function test_ai_text_is_cleaned_from_ampersands_parentheses_and_broken_glyphs(): void
    {
        $this->assertSame('## Performa Marketing dan Konten', CleanText::polish('## Performa Marketing & Konten'));
        $this->assertSame('Halo dunia', CleanText::polish('Halo ྟdunia'));
        $this->assertTrue(CleanText::hasForeignGlyphs('Konྟen'));
        $this->assertFalse(CleanText::hasForeignGlyphs('Penjualan naik 12% 🚀'));
        $this->assertSame('**0 pesanan**, **0 pcs**.', CleanText::polish('**0 pesanan** (**0 pcs**).'));
        $this->assertSame('Omzet (Rp) naik', CleanText::polish('Omzet (Rp) naik'));
        $this->assertSame('Lihat [panduan](https://junso.id/a)', CleanText::polish('Lihat [panduan](https://junso.id/a)'));
    }

    public function test_only_administrator_can_open_backup_page(): void
    {
        $owner = $this->user(UserRole::Owner, 'owner-bk@junso.id');
        $staff = $this->user(UserRole::Karyawan, 'staf-bk@junso.id');
        $admin = $this->user(UserRole::Administrator, 'admin-bk@junso.id');

        $this->actingAs($owner)->get('/admin/backups')->assertForbidden();
        $this->actingAs($staff)->post('/admin/backups', ['type' => 'database'])->assertForbidden();
        $this->actingAs($admin)->get('/admin/backups')->assertOk();
    }

    public function test_admin_creates_full_backup_with_database_and_restore_guide(): void
    {
        $admin = $this->user(UserRole::Administrator, 'admin-full@junso.id');
        $service = app(DatabaseBackupService::class);
        $before = array_column($service->listBackups(), 'filename');

        $this->actingAs($admin)->post('/admin/backups', ['type' => 'lengkap'])
            ->assertSessionHas('success');

        $new = array_values(array_diff(array_column($service->listBackups(), 'filename'), $before));
        $this->created = $new;
        $zipName = collect($new)->first(fn ($n) => str_ends_with($n, '.zip'));
        $this->assertNotNull($zipName);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($service->resolveBackupPath($zipName)) === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();

        $this->assertContains('PETUNJUK-PEMULIHAN.txt', $names);
        $this->assertNotEmpty(array_filter($names, fn ($n) => str_starts_with($n, 'database/') && str_ends_with($n, '.sql.gz')));
        // Folder backup tidak ikut masuk ZIP (tidak membengkak berulang).
        $this->assertEmpty(array_filter($names, fn ($n) => str_contains($n, 'files/private/backups/')));

        $this->actingAs($admin)->get('/admin/backups/'.$zipName)->assertOk();

        // Buat & unduh backup SQL polos siap impor phpMyAdmin.
        $this->actingAs($admin)->post('/admin/backups', ['type' => 'sql'])
            ->assertSessionHas('success');
        $afterSql = array_values(array_diff(array_column($service->listBackups(), 'filename'), $before));
        $this->created = $afterSql;
        $sqlName = collect($afterSql)->first(fn ($n) => str_ends_with($n, '.sql'));
        $this->assertNotNull($sqlName);
        $this->actingAs($admin)->get('/admin/backups/'.$sqlName)->assertOk();
    }
}
