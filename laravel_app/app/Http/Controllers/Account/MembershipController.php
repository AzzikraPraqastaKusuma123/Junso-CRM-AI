<?php

namespace App\Http\Controllers\Account;

use App\Enums\MembershipStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreMembershipRequest;
use App\Models\Membership;
use App\Services\MembershipApplicationService;
use App\Services\MembershipPaymentService;
use App\Services\Payment\PaymentGatewayException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pendaftaran & kartu keanggotaan Junso Skin Club untuk pelanggan.
 */
class MembershipController extends Controller
{
    public function __construct(
        private MembershipApplicationService $service,
        private MembershipPaymentService $payments,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $membership = $user->membership;

        // Dikirim ulang lewat partial reload (only: shipping_options) saat
        // pelanggan memilih alamat di AreaSearch — lihat resources/js/pages/account/membership.tsx.
        $shipping = $this->service->shippingOptionsFor(
            $request->string('shipping_postal_code')->toString() ?: null,
            $request->string('shipping_area_code')->toString() ?: null,
        );

        // payment_gateway = 'doku' untuk pendaftaran baru (MembershipApplicationService);
        // null = pendaftaran lama dari alur transfer manual, tetap pakai
        // instruksi WhatsApp lama di halaman (docs/business-rules.md §6).
        $isGatewayMembership = $membership?->payment_gateway === 'doku';
        $checkoutUrl = null;
        $checkoutUrlExpiresAt = null;
        $checkoutError = null;

        if ($isGatewayMembership && $membership->status === MembershipStatus::Pending) {
            try {
                $checkout = $this->payments->checkoutUrlFor($membership);
                $checkoutUrl = $checkout['url'];
                $checkoutUrlExpiresAt = $checkout['expires_at']?->toIso8601String();
            } catch (PaymentGatewayException $e) {
                $checkoutError = $e->getMessage();
            }
        }

        return Inertia::render('account/membership', [
            'membership' => $membership ? $this->present($membership, $user->name) : null,
            'payment' => $this->service->paymentInfo(),
            'gateway_payment' => [
                'is_gateway_membership' => $isGatewayMembership,
                'checkout_url' => $checkoutUrl,
                'checkout_url_expires_at' => $checkoutUrlExpiresAt,
                'checkout_error' => $checkoutError,
            ],
            'shipping_options' => $shipping['options'],
            'shipping_error' => $shipping['error'],
            'options' => [
                'skin_types' => $this->options(Membership::SKIN_TYPES),
                'goals' => $this->options(Membership::GOALS),
                'interests' => $this->options(Membership::INTERESTS),
            ],
        ]);
    }

    public function store(StoreMembershipRequest $request): RedirectResponse
    {
        $user = $request->user();

        // Cegah pendaftaran ulang saat keanggotaan masih aktif.
        if ($user->hasActiveMembership()) {
            return back()->with('error', 'Keanggotaan Anda masih aktif.');
        }

        $this->service->apply($user, $request->validated());

        return redirect()
            ->route('account.membership')
            ->with('success', 'Pendaftaran diterima. Selesaikan pembayaran untuk mengaktifkan keanggotaan.');
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Membership $membership, string $name): array
    {
        return [
            'status' => $membership->status->value,
            'status_label' => $membership->status->label(),
            'is_active' => $membership->isActive(),
            'name' => $name,
            'member_no' => $membership->member_no,
            'tier' => $membership->tier,
            'started_at' => $membership->started_at?->toIso8601String(),
            'expires_at' => $membership->expires_at?->toIso8601String(),
            'phone' => $membership->phone,
            'address' => $membership->address,
            'shipping_province' => $membership->shipping_province,
            'shipping_city' => $membership->shipping_city,
            'shipping_district' => $membership->shipping_district,
            'shipping_postal_code' => $membership->shipping_postal_code,
            'shipping_area_code' => $membership->shipping_area_code,
            'shipping_service' => $membership->shipping_service,
            'shipping_cost' => $membership->shipping_cost,
            'shipping_free' => $membership->shipping_free,
            'skin_type' => $membership->skin_type,
            'goals' => $membership->goals ?? [],
            'interest' => $membership->interest,
            'birthdate' => $membership->birthdate?->toDateString(),
            'admin_note' => $membership->status === MembershipStatus::Rejected
                ? $membership->admin_note
                : null,
        ];
    }

    /**
     * @param  array<string, string>  $map
     * @return array<int, array{value: string, label: string}>
     */
    private function options(array $map): array
    {
        return array_map(
            fn (string $value, string $label): array => ['value' => $value, 'label' => $label],
            array_keys($map),
            array_values($map),
        );
    }
}
