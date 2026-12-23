<?php

namespace App\Services\Social;

use App\Models\ContentPost;
use App\Models\SocialInsight;
use App\Services\AiInsightService;
use App\Support\XlsxBook;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Laporan konten mingguan, Senin sampai Minggu WIB.
 *
 * TikTok dari content_posts akun resmi, Instagram, Facebook, dan Threads dari
 * social_insights. Angka yang belum tersedia tetap null, bukan nol. Catatan AI
 * hanya draf berisi judul dan angka konten, tanpa data pembeli, HPP, atau harga.
 */
class WeeklyContentReportService
{
    private const TZ = 'Asia/Jakarta';

    public const PLATFORMS = ['tiktok', 'instagram', 'facebook', 'threads'];

    private const LABEL = ['tiktok' => 'TikTok', 'instagram' => 'Instagram', 'facebook' => 'Facebook', 'threads' => 'Threads'];

    public function __construct(private readonly AiInsightService $ai) {}

    /** Senin minggu yang diminta; bawaan minggu lalu yang sudah selesai. */
    public function weekStart(?string $date): CarbonImmutable
    {
        $now = CarbonImmutable::now(self::TZ);
        $day = $date ? CarbonImmutable::parse($date, self::TZ) : $now->subWeek();
        $start = $day->startOfWeek(CarbonImmutable::MONDAY)->startOfDay();

        return $start->greaterThan($now) ? $now->startOfWeek(CarbonImmutable::MONDAY)->startOfDay() : $start;
    }

    /** @return array<string, mixed> */
    public function report(CarbonImmutable $start): array
    {
        $end = $start->endOfWeek(CarbonImmutable::SUNDAY)->endOfDay();
        $now = CarbonImmutable::now(self::TZ);
        $current = $this->posts($start, $end);
        $previous = $this->posts($start->subWeek(), $end->subWeek());

        $platforms = [];
        foreach (self::PLATFORMS as $p) {
            $list = $current->where('platform', $p)->values();
            $prev = $previous->where('platform', $p)->values();
            $ranked = $list->filter(fn (array $r): bool => $r['views'] !== null)->sortByDesc('views')->values();
            $top = $ranked->take(3)->values();
            $bottom = $ranked->count() > 3 ? $ranked->reverse()->take(min(3, $ranked->count() - 3))->values() : collect();

            $platforms[] = [
                'key' => $p,
                'label' => self::LABEL[$p],
                'totals' => $this->totals($list),
                'previous' => $this->totals($prev),
                'top' => $top->all(),
                'bottom' => $bottom->all(),
            ];
        }

        return [
            'week' => $start->toDateString(),
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'is_current' => $now->betweenIncluded($start, $end),
            'can_next' => $end->lessThan($now->startOfWeek(CarbonImmutable::MONDAY)),
            'platforms' => $platforms,
            'posts' => $current->sortByDesc(fn (array $r): int => (int) ($r['views'] ?? -1))->values()->all(),
            'note' => Cache::get($this->noteKey($start)),
        ];
    }

    /**
     * Catatan AI: ringkasan, penyebab, dan saran. Bila AI tidak tersedia, dibuat dari aturan sederhana.
     *
     * @return array{summary: string, reasons: list<string>, suggestions: list<string>, engine: string, created_at: string}
     */
    public function note(CarbonImmutable $start): array
    {
        $report = $this->report($start);
        $lines = [];
        foreach ($report['platforms'] as $p) {
            if ($p['totals']['posts'] === 0) {
                continue;
            }
            $lines[] = "{$p['label']}: {$p['totals']['posts']} konten, view ".($p['totals']['views'] ?? 'belum tersedia').', minggu sebelumnya '.($p['previous']['views'] ?? 'belum tersedia').'.';
            foreach (['top' => 'Terbaik', 'bottom' => 'Terlemah'] as $k => $label) {
                foreach ($p[$k] as $r) {
                    $lines[] = "{$label} {$p['label']}: \"".mb_substr($r['title'], 0, 120)."\", diposting {$r['day']} jam {$r['time']}, view {$r['views']}, like ".($r['likes'] ?? '-').', komentar '.($r['comments'] ?? '-').', share '.($r['shares'] ?? '-').'.';
                }
            }
        }

        $note = null;
        if ($lines !== []) {
            $prompt = 'Kamu analis konten untuk Junso, merek skincare khusus pria. Ini data konten minggu '.$report['from'].' sampai '.$report['to'].":\n"
                .implode("\n", $lines)."\n"
                .'Tulis catatan untuk rapat tim konten. Bandingkan konten terbaik dan terlemah: hook, topik, jam posting, dan format yang terlihat dari judul. '
                .'Jangan mengarang angka di luar data. Bahasa Indonesia santai, tanpa tanda kurung. '
                .'Balas JSON murni dengan kunci summary berupa 2 sampai 3 kalimat, reasons berupa daftar maksimal 4 kalimat, dan suggestions berupa daftar maksimal 4 saran uji minggu depan.';
            try {
                $raw = $this->ai->promptJson($prompt, 'content.weekly_report');
                if (is_string($raw['summary'] ?? null) && trim($raw['summary']) !== '') {
                    $note = [
                        'summary' => trim($raw['summary']),
                        'reasons' => $this->strings($raw['reasons'] ?? []),
                        'suggestions' => $this->strings($raw['suggestions'] ?? []),
                        'engine' => 'ai',
                    ];
                }
            } catch (Throwable) {
                $note = null;
            }
        }

        $note ??= $this->ruleNote($report);
        $note['created_at'] = CarbonImmutable::now(self::TZ)->toIso8601String();
        Cache::put($this->noteKey($start), $note, now()->addDays(60));

        return $note;
    }

    public function export(CarbonImmutable $start): BinaryFileResponse
    {
        $r = $this->report($start);
        $summary = [['Laporan konten mingguan', $r['from'].' sampai '.$r['to']], []];
        $summary[] = ['Platform', 'Konten', 'View', 'Like', 'Komentar', 'Share', 'Engagement persen', 'View minggu sebelumnya'];
        foreach ($r['platforms'] as $p) {
            $t = $p['totals'];
            $summary[] = [$p['label'], $t['posts'], $t['views'], $t['likes'], $t['comments'], $t['shares'], $t['engagement_pct'], $p['previous']['views']];
        }
        if (is_array($r['note'])) {
            $summary[] = [];
            $summary[] = ['Catatan', $r['note']['summary']];
            foreach ($r['note']['reasons'] as $x) {
                $summary[] = ['Penyebab', $x];
            }
            foreach ($r['note']['suggestions'] as $x) {
                $summary[] = ['Saran', $x];
            }
        }

        $header = ['Platform', 'Judul', 'Tanggal', 'Jam WIB', 'View', 'Like', 'Komentar', 'Share', 'Engagement persen', 'Link'];
        $rows = [$header];
        foreach ($r['posts'] as $x) {
            $rows[] = [self::LABEL[$x['platform']], $x['title'], $x['date'], $x['time'], $x['views'], $x['likes'], $x['comments'], $x['shares'], $x['engagement_pct'], $x['url']];
        }

        return (new XlsxBook)
            ->sheet('Ringkasan', $summary, $summary[2])
            ->sheet('Semua konten', $rows, $header)
            ->download('laporan-konten-'.$r['from'].'.xlsx');
    }

    /** @return Collection<int, array<string, mixed>> */
    private function posts(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $tiktok = ContentPost::query()
            ->where('platform', 'tiktok')
            ->where(fn ($q) => $q->whereNull('account_type')->orWhere('account_type', 'official'))
            ->whereBetween('posted_at', [$from->utc(), $to->utc()])
            ->get(['id', 'title', 'url', 'posted_at', 'views', 'likes', 'comments', 'shares'])
            ->map(fn (ContentPost $p): array => $this->item('tiktok', 'c'.$p->id, $p->title, $p->url, $p->posted_at, $p->views, $p->likes, $p->comments, $p->shares));

        $meta = SocialInsight::query()
            ->whereIn('platform', ['instagram', 'facebook', 'threads'])
            ->whereBetween('posted_at', [$from->utc(), $to->utc()])
            ->get(['id', 'platform', 'title', 'url', 'posted_at', 'views', 'likes', 'comments', 'shares'])
            ->map(fn (SocialInsight $p): array => $this->item($p->platform, 's'.$p->id, $p->title, $p->url, $p->posted_at, $p->views, $p->likes, $p->comments, $p->shares));

        return $tiktok->concat($meta)->values();
    }

    /** @return array<string, mixed> */
    private function item(string $platform, string $id, ?string $title, ?string $url, mixed $at, ?int $views, ?int $likes, ?int $comments, ?int $shares): array
    {
        $wib = CarbonImmutable::parse($at)->setTimezone(self::TZ);
        $engaged = ($likes ?? 0) + ($comments ?? 0) + ($shares ?? 0);

        return [
            'id' => $id,
            'platform' => $platform,
            'title' => trim((string) $title) !== '' ? trim((string) $title) : 'Tanpa judul',
            'url' => $url,
            'date' => $wib->toDateString(),
            'day' => $wib->locale('id')->translatedFormat('l'),
            'time' => $wib->format('H.i'),
            'views' => $views,
            'likes' => $likes,
            'comments' => $comments,
            'shares' => $shares,
            'engagement_pct' => $views ? round($engaged / $views * 100, 1) : null,
        ];
    }

    /** @return array{posts: int, views: ?int, likes: ?int, comments: ?int, shares: ?int, engagement_pct: ?float} */
    private function totals(Collection $list): array
    {
        $sum = fn (string $k): ?int => $list->whereNotNull($k)->isEmpty() ? null : (int) $list->sum($k);
        $views = $sum('views');
        $engaged = (int) (($sum('likes') ?? 0) + ($sum('comments') ?? 0) + ($sum('shares') ?? 0));

        return [
            'posts' => $list->count(),
            'views' => $views,
            'likes' => $sum('likes'),
            'comments' => $sum('comments'),
            'shares' => $sum('shares'),
            'engagement_pct' => $views ? round($engaged / $views * 100, 1) : null,
        ];
    }

    /** @return array{summary: string, reasons: list<string>, suggestions: list<string>, engine: string} */
    private function ruleNote(array $report): array
    {
        $reasons = [];
        $suggestions = [];
        $active = array_values(array_filter($report['platforms'], fn (array $p): bool => $p['totals']['posts'] > 0));

        foreach ($active as $p) {
            $best = $p['top'][0] ?? null;
            $worst = $p['bottom'][0] ?? null;
            if ($best && $worst) {
                $reasons[] = "{$p['label']}: konten terbaik diposting {$best['day']} jam {$best['time']} dengan {$best['views']} view, terlemah {$worst['day']} jam {$worst['time']} dengan {$worst['views']} view.";
                $suggestions[] = "Uji lagi jam {$best['time']} di {$p['label']} dan pakai gaya pembuka seperti \"".mb_substr($best['title'], 0, 60).'".';
            }
            if ($p['previous']['views'] !== null && $p['totals']['views'] !== null && $p['previous']['views'] > 0) {
                $change = round(($p['totals']['views'] - $p['previous']['views']) / $p['previous']['views'] * 100);
                $reasons[] = "{$p['label']}: total view ".($change >= 0 ? "naik {$change}" : 'turun '.abs($change)).' persen dibanding minggu sebelumnya.';
            }
        }

        $count = array_sum(array_map(fn (array $p): int => $p['totals']['posts'], $active));

        return [
            'summary' => $count === 0
                ? 'Belum ada konten yang tayang minggu ini, jadi belum ada yang bisa dibandingkan.'
                : "Minggu ini ada {$count} konten tayang. Catatan ini dibuat dari aturan sederhana karena AI sedang tidak tersedia.",
            'reasons' => array_slice($reasons, 0, 4),
            'suggestions' => array_slice($suggestions, 0, 4),
            'engine' => 'aturan',
        ];
    }

    /** @return list<string> */
    private function strings(mixed $v): array
    {
        return array_values(array_slice(array_filter(array_map(fn ($x): string => is_string($x) ? trim($x) : '', is_array($v) ? $v : []), fn (string $x): bool => $x !== ''), 0, 4));
    }

    private function noteKey(CarbonImmutable $start): string
    {
        return 'content_weekly_note:'.$start->toDateString();
    }
}
