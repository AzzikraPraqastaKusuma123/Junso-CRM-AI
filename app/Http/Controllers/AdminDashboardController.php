<?php

namespace App\Http\Controllers;

use App\Enums\ChannelCode;
use App\Enums\UserRole;
use App\Models\AccessRequest;
use App\Models\Channel;
use App\Models\CrmSetting;
use App\Models\LoginAuditLog;
use App\Models\SyncLog;
use App\Models\User;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\CrmSettingsService;
use App\Services\DatabaseBackupService;
use App\Services\LiveMonitorService;
use App\Services\OmnichannelSyncService;
use App\Services\Social\MetaPlatformSuiteService;
use App\Services\Social\ThreadsConnectionService;
use App\Services\SystemAlertService;
use App\Services\TikTokAffiliatePlatformService;
use App\Services\TokenMonitorService;
use App\Support\ScheduleCatchup;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

class AdminDashboardController extends Controller
{
    public function index(
        OmnichannelSyncService $sync,
        CrmSettingsService $settings,
        ShopeeAdapter $shopee,
        TikTokShopAdapter $tiktok,
        SystemAlertService $alerts,
        TokenMonitorService $tokens,
    ): Response {
        $sync->ensureDefaultChannels();

        $channels = Channel::query()
            ->where('code', '!=', ChannelCode::OfflineEvent->value)
            ->withCount('listings')
            ->orderBy('id')
            ->get()
            ->map(function (Channel $ch) use ($shopee, $tiktok): array {
                $configured = match ($ch->code) {
                    ChannelCode::WebJunso => $ch->is_active && $ch->last_synced_at !== null,
                    ChannelCode::Shopee => $shopee->isConfigured($ch),
                    ChannelCode::TikTok => $tiktok->isConfigured($ch),
                    ChannelCode::OfflineEvent => $ch->is_active,
                };

                return [
                    'id' => $ch->id,
                    'code' => $ch->code->value,
                    'name' => $ch->name,
                    'mode' => $configured ? 'live' : $ch->mode,
                    'is_configured' => $configured,
                    'is_active' => $ch->is_active,
                    'listings_count' => $ch->listings_count,
                    'last_synced_at' => $ch->last_synced_at?->toIso8601String(),
                ];
            })->values()->all();

        $since24h = now()->subDay();
        $securityStats = [
            'total_users' => User::query()->count(),
            'active_users' => User::query()->where('is_active', true)->count(),
            'admins' => User::query()->where('role', UserRole::Administrator->value)->count(),
            'owners' => User::query()->where('role', UserRole::Owner->value)->count(),
            'karyawans' => User::query()->where('role', UserRole::Karyawan->value)->count(),
            'login_success_24h' => LoginAuditLog::query()->where('created_at', '>=', $since24h)->where('event', 'login_success')->count(),
            'login_blocked_24h' => LoginAuditLog::query()->where('created_at', '>=', $since24h)->whereIn('event', ['captcha_failed', 'login_failed', 'locked_out', 'inactive_blocked'])->count(),
        ];

        $recentAuditLogs = LoginAuditLog::query()
            ->latest('id')
            ->limit(8)
            ->get()
            ->map(fn (LoginAuditLog $log): array => [
                'id' => $log->id,
                'email' => $log->email,
                'role' => $log->role,
                'event' => $log->event,
                'ip_address' => $log->ip_address,
                'note' => $log->note,
                'created_at' => $log->created_at?->toIso8601String(),
            ])
            ->all();

        $recentSyncLogs = SyncLog::query()
            ->with('channel:id,name')
            ->latest('id')
            ->limit(8)
            ->get()
            ->map(fn (SyncLog $log): array => [
                'id' => $log->id,
                'channel_name' => $log->channel?->name ?? 'System',
                'direction' => $log->direction,
                'topic' => $log->topic,
                'status' => $log->status,
                'message' => $log->message,
                'created_at' => $log->created_at?->toIso8601String(),
            ])
            ->all();

        $cfg = $settings->all();
        $tokenSummary = $tokens->summaryForDashboard();
        $aiBudget = $tokens->budgetStatus();

        // Antrean tindakan prioritas Admin: permintaan akses pending, token kritis/segera habis, dan status backup.
        $pendingAccessQuery = AccessRequest::query()->where('status', 'pending');
        $pendingAccessCount = (clone $pendingAccessQuery)->count();
        $pendingAccessItems = $pendingAccessQuery
            ->with('user:id,name,email,role')
            ->latest('id')
            ->limit(5)
            ->get()
            ->map(fn (AccessRequest $ar): array => [
                'id' => $ar->id,
                'user_name' => $ar->user?->name ?? 'Karyawan',
                'permission_label' => $ar->permission?->label() ?? (string) $ar->getRawOriginal('permission'),
                'reason' => $ar->reason,
                'created_at' => $ar->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $channelTokens = (array) ($tokenSummary['channel_tokens'] ?? []);
        $expiringTokens = collect($channelTokens)
            ->filter(fn (array $tk): bool => in_array($tk['status'] ?? '', ['expired', 'expiring_soon'], true)
                || (isset($tk['remaining_seconds']) && is_int($tk['remaining_seconds']) && $tk['remaining_seconds'] <= 48 * 3600))
            ->values()
            ->all();

        $backups = app(DatabaseBackupService::class)->listBackups();
        $latestBackup = $backups[0] ?? null;
        $backupStale = $latestBackup === null
            || (isset($latestBackup['created_at']) && Carbon::parse((string) $latestBackup['created_at'])->lt(now()->subHours(48)));

        $schedulerRaw = trim((string) (CrmSetting::get('scheduler_last_heartbeat_at') ?? ''));
        $schedulerAt = $schedulerRaw !== '' ? Carbon::parse($schedulerRaw) : null;
        $logPath = storage_path('logs/laravel.log');
        $logBytes = is_file($logPath) ? (int) filesize($logPath) : 0;

        // Matriks integrasi ringkas 1-klik (gabungan status toko, OAuth sosial, dan masa berlaku token).
        $channelsByCode = collect($channels)->keyBy('code');
        $integrationMatrix = collect($channelTokens)->map(function (array $tk) use ($channelsByCode): array {
            $code = (string) ($tk['code'] ?? '');
            $ch = $channelsByCode->get($code);
            $actionUrl = match ($code) {
                'tiktok_content' => '/settings#sec-tiktok-content',
                'meta' => '/settings#sec-meta',
                default => '/channels',
            };

            return [
                'key' => $code ?: (string) ($tk['id'] ?? ''),
                'code' => $code,
                'channel_id' => is_array($ch) ? (int) $ch['id'] : null,
                'name' => (string) ($tk['name'] ?? ''),
                'detail' => (string) ($tk['shop_name'] ?? ''),
                'listings_count' => is_array($ch) ? (int) ($ch['listings_count'] ?? 0) : null,
                'status' => (string) ($tk['status'] ?? 'unconfigured'),
                'remaining_label' => (string) ($tk['remaining_label'] ?? ''),
                'expires_at' => $tk['expires_at'] ?? null,
                'last_synced_at' => $tk['last_synced_at'] ?? (is_array($ch) ? ($ch['last_synced_at'] ?? null) : null),
                'can_refresh' => (bool) ($tk['can_refresh'] ?? false),
                'action_url' => $actionUrl,
            ];
        })->values()->all();

        $threadsStatus = app(ThreadsConnectionService::class)->status();
        $integrationMatrix[] = [
            'key' => 'threads',
            'code' => 'threads',
            'channel_id' => null,
            'name' => 'Threads API',
            'detail' => $threadsStatus['connected']
                ? '@'.($threadsStatus['username'] ?: 'threads')
                : ($threadsStatus['configured'] ? 'Siap disambungkan' : 'Belum diatur'),
            'listings_count' => null,
            'status' => $threadsStatus['connected'] ? 'active' : 'unconfigured',
            'remaining_label' => $threadsStatus['connected'] ? 'Token 60 hari (Auto-Refresh)' : 'Belum terhubung',
            'expires_at' => $threadsStatus['expires_at'] ?? null,
            'last_synced_at' => null,
            'can_refresh' => false,
            'action_url' => '/settings#sec-meta',
        ];

        return Inertia::render('admin/dashboard', [
            'schedulerHealth' => ScheduleCatchup::health(),
            'channels' => $channels,
            'webOverview' => $sync->getWebBridgeOverview(),
            'systemAlerts' => $alerts->summaryForAdmin(5),
            'tokenMonitor' => $tokenSummary,
            'integrationMatrix' => $integrationMatrix,
            'actionQueue' => [
                'pending_access_count' => $pendingAccessCount,
                'pending_access' => $pendingAccessItems,
                'expiring_tokens' => $expiringTokens,
                'latest_backup' => $latestBackup,
                'backup_stale' => $backupStale,
                'backups_count' => count($backups),
            ],
            'serverHealth' => [
                'scheduler_last_heartbeat_at' => $schedulerAt?->toIso8601String(),
                'scheduler_alive' => $schedulerAt !== null && $schedulerAt->gte(now()->subMinutes(10)),
                'log_size_bytes' => $logBytes,
                'backups_count' => count($backups),
                'latest_backup_at' => $latestBackup['created_at'] ?? null,
                'ai_budget' => $aiBudget,
                'php_version' => PHP_VERSION,
            ],
            // Pantauan LIVE & konten (tanpa rupiah untuk Administrator).
            'liveMonitor' => app(LiveMonitorService::class)->dashboard((bool) auth()->user()?->canViewFinancialReports()),
            // Pantauan dan kendali TikTok Shop Affiliate (tanpa rupiah untuk Administrator).
            'tiktokAffiliate' => app(TikTokAffiliatePlatformService::class)->dashboardWidget(false),
            // Pantauan dan kendali Ekosistem Meta (tanpa rupiah untuk Administrator).
            'metaSuite' => app(MetaPlatformSuiteService::class)->dashboardWidget(false),
            'securityStats' => $securityStats,
            'recentAuditLogs' => $recentAuditLogs,
            'recentSyncLogs' => $recentSyncLogs,
            'systemConfig' => [
                'junso_web_configured' => trim((string) ($cfg['junso_web_base_url'] ?? '')) !== '' && trim((string) ($cfg['junso_bridge_secret'] ?? '')) !== '',
                'junso_web_url' => (string) ($cfg['junso_web_base_url'] ?? ''),
                'shopee_env' => 'production',
                'tiktok_env' => 'production',
                'ai_provider' => (string) ($cfg['ai_provider'] ?? 'local'),
                'auto_sync_stock' => (bool) ($cfg['auto_sync_stock'] ?? true),
                'sync_failed_24h' => SyncLog::query()->where('created_at', '>=', $since24h)->where('status', 'failed')->count(),
                'sync_success_24h' => SyncLog::query()->where('created_at', '>=', $since24h)->where('status', 'success')->count(),
            ],
        ]);
    }
}
