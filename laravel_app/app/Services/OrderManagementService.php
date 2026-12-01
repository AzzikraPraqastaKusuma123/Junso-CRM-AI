<?php

namespace App\Services;

use App\Contracts\ShippingProviderInterface;
use App\Enums\OrderStatus;
use App\Enums\PaymentProofStatus;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\User;
use App\Services\Shipping\ShippingException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Aksi admin atas pesanan: verifikasi bukti (terima/tolak), buat resi, dan
 * tandai selesai. Mengikuti alur status di docs/business-rules.md §4 dan
 * memakai guard transisi Enum OrderStatus.
 */
class OrderManagementService
{
    public function __construct(
        private ShippingService $shipping,
        private MembershipService $membership,
        private VoucherService $vouchers,
        private OrderNotifier $notifier,
    ) {}

    /**
     * Terima bukti bayar → pesanan "diproses".
     *
     * @throws ValidationException
     */
    public function acceptPayment(Order $order, User $admin): void
    {
        $this->assertTransition($order, OrderStatus::Processing);

        DB::transaction(function () use ($order, $admin): void {
            $proof = $order->paymentProofs()->latest()->first();

            $proof?->update([
                'status' => PaymentProofStatus::Accepted,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'rejection_reason' => null,
            ]);

            $order->update(['status' => OrderStatus::Processing]);
        });

        $this->notifier->paymentVerified($order);
    }

    /**
     * Tolak bukti bayar → kembali "menunggu_pembayaran", batas waktu di-reset.
     *
     * @throws ValidationException
     */
    public function rejectPayment(Order $order, User $admin, string $reason): void
    {
        $this->assertTransition($order, OrderStatus::AwaitingPayment);

        DB::transaction(function () use ($order, $admin, $reason): void {
            $proof = $order->paymentProofs()->latest()->first();

            $proof?->update([
                'status' => PaymentProofStatus::Rejected,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'rejection_reason' => $reason,
            ]);

            $order->update([
                'status' => OrderStatus::AwaitingPayment,
                'payment_deadline_at' => now()->addHours($this->paymentDeadlineHours()),
            ]);
        });

        $this->notifier->paymentRejected($order, $reason);
    }

    /**
     * Buat resi Lion Parcel → pesanan "dikirim". Kegagalan kurir dibungkus
     * pesan ramah oleh ShippingService.
     *
     * @throws ValidationException
     */
    public function createShipment(Order $order): string
    {
        $this->assertTransition($order, OrderStatus::Shipped);

        try {
            $shipment = $this->shipping->withProvider(
                fn (ShippingProviderInterface $provider): array => $provider->createShipment($order),
            );
        } catch (ShippingException $e) {
            throw ValidationException::withMessages(['shipping' => $e->getMessage()]);
        }

        $order->update([
            'airwaybill_number' => $shipment['waybill'],
            'shipping_tracking_id' => $shipment['tracking_id'],
            'shipping_external_id' => $shipment['external_id'] ?? null,
            'status' => OrderStatus::Shipped,
            'shipped_at' => now(),
        ]);

        $this->notifier->shipped($order);

        return $shipment['waybill'];
    }

    /**
     * Status kurir (mentah dari Biteship) yang berarti paket sudah sampai.
     */
    private const DELIVERED_STATUSES = ['delivered'];

    /**
     * Terapkan update status pengiriman dari webhook agregator (Biteship).
     * Menyimpan status mentah kurir untuk ditampilkan, dan bila kurir
     * melaporkan "delivered" pada pesanan yang masih "dikirim", pesanan
     * otomatis diselesaikan (poin diberikan) — mempercepat dibanding menunggu
     * ambang auto-complete. Idempoten & aman bila status tak relevan.
     *
     * @return bool true bila pesanan ikut diselesaikan oleh update ini
     */
    public function applyShippingStatus(Order $order, string $rawStatus): bool
    {
        $status = mb_strtolower(trim($rawStatus));

        $order->update([
            'shipping_status' => $status !== '' ? $status : null,
            'shipping_status_updated_at' => now(),
        ]);

        $delivered = in_array($status, self::DELIVERED_STATUSES, true);

        if ($delivered && $order->status === OrderStatus::Shipped) {
            $this->complete($order);

            return true;
        }

        return false;
    }

    /**
     * Tandai pesanan selesai & berikan poin (docs/business-rules.md §6).
     *
     * @throws ValidationException
     */
    public function complete(Order $order): void
    {
        $this->assertTransition($order, OrderStatus::Completed);

        DB::transaction(function () use ($order): void {
            $order->update([
                'status' => OrderStatus::Completed,
                'completed_at' => now(),
            ]);

            $this->membership->awardPointsForOrder($order);
        });
    }

    /**
     * Batalkan pesanan, kembalikan stok & lepaskan kode voucher-nya
     * (docs/business-rules.md §3a, §4). Dikunci
     * ulang dalam transaksi agar aman dari balapan (mis. pelanggan upload bukti
     * tepat sebelum scheduler/aksi batal berjalan). Hanya membatalkan bila status
     * saat ini termasuk $allowedFrom; selain itu tidak melakukan apa pun.
     *
     * Dipakai bersama oleh aksi batal pelanggan dan command auto-cancel.
     *
     * @param  array<int, OrderStatus>  $allowedFrom
     * @return bool true bila pesanan benar-benar dibatalkan oleh panggilan ini
     */
    public function cancel(Order $order, string $reason, array $allowedFrom): bool
    {
        return (bool) DB::transaction(function () use ($order, $reason, $allowedFrom): bool {
            $fresh = Order::query()->whereKey($order->id)->lockForUpdate()->first();

            if ($fresh === null || ! in_array($fresh->status, $allowedFrom, true)) {
                return false;
            }

            foreach ($fresh->items as $item) {
                if ($item->product_variant_id !== null) {
                    ProductVariant::query()
                        ->whereKey($item->product_variant_id)
                        ->increment('stock', $item->qty);
                }
            }

            $this->vouchers->release($fresh);

            $fresh->update([
                'status' => OrderStatus::Cancelled,
                'cancelled_at' => now(),
                'cancel_reason' => $reason,
            ]);

            return true;
        });
    }

    /**
     * @throws ValidationException
     */
    private function assertTransition(Order $order, OrderStatus $to): void
    {
        if (! $order->status->canTransitionTo($to)) {
            throw ValidationException::withMessages([
                'status' => "Pesanan tidak bisa diubah dari {$order->status->label()} ke {$to->label()}.",
            ]);
        }
    }

    private function paymentDeadlineHours(): int
    {
        return (int) Setting::get('payment_deadline_hours', config('store.payment_deadline_hours', 24));
    }
}
