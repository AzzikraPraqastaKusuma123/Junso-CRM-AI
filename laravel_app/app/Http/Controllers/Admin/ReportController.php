<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\ReportService;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function __construct(private ReportService $reports) {}

    public function index(Request $request): Response
    {
        [$from, $to] = $this->range($request);

        return Inertia::render('admin/reports/index', [
            'filters' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
            ],
            'summary' => $this->reports->summary($from, $to),
            'best_sellers' => $this->reports->bestSellers($from, $to),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        [$from, $to] = $this->range($request);
        $orders = $this->reports->orders($from, $to);
        $filename = "laporan-penjualan-{$from->toDateString()}-sd-{$to->toDateString()}.csv";

        return response()->streamDownload(function () use ($orders): void {
            $handle = fopen('php://output', 'wb');

            if ($handle === false) {
                return;
            }

            fputcsv($handle, ['No. Pesanan', 'Tanggal', 'Pelanggan', 'Status', 'Subtotal', 'Diskon', 'Kode Voucher', 'Potongan Voucher', 'Ongkir', 'Total']);

            foreach ($orders as $order) {
                /** @var Order $order */
                fputcsv($handle, [
                    $order->order_number,
                    $order->created_at?->toDateTimeString(),
                    $order->user?->name,
                    $order->status->label(),
                    $order->subtotal,
                    $order->member_discount,
                    $order->voucher_code,
                    $order->voucher_discount,
                    $order->shipping_cost,
                    $order->total,
                ]);
            }

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /**
     * @return array{0: CarbonInterface, 1: CarbonInterface}
     */
    private function range(Request $request): array
    {
        $from = $this->parseDate($request->string('from')->toString(), now()->startOfMonth());
        $to = $this->parseDate($request->string('to')->toString(), now());

        // Jaga urutan & cakup penuh hari.
        if ($from->greaterThan($to)) {
            [$from, $to] = [$to, $from];
        }

        return [$from->startOfDay(), $to->endOfDay()];
    }

    private function parseDate(string $value, CarbonInterface $default): CarbonInterface
    {
        try {
            return $value === '' ? $default : Carbon::parse($value);
        } catch (\Exception) {
            return $default;
        }
    }
}
