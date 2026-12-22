<?php

namespace App\Services\Social;

use App\Models\ContentPost;
use App\Models\SocialInsight;
use App\Models\SocialPost;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Saran jam posting dari data views konten Junso sendiri.
 *
 * Tiap platform memakai datanya sendiri bila cukup: TikTok dari content_posts, Instagram, Facebook, dan Threads
 * dari social_insights. Bila belum cukup, dipakai data TikTok Junso sebagai perkiraan awal dan dijelaskan di alasan.
 * Jam yang sudah terisi jadwal lain di platform yang sama dihindari, dan satu video tidak
 * disarankan tayang di dua platform pada jam yang berdekatan.
 */
class PostingTimeAdvisor
{
    public const TZ = 'Asia/Jakarta';

    /** Jam yang wajar untuk posting. */
    private const FIRST_HOUR = 6;

    private const LAST_HOUR = 22;

    /** Minimal video per platform agar datanya dipakai sendiri. */
    private const MIN_PLATFORM_POSTS = 10;

    /** Bobot penyeimbang rata-rata agar jam dengan 1 atau 2 video saja tidak langsung juara. */
    private const SMOOTHING = 3;

    /** Jarak minimal antar jadwal di platform yang sama pada hari yang sama, dalam menit. */
    private const SAME_PLATFORM_GAP = 90;

    /** Jarak minimal antar platform untuk video yang sama, dalam jam. */
    private const CROSS_PLATFORM_GAP_HOURS = 2;

    /** Jam cadangan bila data belum ada sama sekali. */
    private const DEFAULT_HOURS = [15, 19, 12, 8, 17, 10];

    /**
     * @param  list<string>  $platforms
     * @return array<string, array{time: string|null, alternatives: list<string>, reason: string}>
     */
    public function suggest(string $date, array $platforms, ?int $exceptItemId = null): array
    {
        $day = CarbonImmutable::parse($date, self::TZ)->startOfDay();
        $earliest = now(self::TZ)->addMinutes(15);
        $taken = [];
        $out = [];

        foreach ($this->orderPlatforms($platforms) as $platform) {
            [$ranking, $reason, $stats] = $this->ranking($platform);
            $busy = $this->busyTimes($platform, $day, $exceptItemId);

            $candidates = [];
            foreach ($ranking as $hour) {
                $slot = $day->setTime($hour, 0);
                if ($slot->lt($earliest)) {
                    continue;
                }
                if ($busy->contains(fn (CarbonImmutable $t): bool => abs($t->diffInMinutes($slot, false)) < self::SAME_PLATFORM_GAP)) {
                    continue;
                }
                $candidates[] = $hour;
            }

            $pick = null;
            foreach ($candidates as $hour) {
                $clash = collect($taken)->contains(fn (int $h): bool => abs($h - $hour) < self::CROSS_PLATFORM_GAP_HOURS);
                if (! $clash) {
                    $pick = $hour;
                    break;
                }
            }
            $pick ??= $candidates[0] ?? null;

            if ($pick !== null) {
                $taken[] = $pick;
            }

            $out[$platform] = [
                'time' => $pick !== null ? sprintf('%02d:00', $pick) : null,
                'alternatives' => array_values(array_map(
                    fn (int $h): string => sprintf('%02d:00', $h),
                    array_slice(array_values(array_filter($candidates, fn (int $h): bool => $h !== $pick)), 0, 3),
                )),
                'reason' => $pick !== null
                    ? $reason.$this->pickNote($pick, $ranking, $stats)
                    : 'Tidak ada jam kosong yang tersisa pada tanggal ini. Pilih tanggal lain atau isi jam sendiri.',
            ];
        }

        return $out;
    }

    /**
     * Urutan jam terbaik untuk satu platform dan alasannya.
     *
     * @return array{0: list<int>, 1: string, 2: array{posts: int, hours: array<int, array{n: int, avg: float}>, overall: float}|null}
     */
    public function ranking(string $platform): array
    {
        $own = $this->hourlyStats($platform);
        if ($own['posts'] >= self::MIN_PLATFORM_POSTS) {
            return [$this->rank($own['hours']), $this->reasonText($own, SocialPost::PLATFORM_LABELS[$platform] ?? $platform, null), $own];
        }

        if ($platform !== SocialPost::TIKTOK) {
            $tiktok = $this->hourlyStats(SocialPost::TIKTOK);
            if ($tiktok['posts'] >= self::MIN_PLATFORM_POSTS) {
                return [$this->rank($tiktok['hours']), $this->reasonText($tiktok, 'TikTok', SocialPost::PLATFORM_LABELS[$platform] ?? $platform), $tiktok];
            }
        }

        return [self::DEFAULT_HOURS, 'Data views belum cukup, jadi dipakai jam umum. Saran akan makin tepat setelah data konten bertambah.', null];
    }

    /**
     * @return array{posts: int, hours: array<int, array{n: int, avg: float}>, overall: float}
     */
    private function hourlyStats(string $platform): array
    {
        $rows = ContentPost::query()
            ->where('platform', $platform)
            ->where(fn ($q) => $q->whereNull('account_type')->orWhere('account_type', 'official'))
            ->whereNotNull('posted_at')
            ->get(['posted_at', 'views'])
            ->concat(SocialInsight::query()->where('platform', $platform)->whereNotNull('posted_at')->whereNotNull('views')->get(['posted_at', 'views']));

        $hours = [];
        $total = 0;
        foreach ($rows as $row) {
            $h = (int) $row->posted_at->copy()->timezone(self::TZ)->format('G');
            $hours[$h]['n'] = ($hours[$h]['n'] ?? 0) + 1;
            $hours[$h]['sum'] = ($hours[$h]['sum'] ?? 0) + (int) $row->views;
            $total += (int) $row->views;
        }

        $count = $rows->count();
        $overall = $count > 0 ? $total / $count : 0.0;
        $stats = [];
        foreach ($hours as $h => $v) {
            $stats[$h] = ['n' => $v['n'], 'avg' => $v['sum'] / $v['n']];
        }

        return ['posts' => $count, 'hours' => $stats, 'overall' => $overall];
    }

    /**
     * @param  array<int, array{n: int, avg: float}>  $hours
     * @return list<int>
     */
    private function rank(array $hours): array
    {
        $overall = $hours === [] ? 0.0 : array_sum(array_map(fn ($v) => $v['avg'] * $v['n'], $hours)) / max(1, array_sum(array_column($hours, 'n')));

        $scores = [];
        for ($h = self::FIRST_HOUR; $h <= self::LAST_HOUR; $h++) {
            $n = $hours[$h]['n'] ?? 0;
            $avg = $hours[$h]['avg'] ?? 0.0;
            // Rata-rata berbobot: jam tanpa data mendapat nilai rata-rata umum, sedikit di bawah jam yang terbukti bagus.
            $scores[$h] = ($avg * $n + $overall * self::SMOOTHING) / ($n + self::SMOOTHING);
        }
        arsort($scores);

        return array_map('intval', array_keys($scores));
    }

    /**
     * @param  array{posts: int, hours: array<int, array{n: int, avg: float}>, overall: float}  $stats
     */
    private function reasonText(array $stats, string $sourceLabel, ?string $forLabel): string
    {
        $best = collect($this->rank($stats['hours']))->first(fn (int $h): bool => isset($stats['hours'][$h]));
        $bestAvg = $best !== null ? (int) round($stats['hours'][$best]['avg']) : 0;
        $text = "Dari {$stats['posts']} video {$sourceLabel} Junso, jam ".sprintf('%02d.00', (int) $best)." rata-rata {$bestAvg} views, di atas rata-rata ".(int) round($stats['overall']).' views.';

        return $forLabel !== null
            ? $text." Data {$forLabel} belum ada di CRM, jadi dipakai data TikTok sebagai perkiraan awal."
            : $text;
    }

    /**
     * Penjelasan bila jam yang dipilih bukan jam teramai, karena jam teramai sudah terisi.
     *
     * @param  list<int>  $ranking
     * @param  array{posts: int, hours: array<int, array{n: int, avg: float}>, overall: float}|null  $stats
     */
    private function pickNote(int $pick, array $ranking, ?array $stats): string
    {
        $best = $stats !== null
            ? collect($ranking)->first(fn (int $h): bool => isset($stats['hours'][$h]))
            : ($ranking[0] ?? null);
        if ($best === null || $best === $pick) {
            return '';
        }

        $note = ' Jam '.sprintf('%02d.00', $best).' sudah terisi platform lain untuk video ini atau jadwal lain, jadi dipilih jam '.sprintf('%02d.00', $pick);
        if ($stats !== null && isset($stats['hours'][$pick])) {
            $note .= ' yang rata-rata '.(int) round($stats['hours'][$pick]['avg']).' views';
        }

        return $note.'.';
    }

    /** @return Collection<int, CarbonImmutable> */
    private function busyTimes(string $platform, CarbonImmutable $day, ?int $exceptItemId): Collection
    {
        return SocialPost::query()
            ->where('platform', $platform)
            ->whereIn('status', SocialPost::ACTIVE)
            ->whereBetween('scheduled_at', [$day->utc(), $day->addDay()->utc()])
            ->when($exceptItemId !== null, fn ($q) => $q->where('content_planner_item_id', '!=', $exceptItemId))
            ->pluck('scheduled_at')
            ->map(fn ($t) => CarbonImmutable::parse($t)->timezone(self::TZ))
            ->values();
    }

    /**
     * Platform dengan data sendiri diberi jam lebih dulu.
     *
     * @param  list<string>  $platforms
     * @return list<string>
     */
    private function orderPlatforms(array $platforms): array
    {
        $order = [SocialPost::TIKTOK, SocialPost::INSTAGRAM, SocialPost::FACEBOOK, SocialPost::THREADS];

        return array_values(array_filter($order, fn (string $p): bool => in_array($p, $platforms, true)));
    }
}
