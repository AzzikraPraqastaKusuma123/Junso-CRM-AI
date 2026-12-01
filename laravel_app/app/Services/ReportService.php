<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Laporan penjualan dasar (docs/business-rules.md §10). "Penjualan" dihitung
 * dari pesanan yang sudah dibayar ke atas (diproses/dikirim/selesai) — pesanan
 * menunggu bayar & dibatalkan tidak dihitung sebagai omzet.
 */
class ReportService
{
    /**
     * @return array<int, string>
     */
    private function paidStatuses(): array
    {
        return [
            OrderStatus::Processing->value,
            OrderStatus::Shipped->value,
            OrderStatus::Completed->value,
        ];
    }

    /**
     * @return array{orders_count: int, revenue: int}
     */
    public function summary(CarbonInterface $from, CarbonInterface $to): array
    {
        $query = Order::query()
            ->whereIn('status', $this->paidStatuses())
            ->whereBetween('created_at', [$from, $to]);

        return [
            'orders_count' => (int) $query->clone()->count(),
            'revenue' => (int) $query->clone()->sum('total'),
        ];
    }

    /**
     * @return array<int, array{product_name: string, qty: int, revenue: int}>
     */
    public function bestSellers(CarbonInterface $from, CarbonInterface $to, int $limit = 10): array
    {
        return OrderItem::query()
            ->select('product_name', DB::raw('SUM(qty) as qty'), DB::raw('SUM(line_total) as revenue'))
            ->whereHas('order', fn ($query) => $query
                ->whereIn('status', $this->paidStatuses())
                ->whereBetween('created_at', [$from, $to]))
            ->groupBy('product_name')
            ->orderByDesc('qty')
            ->limit($limit)
            ->get()
            ->map(fn (OrderItem $item): array => [
                'product_name' => $item->product_name,
                'qty' => (int) $item->getAttribute('qty'),
                'revenue' => (int) $item->getAttribute('revenue'),
            ])
            ->all();
    }

    /**
     * Pesanan dalam rentang untuk diekspor CSV.
     *
     * @return Collection<int, Order>
     */
    public function orders(CarbonInterface $from, CarbonInterface $to): Collection
    {
        return Order::query()
            ->with('user:id,name')
            ->whereIn('status', $this->paidStatuses())
            ->whereBetween('created_at', [$from, $to])
            ->latest()
            ->get();
    }
}
