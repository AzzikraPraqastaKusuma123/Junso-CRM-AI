<?php

namespace App\Http\Controllers;

use App\Models\MasterSku;
use App\Models\Warehouse;
use App\Services\WarehouseService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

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
            // Total Biaya untuk menghitung HPP. Rute ini khusus Owner.
            'items.*.total_cost' => ['nullable', 'numeric', 'min:0', 'max:100000000000'],
        ], [
            'items.required' => 'Belum ada angka stok yang diisi.',
        ]);

        $warehouse = Warehouse::query()->findOrFail($validated['warehouse_id']);
        $count = $warehouses->setCounts($warehouse, $validated['items'], $request->user(), $validated['note'] ?? null);

        return back()->with('success', $count === 0
            ? "Tidak ada perubahan. Stok {$warehouse->name} sudah sama."
            : "Stok {$count} barang di {$warehouse->name} sudah disamakan.");
    }

    /**
     * Daftarkan barang fisik baru, misalnya botol atau label kemasan dari Accurate.
     * Stok awal 0, angkanya diisi lewat Input stok gudang.
     */
    public function storeItem(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'accurate_code' => ['nullable', 'string', 'max:64', 'unique:master_skus,sku', 'unique:master_skus,accurate_code'],
            'unit' => ['nullable', 'string', 'max:24'],
            'is_sellable' => ['nullable', 'boolean'],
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
        MasterSku::query()->create([
            'sku' => $code,
            'accurate_code' => $code,
            'name' => $name,
            'product_name' => $name,
            'item_type' => 'INV',
            'unit' => trim((string) ($validated['unit'] ?? '')) ?: 'PCS',
            'price' => 0,
            'cost_price' => 0,
            'stock_on_hand' => 0,
            'safety_buffer' => 0,
            'is_bundle' => false,
            'is_sellable' => (bool) ($validated['is_sellable'] ?? false),
            'is_active' => true,
        ]);

        return back()->with('success', "Barang {$name} terdaftar dengan kode {$code}. Sekarang isi stoknya di Input stok gudang.");
    }

    private function physicalSkuRule(): Exists
    {
        return Rule::exists('master_skus', 'id')->where('is_bundle', false)->where('is_active', true);
    }
}
