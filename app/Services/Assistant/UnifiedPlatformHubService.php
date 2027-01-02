<?php

namespace App\Services\Assistant;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\AffiliateSubmission;
use App\Models\AiMarketingJob;
use App\Models\Channel;
use App\Models\ContentBrief;
use App\Models\ContentPost;
use App\Models\LiveSession;
use App\Models\MarketplaceProductStat;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\QcComplaint;
use App\Models\User;
use App\Services\ErpReportService;
use App\Services\ShopeeStoreSuiteService;
use App\Services\Social\MetaPlatformSuiteService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Hub Terpadu Seluruh AI Platform dan Dashboard untuk Asisten AI JUNSO.
 *
 * Menghubungkan Website junso.id, TikTok Shop/Organik/LIVE/Affiliate, Shopee Toko,
 * Meta (IG/FB/Threads/Ads/CAPI), Agen AI SOP (Marketplace, Konten, QC), dan
 * Tim AI Marketing ke dalam satu otak Head of Marketing dengan diagram visual
 * (stats, bar, funnel, table) dan pemisahan ketat kanal transaksi kanonis vs atribusi.
 */
class UnifiedPlatformHubService
{
    public const TZ = 'Asia/Jakarta';

    public function __construct(
        private readonly MetaPlatformSuiteService $metaSuite,
        private readonly ShopeeStoreSuiteService $shopeeSuite,
        private readonly MarketingMetricsCalculator $calc,
    ) {}

    // ---------------------------------------------------------------------
    // 1. Hub Terpadu SEMUA Platform & Agen AI
    // ---------------------------------------------------------------------

    /**
     * @return array{reply: string, blocks: list<array<string, mixed>>, suggestions: list<string>, summary: array<string, mixed>}
     */
    public function allPlatformsHub(User $user, int $days = 30): array
    {
        $this->requireBusinessRole($user);
        $isOwner = $user->userRole() === UserRole::Owner;
        $days = max(7, min(90, $days));
        $nowWib = now(self::TZ);
        $sinceUtc = $nowWib->copy()->subDays($days - 1)->startOfDay()->utc();
        $prevStartUtc = $nowWib->copy()->subDays(($days * 2) - 1)->startOfDay()->utc();

        // A. Transaksi Kanonis (TIDAK menggabungkan klaim atribusi Meta/Affiliate/GA4)
        $channels = Channel::query()->get()->keyBy('id');
        $currentOrders = OmnichannelOrder::query()
            ->where('is_sample', false)
            ->where('ordered_at', '>=', $sinceUtc)
            ->get(['id', 'channel_id', 'status_unified', 'gross_amount', 'net_payout', 'platform_fee']);

        $prevPaidCount = OmnichannelOrder::query()
            ->where('is_sample', false)
            ->whereIn('status_unified', ErpReportService::PAID_STATUSES)
            ->where('ordered_at', '>=', $prevStartUtc)
            ->where('ordered_at', '<', $sinceUtc)
            ->count();

        $totalCreated = $currentOrders->count();
        $paidOrders = $currentOrders->filter(fn (OmnichannelOrder $o): bool => in_array(
            $o->status_unified instanceof UnifiedOrderStatus ? $o->status_unified->value : (string) $o->status_unified,
            ErpReportService::PAID_STATUSES,
            true
        ));
        $shippedOrDone = $paidOrders->filter(fn (OmnichannelOrder $o): bool => in_array(
            $o->status_unified instanceof UnifiedOrderStatus ? $o->status_unified->value : (string) $o->status_unified,
            [UnifiedOrderStatus::Shipped->value, UnifiedOrderStatus::Completed->value],
            true
        ));
        $completed = $paidOrders->filter(fn (OmnichannelOrder $o): bool => ($o->status_unified instanceof UnifiedOrderStatus ? $o->status_unified->value : (string) $o->status_unified) === UnifiedOrderStatus::Completed->value);
        $cancelledCount = $currentOrders->filter(fn (OmnichannelOrder $o): bool => ($o->status_unified instanceof UnifiedOrderStatus ? $o->status_unified->value : (string) $o->status_unified) === UnifiedOrderStatus::Cancelled->value)->count();

        $paidIds = $paidOrders->pluck('id')->all();
        $unitsByChannel = $paidIds === []
            ? []
            : DB::table('omnichannel_order_items as i')
                ->join('omnichannel_orders as o', 'o.id', '=', 'i.omnichannel_order_id')
                ->whereIn('o.id', $paidIds)
                ->groupBy('o.channel_id')
                ->selectRaw('o.channel_id, SUM(i.qty) as units')
                ->pluck('units', 'channel_id')
                ->all();

        $channelStats = [];
        foreach ($channels as $ch) {
            $chPaid = $paidOrders->where('channel_id', $ch->id);
            $code = $ch->code instanceof ChannelCode ? $ch->code->value : (string) $ch->code;
            $label = match ($code) {
                ChannelCode::WebJunso->value => 'Website junso.id',
                ChannelCode::TikTok->value => 'TikTok Shop',
                ChannelCode::Shopee->value => 'Shopee',
                default => $ch->name ?: ucfirst($code),
            };
            $channelStats[$code] = [
                'code' => $code,
                'label' => $label,
                'active' => (bool) $ch->is_active,
                'orders' => $chPaid->count(),
                'units' => (int) ($unitsByChannel[$ch->id] ?? 0),
                'gross' => (int) $chPaid->sum('gross_amount'),
                'net' => (int) $chPaid->sum('net_payout'),
            ];
        }

        // B. Titik Kontak Promosi (TERPISAH dari transaksi kanonis — anti angka ganda)
        $metaWidget = $this->metaSuite->dashboardWidget($isOwner);
        $tiktokViews = Schema::hasTable('content_posts')
            ? (int) ContentPost::query()->official()->where('platform', 'tiktok')->where('posted_at', '>=', $sinceUtc)->sum('views')
            : 0;
        $liveCount = Schema::hasTable('live_sessions')
            ? LiveSession::query()->official()->where('started_at', '>=', $sinceUtc)->count()
            : 0;
        $affApproved = Schema::hasTable('affiliate_submissions')
            ? AffiliateSubmission::query()->whereIn('status', ['aktif', 'vip'])->count()
            : 0;

        // C. Agen AI SOP & Tim AI Marketing
        $qcOpen = Schema::hasTable('qc_complaints')
            ? QcComplaint::query()->where('is_dummy', false)->whereNotIn('status', ['selesai', 'closed'])->count()
            : 0;
        $briefsActive = Schema::hasTable('content_briefs')
            ? ContentBrief::query()->whereIn('status', ['draf', 'disetujui', 'terjadwal'])->count()
            : 0;
        $aiJobsNeedsReview = Schema::hasTable('ai_marketing_jobs')
            ? AiMarketingJob::query()->whereIn('status', AiMarketingJob::ATTENTION_STATUSES)->count()
            : 0;

        $totalPaid = $paidOrders->count();
        $totalUnits = array_sum(array_column($channelStats, 'units'));
        $totalGross = (int) $paidOrders->sum('gross_amount');
        $totalNet = (int) $paidOrders->sum('net_payout');
        $cancelRate = $totalCreated > 0 ? round(($cancelledCount / $totalCreated) * 100, 1) : 0.0;
        $orderGrowth = $prevPaidCount > 0 ? round((($totalPaid - $prevPaidCount) / $prevPaidCount) * 100, 1) : null;

        $sortedCh = collect($channelStats)->sortByDesc($isOwner ? 'gross' : 'units')->values();
        $topCh = $sortedCh->first();

        // D. Blok Visual: Stats + Bar Perbandingan Kanal + Funnel Operasional + Tabel Ekosistem
        $statItems = [
            [
                'label' => "Order Lunas ({$days}h)",
                'value' => number_format($totalPaid, 0, ',', '.'),
                'hint' => $orderGrowth !== null ? ($orderGrowth >= 0 ? "+{$orderGrowth}%" : "{$orderGrowth}%").' vs periode lalu' : 'Basis transaksi kanonis',
            ],
            [
                'label' => 'Unit Terjual',
                'value' => number_format($totalUnits, 0, ',', '.').' pcs',
                'hint' => "Pembatalan {$cancelRate}%",
            ],
            $isOwner
                ? ['label' => 'Omzet Bruto Kanonis', 'value' => $this->rp($totalGross), 'hint' => 'Net payout '.$this->rp($totalNet)]
                : ['label' => 'Trafik Konten & LIVE', 'value' => number_format($tiktokViews + (int) ($metaWidget['kpis']['views_total'] ?? 0), 0, ',', '.').' views', 'hint' => "{$liveCount} sesi LIVE"],
            [
                'label' => 'Antrean Agen AI & QC',
                'value' => (string) ($qcOpen + $aiJobsNeedsReview),
                'hint' => "{$qcOpen} komplain QC · {$briefsActive} brief aktif",
            ],
        ];

        $blocks = [
            ['type' => 'stats', 'items' => $statItems],
        ];

        $barItems = $sortedCh->map(function (array $c) use ($isOwner): array {
            $color = match ($c['code']) {
                ChannelCode::WebJunso->value => '#09103A',
                ChannelCode::TikTok->value => '#1A2563',
                ChannelCode::Shopee->value => '#C8102E',
                default => '#526075',
            };

            return [
                'label' => $c['label'],
                'value' => $isOwner ? $c['gross'] : $c['units'],
                'color' => $color,
            ];
        })->values()->all();

        if ($barItems !== [] && array_sum(array_column($barItems, 'value')) > 0) {
            $blocks[] = [
                'type' => 'bar',
                'title' => $isOwner
                    ? "Perbandingan Omzet Bruto per Kanal Kanonis ({$days} Hari)"
                    : "Perbandingan Unit Terjual per Kanal Kanonis ({$days} Hari)",
                'unit' => $isOwner ? 'rp' : 'pcs',
                'items' => $barItems,
            ];
        }

        if ($totalCreated > 0) {
            $blocks[] = [
                'type' => 'funnel',
                'title' => "Corong Penyelesaian Pesanan Lintas Kanal ({$days} Hari)",
                'steps' => [
                    ['label' => 'Pesanan Masuk', 'value' => $totalCreated, 'unit' => 'order'],
                    ['label' => 'Order Lunas (Valid)', 'value' => $totalPaid, 'unit' => 'order'],
                    ['label' => 'Sudah Dikirim', 'value' => $shippedOrDone->count(), 'unit' => 'order'],
                    ['label' => 'Pesanan Selesai', 'value' => $completed->count(), 'unit' => 'order'],
                ],
            ];
        }

        $ecoRows = [];
        foreach ($sortedCh as $c) {
            $ecoRows[] = [
                $c['label'],
                'Kanal Transaksi',
                $c['active'] ? 'Aktif' : 'Nonaktif',
                $isOwner
                    ? "{$c['orders']} order · {$c['units']} pcs · {$this->rp($c['gross'])}"
                    : "{$c['orders']} order · {$c['units']} pcs",
            ];
        }
        $metaKpis = (array) ($metaWidget['kpis'] ?? []);
        $ecoRows[] = [
            'Meta (IG, FB, Threads & Ads)',
            'Titik Kontak Promosi',
            ! empty($metaWidget['connected']) ? 'Terhubung' : 'Belum tersambung',
            $isOwner && ($metaKpis['ads_spend_30d'] ?? null) !== null
                ? number_format((int) ($metaKpis['views_total'] ?? 0), 0, ',', '.').' views · Spend '.$this->rp((int) $metaKpis['ads_spend_30d']).' · ROAS '.($metaKpis['ads_roas_30d'] ?? 0).'x'
                : number_format((int) ($metaKpis['views_total'] ?? 0), 0, ',', '.').' views organik · '.(int) ($metaKpis['capi_events_30d'] ?? 0).' event CAPI',
        ];
        $ecoRows[] = [
            'TikTok Organik, LIVE & Affiliate',
            'Titik Kontak Promosi',
            'Aktif di CRM',
            number_format($tiktokViews, 0, ',', '.')." views · {$liveCount} LIVE · {$affApproved} kreator aktif",
        ];
        $ecoRows[] = [
            'Agen AI SOP & Tim AI Marketing',
            'Otomasi Internal',
            'Aktif',
            "{$briefsActive} brief konten · {$qcOpen} QC terbuka · {$aiJobsNeedsReview} review Tim AI",
        ];

        $blocks[] = [
            'type' => 'table',
            'title' => 'Peta Koneksi dan Performa Ekosistem JUNSO',
            'columns' => ['Platform / Modul', 'Peran', 'Status', 'Ringkasan Kinerja'],
            'rows' => $ecoRows,
        ];

        // E. Narasi Head of Marketing (Manusiawi, Jelas, Keputusan Duluan)
        $topName = $topCh['label'] ?? 'belum ada kanal dominan';
        $decision = $totalPaid > 0
            ? "Pusatkan eksekusi minggu ini pada penguatan kanal utama **{$topName}** sambil menuntaskan {$qcOpen} komplain QC terbuka dan menjaga rasio pembatalan di bawah 10%."
            : 'Belum cukup transaksi lunas dalam periode ini untuk menggeser alokasi; prioritaskan memastikan sinkronisasi kanal aktif dan menjalankan 1 siklus LIVE plus konten penarik trafik.';

        $proofText = "Periode {$days} hari terakhir (Asia/Jakarta, data transaksi kanonis terpisah dari klaim atribusi iklan): **{$totalPaid} pesanan lunas** ({$totalUnits} pcs)"
            .($isOwner ? " dengan omzet bruto **{$this->rp($totalGross)}** dan net payout **{$this->rp($totalNet)}**" : '')
            .", rasio pembatalan **{$cancelRate}%**. Di sisi promosi terpisah: Meta mencatat ".number_format((int) ($metaKpis['views_total'] ?? 0), 0, ',', '.').' views organik dan '.(int) ($metaKpis['capi_events_30d'] ?? 0).' event CAPI; TikTok mencatat '.number_format($tiktokViews, 0, ',', '.')." views dan {$liveCount} sesi LIVE (status: **observasi**).";

        $diagnosis = $cancelRate >= 12.0
            ? "Hambatan utama ada pada tingkat pembatalan ({$cancelRate}%) yang memotong konversi dari pesanan masuk ({$totalCreated}) menjadi lunas ({$totalPaid}). Periksa stok varian, waktu serah kurir, dan metode bayar sebelum menambah trafik iklan."
            : ($qcOpen > 0
                ? "Corong transaksi relatif terjaga, tetapi ada {$qcOpen} komplain QC terbuka yang berisiko menurunkan reputasi toko dan repeat order bila terlambat ditangani."
                : 'Alur pesanan dari masuk hingga selesai berjalan rapi; peluang terbesar ada pada peningkatan volume trafik berkualitas dari TikTok LIVE, Meta Reels, dan aktivasi kreator affiliate.');

        $priorities = [
            "1. **Jaga konversi kanal utama ({$topName})** — PIC: Tim Operasional & Marketplace | Tenggat: 48 jam | KPI: selisih pesanan masuk ke selesai dan 0 stok kosong SKU laris | Aturan: tahan dorongan promo pada SKU yang stoknya di bawah safety buffer.",
            '2. **Tutup antrean internal AI & QC** — PIC: Tim QC & Konten | Tenggat: hari ini | KPI: '."{$qcOpen} komplain QC selesai ditindaklanjuti dan {$briefsActive} brief konten maju ke jadwal tayang | Aturan: eskalasi ke Owner jika ada keluhan kualitas batch yang berulang.",
            '3. **Sinkronkan distribusi konten lintas platform** — PIC: Tim Marketing & LIVE | Tenggat: 7 hari | KPI: order per 1.000 views dan klik produk LIVE | Aturan: ulangi format dengan konversi terbaik, hentikan topik yang 2 kali berturut-turut gagal menarik klik.',
        ];

        $reply = "## Keputusan\n{$decision}\n\n"
            ."## Bukti\n{$proofText}\n\n"
            ."## Diagnosis\n{$diagnosis}\n\n"
            ."## Prioritas\n".implode("\n", $priorities)."\n\n"
            ."## Keterbatasan\nAngka klaim iklan Meta/TikTok Ads dilaporkan terpisah dari transaksi kanonis agar tidak terjadi penghitungan ganda. ".($isOwner ? 'Kontribusi bersih K1/K2 membutuhkan kelengkapan HPP dan fee pencairan aktual.' : 'Metrik rupiah, HPP, dan margin dibatasi khusus peran Owner.');

        return [
            'reply' => $reply,
            'blocks' => $blocks,
            'suggestions' => [
                'Bedah performa Meta Organik dan Meta Ads 30 hari',
                'Bandingkan performa TikTok Shop vs Shopee dan funnel Seller Center',
                'Ringkas hasil semua Agen AI SOP dan Tim AI Marketing',
                $isOwner ? 'Simulasi promo bertingkat Beli 2 Gratis 1 vs Beli 3 Gratis 2' : 'Cek radar anomali operasional hari ini',
            ],
            'summary' => [
                'days' => $days,
                'canonical_orders_paid' => $totalPaid,
                'canonical_units' => $totalUnits,
                'cancel_rate_pct' => $cancelRate,
                'gross_revenue' => $isOwner ? $totalGross : null,
                'net_payout' => $isOwner ? $totalNet : null,
                'channels' => $isOwner
                    ? array_values($channelStats)
                    : array_map(fn (array $c): array => array_diff_key($c, ['gross' => true, 'net' => true]), array_values($channelStats)),
                'meta_connected' => (bool) ($metaWidget['connected'] ?? false),
                'meta_views' => (int) ($metaKpis['views_total'] ?? 0),
                'tiktok_views' => $tiktokViews,
                'live_sessions' => $liveCount,
                'qc_open' => $qcOpen,
                'content_briefs_active' => $briefsActive,
                'ai_marketing_needs_review' => $aiJobsNeedsReview,
            ],
        ];
    }

    // ---------------------------------------------------------------------
    // 2. Analisis Khusus Meta (IG, FB, Threads, Ads & CAPI)
    // ---------------------------------------------------------------------

    /**
     * @return array{reply: string, blocks: list<array<string, mixed>>, suggestions: list<string>, summary: array<string, mixed>}
     */
    public function metaPlatformAnalysis(User $user, int $days = 30): array
    {
        $this->requireBusinessRole($user);
        $isOwner = $user->userRole() === UserRole::Owner;
        $days = max(7, min(90, $days));
        $sinceUtc = now(self::TZ)->subDays($days - 1)->startOfDay()->utc();

        $widget = $this->metaSuite->dashboardWidget($isOwner);
        $kpis = (array) ($widget['kpis'] ?? []);

        $platformTotals = [
            'instagram' => ['label' => 'Instagram', 'posts' => 0, 'views' => 0, 'likes' => 0, 'comments' => 0],
            'facebook' => ['label' => 'Facebook', 'posts' => 0, 'views' => 0, 'likes' => 0, 'comments' => 0],
            'threads' => ['label' => 'Threads', 'posts' => 0, 'views' => 0, 'likes' => 0, 'comments' => 0],
        ];

        if (Schema::hasTable('content_posts')) {
            $posts = ContentPost::query()
                ->whereIn('platform', ['instagram', 'facebook', 'threads'])
                ->where('posted_at', '>=', $sinceUtc)
                ->get(['platform', 'views', 'likes', 'comments']);
            foreach ($posts as $p) {
                $k = (string) $p->platform;
                if (isset($platformTotals[$k])) {
                    $platformTotals[$k]['posts']++;
                    $platformTotals[$k]['views'] += (int) $p->views;
                    $platformTotals[$k]['likes'] += (int) $p->likes;
                    $platformTotals[$k]['comments'] += (int) $p->comments;
                }
            }
        }

        $totalOrganicViews = array_sum(array_column($platformTotals, 'views'));
        $totalPosts = array_sum(array_column($platformTotals, 'posts'));
        $adsSpend = $isOwner ? ($kpis['ads_spend_30d'] ?? null) : null;
        $adsRoas = $isOwner ? ($kpis['ads_roas_30d'] ?? null) : null;
        $capiEvents = (int) ($kpis['capi_events_30d'] ?? 0);

        $blocks = [
            [
                'type' => 'stats',
                'items' => [
                    ['label' => 'Status Meta', 'value' => ! empty($widget['connected']) ? 'Terhubung' : 'Belum Aktif', 'hint' => $widget['ig_username'] ? '@'.$widget['ig_username'] : ($widget['page_name'] ?: 'Setel di Pengaturan API')],
                    ['label' => "Konten Organik ({$days}h)", 'value' => "{$totalPosts} post", 'hint' => number_format($totalOrganicViews, 0, ',', '.').' total views'],
                    ['label' => 'Meta CAPI (30h)', 'value' => number_format($capiEvents, 0, ',', '.').' event', 'hint' => ! empty($widget['capi_enabled']) ? 'Server-side aktif' : 'CAPI belum aktif'],
                    $isOwner
                        ? ['label' => 'Meta Ads (30h)', 'value' => $adsSpend !== null ? $this->rp((int) $adsSpend) : 'Belum ditarik', 'hint' => $adsRoas !== null ? "ROAS kanal {$adsRoas}x" : 'Buka tab Meta di Beranda']
                        : ['label' => 'Klik Iklan Meta', 'value' => number_format((int) ($kpis['ads_clicks'] ?? 0), 0, ',', '.'), 'hint' => 'Data biaya khusus Owner'],
                ],
            ],
        ];

        if ($totalOrganicViews > 0) {
            $blocks[] = [
                'type' => 'bar',
                'title' => "Distribusi Views Organik Meta ({$days} Hari)",
                'unit' => 'angka',
                'items' => [
                    ['label' => 'Instagram', 'value' => $platformTotals['instagram']['views'], 'color' => '#C8102E'],
                    ['label' => 'Facebook', 'value' => $platformTotals['facebook']['views'], 'color' => '#09103A'],
                    ['label' => 'Threads', 'value' => $platformTotals['threads']['views'], 'color' => '#334155'],
                ],
            ];
        }

        $blocks[] = [
            'type' => 'table',
            'title' => "Rincian Kanal Ekosistem Meta ({$days} Hari)",
            'columns' => ['Kanal', 'Jumlah Post', 'Views', 'Likes', 'Komentar'],
            'rows' => array_map(fn (array $r): array => [
                $r['label'],
                (string) $r['posts'],
                number_format($r['views'], 0, ',', '.'),
                number_format($r['likes'], 0, ',', '.'),
                number_format($r['comments'], 0, ',', '.'),
            ], array_values($platformTotals)),
        ];

        $connected = ! empty($widget['connected']);
        $decision = ! $connected
            ? 'Selesaikan koneksi akun Meta (Instagram/Facebook Page dan CAPI) di menu Pengaturan API terlebih dahulu agar data organik dan iklan masuk otomatis.'
            : ($totalPosts === 0
                ? 'Jalankan sinkronisasi feed organik Meta dan tetapkan jadwal uji 2 variasi pembuka Reels minggu ini agar data perhatian audiens mulai terkumpul.'
                : 'Pertahankan kanal organik terkuat di Meta untuk awareness/edukasi, lalu gunakan CAPI sebagai pengaman akurasi konversi ke website junso.id.');

        $reply = "## Keputusan\n{$decision}\n\n"
            ."## Bukti\nDalam {$days} hari terakhir tercatat **{$totalPosts} unggahan** organik Meta dengan **".number_format($totalOrganicViews, 0, ',', '.')."** views dan **{$capiEvents} event CAPI** server-side"
            .($isOwner && $adsSpend !== null ? " serta belanja iklan **{$this->rp((int) $adsSpend)}** (ROAS klaim kanal **{$adsRoas}x**)" : '')
            ." (status: **observasi**).\n\n"
            ."## Diagnosis\nKlaim konversi dari Meta Ads tidak boleh langsung dijumlahkan dengan penjualan TikTok Shop atau Shopee karena Meta sering berperan sebagai titik kontak penemuan (awareness) menuju website maupun marketplace. Fokuskan evaluasi konten organik pada jangkauan dan interaksi bermakna, bukan semata penjualan langsung.\n\n"
            ."## Prioritas\n"
            ."1. **Uji 2 variasi pembuka (hook) Reels** — PIC: Tim Konten | Tenggat: 7 hari | KPI: views dan interaksi per post | Aturan: ubah hanya 3 detik pertama, pertahankan isi dan durasi sama.\n"
            ."2. **Pastikan CAPI aktif pada transaksi junso.id** — PIC: Admin / Tim Web | Tenggat: 48 jam | KPI: event Purchase terkirim tanpa duplikasi | Aturan: cek log bila event 0.\n\n"
            ."## Keterbatasan\nRingkasan ini membaca cache Meta Ads dan data konten organik di CRM. Untuk menarik kampanye live terbaru dan mengubah status kampanye, buka tab Meta di Beranda.";

        return [
            'reply' => $reply,
            'blocks' => $blocks,
            'suggestions' => [
                'Bandingkan seluruh platform (Website, TikTok, Shopee, Meta)',
                'Analisis formula menang jam beli WIB, host LIVE, dan pilar konten',
                'Ringkas hasil Agen AI SOP dan Tim AI Marketing',
            ],
            'summary' => [
                'connected' => $connected,
                'days' => $days,
                'platforms' => array_values($platformTotals),
                'capi_events_30d' => $capiEvents,
                'ads_spend_30d' => $adsSpend,
                'ads_roas_30d' => $adsRoas,
            ],
        ];
    }

    // ---------------------------------------------------------------------
    // 3. Analisis Khusus TikTok Shop & Shopee Suite + Funnel Seller Center
    // ---------------------------------------------------------------------

    /**
     * @return array{reply: string, blocks: list<array<string, mixed>>, suggestions: list<string>, summary: array<string, mixed>}
     */
    public function tiktokShopeeSuiteAnalysis(User $user, int $days = 30): array
    {
        $this->requireBusinessRole($user);
        $isOwner = $user->userRole() === UserRole::Owner;
        $days = max(7, min(90, $days));
        $sinceUtc = now(self::TZ)->subDays($days - 1)->startOfDay()->utc();

        $shopee = $this->shopeeSuite->analytics($days, $isOwner);
        $shopeeSum = (array) ($shopee['summary'] ?? []);

        $tiktokChannel = Channel::query()->where('code', ChannelCode::TikTok->value)->first();
        $ttPaid = 0;
        $ttUnits = 0;
        $ttCancelled = 0;
        $ttGross = 0;
        $ttNet = 0;
        if ($tiktokChannel !== null) {
            $ttOrders = OmnichannelOrder::query()
                ->where('channel_id', $tiktokChannel->id)
                ->where('is_sample', false)
                ->where('ordered_at', '>=', $sinceUtc)
                ->get(['id', 'status_unified', 'gross_amount', 'net_payout']);
            $paidIds = [];
            foreach ($ttOrders as $o) {
                $st = $o->status_unified instanceof UnifiedOrderStatus ? $o->status_unified->value : (string) $o->status_unified;
                if ($st === UnifiedOrderStatus::Cancelled->value) {
                    $ttCancelled++;
                } elseif (in_array($st, ErpReportService::PAID_STATUSES, true)) {
                    $paidIds[] = $o->id;
                    $ttPaid++;
                    $ttGross += (int) $o->gross_amount;
                    $ttNet += (int) $o->net_payout;
                }
            }
            if ($paidIds !== []) {
                $ttUnits = (int) DB::table('omnichannel_order_items')->whereIn('omnichannel_order_id', $paidIds)->sum('qty');
            }
        }
        $ttTracked = $ttPaid + $ttCancelled;
        $ttCancelRate = $ttTracked > 0 ? round(($ttCancelled / $ttTracked) * 100, 1) : 0.0;

        // Data Seller Center (jika sudah diimpor di Agen Analisis Marketplace)
        $scStats = Schema::hasTable('marketplace_product_stats')
            ? MarketplaceProductStat::query()
                ->whereDate('period_end', '>=', now(self::TZ)->subDays($days)->toDateString())
                ->get(['channel_code', 'impressions', 'clicks', 'orders_paid', 'orders_completed'])
            : collect();
        $scImpr = (int) $scStats->sum(fn ($r) => (int) ($r->impressions ?? 0));
        $scClicks = (int) $scStats->sum(fn ($r) => (int) ($r->clicks ?? 0));
        $scPaid = (int) $scStats->sum(fn ($r) => (int) ($r->orders_paid ?? 0));
        $scDone = (int) $scStats->sum(fn ($r) => (int) ($r->orders_completed ?? 0));
        $funnelMetrics = $this->calc->funnelRates(
            $scImpr > 0 ? $scImpr : null,
            $scClicks > 0 ? $scClicks : null,
            null,
            $scPaid > 0 ? $scPaid : null,
        );

        $blocks = [
            [
                'type' => 'stats',
                'items' => [
                    ['label' => "TikTok Shop ({$days}h)", 'value' => "{$ttPaid} order", 'hint' => "{$ttUnits} pcs · batal {$ttCancelRate}%"],
                    ['label' => "Shopee ({$days}h)", 'value' => ($shopeeSum['orders'] ?? 0).' order', 'hint' => ($shopeeSum['units'] ?? 0).' pcs · batal '.($shopeeSum['cancel_rate_pct'] ?? 0).'%'],
                    $isOwner
                        ? ['label' => 'Omzet TikTok vs Shopee', 'value' => $this->rp($ttGross).' / '.$this->rp((int) ($shopeeSum['gmv'] ?? 0)), 'hint' => 'Basis transaksi kanonis']
                        : ['label' => 'Total Unit Marketplace', 'value' => number_format($ttUnits + (int) ($shopeeSum['units'] ?? 0), 0, ',', '.').' pcs', 'hint' => 'TikTok + Shopee'],
                    ['label' => 'Funnel Seller Center', 'value' => $funnelMetrics['ctr_tujuan_pct'] !== null ? "CTR {$funnelMetrics['ctr_tujuan_pct']}%" : 'Belum diimpor', 'hint' => $funnelMetrics['cvr_klik_pct'] !== null ? "CVR klik {$funnelMetrics['cvr_klik_pct']}%" : 'Impor di Agen Marketplace'],
                ],
            ],
            [
                'type' => 'bar',
                'title' => $isOwner
                    ? "Perbandingan Omzet TikTok Shop vs Shopee ({$days} Hari)"
                    : "Perbandingan Unit Terjual TikTok Shop vs Shopee ({$days} Hari)",
                'unit' => $isOwner ? 'rp' : 'pcs',
                'items' => [
                    ['label' => 'TikTok Shop', 'value' => $isOwner ? $ttGross : $ttUnits, 'color' => '#09103A'],
                    ['label' => 'Shopee', 'value' => $isOwner ? (int) ($shopeeSum['gmv'] ?? 0) : (int) ($shopeeSum['units'] ?? 0), 'color' => '#C8102E'],
                ],
            ],
        ];

        if ($scImpr > 0 || $scClicks > 0) {
            $blocks[] = [
                'type' => 'funnel',
                'title' => "Funnel Seller Center TikTok dan Shopee ({$days} Hari)",
                'steps' => array_values(array_filter([
                    $scImpr > 0 ? ['label' => 'Impresi Produk', 'value' => $scImpr, 'unit' => 'tayangan'] : null,
                    $scClicks > 0 ? ['label' => 'Klik Produk', 'value' => $scClicks, 'unit' => 'klik'] : null,
                    ['label' => 'Order Dibayar', 'value' => $scPaid, 'unit' => 'order'],
                    ['label' => 'Order Selesai', 'value' => $scDone, 'unit' => 'order'],
                ])),
            ];
        }

        $shOrders = (int) ($shopeeSum['orders'] ?? 0);
        $shUnits = (int) ($shopeeSum['units'] ?? 0);
        $shCancel = (float) ($shopeeSum['cancel_rate_pct'] ?? 0);

        $leader = $ttUnits >= $shUnits ? 'TikTok Shop' : 'Shopee';
        $laggard = $leader === 'TikTok Shop' ? 'Shopee' : 'TikTok Shop';

        $reply = "## Keputusan\nPertahankan ritme eksekusi di **{$leader}** sebagai penggerak volume utama dan perbaiki titik konversi halaman produk di **{$laggard}** sebelum memperbesar promo.\n\n"
            ."## Bukti\nPeriode {$days} hari terakhir (transaksi kanonis CRM, status: **observasi**):\n"
            ."- **TikTok Shop:** {$ttPaid} order lunas ({$ttUnits} pcs), pembatalan {$ttCancelRate}%".($isOwner ? ", omzet bruto {$this->rp($ttGross)}, net payout {$this->rp($ttNet)}" : '').".\n"
            ."- **Shopee:** {$shOrders} order lunas ({$shUnits} pcs), pembatalan {$shCancel}%".($isOwner ? ', omzet bruto '.$this->rp((int) ($shopeeSum['gmv'] ?? 0)).', net payout '.$this->rp((int) ($shopeeSum['net_payout'] ?? 0)) : '').".\n"
            .($scImpr > 0 ? "- **Funnel Seller Center:** {$scImpr} impresi -> {$scClicks} klik (CTR {$funnelMetrics['ctr_tujuan_pct']}%) -> {$scPaid} order dibayar (CVR klik {$funnelMetrics['cvr_klik_pct']}%).\n" : "- **Funnel Seller Center:** belum tersedia data impor impresi/klik untuk periode ini.\n")
            ."\n## Diagnosis\nSebelum menyalahkan konten atau iklan, cek urutan halaman produk (foto pertama, kejelasan judul dan varian, stok, ongkir, dan rating). Ingat bahwa laporan Product GMV Max TikTok dapat mencakup order organik dan affiliate pada SKU terpilih, sehingga tidak boleh diperlakukan sebagai lift murni iklan.\n\n"
            ."## Prioritas\n"
            ."1. **Audit foto pertama dan judul SEO di {$laggard}** — PIC: Tim Marketplace | Tenggat: 3 hari | KPI: CTR produk dan CVR klik | Aturan: ubah 1 elemen per SKU agar perubahan terukur.\n"
            ."2. **Cek penyebab pembatalan tertinggi** — PIC: Tim Operasional | Tenggat: 48 jam | KPI: rasio batal < 8% | Aturan: pastikan stok varian tersinkron sebelum jam promo.\n\n"
            ."## Keterbatasan\n".($scImpr === 0 ? 'Impresi dan klik Seller Center belum diimpor untuk periode ini sehingga CTR dan CVR klik belum dapat dihitung.' : 'Rekonsiliasi Seller Center vs CRM bisa memiliki selisih jeda waktu serah terima dan pembatalan tertunda.');

        return [
            'reply' => $reply,
            'blocks' => $blocks,
            'suggestions' => [
                'Bandingkan seluruh platform (Website, TikTok, Shopee, Meta)',
                'Cek radar anomali dan paket terhambat >3 hari',
                'Ringkas hasil Agen AI SOP dan Tim AI Marketing',
            ],
            'summary' => [
                'days' => $days,
                'tiktok' => ['orders' => $ttPaid, 'units' => $ttUnits, 'cancel_rate_pct' => $ttCancelRate, 'gross' => $isOwner ? $ttGross : null],
                'shopee' => ['orders' => $shOrders, 'units' => $shUnits, 'cancel_rate_pct' => $shCancel, 'gross' => $isOwner ? (int) ($shopeeSum['gmv'] ?? 0) : null],
                'seller_center_funnel' => $funnelMetrics,
            ],
        ];
    }

    // ---------------------------------------------------------------------
    // 4. Ringkasan Semua Agen AI SOP & Tim AI Marketing
    // ---------------------------------------------------------------------

    /**
     * @return array{reply: string, blocks: list<array<string, mixed>>, suggestions: list<string>, summary: array<string, mixed>}
     */
    public function agentsAndMarketingAiSummary(User $user): array
    {
        $this->requireBusinessRole($user);

        $briefCounts = ['draf' => 0, 'disetujui' => 0, 'terjadwal' => 0, 'tayang' => 0];
        if (Schema::hasTable('content_briefs')) {
            $raw = ContentBrief::query()->selectRaw('status, COUNT(*) as cnt')->groupBy('status')->pluck('cnt', 'status');
            foreach ($briefCounts as $st => $v) {
                $briefCounts[$st] = (int) ($raw[$st] ?? 0);
            }
        }
        $briefTotal = array_sum($briefCounts);

        $qcOpen = 0;
        $qcClosed = 0;
        $topQcCat = '-';
        if (Schema::hasTable('qc_complaints')) {
            $qcOpen = QcComplaint::query()->where('is_dummy', false)->whereNotIn('status', ['selesai', 'closed'])->count();
            $qcClosed = QcComplaint::query()->where('is_dummy', false)->whereIn('status', ['selesai', 'closed'])->count();
            $cat = QcComplaint::query()->where('is_dummy', false)->selectRaw('category, COUNT(*) as cnt')->groupBy('category')->orderByDesc('cnt')->first();
            $topQcCat = $cat ? (string) $cat->category : '-';
        }

        $mktStatsCount = Schema::hasTable('marketplace_product_stats') ? MarketplaceProductStat::query()->count() : 0;

        $aiSent = 0;
        $aiReview = 0;
        $aiRunning = 0;
        if (Schema::hasTable('ai_marketing_jobs')) {
            $aiSent = AiMarketingJob::query()->where('status', AiMarketingJob::SENT)->count();
            $aiReview = AiMarketingJob::query()->whereIn('status', AiMarketingJob::ATTENTION_STATUSES)->count();
            $aiRunning = AiMarketingJob::query()->where('status', AiMarketingJob::RUNNING)->count();
        }

        $blocks = [
            [
                'type' => 'stats',
                'items' => [
                    ['label' => 'Tim AI Marketing', 'value' => "{$aiSent} selesai", 'hint' => "{$aiReview} perlu review · {$aiRunning} berjalan"],
                    ['label' => 'Asisten Konten', 'value' => "{$briefTotal} brief", 'hint' => "{$briefCounts['tayang']} sudah tayang"],
                    ['label' => 'QC dan Komplain', 'value' => "{$qcOpen} terbuka", 'hint' => "{$qcClosed} selesai · dominan: {$topQcCat}"],
                    ['label' => 'Analisis Marketplace', 'value' => "{$mktStatsCount} baris", 'hint' => 'Data Seller Center terimpor'],
                ],
            ],
        ];

        if ($briefTotal > 0) {
            $blocks[] = [
                'type' => 'funnel',
                'title' => 'Alur Produksi Konten (Agen Asisten Konten)',
                'steps' => [
                    ['label' => 'Total Brief / Ide', 'value' => $briefTotal, 'unit' => 'brief'],
                    ['label' => 'Disetujui / Lanjut', 'value' => $briefCounts['disetujui'] + $briefCounts['terjadwal'] + $briefCounts['tayang'], 'unit' => 'brief'],
                    ['label' => 'Terjadwal / Tayang', 'value' => $briefCounts['terjadwal'] + $briefCounts['tayang'], 'unit' => 'brief'],
                    ['label' => 'Sudah Tayang', 'value' => $briefCounts['tayang'], 'unit' => 'brief'],
                ],
            ];
        }

        $blocks[] = [
            'type' => 'table',
            'title' => 'Status 4 Modul AI Operasional & Marketing JUNSO',
            'columns' => ['Modul AI', 'Status Antrean', 'Kinerja Tercatat', 'Tindakan Disarankan'],
            'rows' => [
                ['Tim AI Marketing (Raka-Cleo-Nara-Tara-Ari)', "{$aiReview} perlu review", "{$aiSent} paket lolos & terkirim ke NOT", $aiReview > 0 ? 'Buka Tim AI Marketing untuk putuskan review/revisi' : 'Siapkan brief ide/video berikutnya'],
                ['Agen Asisten Konten', "{$briefCounts['draf']} draf menunggu ACC", "{$briefCounts['tayang']} konten sudah tayang", $briefCounts['draf'] > 0 ? 'Review draf menunggu persetujuan agar tidak menumpuk' : 'Jaga ritme penjadwalan mingguan'],
                ['Agen QC dan Komplain', "{$qcOpen} komplain terbuka", "{$qcClosed} selesai (dominan: {$topQcCat})", $qcOpen > 0 ? 'Tuntaskan follow-up komplain terbuka sebelum naik jadi retur' : 'Pertahankan inspeksi paket sebelum pickup'],
                ['Agen Analisis Marketplace', $mktStatsCount > 0 ? 'Data tersedia' : 'Belum ada ekspor', "{$mktStatsCount} baris SKU Seller Center", $mktStatsCount === 0 ? 'Impor ekspor Seller Center TikTok/Shopee agar funnel terbaca' : 'Jalankan rekonsiliasi mingguan Seller Center vs CRM'],
            ],
        ];

        $decision = ($qcOpen > 0 || $aiReview > 0)
            ? "Selesaikan dulu {$qcOpen} komplain QC terbuka dan {$aiReview} hasil Tim AI Marketing yang menunggu keputusan sebelum membuat pekerjaan baru."
            : 'Seluruh antrean Agen AI SOP dan Tim AI Marketing dalam kondisi terkendali; fokuskan tim pada mengubah brief terjadwal menjadi konten tayang dan memperbarui data Seller Center.';

        $reply = "## Keputusan\n{$decision}\n\n"
            ."## Bukti\nStatus aktual seluruh modul AI internal JUNSO (observasi langsung dari database): Tim AI Marketing mencatat **{$aiSent} paket terkirim** ({$aiReview} menunggu review), Agen Asisten Konten memiliki **{$briefTotal} brief** ({$briefCounts['draf']} draf, {$briefCounts['tayang']} tayang), QC mencatat **{$qcOpen} komplain terbuka** (kategori tersering: {$topQcCat}), dan Agen Analisis Marketplace menyimpan **{$mktStatsCount} baris** data Seller Center.\n\n"
            ."## Prioritas\n"
            ."1. **Tindak lanjuti antrean tertahan** — PIC: PIC Konten & QC | Tenggat: hari ini | KPI: 0 komplain terbuka lewat 48 jam dan 0 brief draf menumpuk.\n"
            ."2. **Perbarui impor Seller Center mingguan** — PIC: Tim Marketplace | Tenggat: setiap Senin | KPI: 100% SKU aktif punya data impresi & klik untuk rekonsiliasi CRM.\n\n"
            ."## Keterbatasan\nRingkasan ini membaca status alur kerja di CRM dan tidak pernah memublikasikan konten atau mengubah data tanpa persetujuan manusia.";

        return [
            'reply' => $reply,
            'blocks' => $blocks,
            'suggestions' => [
                'Bandingkan seluruh platform (Website, TikTok, Shopee, Meta)',
                'Cek radar anomali operasional hari ini',
                'Buatkan paket bahan rapat mingguan dalam Word',
            ],
            'summary' => [
                'briefs' => $briefCounts,
                'qc_open' => $qcOpen,
                'qc_closed' => $qcClosed,
                'qc_top_category' => $topQcCat,
                'marketplace_stats_rows' => $mktStatsCount,
                'ai_marketing' => ['sent' => $aiSent, 'needs_review' => $aiReview, 'running' => $aiRunning],
            ],
        ];
    }

    // ---------------------------------------------------------------------
    // 5. Simulator Promo Bertingkat (Beli 2 Gratis 1 vs Beli 3 Gratis 2) — OWNER ONLY
    // ---------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    public function tieredPromoSimulation(
        User $user,
        ?string $skuQuery = null,
        float $otherVarCost = 10000.0,
        float $mediaPerOrder = 25000.0,
        int $baselineOrders = 100,
    ): array {
        if ($user->userRole() !== UserRole::Owner) {
            return [
                'blocked' => true,
                'reply' => 'Maaf, **Simulasi Promo Bertingkat (Beli 2 Gratis 1 vs Beli 3 Gratis 2)** memakai HPP dan kontribusi K1/K2 rupiah sehingga hanya tersedia untuk **Owner**.',
                'blocks' => [],
                'suggestions' => ['Bandingkan seluruh platform JUNSO', 'Analisis formula menang LIVE dan konten'],
                'summary' => ['blocked' => true, 'reason' => 'owner_only'],
            ];
        }

        $sku = $this->findSkuWithPrice($skuQuery);
        $unitPrice = $sku !== null ? (float) $sku->price : 100000.0;
        $unitHpp = $sku !== null && $sku->cost_price > 0 ? (float) $sku->cost_price : 40000.0;
        $skuLabel = $sku !== null ? "{$sku->name} ({$sku->sku})" : 'Asumsi SKU Standar Rp 100.000';
        $feePct = $this->actualFeePct();

        $res = $this->calc->compareTieredPromo(
            unitPrice: $unitPrice,
            unitHpp: $unitHpp,
            feePct: $feePct,
            otherVarCostPerOrder: $otherVarCost,
            mediaPerOrder: $mediaPerOrder,
            baselineOrders: $baselineOrders,
        );

        $tiers = $res['tiers'];
        $b2g1 = collect($tiers)->firstWhere('code', 'b2g1');
        $b3g2 = collect($tiers)->firstWhere('code', 'b3g2');

        $blocks = [
            [
                'type' => 'stats',
                'items' => [
                    ['label' => 'SKU Uji', 'value' => $sku?->sku ?? 'Standar', 'hint' => 'Harga '.$this->rp((int) $unitPrice).' · HPP '.$this->rp((int) $unitHpp)],
                    ['label' => 'K2 Beli 2 Gratis 1', 'value' => $this->rp((int) ($b2g1['k2'] ?? 0)).'/order', 'hint' => $this->rp((int) round((float) ($b2g1['k2_per_unit'] ?? 0))).'/unit stok'],
                    ['label' => 'K2 Beli 3 Gratis 2', 'value' => $this->rp((int) ($b3g2['k2'] ?? 0)).'/order', 'hint' => $this->rp((int) round((float) ($b3g2['k2_per_unit'] ?? 0))).'/unit stok'],
                    ['label' => 'Impas vs 100 Reguler', 'value' => ($b2g1['breakeven_orders_vs_baseline'] ?? '-').' / '.($b3g2['breakeven_orders_vs_baseline'] ?? '-'), 'hint' => 'Order promo (2+1 / 3+2)'],
                ],
            ],
            [
                'type' => 'bar',
                'title' => 'Perbandingan Kontribusi K2 per Unit Stok Keluar (Rp)',
                'unit' => 'rp',
                'items' => array_map(fn (array $t): array => [
                    'label' => $t['label'],
                    'value' => (int) round((float) ($t['k2_per_unit'] ?? 0)),
                    'color' => str_starts_with($t['code'], 'reg_') ? '#09103A' : '#C8102E',
                ], $tiers),
            ],
            [
                'type' => 'table',
                'title' => "Simulasi Ekonomi Promo Bertingkat — {$skuLabel}",
                'columns' => ['Skema Keranjang', 'Penerimaan', 'Unit', 'Diskon Efektif', 'K1', 'K2', 'K2 / Unit', 'Impas vs 100 Reg'],
                'rows' => array_map(fn (array $t): array => [
                    $t['label'],
                    $this->rp((int) $t['revenue']),
                    (string) $t['total_units'],
                    $t['effective_discount_pct'].'%',
                    $this->rp((int) $t['k1']),
                    $this->rp((int) $t['k2']),
                    $this->rp((int) round((float) ($t['k2_per_unit'] ?? 0))),
                    $t['breakeven_orders_vs_baseline'] !== null ? $t['breakeven_orders_vs_baseline'].' order' : 'Baseline',
                ], $tiers),
            ],
        ];

        $k2Unit21 = (float) ($b2g1['k2_per_unit'] ?? 0);
        $k2Unit32 = (float) ($b3g2['k2_per_unit'] ?? 0);
        $k2Ord21 = (float) ($b2g1['k2'] ?? 0);
        $k2Ord32 = (float) ($b3g2['k2'] ?? 0);

        $decision = ($k2Ord21 <= 0 && $k2Ord32 <= 0)
            ? 'Tahan kedua skema promo gratis barang karena K2 per order negatif pada asumsi biaya media dan potongan saat ini.'
            : 'Jangan luncurkan promo bertingkat otomatis pada seluruh trafik reguler; jika stok terbatas, Beli 2 Gratis 1 lebih hemat unit (K2/unit lebih tinggi), sedangkan jika kapasitas proses order yang terbatas, Beli 3 Gratis 2 menghasilkan K2 per order lebih besar.';

        $reply = "## Keputusan\n{$decision}\n\n"
            ."## Bukti (Simulasi)\nBerbasis **{$skuLabel}** (harga {$this->rp((int) $unitPrice)}, HPP {$this->rp((int) $unitHpp)}, fee {$feePct}%, biaya variabel lain {$this->rp((int) $otherVarCost)}/order, asumsi media {$this->rp((int) $mediaPerOrder)}/order):\n"
            ."- **Beli 2 Gratis 1** (diskon efektif 33,33%): K1 **{$this->rp((int) ($b2g1['k1'] ?? 0))}**, K2 **{$this->rp((int) $k2Ord21)}/order** ({$this->rp((int) round($k2Unit21))}/unit). Jika menggantikan {$baselineOrders} order reguler, butuh minimal **".($b2g1['breakeven_orders_vs_baseline'] ?? 'tidak dapat dihitung')." order promo** untuk impas.\n"
            ."- **Beli 3 Gratis 2** (diskon efektif 40%): K1 **{$this->rp((int) ($b3g2['k1'] ?? 0))}**, K2 **{$this->rp((int) $k2Ord32)}/order** ({$this->rp((int) round($k2Unit32))}/unit). Butuh minimal **".($b3g2['breakeven_orders_vs_baseline'] ?? 'tidak dapat dihitung')." order promo** untuk impas.\n\n"
            ."## Keterbatasan\nAngka di atas adalah **simulasi**, bukan jaminan elastisitas permintaan pasar. Periksa stok hadiah, kenaikan ongkir berat paket, dan risiko perpindahan pembeli reguler ke promo sebelum mengaktifkan kampanye.";

        return [
            'blocked' => false,
            'reply' => $reply,
            'blocks' => $blocks,
            'suggestions' => [
                'Simulasi target omzet bulan ini Rp 100 juta',
                'Cek radar anomali dan kebocoran margin',
                'Buatkan paket bahan rapat mingguan dalam Word',
            ],
            'summary' => $res,
        ];
    }

    // ---------------------------------------------------------------------
    // Helper internal
    // ---------------------------------------------------------------------

    private function requireBusinessRole(User $user): void
    {
        if ($user->userRole() === UserRole::Administrator) {
            throw new InvalidArgumentException('Hub bisnis ini khusus untuk Owner dan Karyawan. Administrator fokus pada kesehatan sistem, API, dan keamanan.');
        }
    }

    private function findSkuWithPrice(?string $query): ?MasterSku
    {
        $q = Str::lower(trim((string) $query));
        if ($q !== '') {
            $match = MasterSku::query()
                ->where('is_active', true)
                ->where('price', '>', 0)
                ->where(function ($b) use ($q): void {
                    $b->whereRaw('LOWER(sku) = ?', [$q])
                        ->orWhereRaw('LOWER(sku) LIKE ?', ['%'.$q.'%'])
                        ->orWhereRaw('LOWER(name) LIKE ?', ['%'.$q.'%']);
                })
                ->first();
            if ($match !== null) {
                return $match;
            }
        }

        return MasterSku::query()
            ->where('is_active', true)
            ->where('is_sellable', true)
            ->where('is_bundle', false)
            ->where('price', '>', 0)
            ->orderByDesc('price')
            ->first();
    }

    private function actualFeePct(): float
    {
        $since = now(self::TZ)->subDays(29)->startOfDay()->utc();
        $row = OmnichannelOrder::query()
            ->where('is_sample', false)
            ->whereIn('status_unified', ErpReportService::PAID_STATUSES)
            ->whereIn('fee_source', OmnichannelOrder::OFFICIAL_FEE_SOURCES)
            ->where('ordered_at', '>=', $since)
            ->where('gross_amount', '>', 0)
            ->where('platform_fee', '>', 0)
            ->selectRaw('SUM(gross_amount) as gross, SUM(platform_fee) as fee')
            ->first();
        $gross = (float) ($row->gross ?? 0);
        $fee = (float) ($row->fee ?? 0);

        return ($gross > 0 && $fee > 0) ? round(min(40.0, max(1.0, ($fee / $gross) * 100)), 1) : 10.0;
    }

    private function rp(int $amount): string
    {
        $sign = $amount < 0 ? '-' : '';

        return $sign.'Rp '.number_format(abs($amount), 0, ',', '.');
    }
}
