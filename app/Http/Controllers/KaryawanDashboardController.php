<?php

namespace App\Http\Controllers;

use App\Enums\ChannelCode;
use App\Enums\TaskStatus;
use App\Enums\UnifiedOrderStatus;
use App\Models\AffiliateContact;
use App\Models\AffiliateSubmission;
use App\Models\AiMarketingJob;
use App\Models\Channel;
use App\Models\ContentPlannerItem;
use App\Models\CrmCustomer;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\DailyTaskRead;
use App\Models\LiveHostSlot;
use App\Models\LiveSchedule;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\OmnichannelOrderItem;
use App\Models\QcComplaint;
use App\Models\QcPackage;
use App\Models\SocialPost;
use App\Models\User;
use App\Models\WebChatSession;
use App\Services\CrmSettingsService;
use App\Services\InventoryService;
use App\Services\LiveMonitorService;
use App\Services\OmnichannelSyncService;
use App\Services\SalesAnalyticsService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class KaryawanDashboardController extends Controller
{
    public function index(
        Request $request,
        InventoryService $inventory,
        CrmSettingsService $settings,
        OmnichannelSyncService $sync,
    ): Response {
        /** @var User $user */
        $user = $request->user();
        $webBaseUrl = rtrim((string) $settings->get('junso_web_base_url'), '/');
        $nowWib = now('Asia/Jakarta');
        $todayWibDate = $nowWib->toDateString();
        $todayWibStart = $nowWib->copy()->startOfDay()->utc();
        $threeDaysDate = $nowWib->copy()->addDays(3)->toDateString();
        $threeDaysEndUtc = $nowWib->copy()->addDays(3)->endOfDay()->utc();

        $mapOrderRow = static fn (OmnichannelOrder $order): array => [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'channel_code' => $order->channel?->code->value,
            'channel_name' => $order->channel?->name,
            'web_order_url' => $order->channel?->code === ChannelCode::WebJunso && $webBaseUrl !== ''
                ? $webBaseUrl.'/admin/orders/'.$order->external_order_id
                : null,
            'buyer_name' => $order->buyer_name,
            'shipping_city' => $order->shipping_city,
            'items_count' => (int) $order->items->sum('qty'),
            'status_unified' => $order->status_unified->value,
            'status_label' => $order->status_unified->label(),
            'ordered_at' => $order->ordered_at->toIso8601String(),
        ];

        $readyQueue = OmnichannelOrder::query()
            ->with(['channel:id,code,name', 'items'])
            ->whereIn('status_unified', [
                UnifiedOrderStatus::ReadyToShip->value,
                UnifiedOrderStatus::Processing->value,
            ])
            ->latest('ordered_at')
            ->limit(8)
            ->get()
            ->map($mapOrderRow)
            ->all();

        $recentOrders = OmnichannelOrder::query()
            ->with(['channel:id,code,name', 'items'])
            ->where('status_unified', '!=', UnifiedOrderStatus::Cancelled->value)
            ->latest('ordered_at')
            ->limit(6)
            ->get()
            ->map($mapOrderRow)
            ->all();

        $lowStockItems = MasterSku::query()
            ->with('bundleItems.component')
            ->where('is_active', true)
            ->get()
            ->filter(fn (MasterSku $sku): bool => $sku->isLowStock())
            ->map(fn (MasterSku $sku): array => [
                'id' => $sku->id,
                'sku' => $sku->sku,
                'name' => $sku->name,
                'is_bundle' => $sku->is_bundle,
                'effective_stock' => $sku->effectiveStock(),
                'safety_buffer' => $sku->safety_buffer,
            ])
            ->sortBy('effective_stock')
            ->values()
            ->take(8)
            ->all();

        // Hanya NOT tugas nyata (tidak mencampur ruang bot Asisten Junso, grup IT, atau chat personal).
        $taskQuery = DailyTask::query()
            ->tasksOnly()
            ->with([
                'creator:id,name,role,avatar_path,avatar_preset,updated_at',
                'assignee:id,name,role,avatar_path,avatar_preset,updated_at',
            ])
            ->withCount([
                'messages',
                'messages as attachments_count' => fn ($q) => $q->whereNotNull('attachment_path'),
                'messages as proof_count' => fn ($q) => $q->where('is_proof', true),
            ])
            ->visibleTo($user)
            ->where(function (Builder $q) use ($user): void {
                $q->where('assigned_to', $user->id)
                    ->orWhere('created_by', $user->id)
                    ->orWhereNull('assigned_to');
            });

        $allMyTasks = (clone $taskQuery)->get(['id', 'status']);
        $myTasks = (clone $taskQuery)
            ->orderByLatestActivity()
            ->limit(8)
            ->get()
            ->map(fn (DailyTask $t): array => [
                'id' => $t->id,
                'title' => $t->title,
                'description' => $t->description,
                'category' => $t->category,
                'priority' => $t->priority->value,
                'priority_label' => $t->priority->label(),
                'status' => $t->status->value,
                'status_label' => $t->status->label(),
                'task_date' => $t->task_date->toDateString(),
                'due_time' => $t->due_time,
                'is_overdue' => $t->status !== TaskStatus::Completed
                    && $t->end_date !== null
                    && $t->end_date->toDateString() < $todayWibDate,
                'is_pinned_note' => (bool) $t->is_pinned_note,
                'source_path' => $t->source_path,
                'source_label' => $t->source_label,
                'assignee_name' => $t->assignee?->name ?? 'Semua Karyawan',
                'creator_name' => $t->creator?->name ?? 'Owner',
                'creator_avatar_url' => $t->creator?->avatarUrl(),
                'creator_avatar_preset' => $t->creator?->resolvedAvatarPreset() ?? 'owner_female',
                'messages_count' => (int) ($t->getAttribute('messages_count') ?? 0),
                'attachments_count' => (int) ($t->getAttribute('attachments_count') ?? 0),
                'proof_count' => (int) ($t->getAttribute('proof_count') ?? 0),
            ])
            ->all();

        $topUnitMovers = OmnichannelOrderItem::query()
            ->select('sku', DB::raw('MAX(product_name) as product_name'), DB::raw('SUM(qty) as qty'))
            ->whereHas('order', fn (Builder $q) => $q->whereIn('status_unified', [
                UnifiedOrderStatus::ReadyToShip->value,
                UnifiedOrderStatus::Processing->value,
                UnifiedOrderStatus::Shipped->value,
                UnifiedOrderStatus::Completed->value,
            ]))
            ->groupBy('sku')
            ->orderByDesc('qty')
            ->limit(6)
            ->get()
            ->map(fn (OmnichannelOrderItem $item): array => [
                'sku' => $item->sku,
                'product_name' => $item->product_name,
                'qty' => (int) $item->getAttribute('qty'),
            ])
            ->all();

        $opsOrderAgg = DB::table('omnichannel_orders')
            ->where('status_unified', '!=', UnifiedOrderStatus::Cancelled->value)
            ->selectRaw(
                'channel_id, COUNT(*) AS orders_count, SUM(CASE WHEN status_unified = ? THEN 1 ELSE 0 END) AS ready_count',
                [UnifiedOrderStatus::ReadyToShip->value]
            )
            ->groupBy('channel_id')
            ->get()
            ->keyBy('channel_id');

        $opsUnitsAgg = DB::table('omnichannel_order_items')
            ->join('omnichannel_orders', 'omnichannel_orders.id', '=', 'omnichannel_order_items.omnichannel_order_id')
            ->where('omnichannel_orders.status_unified', '!=', UnifiedOrderStatus::Cancelled->value)
            ->selectRaw('omnichannel_orders.channel_id AS channel_id, COALESCE(SUM(omnichannel_order_items.qty), 0) AS units_count')
            ->groupBy('omnichannel_orders.channel_id')
            ->pluck('units_count', 'channel_id');

        $channelOpsSummary = Channel::query()
            ->orderBy('id')
            ->get()
            ->map(function (Channel $ch) use ($opsOrderAgg, $opsUnitsAgg): array {
                $row = $opsOrderAgg->get($ch->id);

                return [
                    'code' => $ch->code->value,
                    'label' => $ch->code->label(),
                    'orders_count' => (int) ($row->orders_count ?? 0),
                    'ready_count' => (int) ($row->ready_count ?? 0),
                    'units_count' => (int) ($opsUnitsAgg[$ch->id] ?? 0),
                ];
            })
            ->values()
            ->all();

        $qcSummary = $this->collectQcSummary($todayWibStart);
        $todaySchedule = $this->collectTodaySchedule($todayWibDate, $threeDaysDate, $todayWibStart, $threeDaysEndUtc);
        $unreadInbox = $this->collectUnreadInbox($user);
        $marketingRadar = $this->collectMarketingRadar($todayWibDate);

        $webOverview = $sync->getWebBridgeOverview();

        return Inertia::render('karyawan/dashboard', [
            // Ringkasan pcs per produk 7 hari (tanpa rupiah) → kartu "Pergerakan Produk".
            'salesSnapshot' => app(SalesAnalyticsService::class)->snapshot(7),
            'liveMonitor' => app(LiveMonitorService::class)->dashboard($request->user()->canViewFinancialReports()),
            'tiktokAffiliate' => app(\App\Services\TikTokAffiliatePlatformService::class)->dashboardWidget(false),
            'metaSuite' => app(\App\Services\Social\MetaPlatformSuiteService::class)->dashboardWidget(false),
            'opsKpis' => [
                'ready_to_ship' => OmnichannelOrder::query()->where('status_unified', UnifiedOrderStatus::ReadyToShip->value)->count(),
                'new_orders_today' => OmnichannelOrder::query()->where('ordered_at', '>=', $todayWibStart)->count(),
                'tasks_active' => $allMyTasks->whereIn('status', [TaskStatus::Pending, TaskStatus::InProgress, TaskStatus::Revision])->count(),
                'tasks_submitted' => $allMyTasks->where('status', TaskStatus::Submitted)->count(),
                'tasks_completed' => $allMyTasks->where('status', TaskStatus::Completed)->count(),
                'low_stock_count' => $inventory->countLowStockSkus(),
                'total_customers' => CrmCustomer::query()->count(),
                'unread_chats' => $unreadInbox['total_unread'],
                'today_schedule_count' => $todaySchedule['total_count'],
                'qc_open_count' => $qcSummary['open_packages'] + $qcSummary['open_complaints'],
                'marketing_attention_count' => $marketingRadar['affiliate_due_followup']
                    + $marketingRadar['affiliate_new_submissions']
                    + $marketingRadar['ai_jobs_attention'],
            ],
            'channelOpsSummary' => $channelOpsSummary,
            'webOpsOverview' => [
                'source_url' => $webOverview['source_url'],
                'products' => $webOverview['products'],
                'variants' => $webOverview['variants'],
                'web_stock_total' => $webOverview['web_stock_total'],
                'orders_total' => $webOverview['orders_total'],
                'units_sold' => $webOverview['units_sold'],
                'customers_count' => $webOverview['customers_count'],
                'active_members' => $webOverview['active_members'],
                'products_breakdown' => array_map(fn (array $item): array => [
                    'id' => $item['id'],
                    'sku' => $item['sku'],
                    'accurate_code' => $item['accurate_code'],
                    'name' => $item['name'],
                    'web_stock' => $item['web_stock'],
                    'warehouse_stock' => $item['warehouse_stock'],
                ], $webOverview['products_breakdown']),
            ],
            'myTasks' => $myTasks,
            'readyQueue' => $readyQueue,
            'recentOrders' => $recentOrders,
            'qcSummary' => $qcSummary,
            'todaySchedule' => $todaySchedule,
            'unreadInbox' => $unreadInbox,
            'marketingRadar' => $marketingRadar,
            'lowStockItems' => $lowStockItems,
            'topUnitMovers' => $topUnitMovers,
        ]);
    }

    /**
     * @return array{open_packages: int, held_packages: int, passed_today: int, open_complaints: int, recent_packages: list<array<string, mixed>>}
     */
    private function collectQcSummary(\Illuminate\Support\Carbon $todayWibStart): array
    {
        $realPackages = QcPackage::query()->where('is_dummy', false);
        $openPackages = (clone $realPackages)->whereIn('status', QcPackage::OPEN_STATUSES)->count();
        $heldPackages = (clone $realPackages)->where('status', 'tahan_qc')->count();
        $passedToday = (clone $realPackages)->where('passed_at', '>=', $todayWibStart)->count();
        $openComplaints = QcComplaint::query()
            ->where('is_dummy', false)
            ->whereNotIn('status', ['selesai', 'closed', 'resolved'])
            ->count();

        $recentPackages = (clone $realPackages)
            ->latest('entered_at')
            ->limit(5)
            ->get(['id', 'internal_code', 'order_ref', 'source', 'status', 'hold_reason', 'entered_at'])
            ->map(fn (QcPackage $pkg): array => [
                'id' => $pkg->id,
                'internal_code' => $pkg->internal_code,
                'order_ref' => $pkg->order_ref,
                'source' => $pkg->source,
                'status' => $pkg->status,
                'hold_reason' => $pkg->hold_reason,
                'entered_at' => $pkg->entered_at?->toIso8601String(),
            ])
            ->all();

        return [
            'open_packages' => $openPackages,
            'held_packages' => $heldPackages,
            'passed_today' => $passedToday,
            'open_complaints' => $openComplaints,
            'recent_packages' => $recentPackages,
        ];
    }

    /**
     * @return array{total_count: int, live_items: list<array<string, mixed>>, content_items: list<array<string, mixed>>, upload_items: list<array<string, mixed>>}
     */
    private function collectTodaySchedule(
        string $todayWibDate,
        string $threeDaysDate,
        \Illuminate\Support\Carbon $todayWibStart,
        \Illuminate\Support\Carbon $threeDaysEndUtc,
    ): array {
        $hostSlots = LiveHostSlot::query()
            ->with('crew:id,name')
            ->whereDate('slot_date', '>=', $todayWibDate)
            ->whereDate('slot_date', '<=', $threeDaysDate)
            ->orderBy('slot_date')
            ->orderBy('start_hour')
            ->limit(6)
            ->get()
            ->map(fn (LiveHostSlot $slot): array => [
                'id' => 'slot-'.$slot->id,
                'date' => $slot->slot_date?->toDateString() ?? $todayWibDate,
                'time_label' => sprintf('%02d:00–%02d:00 WIB', $slot->start_hour, $slot->end_hour),
                'title' => trim((string) ($slot->lane ?: 'Jadwal Host LIVE')),
                'person' => $slot->crew?->name ?? ($slot->note ?: 'Host belum diisi'),
                'platform' => $slot->location ?: 'TikTok LIVE',
                'status' => $slot->slot_date?->toDateString() === $todayWibDate ? 'Hari ini' : 'Mendatang',
                'href' => '/tasks?mode=live',
            ]);

        $liveSchedules = LiveSchedule::query()
            ->whereBetween('scheduled_at', [$todayWibStart, $threeDaysEndUtc])
            ->whereNotIn('status', ['cancelled', 'done', 'completed'])
            ->orderBy('scheduled_at')
            ->limit(6)
            ->get()
            ->map(fn (LiveSchedule $sched): array => [
                'id' => 'sched-'.$sched->id,
                'date' => $sched->scheduled_at?->timezone('Asia/Jakarta')->toDateString() ?? $todayWibDate,
                'time_label' => $sched->scheduled_at
                    ? $sched->scheduled_at->timezone('Asia/Jakarta')->format('H:i').' WIB'
                    : '—',
                'title' => $sched->title ?: 'Sesi LIVE Terjadwal',
                'person' => $sched->host_name ?: 'Tim LIVE',
                'platform' => Str::headline((string) ($sched->platform ?: 'tiktok')),
                'status' => $sched->scheduled_at?->timezone('Asia/Jakarta')->toDateString() === $todayWibDate
                    ? 'Hari ini'
                    : 'Mendatang',
                'href' => '/tasks?mode=live',
            ]);

        $liveItems = $hostSlots->concat($liveSchedules)
            ->sortBy(fn (array $item): string => $item['date'].' '.$item['time_label'])
            ->take(6)
            ->values()
            ->all();

        $contentItems = ContentPlannerItem::query()
            ->where(function (Builder $q) use ($todayWibDate, $threeDaysDate): void {
                $q->whereBetween('post_date', [$todayWibDate, $threeDaysDate])
                    ->orWhereBetween('work_date', [$todayWibDate, $threeDaysDate]);
            })
            ->orderByRaw('COALESCE(post_date, work_date) ASC')
            ->limit(6)
            ->get(['id', 'post_date', 'work_date', 'post_time', 'creator_name', 'title', 'platforms', 'status', 'approval_status'])
            ->map(fn (ContentPlannerItem $item): array => [
                'id' => $item->id,
                'date' => $item->post_date?->toDateString() ?? $item->work_date?->toDateString() ?? $todayWibDate,
                'time_label' => $item->post_time ? $item->post_time.' WIB' : 'Jadwal harian',
                'title' => $item->title ?: 'Konten tanpa judul',
                'person' => $item->creator_name ?: 'Tim Konten',
                'platforms' => array_values(array_slice(is_array($item->platforms) ? $item->platforms : [], 0, 3)),
                'status' => $item->status ?: 'Draft',
                'approval_status' => $item->approval_status,
                'href' => '/tasks?mode=content',
            ])
            ->all();

        $uploadItems = SocialPost::query()
            ->with('item:id,title')
            ->whereIn('status', SocialPost::PENDING)
            ->whereBetween('scheduled_at', [$todayWibStart, $threeDaysEndUtc])
            ->orderBy('scheduled_at')
            ->limit(6)
            ->get(['id', 'content_planner_item_id', 'platform', 'scheduled_at', 'caption', 'status'])
            ->map(fn (SocialPost $post): array => [
                'id' => $post->id,
                'date' => $post->scheduled_at?->timezone('Asia/Jakarta')->toDateString() ?? $todayWibDate,
                'time_label' => $post->scheduled_at
                    ? $post->scheduled_at->timezone('Asia/Jakarta')->format('H:i').' WIB'
                    : '—',
                'title' => $post->item?->title ?: Str::limit(trim((string) $post->caption), 64) ?: 'Video terjadwal',
                'platform' => $post->label(),
                'status' => $post->status,
                'href' => '/tasks?mode=upload',
            ])
            ->all();

        return [
            'total_count' => count($liveItems) + count($contentItems) + count($uploadItems),
            'live_items' => $liveItems,
            'content_items' => $contentItems,
            'upload_items' => $uploadItems,
        ];
    }

    /**
     * @return array{total_unread: int, not_unread: int, web_chat_unread: int, not_rooms: list<array<string, mixed>>, web_chats: list<array<string, mixed>>}
     */
    private function collectUnreadInbox(User $user): array
    {
        $chatRooms = DailyTask::query()
            ->visibleTo($user)
            ->where(function (Builder $q): void {
                $q->where('is_system_room', true)
                    ->orWhereIn('room_kind', [DailyTask::KIND_GROUP, DailyTask::KIND_DIRECT]);
            })
            ->with(['creator:id,name', 'assignee:id,name'])
            ->orderByLatestActivity()
            ->limit(6)
            ->get();

        $roomIds = $chatRooms->pluck('id')->all();
        $readMap = DailyTaskRead::query()
            ->where('user_id', $user->id)
            ->whereIn('daily_task_id', $roomIds)
            ->pluck('last_read_message_id', 'daily_task_id');

        $latestMsgIds = DailyTaskMessage::query()
            ->whereIn('daily_task_id', $roomIds)
            ->selectRaw('daily_task_id, MAX(id) as max_id')
            ->groupBy('daily_task_id')
            ->pluck('max_id', 'daily_task_id');

        $latestMessages = DailyTaskMessage::query()
            ->with('sender:id,name')
            ->whereIn('id', $latestMsgIds->values()->all())
            ->get()
            ->keyBy('daily_task_id');

        $notRooms = [];
        $notUnreadTotal = 0;

        foreach ($chatRooms as $room) {
            $lastReadId = (int) ($readMap[$room->id] ?? 0);
            $unread = DailyTaskMessage::query()
                ->where('daily_task_id', $room->id)
                ->where('id', '>', $lastReadId)
                ->where(function (Builder $q) use ($user): void {
                    $q->whereNull('user_id')->orWhere('user_id', '!=', $user->id);
                })
                ->count();

            $notUnreadTotal += $unread;
            $latest = $latestMessages->get($room->id);
            $preview = '';
            if ($latest !== null) {
                $body = trim((string) $latest->message);
                $preview = $body !== ''
                    ? Str::limit(preg_replace('/\s+/', ' ', $body) ?? $body, 72)
                    : ($latest->attachment_name ? 'Lampiran: '.$latest->attachment_name : 'Pesan baru');
            }

            $title = $room->title;
            if ($room->room_kind === DailyTask::KIND_DIRECT) {
                $peer = $room->created_by === $user->id ? $room->assignee : $room->creator;
                if ($peer !== null) {
                    $title = $peer->name;
                }
            }

            $notRooms[] = [
                'id' => $room->id,
                'title' => $title,
                'room_kind' => $room->is_system_room ? 'system' : ($room->room_kind ?? 'group'),
                'unread_count' => $unread,
                'sender_name' => $latest?->sender?->name,
                'preview' => $preview !== '' ? $preview : 'Belum ada pesan',
                'last_message_at' => $latest?->created_at?->toIso8601String() ?? $room->updated_at?->toIso8601String(),
                'href' => '/tasks?task='.$room->id,
            ];
        }

        usort($notRooms, static function (array $a, array $b): int {
            if (($a['unread_count'] > 0) !== ($b['unread_count'] > 0)) {
                return $b['unread_count'] <=> $a['unread_count'];
            }

            return strcmp((string) ($b['last_message_at'] ?? ''), (string) ($a['last_message_at'] ?? ''));
        });

        $webChatSessions = WebChatSession::query()
            ->with('customer:id,name')
            ->where('mode', '!=', WebChatSession::MODE_CLOSED)
            ->orderByDesc('needs_admin')
            ->orderByDesc('unread_for_admin')
            ->orderByDesc('last_message_at')
            ->limit(4)
            ->get();

        $webChatUnread = (int) WebChatSession::query()
            ->where('mode', '!=', WebChatSession::MODE_CLOSED)
            ->where(function (Builder $q): void {
                $q->where('unread_for_admin', '>', 0)->orWhere('needs_admin', true);
            })
            ->count();

        $webChats = $webChatSessions->map(fn (WebChatSession $s): array => [
            'id' => $s->id,
            'visitor_name' => $s->displayVisitorName(),
            'unread_for_admin' => (int) $s->unread_for_admin,
            'needs_admin' => (bool) $s->needs_admin,
            'mode' => $s->mode,
            'preview' => Str::limit(trim((string) ($s->last_message_preview ?? '')), 72) ?: 'Sesi chat aktif',
            'last_message_at' => $s->last_message_at?->toIso8601String(),
            'href' => '/web-chat',
        ])->all();

        return [
            'total_unread' => $notUnreadTotal + $webChatUnread,
            'not_unread' => $notUnreadTotal,
            'web_chat_unread' => $webChatUnread,
            'not_rooms' => array_slice($notRooms, 0, 5),
            'web_chats' => $webChats,
        ];
    }

    /**
     * @return array{affiliate_due_followup: int, affiliate_contacted_7d: int, affiliate_new_submissions: int, ai_jobs_attention: int, ai_jobs_running: int, recent_ai_jobs: list<array<string, mixed>>}
     */
    private function collectMarketingRadar(string $todayWibDate): array
    {
        $dueFollowup = AffiliateContact::query()
            ->whereNotNull('next_follow_up_on')
            ->whereDate('next_follow_up_on', '<=', $todayWibDate)
            ->where(function (Builder $q): void {
                $q->whereNull('outcome')
                    ->orWhereNotIn('outcome', ['rejected', 'closed', 'joined', 'done', 'declined']);
            })
            ->count();

        $contacted7d = AffiliateContact::query()
            ->where('first_contacted_at', '>=', now()->subDays(7))
            ->count();

        $newSubmissions = AffiliateSubmission::query()
            ->where('status', 'baru')
            ->count();

        $aiAttention = AiMarketingJob::query()
            ->whereIn('status', AiMarketingJob::ATTENTION_STATUSES)
            ->count();

        $aiRunning = AiMarketingJob::query()
            ->where('status', AiMarketingJob::RUNNING)
            ->count();

        $recentAiJobs = AiMarketingJob::query()
            ->with('product:id,name')
            ->latest('updated_at')
            ->limit(3)
            ->get(['id', 'master_sku_id', 'status', 'mode', 'status_message', 'updated_at'])
            ->map(fn (AiMarketingJob $job): array => [
                'id' => $job->id,
                'product_name' => $job->product?->name ?? 'Pekerjaan AI #'.$job->id,
                'status' => $job->status,
                'mode' => $job->mode,
                'status_message' => $job->status_message,
                'updated_at' => $job->updated_at?->toIso8601String(),
                'href' => '/ai-marketing/jobs/'.$job->id,
            ])
            ->all();

        return [
            'affiliate_due_followup' => $dueFollowup,
            'affiliate_contacted_7d' => $contacted7d,
            'affiliate_new_submissions' => $newSubmissions,
            'ai_jobs_attention' => $aiAttention,
            'ai_jobs_running' => $aiRunning,
            'recent_ai_jobs' => $recentAiJobs,
        ];
    }
}
