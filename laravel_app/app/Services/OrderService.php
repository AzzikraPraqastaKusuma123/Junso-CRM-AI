<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\Address;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Membuat pesanan dari cart: kunci & kurangi stok, snapshot item + alamat,
 * hitung total otoritatif, nomor pesanan harian, batas bayar
 * (docs/business-rules.md §3–§5). Semua di dalam satu transaksi.
 */
class OrderService
{
    public function __construct(
        private CartService $cart,
        private MembershipService $membership,
        private VoucherService $vouchers,
        private OrderNotifier $notifier,
    ) {}

    /**
     * @param  string  $shippingService  kode layanan kurir terpilih (mis. REGPACK)
     * @param  int  $shippingCost  ongkir sudah dihitung pemanggil (0 bila gratis ongkir)
     * @param  string|null  $memberNumber  nomor Junso Skin Club (diverifikasi: milik sendiri & aktif)
     * @param  string|null  $voucherCode  kode voucher sekali pakai (divalidasi & dikunci di sini)
     */
    public function placeFromCart(
        User $user,
        Address $address,
        string $shippingService,
        int $shippingCost,
        bool $isFreeShipping,
        ?string $memberNumber = null,
        ?string $voucherCode = null,
    ): Order {
        $order = DB::transaction(function () use ($user, $address, $shippingService, $shippingCost, $isFreeShipping, $memberNumber, $voucherCode): Order {
            $quantities = $this->cart->quantities();

            if ($quantities === []) {
                throw ValidationException::withMessages(['cart' => 'Keranjang Anda kosong.']);
            }

            // Kunci baris varian agar stok tidak balapan dengan pesanan lain.
            $variants = ProductVariant::query()
                ->whereIn('id', array_keys($quantities))
                ->where('is_active', true)
                ->whereHas('product', fn ($query) => $query->where('is_active', true))
                ->with('product')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $subtotal = 0;
            $itemsPayload = [];

            foreach ($quantities as $variantId => $qty) {
                $variant = $variants->get($variantId);

                if ($variant === null) {
                    throw ValidationException::withMessages([
                        'cart' => 'Salah satu produk di keranjang sudah tidak tersedia.',
                    ]);
                }

                if ($variant->stock < $qty) {
                    throw ValidationException::withMessages([
                        'cart' => "Stok {$variant->product->name} tinggal {$variant->stock}.",
                    ]);
                }

                $lineTotal = $variant->price * $qty;
                $subtotal += $lineTotal;

                $itemsPayload[] = [
                    'product_variant_id' => $variant->id,
                    'product_name' => $variant->product->name,
                    'variant_name' => $variant->name,
                    'sku' => $variant->sku,
                    'price' => $variant->price,
                    'qty' => $qty,
                    'weight_grams' => $variant->weight_grams,
                    'line_total' => $lineTotal,
                ];

                $variant->decrement('stock', $qty);
            }

            // Diskon dihitung ulang dari subtotal otoritatif; ongkir 0 bila gratis.
            // Nomor member diverifikasi di server (milik sendiri & aktif).
            $memberRate = $this->membership->appliesMemberRate($user, $memberNumber);
            $memberDiscount = $this->membership->discountFor($subtotal, $memberRate);

            // Voucher dikunci di transaksi ini: kode tidak sah / sudah dipakai
            // pesanan lain → ValidationException, stok ikut di-rollback.
            $voucher = $voucherCode !== null ? $this->vouchers->claim($voucherCode, $subtotal) : null;
            $voucherDiscount = $voucher !== null
                ? $this->vouchers->discountFor($voucher, $subtotal - $memberDiscount)
                : 0;

            $shippingCost = $isFreeShipping ? 0 : $shippingCost;
            $total = $subtotal - $memberDiscount - $voucherDiscount + $shippingCost;

            $order = Order::create([
                'user_id' => $user->id,
                'order_number' => $this->generateOrderNumber(),
                'status' => OrderStatus::AwaitingPayment,
                'subtotal' => $subtotal,
                'member_discount' => $memberDiscount,
                'voucher_code' => $voucher?->code,
                'voucher_discount' => $voucherDiscount,
                'shipping_cost' => $shippingCost,
                'total' => $total,
                'is_first_order_free_shipping' => $isFreeShipping,
                // Semua pesanan baru pakai pembayaran otomatis DOKU (keputusan
                // klien 01/09/2026, docs/business-rules.md §5). null pada
                // pesanan lama (sebelum fitur ini) = tetap alur transfer manual.
                'payment_gateway' => 'doku',
                'payment_deadline_at' => now()->addHours($this->paymentDeadlineHours()),
                'shipping_recipient_name' => $address->recipient_name,
                'shipping_phone' => $address->phone,
                'shipping_province' => $address->province,
                'shipping_city' => $address->city,
                'shipping_district' => $address->district,
                'shipping_postal_code' => $address->postal_code,
                'shipping_area_code' => $address->courier_area_code,
                'shipping_address_line' => $address->address_line,
                'shipping_provider' => 'biteship',
                'shipping_service' => $shippingService,
            ]);

            $order->items()->createMany($itemsPayload);

            if ($voucher !== null) {
                $this->vouchers->attach($voucher, $order);
            }

            $this->cart->clear();

            return $order;
        });

        // Notifikasi setelah transaksi commit (business-rules §9).
        $this->notifier->created($order);

        return $order;
    }

    /**
     * Nomor pesanan JNS-YYYYMMDD-XXXX, urut harian (docs/business-rules.md §3).
     * Dipanggil dalam transaksi yang sudah mengunci stok.
     */
    private function generateOrderNumber(): string
    {
        $prefix = 'JNS-'.now()->format('Ymd').'-';

        // MAX sufiks — BUKAN count(): count salah begitu ada pesanan hari itu
        // yang dihapus (mis. sisa 0003 dari 3 pesanan → count 1 → nomor baru
        // tabrakan dengan 0003 dan checkout gagal terus). Sufiks 4 digit
        // zero-padded, jadi max() string = max numerik.
        $last = Order::query()
            ->where('order_number', 'like', $prefix.'%')
            ->lockForUpdate()
            ->max('order_number');

        $next = $last === null ? 1 : ((int) substr((string) $last, -4)) + 1;

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    private function paymentDeadlineHours(): int
    {
        return (int) Setting::get('payment_deadline_hours', config('store.payment_deadline_hours', 24));
    }
}
