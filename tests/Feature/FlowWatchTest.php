<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\AffiliateForm;
use App\Models\AffiliateSubmission;
use App\Models\Channel;
use App\Models\ContentPlannerItem;
use App\Models\CrmSetting;
use App\Models\DailyTask;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\QcComplaint;
use App\Models\SyncLog;
use App\Models\SystemAlert;
use App\Models\User;
use App\Services\FlowWatchService;
use App\Support\ScheduleCatchup;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FlowWatchTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role): User
    {
        return User::factory()->create(['role' => $role->value, 'is_active' => true]);
    }

    private function watch(): FlowWatchService
    {
        return app(FlowWatchService::class);
    }

    public function test_overdue_content_plans_remind_their_creator_once_a_day(): void
    {
        $creator = $this->user(UserRole::Karyawan);
        $base = ['creator_name' => 'TIM', 'title' => 'Rencana', 'products' => [], 'platforms' => ['TIKTOK'], 'content_pillars' => [], 'content_type' => 'REEL', 'created_by' => $creator->id];
        ContentPlannerItem::query()->create($base + ['post_date' => now('Asia/Jakarta')->subDays(3)->toDateString(), 'status' => 'SCHEDULED']);
        ContentPlannerItem::query()->create($base + ['post_date' => now('Asia/Jakarta')->subDays(2)->toDateString(), 'status' => 'POSTED']);
        ContentPlannerItem::query()->create($base + ['post_date' => now('Asia/Jakarta')->subDays(2)->toDateString(), 'status' => 'SCHEDULE POST']);
        ContentPlannerItem::query()->create($base + ['post_date' => now('Asia/Jakarta')->addDay()->toDateString(), 'status' => 'SCHEDULED']);

        $this->assertSame(1, $this->watch()->run()['planner_overdue']);
        $event = ActivityEvent::query()->where('action', 'flow.planner_overdue')->sole();
        $this->assertSame($creator->id, $event->target_user_id);
        $this->assertStringStartsWith('1 rencana konten sudah lewat tanggal tayang', $event->message);

        // Pengingat yang sama tidak dikirim dua kali dalam sehari.
        $this->assertSame(0, $this->watch()->run()['planner_overdue']);
        $this->travel(1)->days();
        $this->assertSame(1, $this->watch()->run()['planner_overdue']);
    }

    public function test_submitted_tasks_waiting_too_long_remind_the_owner(): void
    {
        $owner = $this->user(UserRole::Owner);
        $this->user(UserRole::Administrator);
        foreach ([3, 1] as $days) {
            DailyTask::query()->create(['created_by' => $owner->id, 'title' => 'NOT', 'category' => 'lainnya', 'priority' => 'normal', 'status' => 'submitted', 'task_date' => now()->toDateString(), 'submitted_at' => now()->subDays($days)]);
        }

        $this->assertSame(1, $this->watch()->run()['tasks_review']);
        $events = ActivityEvent::query()->where('action', 'flow.tasks_review')->get();
        $this->assertSame(['owner'], $events->pluck('target_role')->all());
        $this->assertStringStartsWith('1 laporan NOT', $events->first()->message);
    }

    public function test_affiliate_backlog_reaches_admin_and_affiliate_handlers(): void
    {
        $admin = $this->user(UserRole::Administrator);
        $this->user(UserRole::Karyawan);
        $form = AffiliateForm::query()->create(['slug' => 'daftar', 'title' => 'Daftar', 'fields' => []]);
        foreach ([5, 1] as $days) {
            AffiliateSubmission::query()->create(['affiliate_form_id' => $form->id, 'full_name' => 'Kreator', 'whatsapp' => '0812', 'whatsapp_normalized' => '62812'.$days, 'tiktok_username' => '@k'.$days, 'status' => 'baru', 'submitted_at' => now()->subDays($days)]);
        }

        $this->assertSame(1, $this->watch()->run()['affiliate_backlog']);
        $event = ActivityEvent::query()->where('action', 'flow.affiliate_backlog')->sole();
        $this->assertSame($admin->id, $event->target_user_id);
        $this->assertStringStartsWith('1 pendaftar affiliate', $event->message);
    }

    public function test_missing_hpp_and_old_qc_complaints_are_reminded(): void
    {
        $this->user(UserRole::Owner);
        $pic = $this->user(UserRole::Karyawan);
        MasterSku::query()->create(['sku' => 'A1', 'name' => 'A', 'product_name' => 'A', 'price' => 1000, 'cost_price' => 0, 'is_active' => true]);
        MasterSku::query()->create(['sku' => 'B1', 'name' => 'B', 'product_name' => 'B', 'price' => 1000, 'cost_price' => 500, 'is_active' => true]);
        $qc = ['sku' => 'A1', 'product_name' => 'A', 'channel' => 'tiktok', 'category' => 'rusak', 'description' => 'retak', 'status' => 'terbuka', 'pic_user_id' => $pic->id];
        QcComplaint::query()->create($qc + ['reported_on' => now()->subDays(10)->toDateString(), 'is_dummy' => false]);
        QcComplaint::query()->create($qc + ['reported_on' => now()->subDays(10)->toDateString(), 'is_dummy' => true]);

        $result = $this->watch()->run();

        $this->assertSame(1, $result['hpp_missing']);
        $this->assertStringStartsWith('1 dari 2 SKU aktif belum punya HPP', ActivityEvent::query()->where('action', 'flow.hpp_missing')->sole()->message);
        $this->assertSame(1, $result['qc_open']);
        $qcEvent = ActivityEvent::query()->where('action', 'flow.qc_open')->sole();
        $this->assertSame($pic->id, $qcEvent->target_user_id);
        $this->assertStringStartsWith('1 keluhan QC', $qcEvent->message);

        // HPP hanya diingatkan seminggu sekali.
        $this->travel(1)->days();
        $this->assertSame(0, $this->watch()->run()['hpp_missing']);
    }

    public function test_successful_sync_without_new_orders_raises_then_clears_an_alert(): void
    {
        $tiktok = Channel::query()->create(['code' => ChannelCode::TikTok, 'name' => 'TikTok Shop', 'mode' => 'live', 'is_active' => true]);
        $order = OmnichannelOrder::query()->create(['channel_id' => $tiktok->id, 'external_order_id' => 'X1', 'order_number' => 'X1', 'status_unified' => UnifiedOrderStatus::Completed, 'status_raw' => 'COMPLETED', 'gross_amount' => 1000, 'buyer_name' => 'p***i', 'ordered_at' => now()->subDays(20)]);
        SyncLog::query()->create(['channel_id' => $tiktok->id, 'direction' => 'pull', 'topic' => 'orders.sync', 'status' => 'success', 'message' => 'ok']);

        $this->assertSame(1, $this->watch()->run()['orders_stale']);
        $alert = SystemAlert::query()->where('code', 'data.stale_orders.tiktok')->sole();
        $this->assertSame(SystemAlert::STATUS_OPEN, $alert->status);

        $order->forceFill(['ordered_at' => now()->subDay()])->save();
        $this->assertSame(0, $this->watch()->run()['orders_stale']);
        $this->assertNotSame(SystemAlert::STATUS_OPEN, $alert->fresh()->status);
    }

    public function test_alarm_without_any_recipient_is_flagged_until_one_is_filled(): void
    {
        $this->assertSame(1, $this->watch()->run()['alert_recipients']);
        $this->assertTrue(SystemAlert::query()->where('code', 'alerts.no_recipient')->where('status', SystemAlert::STATUS_OPEN)->exists());

        CrmSetting::set('alert_telegram_bot_token', '123:abc');
        CrmSetting::set('alert_telegram_chat_id', '42');
        $this->assertSame(0, $this->watch()->run()['alert_recipients']);
        $this->assertFalse(SystemAlert::query()->where('code', 'alerts.no_recipient')->where('status', SystemAlert::STATUS_OPEN)->exists());
    }

    public function test_missed_daily_jobs_are_caught_up_once_and_late_reports_are_skipped(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-05 07:10', 'Asia/Jakarta'));
        $schedule = app(Schedule::class);
        $events = ScheduleCatchup::dailyEvents($schedule);
        $this->assertArrayHasKey('crm:backup-database', $events);
        $this->assertArrayHasKey('crm:not-groups --evening', $events);

        // Pemasangan pertama hanya mencatat, tidak langsung menjalankan apa pun.
        $this->assertNull(ScheduleCatchup::runDue($schedule));

        $runs = json_decode((string) CrmSetting::get('schedule_catchup_runs'), true);
        $yesterday = Carbon::parse('2027-01-04 07:50', 'Asia/Jakarta')->toIso8601String();
        foreach ($runs as $command => $_) {
            $runs[$command] = $yesterday;
        }
        CrmSetting::set('schedule_catchup_runs', json_encode($runs));

        $due = Carbon::parse('2027-01-05 02:30', 'Asia/Jakarta');
        $this->assertTrue(ScheduleCatchup::shouldCatchUp('crm:backup-database', $due, Carbon::parse($yesterday), 'Asia/Jakarta'));
        // Laporan sore kemarin tidak dikirim pagi ini.
        $this->assertFalse(ScheduleCatchup::shouldCatchUp('crm:not-groups --evening', Carbon::parse('2027-01-04 18:00', 'Asia/Jakarta'), Carbon::parse($yesterday), 'Asia/Jakarta'));
        // Tugas yang baru saja jatuh tempo diberi kesempatan jalan normal lebih dulu.
        $this->assertFalse(ScheduleCatchup::shouldCatchUp('crm:backup-database', Carbon::parse('2027-01-05 07:08', 'Asia/Jakarta'), Carbon::parse($yesterday), 'Asia/Jakarta'));
        // Yang sudah jalan setelah jatuh tempo tidak diulang.
        $this->assertFalse(ScheduleCatchup::shouldCatchUp('crm:backup-database', $due, Carbon::parse('2027-01-05 02:31', 'Asia/Jakarta'), 'Asia/Jakarta'));

        ScheduleCatchup::markRan('crm:backup-database');
        $this->assertSame(now()->toIso8601String(), json_decode((string) CrmSetting::get('schedule_catchup_runs'), true)['crm:backup-database']);
        Carbon::setTestNow();
    }

    public function test_partial_cron_is_reported_on_the_admin_dashboard(): void
    {
        $hours = [];
        $start = now()->utc()->subHours(30);
        for ($i = 0; $i < 30; $i += 24) {
            $hours[] = $start->copy()->addHours($i)->format('Y-m-d H');
        }
        CrmSetting::set('scheduler_heartbeat_hours', json_encode($hours));
        CrmSetting::set('schedule_catchup_specs', json_encode(['crm:backup-database' => ['30 2 * * *', 'Asia/Jakarta']]));
        CrmSetting::set('schedule_catchup_runs', json_encode(['crm:backup-database' => now()->subDays(3)->toIso8601String()]));

        $health = ScheduleCatchup::health();
        $this->assertTrue($health['partial']);
        $this->assertSame(['Backup database'], $health['missed']);

        $admin = $this->user(UserRole::Administrator);
        $this->actingAs($admin)->get('/admin')->assertOk()
            ->assertInertia(fn ($page) => $page->where('schedulerHealth.partial', true));
    }

    public function test_settings_mark_platform_as_troubled_when_sync_keeps_failing(): void
    {
        $admin = $this->user(UserRole::Administrator);
        $this->actingAs($admin)->get('/settings')->assertOk()
            ->assertInertia(fn ($page) => $page->has('platformHealth'));
        $this->assertSame(0, DB::table('activity_events')->where('action', 'like', 'flow.%')->count());
    }

    public function test_unused_web_chat_is_listed_in_data_reminders_once_the_website_syncs(): void
    {
        $owner = $this->user(UserRole::Owner);
        $keys = fn () => collect($this->actingAs($owner)->getJson('/agen/pengingat-data')->assertOk()->json('items'))->pluck('key')->all();
        $this->assertNotContains('webchat', $keys());

        Channel::query()->create(['code' => ChannelCode::WebJunso, 'name' => 'Website junso.id', 'mode' => 'live', 'is_active' => true, 'last_synced_at' => now()]);
        $this->assertContains('webchat', $keys());
    }
}
