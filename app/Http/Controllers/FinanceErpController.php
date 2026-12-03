<?php

namespace App\Http\Controllers;

use App\Models\Channel;
use App\Models\ErpExpense;
use App\Models\MasterSku;
use App\Services\ErpReportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class FinanceErpController extends Controller
{
    public const EXPENSE_CATEGORIES = ErpReportService::EXPENSE_CATEGORIES;

    public function index(Request $request, ErpReportService $erp): Response
    {
        $period = $this->normalizePeriod((string) $request->query('period', '30d'));
        $rangeStart = $this->resolvePeriodStart($period);
        $summary = $erp->buildSummary($rangeStart);

        return Inertia::render('finance/index', [
            'period' => $period,
            'kpis' => $summary['kpis'],
            'channelProfitability' => $summary['channelProfitability'],
            'skuProfitability' => $summary['skuProfitability'],
            'expenseBreakdown' => $summary['expenseBreakdown'],
            'expenses' => $summary['expenses'],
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
        $nowWib = now(ErpReportService::REPORT_TZ);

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
