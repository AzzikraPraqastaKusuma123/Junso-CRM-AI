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

    public function test_usir_semua_sesi(): void
    {
        $this->setKey();
        \Illuminate\Support\Facades\DB::table('sessions')->insert([
            ['id' => 'sesi-a', 'user_id' => 1, 'ip_address' => '1.1.1.1', 'user_agent' => 'uji', 'payload' => '', 'last_activity' => time()],
            ['id' => 'sesi-b', 'user_id' => 2, 'ip_address' => '2.2.2.2', 'user_agent' => 'uji', 'payload' => '', 'last_activity' => time()],
        ]);

        $this->artisan('super:logout', ['--all' => true])
            ->expectsQuestion('Masukkan kunci superadmin', 'kunci-rahasia-123')
            ->assertSuccessful();

        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('sessions')->count());
    }

    public function test_bekukan_lalu_cairkan_memulihkan_keadaan_semula(): void
    {
        $this->setKey();
        $aktif = User::factory()->count(2)->create(['is_active' => true]);
        $sudahNonaktif = User::factory()->create(['is_active' => false]);

        $this->artisan('super:freeze')
            ->expectsQuestion('Masukkan kunci superadmin', 'kunci-rahasia-123')
            ->assertSuccessful();
        $this->assertSame(0, User::where('is_active', true)->count());
        $this->assertTrue(app(Vault::class)->isFrozen());

        $this->artisan('super:unfreeze')
            ->expectsQuestion('Masukkan kunci superadmin', 'kunci-rahasia-123')
            ->assertSuccessful();

        // Hanya yang tadinya aktif yang pulih; yang sengaja nonaktif tetap nonaktif.
        $this->assertTrue($aktif[0]->fresh()->is_active);
        $this->assertTrue($aktif[1]->fresh()->is_active);
        $this->assertFalse($sudahNonaktif->fresh()->is_active);
        $this->assertFalse(app(Vault::class)->isFrozen());
    }

    public function test_mode_baca_saja_nyala_dan_mati(): void
    {
        $this->setKey();

        $this->artisan('super:readonly', ['catatan' => 'sedang pemeliharaan'])
            ->expectsQuestion('Masukkan kunci superadmin', 'kunci-rahasia-123')
            ->assertSuccessful();
        $this->assertTrue(app(Vault::class)->isReadOnly());

        $this->artisan('super:write')
            ->expectsQuestion('Masukkan kunci superadmin', 'kunci-rahasia-123')
            ->assertSuccessful();
        $this->assertFalse(app(Vault::class)->isReadOnly());
    }

    public function test_kunci_kedua_wajib_untuk_wipe(): void
    {
        $this->setKey();
        app(Vault::class)->setSecondKey('kunci-kedua-xyz');
        User::factory()->count(2)->create();

        $this->artisan('super:wipe', ['--no-backup' => true])
            ->expectsQuestion('Masukkan kunci superadmin', 'kunci-rahasia-123')
            ->expectsQuestion('Ketik HAPUS SEMUA DATA untuk melanjutkan', 'HAPUS SEMUA DATA')
            ->expectsQuestion('Masukkan kunci kedua (penjaga tindakan merusak)', 'salah')
            ->assertFailed();
        $this->assertSame(2, User::count());

        $this->artisan('super:wipe', ['--no-backup' => true])
            ->expectsQuestion('Masukkan kunci superadmin', 'kunci-rahasia-123')
            ->expectsQuestion('Ketik HAPUS SEMUA DATA untuk melanjutkan', 'HAPUS SEMUA DATA')
            ->expectsQuestion('Masukkan kunci kedua (penjaga tindakan merusak)', 'kunci-kedua-xyz')
            ->assertSuccessful();
        $this->assertSame(0, User::count());
    }

    public function test_verify_log_mendeteksi_catatan_diubah(): void
    {
        $this->setKey();
        $vault = app(Vault::class);
        $vault->audit('UJI_SATU', 'a');
        $vault->audit('UJI_DUA', 'b');
        $vault->audit('UJI_TIGA', 'c');

        $this->assertSame([], $vault->verifyAudit());

        // Ubah diam-diam isi satu baris.
        $isi = (string) File::get($vault->auditPath());
        File::put($vault->auditPath(), str_replace('UJI_DUA', 'UJI_PALSU', $isi));

        $this->assertNotEmpty($vault->verifyAudit());
    }

    public function test_pulihkan_mengembalikan_data_dari_cadangan(): void
    {
        $this->setKey();
        User::factory()->create(['email' => 'tetap@contoh.test']);
        $res = app(\App\Services\DatabaseBackupService::class)->createBackup();

        User::query()->delete();
        $this->assertSame(0, User::count());

        $this->artisan('super:restore', ['file' => $res['filename'], '--no-backup' => true])
            ->expectsQuestion('Masukkan kunci superadmin', 'kunci-rahasia-123')
            ->expectsQuestion('Ketik PULIHKAN DATA untuk melanjutkan', 'PULIHKAN DATA')
            ->assertSuccessful();

        $this->assertSame(1, User::where('email', 'tetap@contoh.test')->count());

        @unlink(storage_path('app/private/backups/'.$res['filename']));
    }

    public function test_jeda_anti_tebak_mengunci_setelah_salah_berulang(): void
    {
        $this->setKey();
        $vault = app(Vault::class);

        $this->assertNull($vault->lockedFor());
        for ($i = 0; $i < Vault::MAX_ATTEMPTS; $i++) {
            $vault->recordFailedAttempt();
        }
        $this->assertNotNull($vault->lockedFor());

        // Saat terkunci, perintah ditolak tanpa menanyakan kunci.
        $this->artisan('super:status')->assertFailed();
    }
}
