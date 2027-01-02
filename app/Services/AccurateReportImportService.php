<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\ErpExpense;
use App\Models\InventoryMovement;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\User;
use App\Support\SpreadsheetReader;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Mengurai dan mengimpor file Excel mentah hasil ekspor Accurate Online:
 * 1) Faktur Penjualan (multi-sheet SI.*) -> sinkron SKU, potong stok gudang idempoten, catat pesanan.
 * 2) Penjualan Pelanggan per Barang (rekap) -> sinkron item & potong stok periode tanpa dobel faktur.
 * 3) Histori Bank -> catat pengeluaran Kredit (non-Transfer Bank) ke ErpExpense secara idempoten.
 */
class AccurateReportImportService
{
    private const ID_MONTHS = [
        'jan' => 1, 'januari' => 1, 'january' => 1,
        'feb' => 2, 'februari' => 2, 'february' => 2, 'peb' => 2,
        'mar' => 3, 'maret' => 3, 'march' => 3,
        'apr' => 4, 'april' => 4,
        'mei' => 5, 'may' => 5,
        'jun' => 6, 'juni' => 6, 'june' => 6,
        'jul' => 7, 'juli' => 7, 'july' => 7,
        'agt' => 8, 'agu' => 8, 'agustus' => 8, 'aug' => 8, 'august' => 8,
        'sep' => 9, 'sept' => 9, 'september' => 9,
        'okt' => 10, 'oktober' => 10, 'oct' => 10, 'october' => 10,
        'nov' => 11, 'november' => 11, 'nop' => 11,
        'des' => 12, 'desember' => 12, 'dec' => 12, 'december' => 12,
    ];

    /**
     * @param  list<array{name: string, rows: list<list<string>>}>  $sheets
     */
    public function detectReportTypeFromSheets(array $sheets): string
    {
        $firstRows = $sheets[0]['rows'] ?? [];
        $blob = mb_strtolower($this->flattenRowsText(array_slice($firstRows, 0, 45)));

        $firstName = mb_strtolower($sheets[0]['name'] ?? '');

        if (str_contains($blob, 'histori bank') && str_contains($blob, 'no bukti')) {
            return 'histori_bank';
        }

        if (app(WarehouseAccurateImportService::class)->looksLikeWarehouseReport($sheets)) {
            return 'kuantitas_per_gudang';
        }

        if (str_contains($blob, 'penjualan pelanggan per barang')) {
            return 'penjualan_per_barang';
        }

        if (
            str_contains($blob, 'faktur penjualan')
            || str_contains($firstName, 'faktur penjualan')
            || (str_contains($blob, 'no. faktur') && str_contains($blob, 'kode barang'))
            || (str_contains($blob, 'kode barang') && str_contains($blob, 'total harga') && preg_match('/\bsi\.\d{4}\.\d{2}\.\d+\b/i', $blob) === 1)
        ) {
            return 'faktur_penjualan';
        }

        return 'catalog';
    }

    public function detectReportType(UploadedFile|string $file): string
    {
        $sheets = $this->readSheets($file);
        if ($sheets === []) {
            return 'catalog';
        }

        return $this->detectReportTypeFromSheets($sheets);
    }

    /**
     * @param  list<array{name: string, rows: list<list<string>>}>  $sheets
     * @return array<string, mixed>
     */
    public function importFromSheets(
        string $type,
        array $sheets,
        InventoryService $inventory,
        CrmSettingsService $settings,
        OmnichannelSyncService $sync,
        ?int $userId = null,
        bool $pushToChannels = true,
    ): array {
        return match ($type) {
            'kuantitas_per_gudang' => app(WarehouseAccurateImportService::class)->importFromSheets(
                $sheets,
                $userId !== null ? User::query()->find($userId) : null
            ),
            'faktur_penjualan' => $this->importFakturPenjualan($sheets, $inventory, $settings, $sync, $pushToChannels),
            'penjualan_per_barang' => $this->importPenjualanPerBarang($sheets, $inventory, $settings, $pushToChannels),
            'histori_bank' => $this->importHistoriBank($sheets, $userId),
            default => throw new \InvalidArgumentException("Tipe laporan Accurate tidak didukung: {$type}"),
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function importFile(
        UploadedFile|string $file,
        InventoryService $inventory,
        CrmSettingsService $settings,
        OmnichannelSyncService $sync,
        ?int $userId = null,
        bool $pushToChannels = true,
    ): array {
        $sheets = $this->readSheets($file);
        $type = $this->detectReportTypeFromSheets($sheets);

        return $this->importFromSheets($type, $sheets, $inventory, $settings, $sync, $userId, $pushToChannels);
    }

    /**
     * @param  list<array{name: string, rows: list<list<string>>}>  $sheets
     * @return array<string, mixed>
     */
    public function importFakturPenjualan(
        array $sheets,
        InventoryService $inventory,
        CrmSettingsService $settings,
        OmnichannelSyncService $sync,
        bool $pushToChannels = true,
    ): array {
        $sync->ensureDefaultChannels();
        $channelsByCode = Channel::query()->get()->keyBy(fn (Channel $c): string => $c->code->value);

        $invoicesProcessed = 0;
        $ordersImported = 0;
        $ordersSkippedExisting = 0;
        $skusCreated = 0;
        $skusUpdated = 0;
        $stockDeductions = 0;
        $unitsDeducted = 0;
        $stockDeductionsSkipped = 0;
        /** @var array<int, MasterSku> $touchedSellableSkus */
        $touchedSellableSkus = [];

        foreach ($sheets as $sheet) {
            $invoice = $this->parseInvoiceSheet($sheet['rows']);
            if ($invoice === null) {
                continue;
            }
            $invoicesProcessed++;

            $channelCode = $this->inferChannelFromCustomer($invoice['customer_name']);
            /** @var Channel|null $channel */
            $channel = $channelsByCode->get($channelCode->value)
                ?? $channelsByCode->get(ChannelCode::OfflineEvent->value);

            $alreadyImportedByInvoiceNo = OmnichannelOrder::query()
                ->where('external_order_id', $invoice['invoice_no'])
                ->exists();

            $overlappingApiOrder = ! $alreadyImportedByInvoiceNo
                ? $this->findOverlappingApiOrder($invoice, $channelsByCode)
                : null;

            $alreadyDeductedByApi = $overlappingApiOrder !== null;
            $normalizedItems = [];

            foreach ($invoice['items'] as $item) {
                $skuResolution = $this->ensureSkuForInvoiceItem(
                    $item['code'],
                    $item['name'],
                    $item['unit_price'],
                );
                /** @var MasterSku $sku */
                $sku = $skuResolution['sku'];
                if ($skuResolution['created']) {
                    $skusCreated++;
                } elseif ($skuResolution['updated']) {
                    $skusUpdated++;
                }

                $qty = max(1, (int) round($item['qty']));
                $unitPrice = max(0, (int) round($item['unit_price']));
                $lineTotal = max(0, (int) round($item['line_total']));

                $normalizedItems[] = [
                    'sku' => $sku->sku,
                    'product_name' => $sku->product_name ?: $item['name'],
                    'variant_name' => $sku->variant_name,
                    'qty' => $qty,
                    'unit_price' => $unitPrice,
                    'line_total' => $lineTotal,
                ];

                if ($alreadyDeductedByApi) {
                    $stockDeductionsSkipped++;

                    continue;
                }

                // Uraikan SKU bundle menjadi komponen fisiknya agar stok komponen ikut terpotong.
                $targets = [];
                if ($sku->is_bundle) {
                    $sku->loadMissing('bundleItems.component');
                    foreach ($sku->bundleItems as $part) {
                        if ($part->component !== null && ! $part->component->is_bundle) {
                            $targets[] = ['sku' => $part->component, 'qty' => $qty * max(1, (int) $part->qty)];
                        }
                    }
                    if ($targets === []) {
                        $stockDeductionsSkipped++;

                        continue;
                    }
                } else {
                    $targets[] = ['sku' => $sku, 'qty' => $qty];
                }

                foreach ($targets as $targetEntry) {
                    /** @var MasterSku $targetSku */
                    $targetSku = $targetEntry['sku'];
                    $targetQty = (int) $targetEntry['qty'];

                    if (! $this->shouldDeductForDate($targetSku, $invoice['invoice_date'])) {
                        $stockDeductionsSkipped++;

                        continue;
                    }

                    $refId = "{$invoice['invoice_no']}:sku:{$targetSku->sku}";
                    $deducted = $this->deductStockIdempotent(
                        sku: $targetSku,
                        qty: $targetQty,
                        source: 'accurate_faktur',
                        referenceId: $refId,
                        note: "Faktur Accurate {$invoice['invoice_no']} ({$invoice['customer_name']})",
                        inventory: $inventory,
                    );

                    if ($deducted) {
                        $stockDeductions++;
                        $unitsDeducted += $targetQty;
                        if ($targetSku->is_sellable) {
                            $touchedSellableSkus[$targetSku->id] = $targetSku->fresh() ?? $targetSku;
                        }
                    } else {
                        $stockDeductionsSkipped++;
                    }
                }
            }

            if ($alreadyImportedByInvoiceNo || $overlappingApiOrder !== null || $channel === null) {
                $ordersSkippedExisting++;

                continue;
            }

            $subtotal = array_sum(array_map(fn (array $it): int => $it['line_total'], $normalizedItems));
            $grossTotal = $invoice['total_amount'] > 0 ? (int) round($invoice['total_amount']) : $subtotal;
            $discount = max(0, $subtotal - $grossTotal);

            $sync->upsertNormalizedOrder($channel, [
                'external_order_id' => $invoice['invoice_no'],
                'order_number' => $invoice['invoice_no'],
                'status_unified' => UnifiedOrderStatus::Completed,
                'status_raw' => 'ACCURATE_INVOICE',
                'subtotal' => $subtotal,
                'discount_amount' => $discount,
                'platform_fee' => 0,
                'shipping_cost' => 0,
                'gross_amount' => $grossTotal,
                'net_payout' => $grossTotal,
                'fee_source' => $channel->code === ChannelCode::OfflineEvent ? 'manual' : 'estimated',
                'shipping_provider' => $invoice['courier'] !== '' ? $invoice['courier'] : $channel->code->value,
                'shipping_service' => $invoice['payment_term'] !== '' ? $invoice['payment_term'] : null,
                'airwaybill_number' => null,
                'buyer_name' => $invoice['customer_name'],
                'buyer_phone' => null,
                'shipping_city' => $invoice['address'] !== '' ? mb_substr($invoice['address'], 0, 100) : null,
                'ordered_at' => $invoice['invoice_date']->copy()->setTime(12, 0)->toIso8601String(),
                'completed_at' => $invoice['invoice_date']->copy()->setTime(12, 0)->toIso8601String(),
                'items' => $normalizedItems,
                'raw_payload' => [
                    'source' => 'accurate_faktur',
                    'invoice_no' => $invoice['invoice_no'],
                    'invoice_date' => $invoice['invoice_date']->toDateString(),
                    'courier' => $invoice['courier'],
                ],
            ], affectStock: false);

            $ordersImported++;
        }

        if ($pushToChannels && $settings->get('auto_sync_stock') && $touchedSellableSkus !== []) {
            foreach ($touchedSellableSkus as $skuModel) {
                $inventory->pushSkuAndParentBundles($skuModel);
            }
        }

        $msg = "Impor Faktur Penjualan Accurate selesai: {$invoicesProcessed} faktur dipindai, {$ordersImported} pesanan baru masuk, {$stockDeductions} mutasi stok gudang (-{$unitsDeducted} pcs)";
        if ($skusCreated > 0 || $skusUpdated > 0) {
            $msg .= ", {$skusCreated} SKU baru & {$skusUpdated} SKU diperbarui";
        }
        $msg .= '.';

        return [
            'report_type' => 'faktur_penjualan',
            'invoices_processed' => $invoicesProcessed,
            'orders_imported' => $ordersImported,
            'orders_skipped_existing' => $ordersSkippedExisting,
            'skus_created' => $skusCreated,
            'skus_updated' => $skusUpdated,
            'stock_deductions' => $stockDeductions,
            'units_deducted' => $unitsDeducted,
            'stock_deductions_skipped' => $stockDeductionsSkipped,
            'expenses_created' => 0,
            'expenses_skipped' => 0,
            'imported' => $skusCreated + $skusUpdated + $stockDeductions,
            'created' => $skusCreated,
            'updated' => $skusUpdated + $stockDeductions,
            'skipped_duplicates' => $stockDeductionsSkipped,
            'summary_message' => $msg,
        ];
    }

    /**
     * @param  list<array{name: string, rows: list<list<string>>}>  $sheets
     * @return array<string, mixed>
     */
    public function importPenjualanPerBarang(
        array $sheets,
        InventoryService $inventory,
        CrmSettingsService $settings,
        bool $pushToChannels = true,
    ): array {
        $rows = $sheets[0]['rows'] ?? [];
        [$periodStart, $periodEnd] = $this->extractPeriodFromReport($rows);

        $totalsByName = [];
        $totalsRevenueByName = [];
        $inTable = false;
        $nameCol = 3;
        $qtyCol = 5;
        $salesCol = 6;

        foreach ($rows as $row) {
            $joined = mb_strtolower(implode(' ', $row));
            if (str_contains($joined, 'pelanggan') && str_contains($joined, 'nama barang') && str_contains($joined, 'kuantitas')) {
                $inTable = true;
                foreach ($row as $idx => $cell) {
                    $c = mb_strtolower(trim($cell));
                    if ($c === 'nama barang') {
                        $nameCol = $idx;
                    } elseif ($c === 'kuantitas') {
                        $qtyCol = $idx;
                    } elseif ($c === 'penjualan') {
                        $salesCol = $idx;
                    }
                }

                continue;
            }

            if (
                str_contains($joined, 'accurate accounting system')
                || str_contains($joined, 'tercetak pada')
                || str_contains($joined, 'halaman ')
            ) {
                $inTable = false;

                continue;
            }

            if (! $inTable) {
                continue;
            }

            $itemName = trim((string) ($row[$nameCol] ?? ''));
            if (
                $itemName === ''
                || str_starts_with(mb_strtolower($itemName), 'total ')
                || str_starts_with(mb_strtolower(trim((string) ($row[2] ?? ''))), 'total ')
            ) {
                continue;
            }

            $qty = (int) round($this->parseNumber((string) ($row[$qtyCol] ?? '0')));
            if ($qty <= 0) {
                continue;
            }
            $sales = $this->parseNumber((string) ($row[$salesCol] ?? '0'));

            $key = mb_strtoupper($itemName);
            $totalsByName[$key] = [
                'name' => $itemName,
                'qty' => ($totalsByName[$key]['qty'] ?? 0) + $qty,
            ];
            $totalsRevenueByName[$key] = ($totalsRevenueByName[$key] ?? 0) + $sales;
        }

        $skusCreated = 0;
        $skusUpdated = 0;
        $stockDeductions = 0;
        $unitsDeducted = 0;
        $stockDeductionsSkipped = 0;
        /** @var array<int, MasterSku> $touchedSellableSkus */
        $touchedSellableSkus = [];

        foreach ($totalsByName as $key => $entry) {
            $approxUnitPrice = $entry['qty'] > 0
                ? ($totalsRevenueByName[$key] ?? 0) / $entry['qty']
                : 0;

            $skuResolution = $this->resolveOrCreateSkuByReportName($entry['name'], $approxUnitPrice);
            /** @var MasterSku $sku */
            $sku = $skuResolution['sku'];
            if ($skuResolution['created']) {
                $skusCreated++;
            } elseif ($skuResolution['updated']) {
                $skusUpdated++;
            }

            if ($sku->is_bundle) {
                $stockDeductionsSkipped++;

                continue;
            }

            if (! $this->shouldDeductForDate($sku, $periodEnd)) {
                $stockDeductionsSkipped++;

                continue;
            }

            // Kurangi qty yang sudah dipotong oleh Faktur Penjualan di rentang tanggal ini supaya tidak dobel.
            $alreadyFakturDeducted = $this->countFakturDeductedQtyInRange($sku, $periodStart, $periodEnd);
            $remainingQty = max(0, $entry['qty'] - $alreadyFakturDeducted);

            if ($remainingQty <= 0) {
                $stockDeductionsSkipped++;

                continue;
            }

            $refId = "{$periodStart->toDateString()}..{$periodEnd->toDateString()}:sku:{$sku->sku}";
            $deducted = $this->deductStockIdempotent(
                sku: $sku,
                qty: $remainingQty,
                source: 'accurate_sales_report',
                referenceId: $refId,
                note: "Rekap Penjualan Accurate {$periodStart->format('d M Y')} - {$periodEnd->format('d M Y')}",
                inventory: $inventory,
            );

            if ($deducted) {
                $stockDeductions++;
                $unitsDeducted += $remainingQty;
                if ($sku->is_sellable) {
                    $touchedSellableSkus[$sku->id] = $sku->fresh() ?? $sku;
                }
            } else {
                $stockDeductionsSkipped++;
            }
        }

        if ($pushToChannels && $settings->get('auto_sync_stock') && $touchedSellableSkus !== []) {
            foreach ($touchedSellableSkus as $skuModel) {
                $inventory->pushSkuAndParentBundles($skuModel);
            }
        }

        $msg = "Impor Rekap Penjualan Accurate ({$periodStart->format('d M')}–{$periodEnd->format('d M Y')}) selesai: {$stockDeductions} SKU dipotong (-{$unitsDeducted} pcs)";
        if ($stockDeductionsSkipped > 0) {
            $msg .= ", {$stockDeductionsSkipped} item dilewati (sudah dipotong oleh Faktur/sinkron sebelumnya)";
        }
        $msg .= '.';

        return [
            'report_type' => 'penjualan_per_barang',
            'invoices_processed' => 0,
            'orders_imported' => 0,
            'orders_skipped_existing' => 0,
            'skus_created' => $skusCreated,
            'skus_updated' => $skusUpdated,
            'stock_deductions' => $stockDeductions,
            'units_deducted' => $unitsDeducted,
            'stock_deductions_skipped' => $stockDeductionsSkipped,
            'expenses_created' => 0,
            'expenses_skipped' => 0,
            'imported' => $skusCreated + $skusUpdated + $stockDeductions,
            'created' => $skusCreated,
            'updated' => $skusUpdated + $stockDeductions,
            'skipped_duplicates' => $stockDeductionsSkipped,
            'summary_message' => $msg,
        ];
    }

    /**
     * @param  list<array{name: string, rows: list<list<string>>}>  $sheets
     * @return array<string, mixed>
     */
    public function importHistoriBank(array $sheets, ?int $userId = null): array
    {
        $rows = $sheets[0]['rows'] ?? [];
        $bankName = '';
        $dateCol = 1;
        $voucherCol = 4;
        $transCol = 8;
        $typeCol = 10;
        $descCol = 12;
        $debitCol = 19;
        $creditCol = 22;
        $headerIdx = null;

        foreach ($rows as $rIdx => $row) {
            foreach ($row as $cell) {
                if (str_starts_with(mb_strtolower(trim($cell)), 'bank :')) {
                    $bankName = trim(substr($cell, 6));
                }
            }

            $joined = mb_strtolower(implode(' ', $row));
            if (str_contains($joined, 'no bukti') && str_contains($joined, 'tipe transaksi') && str_contains($joined, 'kredit')) {
                $headerIdx = $rIdx;
                foreach ($row as $cIdx => $colCell) {
                    $c = mb_strtolower(trim($colCell));
                    match ($c) {
                        'tanggal' => $dateCol = $cIdx,
                        'no bukti #' => $voucherCol = $cIdx,
                        'no. trans #' => $transCol = $cIdx,
                        'tipe transaksi' => $typeCol = $cIdx,
                        'keterangan' => $descCol = $cIdx,
                        'debit' => $debitCol = $cIdx,
                        'kredit' => $creditCol = $cIdx,
                        default => null,
                    };
                }
                break;
            }
        }

        if ($headerIdx === null) {
            return [
                'report_type' => 'histori_bank',
                'invoices_processed' => 0,
                'orders_imported' => 0,
                'orders_skipped_existing' => 0,
                'skus_created' => 0,
                'skus_updated' => 0,
                'stock_deductions' => 0,
                'units_deducted' => 0,
                'stock_deductions_skipped' => 0,
                'expenses_created' => 0,
                'expenses_skipped' => 0,
                'imported' => 0,
                'created' => 0,
                'updated' => 0,
                'skipped_duplicates' => 0,
                'summary_message' => 'Format kolom Histori Bank Accurate tidak ditemukan.',
            ];
        }

        $created = 0;
        $skipped = 0;

        for ($i = $headerIdx + 1, $total = count($rows); $i < $total; $i++) {
            $row = $rows[$i];
            $joined = mb_strtolower(implode(' ', $row));
            if (str_contains($joined, 'accurate accounting system') || str_contains($joined, 'tercetak pada')) {
                break;
            }

            $voucher = trim((string) ($row[$voucherCol] ?? ''));
            $txType = trim((string) ($row[$typeCol] ?? ''));
            $desc = trim((string) ($row[$descCol] ?? ''));
            $credit = (int) round($this->parseNumber((string) ($row[$creditCol] ?? '0')));
            $debit = (int) round($this->parseNumber((string) ($row[$debitCol] ?? '0')));

            // Hanya pengeluaran kas/bank (Kredit > 0) dan bukan mutasi internal (Transfer Bank / Topup).
            if ($voucher === '' || $credit <= 0) {
                if ($voucher !== '' || $debit > 0) {
                    $skipped++;
                }

                continue;
            }

            if (str_contains(mb_strtolower($txType), 'transfer bank')) {
                $skipped++;

                continue;
            }

            $marker = "[Accurate {$voucher}]";
            if (ErpExpense::query()->where('note', 'like', "%{$marker}%")->exists()) {
                $skipped++;

                continue;
            }

            $date = $this->parseDate((string) ($row[$dateCol] ?? '')) ?? now('Asia/Jakarta');
            $transNo = trim((string) ($row[$transCol] ?? ''));
            $title = $desc !== '' ? mb_substr($desc, 0, 180) : "Pengeluaran Bank Accurate ({$voucher})";

            ErpExpense::query()->create([
                'expense_date' => $date->toDateString(),
                'category' => $this->mapExpenseCategory($desc),
                'channel_id' => null,
                'title' => $title,
                'amount' => $credit,
                'note' => trim("{$marker}".($bankName !== '' ? " {$bankName}" : '').($transNo !== '' ? " · {$transNo}" : '')),
                'created_by' => $userId,
            ]);
            $created++;
        }

        return [
            'report_type' => 'histori_bank',
            'invoices_processed' => 0,
            'orders_imported' => 0,
            'orders_skipped_existing' => 0,
            'skus_created' => 0,
            'skus_updated' => 0,
            'stock_deductions' => 0,
            'units_deducted' => 0,
            'stock_deductions_skipped' => 0,
            'expenses_created' => $created,
            'expenses_skipped' => $skipped,
            'imported' => $created,
            'created' => $created,
            'updated' => 0,
            'skipped_duplicates' => $skipped,
            'summary_message' => "Impor Histori Bank Accurate selesai: {$created} transaksi biaya dicatat ke Keuangan ({$skipped} mutasi transfer/duplikat dilewati).",
        ];
    }

    // ---------------------------------------------------------------------

    /**
     * @return list<array{name: string, rows: list<list<string>>}>
     */
    private function readSheets(UploadedFile|string $file): array
    {
        $sheets = SpreadsheetReader::xlsxSheets($file);
        if ($sheets !== []) {
            return $sheets;
        }

        if ($file instanceof UploadedFile) {
            return [['name' => 'Sheet1', 'rows' => SpreadsheetReader::rows($file)]];
        }

        return [];
    }

    /**
     * @param  list<list<string>>  $rows
     * @return array{
     *   invoice_no: string,
     *   invoice_date: Carbon,
     *   customer_name: string,
     *   address: string,
     *   payment_term: string,
     *   courier: string,
     *   total_amount: float,
     *   items: list<array{code: string, name: string, qty: float, unit_price: float, discount: float, line_total: float}>
     * }|null
     */
    private function parseInvoiceSheet(array $rows): ?array
    {
        $tableHeaderIdx = null;
        $cols = [
            'code' => 1,
            'name' => 9,
            'qty' => 17,
            'price' => 23,
            'discount' => 27,
            'total' => 34,
        ];

        $invoiceNo = '';
        $invoiceDate = null;
        $customerName = '';
        $addressLines = [];
        $paymentTerm = '';
        $courier = '';
        $totalAmount = 0.0;

        foreach ($rows as $rIdx => $row) {
            $joinedLower = mb_strtolower(implode(' ', $row));
            if (str_contains($joinedLower, 'kode barang') && str_contains($joinedLower, 'nama barang')) {
                $tableHeaderIdx = $rIdx;
                foreach ($row as $cIdx => $cell) {
                    $c = mb_strtolower(trim($cell));
                    match (true) {
                        $c === 'kode barang' => $cols['code'] = $cIdx,
                        $c === 'nama barang' => $cols['name'] = $cIdx,
                        str_starts_with($c, 'kts') => $cols['qty'] = $cIdx,
                        str_contains($c, 'harga') && ! str_contains($c, 'total') => $cols['price'] = $cIdx,
                        $c === 'diskon' => $cols['discount'] = $cIdx,
                        $c === 'total harga' => $cols['total'] = $cIdx,
                        default => null,
                    };
                }
                break;
            }

            foreach ($row as $cIdx => $cell) {
                $val = trim($cell);
                if ($val === '') {
                    continue;
                }

                if ($invoiceNo === '' && preg_match('/\bSI\.\d{4}\.\d{2}\.\d+\b/i', $val, $m) === 1) {
                    $invoiceNo = strtoupper($m[0]);
                }

                if ($invoiceDate === null && $cIdx >= 14 && $cIdx <= 26 && $this->looksLikeIndonesianDate($val)) {
                    $invoiceDate = $this->parseDate($val);
                }

                $lower = mb_strtolower($val);
                if ($lower === 'kepada :' || $lower === 'kepada:') {
                    continue;
                }
                if (str_starts_with($lower, 'syarat pembayaran')) {
                    $paymentTerm = $this->nextNonEmptyInRow($row, $cIdx) ?: $paymentTerm;
                } elseif ($cIdx >= 15 && $cIdx <= 28 && strtoupper($val) === 'C.O.D') {
                    $paymentTerm = 'C.O.D';
                }

                if ($cIdx >= 16 && $cIdx <= 28 && preg_match('/^(SPX|JNT|J&T|SICEPAT|ANTERAJA|LION PARCEL|GOSEND|GRAB|NINJA|ID EXPRESS|POS)/i', $val) === 1) {
                    $courier = $val;
                }
            }

            // Nama pelanggan & alamat ada di kolom kiri (indeks 1..14) antara "Kepada :" dan tabel barang.
            $leftVal = trim((string) ($row[1] ?? ($row[2] ?? '')));
            if (
                $leftVal !== ''
                && ! str_contains(mb_strtolower($leftVal), 'pt prima')
                && ! str_contains(mb_strtolower($leftVal), 'kota administrasi')
                && ! str_contains(mb_strtolower($leftVal), 'kepada')
                && ! str_contains(mb_strtolower($leftVal), 'dki jakarta')
                && ! str_contains(mb_strtolower($leftVal), 'telp')
                && ! str_contains(mb_strtolower($leftVal), 'email')
            ) {
                if ($customerName === '') {
                    $customerName = $leftVal;
                } else {
                    $addressLines[] = $leftVal;
                }
            }
        }

        if ($tableHeaderIdx === null || $invoiceNo === '') {
            return null;
        }

        $items = [];
        for ($i = $tableHeaderIdx + 1, $total = count($rows); $i < $total; $i++) {
            $row = $rows[$i];
            $joinedLower = mb_strtolower(implode(' ', $row));
            if (str_contains($joinedLower, 'terbilang')) {
                continue;
            }
            if (str_contains($joinedLower, 'total') && ! str_contains($joinedLower, 'total harga')) {
                $maybeTotal = $this->parseNumber((string) ($row[$cols['total']] ?? '0'));
                if ($maybeTotal > 0) {
                    $totalAmount = $maybeTotal;
                }

                continue;
            }

            $code = trim((string) ($row[$cols['code']] ?? ''));
            $name = trim((string) ($row[$cols['name']] ?? ''));
            if (
                $code === ''
                || $name === ''
                || str_starts_with(mb_strtolower($code), 'tgl')
                || str_starts_with(mb_strtolower($code), 'disiapkan')
                || str_starts_with(mb_strtolower($code), 'accurate')
                || str_starts_with(mb_strtolower($code), 'keterangan')
                || str_starts_with(mb_strtolower($code), 'syarat')
            ) {
                continue;
            }

            $qty = $this->parseNumber((string) ($row[$cols['qty']] ?? '0'));
            if ($qty <= 0) {
                continue;
            }

            $items[] = [
                'code' => $code,
                'name' => $name,
                'qty' => $qty,
                'unit_price' => $this->parseNumber((string) ($row[$cols['price']] ?? '0')),
                'discount' => $this->parseNumber((string) ($row[$cols['discount']] ?? '0')),
                'line_total' => $this->parseNumber((string) ($row[$cols['total']] ?? '0')),
            ];
        }

        if ($items === []) {
            return null;
        }

        return [
            'invoice_no' => $invoiceNo,
            'invoice_date' => $invoiceDate ?? now('Asia/Jakarta'),
            'customer_name' => $customerName !== '' ? $customerName : 'Pelanggan Accurate',
            'address' => implode(', ', $addressLines),
            'payment_term' => $paymentTerm,
            'courier' => $courier,
            'total_amount' => $totalAmount,
            'items' => $items,
        ];
    }

    /**
     * @return array{sku: MasterSku, created: bool, updated: bool}
     */
    private function ensureSkuForInvoiceItem(string $code, string $name, float $unitPrice): array
    {
        $codeKey = strtoupper(trim($code));
        $existing = MasterSku::query()
            ->whereRaw('UPPER(accurate_code) = ?', [$codeKey])
            ->orWhereRaw('UPPER(sku) = ?', [$codeKey])
            ->first();

        $isPackaging = $this->isPackagingItemName($name);
        $shouldBeSellable = ! $isPackaging && $unitPrice > 0;
        $priceInt = max(0, (int) round($unitPrice));

        if ($existing !== null) {
            $patch = [];
            if (($existing->accurate_code === null || $existing->accurate_code === '') && $code !== '') {
                $patch['accurate_code'] = $code;
            }
            if ($shouldBeSellable && ! $existing->is_sellable) {
                $patch['is_sellable'] = true;
            }
            if ($priceInt > 0 && (int) $existing->price <= 0) {
                $patch['price'] = $priceInt;
            }
            if ($patch !== []) {
                $existing->update($patch);

                return ['sku' => $existing->refresh(), 'created' => false, 'updated' => true];
            }

            return ['sku' => $existing, 'created' => false, 'updated' => false];
        }

        $created = MasterSku::query()->create([
            'sku' => $code,
            'accurate_code' => $code,
            'name' => $name,
            'product_name' => $name,
            'category_name' => $shouldBeSellable ? 'Skincare' : 'Umum',
            'item_type' => 'INV',
            'unit' => 'PCS',
            'price' => $priceInt,
            'cost_price' => 0,
            'packaging_cost' => 0,
            'weight_grams' => 0,
            'stock_on_hand' => 0,
            'safety_buffer' => $shouldBeSellable ? 2 : 0,
            'is_bundle' => false,
            'is_sellable' => $shouldBeSellable,
            'is_active' => true,
        ]);

        return ['sku' => $created, 'created' => true, 'updated' => false];
    }

    /**
     * @return array{sku: MasterSku, created: bool, updated: bool}
     */
    private function resolveOrCreateSkuByReportName(string $name, float $approxUnitPrice): array
    {
        $norm = mb_strtoupper(trim($name));
        $aliasCode = match ($norm) {
            'JUNSO FACEWASH' => 'JUNSOFW',
            'JUNSO SUN SCREEN SPRAY 2' => 'JUNSOSS2',
            'JUNSO SUN SCREEN SPRAY' => 'JUNSOSS',
            'JUNSO HAIR CREAM' => 'JUNSOHC',
            'JUNSO ACNE SPOT TREATMENT' => 'JUNSOAS',
            'JUNSO TONER SERUM 2' => 'JUNSOTS2',
            'HARDBOX' => '100039',
            'PARFUM' => '100035',
            default => null,
        };

        $sku = null;
        if ($aliasCode !== null) {
            $sku = MasterSku::query()
                ->whereRaw('UPPER(accurate_code) = ?', [$aliasCode])
                ->orWhereRaw('UPPER(sku) = ?', [$aliasCode])
                ->first();
        }

        if ($sku === null) {
            $sku = MasterSku::query()
                ->whereRaw('UPPER(name) = ?', [$norm])
                ->orWhereRaw('UPPER(product_name) = ?', [$norm])
                ->first();
        }

        $isPackaging = $this->isPackagingItemName($name);
        $shouldBeSellable = ! $isPackaging && $approxUnitPrice > 0;
        $priceInt = max(0, (int) round($approxUnitPrice));

        if ($sku !== null) {
            $patch = [];
            if ($shouldBeSellable && ! $sku->is_sellable) {
                $patch['is_sellable'] = true;
            }
            if ($priceInt > 0 && (int) $sku->price <= 0) {
                $patch['price'] = $priceInt;
            }
            if ($patch !== []) {
                $sku->update($patch);

                return ['sku' => $sku->refresh(), 'created' => false, 'updated' => true];
            }

            return ['sku' => $sku, 'created' => false, 'updated' => false];
        }

        $code = $aliasCode ?? strtoupper(substr(preg_replace('/[^A-Za-z0-9]+/', '', $name) ?: 'ACC', 0, 16));
        if (MasterSku::query()->where('sku', $code)->exists()) {
            $code = $code.'_'.substr(md5($norm), 0, 4);
        }

        $created = MasterSku::query()->create([
            'sku' => $code,
            'accurate_code' => $aliasCode ?? $code,
            'name' => $name,
            'product_name' => $name,
            'category_name' => $shouldBeSellable ? 'Skincare' : 'Umum',
            'item_type' => 'INV',
            'unit' => 'PCS',
            'price' => $priceInt,
            'cost_price' => 0,
            'packaging_cost' => 0,
            'weight_grams' => 0,
            'stock_on_hand' => 0,
            'safety_buffer' => $shouldBeSellable ? 2 : 0,
            'is_bundle' => false,
            'is_sellable' => $shouldBeSellable,
            'is_active' => true,
        ]);

        return ['sku' => $created, 'created' => true, 'updated' => false];
    }

    private function shouldDeductForDate(MasterSku $sku, Carbon $txDate): bool
    {
        $baselineAt = InventoryMovement::query()
            ->where('master_sku_id', $sku->id)
            ->whereIn('source', ['accurate_sync', 'accurate_import'])
            ->max('created_at');

        if ($baselineAt === null) {
            return true;
        }

        return $txDate->copy()->timezone('Asia/Jakarta')->endOfDay()->gt(
            Carbon::parse((string) $baselineAt, 'UTC')->timezone('Asia/Jakarta')
        );
    }

    private function deductStockIdempotent(
        MasterSku $sku,
        int $qty,
        string $source,
        string $referenceId,
        string $note,
        InventoryService $inventory,
    ): bool {
        if ($qty <= 0) {
            return false;
        }

        return DB::transaction(function () use ($sku, $qty, $source, $referenceId, $note): bool {
            /** @var MasterSku $locked */
            $locked = MasterSku::query()->whereKey($sku->id)->lockForUpdate()->firstOrFail();

            $exists = InventoryMovement::query()
                ->where('master_sku_id', $locked->id)
                ->where('source', $source)
                ->where('reference_id', $referenceId)
                ->exists();

            if ($exists) {
                return false;
            }

            $before = $locked->stock_on_hand;
            $after = max(0, $before - $qty);
            $actualDelta = $after - $before;

            $locked->update(['stock_on_hand' => $after]);

            InventoryMovement::query()->create([
                'master_sku_id' => $locked->id,
                'delta' => $actualDelta,
                'stock_after' => $after,
                'source' => $source,
                'reference_id' => $referenceId,
                'note' => mb_substr($note, 0, 250),
                'created_at' => now(),
            ]);

            return true;
        });
    }

    private function countFakturDeductedQtyInRange(MasterSku $sku, Carbon $start, Carbon $end): int
    {
        $fakturMovements = InventoryMovement::query()
            ->where('master_sku_id', $sku->id)
            ->where('source', 'accurate_faktur')
            ->get(['reference_id', 'delta']);

        if ($fakturMovements->isEmpty()) {
            return 0;
        }

        $invoiceNos = $fakturMovements
            ->map(fn (InventoryMovement $m): string => explode(':', (string) $m->reference_id)[0])
            ->filter()
            ->unique()
            ->values()
            ->all();

        $inRangeInvoices = OmnichannelOrder::query()
            ->whereIn('external_order_id', $invoiceNos)
            ->whereBetween('ordered_at', [
                $start->copy()->startOfDay()->utc(),
                $end->copy()->endOfDay()->utc(),
            ])
            ->pluck('external_order_id')
            ->all();

        // Fallback: juga anggap faktur bulan/tahun yang cocok bila order tidak dibuat terpisah.
        $sum = 0;
        foreach ($fakturMovements as $m) {
            $invNo = explode(':', (string) $m->reference_id)[0];
            if (in_array($invNo, $inRangeInvoices, true) || $this->invoiceNumberInRange($invNo, $start, $end)) {
                $sum += abs((int) $m->delta);
            }
        }

        return $sum;
    }

    private function invoiceNumberInRange(string $invNo, Carbon $start, Carbon $end): bool
    {
        if (preg_match('/^SI\.(\d{4})\.(\d{2})\./', $invNo, $m) !== 1) {
            return false;
        }
        $ym = (int) $m[1] * 100 + (int) $m[2];
        $sYm = (int) $start->format('Ym');
        $eYm = (int) $end->format('Ym');

        return $ym >= $sYm && $ym <= $eYm;
    }

    /**
     * @param  array<string, mixed>  $invoice
     * @param  \Illuminate\Support\Collection<string, Channel>  $channelsByCode
     */
    private function findOverlappingApiOrder(array $invoice, $channelsByCode): ?OmnichannelOrder
    {
        /** @var Carbon $date */
        $date = $invoice['invoice_date'];
        $start = $date->copy()->timezone('Asia/Jakarta')->subDays(3)->startOfDay()->utc();
        $end = $date->copy()->timezone('Asia/Jakarta')->addDay()->endOfDay()->utc();

        $apiChannelIds = collect([
            ChannelCode::WebJunso->value,
            ChannelCode::TikTok->value,
            ChannelCode::Shopee->value,
        ])
            ->map(fn (string $code) => $channelsByCode->get($code)?->id)
            ->filter()
            ->values()
            ->all();

        if ($apiChannelIds === []) {
            return null;
        }

        $candidates = OmnichannelOrder::query()
            ->whereIn('channel_id', $apiChannelIds)
            ->where('external_order_id', 'not like', 'SI.%')
            ->whereBetween('ordered_at', [$start, $end])
            ->get();

        if ($candidates->isEmpty()) {
            return null;
        }

        $custLower = mb_strtolower($invoice['customer_name']);
        $custFirstToken = trim(explode('-', explode('(', $custLower)[0])[0]);

        foreach ($candidates as $order) {
            $buyerLower = mb_strtolower((string) $order->buyer_name);
            $buyerNoMask = str_replace('*', '', $buyerLower);

            if ($custFirstToken !== '' && mb_strlen($custFirstToken) >= 4 && str_contains($buyerLower, $custFirstToken)) {
                return $order;
            }

            // TikTok menyamarkan nama seperti "s***si" untuk "Sanusi" atau "I*** G***wan" untuk "Ivan".
            if (str_contains($buyerLower, '*') && $custFirstToken !== '') {
                $firstChar = mb_substr($custFirstToken, 0, 1);
                if (str_starts_with($buyerLower, $firstChar) && abs((int) $order->gross_amount - (int) round($invoice['total_amount'])) <= 30000) {
                    return $order;
                }
            }

            if ($buyerNoMask !== '' && mb_strlen($buyerNoMask) >= 4 && str_contains($custLower, $buyerNoMask)) {
                return $order;
            }
        }

        return null;
    }

    private function inferChannelFromCustomer(string $customerName): ChannelCode
    {
        $lower = mb_strtolower($customerName);
        if (str_contains($lower, 'shopee')) {
            return ChannelCode::Shopee;
        }
        if (str_contains($lower, 'tiktok')) {
            return ChannelCode::TikTok;
        }

        return ChannelCode::OfflineEvent;
    }

    private function isPackagingItemName(string $name): bool
    {
        $lower = mb_strtolower($name);

        return str_contains($lower, 'hardbox')
            || str_starts_with($lower, 'box ')
            || str_contains($lower, 'botol ')
            || str_contains($lower, 'bottle')
            || str_contains($lower, 'label ')
            || str_contains($lower, 'disposable');
    }

    private function mapExpenseCategory(string $description): string
    {
        $lower = mb_strtolower($description);

        return match (true) {
            str_contains($lower, 'tiktok') => 'ads_tiktok',
            str_contains($lower, 'shopee') => 'ads_shopee',
            str_contains($lower, 'meta') || str_contains($lower, 'instagram') || str_contains($lower, 'fb') => 'ads_meta',
            str_contains($lower, 'iklan') || str_contains($lower, 'promosi') || str_contains($lower, 'marketing') => 'marketing',
            str_contains($lower, 'kemas') || str_contains($lower, 'box') || str_contains($lower, 'packaging') => 'packaging',
            str_contains($lower, 'maklon') => 'maklon',
            str_contains($lower, 'ongkir') => 'shipping_subsidy',
            str_contains($lower, 'gaji') || str_contains($lower, 'operasional') => 'operational',
            default => 'other',
        };
    }

    /**
     * @param  list<list<string>>  $rows
     * @return array{0: Carbon, 1: Carbon}
     */
    private function extractPeriodFromReport(array $rows): array
    {
        foreach (array_slice($rows, 0, 12) as $row) {
            foreach ($row as $cell) {
                if (preg_match('/Dari\s+(\d{1,2}\s+[A-Za-z]+\s+\d{4})\s+s\/d\s+(\d{1,2}\s+[A-Za-z]+\s+\d{4})/i', $cell, $m) === 1) {
                    $s = $this->parseDate($m[1]) ?? now('Asia/Jakarta');
                    $e = $this->parseDate($m[2]) ?? $s->copy();

                    return [$s, $e];
                }
            }
        }

        $today = now('Asia/Jakarta');

        return [$today->copy()->startOfMonth(), $today];
    }

    private function parseDate(string $raw): ?Carbon
    {
        $val = trim($raw);
        if ($val === '') {
            return null;
        }

        if (is_numeric($val) && (float) $val > 20000 && (float) $val < 80000) {
            return Carbon::create(1899, 12, 30, 12, 0, 0, 'Asia/Jakarta')->addDays((int) round((float) $val));
        }

        if (preg_match('/^(\d{1,2})\s+([A-Za-z]+)\s+(\d{4})$/u', $val, $m) === 1) {
            $month = self::ID_MONTHS[mb_strtolower($m[2])] ?? null;
            if ($month !== null) {
                return Carbon::create((int) $m[3], $month, (int) $m[1], 12, 0, 0, 'Asia/Jakarta');
            }
        }

        try {
            return Carbon::parse($val, 'Asia/Jakarta');
        } catch (\Throwable) {
            return null;
        }
    }

    private function looksLikeIndonesianDate(string $val): bool
    {
        if (preg_match('/^\d{1,2}\s+[A-Za-z]{3,9}\s+\d{4}$/u', $val, $m) === 1) {
            $parts = preg_split('/\s+/', trim($val));

            return isset($parts[1]) && isset(self::ID_MONTHS[mb_strtolower($parts[1])]);
        }

        return false;
    }

    private function parseNumber(string $raw): float
    {
        $clean = trim(str_ireplace(['rp', 'idr', ' '], '', $raw));
        if ($clean === '') {
            return 0.0;
        }

        // Format Indonesia bertitik ribuan + koma desimal (mis. 1.500.000,00 atau 279.000,50)
        if (preg_match('/^-?\d{1,3}(\.\d{3})+(,\d+)?$/', $clean) === 1) {
            return (float) str_replace(',', '.', str_replace('.', '', $clean));
        }

        // Format Indonesia desimal koma tanpa titik ribuan (mis. 279000,00)
        if (preg_match('/^-?\d+(,\d{1,4})$/', $clean) === 1) {
            return (float) str_replace(',', '.', $clean);
        }

        if (preg_match('/^-?\d+(\.\d+)?$/', $clean) === 1) {
            return (float) $clean;
        }

        if (preg_match('/^-?\d{1,3}(,\d{3})+(\.\d+)?$/', $clean) === 1) {
            return (float) str_replace(',', '', $clean);
        }

        $digits = preg_replace('/[^\d\-]/', '', $clean) ?? '';

        return is_numeric($digits) ? (float) $digits : 0.0;
    }

    /**
     * @param  list<string>  $row
     */
    private function nextNonEmptyInRow(array $row, int $afterIdx): string
    {
        for ($i = $afterIdx + 1, $n = count($row); $i < $n; $i++) {
            $v = trim((string) ($row[$i] ?? ''));
            if ($v !== '' && $v !== ':') {
                return $v;
            }
        }

        return '';
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function flattenRowsText(array $rows): string
    {
        $parts = [];
        foreach ($rows as $row) {
            $line = trim(implode(' ', array_filter($row, fn (string $c): bool => trim($c) !== '')));
            if ($line !== '') {
                $parts[] = $line;
            }
        }

        return implode("\n", $parts);
    }
}
