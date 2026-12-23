<?php

namespace App\Services\Assistant;

/**
 * Kalkulator Metrik Head of Marketing JUNSO (Bagian D1–D6 & Uji Penerimaan T01–T16).
 *
 * Seluruh rumus kritis dihitung 100% deterministik di PHP tanpa pembulatan antar-langkah:
 *  - Nilai null ("belum tersedia") berbeda dengan 0.
 *  - Pembagi nol selalu mengembalikan null beserta alasan eksplisit ("tidak dapat dihitung").
 *  - Rasio gabungan wajib menjumlahkan pembilang dan penyebut kompatibel (bukan rerata persentase).
 */
final class MarketingMetricsCalculator
{
    public const VERSION = JunsoMarketingBrain::FORMULA_VERSION;

    /**
     * D1: Penjualan bersih (R), Laba Kotor, Kontribusi K1, K2, K2 Program,
     * Rasio Kontribusi m, Batas CPA Order, dan ROAS Impas (basis penjualan bersih).
     *
     * @return array<string, mixed>
     */
    public function contributionEconomics(
        float $grossProductValue,
        float $sellerDiscount = 0.0,
        float $netRefundReversal = 0.0,
        ?float $netHpp = null,
        float $variableNonMediaCost = 0.0,
        float $mediaSpend = 0.0,
        float $programExtraCost = 0.0,
        ?int $uniqueOrders = null,
        ?float $targetK2Ratio = null,
    ): array {
        $netSales = $grossProductValue - $sellerDiscount - $netRefundReversal;
        $notes = [];

        $grossProfit = null;
        $grossMarginPct = null;
        $k1 = null;
        $k2 = null;
        $k2Program = null;
        $contributionRatio = null;
        $breakEvenRoas = null;
        $targetRoas = null;

        if ($netHpp === null) {
            $notes[] = 'Margin penuh tidak tersedia karena HPP bersih belum lengkap (tidak boleh diisi nol).';
        } else {
            $grossProfit = $netSales - $netHpp;
            $grossMarginPct = $netSales > 0 ? round(($grossProfit / $netSales) * 100, 2) : null;
            $k1 = $netSales - $netHpp - $variableNonMediaCost;
            $k2 = $k1 - $mediaSpend;
            $k2Program = $k2 - $programExtraCost;

            if ($netSales > 0) {
                $contributionRatio = $k1 / $netSales;
                if ($contributionRatio > 0) {
                    $breakEvenRoas = round(1.0 / $contributionRatio, 2);
                    if ($targetK2Ratio !== null && $contributionRatio > $targetK2Ratio) {
                        $targetRoas = round(1.0 / ($contributionRatio - $targetK2Ratio), 2);
                    }
                } else {
                    $notes[] = 'ROAS impas tidak dapat dihitung karena rasio kontribusi K1 <= 0.';
                }
            } else {
                $notes[] = 'Rasio kontribusi tidak dapat dihitung karena penjualan bersih R <= 0.';
            }
        }

        $aovNet = ($uniqueOrders !== null && $uniqueOrders > 0) ? round($netSales / $uniqueOrders, 2) : null;
        $k1PerOrder = ($k1 !== null && $uniqueOrders !== null && $uniqueOrders > 0) ? round($k1 / $uniqueOrders, 2) : null;
        $attributedRoas = null;
        if ($mediaSpend > 0) {
            $attributedRoas = round($netSales / $mediaSpend, 2);
        } elseif ($netSales > 0) {
            $notes[] = 'ROAS tidak dapat dihitung karena belanja media sama dengan nol.';
        }

        return [
            'formula_version' => self::VERSION,
            'gross_product_value' => round($grossProductValue, 2),
            'net_sales_r' => round($netSales, 2),
            'net_hpp' => $netHpp !== null ? round($netHpp, 2) : null,
            'gross_profit' => $grossProfit !== null ? round($grossProfit, 2) : null,
            'gross_margin_pct' => $grossMarginPct,
            'k1' => $k1 !== null ? round($k1, 2) : null,
            'k2' => $k2 !== null ? round($k2, 2) : null,
            'k2_program' => $k2Program !== null ? round($k2Program, 2) : null,
            'contribution_ratio_m' => $contributionRatio !== null ? round($contributionRatio, 4) : null,
            'contribution_ratio_pct' => $contributionRatio !== null ? round($contributionRatio * 100, 2) : null,
            'break_even_roas' => $breakEvenRoas,
            'target_roas' => $targetRoas,
            'attributed_roas' => $attributedRoas,
            'aov_net' => $aovNet,
            'k1_per_order' => $k1PerOrder,
            'notes' => $notes,
        ];
    }

    /**
     * D2: Dekomposisi berurutan penjualan website R = T × q × a.
     * Menjamin efek_trafik + efek_order_per_sesi + efek_aov == R1 - R0 secara persis.
     *
     * @return array<string, mixed>
     */
    public function decomposeRevenue(
        int $sessions0,
        int $orders0,
        float $revenue0,
        int $sessions1,
        int $orders1,
        float $revenue1,
    ): array {
        $deltaRevenue = $revenue1 - $revenue0;
        $deltaPct = $revenue0 > 0 ? round(($deltaRevenue / $revenue0) * 100, 2) : null;

        if ($sessions0 <= 0 || $sessions1 <= 0 || $orders0 <= 0 || $orders1 <= 0) {
            return [
                'valid' => false,
                'reason' => 'Dekomposisi R = T × q × a dihentikan karena sesi atau order salah satu periode bernilai nol (AOV/intensitas order tidak terdefinisi).',
                'delta_revenue' => round($deltaRevenue, 2),
                'delta_pct' => $deltaPct,
            ];
        }

        $q0 = $orders0 / $sessions0;
        $q1 = $orders1 / $sessions1;
        $a0 = $revenue0 / $orders0;
        $a1 = $revenue1 / $orders1;

        $trafficEffect = ($sessions1 - $sessions0) * $q0 * $a0;
        $orderRateEffect = $sessions1 * ($q1 - $q0) * $a0;
        $aovEffect = $sessions1 * $q1 * ($a1 - $a0);

        $effects = [
            'traffic' => abs($trafficEffect),
            'order_per_session' => abs($orderRateEffect),
            'aov' => abs($aovEffect),
        ];
        arsort($effects);
        $largestDriver = array_key_first($effects);

        return [
            'valid' => true,
            'period_0' => [
                'sessions' => $sessions0,
                'orders' => $orders0,
                'revenue' => round($revenue0, 2),
                'order_per_session_pct' => round($q0 * 100, 2),
                'aov' => round($a0, 2),
            ],
            'period_1' => [
                'sessions' => $sessions1,
                'orders' => $orders1,
                'revenue' => round($revenue1, 2),
                'order_per_session_pct' => round($q1 * 100, 2),
                'aov' => round($a1, 2),
            ],
            'delta_revenue' => round($deltaRevenue, 2),
            'delta_pct' => $deltaPct,
            'order_rate_diff_pp' => round(($q1 - $q0) * 100, 2),
            'order_rate_diff_rel_pct' => $q0 > 0 ? round((($q1 - $q0) / $q0) * 100, 2) : null,
            'effects' => [
                'traffic' => round($trafficEffect, 2),
                'order_per_session' => round($orderRateEffect, 2),
                'aov' => round($aovEffect, 2),
                'sum_check' => round($trafficEffect + $orderRateEffect + $aovEffect, 2),
            ],
            'largest_driver' => $largestDriver,
        ];
    }

    /**
     * D2 & T16: Penurunan target penjualan ke order, sesi, unit keluar, dan kekurangan stok.
     *
     * @return array<string, mixed>
     */
    public function planTargetGap(
        float $targetRevenue,
        float $actualRevenue,
        int $daysRemaining,
        float $assumedAov,
        ?float $assumedOrderPerSession = null,
        int $unitsPerOrder = 1,
        ?int $availableStock = null,
    ): array {
        $gap = max(0.0, $targetRevenue - $actualRevenue);
        $days = max(1, $daysRemaining);
        $dailyNeeded = $gap / $days;
        $extraOrders = $assumedAov > 0 ? (int) ceil($gap / $assumedAov) : null;
        $extraSessions = ($extraOrders !== null && $assumedOrderPerSession !== null && $assumedOrderPerSession > 0)
            ? (int) ceil($extraOrders / $assumedOrderPerSession)
            : null;
        $unitsNeeded = $extraOrders !== null ? $extraOrders * max(1, $unitsPerOrder) : null;
        $stockShortfall = ($unitsNeeded !== null && $availableStock !== null)
            ? max(0, $unitsNeeded - $availableStock)
            : null;

        return [
            'gap_revenue' => round($gap, 2),
            'daily_revenue_needed' => round($dailyNeeded, 2),
            'extra_orders' => $extraOrders,
            'extra_sessions' => $extraSessions,
            'units_needed' => $unitsNeeded,
            'available_stock' => $availableStock,
            'stock_shortfall' => $stockShortfall,
            'feasible_by_stock' => $stockShortfall === null ? null : $stockShortfall === 0,
        ];
    }

    /**
     * D3 & T06/T09: Metrik funnel & iklan berlabel tegas (tidak mencampur penyebut).
     *
     * @return array<string, mixed>
     */
    public function funnelRates(
        ?int $impressions = null,
        ?int $destinationClicks = null,
        ?int $storeVisitors = null,
        ?int $conversions = null,
        ?float $spend = null,
        ?float $attributedValue = null,
    ): array {
        $notes = [];
        $ctrPct = ($impressions !== null && $impressions > 0 && $destinationClicks !== null)
            ? round(($destinationClicks / $impressions) * 100, 2)
            : null;
        $cvrImpressionsPct = ($impressions !== null && $impressions > 0 && $conversions !== null)
            ? round(($conversions / $impressions) * 100, 4)
            : null;
        $cvrClicksPct = ($destinationClicks !== null && $destinationClicks > 0 && $conversions !== null)
            ? round(($conversions / $destinationClicks) * 100, 2)
            : null;
        $cvrVisitorsPct = ($storeVisitors !== null && $storeVisitors > 0 && $conversions !== null)
            ? round(($conversions / $storeVisitors) * 100, 2)
            : null;

        $cpm = ($spend !== null && $impressions !== null && $impressions > 0)
            ? round(($spend / $impressions) * 1000, 2)
            : null;
        $cpc = ($spend !== null && $destinationClicks !== null && $destinationClicks > 0)
            ? round($spend / $destinationClicks, 2)
            : null;
        $cpa = ($spend !== null && $conversions !== null && $conversions > 0)
            ? round($spend / $conversions, 2)
            : null;

        $roas = null;
        if ($spend !== null && $spend > 0 && $attributedValue !== null) {
            $roas = round($attributedValue / $spend, 2);
        } elseif ($spend !== null && $spend <= 0 && $attributedValue !== null && $attributedValue > 0) {
            $notes[] = 'ROAS tidak dapat dihitung karena belanja iklan sama dengan nol.';
        }

        return [
            'ctr_tujuan_pct' => $ctrPct,
            'cvr_impresi_pct' => $cvrImpressionsPct,
            'cvr_klik_pct' => $cvrClicksPct,
            'cvr_pengunjung_pct' => $cvrVisitorsPct,
            'cpm' => $cpm,
            'cpc_tujuan' => $cpc,
            'cpa' => $cpa,
            'roas_kanal' => $roas,
            'notes' => $notes,
        ];
    }

    /**
     * D3 & T07: Rasio gabungan tertimbang (jumlahkan pembilang & penyebut, BUKAN rerata persen).
     *
     * @param  list<array{numerator: float|int, denominator: float|int}>  $segments
     * @return array{numerator: float, denominator: float, rate: float|null, rate_pct: float|null}
     */
    public function weightedRate(array $segments): array
    {
        $num = 0.0;
        $den = 0.0;
        foreach ($segments as $s) {
            $num += (float) ($s['numerator'] ?? 0);
            $den += (float) ($s['denominator'] ?? 0);
        }

        return [
            'numerator' => round($num, 4),
            'denominator' => round($den, 4),
            'rate' => $den > 0 ? round($num / $den, 6) : null,
            'rate_pct' => $den > 0 ? round(($num / $den) * 100, 2) : null,
        ];
    }

    /**
     * D6 & T15: Lift uji acak sederhana dan iROAS dengan normalisasi per unit eksperimen.
     *
     * @return array<string, mixed>
     */
    public function simpleLift(
        int $treatmentN,
        float $treatmentValue,
        int $controlN,
        float $controlValue,
        float $incrementalMediaSpend,
    ): array {
        if ($treatmentN <= 0 || $controlN <= 0) {
            return [
                'valid' => false,
                'reason' => 'Jumlah unit kelompok perlakuan atau kontrol harus positif.',
            ];
        }

        $treatAvg = $treatmentValue / $treatmentN;
        $ctrlAvg = $controlValue / $controlN;
        $liftPerUnit = $treatAvg - $ctrlAvg;
        $incrementalSales = $liftPerUnit * $treatmentN;
        $iRoas = $incrementalMediaSpend > 0 ? round($incrementalSales / $incrementalMediaSpend, 2) : null;

        return [
            'valid' => true,
            'treatment_avg' => round($treatAvg, 2),
            'control_avg' => round($ctrlAvg, 2),
            'lift_per_unit' => round($liftPerUnit, 2),
            'incremental_sales' => round($incrementalSales, 2),
            'incremental_media' => round($incrementalMediaSpend, 2),
            'iroas' => $iRoas,
        ];
    }

    /**
     * D4 & T10: Efisiensi konten per 1.000 views.
     *
     * @return array{clicks_per_1k_views: float|null, orders_per_1k_views: float|null}
     */
    public function contentEfficiency(int $views, int $clicks, int $orders): array
    {
        if ($views <= 0) {
            return ['clicks_per_1k_views' => null, 'orders_per_1k_views' => null];
        }

        return [
            'clicks_per_1k_views' => round(($clicks / $views) * 1000, 2),
            'orders_per_1k_views' => round(($orders / $views) * 1000, 2),
        ];
    }

    /**
     * D4 & T12: Kontribusi per jam LIVE + total sesi.
     *
     * @return array{hours: float, total: float, per_hour: float|null}
     */
    public function liveContributionPerHour(int $effectiveMinutes, float $contribution): array
    {
        $hours = $effectiveMinutes / 60.0;

        return [
            'hours' => round($hours, 2),
            'total' => round($contribution, 2),
            'per_hour' => $hours > 0 ? round($contribution / $hours, 2) : null,
        ];
    }

    /**
     * D5 & T02/T03: Perbandingan Promo Bertingkat (Reguler 2, Beli 2 Gratis 1,
     * Reguler 3, Beli 3 Gratis 2) beserta K1, K2, K2/unit keluar, diskon efektif,
     * ROAS impas, dan volume order promo untuk menyamai kontribusi baseline reguler.
     *
     * @return array{
     *   assumptions: array<string, float|int>,
     *   tiers: list<array<string, mixed>>
     * }
     */
    public function compareTieredPromo(
        float $unitPrice,
        float $unitHpp,
        float $feePct,
        float $otherVarCostPerOrder = 0.0,
        float $mediaPerOrder = 0.0,
        int $baselineOrders = 100,
        float $extraFixedProgramCost = 0.0,
    ): array {
        $defs = [
            ['code' => 'reg_2', 'label' => 'Beli 2 reguler', 'paid_units' => 2, 'free_units' => 0, 'baseline_code' => null],
            ['code' => 'b2g1', 'label' => 'Beli 2 gratis 1', 'paid_units' => 2, 'free_units' => 1, 'baseline_code' => 'reg_2'],
            ['code' => 'reg_3', 'label' => 'Beli 3 reguler', 'paid_units' => 3, 'free_units' => 0, 'baseline_code' => null],
            ['code' => 'b3g2', 'label' => 'Beli 3 gratis 2', 'paid_units' => 3, 'free_units' => 2, 'baseline_code' => 'reg_3'],
        ];

        $computed = [];
        foreach ($defs as $d) {
            $revenue = $unitPrice * $d['paid_units'];
            $totalUnits = $d['paid_units'] + $d['free_units'];
            $feeCost = $revenue * ($feePct / 100.0);
            $hppTotal = $unitHpp * $totalUnits;
            $k1 = $revenue - $hppTotal - $feeCost - $otherVarCostPerOrder;
            $k2 = $k1 - $mediaPerOrder;
            $k2PerUnit = $totalUnits > 0 ? $k2 / $totalUnits : null;
            $effectiveDiscountPct = $totalUnits > 0 ? round(($d['free_units'] / $totalUnits) * 100, 2) : 0.0;
            $m = $revenue > 0 ? $k1 / $revenue : null;
            $breakEvenRoas = ($m !== null && $m > 0) ? round(1.0 / $m, 2) : null;
            $roas = $mediaPerOrder > 0 ? round($revenue / $mediaPerOrder, 2) : null;

            $computed[$d['code']] = [
                'code' => $d['code'],
                'label' => $d['label'],
                'paid_units' => $d['paid_units'],
                'free_units' => $d['free_units'],
                'total_units' => $totalUnits,
                'effective_discount_pct' => $effectiveDiscountPct,
                'revenue' => round($revenue, 2),
                'k1' => round($k1, 2),
                'k2' => round($k2, 2),
                'k2_per_unit' => $k2PerUnit !== null ? round($k2PerUnit, 2) : null,
                'roas' => $roas,
                'break_even_roas' => $breakEvenRoas,
                'baseline_code' => $d['baseline_code'],
                'breakeven_orders_vs_baseline' => null,
            ];
        }

        // Hitung order promo minimum agar total K2 menyamai $baselineOrders order reguler setara
        foreach ($computed as $code => &$row) {
            $baseCode = $row['baseline_code'];
            if ($baseCode === null || ! isset($computed[$baseCode])) {
                continue;
            }
            $baseK2Total = ($baselineOrders * $computed[$baseCode]['k2']) + $extraFixedProgramCost;
            $row['breakeven_orders_vs_baseline'] = $row['k2'] > 0
                ? (int) ceil($baseK2Total / $row['k2'])
                : null;
        }
        unset($row);

        return [
            'assumptions' => [
                'unit_price' => $unitPrice,
                'unit_hpp' => $unitHpp,
                'fee_pct' => $feePct,
                'other_var_cost_per_order' => $otherVarCostPerOrder,
                'media_per_order' => $mediaPerOrder,
                'baseline_orders' => $baselineOrders,
                'extra_fixed_program_cost' => $extraFixedProgramCost,
            ],
            'tiers' => array_values($computed),
        ];
    }

    /**
     * D5 & T14: Analisis afinitas keranjang (Support, Confidence A->B, Lift).
     *
     * @return array{support_pct: float|null, confidence_a_to_b_pct: float|null, lift: float|null}
     */
    public function basketAffinity(int $totalBaskets, int $basketsA, int $basketsB, int $basketsBoth): array
    {
        if ($totalBaskets <= 0) {
            return ['support_pct' => null, 'confidence_a_to_b_pct' => null, 'lift' => null];
        }
        $support = $basketsBoth / $totalBaskets;
        $conf = $basketsA > 0 ? $basketsBoth / $basketsA : null;
        $propB = $basketsB / $totalBaskets;
        $lift = ($conf !== null && $propB > 0) ? $conf / $propB : null;

        return [
            'support_pct' => round($support * 100, 2),
            'confidence_a_to_b_pct' => $conf !== null ? round($conf * 100, 2) : null,
            'lift' => $lift !== null ? round($lift, 2) : null,
        ];
    }

    /**
     * D5 & T13: Repeat rate D-hari hanya pada kohort yang sudah diamati penuh.
     *
     * @return array{mature_buyers: int, immature_buyers: int, repeated: int, repeat_rate_pct: float|null}
     */
    public function cohortRepeatRate(int $totalNewBuyers, int $matureBuyers, int $repeatedWithinWindow): array
    {
        $mature = max(0, min($totalNewBuyers, $matureBuyers));
        $immature = max(0, $totalNewBuyers - $mature);
        $rate = $mature > 0 ? round(($repeatedWithinWindow / $mature) * 100, 2) : null;

        return [
            'mature_buyers' => $mature,
            'immature_buyers' => $immature,
            'repeated' => $repeatedWithinWindow,
            'repeat_rate_pct' => $rate,
        ];
    }

    /**
     * D6: Deteksi anomali berbasis Median Absolute Deviation (MAD) & Modified Z-Score.
     *
     * @param  list<float|int>  $series
     * @return array{median: float|null, mad: float|null, modified_z: float|null, is_signal: bool, note: string|null}
     */
    public function madAnomaly(array $series, float $current): array
    {
        if (count($series) < 3) {
            return [
                'median' => null,
                'mad' => null,
                'modified_z' => null,
                'is_signal' => false,
                'note' => 'Seri historis terlalu pendek (< 3 titik) untuk menghitung MAD.',
            ];
        }

        $vals = array_map('floatval', $series);
        $median = $this->median($vals);
        $absDevs = array_map(fn (float $v): float => abs($v - $median), $vals);
        $mad = $this->median($absDevs);

        if ($mad <= 0.0) {
            return [
                'median' => round($median, 2),
                'mad' => 0.0,
                'modified_z' => null,
                'is_signal' => false,
                'note' => 'MAD bernilai nol (data historis identik); gunakan deviasi absolut beserta konteks.',
            ];
        }

        $z = 0.6745 * ($current - $median) / $mad;

        return [
            'median' => round($median, 2),
            'mad' => round($mad, 2),
            'modified_z' => round($z, 2),
            'is_signal' => abs($z) > 3.5,
            'note' => abs($z) > 3.5 ? 'Penanda awal investigasi (|z| > 3,5), bukan otomatis kesalahan.' : null,
        ];
    }

    /** @param list<float> $values */
    private function median(array $values): float
    {
        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);

        return $n % 2 === 1 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2.0;
    }
}
