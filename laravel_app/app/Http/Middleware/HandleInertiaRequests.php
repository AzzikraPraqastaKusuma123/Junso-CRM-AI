<?php

namespace App\Http\Middleware;

use App\Enums\MembershipStatus;
use App\Enums\OrderStatus;
use App\Models\Membership;
use App\Models\Order;
use App\Services\CartService;
use App\Services\SettingsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user(),
            ],
            'store' => [
                'name' => app(SettingsService::class)->get('brand_name'),
                'logo' => $this->brandLogoUrl(),
                'whatsapp' => app(SettingsService::class)->get('whatsapp_number'),
                'contact_email' => config('store.contact_email'),
                'social' => config('store.social'),
                'announcement' => [
                    'enabled' => app(SettingsService::class)->get('announcement_enabled'),
                    'text' => app(SettingsService::class)->get('announcement_text'),
                ],
            ],
            // Lencana notifikasi sidebar admin: jumlah item yang menunggu tindakan
            // admin. Hanya untuk admin; closure agar query hanya jalan saat diserialisasi.
            'admin' => $request->user()?->is_admin === true
                ? [
                    'pendingOrders' => fn () => Order::query()
                        ->whereIn('status', [OrderStatus::AwaitingVerification, OrderStatus::Processing])
                        ->count(),
                    'pendingMemberships' => fn () => Membership::query()
                        ->where('status', MembershipStatus::Pending)
                        ->count(),
                ]
                : null,
            // Cart dibagikan ke semua halaman agar drawer bisa dibuka dari mana saja
            'cart' => fn () => app(CartService::class)->toArray(),
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }

    /**
     * URL logo brand yang diunggah admin, atau null bila memakai tulisan brand.
     */
    private function brandLogoUrl(): ?string
    {
        $path = app(SettingsService::class)->get('brand_logo_path');

        return is_string($path) && $path !== ''
            ? Storage::disk('public')->url($path)
            : null;
    }
}
