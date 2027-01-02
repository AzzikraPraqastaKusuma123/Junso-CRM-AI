<?php

namespace App\Http\Controllers;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\CrmSetting;
use App\Models\SyncLog;
use App\Models\SystemAlert;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\CrmSettingsService;
use App\Services\OmnichannelSyncService;
use App\Services\ShopeeContentLiveService;
use App\Services\ShopeeFinanceSyncService;
use App\Services\ShopeeHealthMonitorService;
use App\Services\SystemAlertService;
use App\Services\TikTokAffiliateSyncService;
use App\Services\TikTokContentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class ChannelController extends Controller
{
    private const TIKTOK_STATE_KEY = 'tiktok_oauth_state';

    private const SHOPEE_STATE_KEY = 'shopee_oauth_state';

    public function index(
        Request $request,
        OmnichannelSyncService $sync,
        ShopeeAdapter $shopee,
        TikTokShopAdapter $tiktok,
        CrmSettingsService $settings,
    ): Response {
        $sync->ensureDefaultChannels();

        // State acak sekali pakai untuk melindungi callback OAuth TikTok dan Shopee dari CSRF.
        $tiktokState = (string) $request->session()->get(self::TIKTOK_STATE_KEY, '');
        if ($tiktokState === '') {
            $tiktokState = Str::random(40);
            $request->session()->put(self::TIKTOK_STATE_KEY, $tiktokState);
        }
        $shopeeState = (string) $request->session()->get(self::SHOPEE_STATE_KEY, '');
        if ($shopeeState === '') {
            $shopeeState = Str::random(40);
            $request->session()->put(self::SHOPEE_STATE_KEY, $shopeeState);
        }

        $channels = Channel::query()
            ->where('code', '!=', ChannelCode::OfflineEvent->value)
            ->withCount(['listings', 'orders'])
            ->orderBy('id')
            ->get()
            ->map(function (Channel $ch) use ($shopee, $tiktok, $settings, $tiktokState, $shopeeState): array {
                $isConfigured = match ($ch->code) {
                    ChannelCode::WebJunso => $ch->is_active && (string) $settings->get('junso_bridge_secret') !== '',
                    ChannelCode::Shopee => $shopee->isConfigured($ch),
                    ChannelCode::TikTok => $tiktok->isConfigured($ch),
                    ChannelCode::OfflineEvent => $ch->is_active,
                };

                $oauthUrl = match ($ch->code) {
                    ChannelCode::Shopee => $shopee->authorizationUrl(url('/channels/shopee/callback').'?state='.rawurlencode($shopeeState)),
                    ChannelCode::TikTok => $tiktok->authorizationUrl($tiktokState),
                    default => null,
                };

                $hasAppKeys = match ($ch->code) {
                    ChannelCode::WebJunso => (string) $settings->get('junso_bridge_secret') !== '',
                    ChannelCode::Shopee => (string) $settings->get('shopee_partner_id') !== '' && (string) $settings->get('shopee_partner_key') !== '',
                    ChannelCode::TikTok => (string) $settings->get('tiktok_app_key') !== '' && (string) $settings->get('tiktok_app_secret') !== '',
                    ChannelCode::OfflineEvent => true,
                };

                $env = match ($ch->code) {
                    ChannelCode::Shopee => (string) $settings->get('shopee_env'),
                    ChannelCode::TikTok => (string) $settings->get('tiktok_env'),
                    default => 'production',
                };

                return [
                    'id' => $ch->id,
                    'code' => $ch->code->value,
                    'label' => $ch->code->label(),
                    'name' => $ch->name,
                    'shop_name' => $ch->shop_name,
                    'external_shop_id' => $ch->external_shop_id,
                    'mode' => $ch->mode,
                    'is_active' => $ch->is_active,
                    'is_configured' => $isConfigured,
                    'has_token' => (string) $ch->access_token !== '',
                    'has_refresh_token' => (string) $ch->refresh_token !== '',
                    'has_app_keys' => $hasAppKeys,
                    'api_env' => $env,
                    'token_expires_at' => $ch->token_expires_at?->toIso8601String(),
                    'listings_count' => $ch->listings_count,
                    'orders_count' => $ch->orders_count,
                    'last_synced_at' => $ch->last_synced_at?->toIso8601String(),
                    'oauth_url' => $oauthUrl,
                ];
            });

        return Inertia::render('channels/index', [
            'channels' => $channels,
            'webOverview' => $sync->getWebBridgeOverview(),
            'callbackUrls' => [
                'shopee' => url('/channels/shopee/callback'),
                'tiktok' => url('/channels/tiktok/callback'),
            ],
        ]);
    }

    public function update(Request $request, Channel $channel): RedirectResponse
    {
        $validated = $request->validate([
            'shop_name' => ['nullable', 'string', 'max:120'],
            'external_shop_id' => ['nullable', 'string', 'max:100'],
            'mode' => ['nullable', 'in:live'],
            'is_active' => ['required', 'boolean'],
            'access_token' => ['nullable', 'string', 'max:500'],
            'shop_cipher' => ['nullable', 'string', 'max:255'],
        ]);

        $credentials = is_array($channel->credentials) ? $channel->credentials : [];
        if (array_key_exists('shop_cipher', $validated) && $validated['shop_cipher'] !== null) {
            $credentials['shop_cipher'] = $validated['shop_cipher'];
        }

        $payload = [
            'shop_name' => $validated['shop_name'],
            'external_shop_id' => $validated['external_shop_id'],
            'mode' => 'live',
            'is_active' => (bool) $validated['is_active'],
            'credentials' => $credentials,
        ];

        if (($validated['access_token'] ?? '') !== '') {
            $payload['access_token'] = $validated['access_token'];
        }

        $channel->update($payload);

        return back()->with('success', "Pengaturan kanal {$channel->name} berhasil disimpan.");
    }

    public function test(Channel $channel, OmnichannelSyncService $sync): RedirectResponse
    {
        $result = $sync->testConnection($channel);

        return back()->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    public function syncProducts(Channel $channel, OmnichannelSyncService $sync): RedirectResponse
    {
        try {
            $res = $sync->syncProducts($channel);

            return back()->with('success', "Sinkron {$res['synced']} listing ({$res['created_skus']} SKU baru) dari {$channel->name}.");
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function syncOrders(Channel $channel, OmnichannelSyncService $sync): RedirectResponse
    {
        try {
            $res = $sync->syncOrders($channel);

            return back()->with('success', "Berhasil menarik {$res['synced']} pesanan dari {$channel->name}.");
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function syncCustomers(Channel $channel, OmnichannelSyncService $sync): RedirectResponse
    {
        try {
            $res = $sync->syncCustomersFromWeb($channel);

            return back()->with('success', "Berhasil menyinkronkan {$res['synced']} profil pelanggan dan Skin Club.");
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function syncAnalytics(Channel $channel, OmnichannelSyncService $sync): RedirectResponse
    {
        try {
            $res = $sync->syncTikTokAnalytics($channel, 14);
            if ($res['skipped']) {
                return back()->with('error', 'TikTok Shop belum terhubung ke Live API. Isi kredensial di Setelan API dan klik Sambungkan Akun TikTok Shop dulu.');
            }

            return back()->with('success', "Berhasil menarik {$res['live_synced']} sesi TikTok Live & {$res['video_synced']} konten video via API.");
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function pushStock(Channel $channel, OmnichannelSyncService $sync): RedirectResponse
    {
        try {
            $res = $sync->pushAllStockToChannel($channel);

            return back()->with(
                $res['failed'] === 0 ? 'success' : 'error',
                "Push stok ke {$channel->name}: {$res['pushed']} berhasil, {$res['failed']} gagal."
            );
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function syncAll(
        OmnichannelSyncService $sync,
        CrmSettingsService $settings,
        ShopeeAdapter $shopee,
        TikTokShopAdapter $tiktok,
        SystemAlertService $alerts,
        TikTokAffiliateSyncService $affiliateSync,
        TikTokContentService $tiktokContent,
        ShopeeFinanceSyncService $shopeeFinance,
        ShopeeHealthMonitorService $shopeeHealth,
        ShopeeContentLiveService $shopeeMedia,
    ): RedirectResponse {
        $sync->ensureDefaultChannels();
        $totalProducts = 0;
        $totalOrders = 0;
        $totalCustomers = 0;
        $totalLive = 0;
        $totalVideos = 0;
        $totalAffOrders = 0;
        $syncedChannels = [];
        $errors = [];

        foreach (Channel::query()->where('is_active', true)->get() as $channel) {
            if (! $channel->code->isOnlineApi()) {
                continue;
            }

            $isReady = match ($channel->code) {
                ChannelCode::WebJunso => trim((string) $settings->get('junso_web_base_url')) !== ''
                    && trim((string) $settings->get('junso_bridge_secret')) !== '',
                ChannelCode::Shopee => $shopee->isConfigured($channel),
                ChannelCode::TikTok => $tiktok->isConfigured($channel),
                ChannelCode::OfflineEvent => false,
            };

            if (! $isReady) {
                continue;
            }

            try {
                $alerts->checkTokenHealth($channel);

                $prodRes = $sync->syncProducts($channel);
                $totalProducts += $prodRes['synced'];

                if ($channel->code === ChannelCode::WebJunso) {
                    $custRes = $sync->syncCustomersFromWeb($channel);
                    $totalCustomers += $custRes['synced'];
                }

                $ordRes = $sync->syncOrders($channel);
                $totalOrders += $ordRes['synced'];
                $syncedChannels[] = $channel->code->label();

                if ($channel->code === ChannelCode::Shopee && $shopee->isConfigured($channel)) {
                    try {
                        $shopeeFinance->sync(90, 100);
                        $shopeeHealth->sync($channel);
                    } catch (Throwable) {
                        // Status escrow & kesehatan Shopee dicatat terpisah oleh servicenya.
                    }
                }

                if (
                    $channel->code === ChannelCode::TikTok
                    && $tiktok->isConfigured($channel)
                    && (bool) $settings->get('tiktok_auto_sync_analytics')
                ) {
                    $analytics = $sync->syncTikTokAnalytics($channel, 29);
                    $totalLive += $analytics['live_synced'];
                    $totalVideos += $analytics['video_synced'];

                    try {
                        $affRes = $affiliateSync->sync(365, true);
                        $totalAffOrders += (int) ($affRes['synced'] ?? 0);
                        $ver = $affiliateSync->verifyPendingSubmissions(15, false);
                        if ($ver['checked'] === 0) {
                            $affiliateSync->probeMarketplaceAccess();
                        }
                    } catch (Throwable) {
                        // Status affiliate dicatat terpisah oleh TikTokAffiliateSyncService.
                    }
                }
            } catch (Throwable $e) {
                $errors[] = "{$channel->name}: {$e->getMessage()}";
                SyncLog::query()->create([
                    'channel_id' => $channel->id,
                    'direction' => 'inbound',
                    'topic' => 'channel.sync_all',
                    'external_id' => null,
                    'status' => 'failed',
                    'message' => $e->getMessage(),
                    'payload' => ['channel' => $channel->code->value],
                    'created_at' => now(),
                ]);
            }
        }

        if ($tiktokContent->isConnected()) {
            try {
                $contentRes = $tiktokContent->sync(25);
                if ($contentRes['ok']) {
                    $totalVideos += (int) $contentRes['synced'];
                } else {
                    $errors[] = 'Konten TikTok: '.(string) ($contentRes['message'] ?? 'Sinkron gagal.');
                }
            } catch (Throwable $e) {
                $errors[] = 'Konten TikTok: '.$e->getMessage();
            }
        }

        if ($shopeeMedia->isVideoConnected()) {
            try {
                $spVidRes = $shopeeMedia->syncVideos(15);
                if ($spVidRes['ok']) {
                    $totalVideos += (int) $spVidRes['synced'];
                } else {
                    $errors[] = 'Shopee Video: '.(string) ($spVidRes['message'] ?? 'Sinkron gagal.');
                }
            } catch (Throwable $e) {
                $errors[] = 'Shopee Video: '.$e->getMessage();
            }
        }

        if ($errors !== []) {
            return back()->with('error', 'Sinkron semua API selesai dengan kendala: '.implode(' | ', $errors));
        }

        $parts = ["{$totalProducts} produk", "{$totalOrders} pesanan"];
        if ($totalCustomers > 0) {
            $parts[] = "{$totalCustomers} pelanggan";
        }
        if ($totalLive > 0 || $totalVideos > 0) {
            $parts[] = "{$totalLive} LIVE & {$totalVideos} video";
        }
        if ($totalAffOrders > 0) {
            $parts[] = "{$totalAffOrders} order affiliate";
        }
        $chLabel = $syncedChannels !== [] ? ' ('.implode(' + ', $syncedChannels).')' : '';

        return back()->with('success', 'Refresh semua API'.$chLabel.' selesai: '.implode(', ', $parts).' diperbarui.');
    }

    public function refreshToken(
        Channel $channel,
        ShopeeAdapter $shopee,
        TikTokShopAdapter $tiktok,
        SystemAlertService $alerts,
    ): RedirectResponse {
        $res = match ($channel->code) {
            ChannelCode::Shopee => $shopee->refreshAccessToken($channel),
            ChannelCode::TikTok => $tiktok->refreshAccessToken($channel),
            default => ['ok' => false, 'message' => 'Kanal ini tidak memakai token OAuth.'],
        };

        SyncLog::query()->create([
            'channel_id' => $channel->id,
            'direction' => 'outbound',
            'topic' => 'channel.token_refresh',
            'external_id' => $channel->code->value,
            'status' => $res['ok'] ? 'success' : 'failed',
            'message' => $res['message'],
            'payload' => null,
            'created_at' => now(),
        ]);

        $prefix = $channel->code->value;
        if ($res['ok']) {
            $channel->refresh();
            $alerts->resolveByCode("{$prefix}.token_refresh_failed", $channel);
            $alerts->checkTokenHealth($channel);
        } else {
            $alerts->report(
                code: "{$prefix}.token_refresh_failed",
                title: "Gagal memperbarui token {$channel->name}",
                message: $res['message'],
                channel: $channel,
                severity: SystemAlert::SEVERITY_CRITICAL,
                actionHint: "Klik Sambungkan Ulang Akun {$channel->name} di halaman Toko Online.",
                actionUrl: '/channels',
            );
        }

        return back()->with($res['ok'] ? 'success' : 'error', $res['message']);
    }

    public function shopeeCallback(
        Request $request,
        OmnichannelSyncService $sync,
        ShopeeAdapter $shopee,
        SystemAlertService $alerts,
    ): RedirectResponse {
        $sync->ensureDefaultChannels();
        $expectedState = (string) $request->session()->pull(self::SHOPEE_STATE_KEY, '');
        $givenState = trim((string) $request->query('state', ''));
        if ($expectedState === '' || $givenState === '' || ! hash_equals($expectedState, $givenState)) {
            return redirect()->route('channels.index')->with('error', 'Sesi otorisasi Shopee tidak valid atau kedaluwarsa. Klik "Sambungkan Akun" lagi dari halaman Toko Online.');
        }

        $code = trim((string) $request->query('code', ''));
        $shopId = trim((string) $request->query('shop_id', ''));

        if ($code === '' || $shopId === '') {
            return redirect()->route('channels.index')->with('error', 'Callback Shopee tidak menyertakan parameter code / shop_id.');
        }

        $channel = Channel::query()->where('code', ChannelCode::Shopee->value)->firstOrFail();
        $res = $shopee->exchangeAuthCode($channel, $code, $shopId);
        if ($res['ok']) {
            $channel->refresh();
            $alerts->resolveByCode('shopee.token_refresh_failed', $channel);
            $alerts->resolveByCode('shopee.connection_failed', $channel);
            $alerts->checkTokenHealth($channel);
        }

        return redirect()->route('channels.index')->with($res['ok'] ? 'success' : 'error', $res['message']);
    }

    public function tiktokCallback(
        Request $request,
        OmnichannelSyncService $sync,
        TikTokShopAdapter $tiktok,
        SystemAlertService $alerts,
        TikTokAffiliateSyncService $affiliateSync,
    ): RedirectResponse {
        $sync->ensureDefaultChannels();
        $code = trim((string) $request->query('code', ''));
        $expectedState = (string) $request->session()->pull(self::TIKTOK_STATE_KEY, '');
        $state = (string) $request->query('state', '');

        if ($expectedState === '' || ! hash_equals($expectedState, $state)) {
            return redirect()->route('channels.index')->with('error', 'Sesi otorisasi TikTok Shop tidak valid atau kedaluwarsa. Klik "Sambungkan Akun" lagi dari halaman ini.');
        }

        if ($code === '') {
            return redirect()->route('channels.index')->with('error', 'Callback TikTok Shop tidak menyertakan parameter code.');
        }

        $channel = Channel::query()->where('code', ChannelCode::TikTok->value)->firstOrFail();
        $res = $tiktok->exchangeAuthCode($channel, $code);
        if ($res['ok']) {
            $channel->refresh();
            $alerts->resolveByCode('tiktok.token_refresh_failed', $channel);
            $alerts->resolveByCode('tiktok.authorization_alert', $channel);
            $alerts->resolveByCode('tiktok.connection_failed', $channel);
            $alerts->checkTokenHealth($channel);

            // Reset cache status scope affiliate lama & langsung uji tarik data dengan token baru.
            Cache::forget('junso.tiktok_affiliate.recent');
            CrmSetting::set(TikTokAffiliateSyncService::SETTING_SCOPE_MISSING, '0');
            CrmSetting::set(TikTokAffiliateSyncService::SETTING_SYNC_STATUS, 'pending');
            CrmSetting::set(TikTokAffiliateSyncService::SETTING_SYNC_MESSAGE, '');
            CrmSetting::set(TikTokAffiliateSyncService::SETTING_MARKETPLACE_SCOPE_MISSING, '0');
            CrmSetting::set(TikTokAffiliateSyncService::SETTING_MARKETPLACE_MESSAGE, '');

            try {
                $affiliateSync->sync(30, true);
            } catch (Throwable) {
                // Status & pesan otomatis dicatat oleh TikTokAffiliateSyncService.
            }
        }

        return redirect()->route('channels.index')->with($res['ok'] ? 'success' : 'error', $res['message']);
    }
}
