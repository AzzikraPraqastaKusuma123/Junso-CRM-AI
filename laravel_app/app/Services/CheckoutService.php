<?php

namespace App\Services;

use App\Models\Address;
use App\Models\Order;
use App\Models\User;
use App\Models\Voucher;
use App\Services\Shipping\ShippingException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Orkestrasi checkout: rakit data halaman (alamat, ringkasan biaya, opsi
 * ongkir) dan eksekusi pembuatan pesanan. Semua nominal dihitung ulang di
 * server — jangan percaya angka dari klien (docs/business-rules.md §2–§3).
 */
class CheckoutService
{
    public function __construct(
        private CartService $cart,
        private ShippingService $shipping,
        private MembershipService $membership,
        private OrderService $orders,
        private VoucherService $vouchers,
    ) {}

    public function hasItems(): bool
    {
        return $this->cart->quantities() !== [];
    }

    /**
     * Props untuk halaman checkout. Ongkir dihitung untuk alamat terpilih;
     * bila origin gudang belum diatur / kurir gagal, kirim pesan ramah.
     *
     * @return array<string, mixed>
     */
    public function pageProps(User $user, ?int $addressId, ?string $voucherCode = null): array
    {
        $items = $this->cart->items();
        $subtotal = (int) array_sum(array_column($items, 'line_total'));
        $totalWeight = $this->cart->totalWeightGrams();

        $addresses = $user->addresses()
            ->orderByDesc('is_default')
            ->orderByDesc('id')
            ->get();

        $selected = $this->resolveSelected($addresses, $addressId);

        // Member Skin Club aktif → diskon berlaku tiap belanja; nomor member
        // diisi otomatis di field checkout (pembeli bisa mengosongkannya).
        $isMember = $user->hasActiveMembership();
        $memberNumber = $isMember ? $user->membership?->member_no : null;
        $memberDiscount = $this->membership->discountFor($subtotal, $isMember);
        $discountConfig = $this->membership->discountConfig();
        $freeShipping = $this->shipping->qualifiesForFreeFirstOrder($user);

        $shippingOptions = [];
        $shippingError = null;

        if ($selected !== null) {
            try {
                $shippingOptions = $this->shipping->ratesFor(
                    $selected->postal_code,
                    $totalWeight,
                    $selected->courier_area_code,
                );
            } catch (ShippingException $e) {
                $shippingError = $e->getMessage();
            }
        }

        return [
            'items' => $items,
            'subtotal' => $subtotal,
            'member_discount' => $memberDiscount,
            'member_discount_active' => $memberDiscount > 0,
            'member_discount_threshold' => $discountConfig['threshold'],
            'member_discount_percent' => $discountConfig['percent'],
            'is_member' => $isMember,
            'member_number' => $memberNumber,
            'free_shipping' => $freeShipping,
            'total_weight_grams' => $totalWeight,
            'addresses' => $addresses->map($this->mapAddress(...))->all(),
            'selected_address_id' => $selected?->id,
            'shipping_options' => $shippingOptions,
            'shipping_error' => $shippingError,
            'voucher' => $voucherCode !== null ? $this->voucherPreview($voucherCode, $subtotal) : null,
        ];
    }

    /**
     * Hasil cek kode voucher untuk halaman checkout. Potongan final dihitung
     * frontend (tergantung diskon member yang bisa berubah di halaman) dan
     * dihitung ulang server saat pesanan dibuat.
     *
     * @return array{code: string, amount: int, min_purchase: int, error: string|null}
     */
    private function voucherPreview(string $code, int $subtotal): array
    {
        ['voucher' => $voucher, 'error' => $error] = $this->vouchers->check($code, $subtotal);

        return [
            'code' => $voucher !== null ? $voucher->code : Voucher::normalize($code),
            'amount' => $voucher?->batch->amount ?? 0,
            'min_purchase' => $voucher?->batch->min_purchase ?? 0,
            'error' => $error,
        ];
    }

    /**
     * Buat pesanan dari pilihan pengguna. Ongkir dihitung ulang di sini
     * (kecuali gratis ongkir pesanan pertama → Rp 0).
     *
     * @throws ValidationException
     */
    public function place(User $user, int $addressId, string $shippingService, ?string $memberNumber = null, ?string $voucherCode = null): Order
    {
        /** @var Address $address */
        $address = $user->addresses()->findOrFail($addressId);

        $freeShipping = $this->shipping->qualifiesForFreeFirstOrder($user);
        $weight = $this->cart->totalWeightGrams();

        $shippingCost = 0;

        if (! $freeShipping) {
            try {
                $rate = $this->shipping->rateForService(
                    $address->postal_code,
                    $weight,
                    $shippingService,
                    $address->courier_area_code,
                );
            } catch (ShippingException $e) {
                throw ValidationException::withMessages(['shipping_service' => $e->getMessage()]);
            }

            if ($rate === null) {
                throw ValidationException::withMessages([
                    'shipping_service' => 'Layanan pengiriman tidak tersedia, silakan pilih ulang.',
                ]);
            }

            $shippingCost = $rate['cost'];
        }

        return $this->orders->placeFromCart($user, $address, $shippingService, $shippingCost, $freeShipping, $memberNumber, $voucherCode);
    }

    /**
     * @param  Collection<int, Address>  $addresses
     */
    private function resolveSelected(Collection $addresses, ?int $addressId): ?Address
    {
        if ($addressId !== null) {
            $match = $addresses->firstWhere('id', $addressId);

            if ($match !== null) {
                return $match;
            }
        }

        return $addresses->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function mapAddress(Address $address): array
    {
        return [
            'id' => $address->id,
            'label' => $address->label,
            'recipient_name' => $address->recipient_name,
            'phone' => $address->phone,
            'province' => $address->province,
            'city' => $address->city,
            'district' => $address->district,
            'postal_code' => $address->postal_code,
            'address_line' => $address->address_line,
            'is_default' => $address->is_default,
        ];
    }
}
