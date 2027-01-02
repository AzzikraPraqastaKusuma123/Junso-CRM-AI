<?php

namespace Tests\Feature;

use App\Services\Social\SocialErrorHint;
use App\Support\MetaApiBreaker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MetaApiBreakerTest extends TestCase
{
    use RefreshDatabase;

    private int $sent = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.meta_breaker.enabled' => true,
            'services.meta.app_id' => 'app-lama',
            'services.threads.app_id' => 'threads-app',
        ]);
        $this->sent = 0;
    }

    private function fakeMeta(array $body, int $status = 200, array $headers = []): void
    {
        Http::fake([
            'graph.facebook.com/*' => function () use ($body, $status, $headers) {
                $this->sent++;

                return Http::response($body, $status, $headers);
            },
            'graph.threads.net/*' => Http::response(['id' => '1']),
        ]);
    }

    private function paused(callable $call): bool
    {
        try {
            $call();
        } catch (ConnectionException $e) {
            $this->assertStringContainsString('dijeda', $e->getMessage());

            return true;
        }

        return false;
    }

    public function test_app_block_stops_automatic_meta_calls_until_probe_or_timeout(): void
    {
        $this->fakeMeta(['error' => ['message' => 'API access blocked.', 'code' => 200, 'error_subcode' => 5258005]], 403);

        Http::get('https://graph.facebook.com/v27.0/me');
        $this->assertSame(1, $this->sent);
        $this->assertSame('blocked', MetaApiBreaker::state('meta')['kind']);
        $this->assertStringContainsString('diblokir Meta', (string) MetaApiBreaker::describe('meta'));

        // Sinkron otomatis berikutnya tidak dikirim ke Meta sama sekali.
        $this->assertTrue($this->paused(fn () => Http::get('https://graph.facebook.com/v27.0/123/feed')));
        $this->assertTrue($this->paused(fn () => Http::get('https://rupload.facebook.com/video-upload/v27.0/1')));
        $this->assertSame(1, $this->sent);

        // Threads punya jeda sendiri, jadi tetap jalan selama aplikasinya tidak diblokir.
        $this->assertTrue(Http::get('https://graph.threads.net/v1.0/me')->ok());

        // Cek izin sengaja diminta Administrator, jadi tetap dikirim.
        MetaApiBreaker::bypass(fn () => Http::get('https://graph.facebook.com/v27.0/debug_token'));
        $this->assertSame(2, $this->sent);

        // Lewat 6 jam, satu panggilan uji dikirim lalu jeda diperpanjang bila masih diblokir.
        $this->travel(MetaApiBreaker::BLOCK_PAUSE_MINUTES + 1)->minutes();
        Http::get('https://graph.facebook.com/v27.0/me');
        $this->assertSame(3, $this->sent);
        $this->assertTrue($this->paused(fn () => Http::get('https://graph.facebook.com/v27.0/me')));
        $this->assertSame(3, $this->sent);
    }

    public function test_successful_probe_lifts_the_block_immediately(): void
    {
        MetaApiBreaker::open('meta', 'blocked', 360, 'API access blocked');
        $this->fakeMeta(['data' => ['is_valid' => true]]);

        MetaApiBreaker::bypass(fn () => Http::get('https://graph.facebook.com/v27.0/debug_token'));

        $this->assertNull(MetaApiBreaker::state('meta'));
        $this->assertTrue(Http::get('https://graph.facebook.com/v27.0/me')->ok());
        $this->assertSame(2, $this->sent);
    }

    public function test_rate_limit_pauses_for_the_time_meta_reports(): void
    {
        $buc = json_encode(['111' => [['type' => 'pages', 'call_count' => 100, 'total_cputime' => 40, 'total_time' => 40, 'estimated_time_to_regain_access' => 12]]]);
        $this->fakeMeta(['error' => ['message' => 'Application request limit reached', 'code' => 80001]], 400, ['X-Business-Use-Case-Usage' => $buc]);

        Http::get('https://graph.facebook.com/v27.0/123/insights');
        $state = MetaApiBreaker::state('meta');
        $this->assertSame('rate', $state['kind']);
        $this->assertEqualsWithDelta(12, now()->diffInMinutes($state['until']), 1);

        $this->travel(13)->minutes();
        $this->assertNull(MetaApiBreaker::state('meta'));
    }

    public function test_usage_header_near_limit_pauses_before_meta_refuses(): void
    {
        $this->fakeMeta(['id' => '1'], 200, ['X-App-Usage' => json_encode(['call_count' => 96, 'total_cputime' => 10, 'total_time' => 10])]);

        $this->assertTrue(Http::get('https://graph.facebook.com/v27.0/me')->ok());
        $this->assertSame('rate', MetaApiBreaker::state('meta')['kind']);
        $this->assertTrue($this->paused(fn () => Http::get('https://graph.facebook.com/v27.0/me')));
    }

    public function test_changing_app_id_or_normal_usage_leaves_calls_running(): void
    {
        MetaApiBreaker::open('meta', 'blocked', 360, 'API access blocked');
        config(['services.meta.app_id' => 'app-baru']);
        $this->assertNull(MetaApiBreaker::state('meta'));

        $this->fakeMeta(['id' => '1'], 200, ['X-App-Usage' => json_encode(['call_count' => 20, 'total_cputime' => 5, 'total_time' => 5])]);
        Http::get('https://graph.facebook.com/v27.0/me');
        Http::get('https://graph.facebook.com/v27.0/me');
        $this->assertSame(2, $this->sent);
        $this->assertNull(MetaApiBreaker::state('meta'));
    }

    public function test_block_messages_are_recognised_in_all_wordings(): void
    {
        $this->assertTrue(SocialErrorHint::isAppBlocked('[Meta 200/5258005] Cannot call API for app 123'));
        $this->assertTrue(SocialErrorHint::isAppBlocked('[Threads 200/5258005] API access blocked.'));
        $this->assertStringContainsString('Confirm account', SocialErrorHint::APP_BLOCKED_HINT);
    }
}
