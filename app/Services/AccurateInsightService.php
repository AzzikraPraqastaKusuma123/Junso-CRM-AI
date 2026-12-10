<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Models\AccurateInsight;
use App\Models\ErpExpense;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\User;
use App\Services\Assistant\GeminiAssistant;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Ringkasan data hasil impor Accurate dan analisisnya oleh AI.
 *
 * Yang dikirim ke AI hanya angka ringkasan, nama produk, dan nama
 * pelanggan teratas. Nomor HP dan alamat pembeli tidak pernah dikirim.
 */
class AccurateInsightService
{
    public const PERIODS = [
        '30' => '30 hari terakhir',
        '90' => '90 hari terakhir',
        '365' => '12 bulan terakhir',
        'all' => 'Semua data Accurate',
    ];

    public function __construct(private GeminiAssistant $ai) {}

    public function normalizePeriod(?string $period): string
    {
        return array_key_exists((string) $period, self::PERIODS) ? (string) $period : 'all';
    }

    /**
     * @return array{0: Carbon|null, 1: Carbon, 2: string}
     */
    public function range(string $period, ?Carbon $now = null): array
    {
        $period = $this->normalizePeriod($period);
        $to = ($now ?? now('Asia/Jakarta'))->copy()->endOfDay();
        $from = $period === 'all' ? null : $to->copy()->subDays((int) $period - 1)->startOfDay();

        return [$from, $to, self::PERIODS[$period]];
    }

    /**
     * @return array<string, mixed>
     */
    public function facts(string $period, ?Carbon $now = null): array
    {
        [$from, $to, $label] = $this->range($period, $now);

        $orders = OmnichannelOrder::query()
            ->with(['channel:id,code', 'items.masterSku'])
            ->where('raw_payload->source', 'accurate_faktur')
            ->where('status_unified', '!=', UnifiedOrderStatus::Cancelled->value)
            ->when($from !== null, fn ($q) => $q->where('ordered_at', '>=', $from))
            ->where('ordered_at', '<=', $to)
            ->orderBy('ordered_at')
            ->get();

        $revenue = (int) $orders->sum('gross_amount');
        $monthly = [];
        $products = [];
        $customers = [];
        $channels = [];
        $costKnown = 0;
        $costRevenue = 0;
        $itemRevenue = 0;

        foreach ($orders as $order) {
            $month = $order->ordered_at?->timezone('Asia/Jakarta')->format('Y-m') ?? '-';
            $monthly[$month] ??= ['bulan' => $month, 'faktur' => 0, 'omzet' => 0, 'pcs' => 0];
            $monthly[$month]['faktur']++;
            $monthly[$month]['omzet'] += (int) $order->gross_amount;

            $customer = trim((string) $order->buyer_name) !== '' ? trim((string) $order->buyer_name) : 'Tanpa nama';
            $customers[$customer] ??= ['nama' => $customer, 'faktur' => 0, 'omzet' => 0];
            $customers[$customer]['faktur']++;
            $customers[$customer]['omzet'] += (int) $order->gross_amount;

            $code = $order->channel?->code->value ?? ChannelCode::OfflineEvent->value;
            $channels[$code] ??= ['kanal' => $order->channel?->code->label() ?? 'Lainnya', 'faktur' => 0, 'omzet' => 0];
            $channels[$code]['faktur']++;
            $channels[$code]['omzet'] += (int) $order->gross_amount;

            // Diskon faktur dibagi ke setiap barang sebanding nilai barisnya,
            // sama seperti laporan Penjualan per Barang di Accurate.
            $linesSum = (int) $order->items->sum('line_total');
            $factor = $linesSum > 0 ? (int) $order->gross_amount / $linesSum : 0;

            foreach ($order->items as $item) {
                $qty = (int) $item->qty;
                $line = (int) round((int) $item->line_total * $factor);
                $name = $item->masterSku?->name ?? $item->product_name ?? $item->sku ?? 'Produk';
                $key = $item->master_sku_id ? 'sku:'.$item->master_sku_id : 'nama:'.$name;

                $products[$key] ??= ['produk' => $name, 'sku' => $item->masterSku?->sku ?? $item->sku, 'pcs' => 0, 'omzet' => 0, 'faktur' => 0];
                $products[$key]['pcs'] += $qty;
                $products[$key]['omzet'] += $line;
                $products[$key]['faktur']++;
                $monthly[$month]['pcs'] += $qty;
                $itemRevenue += $line;

                $cost = $item->masterSku?->effectiveCostPrice() ?? 0;
                if ($cost > 0) {
                    $costKnown += $cost * $qty;
                    $costRevenue += $line;
                }
            }
        }

        ksort($monthly);
        $byRevenue = fn (array $a, array $b): int => $b['omzet'] <=> $a['omzet'];
        usort($products, $byRevenue);
        usort($customers, $byRevenue);
        uasort($channels, $byRevenue);

        $expenses = ErpExpense::query()
            ->where('note', 'like', '[Accurate %')
            ->when($from !== null, fn ($q) => $q->whereDate('expense_date', '>=', $from->toDateString()))
            ->whereDate('expense_date', '<=', $to->toDateString())
            ->get(['category', 'amount']);
        $categoryLabels = collect(ErpReportService::EXPENSE_CATEGORIES)->pluck('label', 'value');
        $expenseRows = $expenses
            ->groupBy('category')
            ->map(fn ($rows, $category): array => [
                'kategori' => $categoryLabels[$category] ?? 'Pengeluaran Lainnya',
                'transaksi' => $rows->count(),
                'jumlah' => (int) $rows->sum('amount'),
            ])
            ->sortByDesc('jumlah')
            ->values()
            ->all();
        $expenseTotal = (int) $expenses->sum('amount');

        $soldSkuIds = $orders->flatMap(fn (OmnichannelOrder $o) => $o->items->pluck('master_sku_id'))->filter()->unique();
        $lowStock = $soldSkuIds->isEmpty()
            ? []
            : MasterSku::query()
                ->whereIn('id', $soldSkuIds)
                ->where('is_bundle', false)
                ->where('is_active', true)
                ->whereColumn('stock_on_hand', '<=', 'safety_buffer')
                ->orderBy('stock_on_hand')
                ->limit(8)
                ->get(['sku', 'name', 'stock_on_hand', 'safety_buffer'])
                ->map(fn (MasterSku $s): array => [
                    'produk' => $s->name,
                    'sku' => $s->sku,
                    'stok' => (int) $s->stock_on_hand,
                    'batas_minimum' => (int) $s->safety_buffer,
                ])
                ->all();

        $costCoverage = $itemRevenue > 0 ? round($costRevenue / $itemRevenue * 100) : 0;
        $grossMargin = $costRevenue > 0 && $costCoverage >= 50
            ? round(($costRevenue - $costKnown) / $costRevenue * 100, 1)
            : null;

        $first = $orders->first()?->ordered_at?->timezone('Asia/Jakarta');
        $last = $orders->last()?->ordered_at?->timezone('Asia/Jakarta');

        return [
            'periode' => $label,
            'dari' => $from?->toDateString(),
            'sampai' => $to->toDateString(),
            'faktur_pertama' => $first?->toDateString(),
            'faktur_terakhir' => $last?->toDateString(),
            'jumlah_faktur' => $orders->count(),
            'omzet' => $revenue,
            'rata_rata_per_faktur' => $orders->count() > 0 ? (int) round($revenue / $orders->count()) : 0,
            'total_pcs' => array_sum(array_column($products, 'pcs')),
            'jumlah_pelanggan' => count($customers),
            'per_bulan' => array_values($monthly),
            'produk_teratas' => array_slice($products, 0, 8),
            'pelanggan_teratas' => array_slice($customers, 0, 8),
            'per_kanal' => array_values($channels),
            'biaya_bank' => $expenseRows,
            'total_biaya_bank' => $expenseTotal,
            'rasio_biaya_terhadap_omzet' => $revenue > 0 ? round($expenseTotal / $revenue * 100, 1) : null,
            'margin_kotor_persen' => $grossMargin,
            'cakupan_hpp_persen' => $costCoverage,
            'stok_menipis' => $lowStock,
        ];
    }

    public function aiReady(): bool
    {
        return $this->ai->isConfigured();
    }

    /**
     * Minta AI menulis analisis lalu simpan hasilnya.
     *
     * @throws RuntimeException bila AI belum diatur, data kosong, atau AI gagal menjawab.
     */
    public function analyze(User $user, string $period): AccurateInsight
    {
        if (! $this->ai->isConfigured()) {
            throw new RuntimeException('AI belum diatur. Minta Administrator mengisi kunci AI di Setelan API.');
        }

        $period = $this->normalizePeriod($period);
        $facts = $this->facts($period);

        if ($facts['jumlah_faktur'] === 0 && $facts['total_biaya_bank'] === 0) {
            throw new RuntimeException('Belum ada data Accurate di periode ini. Impor file Faktur Penjualan atau Histori Bank dulu.');
        }

        $text = $this->ai->write($this->prompt($facts), 'accurate.insight', 1800);

        if ($text === null) {
            throw new RuntimeException('AI belum bisa menjawab sekarang. Coba lagi beberapa menit lagi.');
        }

        [$from, $to] = $this->range($period);

        return AccurateInsight::query()->create([
            'period_from' => $from?->toDateString(),
            'period_to' => $to->toDateString(),
            'period_label' => self::PERIODS[$period],
            'facts' => $facts,
            'content' => $this->tidy($text),
            'model' => $this->ai->model(),
            'created_by' => $user->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private function prompt(array $facts): string
    {
        $json = json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        return <<<PROMPT
Anda analis bisnis untuk Junso, brand skincare Indonesia. Data berikut adalah ringkasan faktur penjualan dan pengeluaran bank yang diimpor dari Accurate Online. Pembacanya Owner yang sibuk.

Tulis analisis dalam bahasa Indonesia dengan bagian berikut, masing-masing diawali judul "## ":
## Ringkasan
## Produk
## Pelanggan
## Biaya dan Margin
## Langkah minggu ini

Aturan:
- Pakai hanya angka dari data. Jangan mengarang angka, tren, atau alasan yang tidak ada di data.
- Tulis uang dalam format Rp 1.234.567.
- Setiap bagian berisi 2 sampai 4 poin pendek berawalan "- ".
- "Langkah minggu ini" berisi 3 tindakan konkret yang bisa langsung dikerjakan.
- Kalau data terlalu sedikit untuk menyimpulkan sesuatu, katakan terus terang.
- Kalau margin_kotor_persen bernilai null, jelaskan bahwa HPP produk belum lengkap dan sarankan mengisinya di menu Keuangan.
- Tebalkan dengan **dua bintang** hanya angka penting atau nama produk, paling banyak dua kali per poin.
- Jangan pakai tanda kurung untuk penjelasan. Jangan pakai simbol &, tulis "dan".
- Maksimal 330 kata.

Data:
{$json}
PROMPT;
    }

    private function tidy(string $text): string
    {
        $text = str_replace(' & ', ' dan ', $text);
        $text = preg_replace('/^```[a-z]*\s*|\s*```$/m', '', $text) ?? $text;

        return trim($text);
    }
}
