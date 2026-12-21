<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Buka setiap halaman sebagai Admin, Owner, dan Karyawan: tidak boleh ada yang error 500. */
class RoleSmokeTest extends TestCase
{
    use RefreshDatabase;

    /** Rute yang bukan halaman biasa: unduhan, aliran data, webhook, dan berkas. */
    private const SKIP = ['logout', 'storage', 'webhooks', 'export', 'download', 'stream', 'sanctum', '_ignition', 'not-app/push', 'f/'];

    public function test_every_page_opens_for_every_role_without_server_error(): void
    {
        Http::fake();

        $uris = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => in_array('GET', $r->methods(), true))
            ->map(fn ($r) => $r->uri())
            ->reject(fn (string $uri) => str_contains($uri, '{'))
            ->reject(fn (string $uri) => Str::contains($uri, self::SKIP))
            ->unique()
            ->values();

        $failures = [];
        foreach ([UserRole::Administrator, UserRole::Owner, UserRole::Karyawan] as $role) {
            $user = User::query()->create([
                'name' => 'Uji '.$role->label(),
                'email' => $role->value.'@smoke.test',
                'role' => $role,
                'password' => 'Rahasia1234',
            ]);

            foreach ($uris as $uri) {
                $response = $this->actingAs($user)->get('/'.ltrim($uri, '/'));
                if ($response->getStatusCode() >= 500) {
                    $failures[] = $role->label().' /'.$uri.' -> '.$response->getStatusCode().' '.Str::limit((string) $response->exception?->getMessage(), 160);
                }
            }
        }

        $this->assertGreaterThan(30, $uris->count());
        $this->assertSame([], $failures, "Halaman error:\n".implode("\n", $failures));
    }
}
