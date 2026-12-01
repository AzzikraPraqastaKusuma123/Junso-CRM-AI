<?php

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\OrderManagementService;
use App\Services\SettingsService;
use Illuminate\Console\Command;

/**
 * Tandai pesanan "dikirim" sebagai "selesai" otomatis setelah N hari
 * (default 7, dapat diubah di Pengaturan) — docs/business-rules.md §4.
 * Poin diberikan saat selesai (lewat OrderManagementService::complete).
 */
class AutoCompleteShippedOrders extends Command
{
    protected $signature = 'orders:auto-complete';

    protected $description = 'Selesaikan pesanan dikirim yang sudah melewati ambang auto-complete & berikan poin';

    public function handle(OrderManagementService $orders, SettingsService $settings): int
    {
        $days = max(1, (int) $settings->get('auto_complete_days'));
        $threshold = now()->subDays($days);

        $shipped = Order::query()
            ->where('status', OrderStatus::Shipped->value)
            ->whereNotNull('shipped_at')
            ->where('shipped_at', '<', $threshold)
            ->get();

        foreach ($shipped as $order) {
            $orders->complete($order);
        }

        $this->info("Pesanan diselesaikan otomatis: {$shipped->count()}.");

        return self::SUCCESS;
    }
}
