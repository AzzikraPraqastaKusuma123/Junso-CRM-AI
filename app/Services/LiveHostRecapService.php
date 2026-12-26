<?php

namespace App\Services;

use App\Models\LiveCrew;
use App\Models\LiveHostSlot;
use App\Models\LiveSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Rekap LIVE per host.
 *
 * Nama host di sesi LIVE TikTok adalah nama akun, bukan nama orang. Host sebenarnya
 * diambil dari Jadwal Host LIVE di NOT: sesi dicocokkan dengan slot jalur TikTok
 * pada tanggal dan jam mulai LIVE dalam WIB. Sesi tanpa jadwal yang cocok direkap
 * per akun TikTok supaya tidak hilang, dengan tanda sumbernya.
 */
class LiveHostRecapService
{
    private const TZ = 'Asia/Jakarta';

    /**
     * @return array{from: string, to: string, has_schedule: bool, matched: int, unmatched: int, rows: list<array<string, mixed>>}
     */
    public function recap(?string $from, ?string $to, bool $financial): array
    {
        $end = $to ? CarbonImmutable::parse($to, self::TZ)->endOfDay() : CarbonImmutable::now(self::TZ)->endOfDay();
        $start = $from ? CarbonImmutable::parse($from, self::TZ)->startOfDay() : $end->subDays(29)->startOfDay();

        $sessions = LiveSession::query()
            ->official()
            ->whereIn('platform', ['tiktok', 'shopee'])
            ->where('is_live', false)
            ->whereBetween('started_at', [$start->utc(), $end->utc()])
            ->orderBy('started_at')
            ->get(['id', 'platform', 'host_name', 'started_at', 'ended_at', 'is_live', 'views_total', 'viewers_total', 'peak_viewers', 'orders_count', 'units_sold', 'gmv', 'product_clicks']);

        $slots = LiveHostSlot::query()
            ->with('crew:id,name,role')
            ->whereIn('lane', ['tiktok', 'shopee'])
            ->whereNotNull('live_crew_id')
            ->whereBetween('slot_date', [$start->toDateString(), $end->toDateString()])
            ->orderBy('start_hour')
            ->get(['id', 'lane', 'slot_date', 'start_hour', 'end_hour', 'live_crew_id'])
            ->filter(fn (LiveHostSlot $s): bool => $s->crew !== null && $s->crew->role === LiveCrew::ROLE_HOST)
            ->groupBy(fn (LiveHostSlot $s): string => $s->lane.'|'.$s->slot_date->format('Y-m-d'));

        $groups = [];
        $matched = 0;
        foreach ($sessions as $s) {
            $wib = CarbonImmutable::parse($s->started_at)->setTimezone(self::TZ);
            $lane = $s->platform === 'shopee' ? 'shopee' : 'tiktok';
            $slot = $this->slotFor($slots->get($lane.'|'.$wib->toDateString(), collect()), $wib->hour);

            if ($slot !== null) {
                $matched++;
                $key = 'crew:'.$slot->live_crew_id;
                $groups[$key] ??= ['key' => $key, 'name' => $slot->crew->name, 'source' => 'jadwal', 'sessions' => []];
            } else {
                $name = trim((string) $s->host_name) ?: 'Akun tanpa nama';
                $key = 'akun:'.mb_strtolower($name);
                $groups[$key] ??= ['key' => $key, 'name' => $name, 'source' => 'akun', 'sessions' => []];
            }

            $groups[$key]['sessions'][] = $s;
        }

        $rows = array_map(fn (array $g): array => $this->row($g, $financial), array_values($groups));
        usort($rows, fn (array $a, array $b): int => [$b['orders'], $b['avg_views']] <=> [$a['orders'], $a['avg_views']]);

        return [
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'has_schedule' => $slots->isNotEmpty(),
            'matched' => $matched,
            'unmatched' => $sessions->count() - $matched,
            'rows' => $rows,
        ];
    }

    /** Slot jadwal yang memuat jam mulai LIVE; bila lebih dari satu, ambil yang mulai paling awal. */
    private function slotFor(Collection $slots, int $hour): ?LiveHostSlot
    {
        return $slots->first(fn (LiveHostSlot $s): bool => $s->start_hour <= $hour && $hour < max($s->end_hour, $s->start_hour + 1));
    }

    /**
     * @param  array{key: string, name: string, source: string, sessions: list<LiveSession>}  $g
     * @return array<string, mixed>
     */
    private function row(array $g, bool $financial): array
    {
        $list = collect($g['sessions']);
        $views = fn (LiveSession $s): int => (int) ($s->views_total > 0 ? $s->views_total : $s->viewers_total);
        $minutes = (int) $list->sum(fn (LiveSession $s): int => $s->durationMinutes());
        $orders = (int) $list->sum('orders_count');

        $byHour = $list->groupBy(fn (LiveSession $s): int => CarbonImmutable::parse($s->started_at)->setTimezone(self::TZ)->hour)
            ->map(fn (Collection $h, int $hour): array => [
                'hour' => $hour,
                'sessions' => $h->count(),
                'orders' => round((float) ($h->avg('orders_count') ?? 0), 1),
                'views' => (int) round($h->avg($views) ?? 0, 0),
            ])
            ->sortBy([['orders', 'desc'], ['views', 'desc']])
            ->values();
        $best = $byHour->first();

        return [
            'key' => $g['key'],
            'name' => $g['name'],
            'source' => $g['source'],
            'sessions' => $list->count(),
            'minutes' => $minutes,
            'avg_views' => $list->count() > 0 ? (int) round($list->sum($views) / $list->count()) : 0,
            'peak' => (int) $list->max('peak_viewers'),
            'clicks' => (int) $list->sum('product_clicks'),
            'orders' => $orders,
            'units' => (int) $list->sum('units_sold'),
            'orders_per_hour' => $minutes > 0 ? round($orders / ($minutes / 60), 1) : null,
            'gmv' => $financial ? (int) $list->sum('gmv') : null,
            'best_hour' => $best === null ? null : sprintf('%02d.00', $best['hour']),
            'best_hour_note' => $best === null ? null : 'rata-rata '.str_replace('.', ',', (string) $best['orders'])." pesanan dan {$best['views']} penonton dari {$best['sessions']} sesi",
            'last_at' => optional($list->last()?->started_at)->toIso8601String(),
        ];
    }
}
