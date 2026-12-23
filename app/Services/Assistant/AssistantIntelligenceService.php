<?php

namespace App\Services\Assistant;

use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\AffiliateSubmission;
use App\Models\ContentPost;
use App\Models\CrmSetting;
use App\Models\LiveSession;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\OmnichannelOrderItem;
use App\Models\User;
use App\Services\ErpReportService;
use App\Services\SalesAnalyticsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Mesin Kecerdasan Bisnis JUNSO untuk Asisten AI:
 *  1. Target & Standar Bisnis JUNSO (Memori Bisnis di CrmSetting).
 *  2. Radar Anomali & Kebocoran Margin (7 hari vs baseline 30 hari).
 *  3. Simulator What-If Promo, Diskon, & Target Omzet (khusus Owner).
 *  4. Formula Menang Konten × LIVE × Penjualan (Jam Emas WIB, Host, Pilar/Hook).
 *  5. Paket Bahan Rapat Mingguan 1-Klik (+ ekspor .docx otomatis).
 *
 * Seluruh kalkulasi dilakukan 100% di database/PHP dengan penegakan RBAC ketat:
 * non-Owner tidak pernah menerima angka rupiah, HPP, margin, atau omzet.
 */
class AssistantIntelligenceService
{
    public const TZ = 'Asia/Jakarta';

    public const SETTING_MONTHLY_REVENUE = 'ai_business_target_monthly_revenue';

    public const SETTING_MIN_MARGIN_PCT = 'ai_business_min_margin_pct';

    public const SETTING_SAFETY_STOCK_DAYS = 'ai_business_safety_stock_days';

    public const SETTING_MAX_AD_RATIO_PCT = 'ai_business_max_ad_ratio_pct';

    public function __construct(
        private readonly SalesAnalyticsService $analytics,
        private readonly ErpReportService $erp,
        private readonly FileService $files,
    ) {}

    // ---------------------------------------------------------------------
    // 1. Target & Standar Bisnis JUNSO (Memori Bisnis)
    // ---------------------------------------------------------------------

    /**
     * @return array{
     *   monthly_revenue: int,
     *   min_margin_pct: float,
     *   safety_stock_days: int,
     *   max_ad_ratio_pct: float
     * }
     */
    public function businessTargets(): array
    {
        return [
            'monthly_revenue' => max(0, (int) CrmSetting::get(self::SETTING_MONTHLY_REVENUE, 0)),
            'min_margin_pct' => max(1.0, min(90.0, (float) CrmSetting::get(self::SETTING_MIN_MARGIN_PCT, 25.0))),
            'safety_stock_days' => max(3, min(180, (int) CrmSetting::get(self::SETTING_SAFETY_STOCK_DAYS, 14))),
            'max_ad_ratio_pct' => max(1.0, min(80.0, (float) CrmSetting::get(self::SETTING_MAX_AD_RATIO_PCT, 20.0))),
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array{monthly_revenue: int, min_margin_pct: float, safety_stock_days: int, max_ad_ratio_pct: float}
     */
    public function saveBusinessTargets(array $values): array
    {
        if (array_key_exists('monthly_revenue', $values) && $values['monthly_revenue'] !== null) {
            $rev = max(0, (int) $values['monthly_revenue']);
            CrmSetting::set(self::SETTING_MONTHLY_REVENUE, (string) $rev);
        }
        if (array_key_exists('min_margin_pct', $values) && $values['min_margin_pct'] !== null) {
            $margin = round(max(1.0, min(90.0, (float) $values['min_margin_pct'])), 1);
            CrmSetting::set(self::SETTING_MIN_MARGIN_PCT, (string) $margin);
        }
        if (array_key_exists('safety_stock_days', $values) && $values['safety_stock_days'] !== null) {
            $days = max(3, min(180, (int) $values['safety_stock_days']));
            CrmSetting::set(self::SETTING_SAFETY_STOCK_DAYS, (string) $days);
        }
        if (array_key_exists('max_ad_ratio_pct', $values) && $values['max_ad_ratio_pct'] !== null) {
            $adRatio = round(max(1.0, min(80.0, (float) $values['max_ad_ratio_pct'])), 1);
            CrmSetting::set(self::SETTING_MAX_AD_RATIO_PCT, (string) $adRatio);
        }

        return $this->businessTargets();
    }

    // ---------------------------------------------------------------------
    // 2. Radar Anomali & Kebocoran Margin
    // ---------------------------------------------------------------------

    /**
     * @return array{
     *   reply: string,
     *   blocks: list<array<string, mixed>>,
     *   suggestions: list<string>,
     *   findings: list<array{severity: string, category: string, detail: string, action: string}>,
     *   summary: array<string, mixed>
     * }
     */
    public function detectAnomalies(User $user): array
    {
        $this->requireBusinessRole($user);
        $isOwner = $user->userRole() === UserRole::Owner;
        $targets = $this->businessTargets();

        $nowWib = now(self::TZ);
        $start7 = $nowWib->copy()->subDays(6)->startOfDay()->utc();
        $start30 = $nowWib->copy()->subDays(29)->startOfDay()->utc();

        $findings = [];

        // A. Lonjakan batal / retur (7 hari vs baseline 30 hari)
        $applyBadFilter = function ($q): void {
            $q->where('status_unified', UnifiedOrderStatus::Cancelled->value)
                ->orWhereRaw("LOWER(COALESCE(status_raw, '')) LIKE ?", ['%return%'])
                ->orWhereRaw("LOWER(COALESCE(status_raw, '')) LIKE ?", ['%refund%']);
        };
        $orders7Total = OmnichannelOrder::query()->where('is_sample', false)->where('ordered_at', '>=', $start7)->count();
        $orders7Bad = OmnichannelOrder::query()->where('is_sample', false)->where('ordered_at', '>=', $start7)->where($applyBadFilter)->count();
        $orders30Total = OmnichannelOrder::query()->where('is_sample', false)->where('ordered_at', '>=', $start30)->count();
        $orders30Bad = OmnichannelOrder::query()->where('is_sample', false)->where('ordered_at', '>=', $start30)->where($applyBadFilter)->count();

        $rate7 = $orders7Total > 0 ? round(($orders7Bad / $orders7Total) * 100, 1) : 0.0;
        $rate30 = $orders30Total > 0 ? round(($orders30Bad / $orders30Total) * 100, 1) : 0.0;
        if ($orders7Bad >= 2 && ($rate7 >= 15.0 || $rate7 > ($rate30 + 5.0))) {
            $findings[] = [
                'severity' => 'KRITIS',
                'category' => 'Batal dan Retur',
                'detail' => "Rasio batal/retur 7 hari mencapai {$rate7}% ({$orders7Bad} dari {$orders7Total} pesanan), naik dibanding rata-rata 30 hari ({$rate30}%).",
                'action' => 'Audit alasan batal di halaman Pesanan dan QC, cek kecepatan serah kurir dan kesesuaian stok.',
            ];
        }

        // B. Paket terhambat di ekspedisi > 3 hari
        $stuckThreshold = $nowWib->copy()->subDays(3)->utc();
        $stuckOrders = OmnichannelOrder::query()
            ->where('status_unified', UnifiedOrderStatus::Shipped->value)
            ->whereNotNull('shipped_at')
            ->where('shipped_at', '<=', $stuckThreshold)
            ->orderBy('shipped_at')
            ->limit(20)
            ->get(['id', 'order_number', 'shipping_provider', 'shipped_at']);
        $stuckCount = $stuckOrders->count();
        if ($stuckCount > 0) {
            $sampleNos = $stuckOrders->take(3)->pluck('order_number')->implode(', ');
            $findings[] = [
                'severity' => $stuckCount >= 5 ? 'KRITIS' : 'PERHATIAN',
                'category' => 'Pengiriman Terhambat',
                'detail' => "{$stuckCount} paket masih berstatus dikirim lebih dari 3 hari belum selesai (contoh: {$sampleNos}).",
                'action' => 'Lacak resi di halaman Pesanan (filter Terhambat >3h) dan follow up kurir sebelum pembeli mengajukan komplain.',
            ];
        }

        // Hitung penjualan 30 hari per SKU sekali saja untuk stok kritis & dead stock
        $sold30Map = OmnichannelOrderItem::query()
            ->join('omnichannel_orders', 'omnichannel_orders.id', '=', 'omnichannel_order_items.omnichannel_order_id')
            ->where('omnichannel_orders.is_sample', false)
            ->whereIn('omnichannel_orders.status_unified', ErpReportService::PAID_STATUSES)
            ->where('omnichannel_orders.ordered_at', '>=', $start30)
            ->whereNotNull('omnichannel_order_items.master_sku_id')
            ->groupBy('omnichannel_order_items.master_sku_id')
            ->selectRaw('omnichannel_order_items.master_sku_id as sku_id, SUM(omnichannel_order_items.qty) as total_qty')
            ->pluck('total_qty', 'sku_id');

        $activeSkus = MasterSku::query()
            ->where('is_active', true)
            ->where('is_sellable', true)
            ->where('is_bundle', false)
            ->orderBy('stock_on_hand')
            ->get();

        // C. Kebocoran margin / margin tipis (KHUSUS OWNER)
        $avgFeePct = $this->actualMarketplaceFeePct($start30);
        $thinMarginSkus = [];
        if ($isOwner) {
            foreach ($activeSkus as $sku) {
                $price = (int) $sku->price;
                $hppTotal = (int) $sku->cost_price + (int) $sku->packaging_cost;
                if ($price <= 0 || $sku->cost_price <= 0) {
                    continue;
                }
                $estFee = (int) round($price * ($avgFeePct / 100));
                $netUnit = $price - $hppTotal - $estFee;
                $marginPct = round(($netUnit / $price) * 100, 1);
                if ($marginPct < $targets['min_margin_pct']) {
                    $thinMarginSkus[] = [
                        'sku' => $sku->sku,
                        'name' => $sku->name,
                        'price' => $price,
                        'hpp' => $hppTotal,
                        'net_unit' => $netUnit,
                        'margin_pct' => $marginPct,
                    ];
                }
            }
            usort($thinMarginSkus, fn (array $a, array $b): int => $a['margin_pct'] <=> $b['margin_pct']);
            foreach (array_slice($thinMarginSkus, 0, 3) as $m) {
                $findings[] = [
                    'severity' => $m['net_unit'] <= 0 ? 'KRITIS' : 'PERHATIAN',
                    'category' => 'Kebocoran Margin',
                    'detail' => "{$m['sku']} ({$m['name']}) margin bersih estimasi {$m['margin_pct']}% (laba {$this->rp($m['net_unit'])}/pcs pada harga {$this->rp($m['price'])}, HPP+kemasan {$this->rp($m['hpp'])}, potongan {$avgFeePct}%) di bawah standar {$targets['min_margin_pct']}%.",
                    'action' => 'Jalankan simulasi diskon/harga ulang atau kurangi beban voucher pada SKU ini.',
                ];
            }
        }

        // D. Stok habis / kritis vs safety_stock_days
        $criticalSkus = [];
        $deadStockSkus = [];
        foreach ($activeSkus as $sku) {
            $sold30 = (int) ($sold30Map[$sku->id] ?? 0);
            $stock = (int) $sku->stock_on_hand;
            $buffer = (int) $sku->safety_buffer;
            $dailyRate = $sold30 / 30.0;
            $daysLeft = $dailyRate > 0 ? (int) floor($stock / $dailyRate) : null;

            if ($stock <= 0 || $stock <= $buffer || ($daysLeft !== null && $daysLeft < $targets['safety_stock_days'])) {
                $criticalSkus[] = [
                    'sku' => $sku->sku,
                    'name' => $sku->name,
                    'stock' => $stock,
                    'days_left' => $daysLeft,
                    'sold_30' => $sold30,
                ];
            } elseif ($sold30 === 0 && $stock >= 20) {
                $deadStockSkus[] = [
                    'sku' => $sku->sku,
                    'name' => $sku->name,
                    'stock' => $stock,
                ];
            }
        }

        if ($criticalSkus !== []) {
            $outCount = count(array_filter($criticalSkus, fn (array $s): bool => $s['stock'] <= 0));
            $topNames = collect($criticalSkus)->take(3)->map(
                fn (array $s): string => $s['sku'].' (sisa '.$s['stock'].' pcs'.($s['days_left'] !== null ? ", ±{$s['days_left']}h" : '').')'
            )->implode(', ');
            $findings[] = [
                'severity' => $outCount > 0 ? 'KRITIS' : 'PERHATIAN',
                'category' => 'Stok Habis / Kritis',
                'detail' => count($criticalSkus)." SKU di bawah batas aman {$targets['safety_stock_days']} hari atau buffer ({$outCount} habis): {$topNames}.",
                'action' => 'Siapkan Purchase Order (PO) restock atau dorong sinkron stok gudang agar tidak oversell.',
            ];
        }

        if ($deadStockSkus !== []) {
            $topDead = collect($deadStockSkus)->sortByDesc('stock')->take(3)->map(
                fn (array $s): string => "{$s['sku']} ({$s['stock']} pcs)"
            )->implode(', ');
            $findings[] = [
                'severity' => 'PERHATIAN',
                'category' => 'Dead Stock (>30 Hari)',
                'detail' => count($deadStockSkus)." SKU mengendap tanpa penjualan 30 hari terakhir: {$topDead}.",
                'action' => 'Jadikan hadiah bundling, flash sale LIVE, atau sampel kreator affiliate untuk mencairkan stok.',
            ];
        }

        // E. Video viral tapi konversi nol (30 hari)
        $viralZeroOrders = ContentPost::query()
            ->official()
            ->where('posted_at', '>=', $start30)
            ->where('views', '>=', 1000)
            ->where('orders_count', 0)
            ->orderByDesc('views')
            ->limit(5)
            ->get(['title', 'platform', 'views', 'likes', 'product_clicks']);

        if ($viralZeroOrders->isNotEmpty()) {
            $topVid = $viralZeroOrders->first();
            $titleSnippet = Str::limit((string) ($topVid->title ?? 'Konten tanpa judul'), 50);
            $findings[] = [
                'severity' => 'PERHATIAN',
                'category' => 'Konten Viral 0 Order',
                'detail' => $viralZeroOrders->count().' video tembus >= 1.000 views namun 0 pesanan (tertinggi '.number_format((int) $topVid->views, 0, ',', '.')." views: \"{$titleSnippet}\").",
                'action' => 'Pasang tautan keranjang kuning / pin komentar CTA promo, lalu ulangi hook video ini saat sesi LIVE.',
            ];
        }

        $criticalCount = count(array_filter($findings, fn (array $f): bool => $f['severity'] === 'KRITIS'));

        $statItems = [
            ['label' => 'Temuan Kritis', 'value' => (string) $criticalCount, 'hint' => count($findings).' total radar'],
            ['label' => 'Paket Terhambat >3h', 'value' => (string) $stuckCount, 'hint' => 'Status dikirim'],
            ['label' => 'Stok Kritis / Habis', 'value' => (string) count($criticalSkus), 'hint' => "Target aman {$targets['safety_stock_days']} hari"],
            $isOwner
                ? ['label' => 'SKU Margin Tipis', 'value' => (string) count($thinMarginSkus), 'hint' => "Target >= {$targets['min_margin_pct']}%"]
                : ['label' => 'Dead Stock >30h', 'value' => (string) count($deadStockSkus), 'hint' => '0 terjual 30 hari'],
        ];

        $blocks = [
            ['type' => 'stats', 'title' => 'Radar Anomali Operasional JUNSO', 'items' => $statItems],
        ];

        if ($findings !== []) {
            $blocks[] = [
                'type' => 'table',
                'title' => 'Daftar Prioritas Temuan Radar Anomali',
                'columns' => ['Prioritas', 'Kategori', 'Temuan', 'Tindakan Disarankan'],
                'rows' => array_map(fn (array $f): array => [
                    $f['severity'],
                    $f['category'],
                    $f['detail'],
                    $f['action'],
                ], $findings),
            ];
        }

        $reply = $findings === []
            ? "Radar Anomali JUNSO bersih. Tidak ditemukan lonjakan batal/retur, paket terhambat lebih dari 3 hari, stok kritis di bawah standar {$targets['safety_stock_days']} hari, ataupun video viral tanpa konversi."
            : "Radar Anomali mendeteksi **".count($findings)." temuan** ({$criticalCount} kritis) berdasarkan perbandingan 7 hari terakhir terhadap baseline 30 hari dan standar bisnis JUNSO.\n\n"
              .collect($findings)->map(fn (array $f, int $i): string => ($i + 1).". **[{$f['severity']}] {$f['category']}** — {$f['detail']}\n   *Tindakan:* {$f['action']}")->implode("\n");

        $suggestions = $isOwner
            ? [
                'Buatkan draft PO restock untuk SKU kritis',
                'Simulasi promo diskon 15% produk terlaris',
                'Buatkan paket bahan rapat mingguan dalam Word',
            ]
            : [
                'Analisis formula menang jam LIVE dan konten terbaik',
                'Buatkan paket bahan rapat mingguan dalam Word',
                'Pesanan siap kirim dan terhambat hari ini',
            ];

        return [
            'reply' => $reply,
            'blocks' => $blocks,
            'suggestions' => $suggestions,
            'findings' => $findings,
            'summary' => [
                'total_findings' => count($findings),
                'critical_count' => $criticalCount,
                'cancel_rate_7d_pct' => $rate7,
                'cancel_rate_30d_pct' => $rate30,
                'stuck_shipments_gt_3d' => $stuckCount,
                'critical_stock_skus' => count($criticalSkus),
                'dead_stock_skus' => count($deadStockSkus),
                'viral_zero_order_videos' => $viralZeroOrders->count(),
                'thin_margin_skus_count' => $isOwner ? count($thinMarginSkus) : null,
                'targets' => $isOwner ? $targets : ['safety_stock_days' => $targets['safety_stock_days']],
                'findings' => $findings,
            ],
        ];
    }

    // ---------------------------------------------------------------------
    // 3. Simulator "What-If" Promo, Diskon, dan Target Omzet (KHUSUS OWNER)
    // ---------------------------------------------------------------------

    /**
     * @param  array{
     *   mode?: string,
     *   sku_query?: string|null,
     *   discount_pct?: float|null,
     *   affiliate_pct?: float|null,
     *   target_revenue?: int|null
     * }  $params
     * @return array<string, mixed>
     */
    public function simulatePromoOrTarget(User $user, array $params = []): array
    {
        if ($user->userRole() !== UserRole::Owner) {
            return [
                'blocked' => true,
                'reply' => 'Maaf, **Simulator Promo, Margin, dan Target Omzet** hanya tersedia untuk **Owner** karena menggunakan data HPP, potongan marketplace, dan proyeksi omzet rupiah. Anda tetap bisa menjalankan **Radar Anomali Operasional** atau **Formula Menang LIVE dan Konten**.',
                'blocks' => [],
                'suggestions' => [
                    'Cek radar anomali operasional hari ini',
                    'Analisis formula menang jam LIVE dan konten terbaik',
                    'Buatkan paket bahan rapat mingguan',
                ],
                'summary' => ['blocked' => true, 'reason' => 'owner_only'],
            ];
        }

        $mode = strtolower((string) ($params['mode'] ?? ''));
        if ($mode === '' && ! empty($params['target_revenue']) && empty($params['discount_pct']) && empty($params['sku_query'])) {
            $mode = 'target';
        } elseif ($mode === '') {
            $mode = 'promo';
        }

        if ($mode === 'target') {
            return $this->simulateRevenueTarget($params);
        }

        return $this->simulatePromoDiscount($params);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function simulatePromoDiscount(array $params): array
    {
        $targets = $this->businessTargets();
        $skuQuery = trim((string) ($params['sku_query'] ?? ''));
        $discountPct = max(0.0, min(90.0, (float) ($params['discount_pct'] ?? 10.0)));
        $affiliatePct = max(0.0, min(50.0, (float) ($params['affiliate_pct'] ?? 0.0)));

        $sku = $this->resolveSkuForSimulation($skuQuery);
        if ($sku === null) {
            return [
                'blocked' => false,
                'reply' => 'Belum ada SKU aktif yang memiliki harga jual di database. Lengkapi harga jual dan HPP di halaman Stok terlebih dahulu.',
                'blocks' => [],
                'suggestions' => ['Cek stok kritis hari ini'],
                'summary' => ['error' => 'no_sku_with_price'],
            ];
        }

        $start30 = now(self::TZ)->subDays(29)->startOfDay()->utc();
        $feePct = $this->actualMarketplaceFeePct($start30);
        $price = (int) $sku->price;
        $hppTotal = (int) $sku->cost_price + (int) $sku->packaging_cost;

        $calc = function (float $disc) use ($price, $hppTotal, $feePct, $affiliatePct, $targets): array {
            $promoPrice = (int) round($price * (1 - ($disc / 100)));
            $mktFee = (int) round($promoPrice * ($feePct / 100));
            $affFee = (int) round($promoPrice * ($affiliatePct / 100));
            $netProfit = $promoPrice - $hppTotal - $mktFee - $affFee;
            $marginPct = $promoPrice > 0 ? round(($netProfit / $promoPrice) * 100, 1) : 0.0;
            $status = $netProfit <= 0
                ? 'Rugi'
                : ($marginPct < $targets['min_margin_pct'] ? 'Tipis' : 'Aman');

            return [
                'discount_pct' => $disc,
                'promo_price' => $promoPrice,
                'mkt_fee' => $mktFee,
                'aff_fee' => $affFee,
                'net_profit' => $netProfit,
                'margin_pct' => $marginPct,
                'status' => $status,
            ];
        };

        $picked = $calc($discountPct);

        // Diskon maksimum aman agar margin >= min_margin_pct
        $denom = 1.0 - ($feePct / 100) - ($affiliatePct / 100) - ($targets['min_margin_pct'] / 100);
        $maxSafeDiscount = 0.0;
        if ($denom > 0 && $price > 0 && $hppTotal > 0) {
            $minSafePrice = $hppTotal / $denom;
            $maxSafeDiscount = max(0.0, round((1 - ($minSafePrice / $price)) * 100, 1));
        }

        $tiers = collect([0.0, 5.0, 10.0, 15.0, 20.0, 25.0, $discountPct])
            ->map(fn (float $d): float => round($d, 1))
            ->unique()
            ->sort()
            ->values();

        $rows = $tiers->map(function (float $d) use ($calc): array {
            $r = $calc($d);

            return [
                $r['discount_pct'].'%',
                $this->rp($r['promo_price']),
                $this->rp($r['mkt_fee'] + $r['aff_fee']),
                $this->rp($r['net_profit']),
                $r['margin_pct'].'%',
                $r['status'],
            ];
        })->all();

        $verdict = match ($picked['status']) {
            'Rugi' => "BERBAHAYA: Diskon {$discountPct}% membuat SKU ini **rugi {$this->rp(abs($picked['net_profit']))}/pcs**. Batas diskon aman maksimal **{$maxSafeDiscount}%**.",
            'Tipis' => "PERHATIAN: Diskon {$discountPct}% masih untung {$this->rp($picked['net_profit'])}/pcs, tetapi margin **{$picked['margin_pct']}%** di bawah standar JUNSO ({$targets['min_margin_pct']}%). Batas diskon aman maksimal **{$maxSafeDiscount}%**.",
            default => "AMAN: Diskon {$discountPct}% menghasilkan laba bersih **{$this->rp($picked['net_profit'])}/pcs** (margin **{$picked['margin_pct']}%**, memenuhi standar minimal {$targets['min_margin_pct']}%). Batas diskon aman maksimal hingga **{$maxSafeDiscount}%**.",
        };

        $hppNote = $sku->cost_price <= 0
            ? "\n\n*Catatan:* HPP (`cost_price`) SKU ini masih Rp 0 di master produk, jadi angka laba belum memotong modal beli."
            : '';

        $reply = "**Simulasi Promo {$sku->name} ({$sku->sku})**\n"
            ."Harga normal {$this->rp($price)}, HPP + kemasan {$this->rp($hppTotal)}, estimasi potongan marketplace {$feePct}%".($affiliatePct > 0 ? ", komisi affiliate {$affiliatePct}%" : '').".\n\n"
            .$verdict.$hppNote;

        $blocks = [
            [
                'type' => 'stats',
                'title' => "Hasil Simulasi Diskon {$discountPct}% — {$sku->sku}",
                'items' => [
                    ['label' => 'Harga Promo', 'value' => $this->rp($picked['promo_price']), 'hint' => 'Normal '.$this->rp($price)],
                    ['label' => 'Laba Bersih / pcs', 'value' => $this->rp($picked['net_profit']), 'hint' => "HPP+kemasan {$this->rp($hppTotal)}"],
                    ['label' => 'Margin Bersih', 'value' => $picked['margin_pct'].'%', 'hint' => "Standar >= {$targets['min_margin_pct']}%"],
                    ['label' => 'Diskon Aman Maks', 'value' => $maxSafeDiscount.'%', 'hint' => $picked['status']],
                ],
            ],
            [
                'type' => 'table',
                'title' => "Tabel Sensitivitas Diskon ({$sku->sku})",
                'columns' => ['Diskon', 'Harga Promo', 'Biaya Kanal+Aff', 'Laba / pcs', 'Margin', 'Status'],
                'rows' => $rows,
            ],
        ];

        return [
            'blocked' => false,
            'reply' => $reply,
            'blocks' => $blocks,
            'suggestions' => [
                "Simulasi target omzet bulan ini Rp 100 juta",
                "Simpan standar margin minimal {$targets['min_margin_pct']}%",
                'Cek radar anomali dan kebocoran margin',
            ],
            'summary' => [
                'mode' => 'promo',
                'sku' => $sku->sku,
                'name' => $sku->name,
                'normal_price' => $price,
                'hpp_total' => $hppTotal,
                'marketplace_fee_pct' => $feePct,
                'affiliate_pct' => $affiliatePct,
                'simulated' => $picked,
                'max_safe_discount_pct' => $maxSafeDiscount,
                'min_margin_target_pct' => $targets['min_margin_pct'],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function simulateRevenueTarget(array $params): array
    {
        $targets = $this->businessTargets();
        $nowWib = now(self::TZ);
        $monthStartUtc = $nowWib->copy()->startOfMonth()->utc();
        $daysPassed = max(1, (int) $nowWib->day);
        $daysInMonth = (int) $nowWib->daysInMonth;
        $daysRemaining = max(1, $daysInMonth - $daysPassed + 1);

        $mtdOrders = OmnichannelOrder::query()
            ->where('is_sample', false)
            ->whereIn('status_unified', ErpReportService::PAID_STATUSES)
            ->where('ordered_at', '>=', $monthStartUtc)
            ->get(['gross_amount']);
        $mtdRevenue = (int) $mtdOrders->sum('gross_amount');
        $mtdOrderCount = $mtdOrders->count();

        $start30Utc = $nowWib->copy()->subDays(29)->startOfDay()->utc();
        $orders30 = OmnichannelOrder::query()
            ->where('is_sample', false)
            ->whereIn('status_unified', ErpReportService::PAID_STATUSES)
            ->where('ordered_at', '>=', $start30Utc)
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(gross_amount), 0) as rev')
            ->first();
        $cnt30 = (int) ($orders30->cnt ?? 0);
        $rev30 = (int) ($orders30->rev ?? 0);
        $aov = $cnt30 > 0 ? (int) round($rev30 / $cnt30) : 150000;
        if ($aov <= 0) {
            $aov = 150000;
        }

        $inputTarget = (int) ($params['target_revenue'] ?? 0);
        $savedTarget = $targets['monthly_revenue'];
        $targetRevenue = $inputTarget > 0
            ? $inputTarget
            : ($savedTarget > 0 ? $savedTarget : max(25000000, (int) round(($mtdRevenue / $daysPassed) * $daysInMonth * 1.25)));

        $gap = max(0, $targetRevenue - $mtdRevenue);
        $requiredDailyRev = (int) ceil($gap / $daysRemaining);
        $requiredDailyOrders = (int) ceil($requiredDailyRev / $aov);
        $currentDailyRev = (int) round($mtdRevenue / $daysPassed);
        $scaleFactor = $currentDailyRev > 0 ? max(1.0, $requiredDailyRev / $currentDailyRev) : 1.5;
        $progressPct = $targetRevenue > 0 ? round(($mtdRevenue / $targetRevenue) * 100, 1) : 0.0;

        // Prediksi SKU yang paling cepat habis di kecepatan target
        $sold30BySku = OmnichannelOrderItem::query()
            ->join('omnichannel_orders', 'omnichannel_orders.id', '=', 'omnichannel_order_items.omnichannel_order_id')
            ->where('omnichannel_orders.is_sample', false)
            ->whereIn('omnichannel_orders.status_unified', ErpReportService::PAID_STATUSES)
            ->where('omnichannel_orders.ordered_at', '>=', $start30Utc)
            ->whereNotNull('omnichannel_order_items.master_sku_id')
            ->groupBy('omnichannel_order_items.master_sku_id')
            ->selectRaw('omnichannel_order_items.master_sku_id as sku_id, SUM(omnichannel_order_items.qty) as qty')
            ->pluck('qty', 'sku_id');

        $riskRows = [];
        $skus = MasterSku::query()
            ->where('is_active', true)
            ->where('is_sellable', true)
            ->where('is_bundle', false)
            ->get();

        foreach ($skus as $sku) {
            $sold30 = (int) ($sold30BySku[$sku->id] ?? 0);
            if ($sold30 <= 0) {
                continue;
            }
            $targetDailyPcs = ($sold30 / 30.0) * $scaleFactor;
            $daysCover = $targetDailyPcs > 0 ? (int) floor($sku->stock_on_hand / $targetDailyPcs) : 999;
            $neededForRemainder = (int) ceil($targetDailyPcs * $daysRemaining);
            $shortfall = max(0, $neededForRemainder - (int) $sku->stock_on_hand);

            if ($daysCover <= $daysRemaining || $shortfall > 0) {
                $riskRows[] = [
                    'sku' => $sku->sku,
                    'name' => $sku->name,
                    'stock' => (int) $sku->stock_on_hand,
                    'needed' => $neededForRemainder,
                    'shortfall' => $shortfall,
                    'days_cover' => $daysCover,
                ];
            }
        }
        usort($riskRows, fn (array $a, array $b): int => $a['days_cover'] <=> $b['days_cover']);
        $topRisks = array_slice($riskRows, 0, 6);

        $blocks = [
            [
                'type' => 'stats',
                'title' => 'Simulasi Target Omzet Bulan Ini',
                'items' => [
                    ['label' => 'Target Omzet', 'value' => $this->rp($targetRevenue), 'hint' => "Progres {$progressPct}%"],
                    ['label' => 'Omzet MTD', 'value' => $this->rp($mtdRevenue), 'hint' => "{$mtdOrderCount} pesanan lunas"],
                    ['label' => 'Kebutuhan / Hari', 'value' => $this->rp($requiredDailyRev), 'hint' => "Sisa {$daysRemaining} hari"],
                    ['label' => 'Target Order / Hari', 'value' => $requiredDailyOrders.' order', 'hint' => 'AOV '.$this->rp($aov)],
                ],
            ],
        ];

        if ($topRisks !== []) {
            $blocks[] = [
                'type' => 'table',
                'title' => 'SKU Paling Cepat Habis Jika Kecepatan Target Tercapai',
                'columns' => ['SKU', 'Produk', 'Stok Kini', 'Butuh Sisa Bulan', 'Kekurangan', 'Tahan (Hari)'],
                'rows' => array_map(fn (array $r): array => [
                    $r['sku'],
                    $r['name'],
                    (string) $r['stock'],
                    (string) $r['needed'],
                    (string) $r['shortfall'],
                    $r['days_cover'].' hari',
                ], $topRisks),
            ];
        }

        $reply = "**Simulasi Target Omzet Bulanan: {$this->rp($targetRevenue)}**\n"
            ."Realisasi bulan ini (MTD): **{$this->rp($mtdRevenue)}** ({$progressPct}% dari target, {$mtdOrderCount} pesanan). "
            ."Untuk menutup selisih **{$this->rp($gap)}** dalam sisa **{$daysRemaining} hari**, JUNSO membutuhkan sekitar **{$this->rp($requiredDailyRev)}/hari** atau **{$requiredDailyOrders} pesanan/hari** (berdasarkan AOV aktual {$this->rp($aov)}).\n\n"
            .($topRisks !== []
                ? 'Peringatan stok: **'.count($riskRows).' SKU** berisiko habis sebelum akhir bulan pada kecepatan target (tercepat: '.$topRisks[0]['sku'].' hanya bertahan ±'.$topRisks[0]['days_cover'].' hari).'
                : 'Stok produk terlaris saat ini mencukupi untuk menopang sisa target bulan ini.');

        return [
            'blocked' => false,
            'reply' => $reply,
            'blocks' => $blocks,
            'suggestions' => [
                "Simpan target omzet bulanan {$this->rp($targetRevenue)}",
                'Buatkan draft PO restock untuk SKU kritis',
                'Simulasi promo diskon 15% produk terlaris',
            ],
            'summary' => [
                'mode' => 'target',
                'target_revenue' => $targetRevenue,
                'mtd_revenue' => $mtdRevenue,
                'progress_pct' => $progressPct,
                'gap_revenue' => $gap,
                'days_remaining' => $daysRemaining,
                'aov' => $aov,
                'required_daily_revenue' => $requiredDailyRev,
                'required_daily_orders' => $requiredDailyOrders,
                'stockout_risk_skus' => $topRisks,
            ],
        ];
    }

    // ---------------------------------------------------------------------
    // 4. Formula Menang Konten × LIVE × Penjualan
    // ---------------------------------------------------------------------

    /**
     * @return array{
     *   reply: string,
     *   blocks: list<array<string, mixed>>,
     *   suggestions: list<string>,
     *   summary: array<string, mixed>
     * }
     */
    public function winningFormula(User $user, int $days = 30): array
    {
        $this->requireBusinessRole($user);
        $isOwner = $user->userRole() === UserRole::Owner;
        $days = max(7, min(90, $days));
        $startUtc = now(self::TZ)->subDays($days - 1)->startOfDay()->utc();

        // 1. Jam Beli Tertinggi (WIB) - kelompok blok 2 jam agar grafik bar bersih
        $slotCounts = [
            '00-02' => 0, '02-04' => 0, '04-06' => 0, '06-08' => 0,
            '08-10' => 0, '10-12' => 0, '12-14' => 0, '14-16' => 0,
            '16-18' => 0, '18-20' => 0, '20-22' => 0, '22-24' => 0,
        ];
        $slotKeys = array_keys($slotCounts);

        $orderTimes = OmnichannelOrder::query()
            ->where('is_sample', false)
            ->whereIn('status_unified', ErpReportService::PAID_STATUSES)
            ->where('ordered_at', '>=', $startUtc)
            ->whereNotNull('ordered_at')
            ->pluck('ordered_at');

        foreach ($orderTimes as $ts) {
            $hour = (int) Carbon::parse($ts)->timezone(self::TZ)->format('G');
            $bucketIdx = (int) floor($hour / 2);
            if (isset($slotKeys[$bucketIdx])) {
                $slotCounts[$slotKeys[$bucketIdx]]++;
            }
        }

        $sortedSlots = $slotCounts;
        arsort($sortedSlots);
        $topSlotKey = array_key_first($sortedSlots) ?? '18-20';
        $topSlotCount = $sortedSlots[$topSlotKey] ?? 0;

        // 2. Perbandingan Performa Host LIVE
        $liveSessions = LiveSession::query()
            ->official()
            ->where('started_at', '>=', $startUtc)
            ->get();

        $hostStats = [];
        foreach ($liveSessions as $s) {
            $host = trim((string) ($s->host_name ?? '')) !== '' ? trim((string) $s->host_name) : 'Tim Host JUNSO';
            if (! isset($hostStats[$host])) {
                $hostStats[$host] = [
                    'host' => $host,
                    'sessions' => 0,
                    'minutes' => 0,
                    'viewers' => 0,
                    'peak' => 0,
                    'orders' => 0,
                    'gmv' => 0,
                ];
            }
            $durMin = ($s->started_at !== null && $s->ended_at !== null)
                ? max(15, (int) $s->started_at->diffInMinutes($s->ended_at))
                : 60;
            $hostStats[$host]['sessions']++;
            $hostStats[$host]['minutes'] += $durMin;
            $hostStats[$host]['viewers'] += max((int) $s->viewers_total, (int) $s->views_total);
            $hostStats[$host]['peak'] = max($hostStats[$host]['peak'], (int) $s->peak_viewers);
            $hostStats[$host]['orders'] += (int) $s->orders_count;
            $hostStats[$host]['gmv'] += (int) $s->gmv;
        }
        $hostList = collect($hostStats)
            ->map(function (array $h): array {
                $hours = max(0.5, $h['minutes'] / 60.0);
                $h['hours'] = round($hours, 1);
                $h['avg_viewers'] = $h['sessions'] > 0 ? (int) round($h['viewers'] / $h['sessions']) : 0;
                $h['orders_per_hour'] = round($h['orders'] / $hours, 1);

                return $h;
            })
            ->sortByDesc('orders_per_hour')
            ->values()
            ->all();

        // 3. Pilar & Hook Konten Terbaik
        $pillarLabels = collect(ContentPost::PILLARS)->pluck('label', 'value')->all();
        $posts = ContentPost::query()
            ->official()
            ->where('posted_at', '>=', $startUtc)
            ->get();

        $pillarStats = [];
        foreach ($posts as $p) {
            $key = (string) ($p->pillar ?: 'lainnya');
            if (! isset($pillarStats[$key])) {
                $pillarStats[$key] = [
                    'pillar' => $pillarLabels[$key] ?? ucfirst($key),
                    'videos' => 0,
                    'views' => 0,
                    'orders' => 0,
                ];
            }
            $pillarStats[$key]['videos']++;
            $pillarStats[$key]['views'] += (int) $p->views;
            $pillarStats[$key]['orders'] += (int) $p->orders_count;
        }

        $pillarList = collect($pillarStats)
            ->map(function (array $r): array {
                $r['avg_views'] = $r['videos'] > 0 ? (int) round($r['views'] / $r['videos']) : 0;
                $r['conv_per_1k'] = $r['views'] > 0 ? round(($r['orders'] / $r['views']) * 1000, 2) : 0.0;

                return $r;
            })
            ->sortByDesc('orders')
            ->sortByDesc('conv_per_1k')
            ->values()
            ->all();

        $topHooks = $posts
            ->sortByDesc(fn (ContentPost $p): int => ((int) $p->orders_count * 10000) + (int) $p->views)
            ->take(3)
            ->map(fn (ContentPost $p): array => [
                'title' => Str::limit((string) ($p->title ?? 'Konten JUNSO'), 70),
                'pillar' => $pillarLabels[(string) ($p->pillar ?: 'lainnya')] ?? 'Lainnya',
                'views' => (int) $p->views,
                'orders' => (int) $p->orders_count,
            ])
            ->values()
            ->all();

        $blocks = [];

        if ($orderTimes->isNotEmpty()) {
            $blocks[] = [
                'type' => 'bar',
                'title' => "Distribusi Jam Beli Pelanggan (WIB · {$days} Hari)",
                'unit' => 'angka',
                'items' => collect($slotCounts)->map(fn (int $cnt, string $slot): array => [
                    'label' => $slot.' WIB',
                    'value' => $cnt,
                    'color' => $slot === $topSlotKey ? '#C8102E' : '#09103A',
                ])->values()->all(),
            ];
        }

        if ($hostList !== []) {
            $cols = $isOwner
                ? ['Host', 'Sesi', 'Durasi', 'Rata-rata Viewers', 'Peak', 'Order/Jam', 'GMV']
                : ['Host', 'Sesi', 'Durasi', 'Rata-rata Viewers', 'Peak', 'Order/Jam'];
            $blocks[] = [
                'type' => 'table',
                'title' => "Perbandingan Performa Host LIVE ({$days} Hari)",
                'columns' => $cols,
                'rows' => array_map(fn (array $h): array => $isOwner
                    ? [$h['host'], (string) $h['sessions'], $h['hours'].' jam', number_format($h['avg_viewers'], 0, ',', '.'), number_format($h['peak'], 0, ',', '.'), (string) $h['orders_per_hour'], $this->rp($h['gmv'])]
                    : [$h['host'], (string) $h['sessions'], $h['hours'].' jam', number_format($h['avg_viewers'], 0, ',', '.'), number_format($h['peak'], 0, ',', '.'), (string) $h['orders_per_hour']],
                    array_slice($hostList, 0, 8)),
            ];
        }

        if ($pillarList !== []) {
            $blocks[] = [
                'type' => 'table',
                'title' => "Pilar Konten Paling Efektif ({$days} Hari)",
                'columns' => ['Pilar Konten', 'Jumlah Video', 'Rata-rata Views', 'Order', 'Order / 1.000 Views'],
                'rows' => array_map(fn (array $p): array => [
                    $p['pillar'],
                    (string) $p['videos'],
                    number_format($p['avg_views'], 0, ',', '.'),
                    (string) $p['orders'],
                    (string) $p['conv_per_1k'],
                ], $pillarList),
            ];
        }

        $bestHost = $hostList[0]['host'] ?? null;
        $bestPillar = $pillarList[0]['pillar'] ?? null;
        $hookLines = $topHooks !== []
            ? "\n\n**Hook / Judul Video Unggulan:**\n".collect($topHooks)->map(
                fn (array $h, int $i): string => ($i + 1).". \"{$h['title']}\" ({$h['pillar']} · ".number_format($h['views'], 0, ',', '.')." views, {$h['orders']} order)"
            )->implode("\n")
            : '';

        $reply = "**Formula Menang Konten × LIVE × Penjualan ({$days} Hari Terakhir)**\n"
            .'• **Jam Emas Pembelian (WIB):** '.($topSlotCount > 0 ? "Blok **{$topSlotKey} WIB** paling ramai ({$topSlotCount} pesanan lunas)." : 'Belum ada transaksi tercatat pada periode ini.')."\n"
            .'• **Host LIVE Terkuat:** '.($bestHost !== null ? "**{$bestHost}** ({$hostList[0]['orders_per_hour']} order/jam, peak ".number_format($hostList[0]['peak'], 0, ',', '.').' penonton).' : 'Belum ada data sesi LIVE tercatat.')."\n"
            .'• **Pilar Konten Pemenang:** '.($bestPillar !== null ? "**{$bestPillar}** ({$pillarList[0]['conv_per_1k']} order per 1.000 views)." : 'Belum ada data konten tercatat.')."\n\n"
            .'**Rekomendasi Eksekusi:** Jadwalkan LIVE utama menjelang dan selama blok **'.$topSlotKey.' WIB**'
            .($bestHost !== null ? " dengan host **{$bestHost}**" : '')
            .($bestPillar !== null ? ", lalu unggah 1 video **{$bestPillar}** 1–2 jam sebelum LIVE untuk menarik trafik masuk." : '.')
            .$hookLines;

        return [
            'reply' => $reply,
            'blocks' => $blocks,
            'suggestions' => [
                'Cek radar anomali operasional dan video 0 order',
                'Buatkan paket bahan rapat mingguan dalam Word',
                $isOwner ? 'Simulasi promo diskon 15% untuk sesi LIVE' : 'Stok produk menipis yang perlu disiapkan sebelum LIVE',
            ],
            'summary' => [
                'days' => $days,
                'golden_hour_wib' => $topSlotKey,
                'golden_hour_orders' => $topSlotCount,
                'hosts' => array_map(fn (array $h): array => $isOwner ? $h : array_diff_key($h, ['gmv' => true]), array_slice($hostList, 0, 5)),
                'pillars' => array_slice($pillarList, 0, 6),
                'top_hooks' => $topHooks,
            ],
        ];
    }

    // ---------------------------------------------------------------------
    // 5. Paket Bahan Rapat Mingguan 1-Klik (+ ekspor .docx otomatis)
    // ---------------------------------------------------------------------

    /**
     * @return array{
     *   reply: string,
     *   blocks: list<array<string, mixed>>,
     *   suggestions: list<string>,
     *   file_id: string,
     *   summary: array<string, mixed>
     * }
     */
    public function weeklyExecutivePack(User $user): array
    {
        $this->requireBusinessRole($user);
        $isOwner = $user->userRole() === UserRole::Owner;
        $targets = $this->businessTargets();

        $nowWib = now(self::TZ);
        $start7 = $nowWib->copy()->subDays(6)->startOfDay()->utc();
        $end7 = $nowWib->copy()->endOfDay()->utc();

        $sales = $this->analytics->build($start7, $end7, $isOwner, $user->id, $isOwner);
        $s = $sales['summary'];
        $anomalies = $this->detectAnomalies($user);
        $formula = $this->winningFormula($user, 7);

        $liveCount7 = LiveSession::query()->official()->where('started_at', '>=', $start7)->count();
        $contentCount7 = ContentPost::query()->official()->where('posted_at', '>=', $start7)->count();
        $contentViews7 = (int) ContentPost::query()->official()->where('posted_at', '>=', $start7)->sum('views');
        $affPending = AffiliateSubmission::query()->where('status', 'pending')->count();
        $affApproved = AffiliateSubmission::query()->where('status', 'approved')->count();

        $statItems = [
            ['label' => 'Pesanan Lunas (7h)', 'value' => (string) (int) $s['orders_count'], 'hint' => $this->growthText($s['orders_growth'] ?? null)],
            ['label' => 'Total Terjual (7h)', 'value' => number_format((int) $s['total_units'], 0, ',', '.').' pcs', 'hint' => $this->growthText($s['units_growth'] ?? null)],
            ['label' => 'LIVE dan Konten', 'value' => "{$liveCount7} LIVE / {$contentCount7} video", 'hint' => number_format($contentViews7, 0, ',', '.').' views'],
            ['label' => 'Temuan Radar Anomali', 'value' => (string) $anomalies['summary']['total_findings'], 'hint' => $anomalies['summary']['critical_count'].' kritis'],
        ];

        $erpNetMargin = null;
        if ($isOwner) {
            $erp7 = $this->erp->buildSummary($start7);
            $rev7 = (int) ($erp7['gross_revenue'] ?? $erp7['revenue'] ?? 0);
            $net7 = (int) ($erp7['net_profit'] ?? 0);
            $erpNetMargin = $rev7 > 0 ? round(($net7 / $rev7) * 100, 1) : 0.0;
            array_unshift($statItems, [
                'label' => 'Omzet 7 Hari',
                'value' => $this->rp($rev7),
                'hint' => "Margin bersih {$erpNetMargin}% (target >= {$targets['min_margin_pct']}%)",
            ]);
            $statItems = array_slice($statItems, 0, 4);
        }

        $topProducts = collect($sales['products'])
            ->filter(fn (array $p): bool => (int) $p['total_out'] > 0)
            ->take(5)
            ->values();

        $blocks = [
            ['type' => 'stats', 'title' => 'Ringkasan Rapat Mingguan JUNSO (7 Hari Terakhir)', 'items' => $statItems],
        ];

        if ($topProducts->isNotEmpty()) {
            $cols = $isOwner
                ? ['SKU', 'Produk', 'Terjual (pcs)', 'Stok', 'Omzet', 'Margin']
                : ['SKU', 'Produk', 'Terjual (pcs)', 'Stok', 'Estimasi Habis'];
            $blocks[] = [
                'type' => 'table',
                'title' => 'Top 5 Produk Minggu Ini',
                'columns' => $cols,
                'rows' => $topProducts->map(fn (array $p): array => $isOwner
                    ? [$p['sku'], $p['name'], (string) $p['total_out'], (string) $p['stock'], $this->rp((int) ($p['revenue'] ?? 0)), ($p['margin_pct'] ?? 0).'%']
                    : [$p['sku'], $p['name'], (string) $p['total_out'], (string) $p['stock'], $p['days_left'] !== null ? $p['days_left'].' hari' : 'Aman']
                )->all(),
            ];
        }

        if ($anomalies['findings'] !== []) {
            $blocks[] = [
                'type' => 'table',
                'title' => 'Anomali dan Risiko Prioritas',
                'columns' => ['Prioritas', 'Kategori', 'Temuan', 'Tindakan'],
                'rows' => array_map(fn (array $f): array => [
                    $f['severity'],
                    $f['category'],
                    $f['detail'],
                    $f['action'],
                ], array_slice($anomalies['findings'], 0, 6)),
            ];
        }

        // Susun 5 Prioritas Aksi Minggu Depan berdasarkan data riil
        $priorities = [];
        foreach (array_slice($anomalies['findings'], 0, 3) as $f) {
            $priorities[] = "[{$f['category']}] {$f['action']}";
        }
        $goldenHour = (string) ($formula['summary']['golden_hour_wib'] ?? '18-20');
        $priorities[] = "Fokuskan jadwal LIVE utama di jam emas {$goldenHour} WIB dan ulangi pilar konten dengan konversi tertinggi.";
        if ($affPending > 0) {
            $priorities[] = "Review {$affPending} pendaftar affiliate yang menunggu keputusan agar kapasitas promosi kreator bertambah (saat ini {$affApproved} aktif).";
        } else {
            $priorities[] = "Aktifkan kembali {$affApproved} kreator affiliate yang sudah disetujui untuk mendorong volume pesanan minggu depan.";
        }
        $priorities = array_slice($priorities, 0, 5);

        $blocks[] = [
            'type' => 'table',
            'title' => '5 Prioritas Aksi Minggu Depan',
            'columns' => ['No', 'Rencana Aksi'],
            'rows' => collect($priorities)->values()->map(fn (string $p, int $i): array => [(string) ($i + 1), $p])->all(),
        ];

        $periodLabel = $nowWib->copy()->subDays(6)->locale('id')->translatedFormat('j M').' – '.$nowWib->locale('id')->translatedFormat('j M Y');
        $docTitle = "Bahan Rapat Mingguan JUNSO ({$periodLabel})";
        $docSummary = "Dokumen rapat mingguan otomatis JUNSO periode {$periodLabel}. "
            .'Total '.(int) $s['orders_count'].' pesanan lunas ('.number_format((int) $s['total_units'], 0, ',', '.').' pcs), '
            ."{$liveCount7} sesi LIVE, {$contentCount7} konten tayang (".number_format($contentViews7, 0, ',', '.').' views), '
            .'dan '.$anomalies['summary']['total_findings'].' temuan radar anomali.';
        if ($isOwner && $erpNetMargin !== null) {
            $docSummary .= " Estimasi margin bersih mingguan {$erpNetMargin}% dibanding standar JUNSO {$targets['min_margin_pct']}%.";
        }

        // Generate .docx otomatis memakai FileService
        $file = $this->files->fromBlocks($user, 'docx', $docTitle, $docSummary, $blocks);
        $blocks[] = $this->files->present($file);

        $reply = "**Paket Bahan Rapat Mingguan JUNSO ({$periodLabel})** sudah siap beserta dokumen Word (.docx) yang bisa langsung diunduh dan dibagikan.\n\n"
            ."**5 Prioritas Aksi Minggu Depan:**\n"
            .collect($priorities)->map(fn (string $p, int $i): string => ($i + 1).". {$p}")->implode("\n");

        return [
            'reply' => $reply,
            'blocks' => $blocks,
            'suggestions' => $isOwner
                ? ['Buatkan draft PO restock untuk SKU kritis', 'Simulasi target omzet bulan ini', 'Kirim file ini ke semua karyawan lewat NOT']
                : ['Analisis formula menang jam LIVE dan konten', 'Cek radar anomali hari ini'],
            'file_id' => $file->id,
            'summary' => [
                'period' => $periodLabel,
                'orders_7d' => (int) $s['orders_count'],
                'units_7d' => (int) $s['total_units'],
                'live_7d' => $liveCount7,
                'content_7d' => $contentCount7,
                'anomalies_count' => $anomalies['summary']['total_findings'],
                'file_id' => $file->id,
                'file_name' => $file->name,
                'priorities' => $priorities,
            ],
        ];
    }

    // ---------------------------------------------------------------------
    // Helper internal
    // ---------------------------------------------------------------------

    private function requireBusinessRole(User $user): void
    {
        if ($user->userRole() === UserRole::Administrator) {
            throw new InvalidArgumentException('Analisis bisnis ini hanya untuk Owner dan Karyawan. Administrator fokus pada kesehatan sistem dan API.');
        }
    }

    private function actualMarketplaceFeePct(Carbon $sinceUtc): float
    {
        $row = OmnichannelOrder::query()
            ->where('is_sample', false)
            ->whereIn('status_unified', ErpReportService::PAID_STATUSES)
            ->whereIn('fee_source', OmnichannelOrder::OFFICIAL_FEE_SOURCES)
            ->where('ordered_at', '>=', $sinceUtc)
            ->where('gross_amount', '>', 0)
            ->where('platform_fee', '>', 0)
            ->selectRaw('SUM(gross_amount) as gross, SUM(platform_fee) as fee')
            ->first();

        $gross = (float) ($row->gross ?? 0);
        $fee = (float) ($row->fee ?? 0);
        if ($gross > 0 && $fee > 0) {
            return round(min(45.0, max(1.0, ($fee / $gross) * 100)), 1);
        }

        return 8.0;
    }

    private function resolveSkuForSimulation(string $query): ?MasterSku
    {
        if ($query !== '') {
            $qLower = Str::lower($query);
            $exact = MasterSku::query()
                ->where('is_active', true)
                ->where('price', '>', 0)
                ->where(function ($q) use ($qLower): void {
                    $q->whereRaw('LOWER(sku) = ?', [$qLower])
                        ->orWhereRaw('LOWER(sku) LIKE ?', ['%'.$qLower.'%'])
                        ->orWhereRaw('LOWER(name) LIKE ?', ['%'.$qLower.'%']);
                })
                ->orderByDesc('is_sellable')
                ->first();
            if ($exact !== null) {
                return $exact;
            }
        }

        // Fallback: produk terlaris 30 hari terakhir yang punya harga jual
        $topSkuId = OmnichannelOrderItem::query()
            ->join('omnichannel_orders', 'omnichannel_orders.id', '=', 'omnichannel_order_items.omnichannel_order_id')
            ->join('master_skus', 'master_skus.id', '=', 'omnichannel_order_items.master_sku_id')
            ->where('master_skus.is_active', true)
            ->where('master_skus.price', '>', 0)
            ->whereIn('omnichannel_orders.status_unified', ErpReportService::PAID_STATUSES)
            ->where('omnichannel_orders.ordered_at', '>=', now(self::TZ)->subDays(29)->utc())
            ->groupBy('omnichannel_order_items.master_sku_id')
            ->orderByDesc(DB::raw('SUM(omnichannel_order_items.qty)'))
            ->value('omnichannel_order_items.master_sku_id');

        if ($topSkuId !== null) {
            return MasterSku::query()->find((int) $topSkuId);
        }

        return MasterSku::query()
            ->where('is_active', true)
            ->where('is_sellable', true)
            ->where('price', '>', 0)
            ->orderByDesc('price')
            ->first();
    }

    private function rp(int $amount): string
    {
        $sign = $amount < 0 ? '-' : '';

        return $sign.'Rp '.number_format(abs($amount), 0, ',', '.');
    }

    private function growthText(mixed $growth): string
    {
        if ($growth === null || ! is_numeric($growth)) {
            return 'Minggu ini';
        }
        $g = round((float) $growth, 1);

        return ($g >= 0 ? '+' : '').$g.'% vs 7h lalu';
    }
}
