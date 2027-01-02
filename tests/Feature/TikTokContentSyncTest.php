<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ContentPost;
use App\Models\User;
use App\Services\CrmSettingsService;
use App\Services\TikTokContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TikTokContentSyncTest extends TestCase
{
    use RefreshDatabase;

    private function configure(): void
    {
        app(CrmSettingsService::class)->update([
            'tiktok_content_client_key' => 'ck_test',
            'tiktok_content_client_secret' => 'cs_test',
        ]);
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

    /**
     * @param  list<array<string, mixed>>  $pages
     */
    private function fakeTikTok(array $pages, array &$tokenCalls = []): void
    {
        $page = 0;
        Http::fake(function (Request $request) use ($pages, &$page, &$tokenCalls) {
            if (str_contains($request->url(), '/oauth/token/')) {
                $tokenCalls[] = $request->data();
                $n = count($tokenCalls);

                return Http::response([
                    'access_token' => 'at_'.$n,
                    'refresh_token' => 'rt_'.$n,
                    'open_id' => 'open_1',
                    'scope' => 'user.info.basic,video.list',
                    'expires_in' => 7200,
                    'refresh_expires_in' => 15552000,
                ]);
            }
            if (str_contains($request->url(), '/user/info/')) {
                return Http::response(['data' => ['user' => ['display_name' => 'Junso Official']], 'error' => ['code' => 'ok']]);
            }
            if (str_contains($request->url(), '/video/list/')) {
                $data = $pages[$page] ?? ['videos' => [], 'has_more' => false];
                $page++;

                return Http::response(['data' => $data, 'error' => ['code' => 'ok', 'message' => '']]);
            }

            return Http::response([], 404);
        });
    }

    public function test_connect_and_sync_merges_organic_videos_with_tiktok_shop_rows(): void
    {
        $this->configure();

        // Video yang sudah ada dari TikTok Shop: judul, klik & GMV toko harus tetap.
        ContentPost::query()->create([
            'platform' => 'tiktok',
            'external_id' => '7300000000000000001',
            'title' => 'Review kaos Junso',
            'url' => 'https://www.tiktok.com/@junso/video/7300000000000000001',
            'posted_at' => now()->subDays(3),
            'views' => 5000,
            'likes' => 100,
            'product_clicks' => 120,
            'orders_count' => 7,
            'gmv' => 700000,
            'source' => 'api',
            'account_type' => 'official',
            'pillar' => 'lainnya',
        ]);

        $tokenCalls = [];
        $this->fakeTikTok([
            [
                'videos' => [
                    ['id' => '7300000000000000001', 'title' => '', 'video_description' => 'deskripsi lain', 'create_time' => now()->subDays(3)->getTimestamp(), 'view_count' => 8000, 'like_count' => 90, 'comment_count' => 12, 'share_count' => 4, 'cover_image_url' => 'https://p16.tiktokcdn.com/c1.jpg', 'share_url' => 'https://www.tiktok.com/@junso/video/7300000000000000001?x=1'],
                ],
                'cursor' => 1700000000000,
                'has_more' => true,
            ],
            [
                'videos' => [
                    ['id' => '7300000000000000002', 'title' => 'Behind the scene  produksi', 'create_time' => now()->subDays(5)->getTimestamp(), 'view_count' => 2500, 'like_count' => 300, 'comment_count' => 20, 'share_count' => 9, 'share_url' => 'https://www.tiktok.com/@junso/video/7300000000000000002'],
                ],
                'cursor' => 1690000000000,
                'has_more' => false,
            ],
        ], $tokenCalls);

        $service = app(TikTokContentService::class);
        $service->exchangeCode('auth_code_1');

        $this->assertTrue($service->isConnected());
        $this->assertSame('Junso Official', $service->status()['display_name']);
        $this->assertSame('authorization_code', $tokenCalls[0]['grant_type']);
        $this->assertSame('ck_test', $tokenCalls[0]['client_key']);

        $res = $service->sync();
        $this->assertTrue($res['ok'], $res['message']);
        $this->assertSame(2, $res['synced']);
        $this->assertSame(1, $res['created']);

        $shop = ContentPost::query()->where('external_id', '7300000000000000001')->firstOrFail();
        $this->assertSame('Review kaos Junso', $shop->title);
        $this->assertSame('api', $shop->source);
        $this->assertTrue($shop->from_tiktok_content);
        $this->assertSame(8000, $shop->views);
        $this->assertSame(100, $shop->likes);
        $this->assertSame(12, $shop->comments);
        $this->assertSame(120, $shop->product_clicks);
        $this->assertSame(700000, $shop->gmv);
        $this->assertSame('https://www.tiktok.com/@junso/video/7300000000000000001', $shop->url);
        $this->assertSame('https://p16.tiktokcdn.com/c1.jpg', $shop->cover_url);

        $organic = ContentPost::query()->where('external_id', '7300000000000000002')->firstOrFail();
        $this->assertSame('tiktok', $organic->source);
        $this->assertSame('official', $organic->account_type);
        $this->assertSame('Behind the scene produksi', $organic->title);
        $this->assertSame(2500, $organic->views);
        $this->assertSame(0, (int) $organic->orders_count);

        // Halaman kedua memakai cursor dari halaman pertama.
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/video/list/') && ($r->data()['cursor'] ?? null) === 1700000000000);

        $this->assertDatabaseHas('sync_logs', ['topic' => 'tiktok_content.sync', 'status' => 'success']);
    }

    public function test_expired_access_token_is_refreshed_and_rotated_refresh_token_is_stored(): void
    {
        $this->configure();
        $tokenCalls = [];
        $this->fakeTikTok([['videos' => [], 'has_more' => false]], $tokenCalls);

        $service = app(TikTokContentService::class);
        $service->exchangeCode('auth_code_1');

        $this->travel(3)->hours();
        $this->assertTrue($service->sync()['ok']);

        $this->assertCount(2, $tokenCalls);
        $this->assertSame('refresh_token', $tokenCalls[1]['grant_type']);
        $this->assertSame('rt_1', $tokenCalls[1]['refresh_token']);

        $this->travel(3)->hours();
        $this->assertTrue($service->sync()['ok']);
        $this->assertSame('rt_2', $tokenCalls[2]['refresh_token']);
    }

    public function test_api_error_is_reported_honestly(): void
    {
        $this->configure();
        Http::fake([
            '*/oauth/token/*' => Http::response(['access_token' => 'at', 'refresh_token' => 'rt', 'expires_in' => 7200]),
            '*/user/info/*' => Http::response(['data' => [], 'error' => ['code' => 'ok']]),
            '*/video/list/*' => Http::response(['data' => [], 'error' => ['code' => 'scope_not_authorized', 'message' => 'The user did not authorize the scope required']], 401),
        ]);

        $service = app(TikTokContentService::class);
        $service->exchangeCode('c');
        $res = $service->sync();

        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('scope_not_authorized', $res['message']);
        $this->assertStringContainsString('scope_not_authorized', (string) $service->status()['last_error']);
        $this->assertSame(0, ContentPost::query()->count());
    }

    public function test_sync_without_connection_does_nothing(): void
    {
        Http::fake();
        $res = app(TikTokContentService::class)->sync();

        $this->assertFalse($res['ok']);
        Http::assertNothingSent();
    }

    public function test_callback_rejects_wrong_state_and_routes_are_administrator_only(): void
    {
        $this->configure();
        Http::fake();
        $admin = $this->user(UserRole::Administrator, 'admin-content@junso.id');
        $owner = $this->user(UserRole::Owner, 'owner-content@junso.id');

        $this->actingAs($owner)->get('/settings/tiktok-content/connect')->assertForbidden();

        $connect = $this->actingAs($admin)->get('/settings/tiktok-content/connect');
        $connect->assertRedirect();
        $location = (string) $connect->headers->get('Location');
        $this->assertStringStartsWith(TikTokContentService::AUTHORIZE_URL, $location);
        $this->assertStringContainsString('scope=user.info.basic%2Cvideo.list', $location);

        $this->actingAs($admin)
            ->get('/settings/tiktok-content/callback?code=abc&state=salah')
            ->assertRedirect(route('settings.index'))
            ->assertSessionHas('error');

        Http::assertNothingSent();
        $this->assertFalse(app(TikTokContentService::class)->isConnected());
    }

    public function test_key_diagnostic_rejects_swapped_secret_and_detects_sandbox_vs_production(): void
    {
        $service = app(TikTokContentService::class);

        $sandbox = $service->keyDiagnostic('sbawm36pd184y2ol97', 'eLXznrhvIPojCLHVy4QCFWATXzbNLWqB');
        $this->assertTrue($sandbox['valid']);
        $this->assertSame('sandbox', $sandbox['mode']);

        $prod = $service->keyDiagnostic('aw62l5bicofp294l', 'eLXznrhvIPojCLHVy4QCFWATXzbNLWqB');
        $this->assertTrue($prod['valid']);
        $this->assertSame('production', $prod['mode']);

        $swapped = $service->keyDiagnostic('eLXznrhvIPojCLHVy4QCFWATXzbNLWqB', 'eLXznrhvIPojCLHVy4QCFWATXzbNLWqB');
        $this->assertFalse($swapped['valid']);
        $this->assertSame('invalid', $swapped['mode']);

        $secretInKey = $service->keyDiagnostic('eLXznrhvIPojCLHVy4QCFWATXzbNLWqB', 'other_secret_1234567890123456789');
        $this->assertFalse($secretInKey['valid']);
        $this->assertSame('invalid', $secretInKey['mode']);

        // Connect endpoint menolak key invalid sebelum melempar browser ke TikTok.
        app(CrmSettingsService::class)->update([
            'tiktok_content_client_key' => 'eLXznrhvIPojCLHVy4QCFWATXzbNLWqB',
            'tiktok_content_client_secret' => 'other_secret_1234567890123456789',
        ]);
        $admin = $this->user(UserRole::Administrator, 'admin-diag@junso.id');
        $this->actingAs($admin)
            ->get('/settings/tiktok-content/connect')
            ->assertRedirect(route('settings.index'))
            ->assertSessionHas('error');
    }

    public function test_permanent_invalid_refresh_token_pauses_auto_sync_until_reconnected(): void
    {
        $this->configure();
        $calls = 0;
        Http::fake(function (Request $request) use (&$calls) {
            if (str_contains($request->url(), '/oauth/token/')) {
                $calls++;
                if ($calls === 1) {
                    return Http::response([
                        'access_token' => 'at_initial',
                        'refresh_token' => 'rt_initial',
                        'open_id' => 'open_1',
                        'scope' => 'user.info.basic,video.list',
                        'expires_in' => 7200,
                        'refresh_expires_in' => 15552000,
                    ]);
                }

                return Http::response([
                    'error' => 'invalid_grant',
                    'error_description' => 'Refresh token is invalid or expired.',
                ], 400);
            }
            if (str_contains($request->url(), '/user/info/')) {
                return Http::response(['data' => ['user' => ['display_name' => 'Junso Official']], 'error' => ['code' => 'ok']]);
            }

            return Http::response([], 404);
        });

        $service = app(TikTokContentService::class);
        $service->exchangeCode('auth_code_1');

        // Paksa access token kedaluwarsa supaya memicu refresh_token yang gagal permanen.
        $this->travel(3)->hours();
        $firstFail = $service->sync();
        $this->assertFalse($firstFail['ok']);
        $this->assertTrue($service->needsReconnect());
        $this->assertSame(2, $calls);

        // Panggilan cron otomatis berikutnya tidak boleh menembak endpoint OAuth TikTok lagi.
        $paused = $service->sync();
        $this->assertFalse($paused['ok']);
        $this->assertStringContainsString('dijeda', $paused['message']);
        $this->assertSame(2, $calls);

        // Panggilan manual (force: true) tetap mencoba sekali lagi.
        $manual = $service->sync(force: true);
        $this->assertFalse($manual['ok']);
        $this->assertSame(3, $calls);
    }
}
