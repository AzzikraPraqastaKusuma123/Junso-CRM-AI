<?php

namespace App\Services\Assistant;

use App\Enums\ChannelCode;
use App\Enums\RfmSegment;
use App\Enums\TaskStatus;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\AffiliateSubmission;
use App\Models\AffiliateTrackingLink;
use App\Models\Channel;
use App\Models\ContentPost;
use App\Models\CrmCustomer;
use App\Models\DailyTask;
use App\Models\LiveSession;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\SyncLog;
use App\Models\SystemAlert;
use App\Models\TikTokAffiliateOrder;
use App\Models\User;
use App\Services\ErpReportService;
use App\Services\LiveContentHealthService;
use App\Services\SalesAnalyticsService;
use App\Services\TokenMonitorService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Kumpulan alat analisis teragregasi (Aggregate-First di PHP/SQL) untuk Asisten AI
 * dan Laporan Harian Otomatis.
 *
 * Keunggulan:
 *  - Semua angka dihitung 100% di database/PHP (nol halusinasi / salah hitung LLM).
 *  - Output JSON super ringkas (~250–450 token) sehingga menghemat 70–85% token AI.
 *  - Penegakan RBAC ketat: Owner = lengkap + rupiah, Karyawan = operasional 0 rupiah,
 *    Administrator = hanya kesehatan sistem/API/token.
 */
class AssistantAnalyticsToolkit
{
    public const TZ = 'Asia/Jakarta';

    public function __construct(
        private readonly SalesAnalyticsService $analytics,
        private readonly ErpReportService $erp,
        private readonly LiveContentHealthService $liveHealth,
        private readonly TokenMonitorService $tokens,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function businessSummary(User $user, string $period = '30d'): array
    {
        $this->requireBusinessRole($user);
        $isOwner = $user->userRole() === UserRole::Owner;
        [$start, $end, $label] = $this->resolveWindow($period);

        $data = $this->analytics->build($start, $end, $isOwner, $user->id, $isOwner);
        $s = $data['summary'];

        $out = [
            'periode' => $label,
            'rentang' => $data['range']['start'].' s/d '.$data['range']['end'],
            'total_pcs' => (int) $s['total_units'],
            'pertumbuhan_pcs_pct' => $s['units_growth'],
            'pesanan_lunas' => (int) $s['orders_count'],
            'pertumbuhan_order_pct' => $s['orders_growth'],
            'rata_rata_pcs_per_hari' => $s['avg_units_per_day'],
            'pcs_per_kanal' => $s['channel_units'],
            'pesanan_siap_kirim' => OmnichannelOrder::query()->whereIn('status_unified', [UnifiedOrderStatus::ReadyToShip->value, UnifiedOrderStatus::Processing->value])->count(),
            'pesanan_belum_bayar' => OmnichannelOrder::query()->where('status_unified', UnifiedOrderStatus::Unpaid->value)->count(),
            'top_produk' => collect($data['products'])->filter(fn (array $p) => $p['total_out'] > 0)->take(5)->map(fn (array $p): array => array_filter([
                'sku' => $p['sku'],
                'nama' => $p['name'],
                'pcs' => $p['total_out'],
                'stok' => $p['stock'],
                'habis_dlm_hari' => $p['days_left'],
                'omzet_rp' => $isOwner ? $p['revenue'] : null,
                'margin_pct' => $isOwner ? $p['margin_pct'] : null,
            ], fn ($v) => $v !== null))->values()->all(),
            'temuan_kunci' => collect($data['insights'])->take(4)->map(fn (array $i): string => $i['title'].': '.$i['detail'])->all(),
        ];

        if ($isOwner) {
            $erp = $this->erp->buildSummary($start, $end);
            $out['keuangan'] = [
                'omzet_bruto_rp' => (int) $erp['kpis']['gross_revenue'],
                'potongan_marketplace_rp' => (int) $erp['kpis']['platform_fees'],
                'net_payout_rp' => (int) $erp['kpis']['net_payout'],
                'hpp_dan_kemasan_rp' => (int) ($erp['kpis']['cogs_total'] + $erp['kpis']['packaging_total']),
                'biaya_operasional_iklan_rp' => (int) $erp['kpis']['expenses_total'],
                'laba_bersih_rp' => (int) $erp['kpis']['net_profit'],
                'margin_bersih_pct' => $erp['kpis']['net_margin_pct'],
                'sku_belum_ada_hpp' => (int) $erp['kpis']['missing_cogs_skus'],
                'per_kanal' => collect($erp['channelProfitability'])->map(fn (array $c): array => [
                    'kanal' => $c['channel_name'],
                    'order' => $c['orders_count'],
                    'omzet_rp' => $c['gross_revenue'],
                    'fee_rp' => $c['platform_fee'],
                    'net_payout_rp' => $c['net_payout'],
                    'laba_bersih_rp' => $c['net_profit'],
                ])->values()->all(),
            ];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function productStockHealth(User $user, string $period = '30d'): array
    {
        $this->requireBusinessRole($user);
        $isOwner = $user->userRole() === UserRole::Owner;
        [$start, $end, $label] = $this->resolveWindow($period);

        $data = $this->analytics->build($start, $end, $isOwner, $user->id, $isOwner);
        $products = collect($data['products']);

        $lowStock = MasterSku::query()
            ->with('bundleItems.component')
            ->where('is_active', true)
            ->get()
            ->filter(fn (MasterSku $s): bool => $s->isLowStock())
            ->sortBy(fn (MasterSku $s): int => $s->effectiveStock())
            ->take(10)
            ->map(fn (MasterSku $s): array => [
                'sku' => $s->sku,
                'nama' => $s->name,
                'stok' => $s->effectiveStock(),
                'batas_min' => (int) $s->safety_buffer,
                'jual' => (bool) $s->is_sellable,
            ])->values()->all();

        $runoutSoon = $products
            ->filter(fn (array $p): bool => ! $p['is_bundle'] && $p['days_left'] !== null && $p['days_left'] <= 21)
            ->sortBy('days_left')
            ->take(8)
            ->map(fn (array $p): array => [
                'sku' => $p['sku'],
                'nama' => $p['name'],
                'stok' => $p['stock'],
                'laju_per_hari' => $p['daily_rate'],
                'estimasi_habis_hari' => $p['days_left'],
            ])->values()->all();

        $slow = collect($data['slowMovers'])->take(6)->map(fn (array $p): array => [
            'sku' => $p['sku'],
            'nama' => $p['name'],
            'stok' => $p['stock'],
        ])->values()->all();

        return [
            'periode' => $label,
            'total_sku_aktif' => MasterSku::query()->where('is_active', true)->count(),
            'stok_di_bawah_minimum' => $lowStock,
            'estimasi_habis_21_hari' => $runoutSoon,
            'produk_lambat_belum_terjual' => $slow,
            'top_terlaris' => $products->filter(fn (array $p) => $p['total_out'] > 0)->take(8)->map(fn (array $p): array => array_filter([
                'sku' => $p['sku'],
                'nama' => $p['name'],
                'pcs' => $p['total_out'],
                'pertumbuhan_pct' => $p['growth'],
                'stok' => $p['stock'],
                'omzet_rp' => $isOwner ? $p['revenue'] : null,
                'laba_kotor_rp' => $isOwner ? $p['gross_profit'] : null,
            ], fn ($v) => $v !== null))->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function liveContentReport(User $user, string $period = '30d', ?string $platform = null): array
    {
        $this->requireBusinessRole($user);
        $isOwner = $user->userRole() === UserRole::Owner;
        [$start, $end, $label] = $this->resolveWindow($period);

        $liveQ = LiveSession::query()->where('started_at', '>=', $start)->where('started_at', '<', $end);
        $contentQ = ContentPost::query()->where('posted_at', '>=', $start)->where('posted_at', '<', $end);
        if ($platform !== null) {
            $platNorm = strtolower(trim($platform));
            if ($platNorm === 'meta') {
                $contentQ->whereIn('platform', ['instagram', 'facebook', 'threads']);
            } elseif (in_array($platNorm, ['tiktok', 'shopee'], true)) {
                $liveQ->where('platform', $platNorm);
                $contentQ->where('platform', $platNorm);
            } elseif (in_array($platNorm, ['instagram', 'facebook', 'threads'], true)) {
                $contentQ->where('platform', $platNorm);
            }
        }

        $lives = $liveQ->get();
        $officialLives = $lives->where('account_type', '!=', 'affiliate');
        $liveViews = fn (LiveSession $s): int => (int) ($s->views_total > 0 ? $s->views_total : $s->viewers_total);

        $byHour = $officialLives
            ->groupBy(fn (LiveSession $s): string => $s->started_at->copy()->timezone(self::TZ)->format('H').'.00 WIB')
            ->map(fn ($g, $slot) => [
                'jam' => $slot,
                'sesi' => $g->count(),
                'rata_views' => (int) round($g->avg($liveViews)),
                'order' => (int) $g->sum('orders_count'),
            ])->sortByDesc('rata_views')->take(3)->values()->all();

        $posts = $contentQ->get();
        $organic = ContentPost::query()->where('platform', 'tiktok')->where('from_tiktok_content', true);
        $organicInPeriod = $posts->where('from_tiktok_content', true);
        $shopVideos = $posts->where('platform', 'tiktok')->where('account_type', 'official')->where('from_tiktok_content', false);
        $shopeeVideos = $posts->where('platform', 'shopee');
        $igPosts = $posts->where('platform', 'instagram');
        $fbPosts = $posts->where('platform', 'facebook');
        $threadsPosts = $posts->where('platform', 'threads');

        $perPlatformSummary = $posts->groupBy(fn (ContentPost $p): string => strtolower((string) ($p->platform ?: 'tiktok')))
            ->map(function ($group, string $key): array {
                $views = (int) $group->sum('views');
                $likes = (int) $group->sum('likes');
                $comments = (int) $group->sum('comments');
                $shares = (int) $group->sum('shares');

                return [
                    'platform' => match ($key) {
                        'instagram' => 'Instagram (Meta)',
                        'facebook' => 'Facebook (Meta)',
                        'threads' => 'Threads (Meta)',
                        'shopee' => 'Shopee Video',
                        default => 'TikTok',
                    },
                    'jumlah_konten' => $group->count(),
                    'total_views' => $views,
                    'total_likes' => $likes,
                    'total_komentar' => $comments,
                    'total_share' => $shares,
                    'engagement_rate_pct' => $views > 0 ? round(($likes + $comments + $shares) / $views * 100, 1) : 0.0,
                    'total_order' => (int) $group->sum('orders_count'),
                ];
            })->values()->all();

        $topVideos = $posts->sortByDesc('views')->take(5)->map(fn (ContentPost $p): array => array_filter([
            'platform' => $p->platform,
            'jenis' => $p->from_tiktok_content ? 'organik' : ($p->account_type ?: 'official'),
            'judul' => Str::limit((string) $p->title, 65),
            'views' => (int) $p->views,
            'likes' => (int) $p->likes,
            'comments' => (int) $p->comments,
            'shares' => (int) $p->shares,
            'order' => (int) $p->orders_count,
            'gmv_rp' => $isOwner && $p->gmv > 0 ? (int) $p->gmv : null,
        ], fn ($v) => $v !== null))->values()->all();

        $totalLiveViews = (int) $officialLives->sum($liveViews);
        $totalLiveOrders = (int) $officialLives->sum('orders_count');
        $totalLiveImpressions = (int) $officialLives->sum('live_impressions');
        $watchRows = $officialLives->filter(fn (LiveSession $s): bool => (int) $s->avg_watch_seconds > 0);
        $enterRows = $officialLives->filter(fn (LiveSession $s): bool => (float) $s->enter_room_rate_pct > 0);
        $ctrRows = $officialLives->filter(fn (LiveSession $s): bool => (float) $s->ctr_pct > 0);
        $ctorRows = $officialLives->filter(fn (LiveSession $s): bool => (float) $s->click_to_order_pct > 0 || (float) $s->ctor_sku_pct > 0);

        $livePerPlatform = $officialLives->groupBy(fn (LiveSession $s): string => $s->platform === 'shopee' ? 'shopee' : 'tiktok')
            ->map(function ($g, string $plat) use ($liveViews, $isOwner): array {
                $v = (int) $g->sum($liveViews);
                $gmv = (int) $g->sum('gmv');
                $min = (int) $g->sum(fn (LiveSession $s): int => $s->durationMinutes());

                return array_filter([
                    'platform' => $plat === 'shopee' ? 'Shopee LIVE' : 'TikTok LIVE',
                    'sesi' => $g->count(),
                    'total_views' => $v,
                    'total_impressions' => (int) $g->sum('live_impressions'),
                    'total_atc' => (int) $g->sum('add_to_cart_count'),
                    'total_klik_produk' => (int) $g->sum('product_clicks'),
                    'total_order' => (int) $g->sum('orders_count'),
                    'gmv_rp' => $isOwner ? $gmv : null,
                    'watch_gpm_rp' => $isOwner && $v > 0 && $gmv > 0 ? (int) round($gmv / ($v / 1000)) : null,
                    'gmv_per_jam_rp' => $isOwner && $min > 0 && $gmv > 0 ? (int) round($gmv / ($min / 60)) : null,
                ], fn ($val) => $val !== null);
            })->values()->all();

        $out = [
            'periode' => $label,
            'platform' => $platform ?? 'semua',
            'live_resmi' => array_filter([
                'total_sesi' => $officialLives->count(),
                'sedang_live' => $officialLives->where('is_live', true)->count(),
                'total_menit' => (int) $officialLives->sum(fn (LiveSession $s): int => $s->durationMinutes()),
                'total_impressions' => $totalLiveImpressions,
                'total_views' => $totalLiveViews,
                'rata_views_per_sesi' => $officialLives->count() > 0 ? (int) round($totalLiveViews / $officialLives->count()) : 0,
                'rata_enter_room_rate_pct' => $enterRows->isNotEmpty() ? round((float) $enterRows->avg('enter_room_rate_pct'), 2) : null,
                'rata_durasi_tonton_detik' => $watchRows->isNotEmpty() ? (int) round((float) $watchRows->avg('avg_watch_seconds')) : null,
                'puncak_penonton_tertinggi' => (int) $officialLives->max('peak_viewers'),
                'engaged_viewers' => (int) $officialLives->sum('engaged_viewers'),
                'total_likes' => (int) $officialLives->sum('likes_count'),
                'total_komentar' => (int) $officialLives->sum('comments_count'),
                'total_klik_produk' => (int) $officialLives->sum('product_clicks'),
                'total_atc' => (int) $officialLives->sum('add_to_cart_count'),
                'rata_ctr_pct' => $ctrRows->isNotEmpty() ? round((float) $ctrRows->avg('ctr_pct'), 2) : null,
                'rata_ctor_pct' => $ctorRows->isNotEmpty() ? round((float) $ctorRows->avg(fn (LiveSession $s): float => max((float) $s->click_to_order_pct, (float) $s->ctor_sku_pct)), 2) : null,
                'total_order' => $totalLiveOrders,
                'order_per_1000_views' => $totalLiveViews > 0 ? round($totalLiveOrders / $totalLiveViews * 1000, 2) : null,
                'gmv_rp' => $isOwner ? (int) $officialLives->sum('gmv') : null,
                'watch_gpm_rp' => $isOwner && $totalLiveViews > 0 && (int) $officialLives->sum('gmv') > 0 ? (int) round((int) $officialLives->sum('gmv') / ($totalLiveViews / 1000)) : null,
                'per_platform' => $livePerPlatform,
                'jam_terbaik' => $byHour,
            ], fn ($v) => $v !== null),
            'konten' => [
                'total_video_periode' => $posts->count(),
                'total_views_periode' => (int) $posts->sum('views'),
                'tiktok_organik_periode' => $organicInPeriod->count(),
                'tiktok_organik_total_sepanjang_waktu' => $organic->count(),
                'tiktok_organik_total_views_sepanjang_waktu' => (int) (clone $organic)->sum('views'),
                'tiktok_shop_video_periode' => $shopVideos->count(),
                'shopee_video_periode' => $shopeeVideos->count(),
                'instagram_meta_periode' => $igPosts->count(),
                'facebook_meta_periode' => $fbPosts->count(),
                'threads_meta_periode' => $threadsPosts->count(),
                'per_platform' => $perPlatformSummary,
                'top_5_video' => $topVideos,
            ],
        ];

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function affiliateReport(User $user): array
    {
        $this->requireBusinessRole($user);
        $isOwner = $user->userRole() === UserRole::Owner;

        $creators = Schema::hasTable('affiliate_submissions')
            ? AffiliateSubmission::query()->orderByDesc('tiktok_followers')->get()
            : collect();

        $links = Schema::hasTable('affiliate_tracking_links')
            ? AffiliateTrackingLink::query()->orderByDesc('clicks_total')->get()
            : collect();

        $orders = Schema::hasTable('tiktok_affiliate_orders')
            ? TikTokAffiliateOrder::query()->get()->reject(fn (TikTokAffiliateOrder $o): bool => $o->isCancelled())->values()
            : collect();

        $out = [
            'total_kreator' => $creators->count(),
            'kreator_aktif' => $creators->where('status', 'aktif')->count(),
            'kreator_terverifikasi' => $creators->where('tiktok_verify_status', 'verified')->count(),
            'daftar_kreator' => $creators->take(10)->map(fn (AffiliateSubmission $s): array => array_filter([
                'nama' => $s->full_name,
                'tiktok' => $s->tiktok_username,
                'status' => $s->status,
                'verifikasi' => $s->tiktok_verify_status,
                'followers' => $s->tiktok_followers,
                'avg_video_views' => $s->tiktok_avg_video_views,
                'creator_gmv_rp' => $isOwner ? $s->tiktok_creator_gmv : null,
            ], fn ($v) => $v !== null))->values()->all(),
            'tracking_links' => [
                'jumlah_link' => $links->count(),
                'total_klik' => (int) $links->sum('clicks_total'),
                'klik_unik' => (int) $links->sum('unique_clicks'),
                'top_link' => $links->take(5)->map(fn (AffiliateTrackingLink $l): array => [
                    'kode' => $l->code,
                    'judul' => $l->title,
                    'kreator' => $l->creator_username,
                    'klik' => (int) $l->clicks_total,
                    'unik' => (int) $l->unique_clicks,
                ])->values()->all(),
            ],
            'pesanan_affiliate' => array_filter([
                'total_order' => $orders->count(),
                'total_qty' => (int) $orders->sum('quantity'),
                'gmv_rp' => $isOwner ? (int) $orders->sum('gross_amount') : null,
                'komisi_rp' => $isOwner ? (int) $orders->sum(fn (TikTokAffiliateOrder $o) => (int) ($o->actual_commission > 0 ? $o->actual_commission : $o->estimated_commission)) : null,
            ], fn ($v) => $v !== null),
        ];

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function customerRfmReport(User $user): array
    {
        $this->requireBusinessRole($user);
        $isOwner = $user->userRole() === UserRole::Owner;

        $segments = CrmCustomer::query()
            ->selectRaw('rfm_segment, count(*) as total')
            ->groupBy('rfm_segment')
            ->pluck('total', 'rfm_segment')
            ->map(fn ($v) => (int) $v)
            ->all();

        $atRisk = CrmCustomer::query()
            ->whereIn('rfm_segment', [RfmSegment::AtRisk->value, RfmSegment::Hibernating->value])
            ->orderByDesc('orders_count')
            ->limit(5)
            ->get(['name', 'rfm_segment', 'orders_count', 'last_order_at', 'total_spent', 'skin_type'])
            ->map(fn (CrmCustomer $c): array => array_filter([
                'nama' => $c->name,
                'segmen' => $c->rfm_segment->label(),
                'order' => (int) $c->orders_count,
                'order_terakhir' => $c->last_order_at?->timezone(self::TZ)->toDateString(),
                'tipe_kulit' => $c->skin_type,
                'total_belanja_rp' => $isOwner ? (int) $c->total_spent : null,
            ], fn ($v) => $v !== null))->all();

        return [
            'total_pelanggan' => CrmCustomer::query()->count(),
            'member_skin_club_aktif' => CrmCustomer::query()->where('membership_status', 'active')->count(),
            'repeat_buyer' => CrmCustomer::query()->where('orders_count', '>=', 2)->count(),
            'per_segmen_rfm' => $segments,
            'pelanggan_perlu_winback' => $atRisk,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function systemApiStatus(User $user): array
    {
        $isAdmin = $user->userRole() === UserRole::Administrator;
        $since24h = now()->subDay();

        $openAlerts = Schema::hasTable('system_alerts')
            ? SystemAlert::query()->open()->latest('last_occurred_at')->limit(6)->get()
                ->map(fn (SystemAlert $a): array => [
                    'severity' => $a->severity,
                    'code' => $a->code,
                    'title' => $a->title,
                    'occurrences' => $a->occurrences,
                ])->all()
            : [];

        $out = [
            'koneksi_konten_live_toko' => array_map(fn (array $c): array => [
                'nama' => $c['label'],
                'status' => $c['status'],
                'detail' => $c['detail'],
            ], $this->liveHealth->snapshot($isAdmin)),
            'alert_aktif_count' => count($openAlerts),
            'alert_aktif' => $openAlerts,
            'sinkron_24_jam' => [
                'berhasil' => SyncLog::query()->where('status', 'success')->where('created_at', '>=', $since24h)->count(),
                'gagal' => SyncLog::query()->where('status', 'failed')->where('created_at', '>=', $since24h)->count(),
            ],
        ];

        if ($isAdmin) {
            $out['anggaran_token_ai'] = $this->tokens->budgetStatus();
            $out['token_marketplace'] = Channel::query()
                ->whereIn('code', [ChannelCode::TikTok->value, ChannelCode::Shopee->value])
                ->get(['name', 'token_expires_at'])
                ->map(fn (Channel $c): array => [
                    'toko' => $c->name,
                    'berlaku_sampai' => $c->token_expires_at?->timezone(self::TZ)->format('d M Y H:i').' WIB',
                ])->all();
        }

        return $out;
    }

    /**
     * Ringkasan tugas NOT harian untuk peran saat ini.
     *
     * @return array<string, mixed>
     */
    public function tasksSnapshot(User $user): array
    {
        $this->requireBusinessRole($user);
        $q = DailyTask::query()->visibleTo($user);
        if ($user->userRole() === UserRole::Karyawan) {
            $q->where(fn ($w) => $w->where('assigned_to', $user->id)->orWhere('created_by', $user->id));
        }

        return [
            'pending' => (clone $q)->where('status', TaskStatus::Pending->value)->count(),
            'sedang_jalan' => (clone $q)->where('status', TaskStatus::InProgress->value)->count(),
            'menunggu_acc' => (clone $q)->where('status', TaskStatus::Submitted->value)->count(),
            'revisi' => (clone $q)->where('status', TaskStatus::Revision->value)->count(),
        ];
    }

    private function requireBusinessRole(User $user): void
    {
        if ($user->userRole() === UserRole::Administrator) {
            throw new InvalidArgumentException('Administrator hanya dapat mengakses data sistem, koneksi API, log sinkron, dan audit keamanan.');
        }
    }

    /**
     * @return array{0: Carbon, 1: Carbon, 2: string}
     */
    public function resolveWindow(string $period): array
    {
        $p = strtolower(trim($period));
        $today = now(self::TZ)->startOfDay();
        $tomorrow = $today->copy()->addDay();

        return match ($p) {
            'today', 'hari_ini', '1d' => [$today->copy()->utc(), $tomorrow->copy()->utc(), 'Hari ini'],
            'yesterday', 'kemarin' => [$today->copy()->subDay()->utc(), $today->copy()->utc(), 'Kemarin'],
            '7d', '7_hari' => [$today->copy()->subDays(6)->utc(), $tomorrow->copy()->utc(), '7 hari terakhir'],
            'this_month', 'bulan_ini' => [$today->copy()->startOfMonth()->utc(), $tomorrow->copy()->utc(), 'Bulan ini'],
            '90d', '90_hari' => [$today->copy()->subDays(89)->utc(), $tomorrow->copy()->utc(), '90 hari terakhir'],
            'all', 'semua', 'sepanjang_waktu' => [
                ($first = OmnichannelOrder::query()->whereIn('status_unified', ErpReportService::PAID_STATUSES)->min('ordered_at'))
                    ? Carbon::parse($first)->timezone(self::TZ)->startOfDay()->utc()
                    : $today->copy()->subDays(364)->utc(),
                $tomorrow->copy()->utc(),
                'Sepanjang waktu',
            ],
            default => [$today->copy()->subDays(29)->utc(), $tomorrow->copy()->utc(), '30 hari terakhir'],
        };
    }
}
