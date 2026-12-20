<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\Channel;
use App\Models\SystemAlert;
use App\Models\User;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\Channels\WebsiteJunsoAdapter;
use App\Services\Push\WebPushService;
use App\Services\Social\MetaConnectionService;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Pemantau menyeluruh seluruh koneksi API Junso CRM:
 * Website junso.id, TikTok Shop, Shopee Toko, TikTok Konten, Shopee Video,
 * Shopee Live, Meta (Instagram & Facebook), serta AI Provider (Gemini / OpenAI).
 *
 * Memberi notifikasi otomatis bila belum semua API terhubung, dan otomatis
 * menutup peringatan begitu seluruh koneksi lengkap & aktif.
 */
class ApiConnectionMonitorService
{
    public const ALERT_CODE = 'api.incomplete_connections';

    private const NOTIFY_COOLDOWN_HOURS = 12;

    public function __construct(
        private readonly CrmSettingsService $settings,
        private readonly WebsiteJunsoAdapter $webAdapter,
        private readonly TikTokShopAdapter $tiktokAdapter,
        private readonly ShopeeAdapter $shopeeAdapter,
        private readonly TikTokContentService $tiktokContent,
        private readonly ShopeeContentLiveService $shopeeMedia,
        private readonly MetaConnectionService $metaConnection,
        private readonly SystemAlertService $alerts,
        private readonly ActivityService $activity,
        private readonly WebPushService $webPush,
    ) {}

    /**
     * Snapshot cepat status semua 8 koneksi API tanpa panggilan HTTP keluar.
     *
     * @return array{
     *   total: int,
     *   connected_count: int,
     *   disconnected_count: int,
     *   all_connected: bool,
     *   disconnected_names: list<string>,
     *   items: list<array{
     *     key: string,
     *     name: string,
     *     group: string,
     *     configured: bool,
     *     connected: bool,
     *     status: string,
     *     status_label: string,
     *     detail: string,
     *     action_url: string,
     *     action_label: string
     *   }>
     * }
     */
    public function snapshot(): array
    {
        $channels = Schema::hasTable('channels')
            ? Channel::query()
                ->whereIn('code', [ChannelCode::WebJunso->value, ChannelCode::TikTok->value, ChannelCode::Shopee->value])
                ->get()
                ->keyBy(fn (Channel $c): string => $c->code->value)
            : collect();

        $items = [];

        // 1. Website junso.id (Bridge API)
        $webConfigured = $this->webAdapter->isConfigured();
        $items[] = [
            'key' => 'web_junso',
            'name' => 'Website junso.id',
            'group' => 'store',
            'configured' => $webConfigured,
            'connected' => $webConfigured,
            'status' => $webConfigured ? 'connected' : 'not_configured',
            'status_label' => $webConfigured ? 'Terhubung' : 'Belum Diatur',
            'detail' => $webConfigured
                ? 'URL Bridge dan secret aktif.'
                : 'URL Bridge atau Bridge Secret belum diisi di Setelan API.',
            'action_url' => '/settings',
            'action_label' => 'Atur Bridge',
        ];

        // 2. TikTok Shop API
        /** @var Channel|null $tiktokCh */
        $tiktokCh = $channels->get(ChannelCode::TikTok->value);
        $ttKeySet = trim((string) $this->settings->get('tiktok_app_key')) !== ''
            && trim((string) $this->settings->get('tiktok_app_secret')) !== '';
        $ttConnected = $tiktokCh !== null && $this->tiktokAdapter->isConfigured($tiktokCh);
        $ttExpired = $ttConnected && $tiktokCh->token_expires_at !== null && $tiktokCh->token_expires_at->lte(now());
        $items[] = $this->buildOAuthItem(
            key: 'tiktok_shop',
            name: 'TikTok Shop',
            group: 'store',
            configured: $ttKeySet,
            connected: $ttConnected && ! $ttExpired,
            expired: $ttExpired,
            missingKeyMsg: 'App Key dan App Secret TikTok Shop belum diisi.',
            needsOauthMsg: 'API Key sudah diisi, tetapi akun toko TikTok belum di-authorize.',
            oauthUrl: '/channels',
        );

        // 3. Shopee Toko API
        /** @var Channel|null $shopeeCh */
        $shopeeCh = $channels->get(ChannelCode::Shopee->value);
        $spKeySet = trim((string) $this->settings->get('shopee_partner_id')) !== ''
            && trim((string) $this->settings->get('shopee_partner_key')) !== '';
        $spConnected = $shopeeCh !== null && $this->shopeeAdapter->isConfigured($shopeeCh);
        $spExpired = $spConnected && $shopeeCh->token_expires_at !== null && $shopeeCh->token_expires_at->lte(now());
        $items[] = $this->buildOAuthItem(
            key: 'shopee_shop',
            name: 'Shopee Toko',
            group: 'store',
            configured: $spKeySet,
            connected: $spConnected && ! $spExpired,
            expired: $spExpired,
            missingKeyMsg: 'Partner ID dan Partner Key Shopee belum diisi.',
            needsOauthMsg: 'API Key sudah diisi, tetapi akun toko Shopee belum di-authorize.',
            oauthUrl: '/channels',
        );

        // 4. TikTok Konten (Display API)
        $items[] = $this->buildOAuthItem(
            key: 'tiktok_content',
            name: 'TikTok Konten',
            group: 'social',
            configured: $this->tiktokContent->isConfigured(),
            connected: $this->tiktokContent->isConfigured() && $this->tiktokContent->isConnected(),
            expired: false,
            missingKeyMsg: 'Client Key dan Client Secret TikTok Konten belum diisi.',
            needsOauthMsg: 'Kunci sudah diisi, akun TikTok konten belum disambungkan.',
            oauthUrl: '/settings',
        );

        // 5. Shopee Video API
        $items[] = $this->buildOAuthItem(
            key: 'shopee_video',
            name: 'Shopee Video',
            group: 'social',
            configured: $this->shopeeMedia->isVideoConfigured(),
            connected: $this->shopeeMedia->isVideoConfigured() && $this->shopeeMedia->isVideoConnected(),
            expired: false,
            missingKeyMsg: 'Partner ID dan Key Shopee Video belum diisi.',
            needsOauthMsg: 'Kunci sudah diisi, akun Shopee Video belum disambungkan.',
            oauthUrl: '/settings',
        );

        // 6. Shopee Live API
        $items[] = $this->buildOAuthItem(
            key: 'shopee_live',
            name: 'Shopee Live',
            group: 'social',
            configured: $this->shopeeMedia->isLiveConfigured(),
            connected: $this->shopeeMedia->isLiveConfigured() && $this->shopeeMedia->isLiveConnected(),
            expired: false,
            missingKeyMsg: 'Partner ID dan Key Shopee Live belum diisi.',
            needsOauthMsg: 'Kunci sudah diisi, akun Shopee Live belum disambungkan.',
            oauthUrl: '/settings',
        );

        // 7. Meta (Instagram & Facebook)
        $items[] = $this->buildOAuthItem(
            key: 'meta',
            name: 'Meta (IG dan FB)',
            group: 'social',
            configured: $this->metaConnection->isConfigured(),
            connected: $this->metaConnection->isConfigured() && $this->metaConnection->isConnected(),
            expired: false,
            missingKeyMsg: 'App ID dan App Secret Meta belum diisi.',
            needsOauthMsg: 'Kunci Meta sudah diisi, Halaman FB / akun IG belum disambungkan.',
            oauthUrl: '/settings',
        );

        // 8. AI Provider (Gemini / OpenAI)
        $aiProvider = strtolower(trim((string) $this->settings->get('ai_provider')));
        $aiKey = trim((string) $this->settings->get('ai_api_key'));
        $aiConnected = in_array($aiProvider, ['gemini', 'openai'], true) && $aiKey !== '';
        $items[] = [
            'key' => 'ai',
            'name' => 'AI (Gemini / OpenAI)',
            'group' => 'ai',
            'configured' => $aiConnected,
            'connected' => $aiConnected,
            'status' => $aiConnected ? 'connected' : 'not_configured',
            'status_label' => $aiConnected ? 'Terhubung' : 'Belum Diatur',
            'detail' => $aiConnected
                ? 'Provider '.strtoupper($aiProvider).' aktif.'
                : 'API Key Gemini atau OpenAI belum diisi di Setelan API.',
            'action_url' => '/settings',
            'action_label' => 'Atur AI',
        ];

        $connectedCount = 0;
        $disconnectedNames = [];
        foreach ($items as $item) {
            if ($item['connected']) {
                $connectedCount++;
            } else {
                $disconnectedNames[] = $item['name'];
            }
        }

        $total = count($items);
        $disconnectedCount = $total - $connectedCount;

        return [
            'total' => $total,
            'connected_count' => $connectedCount,
            'disconnected_count' => $disconnectedCount,
            'all_connected' => $disconnectedCount === 0,
            'disconnected_names' => $disconnectedNames,
            'items' => $items,
        ];
    }

    /**
     * Sinkronkan status koneksi API ke Alert Sistem, Lonceng Notifikasi, dan Push HP (anti-spam).
     *
     * @return array<string, mixed>
     */
    public function syncAlerts(bool $notifyUsers = true): array
    {
        $snap = $this->snapshot();

        if ($snap['all_connected']) {
            $this->alerts->resolveByCode(
                self::ALERT_CODE,
                null,
                "Seluruh {$snap['total']} koneksi API sudah terhubung aktif.",
            );

            return $snap;
        }

        $missingList = implode(', ', $snap['disconnected_names']);
        $title = "{$snap['disconnected_count']} dari {$snap['total']} koneksi API belum terhubung";
        $message = "API yang belum terhubung: {$missingList}. Lengkapi API Key atau sambungkan akun OAuth agar semua fitur sinkron penuh.";

        $disconnectedKeys = array_values(array_map(
            fn (array $it): string => $it['key'],
            array_filter($snap['items'], fn (array $it): bool => ! $it['connected']),
        ));

        $severity = $snap['connected_count'] === 0
            ? SystemAlert::SEVERITY_CRITICAL
            : SystemAlert::SEVERITY_WARNING;

        $this->alerts->report(
            code: self::ALERT_CODE,
            title: $title,
            message: $message,
            channel: null,
            severity: $severity,
            actionHint: 'Buka Setelan API (/settings) atau Toko Online (/channels) untuk menyambungkan API yang tersisa.',
            actionUrl: '/settings',
            context: [
                'connected_count' => $snap['connected_count'],
                'total' => $snap['total'],
                'disconnected_keys' => $disconnectedKeys,
            ],
        );

        if ($notifyUsers && Schema::hasTable('activity_events')) {
            $actionKey = 'api.incomplete.'.substr(md5(implode(',', $disconnectedKeys)), 0, 12);
            $recentlySent = ActivityEvent::query()
                ->where('action', $actionKey)
                ->where('created_at', '>=', now()->subHours(self::NOTIFY_COOLDOWN_HOURS))
                ->exists();

            if (! $recentlySent) {
                $this->activity->record(null, 'Koneksi API', $message, $message, '/settings', null, UserRole::Administrator, $actionKey);
                $this->activity->record(null, 'Koneksi API', $message, $message, '/owner', null, UserRole::Owner, $actionKey);

                if (! app()->runningUnitTests()) {
                    try {
                        $userIds = User::query()
                            ->where('is_active', true)
                            ->whereIn('role', [UserRole::Administrator->value, UserRole::Owner->value])
                            ->pluck('id')
                            ->map(fn ($id): int => (int) $id)
                            ->all();

                        if ($userIds !== []) {
                            $this->webPush->sendToUsers($userIds, [
                                'title' => $title,
                                'body' => $message,
                                'url' => '/settings',
                                'tag' => self::ALERT_CODE,
                            ]);
                        }
                    } catch (Throwable) {
                        // Abaikan error layanan push.
                    }
                }
            }
        }

        return $snap;
    }

    /**
     * @return array{
     *   key: string,
     *   name: string,
     *   group: string,
     *   configured: bool,
     *   connected: bool,
     *   status: string,
     *   status_label: string,
     *   detail: string,
     *   action_url: string,
     *   action_label: string
     * }
     */
    private function buildOAuthItem(
        string $key,
        string $name,
        string $group,
        bool $configured,
        bool $connected,
        bool $expired,
        string $missingKeyMsg,
        string $needsOauthMsg,
        string $oauthUrl,
    ): array {
        if ($connected) {
            return [
                'key' => $key,
                'name' => $name,
                'group' => $group,
                'configured' => true,
                'connected' => true,
                'status' => 'connected',
                'status_label' => 'Terhubung',
                'detail' => 'Koneksi API dan otorisasi aktif.',
                'action_url' => $oauthUrl,
                'action_label' => 'Kelola',
            ];
        }

        if ($expired) {
            return [
                'key' => $key,
                'name' => $name,
                'group' => $group,
                'configured' => true,
                'connected' => false,
                'status' => 'token_expired',
                'status_label' => 'Token Habis',
                'detail' => 'Token otorisasi kedaluwarsa, perlu diperbarui atau sambung ulang.',
                'action_url' => $oauthUrl,
                'action_label' => 'Perbarui Token',
            ];
        }

        if ($configured) {
            return [
                'key' => $key,
                'name' => $name,
                'group' => $group,
                'configured' => true,
                'connected' => false,
                'status' => 'needs_oauth',
                'status_label' => 'Perlu OAuth',
                'detail' => $needsOauthMsg,
                'action_url' => $oauthUrl,
                'action_label' => 'Sambungkan Akun',
            ];
        }

        return [
            'key' => $key,
            'name' => $name,
            'group' => $group,
            'configured' => false,
            'connected' => false,
            'status' => 'not_configured',
            'status_label' => 'Belum Diatur',
            'detail' => $missingKeyMsg,
            'action_url' => '/settings',
            'action_label' => 'Isi API Key',
        ];
    }
}
