<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\SyncLog;
use App\Services\OmnichannelSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SyncAllSkipsUnconnectedTest extends TestCase
{
    use RefreshDatabase;

    public function test_unconnected_marketplace_is_skipped_without_fake_success_log(): void
    {
        Http::fake(['*' => Http::response(['data' => []], 200)]);
        app(OmnichannelSyncService::class)->ensureDefaultChannels();

        $shopee = Channel::query()->where('code', ChannelCode::Shopee->value)->firstOrFail();
        $shopee->update(['is_active' => true]);

        $this->artisan('crm:sync-all')
            ->expectsOutputToContain('[shopee] dilewati: belum terhubung ke API.')
            ->assertExitCode(0);

        $this->assertSame(0, SyncLog::query()->where('channel_id', $shopee->id)->where('status', 'success')->count());
    }
}
