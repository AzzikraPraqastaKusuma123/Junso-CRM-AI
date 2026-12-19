<?php

namespace App\Http\Controllers;

use App\Models\MasterSku;
use App\Models\Warehouse;
use App\Services\WarehouseAccurateImportService;
use App\Services\WarehouseService;
use App\Support\XlsxWriter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class WarehouseStockController extends Controller
{
    public function transfer(Request $request, WarehouseService $warehouses): RedirectResponse
    {
        $validated = $request->validate([
            'from_warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'to_warehouse_id' => ['required', 'integer', 'exists:warehouses,id', 'different:from_warehouse_id'],
            'note' => ['nullable', 'string', 'max:200'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.master_sku_id' => ['required', 'integer', 'distinct', $this->physicalSkuRule()],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:100000'],
        ], [
            'to_warehouse_id.different' => 'Gudang asal dan tujuan harus berbeda.',
            'items.required' => 'Pilih minimal satu barang yang dipindah.',
            'items.*.master_sku_id.distinct' => 'Barang yang sama dipilih dua kali. Gabungkan jumlahnya di satu baris.',
        ]);

        $from = Warehouse::query()->findOrFail($validated['from_warehouse_id']);
        $to = Warehouse::query()->findOrFail($validated['to_warehouse_id']);

        $count = $warehouses->transfer($from, $to, $validated['items'], $request->user(), $validated['note'] ?? null);

        return back()->with('success', "{$count} barang dipindah dari {$from->name} ke {$to->name}.");
    }

    public function input(Request $request, WarehouseService $warehouses): RedirectResponse
    {
        $validated = $request->validate([
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'note' => ['nullable', 'string', 'max:200'],
            'items' => ['required', 'array', 'min:1', 'max:300'],
            'items.*.master_sku_id' => ['required', 'integer', 'distinct', $this->physicalSkuRule()],
            'items.*.qty' => ['required', 'integer', 'min:0', 'max:1000000'],
            // Total Biaya untuk menghitung HPP. Hanya diterapkan bila user berhak melihat laporan keuangan (Owner).
            'items.*.total_cost' => ['nullable', 'numeric', 'min:0', 'max:100000000000'],
        ], [
            'items.required' => 'Belum ada angka stok yang diisi.',
        ]);

        $warehouse = Warehouse::query()->findOrFail($validated['warehouse_id']);
        $canEditCost = $request->user()?->canViewFinancialReports() ?? false;
        $count = $warehouses->setCounts(
            $warehouse,
            $validated['items'],
            $request->user(),
            $validated['note'] ?? null,
            allowCostUpdate: $canEditCost,
        );

        return back()->with('success', $count === 0
            ? "Tidak ada perubahan. Stok {$warehouse->name} sudah sama."
            : "Stok {$count} barang di {$warehouse->name} sudah disamakan. Data e-commerce tidak diubah.");
    }

    /**
     * Input Persediaan Gudang Awal per tanggal & per gudang (format saldo awal Accurate).
     */
    public function opening(Request $request, WarehouseService $warehouses): RedirectResponse
    {
        $todayWib = now('Asia/Jakarta')->toDateString();
        $validated = $request->validate([
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'opening_date' => ['required', 'date', 'before_or_equal:'.$todayWib],
            'note' => ['nullable', 'string', 'max:200'],
            'items' => ['required', 'array', 'min:1', 'max:300'],
            'items.*.master_sku_id' => ['required', 'integer', 'distinct', $this->physicalSkuRule()],
            'items.*.qty' => ['required', 'integer', 'min:0', 'max:1000000'],
            'items.*.unit_cost' => ['nullable', 'numeric', 'min:0', 'max:1000000000'],
            'items.*.total_cost' => ['nullable', 'numeric', 'min:0', 'max:100000000000'],
        ], [
            'opening_date.required' => 'Isi tanggal persediaan awal.',
            'opening_date.before_or_equal' => 'Tanggal persediaan awal tidak boleh di masa depan.',
            'items.required' => 'Isi minimal satu barang untuk persediaan awal.',
        ]);

        $warehouse = Warehouse::query()->findOrFail($validated['warehouse_id']);
        $canEditCost = $request->user()?->canViewFinancialReports() ?? false;
        $occurredAt = Carbon::parse($validated['opening_date'], 'Asia/Jakarta')->setTimeFromTimeString(now('Asia/Jakarta')->format('H:i:s'));

        $count = $warehouses->setCounts(
            warehouse: $warehouse,
            items: $validated['items'],
            user: $request->user(),
            note: trim((string) ($validated['note'] ?? '')) ?: 'Saldo awal per '.$validated['opening_date'],
            allowCostUpdate: $canEditCost,
            source: WarehouseService::SOURCE_OPENING,
            occurredAt: $occurredAt,
        );

        return back()->with('success', $count === 0
            ? "Tidak ada perubahan persediaan awal di {$warehouse->name}."
            : "Persediaan Gudang Awal {$count} barang di {$warehouse->name} (per {$validated['opening_date']}) tersimpan. Data e-commerce tidak diubah.");
    }

    /**
     * Daftarkan barang fisik baru (produk jadi, kemasan, botol, label, atau perlengkapan acara).
     * Bila gudang & stok awal diisi, angka langsung masuk ke warehouse_stocks (tanpa menyentuh stok e-commerce).
     */
    public function storeItem(Request $request, WarehouseService $warehouses): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'accurate_code' => ['nullable', 'string', 'max:64', 'unique:master_skus,sku', 'unique:master_skus,accurate_code'],
            'category_name' => ['nullable', 'string', 'max:80'],
            'unit' => ['nullable', 'string', 'max:24'],
            'is_sellable' => ['nullable', 'boolean'],
            'warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
            'initial_qty' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'total_cost' => ['nullable', 'numeric', 'min:0', 'max:100000000000'],
            'note' => ['nullable', 'string', 'max:200'],
        ], [
            'name.required' => 'Isi nama barang.',
            'accurate_code.unique' => 'Kode barang ini sudah dipakai barang lain.',
        ]);

        $code = strtoupper(trim((string) ($validated['accurate_code'] ?? '')));
        if ($code === '') {
            do {
                $code = 'BRG-'.random_int(10000, 99999);
            } while (MasterSku::query()->where('sku', $code)->exists());
        }

        $name = trim($validated['name']);
        $isSellable = (bool) ($validated['is_sellable'] ?? false);
        $category = trim((string) ($validated['category_name'] ?? '')) ?: ($isSellable ? 'Skincare' : 'Kemasan');

        $sku = MasterSku::query()->create([
            'sku' => $code,
            'accurate_code' => $code,
            'name' => $name,
            'product_name' => $name,
            'category_name' => $category,
            'item_type' => 'INV',
            'unit' => strtoupper(trim((string) ($validated['unit'] ?? ''))) ?: 'PCS',
            'price' => 0,
            'cost_price' => 0,
            'stock_on_hand' => 0,
            'safety_buffer' => 0,
            'is_bundle' => false,
            'is_sellable' => $isSellable,
            'is_active' => true,
        ]);

        $initialQty = (int) ($validated['initial_qty'] ?? 0);
        $warehouseId = isset($validated['warehouse_id']) ? (int) $validated['warehouse_id'] : 0;
        $canEditCost = $request->user()?->canViewFinancialReports() ?? false;
        $totalCost = $canEditCost ? ($validated['total_cost'] ?? null) : null;

        if ($warehouseId > 0 && ($initialQty > 0 || ($totalCost !== null && $totalCost !== ''))) {
            $warehouse = Warehouse::query()->findOrFail($warehouseId);
            $warehouses->setCounts(
                $warehouse,
                [['master_sku_id' => $sku->id, 'qty' => $initialQty, 'total_cost' => $totalCost]],
                $request->user(),
                trim((string) ($validated['note'] ?? '')) ?: 'Input barang & stok awal',
                allowCostUpdate: $canEditCost,
            );

            return back()->with('success', "Barang {$name} ({$code}) terdaftar dengan stok awal {$initialQty} pcs di {$warehouse->name}. Data e-commerce tidak diubah.");
        }

        return back()->with('success', "Barang {$name} ({$code}) terdaftar di gudang internal.");
    }

    /**
     * Impor Excel laporan Accurate "Kuantitas Barang per Gudang", "Nilai Persediaan", atau template multi-gudang.
     */
    public function importAccurate(Request $request, WarehouseAccurateImportService $importer): RedirectResponse
    {
        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,csv,txt', 'max:10240'],
            'warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
        ], [
            'file.required' => 'Pilih file Excel laporan Kuantitas Barang per Gudang terlebih dahulu.',
            'file.mimes' => 'Format file harus .xlsx atau .csv.',
            'file.max' => 'Ukuran file maksimal 10 MB.',
        ]);

        $targetWhId = isset($validated['warehouse_id']) ? (int) $validated['warehouse_id'] : null;
        $res = $importer->importFile($request->file('file'), $request->user(), $targetWhId);

        return back()->with(
            $res['items_processed'] > 0 ? 'success' : 'error',
            (string) $res['summary_message']
        );
    }

    public function template(Request $request): BinaryFileResponse
    {
        $canFinancial = $request->user()?->canViewFinancialReports() ?? false;
        $headers = [
            'Kode Barang',
            'Nama Barang',
            'Kategori',
            'Satuan',
            'Dijual (YA/TIDAK)',
            'Junso Lt.2',
            'Junso Lt.3',
            'Junso Lt.4',
            'Junso Lt.5',
            'Gudang Pusat / Kemasan',
            'Gudang Online Shop',
            'Gudang Acara',
        ];
        if ($canFinancial) {
            $headers[] = 'Total Biaya (Opsional Owner)';
        }
        $sheet = (new XlsxWriter('Kuantitas per Gudang'))->header($headers);

        $skus = MasterSku::query()
            ->where('is_bundle', false)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'sku', 'accurate_code', 'name', 'category_name', 'unit', 'is_sellable', 'cost_price']);

        $warehouses = Warehouse::query()->orderBy('sort_order')->orderBy('id')->get();
        $maps = $warehouses->mapWithKeys(fn (Warehouse $w): array => [$w->code => $w->qtyMap()]);

        foreach ($skus as $s) {
            $lt2 = $maps[Warehouse::LT2][$s->id] ?? 0;
            $lt3 = $maps[Warehouse::LT3][$s->id] ?? 0;
            $lt4 = $maps[Warehouse::LT4][$s->id] ?? 0;
            $lt5 = $maps[Warehouse::LT5][$s->id] ?? 0;
            $pst = $maps[Warehouse::PUSAT][$s->id] ?? 0;
            $onl = $maps[Warehouse::ONLINE][$s->id] ?? 0;
            $evt = $maps[Warehouse::EVENT][$s->id] ?? 0;
            $totalQty = $lt2 + $lt3 + $lt4 + $lt5 + $pst + $onl + $evt;

            $row = [
                $s->resolvedAccurateCode(),
                $s->name,
                $s->category_name ?: ($s->is_sellable ? 'Skincare' : 'Kemasan'),
                $s->unit ?: 'PCS',
                $s->is_sellable ? 'YA' : 'TIDAK',
                $lt2,
                $lt3,
                $lt4,
                $lt5,
                $pst,
                $onl,
                $evt,
            ];
            if ($canFinancial) {
                $row[] = $totalQty * (int) $s->cost_price;
            }
            $sheet->row($row);
        }

        return $sheet->download('template-stok-gudang-junso-'.now('Asia/Jakarta')->format('Ymd').'.xlsx');
    }

    private function physicalSkuRule(): Exists
    {
        return Rule::exists('master_skus', 'id')->where('is_bundle', false)->where('is_active', true);
    }
}
