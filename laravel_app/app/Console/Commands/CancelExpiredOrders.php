<?php

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\OrderManagementService;
use Illuminate\Console\Command;

/**
 * Batalkan pesanan yang melewati batas bayar dan kembalikan stoknya
 * (docs/business-rules.md §4). Dijadwalkan berkala via routes/console.php.
 * Logika batal + restore stok dipakai bersama OrderManagementService::cancel.
 */
class CancelExpiredOrders extends Command
{
    protected $signature = 'orders:cancel-expired';

    protected $description = 'Batalkan pesanan menunggu_pembayaran yang melewati batas waktu & kembalikan stok';

    public function handle(OrderManagementService $orders): int
    {
        $expired = Order::query()
            ->where('status', OrderStatus::AwaitingPayment->value)
            ->whereNotNull('payment_deadline_at')
            ->where('payment_deadline_at', '<', now())
            ->get();

        $cancelled = 0;

        foreach ($expired as $order) {
            if ($orders->cancel($order, 'Batas waktu pembayaran terlewati.', [OrderStatus::AwaitingPayment])) {
                $cancelled++;
            }
        }

        $this->info("Pesanan dibatalkan: {$cancelled}.");

        return self::SUCCESS;
    }
}
