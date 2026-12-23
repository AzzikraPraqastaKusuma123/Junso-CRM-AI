<?php

namespace App\Http\Controllers;

use App\Enums\ChannelCode;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\LoginAuditLog;
use App\Models\SyncLog;
use App\Models\User;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\CrmSettingsService;
use App\Services\LiveMonitorService;
use App\Services\OmnichannelSyncService;
use App\Services\Social\MetaPlatformSuiteService;
use App\Services\SystemAlertService;
use App\Services\TikTokAffiliatePlatformService;
use App\Services\TokenMonitorService;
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

        return Inertia::render('admin/dashboard', [
            'channels' => $channels,
            'webOverview' => $sync->getWebBridgeOverview(),
            'systemAlerts' => $alerts->summaryForAdmin(5),
            'tokenMonitor' => $tokens->summaryForDashboard(),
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
