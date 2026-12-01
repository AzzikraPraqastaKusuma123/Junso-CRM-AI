<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\ImportVouchersRequest;
use App\Http\Requests\SaveVoucherBatchRequest;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use App\Services\VoucherService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Kelola voucher: batch (aturan nominal, minimal belanja, masa berlaku) dan
 * kode-kode sekali pakai di dalamnya (docs/business-rules.md §3a).
 */
class VoucherController extends Controller
{
    public function __construct(private VoucherService $vouchers) {}

    public function index(): Response
    {
        $batches = VoucherBatch::query()
            ->withCount([
                'vouchers',
                'vouchers as used_count' => fn ($query) => $query->whereNotNull('order_id'),
            ])
            ->latest('id')
            ->get()
            ->map(fn (VoucherBatch $batch): array => [
                ...$this->batchPayload($batch),
                'total_count' => $batch->vouchers_count,
                'used_count' => (int) $batch->used_count,
            ]);

        return Inertia::render('admin/vouchers/index', ['batches' => $batches]);
    }

    public function create(): Response
    {
        return Inertia::render('admin/vouchers/create');
    }

    public function store(SaveVoucherBatchRequest $request): RedirectResponse
    {
        $batch = VoucherBatch::create($this->batchAttributes($request));

        $message = 'Batch voucher dibuat.';

        if ($request->filled('codes')) {
            $result = $this->vouchers->import($batch, (string) $request->string('codes'), $this->partner($request));
            $message = $this->importMessage($result);
        }

        return redirect()
            ->route('admin.vouchers.show', $batch)
            ->with('success', $message);
    }

    public function show(Request $request, VoucherBatch $batch): Response
    {
        $search = Voucher::normalize($request->string('q')->toString());
        $status = $request->string('status')->toString();

        $codes = $batch->vouchers()
            ->with('order:id,order_number,status')
            ->when($search !== '', fn ($query) => $query->where('code', 'like', "%{$search}%"))
            ->when($status === 'available', fn ($query) => $query->whereNull('order_id'))
            ->when($status === 'used', fn ($query) => $query->whereNotNull('order_id'))
            ->orderBy('id')
            ->paginate(50)
            ->withQueryString()
            ->through(fn (Voucher $voucher): array => [
                'id' => $voucher->id,
                'code' => $voucher->code,
                'partner' => $voucher->partner,
                'used_at' => $voucher->used_at?->toIso8601String(),
                'order' => $voucher->order !== null ? [
                    'id' => $voucher->order->id,
                    'order_number' => $voucher->order->order_number,
                    'status_label' => $voucher->order->status->label(),
                ] : null,
            ]);

        $total = $batch->vouchers()->count();
        $used = $batch->vouchers()->whereNotNull('order_id')->count();

        return Inertia::render('admin/vouchers/show', [
            'batch' => [
                ...$this->batchPayload($batch),
                'total_count' => $total,
                'used_count' => $used,
            ],
            'codes' => $codes,
            'filters' => ['q' => $search, 'status' => $status],
        ]);
    }

    public function update(SaveVoucherBatchRequest $request, VoucherBatch $batch): RedirectResponse
    {
        $batch->update($this->batchAttributes($request));

        return back()->with('success', 'Batch voucher diperbarui.');
    }

    public function destroy(VoucherBatch $batch): RedirectResponse
    {
        // Kode yang sudah menempel ke pesanan tidak boleh ikut terhapus:
        // riwayat pesanan tetap aman (snapshot), tapi admin kehilangan jejak.
        if ($batch->vouchers()->whereNotNull('order_id')->exists()) {
            return back()->with('error', 'Batch ini sudah ada kode yang dipakai. Nonaktifkan saja, jangan dihapus.');
        }

        $batch->delete();

        return redirect()
            ->route('admin.vouchers.index')
            ->with('success', 'Batch voucher dihapus.');
    }

    public function import(ImportVouchersRequest $request, VoucherBatch $batch): RedirectResponse
    {
        $result = $this->vouchers->import($batch, (string) $request->string('codes'), $this->partner($request));

        return back()->with('success', $this->importMessage($result));
    }

    public function destroyCode(VoucherBatch $batch, Voucher $voucher): RedirectResponse
    {
        abort_unless($voucher->voucher_batch_id === $batch->id, 404);

        if ($voucher->order_id !== null) {
            return back()->with('error', 'Kode yang sudah dipakai tidak bisa dihapus.');
        }

        $voucher->delete();

        return back()->with('success', "Kode {$voucher->code} dihapus.");
    }

    /** Unduh semua kode batch + status pemakaiannya (CSV, bisa dibuka di Excel). */
    public function export(VoucherBatch $batch): StreamedResponse
    {
        $filename = 'voucher-'.str($batch->name)->slug().'.csv';

        return response()->streamDownload(function () use ($batch): void {
            $handle = fopen('php://output', 'wb');

            if ($handle === false) {
                return;
            }

            fputcsv($handle, ['Kode', 'Partner', 'Status', 'No. Pesanan', 'Status Pesanan', 'Dipakai Pada']);

            $batch->vouchers()
                ->with('order:id,order_number,status')
                ->orderBy('id')
                ->chunk(500, function ($vouchers) use ($handle): void {
                    foreach ($vouchers as $voucher) {
                        /** @var Voucher $voucher */
                        fputcsv($handle, [
                            $voucher->code,
                            $voucher->partner,
                            $voucher->order_id !== null ? 'Dipakai' : 'Tersedia',
                            $voucher->order?->order_number,
                            $voucher->order?->status->label(),
                            $voucher->used_at?->setTimezone(config('store.timezone'))->format('Y-m-d H:i'),
                        ]);
                    }
                });

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /**
     * @return array<string, mixed>
     */
    private function batchAttributes(SaveVoucherBatchRequest $request): array
    {
        return [
            'name' => (string) $request->string('name'),
            'amount' => $request->integer('amount'),
            'min_purchase' => $request->integer('min_purchase'),
            'expires_on' => $request->filled('expires_on') ? (string) $request->string('expires_on') : null,
            'is_active' => $request->boolean('is_active'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function batchPayload(VoucherBatch $batch): array
    {
        return [
            'id' => $batch->id,
            'name' => $batch->name,
            'amount' => $batch->amount,
            'min_purchase' => $batch->min_purchase,
            'expires_on' => $batch->expires_on?->toDateString(),
            'is_expired' => $batch->isExpired(),
            'is_active' => $batch->is_active,
        ];
    }

    private function partner(Request $request): ?string
    {
        $partner = trim($request->string('partner')->toString());

        return $partner !== '' ? $partner : null;
    }

    /**
     * @param  array{added: int, skipped: array<int, string>}  $result
     */
    private function importMessage(array $result): string
    {
        $message = "{$result['added']} kode ditambahkan.";

        if ($result['skipped'] !== []) {
            $count = count($result['skipped']);
            $message .= " {$count} kode dilewati karena sudah terdaftar.";
        }

        return $message;
    }
}
