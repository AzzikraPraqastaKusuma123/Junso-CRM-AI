<?php

namespace App\Http\Controllers;

use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\ErpExpense;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\PurchaseOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class FinanceErpController extends Controller
{
    private const REPORT_TZ = 'Asia/Jakarta';

    /** @var list<string> */
    private const PAID_STATUSES = [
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
        ['value' => 'other', 'label' => 'Pengeluaran Lainnya'],
    ];

    public function index(Request $request): Response
    {
        $period = $this->normalizePeriod((string) $request->query('period', '30d'));
        $rangeStart = $this->resolvePeriodStart($period);

        $orders = OmnichannelOrder::query()
            ->with(['channel:id,code,name', 'items.masterSku.bundleItems.component'])
            ->whereIn('status_unified', self::PAID_STATUSES)
            ->when($rangeStart !== null, fn (Builder $q) => $q->where('ordered_at', '>=', $rangeStart))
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

                if (isset($skuStats[$item->sku])) {
                    $skuStats[$item->sku]['units_sold'] += $qty;
                    $skuStats[$item->sku]['gross_sales'] += (int) $item->line_total;
                    $skuStats[$item->sku]['total_cogs'] += ($lineCogs + $linePkg);
                    $skuStats[$item->sku]['estimated_profit'] += ((int) $item->line_total - $lineCogs - $linePkg);
                }
            }

            $cogsTotal += $orderCogs;
            $packagingTotal += $orderPkg;

            if (isset($channelStats[$order->channel_id])) {
                $channelStats[$order->channel_id]['orders_count']++;
                $channelStats[$order->channel_id]['units_sold'] += $orderUnits;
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
            });

        $filteredExpenses = (clone $expenseQuery)->get();
        $expensesTotal = (int) $filteredExpenses->sum('amount');

        foreach ($filteredExpenses as $exp) {
            if ($exp->channel_id !== null && isset($channelStats[$exp->channel_id])) {
                $channelStats[$exp->channel_id]['direct_expenses'] += (int) $exp->amount;
            }
        }

        foreach ($channelStats as &$chRow) {
            $chRow['net_profit'] = $chRow['net_payout'] - $chRow['cogs_total'] - $chRow['packaging_total'] - $chRow['direct_expenses'];
        }
        unset($chRow);

        $grossProfit = $netPayout - $cogsTotal - $packagingTotal;
        $netProfit = $grossProfit - $expensesTotal;
        $netMarginPct = $grossRevenue > 0 ? round(($netProfit / $grossRevenue) * 100, 1) : 0.0;

        $categoryLabels = collect(self::EXPENSE_CATEGORIES)->pluck('label', 'value')->all();

        $expenseBreakdown = $filteredExpenses
            ->groupBy('category')
            ->map(fn ($items, $cat): array => [
                'category' => (string) $cat,
                'label' => $categoryLabels[(string) $cat] ?? (string) $cat,
                'total' => (int) $items->sum('amount'),
            ])
            ->sortByDesc('total')
            ->values()
            ->all();

        $expensesList = ErpExpense::query()
            ->with(['channel:id,name,code', 'creator:id,name'])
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
            ->when($rangeStart !== null, fn (Builder $q) => $q->where('ordered_at', '>=', $rangeStart));

        $unpaidSalesAmount = (int) (clone $unpaidOrdersQuery)->sum('gross_amount');
        $unpaidSalesCount = (int) (clone $unpaidOrdersQuery)->count();

        $receivedPoTotal = (int) PurchaseOrder::query()->where('status', 'received')->sum('total_cost');
        $openPoTotal = (int) PurchaseOrder::query()->where('status', 'ordered')->sum('total_cost');

        return Inertia::render('finance/index', [
            'period' => $period,
            'kpis' => [
                'gross_revenue' => $grossRevenue,
                'net_payout' => $netPayout,
                'platform_fees' => $platformFees,
                'discount_total' => $discountTotal,
                'cogs_total' => $cogsTotal,
                'packaging_total' => $packagingTotal,
                'gross_profit' => $grossProfit,
                'expenses_total' => $expensesTotal,
                'net_profit' => $netProfit,
                'net_margin_pct' => $netMarginPct,
                'orders_count' => $orders->count(),
                'unpaid_sales_amount' => $unpaidSalesAmount,
                'unpaid_sales_count' => $unpaidSalesCount,
                'received_po_total' => $receivedPoTotal,
                'open_po_total' => $openPoTotal,
                'missing_cogs_skus' => collect($skuStats)->where('is_sellable', true)->where('is_bundle', false)->where('raw_cost_price', 0)->count(),
            ],
            'channelProfitability' => array_values($channelStats),
            'skuProfitability' => collect($skuStats)->sortByDesc('gross_sales')->values()->all(),
            'expenseBreakdown' => $expenseBreakdown,
            'expenses' => $expensesList,
            'categories' => self::EXPENSE_CATEGORIES,
            'channels' => Channel::query()->orderBy('id')->get(['id', 'code', 'name'])
                ->map(fn (Channel $c): array => [
                    'id' => $c->id,
                    'code' => $c->code->value,
                    'name' => $c->name,
                ])->all(),
        ]);
    }

    public function storeExpense(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'expense_date' => ['required', 'date'],
            'category' => ['required', Rule::in(array_column(self::EXPENSE_CATEGORIES, 'value'))],
            'channel_id' => ['nullable', 'integer', 'exists:channels,id'],
            'title' => ['required', 'string', 'max:180'],
            'amount' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        ErpExpense::query()->create([
            'expense_date' => $validated['expense_date'],
            'category' => $validated['category'],
            'channel_id' => $validated['channel_id'] ?? null,
            'title' => trim($validated['title']),
            'amount' => (int) $validated['amount'],
            'note' => isset($validated['note']) && trim($validated['note']) !== '' ? trim($validated['note']) : null,
            'created_by' => $request->user()?->id,
        ]);

        return back()->with('success', 'Biaya operasional/iklan berhasil dicatat ke buku keuangan.');
    }

    public function destroyExpense(ErpExpense $expense): RedirectResponse
    {
        $title = $expense->title;
        $expense->delete();

        return back()->with('success', "Catatan pengeluaran \"{$title}\" dihapus.");
    }

    public function updateSkuCosts(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'integer', 'exists:master_skus,id'],
            'items.*.cost_price' => ['required', 'integer', 'min:0'],
            'items.*.packaging_cost' => ['required', 'integer', 'min:0'],
        ]);

        foreach ($validated['items'] as $row) {
            MasterSku::query()->whereKey((int) $row['id'])->update([
                'cost_price' => (int) $row['cost_price'],
                'packaging_cost' => (int) $row['packaging_cost'],
            ]);
        }

        return back()->with('success', 'HPP modal & biaya kemasan produk berhasil diperbarui.');
    }

    private function normalizePeriod(string $period): string
    {
        return in_array($period, ['all', 'today', '7d', '30d', 'this_month', '90d'], true)
            ? $period
            : '30d';
    }

    private function resolvePeriodStart(string $period): ?Carbon
    {
        $nowWib = now(self::REPORT_TZ);

        return match ($period) {
            'today' => $nowWib->copy()->startOfDay()->utc(),
            '7d' => $nowWib->copy()->subDays(6)->startOfDay()->utc(),
            '30d' => $nowWib->copy()->subDays(29)->startOfDay()->utc(),
            'this_month' => $nowWib->copy()->startOfMonth()->utc(),
            '90d' => $nowWib->copy()->subDays(89)->startOfDay()->utc(),
            default => null,
        };
    }
}
