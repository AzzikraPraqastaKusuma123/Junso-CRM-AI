<?php

namespace App\Http\Controllers;

use App\Models\StockCheckout;
use App\Models\Warehouse;
use App\Services\StockCheckoutService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StockCheckoutController extends Controller
{
    public function store(Request $request, StockCheckoutService $checkouts): RedirectResponse
    {
        $validated = $request->validate([
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'buyer_name' => ['required', 'string', 'max:120'],
            'buyer_phone' => ['nullable', 'string', 'max:40'],
            'note' => ['nullable', 'string', 'max:300'],
            'items' => ['required', 'array', 'min:1', 'max:30'],
            'items.*.master_sku_id' => ['required', 'integer', 'distinct', Rule::exists('master_skus', 'id')->where('is_active', true)],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:100000'],
            'items.*.unit_price' => ['nullable', 'integer', 'min:0'],
        ], [
            'buyer_name.required' => 'Isi nama pembeli.',
            'items.required' => 'Pilih minimal satu barang.',
            'items.*.master_sku_id.distinct' => 'Barang yang sama dipilih dua kali. Gabungkan jumlahnya di satu baris.',
        ]);

        $warehouse = Warehouse::query()->findOrFail($validated['warehouse_id']);
        $checkout = $checkouts->create($warehouse, $validated, $request->user());

        return back()->with('success', "Checkout {$checkout->checkout_number} untuk {$checkout->buyer_name} dibuat. Stok {$warehouse->name} sudah ditahan, tinggal disiapkan gudang.");
    }

    public function complete(Request $request, StockCheckout $checkout, StockCheckoutService $checkouts): RedirectResponse
    {
        $checkouts->complete($checkout, $request->user());

        return back()->with('success', "Checkout {$checkout->checkout_number} ditandai Selesai.");
    }

    public function cancel(Request $request, StockCheckout $checkout, StockCheckoutService $checkouts): RedirectResponse
    {
        $checkouts->cancel($checkout, $request->user());

        return back()->with('success', "Checkout {$checkout->checkout_number} dibatalkan. Stok sudah kembali ke gudang.");
    }
}
