<?php

namespace App\Http\Controllers;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\SyncLog;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\CrmSettingsService;
use App\Services\OmnichannelSyncService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class ChannelController extends Controller
{
    private const TIKTOK_STATE_KEY = 'tiktok_oauth_state';

    public function index(
        Request $request,
        OmnichannelSyncService $sync,
        ShopeeAdapter $shopee,
        TikTokShopAdapter $tiktok,
        CrmSettingsService $settings,
    ): Response {
        $sync->ensureDefaultChannels();

        // State acak sekali pakai untuk melindungi callback OAuth TikTok dari CSRF.
        $tiktokState = (string) $request->session()->get(self::TIKTOK_STATE_KEY, '');
        if ($tiktokState === '') {
            $tiktokState = Str::random(40);
            $request->session()->put(self::TIKTOK_STATE_KEY, $tiktokState);
        }

        $channels = Channel::query()
            ->withCount(['listings', 'orders'])
            ->orderBy('id')
            ->get()
            ->map(function (Channel $ch) use ($shopee, $tiktok, $settings, $tiktokState): array {
                $isConfigured = match ($ch->code) {
                    ChannelCode::WebJunso => $ch->is_active && (string) $settings->get('junso_bridge_secret') !== '',
                    ChannelCode::Shopee => $shopee->isConfigured($ch),
                    ChannelCode::TikTok => $tiktok->isConfigured($ch),
                };

                $oauthUrl = match ($ch->code) {
                    ChannelCode::Shopee => $shopee->authorizationUrl(url('/channels/shopee/callback')),
                    ChannelCode::TikTok => $tiktok->authorizationUrl($tiktokState),
                    default => null,
                };

                $hasAppKeys = match ($ch->code) {
                    ChannelCode::WebJunso => (string) $settings->get('junso_bridge_secret') !== '',
                    ChannelCode::Shopee => (string) $settings->get('shopee_partner_id') !== '' && (string) $settings->get('shopee_partner_key') !== '',
                    ChannelCode::TikTok => (string) $settings->get('tiktok_app_key') !== '' && (string) $settings->get('tiktok_app_secret') !== '',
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
            'mode' => ['required', 'in:live,sandbox'],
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
            'mode' => $validated['mode'],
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

            return back()->with('success', "Berhasil menyinkronkan {$res['synced']} profil pelanggan & Skin Club.");
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function simulateOrder(Channel $channel, OmnichannelSyncService $sync): RedirectResponse
    {
        $order = $sync->simulateSandboxOrder($channel);

        return back()->with('success', "Simulasi pesanan {$order->order_number} berhasil dibuat dan stok otomatis disinkronkan.");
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

    public function syncAll(OmnichannelSyncService $sync): RedirectResponse
    {
        $sync->ensureDefaultChannels();
        $totalProducts = 0;
        $totalOrders = 0;
        $errors = [];

        foreach (Channel::query()->where('is_active', true)->get() as $channel) {
            try {
                $prodRes = $sync->syncProducts($channel);
                $totalProducts += $prodRes['synced'];

                if ($channel->code === ChannelCode::WebJunso) {
                    $sync->syncCustomersFromWeb($channel);
                }

                $ordRes = $sync->syncOrders($channel);
                $totalOrders += $ordRes['synced'];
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

        if ($errors !== []) {
            return back()->with('error', 'Sinkron 3 kanal selesai dengan kendala: '.implode(' | ', $errors));
        }

        return back()->with('success', "Sinkron 3 kanal selesai: {$totalProducts} produk & {$totalOrders} pesanan diperbarui.");
    }

    public function refreshToken(Channel $channel, ShopeeAdapter $shopee, TikTokShopAdapter $tiktok): RedirectResponse
    {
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

        return back()->with($res['ok'] ? 'success' : 'error', $res['message']);
    }

    public function shopeeCallback(Request $request, OmnichannelSyncService $sync, ShopeeAdapter $shopee): RedirectResponse
    {
        $sync->ensureDefaultChannels();
        $code = trim((string) $request->query('code', ''));
        $shopId = trim((string) $request->query('shop_id', ''));

        if ($code === '' || $shopId === '') {
            return redirect()->route('channels.index')->with('error', 'Callback Shopee tidak menyertakan parameter code / shop_id.');
        }

        $channel = Channel::query()->where('code', ChannelCode::Shopee->value)->firstOrFail();
        $res = $shopee->exchangeAuthCode($channel, $code, $shopId);

        return redirect()->route('channels.index')->with($res['ok'] ? 'success' : 'error', $res['message']);
    }

    public function tiktokCallback(Request $request, OmnichannelSyncService $sync, TikTokShopAdapter $tiktok): RedirectResponse
    {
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

        return redirect()->route('channels.index')->with($res['ok'] ? 'success' : 'error', $res['message']);
    }
}
