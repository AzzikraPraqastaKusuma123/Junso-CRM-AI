<?php

namespace App\Http\Controllers\Agents;

use App\Http\Controllers\Controller;
use App\Models\MarketplaceProductStat;
use App\Services\Agents\MarketplaceAnalysisService;
use App\Support\CsvSafe;
use App\Support\SpreadsheetReader;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Menu Analisis Marketplace untuk Neneng dan Owner. */
class MarketplaceAgentController extends Controller
{
    public function __construct(private readonly MarketplaceAnalysisService $service) {}

    public function index(Request $request): Response
    {
        [$from, $to, $channel] = $this->filters($request);
        $financial = $request->user()?->canViewFinancialReports() ?? false;

        return Inertia::render('agents/marketplace', [
            'filters' => ['from' => $from, 'to' => $to, 'channel' => $channel ?? ''],
            'channels' => MarketplaceAnalysisService::CHANNELS,
            'rows' => fn () => $this->service->analyze($from, $to, $channel, $financial),
            'imports' => fn () => MarketplaceProductStat::query()
                ->selectRaw('channel_code, period_start, period_end, COUNT(*) as total, MAX(updated_at) as last_at')
                ->groupBy('channel_code', 'period_start', 'period_end')
                ->orderByDesc('last_at')
                ->limit(8)
                ->get()
                ->map(fn ($r): array => [
                    'channel' => MarketplaceAnalysisService::CHANNELS[$r->channel_code] ?? $r->channel_code,
                    'from' => CarbonImmutable::parse($r->period_start)->toDateString(),
                    'to' => CarbonImmutable::parse($r->period_end)->toDateString(),
                    'total' => (int) $r->total,
                ]),
        ]);
    }

    public function import(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt,xlsx', 'max:5120'],
            'channel' => ['required', Rule::in(array_keys(MarketplaceAnalysisService::CHANNELS))],
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
        ]);

        $rows = SpreadsheetReader::rows($request->file('file'));
        if (count($rows) < 2) {
            return back()->with('error', 'File kosong atau tidak terbaca.');
        }

        $result = $this->service->import($rows, $data['channel'], $data['from'], $data['to'], $request->user()->id);
        if ($result['saved'] === 0) {
            return back()->with('error', 'Tidak ada baris yang tersimpan. Pastikan ada kolom Nama Produk atau ID Produk.');
        }

        $note = $result['missing'] === [] ? '' : ' Kolom yang tidak ada di file ditandai belum tersedia: '.implode(', ', array_map(fn (string $m): string => match ($m) {
            'clicks' => 'klik',
            'orders_paid' => 'pesanan dibayar',
            'orders_completed' => 'pesanan selesai',
            default => $m,
        }, $result['missing'])).'.';

        return back()->with('success', "{$result['saved']} produk tersimpan.".$note);
    }

    public function summary(Request $request): JsonResponse
    {
        [$from, $to, $channel] = $this->filters($request);
        $financial = $request->user()?->canViewFinancialReports() ?? false;

        return response()->json($this->service->summarize($this->service->analyze($from, $to, $channel, $financial), $from, $to));
    }

    public function template(): StreamedResponse
    {
        return response()->streamDownload(function (): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['ID Produk', 'Nama Produk', 'Impresi', 'Klik', 'Pesanan Dibayar', 'Pesanan Selesai', 'Unit Terjual', 'GMV']);
            fputcsv($out, ['1729000000001', 'Contoh Facial Wash', '12000', '480', '22', '18', '25', '2150000']);
            fclose($out);
        }, 'template-seller-center.csv', ['Content-Type' => 'text/csv']);
    }

    public function report(Request $request): StreamedResponse
    {
        [$from, $to, $channel] = $this->filters($request);
        $financial = $request->user()?->canViewFinancialReports() ?? false;
        $rows = $this->service->analyze($from, $to, $channel, $financial);
        $na = fn ($v): string => $v === null ? 'belum tersedia' : (string) $v;

        return response()->streamDownload(function () use ($rows, $na, $from, $to): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ["Laporan Analisis Marketplace {$from} sampai {$to}"]);
            fputcsv($out, ['Toko', 'Produk', 'Impresi', 'Klik', 'Pesanan dibayar', 'Pesanan selesai', 'Pesanan di CRM', 'Selesai di CRM', 'Kecocokan', 'Hambatan', 'Saran uji']);
            foreach ($rows as $r) {
                fputcsv($out, CsvSafe::row([
                    $r['channel_label'], $r['product'], $na($r['impressions']), $na($r['clicks']), $na($r['orders_paid']),
                    $na($r['orders_completed']), $r['crm_paid'], $r['crm_completed'], $r['match'], $r['obstacle'], $r['test'],
                ]));
            }
            fclose($out);
        }, "analisis-marketplace-{$from}-{$to}.csv", ['Content-Type' => 'text/csv']);
    }

    /** @return array{0: string, 1: string, 2: ?string} */
    private function filters(Request $request): array
    {
        $today = CarbonImmutable::now('Asia/Jakarta');
        $from = $this->date($request->input('from')) ?? $today->subDays(29)->toDateString();
        $to = $this->date($request->input('to')) ?? $today->toDateString();
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        $channel = $request->input('channel');

        return [$from, $to, is_string($channel) && isset(MarketplaceAnalysisService::CHANNELS[$channel]) ? $channel : null];
    }

    private function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }
}
