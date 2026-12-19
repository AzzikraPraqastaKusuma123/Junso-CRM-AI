<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\AppRunLogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminRunLogTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner;

    private User $karyawan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::query()->create([
            'name' => 'Admin Test',
            'email' => 'admin-log@example.test',
            'role' => UserRole::Administrator,
            'password' => 'Rahasia1234',
        ]);
        $this->owner = User::query()->create([
            'name' => 'Owner Test',
            'email' => 'owner-log@example.test',
            'role' => UserRole::Owner,
            'password' => 'Rahasia1234',
        ]);
        $this->karyawan = User::query()->create([
            'name' => 'Karyawan Test',
            'email' => 'staf-log@example.test',
            'role' => UserRole::Karyawan,
            'password' => 'Rahasia1234',
        ]);
    }

    public function test_only_administrator_can_access_run_logs_endpoints(): void
    {
        foreach ([$this->owner, $this->karyawan] as $nonAdmin) {
            $this->actingAs($nonAdmin)->get('/admin/run-logs')->assertForbidden();
            $this->actingAs($nonAdmin)->getJson('/admin/run-logs/live')->assertForbidden();
            $this->actingAs($nonAdmin)->post('/admin/run-logs/clear')->assertForbidden();
            $this->actingAs($nonAdmin)->get('/admin/run-logs/download')->assertForbidden();
        }

        $this->actingAs($this->admin)
            ->get('/admin/run-logs')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/run-logs')
                ->has('snapshot.runtime.php_version')
                ->has('snapshot.runtime.laravel_version')
                ->has('snapshot.schedules')
            );

        $this->actingAs($this->admin)
            ->getJson('/admin/run-logs/live')
            ->assertOk()
            ->assertJsonStructure([
                'runtime' => ['app_env', 'php_version', 'laravel_version', 'db_ok', 'scheduler_healthy'],
                'summary' => ['total', 'errors', 'warnings', 'infos'],
                'entries',
                'recent_syncs',
                'recent_activities',
                'schedules',
            ]);
    }

    public function test_log_parser_filters_testing_env_redacts_secrets_and_clears_selected_log_safely(): void
    {
        $tempName = 'phpunit-runlog-test.log';
        $tempPath = storage_path('logs/'.$tempName);

        $sample = implode("\n", [
            '[2026-12-19 08:00:01] production.ERROR: Gagal panggil API Authorization: Bearer secret_tok_999 {"password":"MySecretPassword","api_key":"sk-123456"}',
            '#0 /app/Test.php(12): run()',
            '[2026-12-19 08:01:02] testing.WARNING: Pesan uji coba internal tidak boleh muncul di filter runtime',
            '[2026-12-19 08:02:03] production.INFO: Sinkronisasi selesai APP_KEY=base64:ABCDEFGHIJKLMNOPQRSTUVWXYZ123456==',
        ])."\n";

        file_put_contents($tempPath, $sample);

        try {
            $svc = app(AppRunLogService::class);

            // Filter default "runtime" menyembunyikan entri testing & menyensor rahasia
            $snap = $svc->buildSnapshot(level: 'all', env: 'runtime', search: '', file: $tempName);
            $this->assertSame($tempName, $snap['selected_file']);
            $this->assertSame(2, $snap['total_matched']);
            $this->assertSame(1, $snap['summary']['testing_hidden']);

            $joined = json_encode($snap['entries']);
            $this->assertIsString($joined);
            $this->assertStringNotContainsString('secret_tok_999', $joined);
            $this->assertStringNotContainsString('MySecretPassword', $joined);
            $this->assertStringNotContainsString('sk-123456', $joined);
            $this->assertStringNotContainsString('ABCDEFGHIJKLMNOPQRSTUVWXYZ123456', $joined);
            $this->assertStringContainsString('[REDACTED]', $joined);

            // Unduh file log tersensor
            $dl = $this->actingAs($this->admin)->get('/admin/run-logs/download?file='.$tempName);
            $dl->assertOk();
            $this->assertStringNotContainsString('secret_tok_999', (string) $dl->getContent());

            // Bersihkan file log uji via endpoint POST /admin/run-logs/clear
            $this->actingAs($this->admin)
                ->post('/admin/run-logs/clear', ['file' => $tempName])
                ->assertRedirect();
            $this->assertSame('', (string) file_get_contents($tempPath));
        } finally {
            @unlink($tempPath);
        }
    }
}
