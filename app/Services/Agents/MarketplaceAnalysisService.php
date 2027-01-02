<?php

namespace App\Services\Agents;

use App\Models\ChannelListing;
use App\Models\MarketplaceProductStat;
use App\Models\MasterSku;
use App\Services\AiInsightService;
use App\Services\Assistant\JunsoMarketingBrain;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Agen Analisis Marketplace. Mencocokkan data Seller Center per produk dan periode
 * dengan pesanan yang tercatat di CRM, lalu memberi satu hambatan dan satu saran uji.
 * Angka yang tidak ada di ekspor ditandai belum tersedia, tidak pernah diisi nol.
 * HPP dan data pembeli tidak pernah dipakai.
 */
class MarketplaceAnalysisService
{
    public const CHANNELS = ['tiktok' => 'TikTok Shop', 'shopee' => 'Shopee'];

    /** Kepala kolom ekspor Seller Center yang dikenali, dalam huruf kecil. */
    private const HEADERS = [
        'product_ref' => ['id produk', 'product id', 'id', 'kode produk', 'sku', 'product_id'],
        'product_name' => ['nama produk', 'product name', 'produk', 'product', 'nama'],
        'impressions' => ['impresi', 'impressions', 'tayangan produk', 'product impressions', 'impresi produk', 'dilihat'],
        'clicks' => ['klik', 'clicks', 'klik produk', 'product clicks', 'pengunjung produk', 'kunjungan produk'],
        'orders_paid' => ['pesanan dibayar', 'paid orders', 'pesanan', 'orders', 'pesanan siap dikirim', 'sku orders'],
        'orders_completed' => ['pesanan selesai', 'completed orders', 'selesai'],
        'units_sold' => ['unit terjual', 'units sold', 'produk terjual', 'items sold', 'terjual'],
        'gmv' => ['gmv', 'penjualan', 'omzet', 'total penjualan', 'sales'],
    ];

    public function __construct(private readonly AiInsightService $ai) {}

    /**
     * @param  list<list<string>>  $rows  baris pertama = kepala kolom
     * @return array{saved: int, skipped: int, missing: list<string>}
     */
    public function import(array $rows, string $channel, string $from, string $to, ?int $userId): array
    {
        $head = array_map(fn ($h): string => mb_strtolower(trim((string) $h)), $rows[0] ?? []);
        $col = [];
        foreach (self::HEADERS as $field => $names) {
            foreach ($head as $i => $h) {
                if (in_array($h, $names, true)) {
                    $col[$field] = $i;
                    break;
                }
            }
        }

        $missing = array_values(array_diff(['clicks', 'orders_paid', 'orders_completed'], array_keys($col)));
        if (! isset($col['product_ref']) && ! isset($col['product_name'])) {
            return ['saved' => 0, 'skipped' => count($rows) - 1, 'missing' => ['product_name']];
        }

        $saved = 0;
        $skipped = 0;
        foreach (array_slice($rows, 1) as $row) {
            $name = trim((string) ($row[$col['product_name'] ?? -1] ?? ''));
            $ref = trim((string) ($row[$col['product_ref'] ?? -1] ?? '')) ?: $name;
            if ($ref === '') {
                $skipped++;

                continue;
            }

            $num = fn (string $f): ?int => isset($col[$f]) ? $this->number($row[$col[$f]] ?? null) : null;

            MarketplaceProductStat::query()->updateOrCreate(
                ['channel_code' => $channel, 'product_ref' => mb_substr($ref, 0, 120), 'period_start' => $from, 'period_end' => $to],
                [
                    'product_name' => mb_substr($name !== '' ? $name : $ref, 0, 200),
                    'master_sku_id' => $this->matchSku($channel, $ref, $name),
                    'impressions' => $num('impressions'),
                    'clicks' => $num('clicks'),
                    'orders_paid' => $num('orders_paid'),
                    'orders_completed' => $num('orders_completed'),
                    'units_sold' => $num('units_sold'),
                    'gmv' => $num('gmv'),
                    'imported_by' => $userId,
                ],
            );
            $saved++;
        }

        return ['saved' => $saved, 'skipped' => $skipped, 'missing' => $missing];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function analyze(string $from, string $to, ?string $channel = null, bool $includeFinancial = false): array
    {
        $stats = MarketplaceProductStat::query()
            ->whereDate('period_start', '>=', $from)
            ->whereDate('period_end', '<=', $to)
            ->when($channel, fn ($q) => $q->where('channel_code', $channel))
            ->get();

        $rows = [];
        foreach ($stats as $s) {
            $key = $s->channel_code.'|'.($s->master_sku_id ? 'sku'.$s->master_sku_id : 'ref'.$s->product_ref);
            $row = $rows[$key] ?? [
                'channel' => $s->channel_code,
                'master_sku_id' => $s->master_sku_id,
                'product' => $s->product_name,
                'impressions' => null, 'clicks' => null, 'orders_paid' => null, 'orders_completed' => null,
                'units_sold' => null, 'gmv' => null,
            ];
            foreach (['impressions', 'clicks', 'orders_paid', 'orders_completed', 'units_sold', 'gmv'] as $f) {
                if ($s->{$f} !== null) {
                    $row[$f] = (int) ($row[$f] ?? 0) + (int) $s->{$f};
                }
            }
            $rows[$key] = $row;
        }

        // Pesanan yang tercatat di CRM untuk periode dan toko yang sama, sebagai pembanding.
        foreach ($this->crmOrders($from, $to, $channel) as $c) {
            $key = $c->code.'|sku'.$c->master_sku_id;
            $rows[$key] ??= [
                'channel' => $c->code,
                'master_sku_id' => (int) $c->master_sku_id,
                'product' => (string) $c->product_name,
                'impressions' => null, 'clicks' => null, 'orders_paid' => null, 'orders_completed' => null,
                'units_sold' => null, 'gmv' => null,
            ];
            $rows[$key]['crm_paid'] = (int) $c->paid;
            $rows[$key]['crm_completed'] = (int) $c->completed;
        }

        $periodClosed = CarbonImmutable::parse($to)->lte(CarbonImmutable::now('Asia/Jakarta')->subDays(7));

        $result = [];
        foreach ($rows as $row) {
            $row['crm_paid'] ??= 0;
            $row['crm_completed'] ??= 0;
            if (! $includeFinancial) {
                $row['gmv'] = null;
            }
            $row['channel_label'] = self::CHANNELS[$row['channel']] ?? $row['channel'];
            $row['ctr'] = $this->pct($row['clicks'], $row['impressions']);
            $row['conversion'] = $this->pct($row['orders_paid'], $row['clicks']);
            $row['completion'] = $this->pct($row['orders_completed'], $row['orders_paid']);
            $row['match'] = $this->matchState($row['orders_paid'], $row['crm_paid']);
            [$row['obstacle'], $row['test']] = $this->obstacle($row, $periodClosed);
            $result[] = $row;
        }

        usort($result, fn (array $a, array $b): int => [($b['orders_paid'] ?? -1), ($b['clicks'] ?? -1)] <=> [($a['orders_paid'] ?? -1), ($a['clicks'] ?? -1)]);

        return $result;
    }

    /**
     * Ringkasan untuk Neneng dan Owner. Pakai Gemini bila diatur, selain itu ringkasan aturan.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{engine: string, summary: string, obstacle: string, test: string}
     */
    public function summarize(array $rows, string $from, string $to): array
    {
        $compact = array_map(fn (array $r): array => [
            'produk' => $r['product'],
            'toko' => $r['channel_label'],
            'impresi' => $r['impressions'] ?? 'belum tersedia',
            'klik' => $r['clicks'] ?? 'belum tersedia',
            'dibayar' => $r['orders_paid'] ?? 'belum tersedia',
            'selesai' => $r['orders_completed'] ?? 'belum tersedia',
            'pesanan_crm' => $r['crm_paid'],
            'hambatan' => $r['obstacle'],
        ], array_slice($rows, 0, 15));

        if ($compact !== []) {
            $prompt = JunsoMarketingBrain::platformCore('marketplace_agent', false)."\n\n"
                ."Periode {$from} sampai {$to}. "
                .'Data per produk ada di JSON di bawah. Nilai "belum tersedia" artinya datanya belum ada, jangan dianggap nol dan jangan ditebak. '
                .'Tulis dalam bahasa Indonesia sederhana tanpa tanda kurung. Balas JSON murni dengan kunci: '
                .'ringkasan berisi 2 sampai 3 kalimat (kesimpulan duluan), hambatan berisi tepat satu hambatan terbesar di funnel, saran_uji berisi tepat satu uji 7 hari yang mengubah 1 variabel dan bisa diukur. '
                .'Jangan menyarankan mengubah harga atau iklan secara langsung, cukup usulan uji untuk diputuskan tim.'
                ."\n\n".json_encode($compact, JSON_UNESCAPED_UNICODE);

            $raw = $this->ai->promptJson($prompt, 'agent.marketplace');
            if (is_string($raw['ringkasan'] ?? null) && is_string($raw['hambatan'] ?? null) && is_string($raw['saran_uji'] ?? null)) {
                return ['engine' => 'gemini', 'summary' => $raw['ringkasan'], 'obstacle' => $raw['hambatan'], 'test' => $raw['saran_uji']];
            }
        }

        return $this->localSummary($rows);
    }

    /** @param list<array<string, mixed>> $rows */
    public function localSummary(array $rows): array
    {
        if ($rows === []) {
            return [
                'engine' => 'aturan',
                'summary' => 'Belum ada data Seller Center maupun pesanan CRM untuk periode ini.',
                'obstacle' => 'Data belum tersedia.',
                'test' => 'Unggah ekspor Seller Center untuk periode yang sama lalu jalankan ulang.',
            ];
        }

        $withData = array_filter($rows, fn (array $r): bool => $r['clicks'] !== null || $r['orders_paid'] !== null);
        $top = $rows[0];
        $focus = collect($rows)->first(fn (array $r): bool => ! str_starts_with((string) $r['obstacle'], 'Belum ada hambatan')) ?? $top;

        return [
            'engine' => 'aturan',
            'summary' => sprintf(
                '%d produk dicek, %d di antaranya punya data Seller Center. Produk teratas %s dengan %s pesanan dibayar.',
                count($rows),
                count($withData),
                $top['product'],
                $top['orders_paid'] ?? 'belum tersedia',
            ),
            'obstacle' => $focus['product'].': '.$focus['obstacle'],
            'test' => $focus['test'],
        ];
    }

    /** @return list<object> */
    private function crmOrders(string $from, string $to, ?string $channel): array
    {
        return DB::table('omnichannel_order_items as i')
            ->join('omnichannel_orders as o', 'o.id', '=', 'i.omnichannel_order_id')
            ->join('channels as c', 'c.id', '=', 'o.channel_id')
            ->whereNotNull('i.master_sku_id')
            ->whereIn('c.code', $channel ? [$channel] : array_keys(self::CHANNELS))
            ->where('o.ordered_at', '>=', CarbonImmutable::parse($from, 'Asia/Jakarta')->startOfDay()->utc())
            ->where('o.ordered_at', '<', CarbonImmutable::parse($to, 'Asia/Jakarta')->addDay()->startOfDay()->utc())
            ->groupBy('c.code', 'i.master_sku_id')
            ->selectRaw("c.code, i.master_sku_id, MAX(i.product_name) as product_name,
                COUNT(DISTINCT CASE WHEN o.status_unified NOT IN ('unpaid','cancelled') THEN o.id END) as paid,
                COUNT(DISTINCT CASE WHEN o.status_unified = 'completed' THEN o.id END) as completed")
            ->get()
            ->all();
    }

    /** @return array{0: string, 1: string} */
    private function obstacle(array $r, bool $periodClosed): array
    {
        if ($r['clicks'] === null && $r['orders_paid'] === null) {
            return ['Data Seller Center belum tersedia untuk produk ini.', 'Unggah ekspor Seller Center produk ini untuk periode yang sama.'];
        }
        if ($r['match'] === 'selisih') {
            return [
                sprintf('Pesanan dibayar di Seller Center %d, di CRM %d.', $r['orders_paid'], $r['crm_paid']),
                'Cocokkan ulang ekspor dengan toko dan rentang tanggal yang sama sebelum mengambil keputusan.',
            ];
        }
        if ($r['ctr'] !== null && (int) $r['impressions'] >= 500 && $r['ctr'] < 2) {
            return [
                sprintf('Produk jarang diklik, CTR %s%% dari %s impresi.', $this->fmt($r['ctr']), number_format((int) $r['impressions'], 0, ',', '.')),
                'Uji 2 foto sampul utama selama 7 hari, bandingkan CTR sebelum dan sesudah.',
            ];
        }
        if ($r['conversion'] !== null && (int) $r['clicks'] >= 50 && $r['conversion'] < 2) {
            return [
                sprintf('Banyak klik tapi sedikit yang bayar, konversi %s%%.', $this->fmt($r['conversion'])),
                'Uji perbaikan 3 foto pertama dan judul manfaat di halaman produk selama 7 hari, bandingkan konversi.',
            ];
        }
        if ($periodClosed && $r['completion'] !== null && (int) $r['orders_paid'] >= 5 && $r['completion'] < 80) {
            return [
                sprintf('Hanya %s%% pesanan dibayar yang selesai.', $this->fmt($r['completion'])),
                'Catat alasan batal dan retur 7 hari ke depan di QC Komplain, lalu uji pesan konfirmasi sebelum kirim.',
            ];
        }
        if ($r['clicks'] !== null && (int) $r['clicks'] < 50) {
            return [
                sprintf('Klik masih sedikit, baru %d klik.', (int) $r['clicks']),
                'Uji 1 video pendek baru atau pin produk saat Live selama 7 hari, bandingkan jumlah klik.',
            ];
        }

        return ['Belum ada hambatan besar dari data yang tersedia.', 'Uji bundling dengan produk pendamping selama 7 hari, bandingkan pesanan dibayar.'];
    }

    private function matchState(?int $sellerCenter, int $crm): string
    {
        if ($sellerCenter === null) {
            return 'belum tersedia';
        }
        if ($crm === 0) {
            return 'hanya seller center';
        }

        return abs($sellerCenter - $crm) <= max(1, (int) round($sellerCenter * 0.1)) ? 'cocok' : 'selisih';
    }

    private function matchSku(string $channel, string $ref, string $name): ?int
    {
        $byListing = ChannelListing::query()
            ->whereHas('channel', fn ($q) => $q->where('code', $channel))
            ->where(fn ($q) => $q->where('external_product_id', $ref)->orWhere('external_sku', $ref))
            ->value('master_sku_id');
        if ($byListing) {
            return (int) $byListing;
        }

        $sku = MasterSku::query()
            ->where('sku', $ref)
            ->when($name !== '', fn ($q) => $q->orWhere('name', $name)->orWhere('product_name', $name))
            ->value('id');

        return $sku ? (int) $sku : null;
    }

    private function number(mixed $value): ?int
    {
        $v = trim((string) $value);
        if ($v === '' || $v === '-' || strtolower($v) === 'n/a') {
            return null;
        }
        $v = preg_replace('/[^\d,.\-]/', '', $v) ?? '';
        // Format Indonesia: titik ribuan, koma desimal.
        if (preg_match('/^\d{1,3}(\.\d{3})+(,\d+)?$/', $v) === 1) {
            $v = str_replace(['.', ','], ['', '.'], $v);
        } else {
            $v = str_replace(',', '', $v);
        }

        return is_numeric($v) ? max(0, (int) round((float) $v)) : null;
    }

    private function pct(?int $part, ?int $whole): ?float
    {
        if ($part === null || $whole === null || $whole === 0) {
            return null;
        }

        return round($part / $whole * 100, 2);
    }

    private function fmt(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, ',', '.'), '0'), ',');
    }
}
