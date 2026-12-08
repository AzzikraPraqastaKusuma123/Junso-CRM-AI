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
}
