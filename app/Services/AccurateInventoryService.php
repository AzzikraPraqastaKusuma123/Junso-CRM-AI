<?php

namespace App\Services;

use App\Models\InventoryMovement;
use App\Models\MasterSku;
use App\Support\SpreadsheetReader;
use App\Support\XlsxWriter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Konverter & sinkronisasi katalog Barang & Jasa format Accurate Online (daftar-barang.xlsx).
 */
class AccurateInventoryService
{
    /** @var list<string> */
    public const ACCURATE_HEADERS = [
        'No.',
        'Kategori Barang',
        'Kode Barang',
        'Nama Barang',
        'Jenis Barang',
        'Satuan',
        'Satuan #2',
        'Rasio Satuan #2',
        'Satuan #3',
        'Rasio Satuan #3',
        'Def. Hrg. Jual Satuan #1',
        'Kts (Semua Gdng)',
        'Stok dapat dijual',
        'Barang Terkirim',
        'Pembelian Belum Tertagih',
        'Penjualan',
        'Diskon Penjualan',
        'Retur Penjualan',
        'Retur Pembelian',
        'Menerapkan Harga / Diskon Grosir',
        'Karakter 1',
        'Karakter 2',
        'Tanggal 1',
        'Tanggal 2',
        'Non Aktif',
        'Dapat mengubah kuantitas rincian',
        'Harga dari rincian grup',
        'Bundling',
        'Default Satuan Jual',
        'SKU_CRM_Junso',
    ];

    public function exportCsvResponse(): BinaryFileResponse
    {
        $filename = 'accurate-barang-jasa-junso-'.now('Asia/Jakarta')->format('Ymd-His').'.xlsx';

        $sheet = (new XlsxWriter('Barang dan Jasa'))->header(self::ACCURATE_HEADERS);

        $skus = MasterSku::query()
            ->with('bundleItems.component')
            ->orderByRaw('CASE WHEN is_sellable = 1 THEN 0 ELSE 1 END')
            ->orderBy('name')
            ->get();

        $no = 1;
        foreach ($skus as $sku) {
            $effective = $sku->effectiveStock();
            $available = max(0, $effective - $sku->safety_buffer);
            $accounts = $sku->resolvedAccountingCodes();

            $sheet->row([
                $no++,
                $sku->category_name ?: ($sku->is_bundle ? 'Bundling Package' : ($sku->is_sellable ? 'Skincare' : 'Umum')),
                $sku->resolvedAccurateCode(),
                $sku->name,
                $sku->item_type ?: 'INV',
                $sku->unit ?: ($sku->is_bundle ? 'Paket' : 'PCS'),
                '',
                '',
                '',
                '',
                $sku->price,
                $effective,
                $sku->is_sellable ? $available : $effective,
                $accounts['barang_terkirim'],
                $accounts['pembelian_belum_tertagih'],
                $accounts['penjualan'],
                $accounts['diskon_penjualan'],
                $accounts['retur_penjualan'],
                $accounts['retur_pembelian'],
                'TIDAK',
                '',
                '',
                '',
                '',
                $sku->is_active ? 'TIDAK' : 'YA',
                'TIDAK',
                'TIDAK',
                $sku->is_bundle ? 'YA' : 'TIDAK',
                $sku->unit ?: ($sku->is_bundle ? 'Paket' : 'PCS'),
                $sku->sku,
            ]);
        }

        return $sheet->download($filename);
    }

    /**
     * Impor file ekspor Accurate Online: otomatis mendeteksi Katalog Barang & Jasa,
     * Faktur Penjualan (multi-sheet), Penjualan Pelanggan per Barang, maupun Histori Bank.
     *
     * @return array<string, mixed>
     */
    public function importCsv(
        UploadedFile $file,
        InventoryService $inventory,
        CrmSettingsService $settings,
        ?AccurateReportImportService $reports = null,
        ?OmnichannelSyncService $sync = null,
        ?int $userId = null,
    ): array {
        $sheets = SpreadsheetReader::xlsxSheets($file);
        if ($sheets !== []) {
            $reports ??= app(AccurateReportImportService::class);
            $type = $reports->detectReportTypeFromSheets($sheets);
            if ($type !== 'catalog') {
                return $reports->importFromSheets(
                    type: $type,
                    sheets: $sheets,
                    inventory: $inventory,
                    settings: $settings,
                    sync: $sync ?? app(OmnichannelSyncService::class),
                    userId: $userId,
                );
            }
            $lines = $sheets[0]['rows'] ?? [];
        } else {
            $lines = SpreadsheetReader::rows($file);
        }

        if (count($lines) < 2) {
            return [
                'report_type' => 'catalog',
                'imported' => 0,
                'created' => 0,
                'updated' => 0,
                'skipped_duplicates' => 0,
                'summary_message' => 'File tidak berisi baris data yang dapat diimpor.',
            ];
        }

        $headerRow = $lines[0];
        $colIndex = [];
        foreach ($headerRow as $idx => $colName) {
            $norm = $this->normalizeHeader((string) $colName);
            if ($norm !== '') {
                $colIndex[$norm] = $idx;
            }
        }

        $seenCodes = [];
        $created = 0;
        $updated = 0;
        $skippedDuplicates = 0;
        $touchedSellable = [];

        DB::transaction(function () use (
            $lines,
            $colIndex,
            &$seenCodes,
            &$created,
            &$updated,
            &$skippedDuplicates,
            &$touchedSellable,
        ): void {
            for ($i = 1, $total = count($lines); $i < $total; $i++) {
                $row = $lines[$i];
                $kode = trim($this->pick($row, $colIndex, ['kode_barang', 'kode', 'sku']));
                $nama = trim($this->pick($row, $colIndex, ['nama_barang', 'nama', 'name']));

                if ($kode === '' || $nama === '') {
                    continue;
                }

                $codeKey = strtoupper($kode);
                if (isset($seenCodes[$codeKey])) {
                    $skippedDuplicates++;

                    continue;
                }
                $seenCodes[$codeKey] = true;

                $crmHint = trim($this->pick($row, $colIndex, ['sku_crm_junso', 'sku_crm']));
                $kategori = trim($this->pick($row, $colIndex, ['kategori_barang', 'kategori', 'category_name']));
                $jenis = strtoupper(trim($this->pick($row, $colIndex, ['jenis_barang', 'jenis']) ?: 'INV'));
                $satuan = trim($this->pick($row, $colIndex, ['satuan', 'default_satuan_jual', 'unit']) ?: 'PCS');

                $rawPrice = $this->pick($row, $colIndex, ['def_hrg_jual_satuan_1', 'harga_jual', 'price']);
                $rawQty = $this->pick($row, $colIndex, ['kts_semua_gdng', 'stok_dapat_dijual', 'stok', 'stock_on_hand']);
                $nonAktif = strtoupper(trim($this->pick($row, $colIndex, ['non_aktif'])));
                $bundlingFlag = strtoupper(trim($this->pick($row, $colIndex, ['bundling'])));

                $parsedPrice = $this->parseIntAmount($rawPrice);
                $parsedQty = $this->parseIntAmount($rawQty);

                $accounts = [
                    'barang_terkirim' => $this->pick($row, $colIndex, ['barang_terkirim']) ?: '110402',
                    'pembelian_belum_tertagih' => $this->pick($row, $colIndex, ['pembelian_belum_tertagih']) ?: '210203',
                    'penjualan' => $this->pick($row, $colIndex, ['penjualan']) ?: '400001',
                    'diskon_penjualan' => $this->pick($row, $colIndex, ['diskon_penjualan']) ?: '400004',
                    'retur_penjualan' => $this->pick($row, $colIndex, ['retur_penjualan']) ?: '400003',
                    'retur_pembelian' => $this->pick($row, $colIndex, ['retur_pembelian']) ?: '110401',
                ];

                $existing = MasterSku::query()
                    ->whereRaw('UPPER(accurate_code) = ?', [$codeKey])
                    ->orWhereRaw('UPPER(sku) = ?', [$crmHint !== '' ? strtoupper($crmHint) : $codeKey])
                    ->orWhereRaw('UPPER(sku) = ?', [$codeKey])
                    ->first();

                $isActive = $nonAktif !== 'YA' && $nonAktif !== 'TRUE' && $nonAktif !== '1';
                $isBundleRow = $bundlingFlag === 'YA';
                $isSellableDefault = strcasecmp($kategori, 'Umum') !== 0;

                if ($existing !== null) {
                    $beforeStock = $existing->stock_on_hand;
                    $patch = [
                        'accurate_code' => $kode,
                        'item_type' => $jenis,
                        'unit' => $satuan,
                        'category_name' => $kategori !== '' ? $kategori : $existing->category_name,
                        'is_active' => $isActive,
                        'accounting_codes' => $accounts,
                    ];

                    if ($parsedPrice !== null && $parsedPrice > 0) {
                        $patch['price'] = $parsedPrice;
                    }
                    if ($isBundleRow) {
                        $patch['is_bundle'] = true;
                    }
                    if ($parsedQty !== null && ! $existing->is_bundle) {
                        $patch['stock_on_hand'] = max(0, $parsedQty);
                    }

                    $existing->update($patch);

                    if ($parsedQty !== null && ! $existing->is_bundle && max(0, $parsedQty) !== $beforeStock) {
                        InventoryMovement::query()->create([
                            'master_sku_id' => $existing->id,
                            'delta' => max(0, $parsedQty) - $beforeStock,
                            'stock_after' => max(0, $parsedQty),
                            'source' => 'accurate_import',
                            'reference_id' => $kode,
                            'note' => "Impor CSV Accurate ({$kode})",
                            'created_at' => now(),
                        ]);
                    }

                    if ($existing->is_sellable) {
                        $touchedSellable[] = $existing->id;
                    }
                    $updated++;
                } else {
                    $skuCode = $crmHint !== '' ? strtoupper($crmHint) : $kode;
                    if (MasterSku::query()->where('sku', $skuCode)->exists()) {
                        $skuCode = $kode;
                    }

                    $newStock = max(0, $parsedQty ?? 0);
                    $createdSku = MasterSku::query()->create([
                        'sku' => $skuCode,
                        'accurate_code' => $kode,
                        'name' => $nama,
                        'product_name' => $nama,
                        'category_name' => $kategori !== '' ? $kategori : ($isSellableDefault ? 'Skincare' : 'Umum'),
                        'item_type' => $jenis,
                        'unit' => $satuan,
                        'price' => max(0, $parsedPrice ?? 0),
                        'cost_price' => 0,
                        'packaging_cost' => 0,
                        'weight_grams' => 0,
                        'stock_on_hand' => $isBundleRow ? 0 : $newStock,
                        'safety_buffer' => $isSellableDefault ? 2 : 10,
                        'is_bundle' => $isBundleRow,
                        'is_sellable' => $isSellableDefault && ($parsedPrice === null || $parsedPrice > 0),
                        'is_active' => $isActive,
                        'accounting_codes' => $accounts,
                    ]);

                    if (! $isBundleRow && $newStock > 0) {
                        InventoryMovement::query()->create([
                            'master_sku_id' => $createdSku->id,
                            'delta' => $newStock,
                            'stock_after' => $newStock,
                            'source' => 'accurate_import',
                            'reference_id' => $kode,
                            'note' => "Impor barang baru dari CSV Accurate ({$kode})",
                            'created_at' => now(),
                        ]);
                    }

                    if ($createdSku->is_sellable) {
                        $touchedSellable[] = $createdSku->id;
                    }
                    $created++;
                }
            }
        });

        if ($settings->get('auto_sync_stock') && $touchedSellable !== []) {
            foreach (MasterSku::query()->whereIn('id', array_unique($touchedSellable))->get() as $skuModel) {
                $inventory->pushSkuAndParentBundles($skuModel);
            }
        }

        return [
            'report_type' => 'catalog',
            'imported' => $created + $updated,
            'created' => $created,
            'updated' => $updated,
            'skipped_duplicates' => $skippedDuplicates,
            'summary_message' => "Impor Accurate selesai: {$updated} diperbarui, {$created} item baru, {$skippedDuplicates} baris duplikat dilewati.",
        ];
    }

    /**
     * Sinkronisasi katalog dasar dari 5 screenshot Accurate Online (Pt Prima Indah Esthera) secara idempoten.
     *
     * @return array{updated: int, created: int}
     */
    public function syncScreenshotBaseline(): array
    {
        $defaultAccounts = [
            'barang_terkirim' => '110402',
            'pembelian_belum_tertagih' => '210203',
            'penjualan' => '400001',
            'diskon_penjualan' => '400004',
            'retur_penjualan' => '400003',
            'retur_pembelian' => '110401',
        ];

        // Mempertahankan sku web yang sudah terhubung (JUNSOAC, junsoda, Junso CP) sambil mengisi accurate_code resmi Accurate.
        $existingLinks = [
            'JUNSOAC' => ['accurate_code' => '100037', 'category' => 'Bundling Package', 'unit' => 'Paket', 'price' => 799000, 'stock' => null, 'sellable' => true],
            'JUNSO CP' => ['accurate_code' => '100038', 'category' => 'Bundling Package', 'unit' => 'Paket', 'price' => 1399000, 'stock' => null, 'sellable' => true],
            'JUNSODA' => ['accurate_code' => '100036', 'category' => 'Bundling Package', 'unit' => 'Paket', 'price' => 599000, 'stock' => null, 'sellable' => true],
            'JUNSOAS' => ['accurate_code' => 'JUNSOAS', 'category' => 'Skincare', 'unit' => 'PCS', 'price' => 249000, 'stock' => 232, 'sellable' => true],
            'JUNSOFW' => ['accurate_code' => 'JUNSOFW', 'category' => 'Skincare', 'unit' => 'PCS', 'price' => 279000, 'stock' => 945, 'sellable' => true],
            'JUNSOHC' => ['accurate_code' => 'JUNSOHC', 'category' => 'Skincare', 'unit' => 'PCS', 'price' => 289000, 'stock' => 226, 'sellable' => true],
            'JUNSOSS' => ['accurate_code' => 'JUNSOSS', 'category' => 'Skincare', 'unit' => 'PCS', 'price' => 389000, 'stock' => 233, 'sellable' => true],
            'JUNSOTS' => ['accurate_code' => 'JUNSOTS', 'category' => 'Skincare', 'unit' => 'PCS', 'price' => 398000, 'stock' => null, 'sellable' => true],
        ];

        $additionalItems = [
            ['sku' => '100023', 'name' => 'Botol Airless Pump 30ml Silver', 'category' => 'Umum', 'unit' => 'PCS', 'price' => 0, 'stock' => 927, 'buffer' => 50, 'sellable' => false],
            ['sku' => '100024', 'name' => 'Botol Airless Spray 50ml', 'category' => 'Umum', 'unit' => 'PCS', 'price' => 0, 'stock' => 938, 'buffer' => 50, 'sellable' => false],
            ['sku' => '100022', 'name' => 'Box Acne Calming Toner Serum', 'category' => 'Umum', 'unit' => 'PCS', 'price' => 0, 'stock' => 7, 'buffer' => 20, 'sellable' => false],
            ['sku' => '100020', 'name' => 'Box Acne Spot Treatment', 'category' => 'Umum', 'unit' => 'PCS', 'price' => 0, 'stock' => 0, 'buffer' => 20, 'sellable' => false],
            ['sku' => '100021', 'name' => 'Box Sun Shield Spray', 'category' => 'Umum', 'unit' => 'PCS', 'price' => 0, 'stock' => 535, 'buffer' => 50, 'sellable' => false],
            ['sku' => '100025', 'name' => 'Disposable Face Towel', 'category' => 'Umum', 'unit' => 'PCS', 'price' => 0, 'stock' => 0, 'buffer' => 10, 'sellable' => false],
            ['sku' => '100039', 'name' => 'Hardbox', 'category' => 'Umum', 'unit' => 'PCS', 'price' => 0, 'stock' => 50, 'buffer' => 10, 'sellable' => false],
            ['sku' => '100035', 'name' => 'Parfum', 'category' => 'Umum', 'unit' => 'PCS', 'price' => 0, 'stock' => 0, 'buffer' => 0, 'sellable' => false],
            ['sku' => '100033', 'name' => 'JUNSO ACNE SPOT TREATMENT 2', 'category' => 'Skincare', 'unit' => 'PCS', 'price' => 0, 'stock' => 300, 'buffer' => 10, 'sellable' => false],
            ['sku' => 'JUNSOSS2', 'name' => 'JUNSO SUN SCREEN SPRAY 2', 'category' => 'Skincare', 'unit' => 'PCS', 'price' => 389000, 'stock' => 274, 'buffer' => 10, 'sellable' => true],
            ['sku' => 'JUNSOTS2', 'name' => 'JUNSO TONER SERUM 2', 'category' => 'Skincare', 'unit' => 'PCS', 'price' => 398000, 'stock' => 0, 'buffer' => 0, 'sellable' => true],
            ['sku' => '100026', 'name' => 'Label Sunscreen', 'category' => 'Umum', 'unit' => 'PCS', 'price' => 0, 'stock' => 0, 'buffer' => 0, 'sellable' => false],
            ['sku' => '100027', 'name' => 'Label Toner Serum', 'category' => 'Umum', 'unit' => 'PCS', 'price' => 0, 'stock' => 0, 'buffer' => 0, 'sellable' => false],
            ['sku' => '100032', 'name' => 'Label acne spot', 'category' => 'Umum', 'unit' => 'PCS', 'price' => 0, 'stock' => 0, 'buffer' => 0, 'sellable' => false],
        ];

        $updated = 0;
        $created = 0;

        DB::transaction(function () use ($existingLinks, $additionalItems, $defaultAccounts, &$updated, &$created): void {
            foreach (MasterSku::query()->get() as $skuModel) {
                $key = strtoupper($skuModel->sku);
                if (! isset($existingLinks[$key])) {
                    continue;
                }

                $meta = $existingLinks[$key];
                $beforeStock = $skuModel->stock_on_hand;
                $patch = [
                    'accurate_code' => $meta['accurate_code'],
                    'category_name' => $meta['category'],
                    'item_type' => 'INV',
                    'unit' => $meta['unit'],
                    'is_sellable' => $meta['sellable'],
                    'accounting_codes' => $defaultAccounts,
                ];

                if ($meta['stock'] !== null && ! $skuModel->is_bundle && $beforeStock !== $meta['stock']) {
                    $patch['stock_on_hand'] = $meta['stock'];
                    InventoryMovement::query()->create([
                        'master_sku_id' => $skuModel->id,
                        'delta' => $meta['stock'] - $beforeStock,
                        'stock_after' => $meta['stock'],
                        'source' => 'accurate_sync',
                        'reference_id' => $meta['accurate_code'],
                        'note' => "Penyelarasan stok fisik Accurate ({$meta['accurate_code']})",
                        'created_at' => now(),
                    ]);
                }

                $skuModel->update($patch);
                $updated++;
            }

            foreach ($additionalItems as $item) {
                $existing = MasterSku::query()
                    ->whereRaw('UPPER(sku) = ?', [strtoupper($item['sku'])])
                    ->orWhereRaw('UPPER(accurate_code) = ?', [strtoupper($item['sku'])])
                    ->first();

                if ($existing !== null) {
                    $existing->update([
                        'accurate_code' => $item['sku'],
                        'category_name' => $item['category'],
                        'item_type' => 'INV',
                        'unit' => $item['unit'],
                        'is_sellable' => $item['sellable'],
                        'accounting_codes' => $defaultAccounts,
                    ]);
                    $updated++;
                } else {
                    $createdSku = MasterSku::query()->create([
                        'sku' => $item['sku'],
                        'accurate_code' => $item['sku'],
                        'name' => $item['name'],
                        'product_name' => $item['name'],
                        'category_name' => $item['category'],
                        'item_type' => 'INV',
                        'unit' => $item['unit'],
                        'price' => $item['price'],
                        'cost_price' => 0,
                        'packaging_cost' => 0,
                        'weight_grams' => 0,
                        'stock_on_hand' => $item['stock'],
                        'safety_buffer' => $item['buffer'],
                        'is_bundle' => false,
                        'is_sellable' => $item['sellable'],
                        'is_active' => true,
                        'accounting_codes' => $defaultAccounts,
                    ]);

                    if ($item['stock'] > 0) {
                        InventoryMovement::query()->create([
                            'master_sku_id' => $createdSku->id,
                            'delta' => $item['stock'],
                            'stock_after' => $item['stock'],
                            'source' => 'accurate_sync',
                            'reference_id' => $item['sku'],
                            'note' => "Sinkron awal katalog Accurate ({$item['sku']})",
                            'created_at' => now(),
                        ]);
                    }
                    $created++;
                }
            }
        });

        return ['updated' => $updated, 'created' => $created];
    }

    private function normalizeHeader(string $header): string
    {
        $clean = strtolower(trim($header));
        $clean = preg_replace('/[^a-z0-9]+/', '_', $clean) ?? $clean;

        return trim($clean, '_');
    }

    /**
     * @param  array<int, string|null>  $row
     * @param  array<string, int>  $colIndex
     * @param  list<string>  $candidates
     */
    private function pick(array $row, array $colIndex, array $candidates): string
    {
        foreach ($candidates as $key) {
            if (isset($colIndex[$key])) {
                return (string) ($row[$colIndex[$key]] ?? '');
            }
        }

        return '';
    }

    private function parseIntAmount(string $raw): ?int
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        // Tangani format angka Indonesia (1.399.000,00 / 799.000 / 279000,00) vs format US (1,399,000.00)
        $clean = str_ireplace(['rp', 'idr', ' '], '', $trimmed);
        if (preg_match('/^-?\d{1,3}(\.\d{3})+(,\d+)?$/', $clean) === 1) {
            return (int) round((float) str_replace(',', '.', str_replace('.', '', $clean)));
        }
        if (preg_match('/^-?\d+(,\d{1,4})$/', $clean) === 1) {
            return (int) round((float) str_replace(',', '.', $clean));
        }
        if (preg_match('/^-?\d{1,3}(,\d{3})+(\.\d+)?$/', $clean) === 1) {
            return (int) round((float) str_replace(',', '', $clean));
        }
        if (preg_match('/^-?\d+(\.\d+)?$/', $clean) === 1) {
            return (int) round((float) $clean);
        }

        $clean = preg_replace('/[^\d\-]/', '', $clean) ?? '';

        return $clean !== '' && is_numeric($clean) ? (int) $clean : null;
    }
}
