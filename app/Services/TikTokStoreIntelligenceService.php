<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\ContentPost;
use App\Models\CrmSetting;
use App\Models\LiveSession;
use App\Models\OmnichannelOrderItem;
use App\Models\QcComplaint;
use App\Models\SyncLog;
use App\Models\TikTokAffiliateOrder;
use App\Models\User;
use App\Services\Assistant\JunsoMarketingBrain;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\Not\NotGroupService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Layanan cerdas 4 fitur lanjutan TikTok Shop (menggunakan scope aktif di JUNSO STORE):
 * 1. Editor Penjelasan/Deskripsi, Judul, dan Detail Produk TikTok + Bantu Tulis AI
 * 2. Analisis Performa Toko, Produk, Trafik, dan Bestselling TikTok + Diagnosis AI
 * 3. Sinkron Retur dan Refund TikTok ke Modul QC dan Komplain
 * 4. Pantauan Konten Kreator dan Pengingat Sampel Belum Upload Video
 */
class TikTokStoreIntelligenceService
{
    public function __construct(
        private readonly TikTokShopAdapter $tiktok,
        private readonly AiInsightService $ai,
        private readonly ActivityService $activity,
        private readonly NotGroupService $notGroups,
    ) {}

    public function activeChannel(): ?Channel
    {
        return Channel::query()
            ->where('code', ChannelCode::TikTok->value)
            ->where('is_active', true)
            ->first();
    }

    // =========================================================================
    // 1. EDITOR PENJELASAN / DESKRIPSI, JUDUL, DAN DETAIL PRODUK + BANTU TULIS AI
    // =========================================================================

    /**
     * @return array<string, mixed>
     */
    public function productDetail(string $productId, bool $canViewFinancials): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'product' => null];
        }

        $res = $this->tiktok->fetchProductDetail($channel, $productId);
        if (! $canViewFinancials && is_array($res['product'] ?? null)) {
            $res['product']['skus'] = array_map(static function (array $sku): array {
                $sku['price'] = null;

                return $sku;
            }, (array) ($res['product']['skus'] ?? []));
        }

        return $res;
    }

    /**
     * Bantu tulis judul SEO TikTok Shop, deskripsi HTML rapi, poin jualan, dan hook video
     * memakai Gemini AI dengan fallback lokal khas JUNSO Skincare Pria.
     *
     * @param  array{
     *   title: string,
     *   current_description?: string|null,
     *   category_path?: string|null,
     *   brand_name?: string|null,
     *   focus_notes?: string|null
     * }  $input
     * @return array<string, mixed>
     */
    public function generateAiProductCopy(array $input): array
    {
        $title = trim((string) ($input['title'] ?? 'Produk JUNSO'));
        $currentDesc = trim(strip_tags((string) ($input['current_description'] ?? '')));
        $category = trim((string) ($input['category_path'] ?? 'Perawatan Pria dan Skincare'));
        $brand = trim((string) ($input['brand_name'] ?? 'JUNSO'));
        $focus = trim((string) ($input['focus_notes'] ?? ''));

        $prompt = implode("\n", [
            JunsoMarketingBrain::platformCore('tiktok_copy', false),
            '',
            'Buat ulang judul SEO TikTok Shop yang persuasif (maksimal 115 karakter, tidak spam huruf kapital, patuh aturan TikTok Shop & PerBPOM) serta deskripsi produk HTML bersih (hanya tag <p>, <ul>, <li>, <strong>) dalam Bahasa Indonesia.',
            'Balas JSON murni dengan kunci:',
            '- seo_title (string)',
            '- description_html (string HTML lengkap: Ringkasan Manfaat, Keunggulan Utama, Cara Pemakaian, Isi Paket dan Info Keamanan)',
            '- bullet_highlights (array 4 string singkat)',
            '- video_hooks (array 3 string kalimat pembuka video TikTok/LIVE)',
            '',
            'Data Produk:',
            json_encode([
                'brand' => $brand,
                'judul_saat_ini' => $title,
                'kategori' => $category,
                'catatan_fokus' => $focus !== '' ? $focus : 'Fokus pada hasil praktis, nyaman dipakai harian pria Indonesia, aman BPOM.',
                'ringkasan_deskripsi_lama' => Str::limit($currentDesc, 1200),
            ], JSON_UNESCAPED_UNICODE),
        ]);

        $aiResult = $this->ai->promptJson($prompt, 'tiktok.product_copy');

        if (
            is_array($aiResult)
            && is_string($aiResult['seo_title'] ?? null)
            && trim($aiResult['seo_title']) !== ''
            && is_string($aiResult['description_html'] ?? null)
            && trim($aiResult['description_html']) !== ''
        ) {
            return [
                'ok' => true,
                'provider' => 'gemini',
                'seo_title' => mb_substr(trim($aiResult['seo_title']), 0, 150),
                'description_html' => $this->sanitizeTikTokHtml((string) $aiResult['description_html']),
                'bullet_highlights' => array_slice(array_values(array_map('strval', (array) ($aiResult['bullet_highlights'] ?? []))), 0, 5),
                'video_hooks' => array_slice(array_values(array_map('strval', (array) ($aiResult['video_hooks'] ?? []))), 0, 4),
            ];
        }

        // Cadangan cerdas lokal bila Gemini sedang tidak tersedia.
        $cleanTitle = Str::limit($title, 110, '');
        $focusLine = $focus !== '' ? " Dirancang khusus untuk {$focus}." : ' Dirancang praktis untuk aktivitas harian pria Indonesia agar tetap bersih, rapi, dan percaya diri sepanjang hari.';

        $html = "<p><strong>{$cleanTitle}</strong></p>"
            ."<p>Solusi perawatan pria modern dari {$brand} dengan formula ringan, cepat meresap, dan nyaman dipakai di iklim tropis.{$focusLine}</p>"
            .'<p><strong>Keunggulan Utama:</strong></p>'
            .'<ul>'
            .'<li>Formula ringan yang nyaman untuk pemakaian rutin setiap hari tanpa rasa lengket.</li>'
            .'<li>Membantu menjaga kebersihan, kesegaran, dan penampilan rapi lebih lama.</li>'
            .'<li>Kemasan praktis, mudah dibawa saat kerja, kuliah, maupun traveling.</li>'
            .'<li>Produk resmi JUNSO STORE dengan jaminan keaslian dan pengemasan aman.</li>'
            .'</ul>'
            .'<p><strong>Cara Pemakaian:</strong></p>'
            .'<p>Gunakan secara rutin pagi dan malam atau sebelum beraktivitas sesuai petunjuk pada kemasan untuk hasil yang optimal.</p>'
            .'<p><strong>Informasi Pengiriman dan Jaminan:</strong></p>'
            .'<p>Pesanan yang masuk sebelum batas jam kirim diproses di hari yang sama. Mohon sertakan video unboxing tanpa jeda untuk klaim kendala paket.</p>';

        return [
            'ok' => true,
            'provider' => 'local',
            'seo_title' => $cleanTitle,
            'description_html' => $html,
            'bullet_highlights' => [
                'Formula ringan dan tidak lengket untuk pemakaian harian pria Indonesia',
                'Praktis dipakai sebelum kerja, kuliah, atau aktivitas luar ruangan',
                'Kemasan aman dan mudah dibawa bepergian',
                'Produk resmi JUNSO STORE dengan QC paket sebelum kirim',
            ],
            'video_hooks' => [
                "Buat cowok yang sering beraktivitas di luar, wajib tahu soal {$cleanTitle} ini.",
                "Ini alasan kenapa {$cleanTitle} jadi andalan harian biar tetap rapi tanpa ribet.",
                "Stop salah pilih produk! Coba cek perbedaan sebelum dan sesudah pakai {$cleanTitle}.",
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public function saveProductContent(string $productId, array $fields, ?User $actor): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'audit_note' => null];
        }

        if (isset($fields['description']) && is_string($fields['description'])) {
            $fields['description'] = $this->sanitizeTikTokHtml($fields['description']);
        }

        $res = $this->tiktok->updateProductContent($channel, $productId, $fields);

        if ($res['ok']) {
            if (! empty($fields['title']) && Schema::hasTable('channel_listings')) {
                ChannelListing::query()
                    ->where('channel_id', $channel->id)
                    ->where('external_product_id', $productId)
                    ->update(['external_name' => mb_substr(trim((string) $fields['title']), 0, 255)]);
            }

            $verb = isset($fields['status_action'])
                ? ($fields['status_action'] === 'activate' ? 'Mengaktifkan' : 'Menonaktifkan')
                : 'Memperbarui judul dan deskripsi';

            $this->activity->record(
                actor: $actor,
                module: 'Produk TikTok',
                message: "{$verb} produk TikTok Shop #{$productId}",
                publicMessage: "{$verb} detail produk di TikTok Shop",
                link: '/inventory?tab=toko',
                action: 'tiktok.product.content.update',
            );
        }

        return $res;
    }

    /**
     * Diagnosa kualitas listing 1 produk TikTok Shop: gabungkan API resmi TikTok (`diagnoseProductListings`)
     * dengan audit otomatis SEO judul, struktur deskripsi HTML, kelengkapan foto, dan kepatuhan BPOM.
     *
     * @return array<string, mixed>
     */
    public function diagnoseProduct(string $productId): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'diagnosis' => null];
        }

        $apiDiag = $this->tiktok->diagnoseProductListings($channel, [$productId]);
        $detail = $this->tiktok->fetchProductDetail($channel, $productId);
        $product = is_array($detail['product'] ?? null) ? $detail['product'] : null;

        $official = $apiDiag['diagnoses'][0] ?? null;
        $issues = is_array($official['issues'] ?? null) ? $official['issues'] : [];
        $tier = strtoupper((string) ($official['quality_tier'] ?? 'GOOD'));

        if ($product !== null) {
            $title = trim((string) ($product['title'] ?? ''));
            $descPlain = trim(strip_tags((string) ($product['description'] ?? '')));
            $imgCount = count((array) ($product['main_images'] ?? []));

            if (mb_strlen($title) < 40) {
                $issues[] = [
                    'field' => 'TITLE',
                    'code' => 'title_too_short',
                    'how_to_solve' => 'Judul terlalu pendek (< 40 karakter). Tambahkan manfaat utama, isi kemasan, dan kata kunci pencarian pria agar CTR naik.',
                    'quality_tier' => 'FAIR',
                ];
            } elseif (mb_strlen($title) > 125) {
                $issues[] = [
                    'field' => 'TITLE',
                    'code' => 'title_too_long',
                    'how_to_solve' => 'Judul terlalu panjang (> 125 karakter) sehingga terpotong di layar HP pembeli. Ringkas kata kunci utama di 70 karakter pertama.',
                    'quality_tier' => 'FAIR',
                ];
            }

            if (mb_strlen($descPlain) < 220) {
                $issues[] = [
                    'field' => 'DESCRIPTION',
                    'code' => 'description_thin',
                    'how_to_solve' => 'Deskripsi masih singkat (< 220 karakter). Tambahkan poin keunggulan, cara pakai, isi paket, dan info resmi BPOM.',
                    'quality_tier' => 'POOR',
                ];
            }

            if ($imgCount < 5) {
                $issues[] = [
                    'field' => 'IMAGE',
                    'code' => 'images_below_optimal',
                    'how_to_solve' => "Baru ada {$imgCount} foto produk. TikTok Shop merekomendasikan minimal 5 foto (produk utama, tekstur, cara pakai, manfaat, dan nomor BPOM).",
                    'quality_tier' => 'FAIR',
                ];
            }

            if (preg_match('/\b(sembuh|menyembuhkan|100%\s*hilang|permanen|instan\s*putih|obat\s*jerawat)\b/iu', $title.' '.$descPlain)) {
                $issues[] = [
                    'field' => 'COMPLIANCE',
                    'code' => 'bpom_claim_risk',
                    'how_to_solve' => 'Terdeteksi kata berisiko melanggar aturan iklan kosmetik BPOM/TikTok (klaim medis/instan). Ubah menjadi frasa aman seperti "membantu merawat".',
                    'quality_tier' => 'POOR',
                ];
            }

            if ($official === null) {
                $hasPoor = collect($issues)->contains(fn ($i): bool => ($i['quality_tier'] ?? '') === 'POOR');
                $tier = $hasPoor ? 'POOR' : (count($issues) > 0 ? 'FAIR' : 'GOOD');
            }
        }

        if ($official === null && $product === null) {
            return [
                'ok' => false,
                'scope_missing' => (bool) ($apiDiag['scope_missing'] ?? $detail['scope_missing'] ?? false),
                'message' => (string) ($apiDiag['message'] ?? $detail['message'] ?? 'Gagal mendiagnosa produk TikTok Shop.'),
                'diagnosis' => null,
            ];
        }

        return [
            'ok' => true,
            'scope_missing' => false,
            'source' => $official !== null ? 'tiktok_api_plus_audit' : 'local_audit',
            'message' => count($issues) > 0
                ? 'Ditemukan '.count($issues).' saran optimasi kualitas listing produk.'
                : 'Kualitas listing produk sudah sangat baik (GOOD).',
            'diagnosis' => [
                'product_id' => $productId,
                'quality_tier' => $tier,
                'issues_count' => count($issues),
                'issues' => $issues,
            ],
        ];
    }

    // =========================================================================
    // 2. ANALISIS PERFORMA TOKO, PRODUK, TRAFIK, DAN BESTSELLING + DIAGNOSIS AI
    // =========================================================================

    /**
     * @return array<string, mixed>
     */
    public function analyticsOverview(int $days, bool $canViewFinancials): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return [
                'ok' => false,
                'scope_missing' => false,
                'message' => 'TikTok Shop belum terhubung ke Live API.',
                'days' => $days,
                'shop' => null,
                'comparison' => null,
                'products' => [],
                'bestsellers_local' => [],
            ];
        }

        $days = max(7, min(30, $days));
        $end = now()->subDay();
        $start = $end->copy()->subDays($days);

        $shopRes = $this->tiktok->fetchShopPerformance($channel, $start, $end);
        $prodRes = $this->tiktok->fetchProductPerformance($channel, $start, $end, 20);

        $listingMap = $this->productListingMap($channel);

        $products = array_map(static function (array $row) use ($listingMap, $canViewFinancials): array {
            $pid = (string) ($row['product_id'] ?? '');
            $meta = $listingMap[$pid] ?? null;
            $ctr = (float) ($row['click_through_rate_pct'] ?? 0);
            $orders = (int) ($row['orders'] ?? 0);

            $insightTag = 'sehat';
            $insightLabel = 'Performa stabil';
            if ($orders >= 2) {
                $insightTag = 'terlaris';
                $insightLabel = 'Bestselling';
            } elseif ($orders === 0 && $ctr >= 2.0) {
                $insightTag = 'konversi_rendah';
                $insightLabel = 'Banyak diklik, belum checkout';
            } elseif ($ctr > 0 && $ctr < 1.5) {
                $insightTag = 'ctr_rendah';
                $insightLabel = 'CTR rendah, poles judul dan foto';
            }

            return [
                'product_id' => $pid,
                'title' => $meta['title'] ?? ('Produk TikTok #'.$pid),
                'sku' => $meta['sku'] ?? null,
                'stock' => $meta['stock'] ?? null,
                'orders' => $orders,
                'units_sold' => (int) ($row['units_sold'] ?? 0),
                'click_through_rate_pct' => $ctr,
                'gmv' => $canViewFinancials ? (int) ($row['gmv'] ?? 0) : null,
                'insight_tag' => $insightTag,
                'insight_label' => $insightLabel,
            ];
        }, (array) ($prodRes['products'] ?? []));

        // Urutkan: terlaris dulu berdasarkan unit terjual lalu CTR.
        usort($products, static function (array $a, array $b): int {
            if ($b['units_sold'] !== $a['units_sold']) {
                return $b['units_sold'] <=> $a['units_sold'];
            }

            return $b['click_through_rate_pct'] <=> $a['click_through_rate_pct'];
        });

        // Data bestselling lokal dari pesanan TikTok Shop 30 hari (pelengkap saat API produk kosong).
        $localBestsellers = [];
        if (Schema::hasTable('omnichannel_order_items')) {
            $localBestsellers = OmnichannelOrderItem::query()
                ->select('sku', DB::raw('MAX(product_name) as product_name'), DB::raw('SUM(qty) as units_sold'), DB::raw('COUNT(DISTINCT omnichannel_order_id) as orders_count'))
                ->whereHas('order', fn ($q) => $q->where('channel_id', $channel->id)->where('ordered_at', '>=', now()->subDays($days)))
                ->groupBy('sku')
                ->orderByDesc('units_sold')
                ->limit(6)
                ->get()
                ->map(static fn (OmnichannelOrderItem $item): array => [
                    'sku' => (string) $item->sku,
                    'product_name' => (string) $item->product_name,
                    'units_sold' => (int) $item->getAttribute('units_sold'),
                    'orders_count' => (int) $item->getAttribute('orders_count'),
                ])
                ->all();
        }

        $stripFinancials = static function (?array $iv) use ($canViewFinancials): ?array {
            if ($iv === null) {
                return null;
            }
            if (! $canViewFinancials) {
                $iv['gmv'] = null;
                $iv['avg_order_value'] = null;
                $iv['refunds_amount'] = null;
                $iv['gmv_by_source'] = null;
            }

            return $iv;
        };

        return [
            'ok' => $shopRes['ok'] || $prodRes['ok'],
            'scope_missing' => ($shopRes['scope_missing'] ?? false) || ($prodRes['scope_missing'] ?? false),
            'message' => $shopRes['ok'] ? $shopRes['message'] : ($prodRes['message'] ?? $shopRes['message']),
            'days' => $days,
            'can_view_financials' => $canViewFinancials,
            'latest_available_date' => $shopRes['latest_available_date'] ?? null,
            'shop' => $stripFinancials($shopRes['current'] ?? null),
            'comparison' => $stripFinancials($shopRes['previous'] ?? null),
            'products' => $products,
            'bestsellers_local' => $localBestsellers,
        ];
    }

    /**
     * Diagnosis AI atas performa toko, sumber trafik (LIVE vs Video vs Kartu Produk), dan performa produk TikTok.
     *
     * @return array<string, mixed>
     */
    public function diagnoseAnalytics(int $days, bool $canViewFinancials): array
    {
        $overview = $this->analyticsOverview($days, $canViewFinancials);
        if (! $overview['ok'] || $overview['shop'] === null) {
            return [
                'ok' => false,
                'provider' => 'local',
                'message' => $overview['message'] ?? 'Data analitik toko belum tersedia.',
                'diagnosis' => null,
            ];
        }

        $shop = $overview['shop'];
        $comp = $overview['comparison'];
        $topProducts = array_slice($overview['products'], 0, 8);

        $prompt = implode("\n", [
            JunsoMarketingBrain::platformCore('tiktok_analytics', $canViewFinancials),
            '',
            'Analisis metrik performa toko dan produk TikTok Shop di bawah ini dalam Bahasa Indonesia yang langsung bisa dieksekusi tim.',
            'Balas JSON murni dengan kunci:',
            '- headline (string 1 kalimat keputusan utama yang tajam)',
            '- strengths (array 2-3 bukti angka yang sudah bagus)',
            '- bottlenecks (array 2-3 hambatan utama di funnel, misalnya CTR rendah atau trafik video kurang)',
            '- action_plan (array 3-4 langkah prioritas konkret minggu ini lengkap PIC peran dan tolok ukur)',
            '',
            json_encode([
                'periode_hari' => $overview['days'],
                'toko_saat_ini' => $shop,
                'toko_periode_sebelumnya' => $comp,
                'produk' => $topProducts,
            ], JSON_UNESCAPED_UNICODE),
        ]);

        $aiRes = $this->ai->promptJson($prompt, 'tiktok.store_diagnosis');
        if (is_array($aiRes) && is_string($aiRes['headline'] ?? null) && trim($aiRes['headline']) !== '') {
            return [
                'ok' => true,
                'provider' => 'gemini',
                'message' => 'Diagnosis AI TikTok Shop selesai.',
                'diagnosis' => [
                    'headline' => trim((string) $aiRes['headline']),
                    'strengths' => array_slice(array_values(array_map('strval', (array) ($aiRes['strengths'] ?? []))), 0, 4),
                    'bottlenecks' => array_slice(array_values(array_map('strval', (array) ($aiRes['bottlenecks'] ?? []))), 0, 4),
                    'action_plan' => array_slice(array_values(array_map('strval', (array) ($aiRes['action_plan'] ?? []))), 0, 5),
                ],
            ];
        }

        // Heuristik cerdas berbasis data asli TikTok Shop (nol dummy!).
        $impr = (int) ($shop['impressions'] ?? 0);
        $views = (int) ($shop['page_views'] ?? 0);
        $orders = (int) ($shop['orders'] ?? 0);
        $ctr = (float) ($shop['ctr_pct'] ?? 0);
        $conv = (float) ($shop['conversion_pct'] ?? 0);
        $src = (array) ($shop['impressions_by_source'] ?? ['LIVE' => 0, 'VIDEO' => 0, 'PRODUCT_CARD' => 0]);

        $dominantSource = 'LIVE';
        if ($src['PRODUCT_CARD'] >= $src['LIVE'] && $src['PRODUCT_CARD'] >= $src['VIDEO']) {
            $dominantSource = 'Kartu Produk';
        } elseif ($src['VIDEO'] >= $src['LIVE'] && $src['VIDEO'] >= $src['PRODUCT_CARD']) {
            $dominantSource = 'Video Pendek';
        }

        $strengths = [
            "Total {$impr} tayangan produk dan {$views} kunjungan halaman produk dalam {$overview['days']} hari terakhir.",
            "Sumber trafik terbesar berasal dari {$dominantSource} (LIVE: {$src['LIVE']}, Video: {$src['VIDEO']}, Kartu Produk: {$src['PRODUCT_CARD']}).",
        ];
        if ($orders > 0) {
            $strengths[] = "Tercatat {$orders} pesanan ({$shop['units_sold']} pcs) dengan rasio konversi {$conv}%.";
        }

        $bottlenecks = [];
        if ($ctr < 2.5) {
            $bottlenecks[] = "CTR halaman produk masih {$ctr}% (di bawah target 2,5%–4%): judul dan foto sampul produk perlu lebih menonjolkan manfaat utama.";
        }
        if (($src['VIDEO'] ?? 0) < max(200, (int) round($impr * 0.15))) {
            $bottlenecks[] = "Kontribusi tayangan dari Video Pendek masih kecil ({$src['VIDEO']} tayangan) dibanding LIVE dan Kartu Produk.";
        }
        if ($orders === 0 || $conv < 1.5) {
            $bottlenecks[] = "Konversi kunjungan menjadi order masih {$conv}%: perkuat penawaran paket hemat, deskripsi manfaat produk, dan ulasan.";
        }
        if ($bottlenecks === []) {
            $bottlenecks[] = 'Perlu menjaga konsistensi jadwal LIVE dan menambah kreator affiliate aktif untuk memperluas jangkauan baru.';
        }

        $actionPlan = [
            'Perbaiki judul SEO dan 3 baris pertama penjelasan produk teratas menggunakan fitur Bantu Tulis AI di tab Editor Produk.',
            'Tingkatkan produksi video pendek keranjang kuning minimal 1–2 video/hari atau aktifkan Target Collaboration untuk kreator baru.',
            'Evaluasi 3 produk dengan CTR terendah: uji foto utama lebih kontras dengan teks manfaat singkat (misal: Anti Lengket · BPOM).',
            'Jadwalkan sesi LIVE rutin pada jam trafik puncak dengan menyematkan produk terlaris dan promo paket hemat.',
        ];

        return [
            'ok' => true,
            'provider' => 'local',
            'message' => 'Diagnosis performa TikTok Shop siap.',
            'diagnosis' => [
                'headline' => "Trafik utama dari {$dominantSource} ({$impr} tayangan, CTR {$ctr}%, konversi {$conv}%).",
                'strengths' => $strengths,
                'bottlenecks' => $bottlenecks,
                'action_plan' => $actionPlan,
            ],
        ];
    }

    // =========================================================================
    // 3. SINKRON RETUR DAN REFUND TIKTOK KE MODUL QC DAN KOMPLAIN
    // =========================================================================

    /**
     * @return array<string, mixed>
     */
    public function listReturns(int $days, bool $canViewFinancials): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'items' => []];
        }

        $days = max(7, min(90, $days));
        $res = $this->tiktok->fetchReturnsAndCancellations($channel, now()->subDays($days));

        $existingMarkers = [];
        if (Schema::hasTable('qc_complaints')) {
            $rows = QcComplaint::query()
                ->where('channel', 'tiktok')
                ->whereNotNull('batch_code')
                ->where('batch_code', 'like', 'TT-%')
                ->get(['id', 'batch_code', 'status']);
            foreach ($rows as $row) {
                $existingMarkers[(string) $row->batch_code] = ['id' => $row->id, 'status' => $row->status];
            }
        }

        $res['items'] = array_map(static function (array $item) use ($existingMarkers, $canViewFinancials): array {
            $marker = ($item['kind'] === 'return' ? 'TT-RET-' : 'TT-CAN-').$item['external_id'];
            $synced = $existingMarkers[$marker] ?? null;
            $item['qc_marker'] = $marker;
            $item['synced_to_qc'] = $synced !== null;
            $item['qc_complaint_id'] = $synced['id'] ?? null;
            $item['qc_status'] = $synced['status'] ?? null;
            if (! $canViewFinancials) {
                $item['refund_amount'] = null;
            }

            return $item;
        }, (array) ($res['items'] ?? []));

        return $res;
    }

    /**
     * Tarik dan sinkronkan seluruh retur/refund/pembatalan TikTok Shop ke tabel `qc_complaints` tanpa duplikat.
     *
     * @return array{ok: bool, total_found: int, created: int, skipped: int, message: string}
     */
    public function syncReturnsToQc(int $days = 30, ?User $actor = null): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'total_found' => 0, 'created' => 0, 'skipped' => 0, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        if (! Schema::hasTable('qc_complaints')) {
            return ['ok' => false, 'total_found' => 0, 'created' => 0, 'skipped' => 0, 'message' => 'Tabel qc_complaints belum tersedia.'];
        }

        $days = max(7, min(90, $days));
        $res = $this->tiktok->fetchReturnsAndCancellations($channel, now()->subDays($days));
        if (! $res['ok']) {
            return ['ok' => false, 'total_found' => 0, 'created' => 0, 'skipped' => 0, 'message' => $res['message']];
        }

        $created = 0;
        $skipped = 0;

        foreach ($res['items'] as $item) {
            $extId = trim((string) ($item['external_id'] ?? ''));
            if ($extId === '') {
                continue;
            }

            $marker = mb_substr(($item['kind'] === 'return' ? 'TT-RET-' : 'TT-CAN-').$extId, 0, 80);
            if (QcComplaint::query()->where('batch_code', $marker)->exists()) {
                $skipped++;

                continue;
            }

            $category = $this->mapReturnReasonToCategory((string) ($item['reason_text'] ?? $item['reason'] ?? ''));
            $kindLabel = $item['kind'] === 'return' ? 'Retur/Refund TikTok' : 'Pembatalan TikTok';
            $desc = "{$kindLabel} · Order #{$item['order_id']} · Status: {$item['status']} · Qty: {$item['quantity']} · Alasan: {$item['reason_text']}";
            $followUp = ! empty($item['deadline_at'])
                ? 'Batas respon TikTok: '.Carbon::parse($item['deadline_at'])->timezone('Asia/Jakarta')->format('d M Y H.i').' WIB'
                : 'Tarik otomatis dari TikTok Return & Refund API';

            QcComplaint::query()->create([
                'sku' => mb_substr((string) ($item['sku'] ?: 'TIKTOK-RET'), 0, 80),
                'product_name' => mb_substr((string) ($item['product_name'] ?: 'Produk TikTok Shop'), 0, 200),
                'batch_code' => $marker,
                'channel' => 'tiktok',
                'category' => $category,
                'description' => mb_substr($desc, 0, 1000),
                'reported_on' => Carbon::parse((string) ($item['created_at'] ?? now()))->timezone('Asia/Jakarta')->toDateString(),
                'status' => in_array($item['status'], ['COMPLETED', 'CANCELLED', 'CLOSED'], true) ? 'selesai' : 'terbuka',
                'follow_up' => $followUp,
                'is_dummy' => false,
                'created_by' => $actor?->id,
            ]);
            $created++;
        }

        $totalFound = count($res['items']);
        $msg = $created > 0
            ? "{$created} retur/pembatalan baru dari TikTok Shop berhasil masuk ke QC dan Komplain ({$skipped} sudah tercatat sebelumnya)."
            : ($totalFound > 0
                ? "Seluruh {$totalFound} data retur/pembatalan TikTok Shop sudah tercatat di QC dan Komplain."
                : "Tidak ada retur atau pembatalan baru dari TikTok Shop dalam {$days} hari terakhir.");

        SyncLog::query()->create([
            'channel_id' => $channel->id,
            'direction' => 'inbound',
            'topic' => 'qc.tiktok_returns_sync',
            'external_id' => 'tiktok',
            'status' => 'success',
            'message' => $msg,
            'payload' => ['found' => $totalFound, 'created' => $created, 'skipped' => $skipped],
            'created_at' => now(),
        ]);

        if ($created > 0) {
            $this->activity->record(
                actor: $actor,
                module: 'QC dan Komplain',
                message: "Menyinkronkan {$created} retur/pembatalan TikTok Shop ke QC dan Komplain",
                publicMessage: "Menyinkronkan {$created} retur/pembatalan TikTok Shop ke QC dan Komplain",
                link: '/agen/qc',
                action: 'qc.tiktok.returns.sync',
            );
        }

        return [
            'ok' => true,
            'total_found' => $totalFound,
            'created' => $created,
            'skipped' => $skipped,
            'message' => $msg,
        ];
    }

    /**
     * Setujui atau tolak pengajuan retur/refund langsung ke TikTok Shop API dan catat ke QC/Aktivitas.
     *
     * @return array{ok: bool, scope_missing: bool, message: string}
     */
    public function reviewReturn(
        string $returnId,
        string $action,
        ?string $decision,
        ?string $rejectReason,
        ?string $comment,
        ?User $actor,
    ): array {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        $res = $this->tiktok->reviewReturnRequest($channel, $returnId, $action, $decision, $rejectReason, $comment);
        if ($res['ok']) {
            $verb = strtolower($action) === 'approve' ? 'Menyetujui' : 'Menolak';
            if (Schema::hasTable('qc_complaints')) {
                QcComplaint::query()
                    ->where('batch_code', 'TT-RET-'.$returnId)
                    ->update([
                        'follow_up' => mb_substr("{$verb} retur langsung di TikTok Shop oleh ".($actor?->name ?? 'Admin').($comment ? ": {$comment}" : ''), 0, 500),
                        'status' => strtolower($action) === 'approve' ? 'proses' : 'terbuka',
                    ]);
            }

            $this->activity->record(
                actor: $actor,
                module: 'QC dan Komplain',
                message: "{$verb} pengajuan retur TikTok Shop #{$returnId}",
                publicMessage: "{$verb} pengajuan retur di TikTok Shop",
                link: '/agen/qc',
                action: 'tiktok.return.review',
            );
        }

        return $res;
    }

    /**
     * Setujui atau tolak permintaan pembatalan pesanan langsung ke TikTok Shop API.
     *
     * @return array{ok: bool, scope_missing: bool, message: string}
     */
    public function reviewCancellation(
        string $cancelId,
        string $action,
        ?string $rejectReason,
        ?string $comment,
        ?User $actor,
    ): array {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        $res = $this->tiktok->reviewCancellationRequest($channel, $cancelId, $action, $rejectReason, $comment);
        if ($res['ok']) {
            $verb = strtolower($action) === 'approve' ? 'Menyetujui' : 'Menolak';
            if (Schema::hasTable('qc_complaints')) {
                QcComplaint::query()
                    ->where('batch_code', 'TT-CAN-'.$cancelId)
                    ->update([
                        'follow_up' => mb_substr("{$verb} pembatalan di TikTok Shop oleh ".($actor?->name ?? 'Admin').($comment ? ": {$comment}" : ''), 0, 500),
                        'status' => 'selesai',
                    ]);
            }

            $this->activity->record(
                actor: $actor,
                module: 'Pesanan',
                message: "{$verb} pembatalan pesanan TikTok Shop #{$cancelId}",
                publicMessage: "{$verb} permintaan pembatalan di TikTok Shop",
                link: '/orders?channel=tiktok',
                action: 'tiktok.cancellation.review',
            );
        }

        return $res;
    }

    // =========================================================================
    // 4. PANTAUAN KONTEN KREATOR DAN PENGINGAT SAMPEL BELUM UPLOAD VIDEO
    // =========================================================================

    /**
     * Memantau seluruh sampel kreator TikTok Affiliate, mencocokkan apakah kreator sudah
     * mengunggah video/LIVE promosi produk JUNSO, dan menandai sampel yang belum posting konten.
     *
     * @return array<string, mixed>
     */
    public function creatorContentMonitor(): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return [
                'ok' => false,
                'scope_missing' => false,
                'message' => 'TikTok Shop belum terhubung ke Live API.',
                'summary' => [
                    'total' => 0,
                    'awaiting_approval' => 0,
                    'awaiting_shipment' => 0,
                    'shipped_in_transit' => 0,
                    'content_pending' => 0,
                    'overdue_content' => 0,
                    'completed' => 0,
                ],
                'items' => [],
            ];
        }

        $samplesRes = $this->tiktok->fetchSampleApplications($channel, 'ALL', 50);
        if (! $samplesRes['ok']) {
            return [
                'ok' => false,
                'scope_missing' => $samplesRes['scope_missing'],
                'message' => $samplesRes['message'],
                'summary' => [
                    'total' => 0,
                    'awaiting_approval' => 0,
                    'awaiting_shipment' => 0,
                    'shipped_in_transit' => 0,
                    'content_pending' => 0,
                    'overdue_content' => 0,
                    'completed' => 0,
                ],
                'items' => [],
            ];
        }

        // Indeks video dan LIVE kreator TikTok dari database sinkron resmi.
        $videosByHandle = [];
        if (Schema::hasTable('content_posts')) {
            $posts = ContentPost::query()
                ->where('platform', 'tiktok')
                ->orderByDesc('posted_at')
                ->limit(400)
                ->get(['id', 'title', 'url', 'views', 'likes', 'posted_at']);
            foreach ($posts as $post) {
                if ($post->url && preg_match('/tiktok\.com\/@([A-Za-z0-9._]+)/i', (string) $post->url, $m) === 1) {
                    $h = strtolower($m[1]);
                    $videosByHandle[$h][] = [
                        'title' => (string) $post->title,
                        'url' => (string) $post->url,
                        'views' => (int) $post->views,
                        'posted_at' => $post->posted_at?->toIso8601String(),
                    ];
                }
            }
        }

        $livesByHandle = [];
        if (Schema::hasTable('live_sessions')) {
            $lives = LiveSession::query()
                ->where('platform', 'tiktok')
                ->orderByDesc('started_at')
                ->limit(200)
                ->get(['id', 'host_name', 'live_url', 'views_total', 'started_at']);
            foreach ($lives as $live) {
                $h = null;
                if ($live->live_url && preg_match('/tiktok\.com\/@([A-Za-z0-9._]+)/i', (string) $live->live_url, $m) === 1) {
                    $h = strtolower($m[1]);
                } else {
                    $h = TikTokAffiliateOrder::normalizeHandle($live->host_name);
                }
                if ($h !== null) {
                    $livesByHandle[$h][] = [
                        'url' => (string) ($live->live_url ?? ''),
                        'views' => (int) $live->views_total,
                        'started_at' => $live->started_at?->toIso8601String(),
                    ];
                }
            }
        }

        $summary = [
            'total' => 0,
            'awaiting_approval' => 0,
            'awaiting_shipment' => 0,
            'shipped_in_transit' => 0,
            'content_pending' => 0,
            'overdue_content' => 0,
            'completed' => 0,
        ];

        $items = [];
        foreach ((array) ($samplesRes['items'] ?? []) as $app) {
            $status = strtoupper((string) ($app['status'] ?? 'PENDING'));
            if (in_array($status, ['REJECTED', 'CANCELLED', 'EXPIRED'], true)) {
                continue;
            }

            $summary['total']++;
            $handleNorm = TikTokAffiliateOrder::normalizeHandle((string) ($app['creator_username'] ?? ''));
            $appliedAt = ! empty($app['applied_at']) ? Carbon::parse((string) $app['applied_at']) : null;
            $daysWaiting = $appliedAt ? max(0, (int) $appliedAt->diffInDays(now())) : 0;

            $matchedVideos = [];
            if ($handleNorm !== null && isset($videosByHandle[$handleNorm])) {
                foreach ($videosByHandle[$handleNorm] as $v) {
                    if ($appliedAt === null || empty($v['posted_at']) || Carbon::parse($v['posted_at'])->gte($appliedAt->copy()->subDay())) {
                        $matchedVideos[] = $v;
                    }
                }
            }
            $matchedLives = $handleNorm !== null ? count($livesByHandle[$handleNorm] ?? []) : 0;
            $hasContent = count($matchedVideos) > 0 || $matchedLives > 0;

            $stage = 'content_pending';
            $stageLabel = 'Menunggu Upload Video';
            if (in_array($status, ['PENDING', 'PENDING_APPROVAL'], true)) {
                $stage = 'awaiting_approval';
                $stageLabel = 'Menunggu Persetujuan';
                $summary['awaiting_approval']++;
            } elseif ($status === 'AWAITING_SHIPMENT') {
                $stage = 'awaiting_shipment';
                $stageLabel = 'Siap Kirim Sampel';
                $summary['awaiting_shipment']++;
            } elseif ($status === 'COMPLETED' || $hasContent) {
                $stage = 'completed';
                $stageLabel = $hasContent ? 'Sudah Upload Konten' : 'Selesai';
                $summary['completed']++;
            } elseif ($status === 'SHIPPED' && $daysWaiting < 7) {
                $stage = 'shipped_in_transit';
                $stageLabel = 'Sampel Dalam Pengiriman';
                $summary['shipped_in_transit']++;
            } else {
                $stage = 'content_pending';
                $stageLabel = 'Belum Upload Video';
                $summary['content_pending']++;
            }

            $overdue = $stage === 'content_pending' && $daysWaiting >= 7;
            if ($overdue) {
                $summary['overdue_content']++;
            }

            $productTitle = (string) ($app['product_title'] ?? 'produk JUNSO');
            $creatorName = (string) ($app['creator_nickname'] ?: $app['creator_username']);

            $items[] = [
                'application_id' => $app['application_id'],
                'status' => $status,
                'stage' => $stage,
                'stage_label' => $stageLabel,
                'creator_open_id' => $app['creator_open_id'],
                'creator_username' => $app['creator_username'],
                'creator_nickname' => $app['creator_nickname'],
                'creator_followers' => $app['creator_followers'],
                'creator_avg_video_views' => $app['creator_avg_video_views'],
                'product_id' => $app['product_id'],
                'product_title' => $productTitle,
                'tracking_number' => $app['tracking_number'],
                'applied_at' => $app['applied_at'],
                'days_waiting' => $daysWaiting,
                'overdue' => $overdue,
                'matched_videos_count' => count($matchedVideos),
                'matched_lives_count' => $matchedLives,
                'latest_video_url' => $matchedVideos[0]['url'] ?? null,
                'latest_video_views' => $matchedVideos[0]['views'] ?? 0,
                'recommended_reminder_text' => "Halo Kak {$creatorName}, salam dari JUNSO STORE! Apakah sampel {$productTitle} sudah diterima dengan baik? Kalau sudah cocok, boleh dibantu jadwalkan review video keranjang kuningnya ya Kak. Terima kasih banyak!",
            ];
        }

        // Prioritaskan yang overdue dan belum upload video di bagian atas.
        $orderMap = [
            'content_pending' => 1,
            'awaiting_approval' => 2,
            'awaiting_shipment' => 3,
            'shipped_in_transit' => 4,
            'completed' => 5,
        ];
        usort($items, static function (array $a, array $b) use ($orderMap): int {
            if ($a['overdue'] !== $b['overdue']) {
                return $b['overdue'] <=> $a['overdue'];
            }
            $pa = $orderMap[$a['stage']] ?? 9;
            $pb = $orderMap[$b['stage']] ?? 9;
            if ($pa !== $pb) {
                return $pa <=> $pb;
            }

            return $b['days_waiting'] <=> $a['days_waiting'];
        });

        return [
            'ok' => true,
            'scope_missing' => false,
            'message' => count($items) > 0
                ? 'Pantauan konten dan sampel kreator TikTok berhasil dimuat.'
                : 'Belum ada sampel kreator aktif yang perlu dipantau.',
            'summary' => $summary,
            'items' => $items,
        ];
    }

    /**
     * Kirim ringkasan pengingat kreator sampel belum upload video ke grup NOT "Asisten Junso".
     *
     * @return array{ok: bool, sent: bool, pending_count: int, message: string}
     */
    public function notifyPendingSampleCreators(?User $actor = null, bool $force = false): array
    {
        $todayKey = 'tiktok_sample_reminder_sent_'.now('Asia/Jakarta')->toDateString();
        if (! $force && CrmSetting::get($todayKey) === '1') {
            return ['ok' => true, 'sent' => false, 'pending_count' => 0, 'message' => 'Pengingat sampel hari ini sudah dikirim ke Asisten Junso.'];
        }

        $monitor = $this->creatorContentMonitor();
        if (! $monitor['ok']) {
            return ['ok' => false, 'sent' => false, 'pending_count' => 0, 'message' => $monitor['message']];
        }

        $needAction = array_values(array_filter(
            (array) $monitor['items'],
            static fn (array $item): bool => in_array($item['stage'], ['content_pending', 'awaiting_approval', 'awaiting_shipment'], true),
        ));

        if ($needAction === []) {
            return ['ok' => true, 'sent' => false, 'pending_count' => 0, 'message' => 'Semua sampel kreator sudah tertangani dan belum ada yang terlambat upload video.'];
        }

        $this->notGroups->ensure();
        $room = $this->notGroups->room(NotGroupService::DAILY);
        if ($room === null) {
            return ['ok' => false, 'sent' => false, 'pending_count' => count($needAction), 'message' => 'Grup Asisten Junso belum tersedia.'];
        }

        $s = $monitor['summary'];
        $lines = [
            'Affiliate TikTok · Pengingat Sampel dan Konten Kreator',
            "Ringkasan: {$s['content_pending']} belum upload video ({$s['overdue_content']} lewat 7 hari), {$s['awaiting_approval']} menunggu persetujuan sampel, {$s['awaiting_shipment']} siap kirim.",
            '',
        ];

        foreach (array_slice($needAction, 0, 8) as $idx => $item) {
            $num = $idx + 1;
            $tag = $item['overdue'] ? 'TERLAMBAT ' : '';
            $lines[] = "{$num}. {$item['creator_username']} — {$tag}{$item['stage_label']} ({$item['days_waiting']} hari) · ".Str::limit($item['product_title'], 60);
        }
        $lines[] = '';
        $lines[] = 'Tindak lanjuti langsung lewat tab Pantauan Konten atau Inbox Kreator di Beranda / menu Affiliate.';

        $this->notGroups->post($room, implode("\n", $lines));
        CrmSetting::set($todayKey, '1');

        $this->activity->record(
            actor: $actor,
            module: 'Affiliate TikTok',
            message: 'Mengirim pengingat sampel dan konten kreator belum tayang ke grup Asisten Junso',
            publicMessage: 'Mengirim pengingat sampel dan konten kreator ke grup Asisten Junso',
            link: '/tasks',
            action: 'affiliates.tiktok.sample.remind',
        );

        return [
            'ok' => true,
            'sent' => true,
            'pending_count' => count($needAction),
            'message' => 'Pengingat '.count($needAction).' sampel kreator berhasil dikirim ke grup Asisten Junso.',
        ];
    }

    private function sanitizeTikTokHtml(string $html): string
    {
        // Hapus blok <script> dan <style> beserta isinya terlebih dahulu.
        $clean = (string) preg_replace('/<\s*(script|style)\b[^>]*>.*?<\s*\/\s*\1\s*>/is', '', $html);
        $clean = strip_tags($clean, '<p><br><ul><ol><li><strong><b><em><i><h3><h4>');
        // Hapus seluruh atribut (on*, style, javascript:, dll.) dari tag HTML yang diizinkan.
        $clean = (string) preg_replace('/<(\/?)(p|br|ul|ol|li|strong|b|em|i|h3|h4)\b[^>]*>/i', '<$1$2>', $clean);

        return trim($clean);
    }

    private function mapReturnReasonToCategory(string $reason): string
    {
        $lower = strtolower($reason);
        if (str_contains($lower, 'damage') || str_contains($lower, 'rusak') || str_contains($lower, 'bocor') || str_contains($lower, 'broken') || str_contains($lower, 'defect')) {
            return 'rusak';
        }
        if (str_contains($lower, 'wrong') || str_contains($lower, 'salah') || str_contains($lower, 'not as described')) {
            return 'salah_kirim';
        }
        if (str_contains($lower, 'missing') || str_contains($lower, 'kurang') || str_contains($lower, 'incomplete')) {
            return 'kurang';
        }
        if (str_contains($lower, 'expir') || str_contains($lower, 'kedaluwarsa')) {
            return 'kedaluwarsa';
        }
        if (str_contains($lower, 'allergy') || str_contains($lower, 'alergi') || str_contains($lower, 'iritasi') || str_contains($lower, 'skin')) {
            return 'reaksi_kulit';
        }

        return 'lainnya';
    }

    /**
     * @return array<string, array{title: string, sku: string|null, stock: int|null}>
     */
    private function productListingMap(Channel $channel): array
    {
        if (! Schema::hasTable('channel_listings')) {
            return [];
        }

        $map = [];
        $rows = ChannelListing::query()
            ->with('masterSku:id,sku,name,stock_on_hand')
            ->where('channel_id', $channel->id)
            ->whereNotNull('external_product_id')
            ->get(['external_product_id', 'external_sku', 'external_name', 'last_synced_stock', 'master_sku_id']);

        foreach ($rows as $row) {
            $pid = trim((string) $row->external_product_id);
            if ($pid === '' || isset($map[$pid])) {
                continue;
            }
            $map[$pid] = [
                'title' => trim((string) ($row->external_name ?: $row->masterSku?->name ?: 'Produk TikTok #'.$pid)),
                'sku' => $row->masterSku?->sku ?? ($row->external_sku ?: null),
                'stock' => $row->last_synced_stock ?? $row->masterSku?->stock_on_hand,
            ];
        }

        return $map;
    }
}
