<?php

namespace App\Http\Controllers;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Services\Channels\ShopeeAdapter;
use App\Services\OmnichannelSyncService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class ChannelController extends Controller
{
    public function index(OmnichannelSyncService $sync, ShopeeAdapter $shopee): Response
    {
        $sync->ensureDefaultChannels();

        $channels = Channel::query()
            ->withCount(['listings', 'orders'])
            ->orderBy('id')
            ->get()
            ->map(fn (Channel $ch): array => [
                'id' => $ch->id,
                'code' => $ch->code->value,
                'label' => $ch->code->label(),
                'name' => $ch->name,
                'shop_name' => $ch->shop_name,
                'external_shop_id' => $ch->external_shop_id,
                'mode' => $ch->mode,
                'is_active' => $ch->is_active,
                'has_token' => (string) $ch->access_token !== '',
                'listings_count' => $ch->listings_count,
                'orders_count' => $ch->orders_count,
                'last_synced_at' => $ch->last_synced_at?->toIso8601String(),
                'oauth_url' => $ch->code === ChannelCode::Shopee
                    ? $shopee->authorizationUrl(url('/channels'))
                    : null,
            ]);

        return Inertia::render('channels/index', [
            'channels' => $channels,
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
}
