<?php

namespace App\Services;

use App\Models\MasterSku;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\SpreadsheetReader;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Mengimpor laporan Accurate "Kuantitas Barang per Gudang" maupun template
 * multi-gudang CRM ke stok fisik per gudang (Junso Lt.2..Lt.5, Gudang Online Shop,
 * Gudang Acara) TANPA menyentuh stok atau data e-commerce (Website, TikTok, Shopee).
 */
class WarehouseAccurateImportService
{
    /** @var array<string, string> */
    private const ACCURATE_NAME_ALIASES = [
        'junso facewash' => 'JUNSOFW',
        'junso hair cream' => 'JUNSOHC',
        'junso acne spot treatment' => 'JUNSOAS',
        'junso sun screen spray' => 'JUNSOSS',
        'junso sunscreen spray' => 'JUNSOSS',
        'junso toner serum' => 'JUNSOTS',
    ];

    public function __construct(private readonly WarehouseService $warehouses) {}

    /**
     * @param  list<array{name: string, rows: list<list<string>>}>  $sheets
     */
    public function looksLikeWarehouseReport(array $sheets): bool
    {
        $rows = $sheets[0]['rows'] ?? [];
        $head = mb_strtolower($this->flattenText(array_slice($rows, 0, 15)));

        if (str_contains($head, 'kuantitas barang per gudang') || str_contains($head, 'nilai persediaan')) {
            return true;
        }

        if (str_contains($head, 'nama barang') && (
            str_contains($head, 'junso lt')
            || str_contains($head, 'gudang pusat')
            || str_contains($head, 'gudang online shop')
            || str_contains($head, 'gudang acara')
            || str_contains($head, 'total nama gudang')
            || str_contains($head, 'saldo akhir')
        )) {
            return true;
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function importFile(UploadedFile|string $file, ?User $actor = null, ?int $targetWarehouseId = null): array
    {
        $sheets = [];
        if ($file instanceof UploadedFile) {
            $sheets = SpreadsheetReader::xlsxSheets($file);
            if ($sheets === []) {
                $rows = SpreadsheetReader::rows($file);
                if ($rows !== []) {
                    $sheets = [['name' => 'Data', 'rows' => $rows]];
                }
            }
        } elseif (is_file($file)) {
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            if ($ext === 'xlsx') {
                $sheets = SpreadsheetReader::xlsxSheets($file);
            } else {
                $rows = SpreadsheetReader::csvRows((string) file_get_contents($file));
                if ($rows !== []) {
                    $sheets = [['name' => 'Data', 'rows' => $rows]];
                }
            }
        }

        return $this->importFromSheets($sheets, $actor, $targetWarehouseId);
    }

    /**
     * @param  list<array{name: string, rows: list<list<string>>}>  $sheets
     * @return array<string, mixed>
     */
    public function importFromSheets(array $sheets, ?User $actor = null, ?int $targetWarehouseId = null): array
    {
        $rows = $sheets[0]['rows'] ?? [];
        $parsed = $this->parseRows($rows, $targetWarehouseId);
        $source = ($parsed['is_opening'] ?? false) ? WarehouseService::SOURCE_OPENING : WarehouseService::SOURCE_IMPORT;
        if ($parsed['items'] === []) {
            return [
                'report_type' => 'kuantitas_per_gudang',
                'items_processed' => 0,
                'skus_created' => 0,
                'warehouses_updated' => 0,
                'cells_changed' => 0,
                'costs_updated' => 0,
                'summary_message' => 'Tidak ada baris barang dan gudang yang dikenali pada file Excel tersebut.',
            ];
        }

        $canUpdateCost = $actor?->canViewFinancialReports() ?? false;
        $skusCreated = 0;
        /** @var array<string, Warehouse> $warehouseCache */
        $warehouseCache = [];
        /** @var array<int, list<array{master_sku_id: int, qty: int, total_cost?: float|int|null}>> $batchesByWarehouse */
        $batchesByWarehouse = [];
        $costsUpdated = 0;

        foreach ($parsed['items'] as $item) {
            [$sku, $created] = $this->resolveOrCreateSku($item);
            if ($created) {
                $skusCreated++;
            }

            $totalQty = 0;
            $firstPositiveWhId = null;

            foreach ($item['warehouses'] as $label => $whData) {
                $wh = $warehouseCache[$label] ??= $this->resolveWarehouse($label);
                $qty = max(0, (int) round((float) ($whData['qty'] ?? 0)));
                $totalQty += $qty;
                if ($qty > 0 && $firstPositiveWhId === null) {
                    $firstPositiveWhId = $wh->id;
                }

                $batchesByWarehouse[$wh->id][] = [
                    'master_sku_id' => $sku->id,
                    'qty' => $qty,
                    'total_cost' => null,
                ];
            }

            if ($canUpdateCost && $totalQty > 0) {
                $hpp = null;
                if (($item['total_cost'] ?? 0.0) > 0) {
                    $hpp = (int) round(((float) $item['total_cost']) / $totalQty);
                } elseif (($item['hpp'] ?? 0.0) > 0) {
                    $hpp = (int) round((float) $item['hpp']);
                }

                if ($hpp !== null && $hpp !== (int) $sku->cost_price) {
                    $sku->update(['cost_price' => $hpp]);
                    $costsUpdated++;
                }
            }
        }

        $cellsChanged = 0;
        $warehousesUpdated = 0;
        $userForLog = $actor ?? User::query()->orderBy('id')->first() ?? new User(['name' => 'Sistem']);

        foreach ($batchesByWarehouse as $whId => $items) {
            /** @var Warehouse|null $warehouse */
            $warehouse = collect($warehouseCache)->firstWhere('id', $whId);
            if ($warehouse === null) {
                continue;
            }
            $changed = $this->warehouses->setCounts(
                warehouse: $warehouse,
                items: $items,
                user: $userForLog,
                note: ($parsed['is_opening'] ?? false)
                    ? 'Impor laporan Nilai Persediaan Accurate'
                    : 'Impor laporan Kuantitas Barang per Gudang',
                allowCostUpdate: false,
                source: $source,
            );
            if ($changed > 0) {
                $warehousesUpdated++;
                $cellsChanged += $changed;
            }
        }

        $itemCount = count($parsed['items']);
        $msg = "Impor Gudang selesai: {$itemCount} barang diproses ({$skusCreated} barang baru), {$cellsChanged} catatan stok di {$warehousesUpdated} gudang diperbarui.";
        if ($canUpdateCost && $costsUpdated > 0) {
            $msg .= " {$costsUpdated} HPP diperbarui.";
        }
        $msg .= ' Stok Website, TikTok Shop, dan Shopee tidak diubah.';

        return [
            'report_type' => 'kuantitas_per_gudang',
            'items_processed' => $itemCount,
            'skus_created' => $skusCreated,
            'warehouses_updated' => $warehousesUpdated,
            'cells_changed' => $cellsChanged,
            'costs_updated' => $costsUpdated,
            'summary_message' => $msg,
        ];
    }

    /**
     * @param  list<list<string>>  $rows
     * @return array{is_opening?: bool, items: list<array<string, mixed>>}
     */
    private function parseRows(array $rows, ?int $targetWarehouseId = null): array
    {
        $headerIdx = null;
        $nameCol = 0;
        foreach ($rows as $idx => $row) {
            foreach ($row as $col => $cell) {
                $norm = $this->norm((string) $cell);
                if ($norm === 'nama barang' || $norm === 'nama item' || $norm === 'product name') {
                    $headerIdx = $idx;
                    $nameCol = $col;

                    break 2;
                }
            }
        }

        if ($headerIdx === null) {
            return ['items' => []];
        }

        $header = $rows[$headerIdx];
        $headerBlob = mb_strtolower($this->flattenText([$header]));
        $subHeader = $rows[$headerIdx + 1] ?? [];
        $subBlob = mb_strtolower($this->flattenText([$subHeader]));

        if (str_contains($headerBlob, 'saldo awal') || str_contains($headerBlob, 'saldo akhir')) {
            return $this->parseNilaiPersediaanLayout($rows, $headerIdx, $nameCol, $header, $subHeader, $targetWarehouseId);
        }

        $isPaired = str_contains($subBlob, 'kuantitas') || str_contains($subBlob, 'total biaya');

        if ($isPaired) {
            return $this->parsePairedAccurateLayout($rows, $headerIdx, $nameCol, $header, $subHeader);
        }

        return $this->parseFlatLayout($rows, $headerIdx, $nameCol, $header);
    }

    /**
     * Format ekspor Accurate resmi: "Nilai Persediaan" (Kode Barang, Saldo Awal, Masuk, Keluar, Saldo Akhir).
     *
     * @param  list<list<string>>  $rows
     * @param  list<string>  $header
     * @param  list<string>  $subHeader
     * @return array{is_opening: bool, items: list<array<string, mixed>>}
     */
    private function parseNilaiPersediaanLayout(array $rows, int $headerIdx, int $nameCol, array $header, array $subHeader, ?int $targetWarehouseId): array
    {
        $codeCol = null;
        $awalQtyCol = null;
        $awalValCol = null;
        $akhirQtyCol = null;
        $akhirValCol = null;
        $subBlob = mb_strtolower($this->flattenText([$subHeader]));
        $hasPairedSub = str_contains($subBlob, 'kuantitas') || str_contains($subBlob, 'nilai');

        $colCount = max(count($header), count($subHeader));
        for ($c = 0; $c < $colCount; $c++) {
            $h = $this->norm((string) ($header[$c] ?? ''));
            if (in_array($h, ['kode barang', 'kode', 'sku'], true)) {
                $codeCol = $c;
            } elseif (str_contains($h, 'saldo awal')) {
                if ($hasPairedSub) {
                    $awalQtyCol = $c;
                    $awalValCol = $c + 1;
                } else {
                    $awalQtyCol = $c;
                }
            } elseif (str_contains($h, 'saldo akhir')) {
                if ($hasPairedSub) {
                    $akhirQtyCol = $c;
                    $akhirValCol = $c + 1;
                } else {
                    $akhirQtyCol = $c;
                }
            } elseif ($h === 'saldo awal nilai' || $h === 'nilai awal') {
                $awalValCol = $c;
            } elseif ($h === 'saldo akhir nilai' || $h === 'nilai akhir') {
                $akhirValCol = $c;
            }
        }

        $targetWh = $targetWarehouseId !== null && $targetWarehouseId > 0
            ? Warehouse::query()->find($targetWarehouseId)
            : Warehouse::query()->where('code', Warehouse::PUSAT)->first();
        $whLabel = $targetWh?->name ?? 'Gudang Pusat / Kemasan';

        $items = [];
        $startRow = $hasPairedSub ? $headerIdx + 2 : $headerIdx + 1;
        for ($r = $startRow, $total = count($rows); $r < $total; $r++) {
            $row = $rows[$r];
            $name = trim((string) ($row[$nameCol] ?? ''));
            if ($name === '') {
                continue;
            }
            $normName = $this->norm($name);
            if ($normName === 'total nama barang' || $normName === 'total' || str_starts_with($normName, 'grand total')) {
                break;
            }

            $qtyAkhir = $akhirQtyCol !== null ? (int) round($this->parseIndonesianNumber((string) ($row[$akhirQtyCol] ?? '0'))) : 0;
            $valAkhir = $akhirValCol !== null ? $this->parseIndonesianNumber((string) ($row[$akhirValCol] ?? '0')) : 0.0;
            if ($qtyAkhir === 0 && $awalQtyCol !== null) {
                $qtyAwal = (int) round($this->parseIndonesianNumber((string) ($row[$awalQtyCol] ?? '0')));
                $valAwal = $awalValCol !== null ? $this->parseIndonesianNumber((string) ($row[$awalValCol] ?? '0')) : 0.0;
                if ($qtyAwal > 0 && $akhirQtyCol === null) {
                    $qtyAkhir = $qtyAwal;
                    $valAkhir = $valAwal;
                }
            }

            $items[] = [
                'code' => $codeCol !== null ? trim((string) ($row[$codeCol] ?? '')) : '',
                'name' => $name,
                'category' => null,
                'unit' => null,
                'is_sellable' => null,
                'warehouses' => [
                    $whLabel => ['qty' => max(0, $qtyAkhir), 'cost' => $valAkhir],
                ],
                'total_cost' => $valAkhir,
                'hpp' => 0.0,
            ];
        }

        return ['is_opening' => true, 'items' => $items];
    }

    /**
     * Format ekspor Accurate resmi: 2 kolom per gudang (Kuantitas | Total Biaya) + Total Nama Gudang.
     *
     * @param  list<list<string>>  $rows
     * @param  list<string>  $header
     * @param  list<string>  $subHeader
     * @return array{items: list<array<string, mixed>>}
     */
    private function parsePairedAccurateLayout(array $rows, int $headerIdx, int $nameCol, array $header, array $subHeader): array
    {
        $whBlocks = [];
        $totalCostCols = [];
        $colCount = max(count($header), count($subHeader));

        for ($c = $nameCol + 1; $c < $colCount; $c++) {
            $label = trim((string) ($header[$c] ?? ''));
            if ($label === '') {
                continue;
            }

            $normLabel = $this->norm($label);
            $subA = $this->norm((string) ($subHeader[$c] ?? ''));
            $subB = $this->norm((string) ($subHeader[$c + 1] ?? ''));

            if (str_contains($normLabel, 'total nama gudang') || $normLabel === 'total') {
                if ($subB === 'total biaya' || $subB === 'biaya' || $subB === 'nilai') {
                    $totalCostCols[] = $c + 1;
                } elseif ($subA === 'total biaya' || $subA === 'biaya') {
                    $totalCostCols[] = $c;
                }

                continue;
            }

            $qtyCol = ($subA === '' || str_contains($subA, 'kuantitas') || str_contains($subA, 'qty')) ? $c : null;
            $costCol = str_contains($subB, 'biaya') || str_contains($subB, 'nilai') ? $c + 1 : null;

            if ($qtyCol !== null) {
                $whBlocks[] = ['label' => $label, 'qty_col' => $qtyCol, 'cost_col' => $costCol];
            }
        }

        if ($whBlocks === []) {
            return ['items' => []];
        }

        $items = [];
        for ($r = $headerIdx + 2, $total = count($rows); $r < $total; $r++) {
            $row = $rows[$r];
            $name = trim((string) ($row[$nameCol] ?? ''));
            if ($name === '') {
                continue;
            }

            $normName = $this->norm($name);
            if ($normName === 'total nama gudang' || $normName === 'total' || str_starts_with($normName, 'grand total')) {
                break;
            }

            $warehouses = [];
            $sumWhCost = 0.0;
            foreach ($whBlocks as $b) {
                $q = $this->parseIndonesianNumber((string) ($row[$b['qty_col']] ?? '0'));
                $c = $b['cost_col'] !== null ? $this->parseIndonesianNumber((string) ($row[$b['cost_col']] ?? '0')) : 0.0;
                $sumWhCost += $c;
                $warehouses[$b['label']] = ['qty' => max(0, (int) round($q)), 'cost' => $c];
            }

            $rowTotalCost = 0.0;
            foreach ($totalCostCols as $tc) {
                $rowTotalCost = max($rowTotalCost, $this->parseIndonesianNumber((string) ($row[$tc] ?? '0')));
            }
            if ($rowTotalCost <= 0.0) {
                $rowTotalCost = $sumWhCost;
            }

            $items[] = [
                'code' => '',
                'name' => $name,
                'category' => null,
                'unit' => null,
                'is_sellable' => null,
                'warehouses' => $warehouses,
                'total_cost' => $rowTotalCost,
                'hpp' => 0.0,
            ];
        }

        return ['items' => $items];
    }

    /**
     * Format template datar multi-gudang CRM/Excel.
     *
     * @param  list<list<string>>  $rows
     * @param  list<string>  $header
     * @return array{items: list<array<string, mixed>>}
     */
    private function parseFlatLayout(array $rows, int $headerIdx, int $nameCol, array $header): array
    {
        $codeCol = null;
        $catCol = null;
        $unitCol = null;
        $sellCol = null;
        $totalCostCol = null;
        $hppCol = null;
        $whCols = [];

        foreach ($header as $idx => $cell) {
            if ($idx === $nameCol) {
                continue;
            }
            $raw = trim((string) $cell);
            $norm = $this->norm($raw);
            if ($norm === '') {
                continue;
            }

            if (in_array($norm, ['kode barang', 'kode', 'sku', 'kode accurate'], true)) {
                $codeCol = $idx;
            } elseif (in_array($norm, ['kategori', 'kategori barang'], true)) {
                $catCol = $idx;
            } elseif (in_array($norm, ['satuan', 'unit'], true)) {
                $unitCol = $idx;
            } elseif (str_starts_with($norm, 'dijual') || $norm === 'is sellable') {
                $sellCol = $idx;
            } elseif (str_starts_with($norm, 'total biaya')) {
                $totalCostCol = $idx;
            } elseif ($norm === 'hpp' || str_starts_with($norm, 'hpp ')) {
                $hppCol = $idx;
            } elseif (! str_starts_with($norm, 'total')) {
                $whCols[$idx] = $raw;
            }
        }

        if ($whCols === []) {
            return ['items' => []];
        }

        $items = [];
        for ($r = $headerIdx + 1, $total = count($rows); $r < $total; $r++) {
            $row = $rows[$r];
            $name = trim((string) ($row[$nameCol] ?? ''));
            if ($name === '') {
                continue;
            }
            $normName = $this->norm($name);
            if ($normName === 'total' || $normName === 'total nama barang' || str_starts_with($normName, 'grand total')) {
                break;
            }

            $warehouses = [];
            foreach ($whCols as $colIdx => $label) {
                $warehouses[$label] = [
                    'qty' => max(0, (int) round($this->parseIndonesianNumber((string) ($row[$colIdx] ?? '0')))),
                    'cost' => 0.0,
                ];
            }

            $sellRaw = $sellCol !== null ? mb_strtolower(trim((string) ($row[$sellCol] ?? ''))) : '';
            $isSellable = $sellRaw === '' ? null : in_array($sellRaw, ['ya', 'yes', '1', 'true', 'jual'], true);

            $items[] = [
                'code' => $codeCol !== null ? trim((string) ($row[$codeCol] ?? '')) : '',
                'name' => $name,
                'category' => $catCol !== null ? (trim((string) ($row[$catCol] ?? '')) ?: null) : null,
                'unit' => $unitCol !== null ? (trim((string) ($row[$unitCol] ?? '')) ?: null) : null,
                'is_sellable' => $isSellable,
                'warehouses' => $warehouses,
                'total_cost' => $totalCostCol !== null ? $this->parseIndonesianNumber((string) ($row[$totalCostCol] ?? '0')) : 0.0,
                'hpp' => $hppCol !== null ? $this->parseIndonesianNumber((string) ($row[$hppCol] ?? '0')) : 0.0,
            ];
        }

        return ['items' => $items];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{0: MasterSku, 1: bool}
     */
    private function resolveOrCreateSku(array $item): array
    {
        $code = strtoupper(trim((string) ($item['code'] ?? '')));
        $name = trim((string) $item['name']);
        $normName = $this->norm($name);

        if ($code !== '') {
            $byCode = MasterSku::query()
                ->where('sku', $code)
                ->orWhere('accurate_code', $code)
                ->first();
            if ($byCode !== null) {
                return [$byCode, false];
            }
        }

        $aliasSku = self::ACCURATE_NAME_ALIASES[$normName] ?? null;
        if ($aliasSku !== null) {
            $byAlias = MasterSku::query()->where('sku', $aliasSku)->orWhere('accurate_code', $aliasSku)->first();
            if ($byAlias !== null) {
                return [$byAlias, false];
            }
        }

        $byName = MasterSku::query()
            ->whereRaw('LOWER(TRIM(name)) = ?', [$normName])
            ->orWhereRaw('LOWER(TRIM(product_name)) = ?', [$normName])
            ->first();

        if ($byName !== null) {
            return [$byName, false];
        }

        if ($code === '') {
            $prefix = Str::upper(Str::slug(Str::limit($name, 16, ''), '-'));
            $base = $prefix !== '' ? $prefix : 'BRG';
            $code = $base;
            $n = 1;
            while (MasterSku::query()->where('sku', $code)->orWhere('accurate_code', $code)->exists()) {
                $code = $base.'-'.(++$n);
            }
        }

        $isPackaging = $this->isPackaging($name);
        $isSellable = $item['is_sellable'] ?? ! $isPackaging;
        $category = $item['category'] ?: ($isPackaging ? 'Kemasan' : 'Skincare');
        $unit = strtoupper($item['unit'] ?: 'PCS');

        $sku = MasterSku::query()->create([
            'sku' => $code,
            'accurate_code' => $code,
            'name' => $name,
            'product_name' => $name,
            'category_name' => $category,
            'item_type' => 'INV',
            'unit' => $unit,
            'price' => 0,
            'cost_price' => 0,
            'stock_on_hand' => 0,
            'safety_buffer' => 0,
            'is_bundle' => false,
            'is_sellable' => $isSellable,
            'is_active' => true,
        ]);

        return [$sku, true];
    }

    private function resolveWarehouse(string $label): Warehouse
    {
        $norm = $this->norm($label);
        $code = match (true) {
            str_contains($norm, 'lt.2') || str_contains($norm, 'lt 2') => Warehouse::LT2,
            str_contains($norm, 'lt.3') || str_contains($norm, 'lt 3') => Warehouse::LT3,
            str_contains($norm, 'lt.4') || str_contains($norm, 'lt 4') => Warehouse::LT4,
            str_contains($norm, 'lt.5') || str_contains($norm, 'lt 5') => Warehouse::LT5,
            str_contains($norm, 'pusat') || str_contains($norm, 'kemasan') => Warehouse::PUSAT,
            str_contains($norm, 'online') => Warehouse::ONLINE,
            str_contains($norm, 'acara') || str_contains($norm, 'event') => Warehouse::EVENT,
            default => null,
        };

        if ($code !== null) {
            $existing = Warehouse::query()->where('code', $code)->first();
            if ($existing !== null) {
                return $existing;
            }
        }

        $byName = Warehouse::query()
            ->whereRaw('LOWER(TRIM(name)) = ?', [$norm])
            ->orWhere('code', Str::slug($label, '_'))
            ->first();

        if ($byName !== null) {
            return $byName;
        }

        $newCode = Str::limit(Str::slug($label, '_') ?: 'gudang_'.random_int(10, 99), 30, '');
        $sort = ((int) Warehouse::query()->max('sort_order')) + 1;

        return Warehouse::query()->create([
            'code' => $newCode,
            'name' => trim($label),
            'description' => 'Gudang fisik tambahan dari impor Excel. Terpisah dari e-commerce.',
            'is_primary' => false,
            'sort_order' => $sort,
        ]);
    }

    private function parseIndonesianNumber(string $raw): float
    {
        $clean = trim(str_ireplace(['rp', ' '], '', $raw));
        $clean = rtrim($clean, ',');
        if ($clean === '') {
            return 0.0;
        }

        // Contoh Accurate Indonesia: 11.452.429,44 atau 2.999
        if (preg_match('/^-?\d{1,3}(\.\d{3})+(,\d+)?$/', $clean) === 1) {
            return (float) str_replace(',', '.', str_replace('.', '', $clean));
        }

        // Angka dengan koma desimal tanpa pemisah ribuan, mis. 1250,50
        if (preg_match('/^-?\d+(,\d+)$/', $clean) === 1) {
            return (float) str_replace(',', '.', $clean);
        }

        // Format internasional / Excel mentah: 11452429.44 atau 2,999.00
        if (preg_match('/^-?\d{1,3}(,\d{3})+(\.\d+)?$/', $clean) === 1) {
            return (float) str_replace(',', '', $clean);
        }

        if (is_numeric($clean)) {
            return (float) $clean;
        }

        $digits = preg_replace('/[^\d.\-]/', '', str_replace(',', '.', str_replace('.', '', $clean))) ?? '';

        return is_numeric($digits) ? (float) $digits : 0.0;
    }

    private function isPackaging(string $name): bool
    {
        $lower = mb_strtolower($name);

        return str_contains($lower, 'hardbox')
            || str_starts_with($lower, 'box ')
            || str_contains($lower, 'botol')
            || str_contains($lower, 'bottle')
            || str_contains($lower, 'label ')
            || str_contains($lower, 'disposable');
    }

    private function norm(string $text): string
    {
        return mb_strtolower((string) preg_replace('/\s+/', ' ', trim($text)));
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function flattenText(array $rows): string
    {
        $lines = [];
        foreach ($rows as $row) {
            $line = trim(implode(' ', array_filter($row, fn (string $v): bool => trim($v) !== '')));
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return implode("\n", $lines);
    }
}
