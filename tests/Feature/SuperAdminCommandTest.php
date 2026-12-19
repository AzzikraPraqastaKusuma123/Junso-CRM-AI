<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\SuperAdmin\Vault;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Superadmin CMD: kunci rahasia, ganti sandi, nonaktif/aktif, hapus data, dan
 * penjaga database toko. Perintah tutup/buka aplikasi (mode perawatan) sengaja
 * TIDAK diuji di sini agar tidak menyentuh storage/framework server yang berjalan.
 */
class SuperAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $vaultDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->vaultDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'sa_'.uniqid();
        config(['superadmin.path' => $this->vaultDir]);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->vaultDir)) {
            File::deleteDirectory($this->vaultDir);
        }

        parent::tearDown();
    }

    private function setKey(string $key = 'kunci-rahasia-123'): void
    {
        app(Vault::class)->setKey($key);
    }

    public function test_setup_menyimpan_kunci(): void
    {
        $this->artisan('super:setup')
            ->expectsQuestion('Kunci baru superadmin (minimal 8 karakter)', 'kunci-baru-999')
            ->expectsQuestion('Ulangi kunci baru', 'kunci-baru-999')
            ->assertSuccessful();

        $this->assertTrue(app(Vault::class)->verify('kunci-baru-999'));
    }

    public function test_setup_tolak_kunci_pendek(): void
    {
        $this->artisan('super:setup')
            ->expectsQuestion('Kunci baru superadmin (minimal 8 karakter)', 'pendek')
            ->assertFailed();

        $this->assertFalse(app(Vault::class)->isConfigured());
    }

    public function test_perintah_minta_kunci_benar(): void
    {
        $this->setKey();
        $user = User::factory()->create(['is_active' => true]);

        $this->artisan('super:disable', ['user' => (string) $user->id])
            ->expectsQuestion('Masukkan kunci superadmin', 'kunci-salah')
            ->assertFailed();

        $this->assertTrue($user->fresh()->is_active);
    }

    public function test_ganti_sandi_pengguna(): void
    {
        $this->setKey();
        $user = User::factory()->create(['email' => 'budi@contoh.test']);

        $this->artisan('super:password', ['user' => 'budi@contoh.test'])
            ->expectsQuestion('Masukkan kunci superadmin', 'kunci-rahasia-123')
            ->expectsQuestion('Kata sandi baru untuk budi@contoh.test (minimal 8 karakter)', 'sandi-baru-123')
            ->expectsQuestion('Ulangi kata sandi baru', 'sandi-baru-123')
            ->assertSuccessful();

        $this->assertTrue(Hash::check('sandi-baru-123', $user->fresh()->password));
    }

    public function test_nonaktif_dan_aktif_satu_pengguna(): void
    {
        $this->setKey();
        $user = User::factory()->create(['is_active' => true]);

        $this->artisan('super:disable', ['user' => (string) $user->id])
            ->expectsQuestion('Masukkan kunci superadmin', 'kunci-rahasia-123')
            ->assertSuccessful();
        $this->assertFalse($user->fresh()->is_active);

        $this->artisan('super:enable', ['user' => (string) $user->id])
            ->expectsQuestion('Masukkan kunci superadmin', 'kunci-rahasia-123')
            ->assertSuccessful();
        $this->assertTrue($user->fresh()->is_active);
    }

    public function test_nonaktif_semua_lalu_aktif_semua(): void
    {
        $this->setKey();
        User::factory()->count(3)->create(['is_active' => true]);

        $this->artisan('super:disable', ['--all' => true])
            ->expectsQuestion('Masukkan kunci superadmin', 'kunci-rahasia-123')
            ->expectsQuestion('Ketik NONAKTIFKAN SEMUA untuk melanjutkan', 'NONAKTIFKAN SEMUA')
            ->assertSuccessful();
        $this->assertSame(0, User::where('is_active', true)->count());

        $this->artisan('super:enable', ['--all' => true])
            ->expectsQuestion('Masukkan kunci superadmin', 'kunci-rahasia-123')
            ->assertSuccessful();
        $this->assertSame(3, User::where('is_active', true)->count());
    }

    public function test_wipe_mengosongkan_data_tapi_struktur_tetap(): void
    {
        $this->setKey();
        User::factory()->count(2)->create();

        $backupDir = storage_path('app/private/backups');
        $before = is_dir($backupDir) ? (glob($backupDir.'/*') ?: []) : [];

        $this->artisan('super:wipe')
            ->expectsQuestion('Masukkan kunci superadmin', 'kunci-rahasia-123')
            ->expectsQuestion('Ketik HAPUS SEMUA DATA untuk melanjutkan', 'HAPUS SEMUA DATA')
            ->assertSuccessful();

        $this->assertTrue(Schema::hasTable('users'));
        $this->assertSame(0, User::count());

        // Bersihkan file cadangan yang terbentuk selama tes.
        $after = is_dir($backupDir) ? (glob($backupDir.'/*') ?: []) : [];
        foreach (array_diff($after, $before) as $file) {
            @unlink($file);
        }
    }

    public function test_penjaga_tolak_database_toko(): void
    {
        $default = config('database.default');
        config(["database.connections.{$default}.database" => 'u142874782_shop']);

        $this->expectException(RuntimeException::class);
        app(Vault::class)->assertNotStoreDatabase();
    }

    public function test_catatan_tindakan_tercatat(): void
    {
        $this->setKey();
        $user = User::factory()->create(['is_active' => true]);

        $this->artisan('super:disable', ['user' => (string) $user->id])
            ->expectsQuestion('Masukkan kunci superadmin', 'kunci-rahasia-123')
            ->assertSuccessful();

        $log = app(Vault::class)->readAudit();
        $this->assertNotEmpty($log);
        $this->assertStringContainsString('NONAKTIF', implode("\n", $log));
    }
}
