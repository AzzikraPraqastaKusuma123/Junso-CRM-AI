<?php

namespace App\Http\Controllers\Shop;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreAddressRequest;
use App\Http\Requests\StoreCheckoutRequest;
use App\Models\Order;
use App\Services\CheckoutService;
use App\Services\Payment\PaymentGatewayException;
use App\Services\PaymentService;
use App\Services\SettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CheckoutController extends Controller
{
    public function __construct(private CheckoutService $checkout) {}

    public function index(Request $request): Response|RedirectResponse
    {
        if (! $this->checkout->hasItems()) {
            return redirect()->route('cart');
        }

        $addressId = $request->integer('address_id') ?: null;
        $voucherCode = $request->filled('voucher') ? (string) $request->string('voucher') : null;

        return Inertia::render('shop/checkout', $this->checkout->pageProps($request->user(), $addressId, $voucherCode));
    }

    public function store(StoreCheckoutRequest $request): RedirectResponse
    {
        $memberNumber = $request->filled('member_number')
            ? (string) $request->string('member_number')
            : null;

        $voucherCode = $request->filled('voucher_code')
            ? (string) $request->string('voucher_code')
            : null;

        $order = $this->checkout->place(
            $request->user(),
            $request->integer('address_id'),
            (string) $request->string('shipping_service'),
            $memberNumber,
            $voucherCode,
        );

        return redirect()->route('checkout.confirmation', $order);
    }

    /**
     * Tambah alamat baru langsung dari checkout. Alamat pertama otomatis
     * jadi default. CRUD penuh tersedia di halaman Akun (Account\AddressController).
     */
    public function storeAddress(StoreAddressRequest $request): RedirectResponse
    {
        $user = $request->user();
        $isFirst = ! $user->addresses()->exists();

        $address = $user->addresses()->create([
            ...$request->validated(),
            'is_default' => $isFirst,
        ]);

        return redirect()->route('checkout', ['address_id' => $address->id]);
    }

    public function confirmation(Request $request, Order $order, SettingsService $settings, PaymentService $payments): Response
    {
        abort_unless($order->user_id === $request->user()->id, 403);

        $order->load(['items', 'paymentProofs' => fn ($query) => $query->latest()]);
        $latestProof = $order->paymentProofs->first();

        // payment_gateway = 'doku' untuk semua pesanan baru (OrderService);
        // null = pesanan lama dari alur transfer manual, tetap pakai form
        // unggah bukti di bawah (docs/business-rules.md §5).
        $isGatewayOrder = $order->payment_gateway === 'doku';
        $checkoutUrl = null;
        $checkoutUrlExpiresAt = null;
        $checkoutError = null;

        if ($isGatewayOrder && $order->status === OrderStatus::AwaitingPayment) {
            try {
                $checkout = $payments->checkoutUrlFor($order);
                $checkoutUrl = $checkout['url'];
                $checkoutUrlExpiresAt = $checkout['expires_at']?->toIso8601String();
            } catch (PaymentGatewayException $e) {
                $checkoutError = $e->getMessage();
            }
        }

        return Inertia::render('shop/order-confirmation', [
            'order' => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'status' => $order->status->value,
                'status_label' => $order->status->label(),
                'subtotal' => $order->subtotal,
                'member_discount' => $order->member_discount,
                'voucher_code' => $order->voucher_code,
                'voucher_discount' => $order->voucher_discount,
                'shipping_cost' => $order->shipping_cost,
                'total' => $order->total,
                'is_first_order_free_shipping' => $order->is_first_order_free_shipping,
                'payment_deadline_at' => $order->payment_deadline_at?->toIso8601String(),
                'shipping_service' => $order->shipping_service,
                'shipping_recipient_name' => $order->shipping_recipient_name,
                'shipping_city' => $order->shipping_city,
                'items' => $order->items->map(fn ($item): array => [
                    'product_name' => $item->product_name,
                    'variant_name' => $item->variant_name,
                    'qty' => $item->qty,
                    'price' => $item->price,
                    'line_total' => $item->line_total,
                ])->all(),
            ],
            'bank_accounts' => $settings->get('bank_accounts'),
            'payment' => [
                'is_gateway_order' => $isGatewayOrder,
                'checkout_url' => $checkoutUrl,
                'checkout_url_expires_at' => $checkoutUrlExpiresAt,
                'checkout_error' => $checkoutError,
                // Alur lama (transfer manual + unggah bukti) — hanya untuk
                // pesanan sebelum fitur pembayaran otomatis ini ada.
                'can_upload' => ! $isGatewayOrder && $order->status === OrderStatus::AwaitingPayment,
                'proof_status' => $latestProof?->status->value,
                'proof_status_label' => $latestProof?->status->label(),
                'rejection_reason' => $latestProof?->rejection_reason,
            ],
            'flash' => ['success' => $request->session()->get('success')],
        ]);
    }
}
