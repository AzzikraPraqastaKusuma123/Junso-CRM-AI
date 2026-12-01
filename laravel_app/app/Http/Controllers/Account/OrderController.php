<?php

namespace App\Http\Controllers\Account;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\PaymentProof;
use App\Services\OrderManagementService;
use App\Services\ShippingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrderController extends Controller
{
    public function index(Request $request): Response
    {
        $orders = $request->user()->orders()
            ->latest()
            ->paginate(10)
            ->through(fn (Order $order): array => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'status' => $order->status->value,
                'status_label' => $order->status->label(),
                'total' => $order->total,
                'created_at' => $order->created_at?->toIso8601String(),
            ]);

        return Inertia::render('account/orders', ['orders' => $orders]);
    }

    public function show(Request $request, Order $order, ShippingService $shipping): Response
    {
        abort_unless($order->user_id === $request->user()->id, 403);

        $order->load(['items', 'paymentProofs' => fn ($query) => $query->latest()]);
        $latestProof = $order->paymentProofs->first();

        // Pelacakan pakai id tracking agregator bila ada (mis. Biteship tracking_id),
        // selain itu pakai nomor resi (kurir yang melacak via waybill langsung).
        $trackingRef = $order->shipping_tracking_id ?? $order->airwaybill_number;
        $tracking = $trackingRef !== null ? $shipping->track($trackingRef) : [];

        return Inertia::render('account/order-detail', [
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
                'airwaybill_number' => $order->airwaybill_number,
                'created_at' => $order->created_at?->toIso8601String(),
                'shipped_at' => $order->shipped_at?->toIso8601String(),
                'completed_at' => $order->completed_at?->toIso8601String(),
                'cancelled_at' => $order->cancelled_at?->toIso8601String(),
                'cancel_reason' => $order->cancel_reason,
                'can_pay' => $order->status->value === 'menunggu_pembayaran',
                // Pelanggan boleh batalkan sendiri hanya sebelum bayar/upload bukti
                // (docs/business-rules.md §4).
                'can_cancel' => $order->status === OrderStatus::AwaitingPayment,
                'proof_status' => $latestProof?->status->value,
                'proof_status_label' => $latestProof?->status->label(),
                // Foto bukti pembayaran terakhir agar pelanggan bisa melihat
                // berkas yang sudah diunggah (URL ber-auth, cek kepemilikan).
                'proof_url' => $latestProof
                    ? route('account.orders.proof', ['order' => $order->id, 'proof' => $latestProof->id])
                    : null,
                'proof_is_image' => $latestProof !== null && in_array(
                    Str::lower(pathinfo((string) $latestProof->file_path, PATHINFO_EXTENSION)),
                    ['jpg', 'jpeg', 'png', 'webp'],
                    true,
                ),
                'proof_original_name' => $latestProof?->original_name,
                'shipping_address' => [
                    'recipient_name' => $order->shipping_recipient_name,
                    'phone' => $order->shipping_phone,
                    'province' => $order->shipping_province,
                    'city' => $order->shipping_city,
                    'district' => $order->shipping_district,
                    'postal_code' => $order->shipping_postal_code,
                    'address_line' => $order->shipping_address_line,
                ],
                'items' => $order->items->map(fn ($item): array => [
                    'product_name' => $item->product_name,
                    'variant_name' => $item->variant_name,
                    'qty' => $item->qty,
                    'price' => $item->price,
                    'line_total' => $item->line_total,
                ])->all(),
            ],
            'tracking' => $tracking,
        ]);
    }

    /**
     * Sajikan berkas bukti pembayaran milik pelanggan (privat). Pelanggan
     * hanya boleh mengakses bukti dari pesanannya sendiri.
     */
    public function proof(Request $request, Order $order, PaymentProof $proof): StreamedResponse
    {
        abort_unless($order->user_id === $request->user()->id, 403);
        abort_unless($proof->order_id === $order->id, 404);
        abort_unless(Storage::disk('local')->exists($proof->file_path), 404);

        return Storage::disk('local')->response($proof->file_path, $proof->original_name);
    }

    /**
     * Pelanggan membatalkan pesanannya sendiri (hanya saat masih
     * "menunggu_pembayaran"). Stok dikembalikan oleh service.
     */
    public function cancel(Request $request, Order $order, OrderManagementService $orders): RedirectResponse
    {
        abort_unless($order->user_id === $request->user()->id, 403);

        $cancelled = $orders->cancel($order, 'Dibatalkan oleh pelanggan.', [OrderStatus::AwaitingPayment]);

        return back()->with(
            $cancelled ? 'success' : 'error',
            $cancelled
                ? 'Pesanan dibatalkan.'
                : 'Pesanan tidak dapat dibatalkan lagi.',
        );
    }
}
