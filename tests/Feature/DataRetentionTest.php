<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\DailyTask;
use App\Models\InventoryMovement;
use App\Models\MasterSku;
use App\Models\SyncLog;
use App\Models\User;
use App\Services\OmnichannelSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Pembersihan log otomatis: log lama hilang, data bisnis tetap utuh.
 */
class DataRetentionTest extends TestCase
{
    use RefreshDatabase;

    private function log(int $daysAgo, string $status): void
    {
        $channel = Channel::query()->firstOrFail();
        SyncLog::query()->create([
            'channel_id' => $channel->id, 'direction' => 'inbound', 'topic' => 'test', 'status' => $status,
            'message' => "{$status} {$daysAgo}", 'created_at' => now()->subDays($daysAgo),
        ]);
    }

    public function test_old_logs_are_pruned_but_business_data_is_kept(): void
    {
        app(OmnichannelSyncService::class)->ensureDefaultChannels();
        $owner = User::query()->create(['name' => 'Owner', 'email' => 'o@example.test', 'role' => UserRole::Owner, 'password' => 'Rahasia1234']);

        $this->log(5, 'success');    // simpan
        $this->log(40, 'success');   // hapus (>30 hari)
        $this->log(40, 'failed');    // simpan (gagal disimpan 90 hari)
        $this->log(120, 'failed');   // hapus

        DB::table('login_audit_logs')->insert([
            ['email' => 'a@x.test', 'event' => 'login_success', 'created_at' => now()->subDays(200)],
            ['email' => 'b@x.test', 'event' => 'login_success', 'created_at' => now()->subDays(10)],
        ]);

        // Data bisnis lama tidak boleh ikut terhapus.
        $sku = MasterSku::query()->create(['sku' => 'JUNSOSS', 'name' => 'Sun Shield', 'product_name' => 'Sun Shield', 'price' => 1, 'stock_on_hand' => 5, 'safety_buffer' => 0, 'is_active' => true]);
        InventoryMovement::query()->create(['master_sku_id' => $sku->id, 'delta' => 1, 'stock_after' => 5, 'source' => 'manual', 'created_at' => now()->subYears(2)]);
        $task = DailyTask::query()->create(['created_by' => $owner->id, 'title' => 'NOT lama', 'category' => 'lainnya', 'priority' => 'normal', 'status' => 'completed', 'task_date' => now()->subYears(2)->toDateString()]);
        DB::table('daily_tasks')->where('id', $task->id)->update(['created_at' => now()->subYears(2), 'completed_at' => now()->subYears(2)]);

        $this->artisan('crm:prune-logs', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(4, SyncLog::query()->count()); // simulasi tidak menghapus

        $this->artisan('crm:prune-logs')->assertSuccessful();

        $this->assertEqualsCanonicalizing(['success 5', 'failed 40'], SyncLog::query()->pluck('message')->all());
        $this->assertSame(['b@x.test'], DB::table('login_audit_logs')->pluck('email')->all());
        $this->assertSame(1, InventoryMovement::query()->count());
        $this->assertSame(1, DailyTask::query()->count());
    }

    public function test_prune_runs_daily_in_the_schedule(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('crm:prune-logs')->assertSuccessful();
    }

    public function test_prunes_expired_studio_oauth_sessions_cache_and_compacts_raw_sample(): void
    {
        app(OmnichannelSyncService::class)->ensureDefaultChannels();
        $channel = Channel::query()->firstOrFail();
        $owner = User::query()->create(['name' => 'Owner', 'email' => 'o2@example.test', 'role' => UserRole::Owner, 'password' => 'Rahasia1234']);

        // 1. Legacy analytics.sync row older than 3 days with bloated raw_sample payload
        $legacyLog = SyncLog::query()->create([
            'channel_id' => $channel->id,
            'direction' => 'inbound',
            'topic' => 'analytics.sync',
            'status' => 'success',
            'message' => 'ok',
            'payload' => ['live_synced' => 2, 'video_synced' => 5, 'days' => 3, 'raw_sample' => ['huge' => str_repeat('x', 500)]],
            'created_at' => now()->subDays(5),
        ]);

        // 2. Expired vs active Studio OAuth code & token
        DB::table('studio_oauth_codes')->insert([
            ['code_hash' => hash('sha256', 'old-code'), 'client_id' => 'c1', 'user_id' => $owner->id, 'redirect_uri' => 'https://claude.ai/cb', 'code_challenge' => 'ch', 'expires_at' => now()->subDays(3), 'created_at' => now()->subDays(3), 'updated_at' => now()->subDays(3)],
            ['code_hash' => hash('sha256', 'new-code'), 'client_id' => 'c1', 'user_id' => $owner->id, 'redirect_uri' => 'https://claude.ai/cb', 'code_challenge' => 'ch', 'expires_at' => now()->addMinutes(5), 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('studio_oauth_tokens')->insert([
            ['user_id' => $owner->id, 'client_id' => 'c1', 'access_hash' => hash('sha256', 'old-acc'), 'access_expires_at' => now()->subDays(10), 'refresh_hash' => hash('sha256', 'old-ref'), 'refresh_expires_at' => now()->subDays(10), 'created_at' => now()->subDays(15), 'updated_at' => now()->subDays(15)],
            ['user_id' => $owner->id, 'client_id' => 'c1', 'access_hash' => hash('sha256', 'new-acc'), 'access_expires_at' => now()->addHour(), 'refresh_hash' => hash('sha256', 'new-ref'), 'refresh_expires_at' => now()->addDays(30), 'created_at' => now(), 'updated_at' => now()],
        ]);

        // 3. Expired session & cache row
        DB::table('sessions')->insert([
            ['id' => 'sess-old', 'user_id' => $owner->id, 'payload' => 'x', 'last_activity' => now()->subDays(5)->timestamp],
            ['id' => 'sess-new', 'user_id' => $owner->id, 'payload' => 'x', 'last_activity' => now()->timestamp],
        ]);
        DB::table('cache')->insert([
            ['key' => 'k-old', 'value' => '1', 'expiration' => now()->subHour()->timestamp],
            ['key' => 'k-new', 'value' => '1', 'expiration' => now()->addHour()->timestamp],
        ]);

        $this->artisan('crm:prune-logs')->assertSuccessful();

        $legacyLog->refresh();
        $this->assertArrayNotHasKey('raw_sample', $legacyLog->payload ?? []);
        $this->assertSame(2, $legacyLog->payload['live_synced'] ?? null);

        $this->assertSame(1, DB::table('studio_oauth_codes')->count());
        $this->assertSame(1, DB::table('studio_oauth_tokens')->count());
        $this->assertSame(['sess-new'], DB::table('sessions')->pluck('id')->all());
        $this->assertSame(['k-new'], DB::table('cache')->whereIn('key', ['k-old', 'k-new'])->pluck('key')->all());
    }
}
