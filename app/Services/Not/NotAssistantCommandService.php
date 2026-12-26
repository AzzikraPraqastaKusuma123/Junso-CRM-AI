<?php

namespace App\Services\Not;

use App\Enums\ChannelCode;
use App\Enums\TaskStatus;
use App\Enums\UnifiedOrderStatus;
use App\Models\ChannelListing;
use App\Models\ContentPost;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\LiveSession;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\User;
use App\Services\Assistant\GeminiAssistant;
use App\Services\Assistant\JunsoMarketingBrain;
use App\Services\ErpReportService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Perintah cepat interaktif di ruang "Asisten Junso" (Web & Android NOT):
 * /cekstok [kata], /ringkasan, /restock, /paket, /bantuan.
 *
 * Seluruh data diambil langsung dari database riil tanpa angka omzet/HPP
 * karena ruang Asisten Junso beranggotakan Owner, Admin, dan Karyawan.
 */
class NotAssistantCommandService
{
    public const TZ = 'Asia/Jakarta';

    public function __construct(private readonly NotGroupService $groups) {}

    /**
     * Proses perintah slash di ruang Asisten Junso dan langsung balas di ruang yang sama.
     */
    public function handleIfCommand(DailyTask $room, User $actor, string $rawMessage): ?DailyTaskMessage
    {
        if ($this->groups->specialKey($room) !== NotGroupService::DAILY) {
            return null;
        }

        $text = trim($rawMessage);
        if (! str_starts_with($text, '/')) {
            return null;
        }

        $parts = preg_split('/\s+/', $text, 2) ?: [];
        $cmd = strtolower((string) ($parts[0] ?? ''));
        $arg = trim((string) ($parts[1] ?? ''));

        $reply = match ($cmd) {
            '/cekstok', '/stok' => $this->replyStock($arg),
            '/ringkasan', '/status' => $this->replySummary(),
            '/restock', '/stokkritis' => $this->replyRestock(),
            '/paket', '/antrean' => $this->replyPackages(),
            '/konten', '/analisiskonten' => $this->replyContentAnalysis(),
            '/live', '/analisislive' => $this->replyLiveAnalysis(),
            '/bantuan', '/help' => $this->replyHelp(),
            default => null,
        };

        if ($reply === null) {
            return null;
        }

        return $this->groups->post($room, $reply);
    }

    /**
     * Kirim langsung kartu notifikasi bot (tanpa bubble pesan pengguna) untuk tombol cepat saluran bot.
     */
    public function postBotReport(DailyTask $room, string $topic): ?DailyTaskMessage
    {
        if (! $this->groups->isNotificationOnlyRoom($room)) {
            return null;
        }

        $reply = match ($topic) {
            'content' => $this->replyContentAnalysis(),
            'live' => $this->replyLiveAnalysis(),
            'summary' => $this->replySummary(),
            'restock' => $this->replyRestock(),
            'packages' => $this->replyPackages(),
            default => null,
        };

        if ($reply === null) {
            return null;
        }

        return $this->groups->post($room, $reply);
    }

    private function replyStock(string $query): string
    {
        if (! Schema::hasTable('master_skus')) {
            return 'Data stok gudang belum tersedia.';
        }

        $skus = MasterSku::query()
            ->where('is_active', true)
            ->when($query !== '', function ($q) use ($query): void {
                $q->where(function ($sub) use ($query): void {
                    $sub->where('name', 'like', "%{$query}%")
                        ->orWhere('sku', 'like', "%{$query}%")
                        ->orWhere('accurate_code', 'like', "%{$query}%");
                });
            })
            ->orderByRaw('CASE WHEN is_sellable = 1 THEN 0 ELSE 1 END')
            ->orderBy('stock_on_hand')
            ->limit(8)
            ->get();

        if ($skus->isEmpty()) {
            return $query !== ''
                ? "Stok tidak ditemukan untuk kata kunci \"{$query}\". Coba ketik `/cekstok` tanpa kata kunci untuk melihat daftar utama."
                : 'Belum ada SKU aktif di gudang CRM.';
        }

        $listingsBySku = Schema::hasTable('channel_listings')
            ? ChannelListing::query()
                ->with('channel:id,code,name')
                ->whereIn('master_sku_id', $skus->pluck('id'))
                ->get()
                ->groupBy('master_sku_id')
            : collect();

        $lines = [
            $query !== ''
                ? "Cek Stok · Pencarian \"{$query}\" (".now(self::TZ)->format('H.i').' WIB)'
                : 'Cek Stok Produk Utama ('.now(self::TZ)->format('H.i').' WIB)',
            '',
        ];

        foreach ($skus as $sku) {
            $stock = $sku->effectiveStock();
            $flag = $stock <= 0 ? ' [HABIS]' : ($sku->safety_buffer > 0 && $stock <= $sku->safety_buffer ? ' [MENIPIS]' : '');
            $channels = [];
            foreach ($listingsBySku->get($sku->id, collect()) as $l) {
                $code = $l->channel?->code;
                $short = match ($code) {
                    ChannelCode::WebJunso => 'Web',
                    ChannelCode::TikTok => 'TikTok',
                    ChannelCode::Shopee => 'Shopee',
                    default => $l->channel?->name ?? 'Toko',
                };
                $channels[] = "{$short}: ".number_format((int) ($l->last_synced_stock ?? 0), 0, ',', '.');
            }
            $chSuffix = $channels !== [] ? ' | '.implode(', ', $channels) : '';
            $lines[] = "• {$sku->name} ({$sku->sku}){$flag} — Gudang: ".number_format($stock, 0, ',', '.')." pcs{$chSuffix}";
        }

        $lines[] = '';
        $lines[] = 'Ketik `/cekstok nama_produk` untuk cari SKU tertentu atau `/restock` untuk daftar stok kritis.';

        return implode("\n", $lines);
    }

    private function replySummary(): string
    {
        $nowWib = CarbonImmutable::now(self::TZ);
        [$from, $to] = [$nowWib->startOfDay()->utc(), $nowWib->utc()];

        $paidToday = OmnichannelOrder::query()
            ->whereIn('status_unified', ErpReportService::PAID_STATUSES)
            ->where('is_sample', false)
            ->whereBetween('ordered_at', [$from, $to]);
        $todayIds = (clone $paidToday)->pluck('id');
        $todayUnits = $todayIds->isEmpty()
            ? 0
            : (int) DB::table('omnichannel_order_items')->whereIn('omnichannel_order_id', $todayIds)->sum('qty');

        $readyCount = OmnichannelOrder::query()
            ->where('status_unified', UnifiedOrderStatus::ReadyToShip->value)
            ->count();

        $stuckCount = OmnichannelOrder::query()
            ->where('status_unified', UnifiedOrderStatus::Shipped->value)
            ->whereRaw('COALESCE(shipped_at, ordered_at) <= ?', [now()->subDays(3)])
            ->count();

        $lowSkus = MasterSku::query()
            ->where('is_active', true)
            ->where('is_sellable', true)
            ->get()
            ->filter(fn (MasterSku $s): bool => $s->effectiveStock() <= max(5, (int) $s->safety_buffer));
        $outCount = $lowSkus->filter(fn (MasterSku $s): bool => $s->effectiveStock() <= 0)->count();

        $liveCount = Schema::hasTable('live_sessions')
            ? LiveSession::query()->whereBetween('started_at', [$from, $to])->count()
            : 0;
        $liveNow = Schema::hasTable('live_sessions')
            ? LiveSession::query()->where('is_live', true)->where('started_at', '>=', now()->subHours(12))->count()
            : 0;

        $activeTasks = DailyTask::query()
            ->where('room_kind', DailyTask::KIND_TASK)
            ->whereIn('status', [TaskStatus::Pending->value, TaskStatus::InProgress->value, TaskStatus::Submitted->value])
            ->count();

        $lines = [
            'Ringkasan Operasional Hari Ini · '.$nowWib->locale('id')->translatedFormat('l, j F Y').' ('.$nowWib->format('H.i').' WIB)',
            '',
            '1. Pesanan lunas hari ini: '.$todayIds->count().' pesanan ('.number_format($todayUnits, 0, ',', '.').' pcs).',
            '2. Antrean packing siap kirim: '.$readyCount.' paket.',
            '3. Paket macet (> 3 hari dikirim): '.$stuckCount.' paket.',
            '4. Stok jual kritis: '.$outCount.' habis, '.max(0, $lowSkus->count() - $outCount).' hampir habis.',
            '5. Sesi LIVE hari ini: '.$liveCount.' sesi'.($liveNow > 0 ? " ({$liveNow} sedang berlangsung)." : '.'),
            '6. Tugas NOT aktif: '.$activeTasks.' tugas.',
            '',
            'Catatan: angka omzet tidak ditampilkan di grup bersama. Owner dapat melihat omzet lengkap di Beranda.',
        ];

        return implode("\n", $lines);
    }

    private function replyRestock(): string
    {
        $skus = MasterSku::query()
            ->where('is_active', true)
            ->get()
            ->filter(function (MasterSku $s): bool {
                $threshold = $s->safety_buffer > 0 ? (int) $s->safety_buffer : ($s->is_sellable ? 5 : 0);

                return $threshold > 0 && $s->effectiveStock() <= $threshold;
            })
            ->sortBy(fn (MasterSku $s): int => $s->effectiveStock())
            ->take(10)
            ->values();

        if ($skus->isEmpty()) {
            return 'Semua stok produk aktif berada di atas batas aman. Tidak ada SKU yang perlu restock mendesak.';
        }

        $lines = [
            'Daftar Stok Kritis dan Habis ('.now(self::TZ)->format('H.i').' WIB)',
            '',
        ];

        foreach ($skus as $s) {
            $stock = $s->effectiveStock();
            $min = $s->safety_buffer > 0 ? (int) $s->safety_buffer : 5;
            $status = $stock <= 0 ? 'HABIS' : 'MENIPIS';
            $lines[] = "• [{$status}] {$s->name} ({$s->sku}) — Sisa {$stock} pcs (batas min. {$min} pcs)";
        }

        $lines[] = '';
        $lines[] = 'Buka menu Gudang (/warehouse) untuk membuat Purchase Order atau koreksi stok masuk.';

        return implode("\n", $lines);
    }

    private function replyPackages(): string
    {
        $ready = OmnichannelOrder::query()
            ->with('channel:id,name')
            ->where('status_unified', UnifiedOrderStatus::ReadyToShip->value)
            ->orderBy('ordered_at')
            ->limit(8)
            ->get();

        $stuck = OmnichannelOrder::query()
            ->with('channel:id,name')
            ->where('status_unified', UnifiedOrderStatus::Shipped->value)
            ->whereRaw('COALESCE(shipped_at, ordered_at) <= ?', [now()->subDays(3)])
            ->orderBy('ordered_at')
            ->limit(5)
            ->get();

        $lines = [
            'Antrean Paket dan Pengiriman ('.now(self::TZ)->format('H.i').' WIB)',
            '',
            'Siap Dikemas: '.$ready->count().' paket ditampilkan',
        ];

        if ($ready->isEmpty()) {
            $lines[] = '• Tidak ada paket menunggu dikemas saat ini.';
        } else {
            foreach ($ready as $o) {
                $ch = $o->channel?->name ?? 'Toko';
                $city = $o->shipping_city ? " · {$o->shipping_city}" : '';
                $lines[] = "• #{$o->order_number} ({$ch}) — {$o->buyer_name}{$city}";
            }
        }

        if ($stuck->isNotEmpty()) {
            $lines[] = '';
            $lines[] = 'Paket Macet > 3 Hari (Perlu Cek Kurir):';
            foreach ($stuck as $o) {
                $ref = $o->shipped_at ?? $o->ordered_at;
                $days = max(3, (int) ($ref?->diffInDays(now()) ?? 3));
                $resi = $o->airwaybill_number ? " · Resi {$o->airwaybill_number}" : '';
                $lines[] = "• #{$o->order_number} ({$days} hari){$resi}";
            }
        }

        $lines[] = '';
        $lines[] = 'Buka menu Pesanan Masuk (/orders) untuk Proses Kirim Massal dan Cetak Label.';

        return implode("\n", $lines);
    }

    private function replyContentAnalysis(): string
    {
        $snap = app(NotReportService::class)->assistantContentLiveSnapshot();
        $c = $snap['content'];
        $nowWib = CarbonImmutable::now(self::TZ);

        $lines = [
            'Analisis Konten JUNSO · 7 dan 30 Hari Terakhir ('.$nowWib->format('H.i').' WIB)',
            '',
            '1. Produksi dan jangkauan: '.$c['posts_7d'].' konten di 7 hari terakhir ('.number_format((int) $c['total_views_7d'], 0, ',', '.').' view) · '.$c['posts_30d'].' konten di 30 hari (rata-rata '.number_format((int) $c['avg_views_30d'], 0, ',', '.').' view/video).',
            '2. Interaksi 7 hari: '.number_format((int) $c['total_likes_7d'], 0, ',', '.').' like · '.number_format((int) $c['total_comments_7d'], 0, ',', '.').' komentar · '.number_format((int) $c['total_shares_7d'], 0, ',', '.').' share (ER 30 hari: '.number_format((float) $c['engagement_rate_pct'], 1, ',', '.').'%).',
            '3. Konversi konten 7 hari: '.number_format((int) $c['orders_7d'], 0, ',', '.').' pesanan ('.number_format((int) $c['units_7d'], 0, ',', '.').' pcs)'
                .((int) ($c['clicks_7d'] ?? 0) > 0 ? ' · '.number_format((int) $c['clicks_7d'], 0, ',', '.').' klik produk' : '')
                .(! empty($c['avg_ctr_pct']) ? ' (CTR '.number_format((float) $c['avg_ctr_pct'], 1, ',', '.').'%)' : '')
                .'.'
                .($c['best_pillar'] ? " Pilar terkuat: {$c['best_pillar']}." : ''),
        ];

        $platforms = (array) ($c['platform_breakdown'] ?? []);
        if ($platforms !== []) {
            $platParts = array_map(
                fn (array $p): string => $p['platform'].' '.$p['posts'].' konten ('.number_format((int) $p['views'], 0, ',', '.').' view, ER '.number_format((float) $p['er_pct'], 1, ',', '.').'%'
                    .((int) ($p['orders'] ?? 0) > 0 ? ', '.number_format((int) $p['orders'], 0, ',', '.').' order' : '').')',
                array_slice($platforms, 0, 5),
            );
            $lines[] = '4. Rincian per platform (30 hari): '.implode(' · ', $platParts).'.';
        }

        if (! empty($c['top_post'])) {
            $top = $c['top_post'];
            $num = $platforms !== [] ? 5 : 4;
            $statusBadge = ! empty($top['status_label']) ? " [{$top['status_label']}]" : '';
            $lines[] = "{$num}. Konten performa tertinggi: \"".$top['title'].'" ('.$top['platform']."){$statusBadge} — ".number_format((int) $top['views'], 0, ',', '.').' view, ER '.number_format((float) $top['er_pct'], 1, ',', '.').'%'
                .((int) ($top['orders'] ?? 0) > 0 ? ', '.number_format((int) $top['orders'], 0, ',', '.').' pesanan' : '')
                .(! empty($top['url']) ? ' '.$top['url'] : '');
        }

        if ((int) ($c['ramai_sepi_count'] ?? 0) > 0) {
            $lines[] = 'Perhatian Funnel: ditemukan '.(int) $c['ramai_sepi_count'].' konten di TikTok/Shopee yang jangkauannya di atas rata-rata tetapi belum menghasilkan pesanan — perlu perkuat jembatan ke keranjang produk.';
        }

        if (! empty($c['recent_posts'])) {
            $lines[] = '';
            $lines[] = 'Konten Terbaru:';
            foreach ($c['recent_posts'] as $p) {
                $st = ! empty($p['status_label']) ? " · {$p['status_label']}" : '';
                $lines[] = '• "'.$p['title'].'" ('.$p['platform'].' · '.$p['pillar'].$st.') — '.number_format((int) $p['views'], 0, ',', '.').' view, '.number_format((int) $p['likes'], 0, ',', '.').' like, ER '.number_format((float) $p['er_pct'], 1, ',', '.').'%';
            }
        }

        $lines[] = '';
        $lines[] = 'Analisis Konten: '.$c['analysis_note'];

        $aiAction = $this->humanMarketingAction('not_content_analysis', 'konten', $c);
        $lines[] = 'Saran Aksi: '.($aiAction ?? $this->fallbackContentAction($c));

        return implode("\n", $lines);
    }

    private function replyLiveAnalysis(): string
    {
        $snap = app(NotReportService::class)->assistantContentLiveSnapshot();
        $l = $snap['live'];
        $liveNow = $snap['live_now'];
        $nowWib = CarbonImmutable::now(self::TZ);

        $lines = [
            'Analisis LIVE JUNSO · Status dan Performa 30 Hari ('.$nowWib->format('H.i').' WIB)',
            '',
        ];

        if ($liveNow !== []) {
            foreach ($liveNow as $active) {
                $lines[] = 'SEDANG LIVE · '.$active['platform'].' — Host '.$active['host_name'].($active['title'] ? ' ("'.Str::limit((string) $active['title'], 80).'")' : '').' · '.number_format((int) $active['current_viewers'], 0, ',', '.').' penonton aktif, '.number_format((int) $active['orders_count'], 0, ',', '.').' pesanan'.(! empty($active['live_url']) ? ' '.$active['live_url'] : '');
            }
            $lines[] = '';
        }

        $platMix = [];
        if ((int) ($l['tiktok_sessions_30d'] ?? 0) > 0) {
            $platMix[] = 'TikTok '.(int) $l['tiktok_sessions_30d'].' sesi';
        }
        if ((int) ($l['shopee_sessions_30d'] ?? 0) > 0) {
            $platMix[] = 'Shopee '.(int) $l['shopee_sessions_30d'].' sesi';
        }
        $platText = $platMix !== [] ? ' ('.implode(', ', $platMix).')' : '';

        $lines[] = '1. Volume LIVE: '.$l['sessions_7d'].' sesi di 7 hari terakhir ('.number_format((int) $l['total_views_7d'], 0, ',', '.').' view) · '.$l['sessions_30d'].' sesi di 30 hari'.$platText.' (rata-rata '.number_format((int) $l['avg_views_30d'], 0, ',', '.').' view/sesi, puncak tertinggi '.number_format((int) $l['peak_max_30d'], 0, ',', '.').').';

        $funnelBits = [];
        if (! empty($l['avg_enter_room_rate_pct'])) {
            $funnelBits[] = 'Enter Rate '.number_format((float) $l['avg_enter_room_rate_pct'], 1, ',', '.').'%';
        }
        if (! empty($l['avg_watch_seconds'])) {
            $sec = (int) $l['avg_watch_seconds'];
            $funnelBits[] = 'Rata-rata tonton '.($sec >= 60 ? intdiv($sec, 60).' mnt '.($sec % 60).' dtk' : $sec.' dtk');
        }
        if (! empty($l['avg_ctr_pct'])) {
            $funnelBits[] = 'CTR produk '.number_format((float) $l['avg_ctr_pct'], 1, ',', '.').'%';
        }
        if ((int) ($l['total_atc_7d'] ?? 0) > 0) {
            $funnelBits[] = 'ATC 7 hari '.number_format((int) $l['total_atc_7d'], 0, ',', '.');
        }
        if (! empty($l['avg_ctor_pct'])) {
            $funnelBits[] = 'CTOR '.number_format((float) $l['avg_ctor_pct'], 1, ',', '.').'%';
        }
        if ($funnelBits !== []) {
            $lines[] = 'Data LIVE: '.implode(' · ', $funnelBits);
        }

        $lines[] = '2. Konversi LIVE 7 hari: '.number_format((int) $l['orders_7d'], 0, ',', '.').' pesanan ('.number_format((int) $l['units_7d'], 0, ',', '.').' pcs).'
            .($l['orders_per_1000'] !== null ? ' Rasio 30 hari: '.number_format((float) $l['orders_per_1000'], 1, ',', '.').' order per 1.000 view.' : '');
        if ($l['best_host'] || $l['best_hour']) {
            $lines[] = '3. Pola terkuat 30 hari: '
                .($l['best_host'] ? "Host {$l['best_host']}" : '')
                .($l['best_host'] && $l['best_hour'] ? ' · ' : '')
                .($l['best_hour'] ? "Jam ramai {$l['best_hour']}" : '').'.';
        }
        if (! empty($l['latest_session'])) {
            $lat = $l['latest_session'];
            $latFunnel = [];
            if ((int) ($lat['avg_watch_seconds'] ?? 0) > 0) {
                $latFunnel[] = 'tonton '.(int) $lat['avg_watch_seconds'].' dtk';
            }
            if (! empty($lat['ctr_pct'])) {
                $latFunnel[] = 'CTR '.number_format((float) $lat['ctr_pct'], 1, ',', '.').'%';
            }
            if ((int) ($lat['atc'] ?? 0) > 0) {
                $latFunnel[] = (int) $lat['atc'].' ATC';
            }
            $lines[] = '4. Sesi LIVE terakhir: '.$lat['host_name'].' ('.$lat['platform'].', '.$lat['date_label'].') — '.$lat['duration_label'].', '.number_format((int) $lat['views'], 0, ',', '.').' view, '.number_format((int) $lat['orders'], 0, ',', '.').' pesanan'
                .($latFunnel !== [] ? ' ('.implode(', ', $latFunnel).')' : '')
                .(! empty($lat['live_url']) ? ' '.$lat['live_url'] : '');
        }

        $lines[] = '';
        $lines[] = 'Analisis LIVE: '.$l['analysis_note'];

        $aiAction = $this->humanMarketingAction('live_analytics', 'live', $l);
        $lines[] = 'Saran Aksi: '.($aiAction ?? $this->fallbackLiveAction($l));

        return implode("\n", $lines);
    }

    /**
     * Minta 1-2 kalimat saran praktis ala Head of Marketing manusia lewat Gemini/OpenAI
     * bila AI aktif; tetap 0 Rupiah dan jatuh ke fallback PHP bila AI nonaktif/sibuk.
     *
     * @param  array<string, mixed>  $facts
     */
    private function humanMarketingAction(string $domain, string $topic, array $facts): ?string
    {
        if (app()->runningUnitTests()) {
            return null;
        }

        try {
            $ai = app(GeminiAssistant::class);
            if (! $ai->isConfigured()) {
                return null;
            }

            $json = json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
            $prompt = JunsoMarketingBrain::platformCore($domain, false)
                ."\n\nDATA RINGKAS {$topic} JUNSO (TANPA RUPIAH):\n{$json}\n\n"
                ."Tulis tepat 2 kalimat saran aksi konkret yang bisa langsung dikerjakan tim hari ini atau besok. "
                ."Gunakan Bahasa Indonesia alami layaknya Lead Marketing manusia, tanpa markdown heading/bullet, tanpa simbol '&', patuh BPOM (tanpa klaim medis/instan), dan DILARANG menyebut angka Rupiah/omzet.";

            $text = $ai->write($prompt, "not.assistant.{$topic}");
            if ($text === null || trim($text) === '') {
                return null;
            }

            return $this->stripMoney(Str::limit(preg_replace('/\s+/', ' ', trim($text)) ?? '', 420));
        } catch (Throwable) {
            return null;
        }
    }

    /** @param array<string, mixed> $c */
    private function fallbackContentAction(array $c): string
    {
        if ((int) ($c['posts_30d'] ?? 0) === 0) {
            return 'Mulai jadwalkan minimal 3 konten pendek per minggu di TikTok dan Instagram Reels yang mengangkat masalah harian kulit atau rambut pria, lalu pantau respon 2 jam awal di saluran ini.';
        }
        if ((int) ($c['ramai_sepi_count'] ?? 0) > 0) {
            return 'Ambil 1 konten yang ramai ditonton tetapi masih 0 pesanan, buat versi lanjutan dengan demo pemakaian nyata di 10 detik tengah, dan sematkan komentar ajakan cek etalase di kolom komentar.';
        }
        if (! empty($c['best_pillar'])) {
            return "Duplikasi pola dari pilar {$c['best_pillar']} ke 2 ide video minggu ini dengan 3 detik pembuka yang lebih langsung ke masalah audiens, lalu balas seluruh komentar teratas memakai video balasan.";
        }

        return 'Pertahankan ritme upload lintas TikTok dan Meta, uji 2 variasi hook 3 detik pertama untuk topik yang sama, dan balas komentar penonton maksimal dalam 2 jam setelah tayang.';
    }

    /** @param array<string, mixed> $l */
    private function fallbackLiveAction(array $l): string
    {
        if ((int) ($l['sessions_30d'] ?? 0) === 0) {
            return 'Jadwalkan sesi LIVE uji coba 60–90 menit di jam istirahat atau malam (19.00–21.00 WIB) dengan 3 produk unggulan siap demo di meja agar data funnel LIVE mulai terbaca.';
        }
        if (! empty($l['avg_enter_room_rate_pct']) && (float) $l['avg_enter_room_rate_pct'] < 3.0) {
            return 'Rapikan sudut kamera depan dan tempel judul promo singkat yang mudah dibaca saat orang scroll, lalu ubah kalimat sapaan 30 detik pertama agar langsung menyebut solusi kulit berminyak atau berjerawat.';
        }
        if (! empty($l['best_hour'])) {
            return "Kunci slot utama di {$l['best_hour']}, sematkan produk terlaris sejak menit ke-5, dan ulangi demo pemakaian plus ajakan cek keranjang tiap 5 menit untuk menaikkan rasio order.";
        }

        return 'Ulangi demo produk langsung di kamera tiap 5 menit, pancing komentar keluhan kulit penonton baru, dan cek ulang ketersediaan stok varian favorit sebelum LIVE dimulai.';
    }

    /** Bersihkan segala jejak nominal Rupiah jika model AI mencoba menyebut angka uang di ruang bersama. */
    private function stripMoney(string $text): string
    {
        $clean = preg_replace('/\b(?:Rp\.?\s*[\d.,]+(?:\s*(?:rb|ribu|jt|juta|m|miliar))?|IDR\s*[\d.,]+)\b/i', '[nominal disembunyikan]', $text);

        return trim((string) ($clean ?? $text));
    }

    private function replyHelp(): string
    {
        return implode("\n", [
            'Pembaruan Otomatis Asisten Junso:',
            '• /konten — Data dan analisis performa konten 7 dan 30 hari terakhir lintas platform.',
            '• /live — Status LIVE saat ini, funnel resmi, host, dan jam terbaik 30 hari.',
            '• /ringkasan — Ringkasan pesanan, packing, LIVE, stok, dan tugas hari ini.',
            '• /cekstok [kata] — Cek perbandingan stok gudang vs Website, TikTok, dan Shopee.',
            '• /restock — Daftar SKU habis dan hampir habis yang perlu restock.',
            '• /paket — Antrean paket siap dikemas dan paket macet > 3 hari.',
        ]);
    }
}
