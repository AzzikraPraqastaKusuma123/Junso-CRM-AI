<?php

namespace App\Services;

use App\Enums\UnifiedOrderStatus;
use App\Models\MasterSku;
use App\Models\OmnichannelOrderItem;
use Illuminate\Support\Facades\DB;

/**
 * Prediksi kebutuhan restock & Days of Inventory berbasis kecepatan penjualan riil
 * 30 hari terakhir (termasuk penguraian penjualan paket bundle ke SKU komponennya).
 */
class RestockForecastService
{
    public const TZ = 'Asia/Jakarta';

    public const WINDOW_DAYS = 30;

    public const TARGET_COVER_DAYS = 45;

    /** @var list<string> */
    private const PAID_STATUSES = [
        UnifiedOrderStatus::ReadyToShip->value,
        UnifiedOrderStatus::Processing->value,
        UnifiedOrderStatus::Shipped->value,
        UnifiedOrderStatus::Completed->value,
    ];

    /**
     * Hitung metrik prediksi restock untuk semua MasterSku (diindeks berdasarkan master_sku_id).
     *
     * @return array<int, array{
     *   master_sku_id: int,
     *   sku: string,
     *   name: string,
     *   is_bundle: bool,
     *   is_sellable: bool,
     *   effective_stock: int,
     *   safety_buffer: int,
     *   sold_30d: int,
     *   avg_daily_sales: float,
     *   days_of_inventory: int|null,
     *   estimated_stockout_date: string|null,
     *   suggested_po_qty: int,
     *   urgency: 'critical'|'warning'|'safe'|'idle',
     *   cost_price: int|null
     * }>
     */
    public function forecastMap(bool $includeCosts = false): array
    {
        $sinceUtc = now(self::TZ)->subDays(self::WINDOW_DAYS - 1)->startOfDay()->utc();

        $skus = MasterSku::query()
            ->with('bundleItems.component')
            ->where('is_active', true)
            ->orderBy('sku')
            ->get();

        // Hitung penjualan langsung 30 hari terakhir per master_sku_id dan fallback berdasarkan kode SKU.
        $directById = OmnichannelOrderItem::query()
            ->join('omnichannel_orders', 'omnichannel_orders.id', '=', 'omnichannel_order_items.omnichannel_order_id')
            ->whereIn('omnichannel_orders.status_unified', self::PAID_STATUSES)
            ->where('omnichannel_orders.ordered_at', '>=', $sinceUtc)
            ->whereNotNull('omnichannel_order_items.master_sku_id')
            ->groupBy('omnichannel_order_items.master_sku_id')
            ->select('omnichannel_order_items.master_sku_id', DB::raw('SUM(omnichannel_order_items.qty) as qty_sold'))
            ->pluck('qty_sold', 'master_sku_id')
            ->map(fn ($v): int => (int) $v)
            ->all();

        // Akumulasikan kebutuhan komponen dari penjualan SKU bundle.
        $soldPerSku = $directById;
        foreach ($skus as $sku) {
            if (! $sku->is_bundle) {
                continue;
            }
            $bundleQty = (int) ($directById[$sku->id] ?? 0);
            if ($bundleQty <= 0) {
                continue;
            }
            foreach ($sku->bundleItems as $part) {
                $compId = (int) $part->component_sku_id;
                $soldPerSku[$compId] = (int) ($soldPerSku[$compId] ?? 0) + ($bundleQty * max(1, (int) $part->qty));
            }
        }

        $todayWib = now(self::TZ)->startOfDay();
        $result = [];

        foreach ($skus as $sku) {
            $effective = $sku->effectiveStock();
            $buffer = max(0, (int) $sku->safety_buffer);
            $sold30d = (int) ($soldPerSku[$sku->id] ?? 0);
            $avgDaily = round($sold30d / self::WINDOW_DAYS, 2);

            $daysOfInventory = null;
            $stockoutDate = null;
            if ($avgDaily > 0) {
                $daysOfInventory = (int) floor($effective / $avgDaily);
                $stockoutDate = $todayWib->copy()->addDays($daysOfInventory)->toDateString();
            }

            $suggestedPo = 0;
            if (! $sku->is_bundle) {
                if ($avgDaily > 0) {
                    $targetQty = (int) ceil(($avgDaily * self::TARGET_COVER_DAYS) + $buffer);
                    $suggestedPo = max(0, $targetQty - $effective);
                } elseif ($buffer > 0 && $effective <= $buffer) {
                    $suggestedPo = max(0, ($buffer * 2) - $effective);
                }
            }

            $urgency = 'idle';
            if ($effective <= 0 && ($sold30d > 0 || $buffer > 0)) {
                $urgency = 'critical';
            } elseif ($daysOfInventory !== null && $daysOfInventory <= 14) {
                $urgency = 'critical';
            } elseif ($buffer > 0 && $effective <= $buffer) {
                $urgency = 'critical';
            } elseif ($daysOfInventory !== null && $daysOfInventory <= 30) {
                $urgency = 'warning';
            } elseif ($daysOfInventory !== null) {
                $urgency = 'safe';
            }

            $result[$sku->id] = [
                'master_sku_id' => $sku->id,
                'sku' => $sku->sku,
                'name' => $sku->name,
                'is_bundle' => $sku->is_bundle,
                'is_sellable' => $sku->is_sellable,
                'effective_stock' => $effective,
                'safety_buffer' => $buffer,
                'sold_30d' => $sold30d,
                'avg_daily_sales' => $avgDaily,
                'days_of_inventory' => $daysOfInventory,
                'estimated_stockout_date' => $stockoutDate,
                'suggested_po_qty' => $suggestedPo,
                'urgency' => $urgency,
                'cost_price' => $includeCosts ? $sku->effectiveCostPrice() : null,
            ];
        }

        return $result;
    }

    /**
     * Daftar SKU fisik yang diprioritaskan untuk restock / PO Maklon.
     *
     * @return list<array<string, mixed>>
     */
    public function restockRecommendations(bool $includeCosts = false, int $limit = 12): array
    {
        $priority = ['critical' => 0, 'warning' => 1, 'safe' => 2, 'idle' => 3];

        return collect($this->forecastMap($includeCosts))
            ->filter(fn (array $row): bool => ! $row['is_bundle'] && ($row['urgency'] !== 'idle' || $row['suggested_po_qty'] > 0))
            ->sort(function (array $a, array $b) use ($priority): int {
                $pa = $priority[$a['urgency']] ?? 9;
                $pb = $priority[$b['urgency']] ?? 9;
                if ($pa !== $pb) {
                    return $pa <=> $pb;
                }
                $da = $a['days_of_inventory'] ?? 99999;
                $db = $b['days_of_inventory'] ?? 99999;
                if ($da !== $db) {
                    return $da <=> $db;
                }

                return $b['sold_30d'] <=> $a['sold_30d'];
            })
            ->take($limit)
            ->values()
            ->all();
    }
}
