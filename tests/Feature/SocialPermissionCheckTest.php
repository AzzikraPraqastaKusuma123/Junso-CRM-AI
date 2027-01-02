<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\CrmSetting;
use App\Models\SystemAlert;
use App\Models\User;
use App\Services\CrmSettingsService;
use App\Services\Social\MetaConnectionService;
use App\Services\Social\SocialErrorHint;
use App\Services\Social\ThreadsConnectionService;
use App\Services\Social\UploadPageService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SocialPermissionCheckTest extends TestCase
{
    use RefreshDatabase;

    private const IMPERSONATE = "Any of the pages_read_engagement, pages_manage_metadata, pages_read_user_content, pages_manage_ads, pages_show_list or pages_messaging permission(s) must be granted before impersonating a user's page.";

    private function user(UserRole $role): User
    {
        return User::query()->create([
            'name' => 'Uji '.$role->value,
            'email' => $role->value.'@izin.test',
            'role' => $role,
            'password' => 'IzinPass1234!',
        ]);
    }

    private function connectMeta(): void
    {
        app(CrmSettingsService::class)->update(['meta_app_id' => '123456789012345', 'meta_app_secret' => 'rahasia-meta']);
        CrmSetting::set('meta_connection', Crypt::encryptString((string) json_encode([
            'user_token' => 'user-token',
            'pages' => [['id' => 'PAGE_1', 'name' => 'Junso', 'token' => 'page-token', 'ig_id' => 'IG_1', 'ig_username' => 'junsoofficial']],
            'selected_page_id' => 'PAGE_1',
            'granted_scopes' => [],
            'connected_at' => now()->toIso8601String(),
        ])));
    }

    private function connectThreads(): void
    {
        CrmSetting::set('threads_connection', Crypt::encryptString((string) json_encode([
            'token' => 'threads-token',
            'user_id' => 'TH_1',
            'username' => 'junsoofficial',
            'expires_at' => now()->addDays(50)->toIso8601String(),
            'refreshed_at' => now()->toIso8601String(),
        ])));
    }

    public function test_cek_izin_meta_menemukan_halaman_yang_tidak_dicentang_dan_izin_yang_kurang(): void
    {
        $this->connectMeta();
        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'me/permissions')) {
                return Http::response(['data' => [
                    ['permission' => 'pages_show_list', 'status' => 'granted'],
                    ['permission' => 'pages_manage_posts', 'status' => 'declined'],
                ]]);
            }
            if (str_contains($url, 'me/accounts')) {
                return Http::response(['data' => [['id' => 'PAGE_LAIN', 'name' => 'Junso wave']]]);
            }
            if (str_contains($url, '/PAGE_1?')) {
                return Http::response(['error' => ['code' => 190, 'message' => self::IMPERSONATE]], 400);
            }

            return Http::response(['id' => 'IG_1', 'username' => 'junsoofficial']);
        });

        $res = $this->actingAs($this->user(UserRole::Administrator))->postJson('/settings/meta/check');

        $res->assertOk()->assertJsonPath('ok', false);
        $items = collect($res->json('items'))->keyBy('label');
        $this->assertFalse($items['Izin posting dari login Meta']['ok']);
        $this->assertStringContainsString('pages_manage_posts', $items['Izin posting dari login Meta']['detail']);
        $this->assertFalse($items['Halaman Junso dicentang saat login']['ok']);
        $this->assertFalse($items['Token Halaman Facebook']['ok']);
        $this->assertTrue($items['Instagram @junsoofficial']['ok']);
        $this->assertStringContainsString('Edit akses', (string) $res->json('hint'));
        $this->assertSame(['pages_show_list'], app(MetaConnectionService::class)->grantedScopes());
    }

    public function test_cek_izin_meta_lolos_bila_semua_izin_dan_halaman_ada(): void
    {
        $this->connectMeta();
        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'debug_token')) {
                return Http::response(['data' => ['is_valid' => true, 'granular_scopes' => [
                    ['scope' => 'pages_manage_posts', 'target_ids' => ['PAGE_1']],
                    ['scope' => 'instagram_content_publish', 'target_ids' => ['IG_1']],
                ]]]);
            }
            if (str_contains($url, 'me/permissions')) {
                return Http::response(['data' => array_map(fn (string $p): array => ['permission' => $p, 'status' => 'granted'], MetaConnectionService::PUBLISH_SCOPES)]);
            }
            if (str_contains($url, 'me/accounts')) {
                return Http::response(['data' => [['id' => 'PAGE_1', 'name' => 'Junso']]]);
            }

            return Http::response(['id' => 'X', 'name' => 'Junso']);
        });

        $this->actingAs($this->user(UserRole::Administrator))->postJson('/settings/meta/check')
            ->assertOk()->assertJsonPath('ok', true)->assertJsonPath('hint', null);
        Http::assertNotSent(fn (Request $r): bool => $r->method() !== 'GET');
    }

    public function test_cek_izin_threads_menjelaskan_api_access_blocked(): void
    {
        $this->connectThreads();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'threads_publishing_limit')) {
                return Http::response(['error' => ['code' => 200, 'message' => 'API access blocked.']], 403);
            }

            return Http::response(['id' => 'TH_1', 'username' => 'junsoofficial']);
        });

        $res = $this->actingAs($this->user(UserRole::Administrator))->postJson('/settings/threads/check');

        $res->assertOk()->assertJsonPath('ok', false);
        $this->assertSame(SocialErrorHint::APP_BLOCKED_HINT, $res->json('hint'));
        $this->assertTrue(collect($res->json('items'))->firstWhere('label', 'Token Threads')['ok']);
        $this->assertNotNull(app(ThreadsConnectionService::class)->problem());
    }

    public function test_cek_izin_khusus_administrator(): void
    {
        $owner = $this->user(UserRole::Owner);
        $this->actingAs($owner)->postJson('/settings/meta/check')->assertForbidden();
        $this->actingAs($owner)->postJson('/settings/threads/check')->assertForbidden();
    }

    public function test_cek_kesehatan_per_jam_mendeteksi_izin_halaman_hilang_dan_memberi_solusi(): void
    {
        $this->connectMeta();
        Http::fake(['*' => Http::response(['error' => ['code' => 190, 'message' => self::IMPERSONATE]], 400)]);

        $this->assertFalse(app(MetaConnectionService::class)->checkHealth());

        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), '/PAGE_1?'));
        $alert = SystemAlert::query()->where('code', MetaConnectionService::ALERT_INVALID)->first();
        $this->assertNotNull($alert);
        $this->assertStringContainsString('Solusi:', $alert->message);
    }

    public function test_pesan_gagal_lama_ditampilkan_dengan_langkah_perbaikan(): void
    {
        $this->assertStringContainsString('Solusi:', (string) SocialErrorHint::display('[Meta 190] '.self::IMPERSONATE));
        $this->assertStringContainsString('developers.facebook.com', (string) SocialErrorHint::display('[Threads 200] API access blocked.'));
        $this->assertSame('[Meta 1] Galat lain.', SocialErrorHint::display('[Meta 1] Galat lain.'));
        $once = (string) SocialErrorHint::display('[Threads 200] API access blocked.');
        $this->assertSame($once, SocialErrorHint::display($once));
    }

    public function test_aplikasi_meta_diblokir_dikenali_dan_ditandai_sampai_cek_berhasil(): void
    {
        $this->connectMeta();
        $this->connectThreads();
        $blocked = ['error' => ['message' => 'API access blocked.', 'type' => 'OAuthException', 'code' => 200, 'error_subcode' => 5258005]];
        $isBlocked = true;
        Http::fake(function () use (&$isBlocked, $blocked) {
            return $isBlocked
                ? Http::response($blocked, 400)
                : Http::response(['id' => 'PAGE_1', 'name' => 'Junso', 'data' => [['quota_usage' => 0]]]);
        });
        $admin = $this->user(UserRole::Administrator);

        $res = $this->actingAs($admin)->postJson('/settings/meta/check')->assertOk();
        $res->assertJsonPath('ok', false)->assertJsonPath('hint', SocialErrorHint::APP_BLOCKED_HINT);
        $this->assertCount(1, $res->json('items'));
        $this->assertStringContainsString('5258005', (string) $res->json('items.0.detail'));

        $meta = app(MetaConnectionService::class);
        $this->assertNotNull($meta->problem());
        $alert = SystemAlert::query()->where('code', MetaConnectionService::ALERT_INVALID)->first();
        $this->assertSame('Aplikasi Meta diblokir Meta', $alert?->title);

        $data = app(UploadPageService::class)->data(\Illuminate\Http\Request::create('/tasks')->setUserResolver(fn () => $admin));
        $this->assertNotNull($data['connections']['facebook']['problem']);
        $this->assertNotNull($data['connections']['instagram']['problem']);

        $this->assertFalse(app(ThreadsConnectionService::class)->checkHealth());
        $this->assertNotNull(app(ThreadsConnectionService::class)->problem());

        // Setelah blokir dibuka, cek per jam menghapus tanda dan menutup alarm.
        $isBlocked = false;
        $this->assertTrue($meta->checkHealth());
        $this->assertNull($meta->problem());
        $this->assertTrue(app(ThreadsConnectionService::class)->checkHealth());
        $this->assertNull(app(ThreadsConnectionService::class)->problem());
        $this->assertSame(0, SystemAlert::query()->where('code', MetaConnectionService::ALERT_INVALID)->where('status', SystemAlert::STATUS_OPEN)->count());
    }

    public function test_login_meta_langsung_diuji_dan_ditolak_bila_token_halaman_bermasalah(): void
    {
        app(CrmSettingsService::class)->update(['meta_app_id' => '123456789012345', 'meta_app_secret' => 'rahasia-meta']);
        $admin = $this->user(UserRole::Administrator);
        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'oauth/access_token')) {
                return Http::response(['access_token' => 'tok', 'expires_in' => 5183944]);
            }
            if (str_contains($url, 'me/accounts')) {
                return Http::response(['data' => [['id' => 'PAGE_1', 'name' => 'Junso', 'access_token' => 'page-tok']]]);
            }
            if (str_contains($url, 'instagram_business_account')) {
                return Http::response(['instagram_business_account' => ['id' => 'IG_1', 'username' => 'junsoofficial']]);
            }
            if (str_contains($url, 'me/permissions')) {
                return Http::response(['data' => []]);
            }

            return Http::response(['error' => ['code' => 190, 'message' => self::IMPERSONATE]], 400);
        });

        $this->actingAs($admin)->withSession(['meta_oauth_state' => 'abc'])
            ->get('/settings/meta/callback?state=abc&code=kode')
            ->assertRedirect(route('settings.index'))
            ->assertSessionHas('error', fn (string $m): bool => str_contains($m, 'Meta menolak token Halaman') && str_contains($m, 'Solusi:'));
    }

    public function test_detak_cron_melapor_bila_cron_sempat_berhenti(): void
    {
        CrmSetting::set('scheduler_last_heartbeat_at', now()->subHours(23)->toIso8601String());
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === 'crm:scheduler-heartbeat');
        $this->assertNotNull($event);
        $event->run(app());

        $alert = SystemAlert::query()->where('code', 'scheduler.gap')->first();
        $this->assertNotNull($alert);
        $this->assertStringContainsString('23 jam', $alert->title);
        $this->assertStringContainsString('bintang', $alert->message);

        // Detak normal tiap menit tidak membuat alarm baru.
        $event->run(app());
        $this->assertSame(1, (int) SystemAlert::query()->where('code', 'scheduler.gap')->value('occurrences'));
    }

    public function test_crm_lokal_menahan_login_meta_dan_threads_sampai_dikonfirmasi(): void
    {
        $this->connectMeta();
        config(['services.threads.app_id' => '777', 'services.threads.app_secret' => 'rahasia-threads']);
        $admin = $this->user(UserRole::Administrator);
        $this->app['env'] = 'local';

        $this->actingAs($admin)->get('/settings/meta/connect')->assertRedirect(route('settings.index'))->assertSessionHas('error');
        $this->actingAs($admin)->get('/agen/jadwal/threads/connect')->assertRedirect(route('settings.index'))->assertSessionHas('error');

        $meta = $this->actingAs($admin)->get('/settings/meta/connect?confirm_local=1');
        $this->assertStringStartsWith('https://www.facebook.com/', (string) $meta->headers->get('Location'));
        $threads = $this->actingAs($admin)->get('/agen/jadwal/threads/connect?confirm_local=1');
        $this->assertStringStartsWith('https://threads.net/oauth/authorize?', (string) $threads->headers->get('Location'));
    }
}
