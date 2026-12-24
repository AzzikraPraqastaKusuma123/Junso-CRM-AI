<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Enums\RfmSegment;
use App\Enums\TaskStatus;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\CrmCustomer;
use App\Models\DailyTask;
use App\Models\LoginAuditLog;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\SyncLog;
use App\Models\User;
use App\Services\Assistant\ActionService;
use App\Services\Assistant\AssistantAnalyticsToolkit;
use App\Services\Assistant\AssistantIntelligenceService;
use App\Services\Assistant\BriefingService;
use App\Services\Assistant\UnifiedPlatformHubService;
use App\Services\Assistant\Concerns\HandlesCommands;
use App\Services\Assistant\DataCatalog;
use App\Services\Assistant\FileService;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Asisten chat CRM.
 *
 * Versi ini berjalan tanpa model AI: pertanyaan berbahasa Indonesia dikenali
 * lewat kata kunci (maksud, periode, nama produk), lalu dijawab dari data
 * asli di database. Jawaban berbentuk terstruktur (teks + blok angka/diagram),
 * sehingga nanti model AI cukup dipasang di depan sebagai "penerjemah"
 * pertanyaan → maksud, tanpa mengubah tampilan maupun aturan akses.
 *
 * Aturan peran:
 *  - Owner: semua data, termasuk rupiah.
 *  - Karyawan: data operasional tanpa rupiah.
 *  - Administrator: hanya data sistem (koneksi, sinkron, login, akun).
 */
class AssistantService
{
    use HandlesCommands;

    private const TZ = 'Asia/Jakarta';

    private const CHANNEL_LABEL = [
        'web_junso' => 'Website',
        'shopee' => 'Shopee',
        'tiktok' => 'TikTok Shop',
    ];

    private const CHANNEL_COLOR = [
        'web_junso' => '#2c3b7e',
        'shopee' => '#ee4d2d',
        'tiktok' => '#14b8a6',
    ];

    /** Kata yang tidak dipakai untuk mencocokkan nama produk. */
    private const STOP_WORDS = [
        'junso', 'produk', 'yang', 'dan', 'untuk', 'dari', 'berapa', 'gimana', 'bagaimana',
        'stok', 'stock', 'jual', 'terjual', 'penjualan', 'laku', 'analisis', 'laporan',
        'ml', 'oz', 'fl', 'gr', 'pcs', 'satuan', 'hari', 'bulan', 'minggu', 'tahun', 'ini',
        'lalu', 'kemarin', 'semua', 'tolong', 'dong', 'kak', 'apa', 'saja', 'aja', 'per',
    ];

    public function __construct(
        private readonly SalesAnalyticsService $analytics,
        private readonly ErpReportService $erp,
        private readonly ShopeeAdapter $shopee,
        private readonly TikTokShopAdapter $tiktok,
        private readonly DataCatalog $catalog,
        private readonly ActionService $actions,
        private readonly FileService $files,
    ) {}

    /**
     * Pintu masuk mesin aturan. Perintah (kirim NOT, ACC tugas, buat file,
     * lapor ke Admin) ditangani lebih dulu; selain itu dijawab dari data.
     *
     * @param  array{intent?: string|null, product_id?: int|null}  $context  konteks jawaban sebelumnya
     * @param  list<string>  $fileIds  file yang dilampirkan pengguna
     * @param  list<array{role: string, text: string}>  $history
     * @return array{reply: string, blocks: list<array<string, mixed>>, suggestions: list<string>, context: array<string, mixed>, engine: string}
     */
    public function answer(User $user, string $message, array $context = [], ?string $page = null, array $fileIds = [], array $history = []): array
    {
        $res = $this->commandAnswer($user, $message, $page, $fileIds, $history, $context);

        return $res ?? $this->dataAnswer($user, $message, $context, $page);
    }

    /**
     * Jawaban dari data (tanpa aksi).
     *
     * @param  array{intent?: string|null, product_id?: int|null}  $context
     * @return array{reply: string, blocks: list<array<string, mixed>>, suggestions: list<string>, context: array<string, mixed>, engine: string}
     */
    public function dataAnswer(User $user, string $message, array $context = [], ?string $page = null): array
    {
        $role = $user->userRole();
        $text = $this->normalize($message);
        $owner = $role === UserRole::Owner;

        if ($this->has($text, '\b(database|basis data|data apa saja|data apa aja|isi data|tabel|semua data)\b')) {
            return $this->finish($this->catalogAnswer($user), ['intent' => 'catalog']);
        }

        if ($role === UserRole::Administrator) {
            return $this->finish($this->adminAnswer($text), []);
        }

        $period = $this->resolvePeriod($text);
        $intent = $this->detectIntent($text);
        $product = $this->matchProduct($text);

        // Pertanyaan lanjutan ("kalau 7 hari?", "stoknya berapa?") memakai konteks sebelumnya.
        if ($product['match'] === null && $intent !== 'product' && in_array($intent, [null, 'stock', 'sales'], true)
            && ! empty($context['product_id']) && $this->isFollowUp($text)) {
            $product['match'] = MasterSku::query()->find((int) $context['product_id']);
        }
        if ($intent === null && $product['match'] === null && ! empty($context['intent']) && $period['explicit']) {
            $intent = (string) $context['intent'];
        }

        if ($product['match'] !== null && ! in_array($intent, ['tiered_promo', 'all_platforms_hub', 'meta_hub', 'marketplace_suite', 'agents_hub', 'anomaly', 'simulate', 'winning_formula', 'meeting_pack', 'live', 'content', 'customers', 'tasks', 'orders'], true)) {
            $res = $this->productAnswer($product['match'], $period, $owner, $intent === 'stock');

            return $this->finish($res, ['intent' => 'product', 'product_id' => $product['match']->id]);
        }

        if ($product['match'] === null && count($product['candidates']) > 1 && in_array($intent, [null, 'sales', 'stock', 'top'], true)) {
            return $this->finish([
                'reply' => 'Ada beberapa produk yang mirip. Maksud Anda yang mana?',
                'blocks' => [],
                'suggestions' => array_map(fn (string $n): string => "Analisis {$n}", array_slice($product['candidates'], 0, 4)),
            ], []);
        }

        $res = match ($intent) {
            'tiered_promo' => $this->tieredPromoAnswer($user, $product['match']),
            'all_platforms_hub' => $this->allPlatformsHubAnswer($user, $period),
            'meta_hub' => $this->metaHubAnswer($user, $period),
            'marketplace_suite' => $this->marketplaceSuiteAnswer($user, $period),
            'agents_hub' => $this->agentsHubAnswer($user),
            'anomaly' => $this->anomalyAnswer($user),
            'simulate' => $this->simulateAnswer($user, $message, $product['match']),
            'winning_formula' => $this->winningFormulaAnswer($user, $period),
            'meeting_pack' => $this->meetingPackAnswer($user),
            'help' => $this->helpAnswer($user, $page),
            'finance' => ! $owner ? $this->noRupiahAnswer()
                : ($this->has($text, '\bproduk\b') ? $this->topProductsAnswer($period, true, 'profit') : $this->financeAnswer($period)),
            'slow' => $this->slowAnswer($owner),
            'stock' => $this->stockAnswer(),
            'live' => $this->liveAnswer($period, $owner),
            'content' => $this->contentAnswer($period, $owner),
            'affiliate' => $this->affiliateAnswer($owner),
            'strategy' => $this->strategyAnswer($user, $owner),
            'top' => $this->topProductsAnswer($period, $owner),
            'channels' => $this->channelAnswer($period, $owner),
            'orders' => $this->ordersAnswer(),
            'customers' => $this->customersAnswer($owner),
            'tasks' => $this->tasksAnswer($user, $owner),
            'connection' => $this->connectionAnswer(),
            'sales' => $this->salesAnswer($period, $owner),
            default => $this->fallbackAnswer($user, $page),
        };

        return $this->finish($res, ['intent' => $intent]);
    }

    // ---------------------------------------------------------------------
    // Pengenalan pertanyaan
    // ---------------------------------------------------------------------

    private function normalize(string $message): string
    {
        $t = Str::lower(Str::ascii($message));
        $t = preg_replace('/[^a-z0-9\s\-]/', ' ', $t) ?? $t;

        return ' '.trim(preg_replace('/\s+/', ' ', $t) ?? $t).' ';
    }

    private function has(string $text, string $pattern): bool
    {
        return (bool) preg_match('/'.$pattern.'/', $text);
    }

    private function detectIntent(string $t): ?string
    {
        $rules = [
            'tiered_promo' => '\b(beli 2 gratis 1|beli 3 gratis 2|promo bertingkat|promo 2 1|promo 3 2|2 gratis 1|3 gratis 2)\b',
            'all_platforms_hub' => '\b(semua platform|seluruh platform|lintas platform|ekosistem|semua ai|hub platform|gabungan platform)\b',
            'meta_hub' => '\b(meta|meta ads|instagram|facebook|threads|capi)\b',
            'marketplace_suite' => '\b(tiktok shop vs shopee|tiktok vs shopee|shopee vs tiktok|funnel seller center|suite tiktok|suite shopee)\b',
            'agents_hub' => '\b(agen ai|tim ai marketing|asisten konten|qc dan komplain|analisis marketplace|brief konten)\b',
            'anomaly' => '\b(anomali|radar|kebocoran|bocor|dead stock|stok mati|terhambat|lonjakan batal|retur naik|margin tipis)\b',
            'simulate' => '\b(simulasi|what if|what-if|kalau diskon|kalo diskon|jika diskon|diskon aman|target omzet|target bulanan|kejar target)\b',
            'winning_formula' => '\b(formula menang|jam emas|jam beli|performa host|host terbaik|hook terbaik|pilar terbaik|korelasi live|korelasi konten)\b',
            'meeting_pack' => '\b(bahan rapat|paket rapat|rapat mingguan|notulen mingguan)\b',
            'help' => '\b(halo|hai|hi|hello|bantuan|help|bisa apa|menu|panduan|cara pakai)\b',
            'slow' => '\b(kurang laku|tidak laku|ga laku|gak laku|nggak laku|belum laku|lambat|slow moving|jarang terjual)\b',
            'finance' => '\b(laba|profit|untung|rugi|margin|hpp|modal|keuangan|pendapatan|biaya|iklan|roas|net payout|uang bersih|omzet|omset|revenue)\b',
            'live' => '\b(live|siaran|live streaming|host|jam live)\b',
            'content' => '\b(konten|content|video|postingan|posting|post|pilar|reels|fyp|views)\b',
            'affiliate' => '\b(affiliate|afiliasi|kreator|creator|komisi|tracking link|link affiliate)\b',
            'strategy' => '\b(strategi|rekomendasi|saran hari ini|saran bisnis|fokus hari ini|rencana)\b',
            'stock' => '\b(stok|stock|habis|menipis|restock|restok|gudang|persediaan|kosong)\b',
            'orders' => '\b(pesanan|order|siap kirim|perlu dikirim|belum bayar|resi|kemas|packing|dikirim)\b',
            'customers' => '\b(pelanggan|customer|pembeli|member|vip|segmen|rfm|loyal)\b',
            'tasks' => '\b(tugas|not|catatan|task|kerjaan|pekerjaan)\b',
            'connection' => '\b(sinkron|sync|koneksi|terhubung|tersambung|integrasi|webhook|api)\b',
            'channels' => '\b(kanal|channel|platform|marketplace|toko mana|per toko|bandingkan|perbandingan|shopee|tiktok|website|web)\b',
            'top' => '\b(terlaris|paling laku|paling banyak|best seller|bestseller|top|ranking|peringkat|produk apa)\b',
            'sales' => '\b(penjualan|jualan|terjual|ringkasan|rangkuman|laporan|performa|analisis|analisa|evaluasi|gimana|bagaimana|trend|tren|naik|turun|hari ini)\b',
        ];

        foreach ($rules as $intent => $pattern) {
            if ($this->has($t, $pattern)) {
                return $intent;
            }
        }

        return null;
    }

    private function isFollowUp(string $t): bool
    {
        return $this->has($t, '\b(nya|itu|tsb|tersebut|kalau|kalo|gimana|bagaimana|berapa|stoknya|penjualannya|lakunya)\b')
            || str_word_count(trim($t)) <= 4;
    }

    /**
     * @return array{start: Carbon, end: Carbon, label: string, explicit: bool, all: bool}
     */
    private function resolvePeriod(string $t): array
    {
        $today = now(self::TZ)->startOfDay();
        $tomorrow = $today->copy()->addDay();
        $make = fn ($s, $e, string $label, bool $all = false): array => [
            'start' => $s->copy()->utc(), 'end' => $e->copy()->utc(), 'label' => $label, 'explicit' => true, 'all' => $all,
        ];

        if ($this->has($t, '\bhari ini\b')) {
            return $make($today, $tomorrow, 'hari ini');
        }
        if ($this->has($t, '\bkemarin\b')) {
            return $make($today->copy()->subDay(), $today, 'kemarin');
        }
        if ($this->has($t, '\bminggu (ini|sekarang)\b')) {
            return $make($today->copy()->startOfWeek(), $tomorrow, 'minggu ini');
        }
        if ($this->has($t, '\bminggu (lalu|kemarin)\b')) {
            $s = $today->copy()->startOfWeek()->subWeek();

            return $make($s, $s->copy()->addWeek(), 'minggu lalu');
        }
        if ($this->has($t, '\bbulan (ini|sekarang)\b')) {
            return $make($today->copy()->startOfMonth(), $tomorrow, 'bulan ini');
        }
        if ($this->has($t, '\bbulan (lalu|kemarin)\b')) {
            $s = $today->copy()->startOfMonth()->subMonthNoOverflow();

            return $make($s, $s->copy()->addMonthNoOverflow(), 'bulan lalu');
        }
        if ($this->has($t, '\btahun (ini|sekarang)\b')) {
            return $make($today->copy()->startOfYear(), $tomorrow, 'tahun ini');
        }
        if (preg_match('/\b(\d{1,3}) ?(hari|hr)\b/', $t, $m)) {
            $n = max(1, min(366, (int) $m[1]));

            return $make($today->copy()->subDays($n - 1), $tomorrow, "{$n} hari terakhir");
        }
        if (preg_match('/\b(\d{1,2}) ?bulan\b/', $t, $m)) {
            $n = max(1, min(12, (int) $m[1]));

            return $make($today->copy()->subMonthsNoOverflow($n), $tomorrow, "{$n} bulan terakhir");
        }
        if ($this->has($t, '\b(semua|sepanjang|selama ini|all time|keseluruhan|total)\b')) {
            return $make($this->firstOrderDay(), $tomorrow, 'sepanjang waktu', true);
        }

        return [...$make($today->copy()->subDays(29), $tomorrow, '30 hari terakhir'), 'explicit' => false];
    }

    private function firstOrderDay(): Carbon
    {
        $first = OmnichannelOrder::query()->whereIn('status_unified', ErpReportService::PAID_STATUSES)->min('ordered_at');

        return $first !== null
            ? Carbon::parse($first)->timezone(self::TZ)->startOfDay()
            : now(self::TZ)->startOfDay()->subDays(29);
    }

    /**
     * Bila periode tidak disebut dan 30 hari terakhir kosong, pakai seluruh data
     * agar jawaban tetap berguna, dan beri tahu pengguna.
     *
     * @param  array{start: Carbon, end: Carbon, label: string, explicit: bool, all: bool}  $period
     * @return array{0: array{start: Carbon, end: Carbon, label: string, explicit: bool, all: bool}, 1: string|null}
     */
    private function widenIfEmpty(array $period): array
    {
        $has = OmnichannelOrder::query()
            ->whereIn('status_unified', ErpReportService::PAID_STATUSES)
            ->where('ordered_at', '>=', $period['start'])
            ->where('ordered_at', '<', $period['end'])
            ->exists();

        if ($has) {
            return [$period, null];
        }

        $last = OmnichannelOrder::query()->whereIn('status_unified', ErpReportService::PAID_STATUSES)->max('ordered_at');
        if ($last === null) {
            return [$period, null];
        }

        // Periode disebut jelas oleh pengguna: hormati, tapi jelaskan kenapa kosong.
        if ($period['explicit']) {
            return [$period, "Belum ada pesanan lunas {$period['label']}. Pesanan lunas terakhir tanggal {$this->day($last)}; tanyakan \"sepanjang waktu\" untuk melihat semua data."];
        }

        $wide = [
            'start' => $this->firstOrderDay()->utc(),
            'end' => now(self::TZ)->startOfDay()->addDay()->utc(),
            'label' => 'sepanjang waktu',
            'explicit' => false,
            'all' => true,
        ];

        return [$wide, '30 hari terakhir belum ada pesanan lunas (terakhir '.$this->day($last).'), jadi saya pakai data sepanjang waktu.'];
    }

    /**
     * @return array{match: MasterSku|null, candidates: list<string>}
     */
    private function matchProduct(string $t): array
    {
        $skus = MasterSku::query()->where('is_active', true)->get();
        $wantsBundle = $this->has($t, '\b(paket|bundle|bundling)\b');
        $wantsPackaging = $this->has($t, '\b(kemasan|box|dus|label|stiker|botol|bahan)\b');

        foreach ($skus as $sku) {
            if (str_contains($t, ' '.Str::lower($sku->sku).' ')) {
                return ['match' => $sku, 'candidates' => []];
            }
        }

        $scores = [];
        foreach ($skus as $sku) {
            $words = collect(preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii((string) $sku->name))) ?: [])
                ->filter(fn (string $w): bool => strlen($w) >= 3 && ! in_array($w, self::STOP_WORDS, true) && ! ctype_digit($w))
                ->unique();
            $score = $words->filter(fn (string $w): bool => str_contains($t, ' '.$w.' '))->count();
            if ($score > 0) {
                $score += ((bool) $sku->is_bundle === $wantsBundle) ? 0.5 : 0;
                // Produk jual diutamakan; bahan kemasan hanya bila memang disebut.
                $score += ((bool) $sku->is_sellable !== $wantsPackaging) ? 1 : 0;
                $scores[] = ['sku' => $sku, 'score' => $score];
            }
        }

        if ($scores === []) {
            return ['match' => null, 'candidates' => []];
        }

        usort($scores, fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        $best = $scores[0]['score'];
        $top = array_values(array_filter($scores, fn (array $s): bool => $s['score'] === $best));

        if (count($top) === 1) {
            return ['match' => $top[0]['sku'], 'candidates' => []];
        }

        return ['match' => null, 'candidates' => array_map(fn (array $s): string => (string) $s['sku']->name, $top)];
    }

    // ---------------------------------------------------------------------
    // Jawaban
    // ---------------------------------------------------------------------

    /**
     * @param  array{start: Carbon, end: Carbon, label: string, explicit: bool, all: bool}  $period
     * @return array<string, mixed>
     */
    private function build(array $period, bool $owner): array
    {
        return $this->analytics->build($period['start'], $period['end'], $owner, null, $owner);
    }

    /**
     * @param  array{start: Carbon, end: Carbon, label: string, explicit: bool, all: bool}  $period
     * @return array<string, mixed>
     */
    private function salesAnswer(array $period, bool $owner): array
    {
        [$period, $note] = $this->widenIfEmpty($period);
        $d = $this->build($period, $owner);
        $s = $d['summary'];

        $stats = [
            ['label' => 'Pcs terjual', 'value' => $this->num($s['total_units']).' pcs', 'hint' => $period['all'] ? null : $this->growthText($s['units_growth'])],
            ['label' => 'Pesanan lunas', 'value' => $this->num($s['orders_count']), 'hint' => $period['all'] ? null : $this->growthText($s['orders_growth'])],
            ['label' => 'Produk terjual', 'value' => $this->num($s['products_sold']).' produk'],
        ];
        if ($owner) {
            $stats[] = ['label' => 'Omzet', 'value' => $this->rp((int) $s['revenue']), 'hint' => $period['all'] ? null : $this->growthText($s['revenue_growth'])];
        } else {
            $stats[] = ['label' => 'Rata-rata', 'value' => $s['avg_units_per_day'].' pcs/hari'];
        }

        $lines = [];
        if ($note) {
            $lines[] = $note;
        }
        $lines[] = "Ringkasan penjualan {$period['label']}: **{$this->num($s['total_units'])} pcs** dari **{$this->num($s['orders_count'])} pesanan lunas**"
            .($owner ? ', omzet **'.$this->rp((int) $s['revenue']).'**' : '').'.';

        $top = collect($d['products'])->firstWhere('total_out', '>', 0);
        if ($top) {
            $lines[] = "Produk terlaris: **{$top['name']}** ({$this->num($top['total_out'])} pcs).";
        }

        $blocks = [
            ['type' => 'stats', 'items' => $stats],
            $this->trendBlock($d['trend'], 'Pcs terjual'),
            $this->channelBlock($s['channel_units'], 'Pcs per kanal'),
        ];

        $insights = collect($d['insights'])->take(4)->map(fn (array $i): array => [
            'text' => $i['title'].'. '.$i['detail'],
            'tone' => $i['tone'],
        ])->all();
        if ($insights !== []) {
            $blocks[] = ['type' => 'list', 'title' => 'Catatan analisis', 'items' => $insights];
        }

        return [
            'reply' => implode("\n\n", $lines),
            'blocks' => array_values(array_filter($blocks)),
            'suggestions' => ['Produk terlaris', 'Perbandingan per kanal', 'Stok yang hampir habis', $owner ? 'Laba bulan ini' : 'Pesanan siap kirim'],
            'link' => ['label' => 'Buka Analisis Penjualan', 'href' => '/sales-analytics'],
        ];
    }

    /**
     * @param  array{start: Carbon, end: Carbon, label: string, explicit: bool, all: bool}  $period
     * @return array<string, mixed>
     */
    private function productAnswer(MasterSku $sku, array $period, bool $owner, bool $stockFocus): array
    {
        [$period, $note] = $this->widenIfEmpty($period);
        $d = $this->build($period, $owner);
        $p = collect($d['products'])->firstWhere('id', $sku->id);

        if ($p === null) {
            // Bahan kemasan / barang non-jual: cukup tampilkan stok gudangnya.
            $sku->loadMissing('bundleItems.component');
            $stock = $sku->effectiveStock();
            $min = (int) $sku->safety_buffer;

            return [
                'reply' => "**{$sku->name}** ({$sku->sku}) adalah bahan/barang non-jual. Stok gudang **{$this->num($stock)} pcs**, batas minimum {$this->num($min)} pcs."
                    .($stock <= $min ? "\n\n⚠️ Sudah di bawah batas minimum, perlu dipesan ulang." : ''),
                'blocks' => [['type' => 'stats', 'items' => [
                    ['label' => 'Stok', 'value' => $this->num($stock).' pcs', 'tone' => $stock <= $min ? 'danger' : null],
                    ['label' => 'Batas minimum', 'value' => $this->num($min).' pcs'],
                ]]],
                'suggestions' => ['Stok yang hampir habis', 'Produk terlaris'],
                'link' => ['label' => 'Buka Stok Gudang', 'href' => '/inventory'],
            ];
        }

        $lines = [];
        if ($note) {
            $lines[] = $note;
        }

        $daysLeft = $p['days_left'];
        $stockLine = "Stok saat ini **{$this->num($p['stock'])} pcs**";
        $stockLine .= $daysLeft !== null
            ? ", cukup sekitar **{$this->runway($daysLeft)}** dengan laju jual {$p['daily_rate']} pcs/hari."
            : ($p['total_out'] > 0 ? '.' : ', belum ada penjualan untuk menghitung perkiraan habis.');

        if ($stockFocus) {
            $lines[] = "**{$p['name']}** ({$p['sku']}). ".$stockLine;
        } else {
            $lines[] = "**{$p['name']}** ({$p['sku']}) {$period['label']}: **{$this->num($p['total_out'])} pcs** keluar"
                .($p['via_bundle'] > 0 ? " (termasuk {$this->num($p['via_bundle'])} pcs lewat paket)" : '')
                .($period['all'] ? '' : ', '.$this->growthText($p['growth'], 'dibanding periode sebelumnya')).'.';
            $lines[] = $stockLine;
        }

        if ($daysLeft !== null && $daysLeft <= 14) {
            $lines[] = '⚠️ Stok perlu segera diisi ulang.';
        }

        $main = collect($p['channels'])->filter()->sortDesc();
        if ($main->isNotEmpty()) {
            $lines[] = 'Paling banyak terjual di **'.self::CHANNEL_LABEL[(string) $main->keys()->first()].'**.';
        }
        if ($p['units_live'] > 0 || $p['units_content'] > 0) {
            $lines[] = "Dari Live: {$this->num($p['units_live'])} pcs, dari konten: {$this->num($p['units_content'])} pcs.";
        }

        $stats = [
            ['label' => 'Terjual', 'value' => $this->num($p['total_out']).' pcs', 'hint' => $period['all'] ? null : $this->growthText($p['growth'])],
            ['label' => 'Stok', 'value' => $this->num($p['stock']).' pcs', 'tone' => $daysLeft !== null && $daysLeft <= 14 ? 'danger' : null],
            ['label' => 'Perkiraan habis', 'value' => $daysLeft !== null ? $this->runway($daysLeft) : '—'],
        ];
        if ($owner) {
            $stats[] = ['label' => 'Omzet', 'value' => $this->rp((int) $p['revenue'])];
            $stats[] = ['label' => 'Laba kotor', 'value' => $p['gross_profit'] !== null ? $this->rp((int) $p['gross_profit']) : 'HPP belum diisi'];
        }

        $daily = $this->productDaily($sku, $period);

        return [
            'reply' => implode("\n\n", $lines),
            'blocks' => array_values(array_filter([
                ['type' => 'stats', 'items' => $stats],
                $this->channelBlock($p['channels'], 'Pcs per kanal'),
                $daily ? $this->trendBlock($daily, 'Pcs terjual') : null,
            ])),
            'suggestions' => ['Stoknya cukup berapa lama?', 'Kalau 7 hari terakhir?', 'Produk terlaris', 'Stok yang hampir habis'],
            'link' => ['label' => 'Buka di Analisis Penjualan', 'href' => '/sales-analytics'],
        ];
    }

    /**
     * Tren harian satu produk (pcs langsung, tanpa paket) untuk diagram.
     *
     * @param  array{start: Carbon, end: Carbon, label: string, explicit: bool, all: bool}  $period
     * @return list<array{label: string, total: int, date: string}>
     */
    private function productDaily(MasterSku $sku, array $period): array
    {
        $rows = OmnichannelOrder::query()
            ->whereIn('status_unified', ErpReportService::PAID_STATUSES)
            ->where('ordered_at', '>=', $period['start'])
            ->where('ordered_at', '<', $period['end'])
            ->with(['items' => fn ($q) => $q->where(fn ($w) => $w->where('master_sku_id', $sku->id)->orWhere('sku', $sku->sku))])
            ->get();

        $byDay = [];
        foreach ($rows as $o) {
            $qty = (int) $o->items->filter(fn ($i): bool => (int) $i->master_sku_id === $sku->id || $i->sku === $sku->sku)->sum('qty');
            if ($qty > 0) {
                $key = $o->ordered_at->copy()->timezone(self::TZ)->toDateString();
                $byDay[$key] = ($byDay[$key] ?? 0) + $qty;
            }
        }

        if ($byDay === []) {
            return [];
        }

        $out = [];
        $cursor = $period['start']->copy()->timezone(self::TZ)->startOfDay();
        $end = $period['end']->copy()->timezone(self::TZ);
        while ($cursor < $end) {
            $key = $cursor->toDateString();
            $out[] = ['date' => $key, 'label' => $cursor->translatedFormat('d M'), 'total' => (int) ($byDay[$key] ?? 0)];
            $cursor->addDay();
        }

        return $out;
    }

    /**
     * @param  array{start: Carbon, end: Carbon, label: string, explicit: bool, all: bool}  $period
     * @return array<string, mixed>
     */
    private function topProductsAnswer(array $period, bool $owner, string $by = 'units'): array
    {
        [$period, $note] = $this->widenIfEmpty($period);
        $d = $this->build($period, $owner);
        $byProfit = $by === 'profit' && $owner;
        $top = collect($d['products'])->where('total_out', '>', 0)
            ->sortByDesc($byProfit ? fn (array $p): int => (int) ($p['gross_profit'] ?? $p['revenue'] ?? 0) : 'total_out')
            ->take(8)->values();

        if ($top->isEmpty()) {
            return [
                'reply' => "Belum ada produk terjual {$period['label']}.",
                'blocks' => [],
                'suggestions' => ['Penjualan sepanjang waktu', 'Stok yang hampir habis'],
            ];
        }

        $first = $top->first();
        $reply = ($note ? $note."\n\n" : '').($byProfit
            ? "Produk dengan laba kotor terbesar {$period['label']}: **{$first['name']}**"
                .($first['gross_profit'] !== null ? ' ('.$this->rp((int) $first['gross_profit']).').' : '. HPP-nya belum diisi, jadi urutan memakai omzet.')
            : "Produk terlaris {$period['label']} adalah **{$first['name']}** dengan **{$this->num($first['total_out'])} pcs**.");

        $columns = ['Produk', 'Pcs', 'Stok', 'Habis dlm'];
        if ($owner) {
            $columns[] = 'Omzet';
        }

        return [
            'reply' => $reply,
            'blocks' => [
                $byProfit ? [
                    'type' => 'bar',
                    'title' => 'Laba kotor per produk',
                    'unit' => 'rp',
                    'items' => $top->map(fn (array $p): array => ['label' => $p['name'], 'value' => (int) ($p['gross_profit'] ?? $p['revenue'] ?? 0)])->all(),
                ] : [
                    'type' => 'bar',
                    'title' => 'Pcs terjual per produk',
                    'unit' => 'pcs',
                    'items' => $top->map(fn (array $p): array => ['label' => $p['name'], 'value' => $p['total_out']])->all(),
                ],
                [
                    'type' => 'table',
                    'columns' => $columns,
                    'rows' => $top->map(function (array $p) use ($owner): array {
                        $row = [$p['name'], $this->num($p['total_out']), $this->num($p['stock']), $p['days_left'] !== null ? $this->runway($p['days_left']) : '—'];
                        if ($owner) {
                            $row[] = $this->rp((int) $p['revenue']);
                        }

                        return $row;
                    })->all(),
                ],
            ],
            'suggestions' => ["Analisis {$first['name']}", 'Produk yang kurang laku', 'Perbandingan per kanal'],
            'link' => ['label' => 'Buka Analisis Penjualan', 'href' => '/sales-analytics'],
        ];
    }

    /**
     * Produk jual yang punya stok tapi tidak terjual 30 hari terakhir.
     *
     * @return array<string, mixed>
     */
    private function slowAnswer(bool $owner): array
    {
        $d = $this->analytics->build(now(self::TZ)->startOfDay()->subDays(29)->utc(), now(self::TZ)->startOfDay()->addDay()->utc(), $owner);
        $slow = collect($d['slowMovers']);

        if ($slow->isEmpty()) {
            return [
                'reply' => 'Semua produk yang punya stok terjual setidaknya sekali dalam 30 hari terakhir.',
                'blocks' => [],
                'suggestions' => ['Produk terlaris', 'Stok yang hampir habis'],
            ];
        }

        return [
            'reply' => "Ada **{$slow->count()} produk** yang masih punya stok tapi **tidak terjual sama sekali** dalam 30 hari terakhir. Pertimbangkan promo, bundling dengan produk terlaris, atau angkat di Live dan konten.",
            'blocks' => [[
                'type' => 'bar',
                'title' => 'Stok menganggur',
                'unit' => 'pcs',
                'items' => $slow->map(fn (array $p): array => ['label' => $p['name'], 'value' => $p['stock'], 'tone' => 'warning'])->values()->all(),
            ]],
            'suggestions' => ['Produk terlaris', 'Pilar konten paling efektif', 'Jam Live terbaik'],
            'link' => ['label' => 'Buka Analisis Penjualan', 'href' => '/sales-analytics'],
        ];
    }

    /**
     * @param  array{start: Carbon, end: Carbon, label: string, explicit: bool, all: bool}  $period
     * @return array<string, mixed>
     */
    private function channelAnswer(array $period, bool $owner): array
    {
        [$period, $note] = $this->widenIfEmpty($period);
        $d = $this->build($period, $owner);
        $units = $d['summary']['channel_units'];
        $total = max(1, array_sum($units));
        $best = collect($units)->sortDesc()->keys()->first();

        $reply = ($note ? $note."\n\n" : '')."Pembagian penjualan {$period['label']} per kanal. ";
        $reply .= array_sum($units) > 0
            ? 'Kanal terbesar: **'.self::CHANNEL_LABEL[(string) $best].'** ('.round($units[$best] / $total * 100).'% pcs).'
            : 'Belum ada pcs terjual pada periode ini.';

        $blocks = [$this->channelBlock($units, 'Pcs per kanal')];

        if ($owner) {
            $profit = $this->erp->buildSummary($period['all'] ? null : $period['start'])['channelProfitability'];
            $blocks[] = [
                'type' => 'table',
                'title' => 'Laba per kanal',
                'columns' => ['Kanal', 'Pesanan', 'Omzet', 'Uang bersih', 'Profit'],
                'rows' => array_map(fn (array $c): array => [
                    $c['channel_name'], $this->num($c['orders_count']), $this->rp($c['gross_revenue']), $this->rp($c['net_payout']), $this->rp($c['net_profit']),
                ], $profit),
            ];
        }

        $disconnected = $this->connectionRows()->where('connected', false)->pluck('name')->all();
        if ($disconnected !== []) {
            $reply .= "\n\nCatatan: ".implode(' dan ', $disconnected).' belum terhubung, jadi datanya masih kosong.';
        }

        return [
            'reply' => $reply,
            'blocks' => $blocks,
            'suggestions' => ['Status koneksi toko', 'Produk terlaris', 'Ringkasan penjualan bulan ini'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function stockAnswer(): array
    {
        $d = $this->analytics->build(now(self::TZ)->startOfDay()->subDays(29)->utc(), now(self::TZ)->startOfDay()->addDay()->utc(), false);
        $products = collect($d['products']);

        $low = MasterSku::query()->with('bundleItems.component')->where('is_active', true)->get()
            ->filter(fn (MasterSku $s): bool => $s->isLowStock())
            ->map(fn (MasterSku $s): array => ['name' => $s->name, 'sku' => $s->sku, 'stock' => $s->effectiveStock(), 'min' => (int) $s->safety_buffer])
            ->sortBy('stock')->values();

        $risks = $products->filter(fn (array $p): bool => $p['days_left'] !== null && $p['days_left'] <= 21)->sortBy('days_left')->values();

        $lines = [];
        $lines[] = $low->isEmpty()
            ? 'Tidak ada barang di bawah batas minimum.'
            : "Ada **{$low->count()} barang** di bawah atau sama dengan batas minimum stok.";
        $lines[] = $risks->isEmpty()
            ? 'Berdasarkan laju jual 30 hari terakhir, belum ada produk jual yang diperkirakan habis dalam 3 minggu.'
            : "**{$risks->count()} produk** diperkirakan habis dalam 3 minggu: ".$risks->take(3)->map(fn ($p) => "{$p['name']} (± {$p['days_left']} hari)")->implode(', ').'.';

        $sellable = $products->where('is_bundle', false)->sortByDesc('stock')->take(8);

        return [
            'reply' => implode("\n\n", $lines),
            'blocks' => array_values(array_filter([
                $low->isNotEmpty() ? [
                    'type' => 'table',
                    'title' => 'Di bawah batas minimum',
                    'columns' => ['Barang', 'Kode', 'Stok', 'Min'],
                    'rows' => $low->take(8)->map(fn ($r) => [$r['name'], $r['sku'], $this->num($r['stock']), $this->num($r['min'])])->all(),
                ] : null,
                $sellable->isNotEmpty() ? [
                    'type' => 'bar',
                    'title' => 'Stok produk jual',
                    'unit' => 'pcs',
                    'items' => $sellable->map(fn ($p) => ['label' => $p['name'], 'value' => $p['stock'], 'tone' => $p['days_left'] !== null && $p['days_left'] <= 14 ? 'danger' : null])->values()->all(),
                ] : null,
            ])),
            'suggestions' => ['Produk terlaris', 'Stok Sun Shield cukup berapa lama?', 'Pesanan siap kirim'],
            'link' => ['label' => 'Buka Stok Gudang', 'href' => '/inventory?filter=low_stock'],
        ];
    }

    /**
     * @param  array{start: Carbon, end: Carbon, label: string, explicit: bool, all: bool}  $period
     * @return array<string, mixed>
     */
    private function liveAnswer(array $period, bool $owner): array
    {
        $live = $this->build($period, $owner)['live'];
        $s = $live['summary'];

        if ($s['sessions'] === 0) {
            return [
                'reply' => "Belum ada sesi Live tercatat {$period['label']}. Catat sesi Live atau impor CSV dari TikTok Seller Center di halaman Analisis Penjualan, nanti saya bisa menganalisis jam dan host terbaik.",
                'blocks' => [],
                'suggestions' => ['Live sepanjang waktu', 'Performa konten', 'Ringkasan penjualan'],
                'link' => ['label' => 'Catat sesi Live', 'href' => '/sales-analytics?tab=live'],
            ];
        }

        $bestSlot = collect($live['slots'])->sortByDesc('units_per_hour')->first();
        $bestHost = collect($live['hosts'])->sortByDesc('units_per_hour')->first();
        $lines = ["{$s['sessions']} sesi Live {$period['label']}: **{$this->num($s['units'])} pcs** terjual, rata-rata **{$s['units_per_hour']} pcs/jam**, konversi klik ke pesanan {$s['conversion']}%."
            .($owner && $s['gmv'] !== null ? ' GMV '.$this->rp((int) $s['gmv']).($s['roas'] ? ", ROAS {$s['roas']}x" : '').'.' : '')];
        if ($bestSlot) {
            $lines[] = "Jam paling efektif: **{$bestSlot['slot']} WIB** ({$bestSlot['units_per_hour']} pcs/jam).";
        }
        if ($bestHost) {
            $lines[] = "Host terbaik: **{$bestHost['host_name']}** ({$bestHost['units_per_hour']} pcs/jam).";
        }

        return [
            'reply' => implode("\n\n", $lines),
            'blocks' => [
                ['type' => 'stats', 'items' => array_values(array_filter([
                    ['label' => 'Sesi', 'value' => $this->num($s['sessions'])],
                    ['label' => 'Pcs terjual', 'value' => $this->num($s['units'])],
                    ['label' => 'Pcs/jam', 'value' => (string) $s['units_per_hour']],
                    $owner ? ['label' => 'GMV', 'value' => $this->rp((int) $s['gmv'])] : ['label' => 'Konversi', 'value' => $s['conversion'].'%'],
                ]))],
                [
                    'type' => 'bar',
                    'title' => 'Pcs per jam menurut slot waktu',
                    'unit' => 'pcs/jam',
                    'items' => collect($live['slots'])->sortBy('sort')->map(fn ($r) => ['label' => $r['slot'], 'value' => $r['units_per_hour']])->values()->all(),
                ],
                [
                    'type' => 'table',
                    'title' => 'Per host',
                    'columns' => ['Host', 'Sesi', 'Pcs', 'Pcs/jam'],
                    'rows' => collect($live['hosts'])->sortByDesc('units_per_hour')->take(6)->map(fn ($h) => [$h['host_name'], $this->num($h['sessions']), $this->num($h['units']), (string) $h['units_per_hour']])->all(),
                ],
            ],
            'suggestions' => ['Performa konten', 'Produk terlaris', 'Live 7 hari terakhir'],
            'link' => ['label' => 'Buka tab Live', 'href' => '/sales-analytics?tab=live'],
        ];
    }

    /**
     * @param  array{start: Carbon, end: Carbon, label: string, explicit: bool, all: bool}  $period
     * @return array<string, mixed>
     */
    private function contentAnswer(array $period, bool $owner): array
    {
        $content = $this->build($period, $owner)['content'];
        $s = $content['summary'];

        $postsQuery = \App\Models\ContentPost::query()->official();
        if (! $period['all']) {
            $postsQuery->whereBetween('posted_at', [$period['start']->copy()->utc(), $period['end']->copy()->utc()]);
        }
        $allPosts = $postsQuery->orderByDesc('views')->get();

        if ($s['posts'] === 0 && $allPosts->isEmpty()) {
            return [
                'reply' => "Belum ada konten tercatat {$period['label']} di TikTok, Instagram, Facebook, Threads, maupun Shopee. Sinkronkan akun atau catat konten terlebih dahulu.",
                'blocks' => [],
                'suggestions' => ['Konten sepanjang waktu', 'Performa Live', 'Analisis Meta (Instagram dan Facebook)'],
                'link' => ['label' => 'Buka LIVE dan Konten', 'href' => '/live?tab=content'],
            ];
        }

        $totalPosts = max((int) $s['posts'], $allPosts->count());
        $totalViews = max((int) $s['views'], (int) $allPosts->sum('views'));
        $totalLikes = (int) $allPosts->sum('likes');
        $totalComments = (int) $allPosts->sum('comments');
        $totalShares = (int) $allPosts->sum('shares');
        $erPct = $totalViews > 0 ? round(($totalLikes + $totalComments + $totalShares) / $totalViews * 100, 1) : 0.0;

        $platName = static fn (?string $p): string => match (strtolower((string) $p)) {
            'instagram' => 'Instagram (Meta)',
            'facebook' => 'Facebook (Meta)',
            'threads' => 'Threads (Meta)',
            'shopee' => 'Shopee Video',
            default => 'TikTok',
        };

        $byPlatformRows = $allPosts->groupBy(fn (\App\Models\ContentPost $p): string => $platName($p->platform))
            ->map(function ($group, string $name): array {
                $v = (int) $group->sum('views');
                $l = (int) $group->sum('likes');
                $cm = (int) $group->sum('comments');
                $sh = (int) $group->sum('shares');
                $er = $v > 0 ? round(($l + $cm + $sh) / $v * 100, 1) : 0.0;

                return [
                    $name,
                    $this->num($group->count()).' konten',
                    $this->num($v).' view',
                    $this->num($l).' like · '.$this->num($cm).' komen (ER '.number_format($er, 1, ',', '.').'%)',
                    $this->num((int) $group->sum('orders_count')).' ord',
                ];
            })->values()->all();

        $bestPillar = collect($content['pillars'])->first();
        $bestPost = $allPosts->sortByDesc(fn (\App\Models\ContentPost $p): int => ((int) $p->orders_count * 10000) + (int) $p->views)->first();
        $lines = [
            "Analisis Konten Semua Platform {$period['label']}: **{$this->num($totalPosts)} konten** (TikTok, Instagram, Facebook, Threads, Shopee) dengan **{$this->num($totalViews)} views**, **{$this->num($totalLikes)} like**, **{$this->num($totalComments)} komentar** (ER **".number_format($erPct, 1, ',', '.')."%**), serta {$this->num((int) $s['orders'])} pesanan.",
        ];
        if ($bestPillar) {
            $lines[] = "Pilar paling efektif: **{$bestPillar['label']}** ({$bestPillar['orders_per_1k_views']} pesanan per 1.000 views).";
        }
        if ($bestPost !== null) {
            $lines[] = 'Konten terkuat: **'.Str::limit((string) ($bestPost->title ?: 'tanpa judul'), 70).'** ('.$platName($bestPost->platform).' — '.$this->num((int) $bestPost->views).' view'.((int) $bestPost->orders_count > 0 ? ', '.$bestPost->orders_count.' pesanan' : '').').';
        }

        $blocks = [
            ['type' => 'stats', 'items' => [
                ['label' => 'Total Konten', 'value' => $this->num($totalPosts)],
                ['label' => 'Total Views', 'value' => $this->num($totalViews)],
                ['label' => 'Engagement Rate', 'value' => number_format($erPct, 1, ',', '.').'%'],
                ['label' => 'Pesanan Konten', 'value' => $this->num((int) $s['orders'])],
            ]],
        ];
        if ($byPlatformRows !== []) {
            $blocks[] = [
                'type' => 'table',
                'title' => 'Performa konten per platform (TikTok, IG, FB, Threads, Shopee)',
                'columns' => ['Platform', 'Konten', 'Views', 'Interaksi dan ER', 'Pesanan'],
                'rows' => $byPlatformRows,
            ];
        }
        if (! empty($content['pillars'])) {
            $blocks[] = [
                'type' => 'bar',
                'title' => 'Pesanan per 1.000 views menurut pilar',
                'unit' => '',
                'items' => collect($content['pillars'])->map(fn ($p) => ['label' => $p['label'], 'value' => $p['orders_per_1k_views']])->all(),
            ];
        }
        $blocks[] = [
            'type' => 'table',
            'title' => 'Konten teratas lintas platform',
            'columns' => ['Platform', 'Judul', 'Views', 'Interaksi', 'Pesanan'],
            'rows' => $allPosts->take(6)->map(function (\App\Models\ContentPost $p) use ($platName): array {
                $v = (int) $p->views;
                $eng = (int) $p->likes + (int) $p->comments + (int) $p->shares;
                $er = $v > 0 ? number_format($eng / $v * 100, 1, ',', '.').'%' : '—';

                return [
                    $platName($p->platform),
                    Str::limit((string) ($p->title ?: 'Konten'), 38),
                    $this->num($v),
                    $this->num((int) $p->likes).' like · ER '.$er,
                    $this->num((int) $p->orders_count),
                ];
            })->values()->all(),
        ];

        return [
            'reply' => implode("\n\n", $lines),
            'blocks' => $blocks,
            'suggestions' => ['Performa Live', 'Analisis Meta (Instagram dan Facebook)', 'Konten 7 hari terakhir'],
            'link' => ['label' => 'Buka LIVE dan Konten', 'href' => '/live?tab=content'],
        ];
    }

    /**
     * @param  array{start: Carbon, end: Carbon, label: string, explicit: bool, all: bool}  $period
     * @return array<string, mixed>
     */
    private function financeAnswer(array $period): array
    {
        [$period, $note] = $this->widenIfEmpty($period);
        $sum = $this->erp->buildSummary($period['all'] ? null : $period['start']);
        $k = $sum['kpis'];

        $lines = [];
        if ($note) {
            $lines[] = $note;
        }
        $lines[] = "Keuangan {$period['label']}: omzet **{$this->rp($k['gross_revenue'])}**, uang bersih dari kanal **{$this->rp($k['net_payout'])}**, laba bersih **{$this->rp($k['net_profit'])}** (margin {$k['net_margin_pct']}%).";
        if ($k['missing_cogs_skus'] > 0) {
            $lines[] = "⚠️ {$k['missing_cogs_skus']} produk belum diisi HPP, jadi laba terlihat lebih tinggi dari yang sebenarnya.";
        }

        return [
            'reply' => implode("\n\n", $lines),
            'blocks' => [
                ['type' => 'stats', 'items' => [
                    ['label' => 'Omzet', 'value' => $this->rp($k['gross_revenue'])],
                    ['label' => 'Uang bersih', 'value' => $this->rp($k['net_payout'])],
                    ['label' => 'HPP + kemasan', 'value' => $this->rp($k['cogs_total'] + $k['packaging_total'])],
                    ['label' => 'Biaya operasional', 'value' => $this->rp($k['expenses_total'])],
                    ['label' => 'Laba bersih', 'value' => $this->rp($k['net_profit']), 'tone' => $k['net_profit'] < 0 ? 'danger' : 'positive'],
                ]],
                [
                    'type' => 'bar',
                    'title' => 'Profit per kanal',
                    'unit' => 'rp',
                    'items' => array_map(fn (array $c): array => [
                        'label' => $c['channel_name'], 'value' => $c['net_profit'], 'color' => self::CHANNEL_COLOR[$c['channel_code']] ?? null,
                    ], $sum['channelProfitability']),
                ],
            ],
            'suggestions' => ['Produk dengan laba terbesar', 'Perbandingan per kanal', 'Ringkasan penjualan'],
            'link' => ['label' => 'Buka Keuangan', 'href' => '/finance?period='.($period['all'] ? 'all' : '30d')],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function noRupiahAnswer(): array
    {
        return [
            'reply' => 'Data rupiah (omzet, laba, HPP, biaya) hanya bisa dilihat Owner. Saya bisa bantu dengan jumlah pcs terjual, stok, dan pesanan.',
            'blocks' => [],
            'suggestions' => ['Ringkasan penjualan', 'Produk terlaris', 'Stok yang hampir habis'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function ordersAnswer(): array
    {
        $counts = OmnichannelOrder::query()
            ->selectRaw('status_unified, COUNT(*) as c')
            ->groupBy('status_unified')
            ->pluck('c', 'status_unified');

        $get = fn (UnifiedOrderStatus $s): int => (int) ($counts[$s->value] ?? 0);
        $ready = OmnichannelOrder::query()
            ->with('channel:id,code,name')
            ->where('status_unified', UnifiedOrderStatus::ReadyToShip->value)
            ->latest('ordered_at')->limit(6)->get();

        $todayCount = OmnichannelOrder::query()->where('ordered_at', '>=', now(self::TZ)->startOfDay()->utc())->count();

        $reply = $get(UnifiedOrderStatus::ReadyToShip) > 0
            ? "Ada **{$get(UnifiedOrderStatus::ReadyToShip)} pesanan perlu dikirim** sekarang."
            : 'Tidak ada pesanan yang menunggu dikirim. 👍';
        $reply .= " Pesanan masuk hari ini: {$todayCount}. Belum dibayar: {$get(UnifiedOrderStatus::Unpaid)}.";

        return [
            'reply' => $reply,
            'blocks' => array_values(array_filter([
                [
                    'type' => 'bar',
                    'title' => 'Pesanan menurut status',
                    'unit' => '',
                    'items' => array_map(fn (UnifiedOrderStatus $s): array => ['label' => $s->label(), 'value' => $get($s)], UnifiedOrderStatus::cases()),
                ],
                $ready->isNotEmpty() ? [
                    'type' => 'table',
                    'title' => 'Perlu dikirim',
                    'columns' => ['No. pesanan', 'Kanal', 'Pembeli'],
                    'rows' => $ready->map(fn (OmnichannelOrder $o): array => [$o->order_number, $o->channel?->name ?? '-', (string) $o->buyer_name])->all(),
                ] : null,
            ])),
            'suggestions' => ['Stok yang hampir habis', 'Ringkasan penjualan', 'Tugas saya'],
            'link' => ['label' => 'Buka Pesanan', 'href' => '/orders?status=ready_to_ship'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function customersAnswer(bool $owner): array
    {
        $total = CrmCustomer::query()->count();
        $vip = CrmCustomer::query()->where('membership_status', 'active')->count();
        $pending = CrmCustomer::query()->where('membership_status', 'pending')->count();
        $segments = CrmCustomer::query()->selectRaw('rfm_segment, COUNT(*) as c')->groupBy('rfm_segment')->pluck('c', 'rfm_segment');
        $atRisk = (int) ($segments[RfmSegment::AtRisk->value] ?? 0);

        $lines = ["Total **{$this->num($total)} pelanggan**, **{$vip} member VIP aktif**".($pending > 0 ? ", {$pending} menunggu persetujuan" : '').'.'];
        if ($atRisk > 0) {
            $lines[] = "{$atRisk} pelanggan masuk kelompok *At Risk*: sudah lama tidak belanja, sebaiknya disapa lewat WhatsApp.";
        }

        $blocks = [[
            'type' => 'bar',
            'title' => 'Pelanggan per kelompok',
            'unit' => '',
            'items' => array_map(fn (RfmSegment $s): array => ['label' => $s->label(), 'value' => (int) ($segments[$s->value] ?? 0)], RfmSegment::cases()),
        ]];

        if ($owner) {
            $top = CrmCustomer::query()->orderByDesc('total_spent')->limit(5)->get(['name', 'orders_count', 'total_spent']);
            if ($top->isNotEmpty()) {
                $blocks[] = [
                    'type' => 'table',
                    'title' => 'Pelanggan dengan belanja terbesar',
                    'columns' => ['Nama', 'Pesanan', 'Total belanja'],
                    'rows' => $top->map(fn (CrmCustomer $c): array => [(string) $c->name, $this->num((int) $c->orders_count), $this->rp((int) $c->total_spent)])->all(),
                ];
            }
        }

        return [
            'reply' => implode("\n\n", $lines),
            'blocks' => $blocks,
            'suggestions' => ['Ringkasan penjualan', 'Produk terlaris', 'Pesanan siap kirim'],
            'link' => ['label' => 'Buka Pelanggan', 'href' => '/customers'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function tasksAnswer(User $user, bool $owner): array
    {
        $q = DailyTask::query()->visibleTo($user);
        if (! $owner) {
            $q->where(fn ($w) => $w->where('assigned_to', $user->id)->orWhereNull('assigned_to'));
        }
        $counts = $q->selectRaw('status, COUNT(*) as c')->groupBy('status')->pluck('c', 'status');
        $get = fn (TaskStatus $s): int => (int) ($counts[$s->value] ?? 0);
        $active = $get(TaskStatus::Pending) + $get(TaskStatus::InProgress) + $get(TaskStatus::Revision);

        $reply = $owner
            ? "Tugas tim: **{$active} aktif**, **{$get(TaskStatus::Submitted)} menunggu Anda cek**, {$get(TaskStatus::Completed)} selesai."
            : "Tugas Anda: **{$active} aktif** ({$get(TaskStatus::Revision)} perlu revisi), {$get(TaskStatus::Submitted)} menunggu dicek Owner, {$get(TaskStatus::Completed)} selesai.";

        return [
            'reply' => $reply,
            'blocks' => [[
                'type' => 'bar',
                'title' => 'Tugas menurut status',
                'unit' => '',
                'items' => array_map(fn (TaskStatus $s): array => ['label' => $s->label(), 'value' => $get($s)], TaskStatus::cases()),
            ]],
            'suggestions' => ['Pesanan siap kirim', 'Stok yang hampir habis', 'Ringkasan penjualan'],
            'link' => ['label' => 'Buka NOT', 'href' => '/tasks'],
        ];
    }

    /**
     * @return Collection<int, array{name: string, connected: bool, last_synced_at: string|null}>
     */
    private function connectionRows(): Collection
    {
        return Channel::query()->orderBy('id')->get()->map(fn (Channel $ch): array => [
            'name' => $ch->name,
            'connected' => match ($ch->code) {
                ChannelCode::WebJunso => $ch->is_active && $ch->last_synced_at !== null,
                ChannelCode::Shopee => $this->shopee->isConfigured($ch),
                ChannelCode::TikTok => $this->tiktok->isConfigured($ch),
                ChannelCode::OfflineEvent => $ch->is_active,
            },
            'last_synced_at' => $ch->last_synced_at?->toIso8601String(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function connectionAnswer(): array
    {
        $rows = $this->connectionRows();
        $failed = SyncLog::query()->where('created_at', '>=', now()->subDay())->where('status', 'failed')->count();
        $ok = SyncLog::query()->where('created_at', '>=', now()->subDay())->where('status', 'success')->count();

        $connected = $rows->where('connected', true)->pluck('name');
        $reply = $connected->isEmpty()
            ? 'Belum ada toko yang terhubung.'
            : 'Terhubung: **'.$connected->implode(', ').'**.';
        $missing = $rows->where('connected', false)->pluck('name');
        if ($missing->isNotEmpty()) {
            $reply .= ' Belum terhubung: '.$missing->implode(', ').'.';
        }
        $reply .= "\n\nSinkronisasi 24 jam terakhir: {$ok} berhasil, {$failed} gagal.";

        return [
            'reply' => $reply,
            'blocks' => [[
                'type' => 'table',
                'columns' => ['Toko', 'Status', 'Sinkron terakhir'],
                'rows' => $rows->map(fn (array $r): array => [
                    $r['name'], $r['connected'] ? 'Terhubung' : 'Belum terhubung', $r['last_synced_at'] ? $this->dateTime($r['last_synced_at']) : '—',
                ])->all(),
            ]],
            'suggestions' => ['Ringkasan penjualan', 'Perbandingan per kanal'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function adminAnswer(string $t): array
    {
        $since = now()->subDay();
        $failedLogins = LoginAuditLog::query()->where('created_at', '>=', $since)->whereIn('event', ['captcha_failed', 'login_failed', 'locked_out'])->count();
        $users = User::query()->selectRaw('role, COUNT(*) as c')->groupBy('role')->pluck('c', 'role');

        if ($this->has($t, '\b(penjualan|omzet|laba|produk|stok|pelanggan|live|konten|pesanan|order)\b')) {
            return [
                'reply' => 'Akun Administrator khusus untuk urusan sistem, jadi data bisnis (penjualan, stok, pelanggan) tidak ditampilkan di sini. Saya bisa bantu cek koneksi toko, sinkronisasi, login, dan akun tim.',
                'blocks' => [],
                'suggestions' => ['Status koneksi toko', 'Login gagal 24 jam', 'Jumlah akun tim'],
            ];
        }

        if ($this->has($t, '\b(login|masuk|gagal login|keamanan|blokir|captcha)\b')) {
            return [
                'reply' => "Dalam 24 jam terakhir ada **{$failedLogins} percobaan login gagal atau diblokir**.",
                'blocks' => [],
                'suggestions' => ['Status koneksi toko', 'Jumlah akun tim'],
                'link' => ['label' => 'Buka Akun Tim', 'href' => '/users'],
            ];
        }

        if ($this->has($t, '\b(akun|user|pengguna|tim)\b')) {
            return [
                'reply' => 'Jumlah akun per peran:',
                'blocks' => [[
                    'type' => 'bar',
                    'title' => 'Akun per peran',
                    'unit' => '',
                    'items' => array_map(fn (UserRole $r): array => ['label' => $r->label(), 'value' => (int) ($users[$r->value] ?? 0)], UserRole::cases()),
                ]],
                'suggestions' => ['Login gagal 24 jam', 'Status koneksi toko'],
                'link' => ['label' => 'Buka Akun Tim', 'href' => '/users'],
            ];
        }

        $res = $this->connectionAnswer();
        $res['suggestions'] = ['Login gagal 24 jam', 'Jumlah akun tim'];
        $res['link'] = ['label' => 'Buka Log Sinkron', 'href' => '/sync-logs'];

        return $res;
    }

    /**
     * Isi database yang bisa dibaca pengguna ini (sesuai peran).
     *
     * @return array<string, mixed>
     */
    private function catalogAnswer(User $user): array
    {
        $tables = $this->catalog->describe($user);
        $total = array_sum(array_column($tables, 'rows'));

        return [
            'reply' => 'Saya bisa membaca **'.count($tables).' jenis data** ('.$this->num($total).' baris) sesuai hak akses Anda. Kata sandi, token, dan kunci API tidak pernah bisa dibaca asisten.'
                ."\n\nTanyakan apa saja tentang data di bawah ini.",
            'blocks' => [[
                'type' => 'table',
                'title' => 'Data yang bisa saya baca',
                'columns' => ['Data', 'Jumlah'],
                'rows' => array_map(fn (array $t): array => [$t['label'], $this->num($t['rows'])], $tables),
            ]],
            'suggestions' => $user->userRole() === UserRole::Administrator
                ? ['Status koneksi toko', 'Login gagal 24 jam']
                : ['Ringkasan penjualan', 'Stok yang hampir habis', 'Pelanggan terbaik'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function helpAnswer(User $user, ?string $page): array
    {
        $owner = $user->userRole() === UserRole::Owner;

        return [
            'reply' => 'Halo '.Str::before((string) $user->name, ' ').'! Saya asisten Junso CRM. Tanyakan saja dengan bahasa sehari-hari, misalnya:'
                ."\n\n• penjualan bulan ini\n• analisis Sun Shield\n• stok yang hampir habis\n• jam Live terbaik\n• pilar konten paling efektif"
                .($owner ? "\n• laba per kanal" : '')
                ."\n\nSaya membaca data asli CRM dan menjawab dengan angka serta diagram."
                .($owner ? '' : ' Nilai rupiah hanya ditampilkan untuk Owner.'),
            'blocks' => [],
            'suggestions' => $this->pageSuggestions($page, $owner),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fallbackAnswer(User $user, ?string $page): array
    {
        return [
            'reply' => 'Maaf, saya belum menangkap maksudnya. Coba sebut topiknya, misalnya **penjualan**, **stok**, **Live**, **konten**, **pesanan**, **pelanggan**, atau nama produk.',
            'blocks' => [],
            'suggestions' => $this->pageSuggestions($page, $user->userRole() === UserRole::Owner),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function affiliateAnswer(bool $owner): array
    {
        $toolkit = app(AssistantAnalyticsToolkit::class);
        $user = new User(['role' => $owner ? UserRole::Owner->value : UserRole::Karyawan->value]);
        $rep = $toolkit->affiliateReport($user);

        $lines = [
            "Ringkasan Affiliate Junso: **{$rep['total_kreator']} kreator** ({$rep['kreator_terverifikasi']} terverifikasi TikTok), "
            ."**{$rep['tracking_links']['jumlah_link']} tracking link** ({$this->num($rep['tracking_links']['total_klik'])} klik), "
            ."dan **{$rep['pesanan_affiliate']['total_order']} pesanan affiliate**.",
        ];
        if ($owner && ($rep['pesanan_affiliate']['gmv_rp'] ?? 0) > 0) {
            $lines[] = 'Total GMV affiliate: **'.$this->rp((int) $rep['pesanan_affiliate']['gmv_rp']).'** · komisi **'.$this->rp((int) ($rep['pesanan_affiliate']['komisi_rp'] ?? 0)).'**.';
        }

        $rows = array_map(fn (array $c): array => [
            (string) ($c['tiktok'] ?: $c['nama']),
            (string) ($c['verifikasi'] ?? '-'),
            $c['followers'] !== null ? $this->num((int) $c['followers']) : '–',
            (string) ($c['status'] ?? '-'),
        ], array_slice($rep['daftar_kreator'], 0, 8));

        return [
            'reply' => implode("\n\n", $lines),
            'blocks' => array_values(array_filter([
                ['type' => 'stats', 'items' => [
                    ['label' => 'Kreator aktif', 'value' => (string) $rep['kreator_aktif']],
                    ['label' => 'Terverifikasi', 'value' => (string) $rep['kreator_terverifikasi']],
                    ['label' => 'Klik link', 'value' => $this->num($rep['tracking_links']['total_klik'])],
                    ['label' => 'Order affiliate', 'value' => (string) $rep['pesanan_affiliate']['total_order']],
                ]],
                $rows !== [] ? [
                    'type' => 'table',
                    'title' => 'Kreator affiliate teratas',
                    'columns' => ['Akun', 'Verifikasi', 'Followers', 'Status'],
                    'rows' => $rows,
                ] : null,
            ])),
            'suggestions' => ['Performa konten dan video organik', 'Performa Live 30 hari', 'Ringkasan penjualan'],
            'link' => ['label' => 'Buka Affiliate Hub', 'href' => '/affiliates'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function strategyAnswer(User $user, bool $owner): array
    {
        $briefing = app(BriefingService::class)->forUser($user);
        if ($briefing !== null) {
            return [
                'reply' => $briefing->reply,
                'blocks' => $briefing->blocks ?? [],
                'suggestions' => $briefing->suggestions ?? [],
                'link' => ['label' => 'Buka Analisis Penjualan', 'href' => '/sales-analytics'],
            ];
        }

        return $this->salesAnswer($this->resolvePeriod('30 hari'), $owner);
    }

    /**
     * @return array<string, mixed>
     */
    private function tieredPromoAnswer(User $user, ?MasterSku $matchedSku): array
    {
        $res = app(UnifiedPlatformHubService::class)->tieredPromoSimulation($user, $matchedSku?->sku);

        return [
            'reply' => $res['reply'],
            'blocks' => $res['blocks'] ?? [],
            'suggestions' => $res['suggestions'] ?? [],
            'link' => $user->userRole() === UserRole::Owner ? ['label' => 'Buka Keuangan dan Laba', 'href' => '/finance'] : null,
        ];
    }

    /**
     * @param  array{start: Carbon, end: Carbon, label: string, explicit: bool, all: bool}  $period
     * @return array<string, mixed>
     */
    private function allPlatformsHubAnswer(User $user, array $period): array
    {
        $days = $period['explicit'] ? max(7, min(90, (int) $period['start']->diffInDays($period['end']))) : 30;
        $res = app(UnifiedPlatformHubService::class)->allPlatformsHub($user, $days);

        return [
            'reply' => $res['reply'],
            'blocks' => $res['blocks'],
            'suggestions' => $res['suggestions'],
            'link' => ['label' => 'Buka Analitik Penjualan', 'href' => '/sales-analytics'],
        ];
    }

    /**
     * @param  array{start: Carbon, end: Carbon, label: string, explicit: bool, all: bool}  $period
     * @return array<string, mixed>
     */
    private function metaHubAnswer(User $user, array $period): array
    {
        $days = $period['explicit'] ? max(7, min(90, (int) $period['start']->diffInDays($period['end']))) : 30;
        $res = app(UnifiedPlatformHubService::class)->metaPlatformAnalysis($user, $days);

        return [
            'reply' => $res['reply'],
            'blocks' => $res['blocks'],
            'suggestions' => $res['suggestions'],
            'link' => ['label' => 'Buka Beranda Meta', 'href' => $user->userRole() === UserRole::Owner ? '/owner' : '/staff'],
        ];
    }

    /**
     * @param  array{start: Carbon, end: Carbon, label: string, explicit: bool, all: bool}  $period
     * @return array<string, mixed>
     */
    private function marketplaceSuiteAnswer(User $user, array $period): array
    {
        $days = $period['explicit'] ? max(7, min(90, (int) $period['start']->diffInDays($period['end']))) : 30;
        $res = app(UnifiedPlatformHubService::class)->tiktokShopeeSuiteAnalysis($user, $days);

        return [
            'reply' => $res['reply'],
            'blocks' => $res['blocks'],
            'suggestions' => $res['suggestions'],
            'link' => ['label' => 'Buka Analisis Marketplace', 'href' => '/agents/marketplace'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function agentsHubAnswer(User $user): array
    {
        $res = app(UnifiedPlatformHubService::class)->agentsAndMarketingAiSummary($user);

        return [
            'reply' => $res['reply'],
            'blocks' => $res['blocks'],
            'suggestions' => $res['suggestions'],
            'link' => ['label' => 'Buka Tim AI Marketing', 'href' => '/ai-marketing'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function anomalyAnswer(User $user): array
    {
        $res = app(AssistantIntelligenceService::class)->detectAnomalies($user);

        return [
            'reply' => $res['reply'],
            'blocks' => $res['blocks'],
            'suggestions' => $res['suggestions'],
            'link' => ['label' => 'Buka Pesanan', 'href' => '/orders'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function simulateAnswer(User $user, string $message, ?MasterSku $matchedSku): array
    {
        $isTargetMode = (bool) preg_match('/\b(target omzet|target bulanan|kejar target)\b/i', $message);
        $discountPct = null;
        $affiliatePct = null;
        $targetRev = null;

        if (preg_match('/diskon\s*(\d{1,2}(?:[.,]\d)?)\s*%?/i', $message, $m)) {
            $discountPct = (float) str_replace(',', '.', $m[1]);
        } elseif (! $isTargetMode && preg_match('/(\d{1,2}(?:[.,]\d)?)\s*%/i', $message, $m)) {
            $discountPct = (float) str_replace(',', '.', $m[1]);
        }

        if (preg_match('/(?:komisi|affiliate|afiliasi)\s*(\d{1,2}(?:[.,]\d)?)\s*%?/i', $message, $m)) {
            $affiliatePct = (float) str_replace(',', '.', $m[1]);
        }

        if (preg_match('/(?:rp\.?\s*)?(\d+(?:[.,]\d+)?)\s*(miliar|milyar|juta|jt)\b/i', $message, $m)) {
            $num = (float) str_replace(',', '.', $m[1]);
            $unit = strtolower($m[2]);
            $targetRev = (int) round($num * (in_array($unit, ['miliar', 'milyar'], true) ? 1_000_000_000 : 1_000_000));
            $isTargetMode = true;
        } elseif ($isTargetMode && preg_match('/\b(\d{7,12})\b/', str_replace('.', '', $message), $m)) {
            $targetRev = (int) $m[1];
        }

        $res = app(AssistantIntelligenceService::class)->simulatePromoOrTarget($user, [
            'mode' => $isTargetMode ? 'target' : 'promo',
            'sku_query' => $matchedSku?->sku,
            'discount_pct' => $discountPct,
            'affiliate_pct' => $affiliatePct,
            'target_revenue' => $targetRev,
        ]);

        return [
            'reply' => $res['reply'],
            'blocks' => $res['blocks'] ?? [],
            'suggestions' => $res['suggestions'] ?? [],
            'link' => $user->userRole() === UserRole::Owner
                ? ['label' => 'Buka Keuangan dan Laba', 'href' => '/finance']
                : null,
        ];
    }

    /**
     * @param  array{start: Carbon, end: Carbon, label: string, explicit: bool, all: bool}  $period
     * @return array<string, mixed>
     */
    private function winningFormulaAnswer(User $user, array $period): array
    {
        $days = $period['explicit'] ? max(7, min(90, (int) $period['start']->diffInDays($period['end']))) : 30;
        $res = app(AssistantIntelligenceService::class)->winningFormula($user, $days);

        return [
            'reply' => $res['reply'],
            'blocks' => $res['blocks'],
            'suggestions' => $res['suggestions'],
            'link' => ['label' => 'Buka LIVE dan Konten', 'href' => '/live'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function meetingPackAnswer(User $user): array
    {
        $res = app(AssistantIntelligenceService::class)->weeklyExecutivePack($user);

        return [
            'reply' => $res['reply'],
            'blocks' => $res['blocks'],
            'suggestions' => $res['suggestions'],
            'link' => ['label' => 'Buka Analitik Penjualan', 'href' => '/sales-analytics'],
        ];
    }

    /**
     * @return list<string>
     */
    public function pageSuggestions(?string $page, bool $owner): array
    {
        $path = '/'.ltrim((string) parse_url((string) $page, PHP_URL_PATH), '/');

        return match (true) {
            str_starts_with($path, '/inventory'), str_starts_with($path, '/warehouse') => $owner
                ? ['Cek radar anomali stok kritis, dead stock, dan margin tipis', 'Buatkan draft PO restock untuk semua SKU kritis', 'Simulasi diskon 15% produk terlaris sebelum promo']
                : ['Cek radar anomali stok kritis dan dead stock', 'Buatkan draft PO restock untuk SKU kritis', 'Produk lambat yang butuh dorongan konten dan LIVE'],
            str_starts_with($path, '/orders') => $owner
                ? ['Cek radar anomali lonjakan batal dan paket terhambat >3 hari', 'Analisis pesanan siap kirim dan tren kanal 7 hari', 'Buatkan paket bahan rapat mingguan dalam Word']
                : ['Cek radar anomali paket terhambat >3 hari dan batal', 'Pesanan siap kirim hari ini', 'Produk paling sering dipesan untuk materi konten'],
            str_starts_with($path, '/customers'), str_starts_with($path, '/web-chat') => $owner
                ? ['Analisis segmen RFM, pelanggan At Risk, dan strategi win-back', 'Performa member Skin Club aktif', 'Simulasi target omzet bulan ini']
                : ['Strategi campaign retensi dan repeat-order pelanggan', 'Ide pesan follow-up member Skin Club', 'Pola minat pelanggan untuk ide konten'],
            str_starts_with($path, '/finance') => [
                'Simulasi promo bertingkat Beli 2 Gratis 1 vs Beli 3 Gratis 2',
                'Simulasi target omzet bulanan Rp 100 juta',
                'Cek radar anomali kebocoran margin di bawah standar',
                'Buatkan paket bahan rapat mingguan dalam Word',
            ],
            str_starts_with($path, '/sales-analytics') => $owner
                ? ['Bandingkan seluruh platform (Website, TikTok, Shopee, Meta) beserta diagram', 'Analisis formula menang jam beli WIB, host LIVE, dan pilar konten', 'Bandingkan TikTok Shop vs Shopee dan funnel Seller Center']
                : ['Bandingkan seluruh platform (Website, TikTok, Shopee, Meta) beserta diagram', 'Analisis formula menang jam beli WIB, host LIVE, dan pilar konten', 'Bandingkan TikTok Shop vs Shopee dan funnel Seller Center'],
            str_starts_with($path, '/agents'), str_starts_with($path, '/ai-marketing') => $owner
                ? ['Ringkas hasil semua Agen AI SOP dan Tim AI Marketing beserta diagram', 'Bandingkan TikTok Shop vs Shopee dan funnel Seller Center', 'Cek radar anomali operasional hari ini']
                : ['Ringkas hasil semua Agen AI SOP dan Tim AI Marketing beserta diagram', 'Bandingkan TikTok Shop vs Shopee dan funnel Seller Center', 'Analisis formula menang konten dan LIVE'],
            str_starts_with($path, '/live') => $owner
                ? ['Analisis formula menang jam emas WIB, host, dan hook konten', 'Cek video viral yang masih 0 order di radar anomali', 'Simulasi promo diskon 15% untuk sesi LIVE']
                : ['Analisis formula menang jam emas WIB, host, dan hook konten', 'Cek video viral yang masih 0 order di radar anomali', 'Rencana konten dan LIVE 7 hari ke depan'],
            str_starts_with($path, '/affiliates') => $owner
                ? ['Evaluasi kreator affiliate, GMV, dan strategi ekspansi', 'Simulasi diskon 10% + komisi affiliate 10% produk terlaris', 'Buatkan paket bahan rapat mingguan dalam Word']
                : ['Evaluasi kreator affiliate dan klik tracking link', 'Cek dead stock yang cocok jadi sampel affiliate', 'Rencana campaign affiliate minggu ini'],
            str_starts_with($path, '/tasks') => $owner
                ? ['Buatkan paket bahan rapat mingguan dalam Word', 'Cek radar anomali operasional untuk didelegasikan ke NOT', 'Ringkasan tugas tim yang belum selesai']
                : ['Tugas saya dan prioritas kerja hari ini', 'Cek radar anomali paket terhambat dan stok kritis', 'Analisis formula menang konten dan LIVE hari ini'],
            str_starts_with($path, '/settings') => $owner
                ? ['Status koneksi semua API marketplace dan website', 'Atur standar target omzet Rp 100 juta dan margin minimal 25%', 'Cek radar anomali operasional hari ini']
                : ['Status koneksi semua API marketplace dan website', 'Cek radar anomali operasional hari ini', 'Pesanan siap kirim hari ini'],
            default => $owner
                ? ['Bandingkan seluruh platform (Website, TikTok, Shopee, Meta) beserta diagram', 'Cek radar anomali dan kebocoran margin hari ini', 'Simulasi promo bertingkat Beli 2 Gratis 1 vs Beli 3 Gratis 2', 'Buatkan paket bahan rapat mingguan dalam Word']
                : ['Bandingkan seluruh platform (Website, TikTok, Shopee, Meta) beserta diagram', 'Cek radar anomali operasional hari ini', 'Analisis formula menang jam LIVE dan konten', 'Buatkan paket bahan rapat mingguan dalam Word'],
        };
    }

    /**
     * Saran sadar halaman khusus Administrator (hanya sistem, API, keamanan, dan token).
     *
     * @return list<string>
     */
    public function adminPageSuggestions(?string $page): array
    {
        $path = '/'.ltrim((string) parse_url((string) $page, PHP_URL_PATH), '/');

        return match (true) {
            str_starts_with($path, '/settings'), str_starts_with($path, '/sync-logs') => [
                'Status koneksi dan antisipasi gangguan semua API',
                'Ringkas log sinkronisasi gagal 24 jam terakhir',
                'Cek jadwal sinkronisasi dan notifikasi harian',
            ],
            str_starts_with($path, '/admin/ai-usage') => [
                'Analisis pemakaian token AI dan proyeksi kuota bulan ini',
                'Status koneksi Gemini API dan fallback asisten',
                'Audit laporan kendala asisten dari pengguna',
            ],
            str_starts_with($path, '/users'), str_starts_with($path, '/admin') => [
                'Audit keamanan, login gagal 24 jam, dan akun aktif',
                'Status koneksi semua API marketplace dan website',
                'Analisis pemakaian token AI dan kuota',
            ],
            default => [
                'Status koneksi dan antisipasi gangguan API',
                'Analisis pemakaian token AI dan proyeksi kuota',
                'Audit keamanan dan login gagal 24 jam',
                'Cek jadwal notifikasi harian',
            ],
        };
    }

    /** Label singkat halaman aktif untuk header saran sadar-halaman di widget asisten. */
    public function pageLabel(?string $page): string
    {
        $path = '/'.ltrim((string) parse_url((string) $page, PHP_URL_PATH), '/');

        return match (true) {
            $path === '/' || $path === '/dashboard' => 'Beranda',
            str_starts_with($path, '/tasks') => 'NOT dan Tugas',
            str_starts_with($path, '/orders') => 'Pesanan',
            str_starts_with($path, '/inventory') => 'Stok dan Toko',
            str_starts_with($path, '/warehouse') => 'Gudang ERP',
            str_starts_with($path, '/finance') => 'Keuangan dan Laba',
            str_starts_with($path, '/sales-analytics') => 'Analitik Penjualan',
            str_starts_with($path, '/live') => 'LIVE dan Konten',
            str_starts_with($path, '/affiliates') => 'Affiliate',
            str_starts_with($path, '/customers') => 'Pelanggan',
            str_starts_with($path, '/web-chat') => 'Chat Website',
            str_starts_with($path, '/agents') => 'Agen AI SOP',
            str_starts_with($path, '/ai-marketing') => 'Tim AI Marketing',
            str_starts_with($path, '/settings') => 'Pengaturan API',
            str_starts_with($path, '/sync-logs') => 'Log Sinkron',
            str_starts_with($path, '/admin') => 'Panel Admin',
            default => 'Halaman Aktif',
        };
    }

    // ---------------------------------------------------------------------
    // Blok diagram & format
    // ---------------------------------------------------------------------

    /**
     * Tren harian → diagram garis. Periode panjang diringkas per bulan agar terbaca.
     *
     * @param  list<array<string, mixed>>  $trend
     * @return array<string, mixed>|null
     */
    private function trendBlock(array $trend, string $title): ?array
    {
        if ($trend === [] || collect($trend)->sum('total') === 0) {
            return null;
        }

        if (count($trend) > 62) {
            $points = collect($trend)
                ->groupBy(fn (array $r): string => substr((string) $r['date'], 0, 7))
                ->map(fn (Collection $g, string $ym): array => [
                    'label' => Carbon::createFromFormat('Y-m', $ym)->translatedFormat('M y'),
                    'value' => (int) $g->sum('total'),
                ])->values()->all();
            $title .= ' per bulan';
        } else {
            $points = array_map(fn (array $r): array => ['label' => (string) $r['label'], 'value' => (int) $r['total']], $trend);
            $title .= ' per hari';
        }

        return ['type' => 'line', 'title' => $title, 'unit' => 'pcs', 'points' => $points];
    }

    /**
     * @param  array<string, int>  $units
     * @return array<string, mixed>|null
     */
    private function channelBlock(array $units, string $title): ?array
    {
        if (array_sum($units) === 0) {
            return null;
        }

        return [
            'type' => 'bar',
            'title' => $title,
            'unit' => 'pcs',
            'items' => array_map(fn (string $code): array => [
                'label' => self::CHANNEL_LABEL[$code] ?? $code,
                'value' => (int) ($units[$code] ?? 0),
                'color' => self::CHANNEL_COLOR[$code] ?? null,
            ], array_keys(self::CHANNEL_LABEL)),
        ];
    }

    /**
     * @param  array<string, mixed>  $res
     * @param  array<string, mixed>  $context
     * @return array{reply: string, blocks: list<array<string, mixed>>, suggestions: list<string>, context: array<string, mixed>, engine: string}
     */
    private function finish(array $res, array $context): array
    {
        return [
            'reply' => (string) $res['reply'],
            'blocks' => array_values($res['blocks'] ?? []),
            'suggestions' => array_values(array_slice($res['suggestions'] ?? [], 0, 4)),
            'link' => $res['link'] ?? null,
            'context' => array_filter($context, fn ($v): bool => $v !== null),
            'engine' => 'rules',
        ];
    }

    private function growthText(?float $g, string $suffix = 'vs periode sebelumnya'): ?string
    {
        if ($g === null) {
            return null;
        }

        return ($g >= 0 ? 'naik ' : 'turun ').abs($g).'% '.$suffix;
    }

    private function runway(int|float $days): string
    {
        return $days > 365 ? '> 1 tahun' : '± '.$this->num((int) round($days)).' hari';
    }

    private function num(int|float|null $n): string
    {
        return number_format((float) ($n ?? 0), 0, ',', '.');
    }

    private function rp(int $n): string
    {
        return ($n < 0 ? '-' : '').'Rp '.number_format(abs($n), 0, ',', '.');
    }

    private function day(string $iso): string
    {
        return Carbon::parse($iso)->timezone(self::TZ)->translatedFormat('j M Y');
    }

    private function dateTime(string $iso): string
    {
        return Carbon::parse($iso)->timezone(self::TZ)->translatedFormat('j M Y, H.i');
    }
}
