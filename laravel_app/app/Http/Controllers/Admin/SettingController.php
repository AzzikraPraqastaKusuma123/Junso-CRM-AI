<?php

namespace App\Http\Controllers\Admin;

use App\Contracts\ShippingProviderInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateSettingsRequest;
use App\Services\SettingsService;
use App\Services\Shipping\BiteshipClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class SettingController extends Controller
{
    public function __construct(private SettingsService $settings) {}

    public function edit(): Response
    {
        return Inertia::render('admin/settings/index', [
            'settings' => $this->settings->all(),
            'branding' => [
                'name' => $this->settings->get('brand_name'),
                'logo_url' => $this->publicUrl('brand_logo_path'),
                'favicon_url' => $this->publicUrl('brand_favicon_path'),
                'seo_title' => $this->settings->get('seo_title'),
                'seo_meta_description' => $this->settings->get('seo_meta_description'),
                'share_image_url' => $this->publicUrl('seo_share_image_path'),
            ],
            'heroBanners' => $this->heroBanners(),
        ]);
    }

    /**
     * Banner hero ter-resolve untuk form admin: tiap item membawa path simpanan
     * (image_path, untuk dikirim balik agar tak hilang) + URL pratinjau + link.
     *
     * @return array<int, array{image_path: string, image_url: string, link: string}>
     */
    private function heroBanners(): array
    {
        $banners = [];

        foreach ((array) $this->settings->get('hero_banners') as $banner) {
            $path = is_array($banner) ? (string) ($banner['image'] ?? '') : '';

            if ($path === '') {
                continue;
            }

            $banners[] = [
                'image_path' => $path,
                'image_url' => Storage::disk('public')->url($path),
                'link' => is_array($banner) ? (string) ($banner['link'] ?? '') : '',
            ];
        }

        return $banners;
    }

    /**
     * Cek saldo akun Biteship (on-demand dari tombol di halaman Pengaturan).
     * Hanya berlaku saat provider aktif Biteship (API key terisi).
     */
    public function biteshipBalance(ShippingProviderInterface $provider): JsonResponse
    {
        if (! $provider instanceof BiteshipClient) {
            return response()->json([
                'available' => false,
                'balance' => null,
                'message' => 'Saldo hanya tersedia setelah API key Biteship diisi.',
            ]);
        }

        $balance = $provider->getBalance();

        return response()->json([
            'available' => $balance !== null,
            'balance' => $balance,
            'message' => $balance === null
                ? 'Gagal mengambil saldo. Cek API key atau koneksi.'
                : null,
        ]);
    }

    private function publicUrl(string $settingKey): ?string
    {
        $path = $this->settings->get($settingKey);

        return is_string($path) && $path !== ''
            ? Storage::disk('public')->url($path)
            : null;
    }

    public function update(UpdateSettingsRequest $request): RedirectResponse
    {
        $data = $request->validated();
        // Checkbox tak tercentang tidak terkirim — pastikan tersimpan false.
        $data['free_shipping_first_order_enabled'] = $request->boolean('free_shipping_first_order_enabled');
        $data['announcement_enabled'] = $request->boolean('announcement_enabled');
        $data['membership_facewash_promo_enabled'] = $request->boolean('membership_facewash_promo_enabled');
        $data['membership_facewash_free_shipping_enabled'] = $request->boolean('membership_facewash_free_shipping_enabled');

        // Hanya simpan baris rekening yang punya nomor rekening (buang baris kosong).
        $accounts = [];

        foreach ((array) $request->input('bank_accounts', []) as $acc) {
            if (! is_array($acc) || ! filled($acc['account_number'] ?? null)) {
                continue;
            }

            $accounts[] = [
                'bank' => trim((string) ($acc['bank'] ?? '')),
                'account_number' => trim((string) $acc['account_number']),
                'account_holder' => trim((string) ($acc['account_holder'] ?? '')),
            ];
        }

        $data['bank_accounts'] = $accounts;

        $this->settings->update($data);

        return back()->with('success', 'Pengaturan tersimpan.');
    }
}
