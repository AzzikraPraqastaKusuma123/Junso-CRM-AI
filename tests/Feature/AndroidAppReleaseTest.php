<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class AndroidAppReleaseTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role, string $email): User
    {
        return User::query()->create([
            'name' => ucfirst($role->value).' Uji',
            'email' => $email,
            'role' => $role,
            'password' => 'Rahasia1234',
            'is_active' => true,
        ]);
    }

    /** AndroidManifest.xml biner minimal berisi package, versionCode, dan versionName. */
    private function binaryManifest(string $package, int $versionCode, string $versionName): string
    {
        $strings = ['versionCode', 'versionName', 'package', 'manifest', $package, $versionName];
        $data = '';
        $offsets = [];
        foreach ($strings as $s) {
            $offsets[] = strlen($data);
            $data .= pack('v', strlen($s)).mb_convert_encoding($s, 'UTF-16LE', 'UTF-8').pack('v', 0);
        }
        $data .= str_repeat("\0", (4 - strlen($data) % 4) % 4);
        $poolBody = pack('V*', ...$offsets).$data;
        $pool = pack('vvVVVVVV', 0x0001, 28, 28 + strlen($poolBody), count($strings), 0, 0, 28 + 4 * count($strings), 0).$poolBody;

        $resMap = pack('vvV', 0x0180, 8, 16).pack('VV', 0x0101021B, 0x0101021C);

        $attr = fn (int $name, int $raw, int $type, int $value): string => pack('VVVvCCV', 0xFFFFFFFF, $name, $raw, 8, 0, $type, $value);
        $attrs = $attr(0, 0xFFFFFFFF, 0x10, $versionCode).$attr(1, 5, 0x03, 5).$attr(2, 4, 0x03, 4);
        $element = pack('vvV', 0x0102, 16, 36 + strlen($attrs)).pack('VV', 1, 0xFFFFFFFF)
            .pack('VVvvvvvv', 0xFFFFFFFF, 3, 20, 20, 3, 0, 0, 0).$attrs;

        $body = $pool.$resMap.$element;

        return pack('vvV', 0x0003, 8, 8 + strlen($body)).$body;
    }

    private function fakeApk(string $package, int $versionCode, string $versionName): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'apk');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('AndroidManifest.xml', $this->binaryManifest($package, $versionCode, $versionName));
        $zip->addFromString('classes.dex', 'dex');
        $zip->close();

        return new UploadedFile($path, 'app-release.apk', 'application/vnd.android.package-archive', null, true);
    }

    public function test_admin_uploads_apk_and_team_sees_and_downloads_the_new_version(): void
    {
        Storage::fake('local');
        $admin = $this->user(UserRole::Administrator, 'admin-apk@junso.id');
        $karyawan = $this->user(UserRole::Karyawan, 'staff-apk@junso.id');

        $this->actingAs($karyawan)->getJson('/app/android/latest')->assertOk()->assertJson(['available' => false]);

        $this->actingAs($admin)
            ->post('/app/android', ['apk' => $this->fakeApk('id.junso.notapp', 12, '1.2.5'), 'notes' => 'Notifikasi lebih lengkap.'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->actingAs($karyawan)->getJson('/app/android/latest?package=id.junso.notapp')
            ->assertOk()
            ->assertJson([
                'available' => true,
                'version_code' => 12,
                'version_name' => '1.2.5',
                'notes' => 'Notifikasi lebih lengkap.',
            ])
            ->assertJsonStructure(['sha256', 'size', 'download_url']);

        $download = $this->actingAs($karyawan)->get('/app/android/download?package=id.junso.notapp');
        $download->assertOk();
        $this->assertSame('application/vnd.android.package-archive', $download->headers->get('Content-Type'));

        $this->assertDatabaseHas('activity_events', ['action' => 'android_app.release', 'module' => 'Aplikasi Android']);
    }

    public function test_older_or_foreign_apk_is_rejected_and_only_admin_can_upload(): void
    {
        Storage::fake('local');
        $admin = $this->user(UserRole::Administrator, 'admin-apk2@junso.id');
        $owner = $this->user(UserRole::Owner, 'owner-apk2@junso.id');

        $this->actingAs($owner)
            ->post('/app/android', ['apk' => $this->fakeApk('id.junso.notapp', 12, '1.2.5')])
            ->assertForbidden();

        $this->actingAs($admin)->post('/app/android', ['apk' => $this->fakeApk('id.junso.notapp', 12, '1.2.5')])->assertSessionHas('success');

        $this->actingAs($admin)
            ->post('/app/android', ['apk' => $this->fakeApk('id.junso.notapp', 12, '1.2.5')])
            ->assertSessionHasErrors('apk');

        $this->actingAs($admin)
            ->post('/app/android', ['apk' => $this->fakeApk('com.contoh.lain', 99, '9.9')])
            ->assertSessionHasErrors('apk');

        $this->actingAs($admin)->getJson('/app/android/latest')->assertJson(['version_code' => 12]);
    }

    public function test_bundled_apk_syncs_when_empty_and_never_downgrades_newer_release(): void
    {
        Storage::fake('local');

        $service = app(\App\Services\AndroidApp\AndroidAppReleaseService::class);
        $this->assertTrue($service->syncBundledRelease());

        $latest = $service->latest('id.junso.notapp');
        $this->assertNotNull($latest);
        $this->assertGreaterThanOrEqual(16, (int) $latest['version_code']);
        $this->assertSame('CRM Junso', $latest['label']);

        // Calling sync again on the same version must be a no-op.
        $this->assertFalse($service->syncBundledRelease());

        // Uploading a newer version must never be downgraded by bundled sync.
        $admin = $this->user(UserRole::Administrator, 'admin-apk3@junso.id');
        $this->actingAs($admin)
            ->post('/app/android', ['apk' => $this->fakeApk('id.junso.notapp', 99, '2.0.0')])
            ->assertSessionHas('success');

        $this->assertFalse($service->syncBundledRelease());
        $this->assertSame(99, (int) ($service->latest('id.junso.notapp')['version_code'] ?? 0));
    }
}
