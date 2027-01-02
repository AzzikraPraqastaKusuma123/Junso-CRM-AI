<?php

namespace App\Services;

use App\Enums\UnifiedOrderStatus;
use App\Models\AdSpendRecord;
use App\Models\Channel;
use App\Models\ErpExpense;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\PurchaseOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Perhitungan Laba Rugi, HPP modal, kemasan, beban operasional, piutang/unpaid,
 * serta status Purchase Order untuk halaman Keuangan dan Dashboard Owner.
 */
class ErpReportService
{
    public const REPORT_TZ = 'Asia/Jakarta';

    /** @var list<string> */
    public const PAID_STATUSES = [
        UnifiedOrderStatus::ReadyToShip->value,
        UnifiedOrderStatus::Processing->value,
        UnifiedOrderStatus::Shipped->value,
        UnifiedOrderStatus::Completed->value,
    ];

    /** @var list<array{value: string, label: string}> */
    public const EXPENSE_CATEGORIES = [
        ['value' => 'ads_meta', 'label' => 'Iklan Meta atau Instagram'],
        ['value' => 'ads_tiktok', 'label' => 'Iklan TikTok'],
        ['value' => 'ads_shopee', 'label' => 'Iklan Shopee Ads'],
        ['value' => 'marketing', 'label' => 'Beban Iklan dan Promosi'],
        ['value' => 'packaging', 'label' => 'Pembelian Kemasan'],
        ['value' => 'maklon', 'label' => 'Produksi Maklon'],
        ['value' => 'shipping_subsidy', 'label' => 'Subsidi Ongkir'],
        ['value' => 'operational', 'label' => 'Operasional dan Gaji Tim'],
        ['value' => 'return_write_off', 'label' => 'Kerugian Retur Rusak / Expired'],
        ['value' => 'other', 'label' => 'Pengeluaran Lainnya'],
    ];

    /**
     * Platform di tabel ad_spend_records, kategori biaya yang setara, dan kanal penjualannya.
     *
     * @var array<string, array{category: string, channel: string|null}>
     */
    public const AD_PLATFORMS = [
        'tiktok_ads' => ['category' => 'ads_tiktok', 'channel' => 'tiktok'],
        'meta_ads' => ['category' => 'ads_meta', 'channel' => null],
        'shopee_ads' => ['category' => 'ads_shopee', 'channel' => 'shopee'],
    ];

    /**
     * @return array<string, mixed>
     */
    public function buildSummary(?Carbon $rangeStart = null, ?Carbon $rangeEnd = null): array
    {
        $orders = OmnichannelOrder::query()
            ->with(['channel:id,code,name', 'items.masterSku.bundleItems.component'])
            ->whereIn('status_unified', self::PAID_STATUSES)
            ->when($rangeStart !== null, fn (Builder $q) => $q->where('ordered_at', '>=', $rangeStart->copy()->utc()))
            ->when($rangeEnd !== null, fn (Builder $q) => $q->where('ordered_at', '<=', $rangeEnd->copy()->utc()))
            ->get();

        $allSkus = MasterSku::query()
            ->with('bundleItems.component')
            ->orderBy('sku')
            ->get()
            ->keyBy('sku');

        $grossRevenue = 0;
        $netPayout = 0;
        $platformFees = 0;
        $discountTotal = 0;
        $cogsTotal = 0;
        $packagingTotal = 0;

        $channelStats = [];
        foreach (Channel::query()->orderBy('id')->get() as $ch) {
            $channelStats[$ch->id] = [
                'channel_id' => $ch->id,
                'channel_code' => $ch->code->value,
                'channel_name' => $ch->name,
                'orders_count' => 0,
                'units_sold' => 0,
                'gross_revenue' => 0,
                'platform_fee' => 0,
                'net_payout' => 0,
                'cogs_total' => 0,
                'packaging_total' => 0,
                'direct_expenses' => 0,
                'net_profit' => 0,
            ];
        }

        $skuStats = [];
        foreach ($allSkus as $skuModel) {
            $skuStats[$skuModel->sku] = [
                'id' => $skuModel->id,
                'sku' => $skuModel->sku,
                'name' => $skuModel->name,
                'is_bundle' => $skuModel->is_bundle,
                'is_sellable' => $skuModel->is_sellable,
                'price' => $skuModel->price,
                'cost_price' => $skuModel->effectiveCostPrice(),
                'packaging_cost' => $skuModel->effectivePackagingCost(),
                'raw_cost_price' => $skuModel->cost_price,
                'raw_packaging_cost' => $skuModel->packaging_cost,
                'units_sold' => 0,
                'gross_sales' => 0,
                'total_cogs' => 0,
                'estimated_profit' => 0,
            ];
        }

        foreach ($orders as $order) {
            $grossRevenue += (int) $order->gross_amount;
            $netPayout += (int) $order->net_payout;
            $platformFees += (int) $order->platform_fee;
            $discountTotal += (int) $order->discount_amount;

            $orderCogs = 0;
            $orderPkg = 0;
            $orderUnits = 0;

            foreach ($order->items as $item) {
                $qty = max(1, (int) $item->qty);
                $orderUnits += $qty;
                $skuModel = $item->masterSku ?? $allSkus->get($item->sku);

                $unitCogs = $skuModel !== null ? $skuModel->effectiveCostPrice() : 0;
                $unitPkg = $skuModel !== null ? $skuModel->effectivePackagingCost() : 0;

                $lineCogs = $unitCogs * $qty;
                $linePkg = $unitPkg * $qty;
                $orderCogs += $lineCogs;
                $orderPkg += $linePkg;

                // Kunci ke SKU master yang tertaut (bukan teks SKU kanal), agar item
                // marketplace dengan kode SKU berbeda tetap terhitung.
                $statKey = $skuModel?->sku ?? $item->sku;
                if (isset($skuStats[$statKey])) {
                    // Sampel gratis (is_sample) bukan penjualan: unit & omzet tidak dihitung terjual,
                    // tapi HPP & kemasan tetap biaya nyata.
                    $lineSales = $order->is_sample ? 0 : (int) $item->line_total;
                    $skuStats[$statKey]['units_sold'] += $order->is_sample ? 0 : $qty;
                    $skuStats[$statKey]['gross_sales'] += $lineSales;
                    $skuStats[$statKey]['total_cogs'] += ($lineCogs + $linePkg);
                    $skuStats[$statKey]['estimated_profit'] += ($lineSales - $lineCogs - $linePkg);
                }
            }

            $cogsTotal += $orderCogs;
            $packagingTotal += $orderPkg;

            if (isset($channelStats[$order->channel_id])) {
                $channelStats[$order->channel_id]['orders_count'] += $order->is_sample ? 0 : 1;
                $channelStats[$order->channel_id]['units_sold'] += $order->is_sample ? 0 : $orderUnits;
                $channelStats[$order->channel_id]['gross_revenue'] += (int) $order->gross_amount;
                $channelStats[$order->channel_id]['platform_fee'] += (int) $order->platform_fee;
                $channelStats[$order->channel_id]['net_payout'] += (int) $order->net_payout;
                $channelStats[$order->channel_id]['cogs_total'] += $orderCogs;
                $channelStats[$order->channel_id]['packaging_total'] += $orderPkg;
            }
        }

        $expenseQuery = ErpExpense::query()
            ->with(['channel:id,name,code', 'creator:id,name'])
            ->when($rangeStart !== null, function (Builder $q) use ($rangeStart): void {
                $startDate = $rangeStart->copy()->timezone(self::REPORT_TZ)->toDateString();
                $q->whereDate('expense_date', '>=', $startDate);
            })
            ->when($rangeEnd !== null, function (Builder $q) use ($rangeEnd): void {
                $endDate = $rangeEnd->copy()->timezone(self::REPORT_TZ)->toDateString();
                $q->whereDate('expense_date', '<=', $endDate);
            });

        $filteredExpenses = (clone $expenseQuery)->get();

        // Biaya iklan dari data iklan TikTok Ads, Meta Ads dan Shopee Ads ikut mengurangi laba.
        // Catatan manual kategori iklan yang sama pada tanggal yang sudah ada biaya iklan aktif (> 0)
        // tidak dihitung lagi, supaya biaya yang sama tidak terhitung dua kali.
        $adSpendByCategory = [];
        $adSpendDays = [];
        $adSpendByChannelCode = [];
        if (Schema::hasTable('ad_spend_records')) {
            $adRecords = AdSpendRecord::query()
                ->when($rangeStart !== null, function (Builder $q) use ($rangeStart): void {
                    $q->whereDate('stat_date', '>=', $rangeStart->copy()->timezone(self::REPORT_TZ)->toDateString());
                })
                ->when($rangeEnd !== null, function (Builder $q) use ($rangeEnd): void {
                    $q->whereDate('stat_date', '<=', $rangeEnd->copy()->timezone(self::REPORT_TZ)->toDateString());
                })
                ->get(['platform', 'stat_date', 'spend']);

            foreach ($adRecords as $record) {
                $platform = self::AD_PLATFORMS[$record->platform] ?? null;
                if ($platform === null) {
                    continue;
                }
                $category = $platform['category'];
                $spend = max(0, (int) $record->spend);
                if ($spend <= 0) {
                    continue;
                }
                $adSpendByCategory[$category] = ($adSpendByCategory[$category] ?? 0) + $spend;
                $adSpendDays[$category][$record->stat_date->toDateString()] = true;
                if ($platform['channel'] !== null) {
                    $adSpendByChannelCode[$platform['channel']] = ($adSpendByChannelCode[$platform['channel']] ?? 0) + $spend;
                }
            }

            $filteredExpenses = $filteredExpenses
                ->reject(fn (ErpExpense $exp): bool => isset($adSpendDays[$exp->category][$exp->expense_date->toDateString()]))
                ->values();
        }
        $adSpendTotal = array_sum($adSpendByCategory);

        $expensesTotal = (int) $filteredExpenses->sum('amount') + $adSpendTotal;

        foreach ($filteredExpenses as $exp) {
            if ($exp->channel_id !== null && isset($channelStats[$exp->channel_id])) {
                $channelStats[$exp->channel_id]['direct_expenses'] += (int) $exp->amount;
            }
        }

        foreach ($channelStats as &$chRow) {
            $chRow['direct_expenses'] += $adSpendByChannelCode[$chRow['channel_code']] ?? 0;
            $chRow['net_profit'] = $chRow['net_payout'] - $chRow['cogs_total'] - $chRow['packaging_total'] - $chRow['direct_expenses'];
        }
        unset($chRow);

        $grossProfit = $netPayout - $cogsTotal - $packagingTotal;
        $netProfit = $grossProfit - $expensesTotal;
        $netMarginPct = $grossRevenue > 0 ? round(($netProfit / $grossRevenue) * 100, 1) : 0.0;

        $categoryLabels = collect(self::EXPENSE_CATEGORIES)->pluck('label', 'value')->all();

        $breakdownTotals = $filteredExpenses
            ->groupBy('category')
            ->map(fn ($items): int => (int) $items->sum('amount'))
            ->all();
        foreach ($adSpendByCategory as $category => $spend) {
            $breakdownTotals[$category] = ($breakdownTotals[$category] ?? 0) + $spend;
        }

        $expenseBreakdown = collect($breakdownTotals)
            ->map(fn (int $total, $cat): array => [
                'category' => (string) $cat,
                'label' => $categoryLabels[(string) $cat] ?? (string) $cat,
                'total' => $total,
            ])
            ->sortByDesc('total')
            ->values()
            ->all();

        $expensesList = (clone $expenseQuery)
            ->orderByDesc('expense_date')
            ->orderByDesc('id')
            ->limit(30)
            ->get()
            ->map(fn (ErpExpense $exp): array => [
                'id' => $exp->id,
                'expense_date' => $exp->expense_date->toDateString(),
                'category' => $exp->category,
                'category_label' => $categoryLabels[$exp->category] ?? $exp->category,
                'channel_id' => $exp->channel_id,
                'channel_name' => $exp->channel?->name ?? 'Semua Kanal / Umum',
                'title' => $exp->title,
                'amount' => $exp->amount,
                'note' => $exp->note,
                'creator_name' => $exp->creator?->name ?? 'Owner',
            ])
            ->all();

        $unpaidOrdersQuery = OmnichannelOrder::query()
            ->where('status_unified', UnifiedOrderStatus::Unpaid->value)
            ->when($rangeStart !== null, fn (Builder $q) => $q->where('ordered_at', '>=', $rangeStart->copy()->utc()))
            ->when($rangeEnd !== null, fn (Builder $q) => $q->where('ordered_at', '<=', $rangeEnd->copy()->utc()));

        $unpaidSalesAmount = (int) (clone $unpaidOrdersQuery)->sum('gross_amount');
        $unpaidSalesCount = (int) (clone $unpaidOrdersQuery)->count();

        $receivedPoTotal = (int) PurchaseOrder::query()
            ->where('status', 'received')
            ->when($rangeStart !== null, fn (Builder $q) => $q->where('received_at', '>=', $rangeStart->copy()->utc()))
            ->when($rangeEnd !== null, fn (Builder $q) => $q->where('received_at', '<=', $rangeEnd->copy()->utc()))
            ->sum('total_cost');
        $openPoTotal = (int) PurchaseOrder::query()->where('status', 'ordered')->sum('total_cost');
        $openPoCount = (int) PurchaseOrder::query()->where('status', 'ordered')->count();

        return [
            'kpis' => [
                'gross_revenue' => $grossRevenue,
                'net_payout' => $netPayout,
                'platform_fees' => $platformFees,
                'discount_total' => $discountTotal,
                'cogs_total' => $cogsTotal,
                'packaging_total' => $packagingTotal,
                'gross_profit' => $grossProfit,
                'expenses_total' => $expensesTotal,
                'ad_spend_total' => $adSpendTotal,
                'net_profit' => $netProfit,
                'net_margin_pct' => $netMarginPct,
                'orders_count' => $orders->where('is_sample', false)->count(),
                'sample_orders_count' => $orders->where('is_sample', true)->count(),
                'unpaid_sales_amount' => $unpaidSalesAmount,
                'unpaid_sales_count' => $unpaidSalesCount,
                'received_po_total' => $receivedPoTotal,
                'open_po_total' => $openPoTotal,
                'open_po_count' => $openPoCount,
                'missing_cogs_skus' => collect($skuStats)->where('is_sellable', true)->where('is_bundle', false)->where('raw_cost_price', 0)->count(),
            ],
            'channelProfitability' => array_values($channelStats),
            'skuProfitability' => collect($skuStats)->sortByDesc('gross_sales')->values()->all(),
            'expenseBreakdown' => $expenseBreakdown,
            'expenses' => $expensesList,
        ];
    }
}
