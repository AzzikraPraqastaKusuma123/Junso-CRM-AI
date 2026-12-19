<?php

namespace App\Http\Controllers;

use App\Models\ChannelListing;
use App\Models\ChannelPromotion;
use App\Services\StorefrontControlService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Kendali toko online (TikTok Shop, Shopee, Website junso.id) dari halaman Gudang:
 * update stok per toko, update harga jual per toko, serta buat/dorong/akhiri diskon & promo.
 */
class StorefrontControlController extends Controller
{
    public function updateStock(Request $request, ChannelListing $listing, StorefrontControlService $service): RedirectResponse
    {
        $validated = $request->validate([
            'stock' => ['required', 'integer', 'min:0', 'max:999999'],
            'sync_stock' => ['nullable', 'boolean'],
        ]);

        $res = $service->updateListingStock(
            $listing,
            (int) $validated['stock'],
            array_key_exists('sync_stock', $validated) && $validated['sync_stock'] !== null
                ? (bool) $validated['sync_stock']
                : null,
        );

        return back()->with($res['ok'] ? 'success' : 'error', $res['message']);
    }

    public function updatePrice(Request $request, ChannelListing $listing, StorefrontControlService $service): RedirectResponse
    {
        $validated = $request->validate([
            'price' => ['required', 'integer', 'min:100', 'max:999999999'],
            'is_active' => ['nullable', 'boolean'],
            'sync_stock' => ['nullable', 'boolean'],
        ]);

        $res = $service->updateListingPrice(
            $listing,
            (int) $validated['price'],
            array_key_exists('is_active', $validated) && $validated['is_active'] !== null
                ? (bool) $validated['is_active']
                : null,
            array_key_exists('sync_stock', $validated) && $validated['sync_stock'] !== null
                ? (bool) $validated['sync_stock']
                : null,
        );

        return back()->with($res['ok'] ? 'success' : 'error', $res['message']);
    }

    public function storePromotion(Request $request, StorefrontControlService $service): RedirectResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:100'],
            'channel_codes' => ['required', 'array', 'min:1'],
            'channel_codes.*' => ['required', 'string', Rule::in(StorefrontControlService::ONLINE_CODES)],
            'promo_type' => ['required', 'string', Rule::in([
                ChannelPromotion::TYPE_PERCENTAGE,
                ChannelPromotion::TYPE_FIXED_PRICE,
                ChannelPromotion::TYPE_FLASH_SALE,
            ])],
            'discount_percent' => ['nullable', 'integer', 'min:1', 'max:90'],
            'purchase_limit' => ['nullable', 'integer', 'min:0', 'max:999'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'push_now' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.master_sku_id' => ['required', 'integer', 'exists:master_skus,id'],
            'items.*.promo_price' => ['nullable', 'integer', 'min:100', 'max:999999999'],
            'items.*.quantity_limit' => ['nullable', 'integer', 'min:0', 'max:999999'],
        ], [
            'title.required' => 'Nama promo wajib diisi.',
            'channel_codes.required' => 'Pilih minimal satu toko online.',
            'ends_at.after' => 'Waktu berakhir promo harus lebih lambat dari waktu mulai.',
            'items.required' => 'Pilih minimal satu produk untuk dimasukkan ke promo.',
        ]);

        if ($validated['promo_type'] === ChannelPromotion::TYPE_PERCENTAGE && empty($validated['discount_percent'])) {
            return back()->withErrors([
                'discount_percent' => 'Persentase diskon wajib diisi untuk promo tipe Persen (%).',
            ]);
        }

        $appTz = (string) config('app.timezone', 'UTC');
        $startsAt = Carbon::parse((string) $validated['starts_at'], 'Asia/Jakarta')->setTimezone($appTz);
        $endsAt = Carbon::parse((string) $validated['ends_at'], 'Asia/Jakarta')->setTimezone($appTz);

        $res = $service->createPromotions([
            'title' => (string) $validated['title'],
            'channel_codes' => array_values(array_unique($validated['channel_codes'])),
            'promo_type' => (string) $validated['promo_type'],
            'discount_percent' => isset($validated['discount_percent']) ? (int) $validated['discount_percent'] : null,
            'purchase_limit' => (int) ($validated['purchase_limit'] ?? 0),
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'push_now' => (bool) ($validated['push_now'] ?? true),
            'items' => $validated['items'],
        ], $request->user());

        $summary = implode(' · ', $res['messages']);

        return back()->with($res['ok'] ? 'success' : 'error', $summary !== '' ? $summary : 'Promo diproses.');
    }

    public function pushPromotion(ChannelPromotion $promotion, StorefrontControlService $service): RedirectResponse
    {
        $res = $service->pushPromotion($promotion);

        return back()->with($res['ok'] ? 'success' : 'error', $res['message']);
    }

    public function endPromotion(ChannelPromotion $promotion, StorefrontControlService $service): RedirectResponse
    {
        $res = $service->endPromotion($promotion);

        return back()->with($res['ok'] ? 'success' : 'error', $res['message']);
    }
}
