<?php

namespace App\Http\Controllers\Admin;

use App\Contracts\ShippingProviderInterface;
use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\RejectPaymentRequest;
use App\Models\Order;
use App\Models\PaymentProof;
use App\Services\OrderManagementService;
use App\Services\SettingsService;
use App\Services\Shipping\BiteshipClient;
use App\Services\ShippingService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrderController extends Controller
{
    public function __construct(private OrderManagementService $orders) {}

    public function index(Request $request): Response
    {
        $status = $request->string('status')->toString();

        $orders = Order::query()
            ->with('user:id,name,email')
            ->when($status !== '', fn ($query) => $query->where('status', $status))
            ->latest()
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Order $order): array => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'customer' => $order->user?->name,
                'status' => $order->status->value,
                'status_label' => $order->status->label(),
                'total' => $order->total,
                'created_at' => $order->created_at?->toIso8601String(),
            ]);

        return Inertia::render('admin/orders/index', [
            'orders' => $orders,
            'filters' => ['status' => $status],
            'statuses' => collect(OrderStatus::cases())
                ->map(fn (OrderStatus $case): array => [
                    'value' => $case->value,
                    'label' => $case->label(),
                ])->all(),
        ]);
    }

    public function show(Order $order, ShippingService $shipping): Response
    {
        $order->load(['items', 'user:id,name,email', 'paymentProofs' => fn ($query) => $query->latest()]);

        // Timeline pelacakan kurir — sama seperti yang dilihat pelanggan.
        $trackingRef = $order->shipping_tracking_id ?? $order->airwaybill_number;
        $tracking = $trackingRef !== null ? $shipping->track($trackingRef) : [];

        return Inertia::render('admin/orders/show', [
            'tracking' => $tracking,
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
                'shipping_status' => $order->shipping_status,
                'shipping_status_updated_at' => $order->shipping_status_updated_at?->toIso8601String(),
                'shipped_at' => $order->shipped_at?->toIso8601String(),
                'completed_at' => $order->completed_at?->toIso8601String(),
                'cancelled_at' => $order->cancelled_at?->toIso8601String(),
                'cancel_reason' => $order->cancel_reason,
                'created_at' => $order->created_at?->toIso8601String(),
                'customer' => [
                    'name' => $order->user?->name,
                    'email' => $order->user?->email,
                ],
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
                    'sku' => $item->sku,
                    'qty' => $item->qty,
                    'price' => $item->price,
                    'line_total' => $item->line_total,
                ])->all(),
                'payment_proofs' => $order->paymentProofs->map(fn (PaymentProof $proof): array => [
                    'id' => $proof->id,
                    'status' => $proof->status->value,
                    'status_label' => $proof->status->label(),
                    'original_name' => $proof->original_name,
                    'rejection_reason' => $proof->rejection_reason,
                    'uploaded_at' => $proof->created_at?->toIso8601String(),
                    // URL berkas (route ber-auth) + penanda gambar agar frontend bisa
                    // menampilkan preview; berkas non-gambar (PDF) cukup ditautkan.
                    'url' => route('admin.orders.proof', ['order' => $order->id, 'proof' => $proof->id]),
                    'is_image' => in_array(
                        Str::lower(pathinfo((string) $proof->file_path, PATHINFO_EXTENSION)),
                        ['jpg', 'jpeg', 'png', 'webp'],
                        true,
                    ),
                ])->all(),
            ],
        ]);
    }

    public function acceptPayment(Request $request, Order $order): RedirectResponse
    {
        $this->orders->acceptPayment($order, $request->user());

        return back()->with('success', 'Pembayaran diterima. Pesanan masuk tahap diproses.');
    }

    public function rejectPayment(RejectPaymentRequest $request, Order $order): RedirectResponse
    {
        $this->orders->rejectPayment($order, $request->user(), $request->string('reason')->toString());

        return back()->with('success', 'Pembayaran ditolak. Pelanggan diminta mengunggah ulang bukti.');
    }

    public function ship(Order $order): RedirectResponse
    {
        $this->orders->createShipment($order);

        return back()->with('success', 'Resi dibuat. Pesanan ditandai dikirim.');
    }

    public function complete(Order $order): RedirectResponse
    {
        $this->orders->complete($order);

        return back()->with('success', 'Pesanan ditandai selesai. Poin diberikan ke pelanggan.');
    }

    /**
     * Batalkan pesanan dari panel admin: kembalikan stok & simpan alasan.
     * Hanya sebelum paket dikirim — pesanan "dikirim" harus dibatalkan lewat
     * dashboard Biteship dulu (booking kurirnya di luar kendali panel ini).
     */
    public function cancel(Request $request, Order $order): RedirectResponse
    {
        $reason = trim($request->string('reason')->toString());

        $cancelled = $this->orders->cancel(
            $order,
            $reason !== '' ? $reason : 'Dibatalkan oleh admin',
            [OrderStatus::AwaitingPayment, OrderStatus::AwaitingVerification, OrderStatus::Processing],
        );

        if (! $cancelled) {
            return back()->with('error', 'Pesanan tidak bisa dibatalkan dari status saat ini.');
        }

        return back()->with('success', 'Pesanan dibatalkan dan stok dikembalikan.');
    }

    /**
     * Label/resi siap cetak (tab baru → dialog print). Blade mandiri di luar
     * Inertia agar CSS print bersih tanpa layout admin.
     */
    public function label(Order $order, SettingsService $settings, ShippingProviderInterface $provider): View
    {
        abort_if($order->airwaybill_number === null, 404);

        $order->load('items');

        // Pelengkap dari Biteship — routing code adalah elemen WAJIB menurut
        // panduan shipping label mereka (dipakai kurir menyortir paket).
        // Best-effort: gagal/timeout tidak menghalangi label tercetak.
        $biteship = $provider instanceof BiteshipClient
            ? $provider->orderDetail($order->shipping_external_id, $order->order_number)
            : null;

        return view('admin.order-label', [
            'order' => $order,
            'brandName' => $settings->get('brand_name') ?? config('app.name'),
            'shipperName' => $settings->get('biteship_shipper_name') ?? config('app.name'),
            'shipperPhone' => $settings->get('biteship_shipper_phone'),
            'originAddress' => $settings->get('origin_address'),
            'routingCode' => $biteship['routing_code'] ?? null,
            'courierCompany' => $biteship['courier_company'] ?? null,
        ]);
    }

    /**
     * Sajikan berkas bukti bayar privat hanya untuk admin (business-rules §5).
     * Disajikan inline (bukan paksa unduh) agar gambar/PDF bisa dipratinjau di
     * halaman & dibuka besar di tab baru.
     */
    public function proof(Order $order, PaymentProof $proof): StreamedResponse
    {
        abort_unless($proof->order_id === $order->id, 404);
        abort_unless(Storage::disk('local')->exists($proof->file_path), 404);

        return Storage::disk('local')->response($proof->file_path, $proof->original_name);
    }
}
