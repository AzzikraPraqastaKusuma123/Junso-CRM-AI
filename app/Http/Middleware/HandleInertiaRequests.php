<?php

namespace App\Http\Middleware;

use App\Enums\Permission;
use App\Enums\TaskStatus;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\AccessRequest;
use App\Models\AiMarketingJob;
use App\Models\AssistantReport;
use App\Models\Channel;
use App\Models\CrmCustomer;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\LoginAuditLog;
use App\Models\OmnichannelOrder;
use App\Models\PasswordHelpRequest;
use App\Models\SyncLog;
use App\Models\SystemAlert;
use App\Models\User;
use App\Models\WebChatSession;
use App\Services\ActivityService;
use App\Services\AiMarketing\AiMarketingAccess;
use App\Services\ApiConnectionMonitorService;
use App\Services\Assistant\BriefingService;
use App\Services\Assistant\GeminiAssistant;
use App\Services\CrmSettingsService;
use App\Services\InventoryService;
use App\Services\Not\NotGroupService;
use App\Services\StockAlertService;
use App\Services\SystemAlertService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    private static ?bool $tablesReady = null;

    /** @var array<string, bool> */
    private static array $schemaCache = [];

    private function tableExists(string $table): bool
    {
        $key = 't:'.$table;
        if (! app()->runningUnitTests() && array_key_exists($key, self::$schemaCache)) {
            return self::$schemaCache[$key];
        }

        return self::$schemaCache[$key] = Schema::hasTable($table);
    }

    private function columnExists(string $table, string $column): bool
    {
        $key = 'c:'.$table.'.'.$column;
        if (! app()->runningUnitTests() && array_key_exists($key, self::$schemaCache)) {
            return self::$schemaCache[$key];
        }

        return self::$schemaCache[$key] = Schema::hasColumn($table, $column);
    }

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        // Isolasi penuh untuk halaman publik formulir affiliate (/f/*):
        // nol data auth, nol menu internal, nol notifikasi, nol link login CRM.
        if ($request->is('f/*')) {
            return [
                ...parent::share($request),
                'appName' => 'JUNSO Official',
                'auth' => ['user' => null],
                'flash' => [
                    'success' => fn () => $request->session()->get('success'),
                    'error' => fn () => $request->session()->get('error'),
                ],
            ];
        }

        /** @var User|null $user */
        $user = $request->user();
        $role = $user?->userRole();

        return [
            ...parent::share($request),
            'appName' => config('app.name', 'Junso CRM AI'),
            'auth' => [
                'user' => $user === null ? null : [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $role?->value ?? 'karyawan',
                    'role_label' => $role?->label() ?? 'Karyawan',
                    'avatar_url' => $user->avatarUrl(),
                    'avatar_preset' => $user->resolvedAvatarPreset(),
                    'pet_badge' => $this->petBadgeFor($user),
                    'home_path' => $role?->homePath() ?? '/karyawan',
                    'can_view_reports' => $role?->canViewFinancialReports() ?? false,
                    'can_manage_users' => $role?->canManageUsers() ?? false,
                    'can_manage_settings' => $role?->canManageSettings() ?? false,
                    // Karyawan yang ditunjuk sebagai CS bot grup WA melihat menu Bot Grup WA.
                    'wa_group_cs' => \App\Services\WaGroupStaff::isCs($user),
                    // Pusat Panduan: akun baru dijelaskan sekali, versi baru dijelaskan sekali ke semua akun.
                    'guide' => [
                        'welcome' => $user->guide_welcome_at === null,
                        'release_seen' => $user->guide_release_seen,
                    ],
                    // Izin ubah data yang dimiliki + yang bisa diminta untuk peran ini.
                    'permissions' => $this->hasPermissionTables()
                        ? array_map(fn (Permission $p): string => $p->value, $user->grantedPermissions())
                        : [],
                    'permission_options' => array_map(fn (Permission $p): array => [
                        'value' => $p->value,
                        'label' => $p->label(),
                        'description' => $p->description(),
                    ], $role !== null ? Permission::forRole($role) : []),
                ],
            ],
            'assistant' => fn (): array => $this->assistantProps(),
            'activity' => fn (): array => $user !== null && $this->hasPermissionTables()
                ? app(ActivityService::class)->feedFor($user, 12)
                : ['unread' => 0, 'items' => []],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'access_required' => fn () => $request->session()->get('access_required'),
                // ID NOT yang baru dibuat, dipakai jendela Kirim Note untuk mengirim file berikutnya satu per satu.
                'created_task_id' => fn () => $request->session()->get('created_task_id'),
                'created_task_ids' => fn () => $request->session()->get('created_task_ids'),
            ],
            'navStats' => function () use ($user, $role): array {
                $empty = [
                    'readyToShip' => 0,
                    'connectedChannels' => 0,
                    'lowStock' => 0,
                    'pendingVips' => 0,
                    'pendingTasks' => 0,
                    'unreadTeamUpdates' => 0,
                    'failedSyncs24h' => 0,
                    'failedLogins24h' => 0,
                    'assistantReports' => 0,
                    'accessRequests' => 0,
                    'passwordHelp' => 0,
                    'openSystemAlerts' => 0,
                    'aiAttention' => 0,
                    'webChatWaiting' => 0,
                ];

                if ($user === null || ! $this->hasAppTables()) {
                    return $empty;
                }

                $since24h = now()->subDay();

                // Pekerjaan Tim AI Marketing yang perlu dicek oleh yang boleh mengendalikannya.
                $aiAttention = fn (): int => $this->tableExists('ai_marketing_jobs') && AiMarketingAccess::canRun($user)
                    ? AiMarketingJob::query()
                        ->whereIn('status', AiMarketingJob::ATTENTION_STATUSES)
                        ->when(! AiMarketingAccess::seesAll($user), fn ($q) => $q->where('created_by', $user->id))
                        ->count()
                    : 0;

                $hasReadsTable = $this->tableExists('daily_task_reads');
                $hasSystemRoom = $this->columnExists('daily_tasks', 'is_system_room');

                $unreadTeamUpdates = $hasSystemRoom && $this->tableExists('daily_task_messages')
                    ? DailyTaskMessage::query()
                        ->whereHas('task', fn ($tq) => $tq->where('is_system_room', true))
                        ->where('user_id', '!=', $user->id)
                        ->whereRaw(
                            'daily_task_messages.id > COALESCE((SELECT MAX(m2.id) FROM daily_task_messages AS m2 WHERE m2.daily_task_id = daily_task_messages.daily_task_id AND m2.user_id = ?), 0)',
                            [$user->id]
                        )
                        ->when($hasReadsTable, fn ($mq) => $mq->whereRaw(
                            'daily_task_messages.id > COALESCE((SELECT MAX(r.last_read_message_id) FROM daily_task_reads AS r WHERE r.daily_task_id = daily_task_messages.daily_task_id AND r.user_id = ?), 0)',
                            [$user->id]
                        ))
                        ->count()
                    : 0;

                $webChatWaiting = $this->tableExists('web_chat_sessions')
                    ? WebChatSession::query()
                        ->where(fn ($q) => $q->where('needs_admin', true)->orWhere('unread_for_admin', '>', 0))
                        ->count()
                    : 0;

                if ($role === UserRole::Administrator) {
                    return [
                        ...$empty,
                        'unreadTeamUpdates' => $unreadTeamUpdates,
                        'webChatWaiting' => $webChatWaiting,
                        'connectedChannels' => Channel::query()->where('is_active', true)->count(),
                        'failedSyncs24h' => SyncLog::query()->where('created_at', '>=', $since24h)->where('status', 'failed')->count(),
                        'failedLogins24h' => LoginAuditLog::query()->where('created_at', '>=', $since24h)->whereIn('event', ['captcha_failed', 'login_failed', 'locked_out'])->count(),
                        'assistantReports' => $this->tableExists('assistant_reports')
                            ? AssistantReport::query()->where('status', 'open')->count()
                            : 0,
                        'accessRequests' => $this->hasPermissionTables()
                            ? AccessRequest::query()->where('status', 'pending')->count()
                            : 0,
                        'passwordHelp' => $this->tableExists('password_help_requests')
                            ? PasswordHelpRequest::query()->where('status', 'pending')->count()
                            : 0,
                        'openSystemAlerts' => $this->tableExists('system_alerts')
                            ? SystemAlert::query()->open()->count()
                            : 0,
                        'aiAttention' => $aiAttention(),
                    ];
                }

                $lowStock = app(InventoryService::class)->countLowStockSkus();

                $readyToShip = OmnichannelOrder::query()
                    ->where('status_unified', UnifiedOrderStatus::ReadyToShip->value)
                    ->count();

                $assistantRoomIds = app(NotGroupService::class)->assistantRoomIds();
                $hasUnreadIncoming = function ($q) use ($user, $hasReadsTable, $assistantRoomIds): void {
                    $q->whereHas('messages', function ($mq) use ($user, $hasReadsTable, $assistantRoomIds): void {
                        $mq->where(function ($w) use ($user, $assistantRoomIds): void {
                            $w->where('user_id', '!=', $user->id);
                            if ($assistantRoomIds !== []) {
                                $w->orWhere(fn ($b) => $b->where('message_type', 'status_update')->whereIn('daily_task_id', $assistantRoomIds));
                            }
                        })
                            ->whereRaw(
                                "daily_task_messages.id > COALESCE((SELECT MAX(m2.id) FROM daily_task_messages AS m2 WHERE m2.daily_task_id = daily_task_messages.daily_task_id AND m2.user_id = ? AND m2.message_type != 'status_update'), 0)",
                                [$user->id]
                            );

                        if ($hasReadsTable) {
                            $mq->whereRaw(
                                'daily_task_messages.id > COALESCE((SELECT MAX(r.last_read_message_id) FROM daily_task_reads AS r WHERE r.daily_task_id = daily_task_messages.daily_task_id AND r.user_id = ?), 0)',
                                [$user->id]
                            );
                        }
                    });
                };

                if ($role === UserRole::Owner) {
                    $pendingTasks = DailyTask::query()
                        ->visibleTo($user)
                        ->where(function ($q) use ($hasUnreadIncoming, $hasSystemRoom): void {
                            $q->where(function ($st) use ($hasSystemRoom): void {
                                $st->when($hasSystemRoom, fn ($r) => $r->where('is_system_room', false))
                                    ->where('status', TaskStatus::Submitted->value);
                            })->orWhere($hasUnreadIncoming);
                        })
                        ->count();

                    $pendingVips = CrmCustomer::query()->where('membership_status', 'pending')->count();

                    return [
                        ...$empty,
                        'readyToShip' => $readyToShip,
                        'lowStock' => $lowStock,
                        'pendingVips' => $pendingVips,
                        'pendingTasks' => $pendingTasks,
                        'unreadTeamUpdates' => $unreadTeamUpdates,
                        'aiAttention' => $aiAttention(),
                        'webChatWaiting' => $webChatWaiting,
                    ];
                }

                $pendingTasks = DailyTask::query()
                    ->visibleTo($user)
                    ->where(function ($q) use ($user): void {
                        $q->where('assigned_to', $user->id)
                            ->orWhere('created_by', $user->id)
                            ->orWhereNull('assigned_to')
                            ->orWhereHas('messages', fn ($mq) => $mq->where('user_id', $user->id));
                    })
                    ->where(function ($q) use ($hasUnreadIncoming, $user, $hasSystemRoom): void {
                        $q->where(function ($sub) use ($user, $hasSystemRoom): void {
                            $sub->when($hasSystemRoom, fn ($r) => $r->where('is_system_room', false))
                                ->where(fn ($inner) => $inner->where('assigned_to', $user->id)->orWhereNull('assigned_to'))
                                ->whereIn('status', [
                                    TaskStatus::Pending->value,
                                    TaskStatus::Revision->value,
                                ]);
                        })->orWhere($hasUnreadIncoming);
                    })
                    ->count();

                return [
                    ...$empty,
                    'readyToShip' => $readyToShip,
                    'lowStock' => $lowStock,
                    'pendingTasks' => $pendingTasks,
                    'unreadTeamUpdates' => $unreadTeamUpdates,
                    'aiAttention' => $aiAttention(),
                    'webChatWaiting' => $webChatWaiting,
                ];
            },
            'adminAlerts' => function () use ($user, $role): ?array {
                if ($user === null || ! in_array($role, [UserRole::Administrator, UserRole::Owner], true) || ! $this->hasAppTables()) {
                    return null;
                }

                return app(SystemAlertService::class)->summaryForAdmin(6, $role === UserRole::Administrator);
            },
            'stockAlerts' => function () use ($user): ?array {
                if ($user === null || ! $this->hasAppTables()) {
                    return null;
                }

                return app(StockAlertService::class)->summary(50);
            },
            'apiConnectionStatus' => function () use ($user, $role): ?array {
                if ($user === null || ! in_array($role, [UserRole::Administrator, UserRole::Owner], true) || ! $this->hasAppTables()) {
                    return null;
                }

                return app(ApiConnectionMonitorService::class)->snapshot();
            },
            'quickTaskAssignees' => function () use ($user, $role): array {
                if ($user === null || ! in_array($role, [UserRole::Owner, UserRole::Karyawan], true) || ! $this->hasAppTables()) {
                    return [];
                }

                return User::query()
                    ->where('is_active', true)
                    ->whereIn(
                        'role',
                        $role === UserRole::Owner
                            ? [UserRole::Karyawan->value]
                            : [UserRole::Owner->value, UserRole::Karyawan->value]
                    )
                    ->orderByRaw("CASE WHEN role = 'owner' THEN 0 ELSE 1 END")
                    ->orderBy('name')
                    ->get(['id', 'name', 'email', 'role', 'avatar_path', 'avatar_preset', 'updated_at'])
                    ->map(fn (User $u): array => [
                        'id' => $u->id,
                        'name' => $u->name,
                        'email' => $u->email,
                        'role_label' => $u->userRole()->label(),
                        'avatar_url' => $u->avatarUrl(),
                        'avatar_preset' => $u->resolvedAvatarPreset(),
                    ])
                    ->all();
            },
            'quickChatGroups' => function () use ($user, $role): array {
                if ($user === null || ! in_array($role, [UserRole::Owner, UserRole::Karyawan], true) || ! $this->hasAppTables()) {
                    return [];
                }
                if (! $this->columnExists('daily_tasks', 'room_kind')) {
                    return [];
                }

                return DailyTask::query()
                    ->where('room_kind', DailyTask::KIND_GROUP)
                    ->where('is_system_room', false)
                    ->visibleTo($user)
                    ->withCount('recipients')
                    ->orderByLatestActivity()
                    ->get(['id', 'title', 'created_by'])
                    ->map(fn (DailyTask $g): array => [
                        'id' => $g->id,
                        'title' => $g->title,
                        'member_count' => (int) $g->recipients_count + 1,
                    ])
                    ->values()
                    ->all();
            },
            'pinnedNotes' => function () use ($user, $role): array {
                if ($user === null || ! in_array($role, [UserRole::Owner, UserRole::Karyawan], true) || ! $this->hasAppTables()) {
                    return [];
                }

                $hasReadsTable = $this->tableExists('daily_task_reads');

                $withRelations = [
                    'creator:id,name,role,avatar_path,avatar_preset,updated_at',
                    'assignee:id,name,email,role,avatar_path,avatar_preset,updated_at',
                    'recipients:id,name,role,avatar_path,avatar_preset,updated_at',
                    'messages' => fn ($q) => $q->with('sender:id,name,role,avatar_path,avatar_preset,updated_at')->orderBy('id'),
                ];
                if ($hasReadsTable) {
                    $withRelations['reads'] = fn ($q) => $q->where('user_id', $user->id);
                }

                return DailyTask::query()
                    ->with($withRelations)
                    ->withCount([
                        'messages',
                        'messages as attachments_count' => fn ($q) => $q->whereNotNull('attachment_path'),
                        'messages as proof_count' => fn ($q) => $q->where('is_proof', true),
                    ])
                    ->visibleTo($user)
                    ->regular()
                    ->where('is_pinned_note', true)
                    ->where('status', '!=', TaskStatus::Completed->value)
                    ->when($role === UserRole::Karyawan, function ($query) use ($user): void {
                        $query->where(function ($sub) use ($user): void {
                            $sub->where('assigned_to', $user->id)
                                ->orWhereHas('recipients', fn ($r) => $r->whereKey($user->id))
                                ->orWhereNull('assigned_to');
                        });
                    })
                    ->orderByLatestActivity()
                    ->limit(5)
                    ->get()
                    ->map(function (DailyTask $task) use ($user, $hasReadsTable): array {
                        $latestAttachment = $task->messages->whereNotNull('attachment_path')->last();
                        $latestMessage = $task->messages->last();
                        $lastReadId = $hasReadsTable ? (int) ($task->reads->first()?->last_read_message_id ?? 0) : 0;
                        $lastMineId = (int) ($task->messages->where('user_id', $user->id)->max('id') ?? 0);
                        $cutoffId = max($lastReadId, $lastMineId);
                        $unreadCount = $task->messages
                            ->filter(fn ($m): bool => $m->id > $cutoffId && $m->user_id !== $user->id)
                            ->count();

                        $latestPreview = $latestMessage !== null
                            ? (($latestMessage->user_id === $user->id
                                ? 'Anda'
                                : ($latestMessage->sender?->name ?? 'Tim'))
                                .': '.Str::limit($latestMessage->message, 80))
                            : null;

                        $sourceLabel = $task->source_label === 'Tugas Harian dan Feedback'
                            ? 'Chat dan Tugas'
                            : $task->source_label;

                        $isDirect = $this->columnExists('daily_tasks', 'room_kind')
                            && $task->room_kind === DailyTask::KIND_DIRECT;
                        $displayTitle = $isDirect
                            ? ($task->directPeerFor($user)?->name ?? $task->title)
                            : $task->title;

                        return [
                            'id' => $task->id,
                            'title' => $displayTitle,
                            'description' => $task->description,
                            'priority' => $task->priority->value,
                            'priority_label' => $task->priority->label(),
                            'status' => $task->status->value,
                            'status_label' => $task->status->label(),
                            'task_date' => $task->task_date->toDateString(),
                            'due_time' => $task->due_time,
                            'creator_name' => $task->creator?->name ?? 'Owner',
                            'creator_avatar_url' => $task->creator?->avatarUrl(),
                            'creator_avatar_preset' => $task->creator?->resolvedAvatarPreset() ?? 'owner_female',
                            'assignee_name' => $task->assignee?->name ?? 'Semua Karyawan',
                            'assignee_email' => $task->assignee?->email,
                            'assignee_avatar_url' => $task->assignee?->avatarUrl(),
                            'assignee_avatar_preset' => $task->assignee?->resolvedAvatarPreset() ?? 'staff_casual',
                            'is_team' => $task->assigned_to === null,
                            'source_path' => $task->source_path,
                            'source_label' => $sourceLabel,
                            'messages_count' => (int) ($task->getAttribute('messages_count') ?? 0),
                            'attachments_count' => (int) ($task->getAttribute('attachments_count') ?? 0),
                            'proof_count' => (int) ($task->getAttribute('proof_count') ?? 0),
                            'unread_count' => $unreadCount,
                            'latest_message_preview' => $latestPreview,
                            'latest_attachment_url' => $latestAttachment !== null
                                ? route('tasks.attachments.show', [
                                    'dailyTask' => $task->id,
                                    'message' => $latestAttachment->id,
                                ])
                                : null,
                            'latest_attachment_name' => $latestAttachment?->attachment_name,
                        ];
                    })
                    ->all();
            },
        ];
    }

    /**
     * Identitas asisten chat (nama & avatar yang diatur Administrator).
     *
     * @return array{name: string, avatar_url: string|null, ai: bool}
     */
    private function assistantProps(): array
    {
        $settings = app(CrmSettingsService::class);
        $avatar = (string) $settings->get('assistant_avatar_path');
        $hasAvatar = $avatar !== '' && Storage::disk('local')->exists($avatar);

        return [
            'name' => (string) $settings->get('assistant_name') ?: 'Asisten Junso',
            'avatar_url' => $hasAvatar ? route('assistant.avatar', ['v' => crc32($avatar)]) : null,
            'ai' => app(GeminiAssistant::class)->isConfigured(),
            'briefing_time' => app(BriefingService::class)->briefingTime(),
        ];
    }

    private static ?bool $permissionTablesReady = null;

    private function hasPermissionTables(): bool
    {
        if (self::$permissionTablesReady !== null && ! app()->runningUnitTests()) {
            return self::$permissionTablesReady;
        }

        return self::$permissionTablesReady = Schema::hasTable('user_permissions') && Schema::hasTable('activity_events');
    }

    /** @return array{species: string, species_label: string, accessory: string, pet_name: string}|null */
    private function petBadgeFor(User $user): ?array
    {
        try {
            if (! Schema::hasTable('attendance_pets') || ! Schema::hasColumn('attendance_pets', 'hatched_at')) {
                return null;
            }

            return app(\App\Services\Attendance\AttendancePetService::class)->profileBadge($user);
        } catch (\Throwable) {
            return null;
        }
    }

    private function hasAppTables(): bool
    {
        if (self::$tablesReady !== null && ! app()->runningUnitTests()) {
            return self::$tablesReady;
        }

        $ready = Schema::hasTable('omnichannel_orders')
            && Schema::hasTable('daily_tasks')
            && Schema::hasColumn('daily_tasks', 'is_pinned_note')
            && Schema::hasColumn('daily_task_messages', 'attachment_path');
        self::$tablesReady = $ready;

        return $ready;
    }
}
