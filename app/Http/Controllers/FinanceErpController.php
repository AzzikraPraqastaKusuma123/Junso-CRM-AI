<?php

namespace App\Http\Controllers;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\ErpExpense;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Services\AccurateInventoryService;
use App\Services\AccurateReportImportService;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\CrmSettingsService;
use App\Services\ErpReportService;
use App\Services\InventoryService;
use App\Services\OmnichannelSyncService;
use App\Services\ShopeeFinanceSyncService;
use App\Services\TikTokFinanceSyncService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class FinanceErpController extends Controller
{
    public const EXPENSE_CATEGORIES = ErpReportService::EXPENSE_CATEGORIES;

    public function index(
        Request $request,
        ErpReportService $erp,
        ShopeeAdapter $shopee,
        TikTokShopAdapter $tiktok,
    ): Response {
        $period = $this->normalizePeriod((string) $request->query('period', '30d'));
        $rangeStart = $this->resolvePeriodStart($period);
        $summary = $erp->buildSummary($rangeStart);

        // Supaya kanal bernilai Rp 0 bisa dijelaskan: belum terhubung, atau
        // terhubung tapi pesanan lunas terakhirnya di luar periode terpilih.
        $lastPaidAt = OmnichannelOrder::query()
            ->whereIn('status_unified', ErpReportService::PAID_STATUSES)
            ->selectRaw('channel_id, MAX(ordered_at) as last_at')
            ->groupBy('channel_id')
            ->pluck('last_at', 'channel_id');

        $channelStatus = Channel::query()->get()->mapWithKeys(fn (Channel $ch): array => [
            $ch->id => [
                'connected' => match ($ch->code) {
                    ChannelCode::WebJunso => $ch->is_active && $ch->last_synced_at !== null,
                    ChannelCode::Shopee => $shopee->isConfigured($ch),
                    ChannelCode::TikTok => $tiktok->isConfigured($ch),
                    ChannelCode::OfflineEvent => $ch->is_active,
                },
                'last_paid_at' => isset($lastPaidAt[$ch->id])
                    ? Carbon::parse($lastPaidAt[$ch->id])->toIso8601String()
                    : null,
            ],
        ]);

        $channelProfitability = array_map(
            fn (array $row): array => [
                ...$row,
                ...($channelStatus[$row['channel_id']] ?? ['connected' => false, 'last_paid_at' => null]),
            ],
            $summary['channelProfitability'],
        );

        $tiktokChannel = Channel::query()->where('code', ChannelCode::TikTok->value)->first();
        $tiktokPaidCount = $tiktokChannel !== null
            ? OmnichannelOrder::query()
                ->where('channel_id', $tiktokChannel->id)
                ->whereIn('status_unified', ErpReportService::PAID_STATUSES)
                ->count()
            : 0;
        $reconciledCount = $tiktokChannel !== null
            ? OmnichannelOrder::query()
                ->where('channel_id', $tiktokChannel->id)
                ->whereIn('status_unified', ErpReportService::PAID_STATUSES)
                ->whereIn('fee_source', OmnichannelOrder::OFFICIAL_FEE_SOURCES)
                ->count()
            : 0;

        $shopeeChannel = Channel::query()->where('code', ChannelCode::Shopee->value)->first();
        $shopeePaidCount = $shopeeChannel !== null
            ? OmnichannelOrder::query()
                ->where('channel_id', $shopeeChannel->id)
                ->whereIn('status_unified', ErpReportService::PAID_STATUSES)
                ->count()
            : 0;
        $shopeeReconciled = $shopeeChannel !== null
            ? OmnichannelOrder::query()
                ->where('channel_id', $shopeeChannel->id)
                ->whereIn('status_unified', ErpReportService::PAID_STATUSES)
                ->whereIn('fee_source', OmnichannelOrder::OFFICIAL_FEE_SOURCES)
                ->count()
            : 0;

        return Inertia::render('finance/index', [
            'period' => $period,
            'kpis' => $summary['kpis'],
            'channelProfitability' => $channelProfitability,
            'tiktokReconciliation' => [
                'connected' => $tiktokChannel !== null && $tiktok->isConfigured($tiktokChannel),
                'total_paid_orders' => $tiktokPaidCount,
                'reconciled_orders' => $reconciledCount,
                'pending_orders' => max(0, $tiktokPaidCount - $reconciledCount),
            ],
            'shopeeReconciliation' => [
                'connected' => $shopeeChannel !== null && $shopee->isConfigured($shopeeChannel),
                'total_paid_orders' => $shopeePaidCount,
                'reconciled_orders' => $shopeeReconciled,
                'pending_orders' => max(0, $shopeePaidCount - $shopeeReconciled),
            ],
            'lastPaidOrderAt' => $lastPaidAt->isEmpty()
                ? null
                : Carbon::parse($lastPaidAt->max())->toIso8601String(),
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
            'voucher_no' => ['nullable', 'string', 'max:60'],
            'transaction_no' => ['nullable', 'string', 'max:60'],
            'bank_name' => ['nullable', 'string', 'max:80'],
        ]);

        $noteParts = [];
        $voucherNo = trim((string) ($validated['voucher_no'] ?? ''));
        $bankName = trim((string) ($validated['bank_name'] ?? ''));
        $transNo = trim((string) ($validated['transaction_no'] ?? ''));
        $rawNote = trim((string) ($validated['note'] ?? ''));
        if ($voucherNo !== '') {
            $noteParts[] = "[Accurate {$voucherNo}]".($bankName !== '' ? " {$bankName}" : '').($transNo !== '' ? " · {$transNo}" : '');
        } elseif ($bankName !== '' || $transNo !== '') {
            $noteParts[] = trim("{$bankName} {$transNo}");
        }
        if ($rawNote !== '') {
            $noteParts[] = $rawNote;
        }

        ErpExpense::query()->create([
            'expense_date' => $validated['expense_date'],
            'category' => $validated['category'],
            'channel_id' => $validated['channel_id'] ?? null,
            'title' => trim($validated['title']),
            'amount' => (int) $validated['amount'],
            'note' => $noteParts !== [] ? mb_substr(implode(' — ', $noteParts), 0, 500) : null,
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

    public function importAccurateBank(
        Request $request,
        AccurateInventoryService $accurate,
        InventoryService $inventory,
        CrmSettingsService $settings,
        AccurateReportImportService $reports,
        OmnichannelSyncService $sync,
    ): RedirectResponse {
        $request->validate([
            'csv_file' => ['required', 'file', 'mimes:xlsx,csv,txt', 'max:10240'],
        ], [
            'csv_file.required' => 'Pilih file Excel Histori Bank / laporan Accurate terlebih dahulu.',
            'csv_file.mimes' => 'File harus berformat Excel .xlsx atau .csv.',
        ]);

        $res = $accurate->importCsv(
            file: $request->file('csv_file'),
            inventory: $inventory,
            settings: $settings,
            reports: $reports,
            sync: $sync,
            userId: $request->user()?->id,
        );

        return back()->with('success', (string) ($res['summary_message'] ?? 'Impor file Accurate selesai.'));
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

        return back()->with('success', 'HPP modal dan biaya kemasan produk berhasil diperbarui.');
    }

    /**
     * Tarik potongan & dana cair resmi dari TikTok Shop Finance API sekarang juga
     * (otomatis juga berjalan tiap 15 menit lewat crm:sync-tiktok-finance).
     */
    public function reconcileTikTok(TikTokFinanceSyncService $finance): RedirectResponse
    {
        $res = $finance->sync(90, 200);

        return back()->with($res['ok'] ? 'success' : 'error', $res['message']);
    }

    /**
     * Tarik potongan & dana cair resmi (Escrow) dari Shopee Payment API sekarang juga
     * (otomatis berjalan tiap 15 menit lewat crm:sync-shopee-finance).
     */
    public function reconcileShopee(ShopeeFinanceSyncService $finance): RedirectResponse
    {
        $res = $finance->sync(90, 200);

        return back()->with($res['ok'] ? 'success' : 'error', $res['message']);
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
