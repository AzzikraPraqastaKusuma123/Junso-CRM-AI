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
use App\Services\Social\ThreadsConnectionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Pemantau menyeluruh seluruh koneksi API Junso CRM:
 * Website junso.id, TikTok Shop, Shopee Toko, TikTok Konten, Shopee Video,
 * Shopee Live, Meta (Instagram & Facebook), serta AI Provider (Gemini / OpenAI).
 *
 * Memberi notifikasi otomatis bila belum semua API terhubung, dan otomatis
 * menutup peringatan begitu seluruh koneksi lengkap & aktif.
 *
 * Koneksi yang kuncinya lengkap tetapi sinkronnya gagal terus ditandai "Sinkron Gagal",
 * bukan "Terhubung". Integrasi tambahan seperti Threads, iklan, gudang, Accurate, WA Gateway,
 * dan Telegram ikut ditampilkan sebagai daftar opsional tanpa memicu peringatan.
 */
class ApiConnectionMonitorService
{
    public const ALERT_CODE = 'api.incomplete_connections';

    private const NOTIFY_COOLDOWN_HOURS = 12;

    /** Topik sinkron dianggap gagal terus bila gagal minimal sekian kali sejak sukses terakhir. */
    public const SYNC_FAIL_MIN = 3;

    /** Gagal yang terjadi kurang dari sekian jam setelah sukses terakhir dianggap gangguan sesaat. */
    public const SYNC_GRACE_HOURS = 2;

    /** Hanya topik yang masih gagal dalam rentang ini yang dilaporkan, supaya topik lama tidak terus muncul. */
    public const SYNC_ACTIVE_HOURS = 6;

    /** Topik yang bukan sinkron rutin: webhook, uji coba, impor manual, dan pengisian riwayat. */
    private const SYNC_IGNORED_TOPICS = ['channel.test', 'orders.csv_import', 'eskalasi', 'affiliate.marketplace_probe'];

    /** Koneksi tanpa toko yang punya topik sinkron sendiri. */
    private const TOPIC_ITEM = [
        'tiktok_content.sync' => 'tiktok_content',
        'meta.organic_feeds_sync' => 'meta',
        'shopee_video.sync' => 'shopee_video',
        'shopee_live.sync' => 'shopee_live',
    ];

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
        private readonly ThreadsConnectionService $threads,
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

        // 4. TikTok Konten (Display API). Token yang ditolak TikTok tidak boleh tampil Terhubung.
        $tcReconnect = $this->tiktokContent->isConnected() && $this->tiktokContent->needsReconnect();
        $tcItem = $this->buildOAuthItem(
            key: 'tiktok_content',
            name: 'TikTok Konten',
            group: 'social',
            configured: $this->tiktokContent->isConfigured(),
            connected: $this->tiktokContent->isConfigured() && $this->tiktokContent->isConnected() && ! $tcReconnect,
            expired: $tcReconnect,
            missingKeyMsg: 'Client Key dan Client Secret TikTok Konten belum diisi.',
            needsOauthMsg: 'Kunci sudah diisi, akun TikTok konten belum disambungkan.',
            oauthUrl: '/settings',
        );
        if ($tcReconnect && str_contains(strtolower((string) $this->settings->get('tiktok_content_last_error')), 'client key or secret')) {
            $tcItem['status_label'] = 'Kunci Ditolak';
            $tcItem['detail'] = 'TikTok menolak Client Key atau Client Secret. Salin ulang keduanya dari TikTok for Developers, simpan di Setelan API, lalu klik Sambungkan Ulang.';
            $tcItem['action_label'] = 'Perbaiki Kunci';
        }
        $items[] = $tcItem;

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
        $metaProblem = $this->metaConnection->problem();
        $metaItem = $this->buildOAuthItem(
            key: 'meta',
            name: 'Meta (IG dan FB)',
            group: 'social',
            configured: $this->metaConnection->isConfigured(),
            connected: $this->metaConnection->isConfigured() && $this->metaConnection->isConnected() && $metaProblem === null,
            expired: $this->metaConnection->isConnected() && $metaProblem !== null,
            missingKeyMsg: 'App ID dan App Secret Meta belum diisi.',
            needsOauthMsg: 'Kunci Meta sudah diisi, Halaman FB / akun IG belum disambungkan.',
            oauthUrl: '/settings',
        );
        if ($metaProblem !== null && $this->metaConnection->isConnected()) {
            $metaItem['detail'] = mb_substr($metaProblem, 0, 220);
        }
        $items[] = $metaItem;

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

        // Kunci lengkap belum tentu jalan: tandai koneksi yang sinkronnya gagal terus.
        $failing = $this->failingSyncs($channels->map(fn (Channel $c): int => (int) $c->id)->all()); // kunci = kode toko
        foreach ($items as $i => $item) {
            if ($item['connected'] && isset($failing[$item['key']])) {
                $items[$i] = $this->syncErrorItem($item, $failing[$item['key']]);
            }
        }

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
            'optional_items' => $this->optionalItems(),
        ];
    }

    /**
     * Integrasi tambahan yang ditampilkan tanpa memicu peringatan, karena tidak semua bisnis memakainya.
     *
     * @return list<array<string, mixed>>
     */
    private function optionalItems(): array
    {
        $filled = fn (string ...$keys): bool => collect($keys)->every(fn (string $k): bool => trim((string) $this->settings->get($k)) !== '');
        $metaConnected = $this->metaConnection->isConfigured() && $this->metaConnection->isConnected();
        $tiktokShopKey = $filled('tiktok_app_key', 'tiktok_app_secret');
        $shopeeKey = $filled('shopee_partner_id', 'shopee_partner_key');
        $item = function (string $key, string $name, bool $configured, bool $connected, string $missing, string $needs, string $url): array {
            $built = $this->buildOAuthItem(key: $key, name: $name, group: 'optional', configured: $configured, connected: $connected, expired: false, missingKeyMsg: $missing, needsOauthMsg: $needs, oauthUrl: $url);
            if ($built['status'] === 'needs_oauth') {
                $built['status_label'] = 'Belum Lengkap';
                $built['action_label'] = 'Lengkapi';
            }

            return [...$built, 'optional' => true];
        };

        $waReady = $filled('wa_group_token', 'wa_group_webhook_secret');
        $threadsProblem = $this->threads->problem();
        $threadsItem = $this->buildOAuthItem(
            key: 'threads',
            name: 'Threads',
            group: 'optional',
            configured: $this->threads->isConfigured(),
            connected: $this->threads->isConfigured() && $this->threads->isConnected() && $threadsProblem === null,
            expired: $this->threads->isConnected() && $threadsProblem !== null,
            missingKeyMsg: 'Threads App ID dan App Secret belum diisi.',
            needsOauthMsg: 'Kunci Threads sudah diisi, akun Threads belum disambungkan.',
            oauthUrl: '/settings',
        );
        if ($threadsProblem !== null && $this->threads->isConnected()) {
            $threadsItem['detail'] = mb_substr($threadsProblem, 0, 220);
        }
        $threadsItem['optional'] = true;

        return [
            $threadsItem,
            $item('meta_ads', 'Meta Ads', $filled('meta_ad_account_id'), $filled('meta_ad_account_id') && $metaConnected,
                'Meta Ad Account ID belum diisi.', 'Ad Account ID sudah diisi, akun Meta belum disambungkan.', '/settings'),
            $item('meta_capi', 'Meta Pixel dan CAPI', $filled('meta_pixel_id', 'meta_capi_access_token'), $filled('meta_pixel_id', 'meta_capi_access_token') && (bool) $this->settings->get('meta_capi_enabled'),
                'Pixel ID dan token CAPI belum diisi.', 'Pixel dan token sudah diisi, CAPI belum dinyalakan.', '/settings'),
            $item('tiktok_ads', 'TikTok Ads', $filled('tiktok_ads_advertiser_id', 'tiktok_ads_access_token'), $filled('tiktok_ads_advertiser_id', 'tiktok_ads_access_token'),
                'Advertiser ID dan Access Token TikTok Ads belum diisi.', '', '/settings'),
            $item('tiktok_warehouse', 'Gudang TikTok Shop', $tiktokShopKey || $filled('tiktok_warehouse_app_key', 'tiktok_warehouse_app_secret'), ($tiktokShopKey || $filled('tiktok_warehouse_app_key', 'tiktok_warehouse_app_secret')) && $filled('tiktok_warehouse_id'),
                'Kunci TikTok Shop atau kunci gudang belum diisi.', 'Kunci sudah ada, Warehouse ID TikTok belum diisi.', '/settings'),
            $item('shopee_warehouse', 'Gudang Shopee', $shopeeKey || $filled('shopee_warehouse_partner_id', 'shopee_warehouse_partner_key'), ($shopeeKey || $filled('shopee_warehouse_partner_id', 'shopee_warehouse_partner_key')) && $filled('shopee_warehouse_location_id'),
                'Kunci Shopee atau kunci gudang belum diisi.', 'Kunci sudah ada, Location ID gudang Shopee belum diisi.', '/settings'),
            $item('accurate', 'Accurate Online', $filled('accurate_client_id', 'accurate_client_secret'), $filled('accurate_client_id', 'accurate_client_secret', 'accurate_access_token'),
                'Client ID dan Client Secret Accurate belum diisi.', 'Kunci sudah diisi, akun Accurate belum disambungkan.', '/settings'),
            $item('wa_gateway', 'WA Gateway bot grup', $waReady, $waReady && (bool) $this->settings->get('wa_group_enabled'),
                'Token gerbang dan kunci pengaman webhook belum diisi.', 'Kunci sudah diisi, bot grup belum dinyalakan.', '/admin/wa-groups'),
            $item('telegram', 'Peringatan Telegram', $filled('alert_telegram_bot_token', 'alert_telegram_chat_id'), $filled('alert_telegram_bot_token', 'alert_telegram_chat_id'),
                'Token bot dan Chat ID Telegram belum diisi.', '', '/settings'),
        ];
    }

    /**
     * Topik sinkron yang gagal terus per koneksi, disimpan 5 menit karena dipanggil di setiap halaman.
     *
     * @param  array<string, int>  $channelIds  kode toko ke ID toko
     * @return array<string, array{topic: string, failures: int, last_success: string|null, message: string}>
     */
    public function failingSyncs(array $channelIds): array
    {
        if (! Schema::hasTable('sync_logs')) {
            return [];
        }

        try {
            return Cache::remember('api-monitor:failing-syncs:'.md5(json_encode($channelIds)), 300, fn (): array => $this->computeFailingSyncs($channelIds));
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  array<string, int>  $channelIds
     * @return array<string, array{topic: string, failures: int, last_success: string|null, message: string}>
     */
    private function computeFailingSyncs(array $channelIds): array
    {
        $itemByChannel = [];
        foreach ([ChannelCode::WebJunso->value => 'web_junso', ChannelCode::TikTok->value => 'tiktok_shop', ChannelCode::Shopee->value => 'shopee_shop'] as $code => $key) {
            if (isset($channelIds[$code])) {
                $itemByChannel[$channelIds[$code]] = $key;
            }
        }

        $rows = DB::table('sync_logs')
            ->where('created_at', '>=', now()->subHours(48))
            ->whereIn('status', ['success', 'failed'])
            ->selectRaw('channel_id, topic, status, max(id) as last_id, max(created_at) as last_at')
            ->groupBy('channel_id', 'topic', 'status')
            ->get();

        $pairs = [];
        foreach ($rows as $r) {
            $pairs[($r->channel_id ?? '-').'|'.$r->topic][$r->status] = $r;
        }

        $out = [];
        foreach ($pairs as $id => $byStatus) {
            [$channelId, $topic] = explode('|', $id, 2);
            // Topik konten punya koneksi sendiri walau lognya memakai ID toko TikTok.
            $key = self::TOPIC_ITEM[$topic] ?? ($channelId === '-' ? null : ($itemByChannel[(int) $channelId] ?? null));
            $failed = $byStatus['failed'] ?? null;
            if ($key === null || $failed === null || $this->ignoredTopic($topic)) {
                continue;
            }
            $success = $byStatus['success'] ?? null;
            if ($success !== null && (int) $success->last_id > (int) $failed->last_id) {
                continue;
            }
            if (Carbon::parse($failed->last_at)->lt(now()->subHours(self::SYNC_ACTIVE_HOURS))) {
                continue;
            }

            $scope = fn () => DB::table('sync_logs')->where('topic', $topic)
                ->when($channelId === '-', fn ($q) => $q->whereNull('channel_id'), fn ($q) => $q->where('channel_id', (int) $channelId));
            $lastSuccessAt = $success?->last_at ?? $scope()->where('status', 'success')->max('created_at');
            if ($lastSuccessAt !== null && Carbon::parse($lastSuccessAt)->gt(now()->subHours(self::SYNC_GRACE_HOURS))) {
                continue;
            }
            $failures = $scope()->where('status', 'failed')
                ->when($success !== null, fn ($q) => $q->where('id', '>', (int) $success->last_id), fn ($q) => $q->where('created_at', '>=', now()->subHours(48)))
                ->count();
            if ($failures < self::SYNC_FAIL_MIN) {
                continue;
            }

            if (! isset($out[$key]) || $failures > $out[$key]['failures']) {
                $message = (string) $scope()->where('id', (int) $failed->last_id)->value('message');
                $out[$key] = [
                    'topic' => $topic,
                    'failures' => $failures,
                    'last_success' => $lastSuccessAt !== null ? Carbon::parse($lastSuccessAt)->toIso8601String() : null,
                    // Pesan dipotong dan deretan karakter panjang disamarkan agar token tidak ikut tampil.
                    'message' => Str::limit((string) preg_replace('/[A-Za-z0-9_\-]{28,}/', '[...]', $message), 160),
                ];
            }
        }

        return $out;
    }

    private function ignoredTopic(string $topic): bool
    {
        return in_array($topic, self::SYNC_IGNORED_TOPICS, true)
            || str_starts_with($topic, 'webhook.')
            || str_ends_with($topic, '_history');
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array{topic: string, failures: int, last_success: string|null, message: string}  $fail
     * @return array<string, mixed>
     */
    private function syncErrorItem(array $item, array $fail): array
    {
        $since = $fail['last_success'] !== null
            ? 'Terakhir berhasil '.Carbon::parse($fail['last_success'])->setTimezone('Asia/Jakarta')->translatedFormat('j M H.i').' WIB.'
            : 'Belum pernah berhasil dalam 2 hari terakhir.';
        $reconnect = in_array($item['key'], ['tiktok_content', 'meta', 'shopee_video', 'shopee_live'], true);

        return [
            ...$item,
            'connected' => false,
            'status' => 'sync_error',
            'status_label' => 'Sinkron Gagal',
            'detail' => "Kunci lengkap, tetapi sinkron {$fail['topic']} gagal terus: {$fail['failures']} kali dalam 2 hari terakhir. {$since} Pesan terakhir: {$fail['message']}",
            'action_label' => $reconnect ? 'Sambungkan Ulang' : 'Cek Koneksi',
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

                if (! app()->runningUnitTests()) {
                    try {
                        $userIds = User::query()
                            ->where('is_active', true)
                            ->where('role', UserRole::Administrator->value)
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
