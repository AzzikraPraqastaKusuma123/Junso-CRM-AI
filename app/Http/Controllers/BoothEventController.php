<?php

namespace App\Http\Controllers;

use App\Models\BoothEvent;
use App\Services\BoothEventService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Acara event. Semua tombol di sini khusus Owner, nama Owner tercatat otomatis.
 */
class BoothEventController extends Controller
{
    public function store(Request $request, BoothEventService $events): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'location' => ['nullable', 'string', 'max:150'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'note' => ['nullable', 'string', 'max:300'],
        ], [
            'name.required' => 'Isi nama acara.',
            'starts_on.required' => 'Isi tanggal mulai acara.',
            'ends_on.after_or_equal' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.',
        ]);

        $event = $events->create($validated, $request->user());

        return back()->with('success', "Acara {$event->name} dibuat. Langkah berikutnya: input stok produk acara.");
    }

    public function addStock(Request $request, BoothEvent $boothEvent, BoothEventService $events): RedirectResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:60'],
            'items.*.master_sku_id' => ['required', 'integer', 'distinct', Rule::exists('master_skus', 'id')->where('is_active', true)],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:100000'],
            'note' => ['nullable', 'string', 'max:200'],
        ], [
            'items.required' => 'Pilih minimal satu produk.',
            'items.*.master_sku_id.distinct' => 'Produk yang sama dipilih dua kali. Gabungkan jumlahnya di satu baris.',
        ]);

        $count = $events->addStock($boothEvent, $validated['items'], $request->user(), $validated['note'] ?? null);

        return back()->with('success', "{$count} produk masuk ke stok acara {$boothEvent->name}.");
    }

    public function start(Request $request, BoothEvent $boothEvent, BoothEventService $events): RedirectResponse
    {
        $events->start($boothEvent, $request->user());

        return back()->with('success', "Acara {$boothEvent->name} dimulai. Checkout COD sudah bisa dibuat.");
    }

    public function close(Request $request, BoothEvent $boothEvent, BoothEventService $events): RedirectResponse
    {
        $events->close($boothEvent, $request->user());

        return back()->with('success', "Acara {$boothEvent->name} selesai. Sisa stok kembali ke gudang Acara Event.");
    }
}
