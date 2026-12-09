<?php

namespace App\Services;

use App\Models\ContentDailyStat;
use App\Models\ContentPost;
use App\Models\LiveSession;
use App\Services\Assistant\GeminiAssistant;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Analisis AI untuk LIVE & konten 30 hari terakhir. Angka selalu dihitung dari
 * database; Gemini hanya menulis narasi & saran. Hasil di-cache 1 jam agar
 * dashboard tetap cepat. Rupiah hanya untuk peran yang boleh melihat keuangan.
 */
class LiveInsightService
{
    public const TZ = 'Asia/Jakarta';

    private const DAYS = 30;

    private const CACHE_MINUTES = 60;

    private const DAY_NAMES = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];

    public function __construct(private readonly GeminiAssistant $ai) {}

    /**
     * @return array<string, mixed>
     */
    public function analyze(bool $financial, bool $refresh = false): array
    {
        // Sidik data: LIVE/konten BARU membuat analisis baru; angka views yang terus diperbarui
        // sinkron 2 menitan cukup disegarkan oleh masa cache (1 jam). Jangan pakai updated_at di sini:
        // nilainya berubah tiap sinkron sehingga AI terpanggil ulang (17 dtk + token) hampir setiap buka halaman.
        $fingerprint = md5(implode('|', [
            LiveSession::query()->official()->where('is_live', false)->count(),
            ContentPost::query()->official()->count(),
        ]));
        $key = 'live-insight:'.($financial ? 'fin' : 'ops').':'.now(self::TZ)->toDateString().':'.$fingerprint;
        if ($refresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, now()->addMinutes(self::CACHE_MINUTES), function () use ($financial): array {
            $facts = $this->facts($financial);
            $narrative = $facts['live']['sessions'] + $facts['content']['posts'] > 0 ? $this->ai->write($this->prompt($facts, $financial), 'live.insight') : null;
            if ($narrative !== null && ! $financial) {
                $narrative = (string) preg_replace('/Rp\s?-?[\d.,]+(\s?(jt|juta|rb|ribu|miliar|m)\b)?/iu', '(disembunyikan)', $narrative);
            }

            return [
                'summary' => $narrative ?? $this->fallback($facts),
                'engine' => $narrative !== null ? 'gemini' : 'rules',
                'highlights' => $this->highlights($facts),
                'facts' => $facts,
                'generated_at' => now()->toIso8601String(),
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function facts(bool $financial): array
    {
        $today = now(self::TZ)->startOfDay();
        $from = $today->copy()->subDays(self::DAYS - 1);

        $sessions = LiveSession::query()
            ->official()
            ->where('started_at', '>=', $from->copy()->utc())
            ->where('is_live', false)
            ->orderBy('started_at')
            ->get();

        $views = fn (LiveSession $s): int => (int) ($s->views_total > 0 ? $s->views_total : $s->viewers_total);
        $wib = fn (LiveSession $s): Carbon => $s->started_at->copy()->timezone(self::TZ);

        $last7 = $sessions->filter(fn (LiveSession $s): bool => $wib($s)->gte($today->copy()->subDays(6)));
        $prev7 = $sessions->filter(fn (LiveSession $s): bool => $wib($s)->lt($today->copy()->subDays(6)) && $wib($s)->gte($today->copy()->subDays(13)));

        $byHour = $sessions->groupBy(fn (LiveSession $s): int => (int) $wib($s)->format('G'))
            ->map(fn (Collection $g, int $h): array => ['slot' => sprintf('%02d.00–%02d.00', $h, ($h + 1) % 24), 'sessions' => $g->count(), 'avg_views' => (int) round($g->avg($views)), 'orders' => (int) $g->sum('orders_count')])
            ->sortByDesc('avg_views')->values();
        $byDay = $sessions->groupBy(fn (LiveSession $s): int => (int) $wib($s)->dayOfWeek)
            ->map(fn (Collection $g, int $d): array => ['day' => self::DAY_NAMES[$d], 'sessions' => $g->count(), 'avg_views' => (int) round($g->avg($views))])
            ->sortByDesc('avg_views')->values();
        $byHost = $sessions->groupBy('host_name')
            ->map(fn (Collection $g, string $host): array => [
                'host' => $host,
                'sessions' => $g->count(),
                'avg_views' => (int) round($g->avg($views)),
                'orders' => (int) $g->sum('orders_count'),
                'avg_minutes' => (int) round($g->avg(fn (LiveSession $s): int => $s->durationMinutes())),
            ])->sortByDesc('avg_views')->values();

        $totalViews = (int) $sessions->sum($views);
        $orders = (int) $sessions->sum('orders_count');

        $posts = ContentPost::query()->official()->where('posted_at', '>=', $from->copy()->utc())->get();
        $gain7 = $this->contentGain7($today);

        $live = [
            'sessions' => $sessions->count(),
            'total_minutes' => (int) $sessions->sum(fn (LiveSession $s): int => $s->durationMinutes()),
            'total_views' => $totalViews,
            'avg_views' => $sessions->count() > 0 ? (int) round($totalViews / $sessions->count()) : 0,
            'avg_peak' => (int) round((float) $sessions->avg('peak_viewers')),
            'orders' => $orders,
            'units' => (int) $sessions->sum('units_sold'),
            'orders_per_1000_views' => $totalViews > 0 ? round($orders / $totalViews * 1000, 1) : null,
            'new_followers' => (int) $sessions->sum('new_followers'),
            'last7' => ['sessions' => $last7->count(), 'views' => (int) $last7->sum($views), 'orders' => (int) $last7->sum('orders_count')],
            'prev7' => ['sessions' => $prev7->count(), 'views' => (int) $prev7->sum($views), 'orders' => (int) $prev7->sum('orders_count')],
            'best_hours' => $byHour->take(3)->all(),
            'best_days' => $byDay->take(3)->all(),
            'hosts' => $byHost->take(5)->all(),
            'top_sessions' => $sessions->sortByDesc($views)->take(3)->map(fn (LiveSession $s): array => [
                'host' => $s->host_name,
                'title' => Str::limit((string) $s->title, 60),
                'date' => $wib($s)->locale('id')->translatedFormat('D j M, H.i'),
                'views' => $views($s),
                'orders' => (int) $s->orders_count,
            ])->values()->all(),
        ];
        if ($financial) {
            $live['gmv'] = (int) $sessions->sum('gmv');
            $live['ad_spend'] = (int) $sessions->sum('ad_spend');
        }

        $byPillar = $posts->groupBy('pillar')->map(fn (Collection $g, string $p): array => [
            'pillar' => ContentPost::pillarLabel($p),
            'posts' => $g->count(),
            'avg_views' => (int) round((float) $g->avg('views')),
        ])->sortByDesc('avg_views')->values();

        $content = [
            'posts' => $posts->count(),
            'total_views' => (int) $posts->sum('views'),
            'avg_views' => (int) round((float) $posts->avg('views')),
            'views_gained_7d' => $gain7,
            'orders' => (int) $posts->sum('orders_count'),
            'pillars' => $byPillar->take(4)->all(),
            'top_posts' => $posts->sortByDesc('views')->take(3)->map(fn (ContentPost $p): array => [
                'title' => Str::limit((string) $p->title, 60),
                'views' => (int) $p->views,
                'orders' => (int) $p->orders_count,
            ])->values()->all(),
        ];
        if ($financial) {
            $content['gmv'] = (int) $posts->sum('gmv');
        }

        return [
            'period' => ['from' => $from->toDateString(), 'to' => $today->toDateString(), 'days' => self::DAYS],
            'live' => $live,
            'content' => $content,
        ];
    }

    private function contentGain7(CarbonInterface $today): int
    {
        $since = $today->copy()->subDays(7)->toDateString();
        $total = 0;
        $rows = ContentDailyStat::query()
            ->whereHas('post', fn ($q) => $q->official())
            ->whereDate('stat_date', '>=', $since)
            ->orderBy('content_post_id')
            ->orderBy('stat_date')
            ->get(['content_post_id', 'stat_date', 'views']);
        foreach ($rows->groupBy('content_post_id') as $g) {
            $total += max(0, (int) $g->last()->views - (int) $g->first()->views);
        }

        return $total;
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return list<array{tone: string, title: string, text: string}>
     */
    private function highlights(array $facts): array
    {
        $l = $facts['live'];
        $c = $facts['content'];
        $out = [];

        if (($l['best_hours'][0] ?? null) !== null && $l['sessions'] >= 2) {
            $h = $l['best_hours'][0];
            $out[] = ['tone' => 'positive', 'title' => "Jam LIVE terbaik {$h['slot']} WIB", 'text' => "Rata-rata {$this->n($h['avg_views'])} view per sesi dari {$h['sessions']} sesi."];
        }
        if (($l['hosts'][0] ?? null) !== null && count($l['hosts']) >= 2) {
            $h = $l['hosts'][0];
            $out[] = ['tone' => 'info', 'title' => "Host terkuat: {$h['host']}", 'text' => "Rata-rata {$this->n($h['avg_views'])} view & {$h['orders']} pesanan dari {$h['sessions']} sesi."];
        }
        if ($l['prev7']['views'] > 0) {
            $pct = (int) round(($l['last7']['views'] - $l['prev7']['views']) / $l['prev7']['views'] * 100);
            $out[] = $pct >= 0
                ? ['tone' => 'positive', 'title' => "View LIVE naik {$pct}%", 'text' => '7 hari terakhir dibanding 7 hari sebelumnya.']
                : ['tone' => 'warning', 'title' => 'View LIVE turun '.abs($pct).'%', 'text' => 'Coba jam tayang terbaik dan promo yang lebih kuat minggu ini.'];
        }
        if ($l['orders_per_1000_views'] !== null && $l['total_views'] >= 1000 && $l['orders_per_1000_views'] < 2) {
            $out[] = ['tone' => 'warning', 'title' => 'Konversi LIVE rendah', 'text' => "Hanya {$l['orders_per_1000_views']} pesanan per 1.000 view. Perkuat ajakan beli dan pin produk."];
        }
        if (($c['pillars'][0] ?? null) !== null && $c['posts'] >= 3) {
            $p = $c['pillars'][0];
            $out[] = ['tone' => 'info', 'title' => "Konten {$p['pillar']} paling ditonton", 'text' => "Rata-rata {$this->n($p['avg_views'])} view per konten."];
        }

        return array_slice($out, 0, 4);
    }

    /** @param  array<string, mixed>  $facts */
    private function prompt(array $facts, bool $financial): string
    {
        return 'Kamu analis marketing brand skincare Junso. Berdasarkan data JSON LIVE TikTok dan konten video 30 hari berikut, '
            .'tulis analisis singkat (4–6 kalimat, bahasa Indonesia natural): kondisi performa, tren 7 hari terakhir vs sebelumnya, '
            .'jam/hari/host terbaik, konten yang berhasil, lalu 2–3 saran konkret untuk minggu ini. Gunakan **tebal** untuk angka penting. '
            .($financial ? '' : 'JANGAN menyebut rupiah atau angka keuangan. ')
            .'Jangan mengarang data; bila data sedikit, katakan dan sarankan cara mengumpulkannya.'
            ."\n\n".json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    /** @param  array<string, mixed>  $facts */
    private function fallback(array $facts): string
    {
        $l = $facts['live'];
        $c = $facts['content'];
        if ($l['sessions'] === 0 && $c['posts'] === 0) {
            return 'Belum ada data LIVE maupun konten dalam 30 hari terakhir. Catat LIVE di halaman LIVE dan Konten (atau sambungkan TikTok Shop) agar analisis bisa dibuat.';
        }

        $parts = [];
        if ($l['sessions'] > 0) {
            $parts[] = "Dalam 30 hari ada **{$l['sessions']} LIVE** ({$this->n(intdiv($l['total_minutes'], 60))} jam) dengan **{$this->n($l['total_views'])} view** dan **{$this->n($l['orders'])} pesanan**, rata-rata {$this->n($l['avg_views'])} view per sesi.";
            if (($l['best_hours'][0] ?? null) !== null) {
                $parts[] = "Jam paling ramai: **{$l['best_hours'][0]['slot']} WIB**.";
            }
        }
        if ($c['posts'] > 0) {
            $parts[] = "Ada **{$c['posts']} konten** baru dengan total {$this->n($c['total_views'])} view; {$this->n($c['views_gained_7d'])} view bertambah dalam 7 hari terakhir.";
        }
        $parts[] = 'Saran: jadwalkan LIVE di jam terbaik, gunakan host dengan view tertinggi, dan perbanyak format konten yang paling ditonton.';

        return implode(' ', $parts);
    }

    private function n(int $v): string
    {
        return number_format($v, 0, ',', '.');
    }
}
