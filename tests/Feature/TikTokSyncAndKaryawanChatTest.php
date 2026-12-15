<?php

namespace Tests\Feature;

use App\Enums\ChannelCode;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\ContentPost;
use App\Models\CrmSetting;
use App\Models\DailyTask;
use App\Models\LiveSession;
use App\Models\User;
use App\Services\LiveMonitorService;
use App\Services\OmnichannelSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TikTokSyncAndKaryawanChatTest extends TestCase
{
    use RefreshDatabase;

    public function test_tiktok_analytics_sync_fetches_video_engagement_and_preserves_cumulative_views_on_short_poll(): void
    {
        CrmSetting::set('tiktok_app_key', 'test_key');
        CrmSetting::set('tiktok_app_secret', 'test_secret');
        CrmSetting::set('tiktok_env', 'production');

        $channel = Channel::query()->create([
            'code' => ChannelCode::TikTok,
            'name' => 'TikTok Shop',
            'is_active' => true,
            'mode' => 'live',
            'external_shop_id' => 'SHOP_778899',
            'access_token' => 'test_token',
            'refresh_token' => 'test_refresh',
            'token_expires_at' => now()->addDays(5),
            'credentials' => [
                'shop_cipher' => 'CIPHER_ID_123',
            ],
        ]);

        // 1) Sinkron penuh 30 hari: tarik list LIVE & Video + detail engagement video (like, komen, share, post time)
        Http::fake([
            'https://open-api.tiktokglobalshop.com/analytics/202509/shop_lives/performance*' => Http::response([
                'code' => 0,
                'data' => [
                    'live_stream_sessions' => [
                        [
                            'id' => 'LIVE_99001',
                            'username' => 'junso_official',
                            'title' => 'Flash Sale Sepatu Junso',
                            'start_time' => 1796524800, // 2026-12-06 02:40:00 UTC (09:40 WIB)
                            'end_time' => 1796532000,   // 2026-12-06 04:40:00 UTC (11:40 WIB)
                            'views' => 1450,
                            'unique_viewers' => 980,
                            'peak_concurrent_viewers' => 64,
                            'likes' => 420,
                            'comments' => 58,
                            'shares' => 17,
                            'sku_orders' => 12,
                            'units_sold' => 14,
                            'gmv' => ['amount' => '1850000'],
                        ],
                    ],
                ],
            ], 200),
            'https://open-api.tiktokglobalshop.com/analytics/202509/shop_lives/*/performance*' => Http::response([
                'code' => 0,
                'data' => ['performance' => ['intervals' => []]],
            ], 200),
            'https://open-api.tiktokglobalshop.com/analytics/202605/shop_videos/performance*' => Http::response([
                'code' => 0,
                'data' => [
                    'videos' => [
                        [
                            'id' => '759999000111222',
                            'username' => 'junso_official',
                            'title' => 'Review Junso Running terbaru',
                            'video_post_time' => '2026-12-05 14:25:00',
                            'views' => 12400,
                            'click_through_rate' => 0,
                            'sku_orders' => 9,
                            'units_sold' => 10,
                            'gmv' => ['amount' => '1350000'],
                        ],
                    ],
                ],
            ], 200),
            'https://open-api.tiktokglobalshop.com/analytics/202609/shop_videos/batch_performance*' => Http::response([
                'code' => 0,
                'data' => [
                    'videos' => [[
                        'performance' => [
                            'intervals' => [[
                                'traffic' => ['views' => 12850, 'likes' => 612, 'comments' => 43, 'shares' => 29],
                                'sales' => ['overall' => ['product_clicks' => 210, 'items_sold' => 0, 'gmv' => ['amount' => '0.00']]],
                            ]],
                        ],
                        'video' => ['id' => '759999000111222', 'username' => 'junsoofficial'],
                    ]],
                ],
            ], 200),
        ]);

        $sync = app(OmnichannelSyncService::class);
        $first = $sync->syncTikTokAnalytics($channel, 30);

        $this->assertSame(1, $first['live_synced']);
        $this->assertSame(1, $first['video_synced']);

        $video = ContentPost::query()->where('external_id', '759999000111222')->firstOrFail();
        $this->assertSame(12850, $video->views);
        $this->assertSame(612, $video->likes);
        $this->assertSame(43, $video->comments);
        $this->assertSame(29, $video->shares);
        $this->assertSame(210, $video->product_clicks);

        $live = LiveSession::query()->where('external_id', 'LIVE_99001')->firstOrFail();
        $this->assertSame(1450, $live->views_total);
        $this->assertSame(420, $live->likes_count);
        $this->assertSame(58, $live->comments_count);

        // 2) Poll singkat 3 hari yang hanya melaporkan 5 view tambahan (window 3 hari) TIDAK boleh mengecilkan total view 12.850!
        Http::fake([
            'https://open-api.tiktokglobalshop.com/analytics/202509/shop_lives/performance*' => Http::response([
                'code' => 0,
                'data' => [
                    'live_stream_sessions' => [
                        [
                            'id' => 'LIVE_99001',
                            'username' => 'junso_official',
                            'title' => 'Flash Sale Sepatu Junso',
                            'start_time' => 1796524800,
                            'end_time' => 1796532000,
                            'views' => 0, // simulasi field kosong pada poll singkat
                            'likes' => 0,
                            'comments' => 0,
                        ],
                    ],
                ],
            ], 200),
            'https://open-api.tiktokglobalshop.com/analytics/202509/shop_lives/*/performance*' => Http::response([
                'code' => 0,
                'data' => ['performance' => ['intervals' => []]],
            ], 200),
            'https://open-api.tiktokglobalshop.com/analytics/202605/shop_videos/performance*' => Http::response([
                'code' => 0,
                'data' => [
                    'videos' => [
                        [
                            'id' => '759999000111222',
                            'username' => 'junso_official',
                            'title' => 'Review Junso Running terbaru',
                            'video_post_time' => '2026-12-05 14:25:00',
                            'views' => 5,
                            'sku_orders' => 1,
                            'units_sold' => 1,
                            'gmv' => ['amount' => '150000'],
                        ],
                    ],
                ],
            ], 200),
            'https://open-api.tiktokglobalshop.com/analytics/202609/shop_videos/batch_performance*' => Http::response([
                'code' => 0,
                'data' => ['videos' => [['performance' => ['intervals' => []], 'video' => ['id' => '759999000111222']]]],
            ], 200),
        ]);

        $sync->syncTikTokAnalytics($channel, 3);

        $video->refresh();
        $live->refresh();
        $this->assertSame(12850, $video->views);
        $this->assertSame(612, $video->likes);
        $this->assertSame(1450, $live->views_total);
        $this->assertSame(420, $live->likes_count);

        // 3) LiveMonitorService menyertakan latest_live & latest_content beserta tanggal persisnya + backfill story
        $emptyLive = LiveSession::query()->create([
            'platform' => 'tiktok',
            'external_id' => 'LIVE_99002',
            'host_name' => 'junso_host_2',
            'title' => 'LIVE Sore',
            'started_at' => Carbon::now()->subHours(2),
            'ended_at' => Carbon::now()->subHour(),
            'is_live' => false,
            'views_total' => 0,
            'viewers_total' => 0,
            'likes_count' => 0,
            'source' => 'api',
        ]);

        $monitor = app(LiveMonitorService::class);
        $monitor->storeStory($emptyLive, [
            [
                'captured_at' => Carbon::now()->subMinutes(110),
                'current_viewers' => 12,
                'views_total' => 230,
                'likes_count' => 88,
                'orders_count' => 2,
                'units_sold' => 2,
                'gmv' => 300000,
            ],
            [
                'captured_at' => Carbon::now()->subMinutes(90),
                'current_viewers' => 25,
                'views_total' => 540,
                'likes_count' => 210,
                'orders_count' => 4,
                'units_sold' => 5,
                'gmv' => 600000,
            ],
        ]);

        $emptyLive->refresh();
        $this->assertSame(540, $emptyLive->views_total);
        // Like dari TikTok dikirim per menit (bukan kumulatif): total sesi = 88 + 210.
        $this->assertSame(298, $emptyLive->likes_count);
        $this->assertSame(25, $emptyLive->peak_viewers);

        $dashboard = $monitor->dashboard(false);
        $this->assertNotNull($dashboard['latest_live']);
        $this->assertSame($emptyLive->id, $dashboard['latest_live']['id']);
        $this->assertSame(540, $dashboard['latest_live']['views']);
        $this->assertNotNull($dashboard['latest_content']);
        $this->assertSame($video->id, $dashboard['latest_content']['id']);
        $this->assertSame(12850, $dashboard['latest_content']['views']);
        $this->assertSame(612, $dashboard['latest_content']['likes']);
    }

    public function test_every_karyawan_can_create_note_and_chat_in_any_thread_just_like_owner(): void
    {
        $owner = User::query()->create([
            'name' => 'Owner Junso',
            'email' => 'owner-chat@junso.id',
            'role' => UserRole::Owner,
            'password' => 'Owner1234',
        ]);
        $staffA = User::query()->create([
            'name' => 'Rina Gudang',
            'email' => 'rina@junso.id',
            'role' => UserRole::Karyawan,
            'password' => 'Staff1234',
        ]);
        $staffB = User::query()->create([
            'name' => 'Dika Packing',
            'email' => 'dika@junso.id',
            'role' => UserRole::Karyawan,
            'password' => 'Staff1234',
        ]);

        // Karyawan menerima daftar penerima (Owner + Karyawan) untuk tombol cepat "Buat Note"
        $this->actingAs($staffA)
            ->get('/karyawan')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('karyawan/dashboard')
                ->where('quickTaskAssignees', fn ($list) => collect($list)->pluck('name')->contains('Owner Junso')
                    && collect($list)->pluck('name')->contains('Dika Packing')));

        // Karyawan A membuat NOT/Chat baru untuk Owner (is_pinned_note dipaksa false)
        $this->actingAs($staffA)
            ->post('/tasks', [
                'description' => 'Stok lakban bening tinggal 2 roll, mohon order ulang.',
                'assigned_to' => $owner->id,
                'is_pinned_note' => true,
            ])
            ->assertRedirect();

        $note = DailyTask::query()->firstOrFail();
        $this->assertSame($staffA->id, $note->created_by);
        $this->assertSame($owner->id, $note->assigned_to);
        $this->assertFalse((bool) $note->is_pinned_note);

        // NOT untuk satu orang bersifat pribadi: Karyawan B yang bukan pembuat maupun penerima tidak bisa ikut chat.
        $this->assertTrue((bool) $note->is_private);
        $this->actingAs($staffB)
            ->post("/tasks/{$note->id}/messages", [
                'message' => 'Siap, di meja packing 2 juga sisa 1 roll.',
            ])
            ->assertNotFound();
        $this->assertDatabaseMissing('daily_task_messages', ['daily_task_id' => $note->id, 'user_id' => $staffB->id]);

        // NOT untuk semua tim tetap bebas dichat siapa pun.
        $this->actingAs($staffA)->post('/tasks', ['description' => 'Rak 3 kosong, siapa yang bisa bantu isi?'])->assertRedirect();
        $teamNote = DailyTask::query()->latest('id')->firstOrFail();
        $this->assertFalse((bool) $teamNote->is_private);
        $this->actingAs($staffB)
            ->post("/tasks/{$teamNote->id}/messages", ['message' => 'Saya bantu isi rak 3.'])
            ->assertRedirect();
        $this->assertDatabaseHas('daily_task_messages', [
            'daily_task_id' => $teamNote->id,
            'user_id' => $staffB->id,
            'message' => 'Saya bantu isi rak 3.',
        ]);

        // Karyawan A tetap bisa memantau & mengubah status NOT yang ia buat sendiri (InProgress/Submitted)
        $this->actingAs($staffA)
            ->patch("/tasks/{$note->id}/status", ['status' => TaskStatus::InProgress->value])
            ->assertRedirect();

        // Hanya Owner yang boleh menyematkan NOT. Menghapus boleh oleh pembuatnya, tapi tidak oleh orang lain.
        $this->actingAs($staffA)->patch("/tasks/{$note->id}/pin")->assertForbidden();
        $this->actingAs($staffB)->delete("/tasks/{$teamNote->id}")->assertForbidden();
        $this->actingAs($staffA)->delete("/tasks/{$note->id}")->assertRedirect();
        $this->assertModelMissing($note);
    }
}
