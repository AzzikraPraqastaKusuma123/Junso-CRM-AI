<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\ContentDailyStat;
use App\Models\ContentPost;
use App\Models\LiveSchedule;
use App\Models\LiveSession;
use App\Models\LiveSessionSnapshot;
use App\Models\SyncLog;
use App\Models\User;
use App\Services\Channels\TikTokShopAdapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Pantauan LIVE & konten untuk dashboard: sesi yang sedang berjalan, angka hari ini
 * vs kemarin, data harian 14 hari, kenaikan view konten per hari, dan konten
 * yang paling naik. Rupiah hanya disertakan bila $financial (Owner).
 */
class LiveMonitorService
{
    public const TZ = 'Asia/Jakarta';

    /** Sesi API dianggap selesai bila tidak terlihat lagi di sinkron selama ini. */
    public const API_STALE_MINUTES = 20;

    /** Pesanan dari ruang LIVE dalam rentang ini = LIVE dianggap masih berjalan. */
    public const ORDER_SIGNAL_MINUTES = 30;

    /** Sesi manual yang lupa ditutup otomatis diakhiri setelah sekian jam. */
    public const MANUAL_MAX_HOURS = 12;

    public function __construct(private readonly ActivityService $activity) {}

    public function snapshot(LiveSession $s, string $source): void
    {
        LiveSessionSnapshot::query()->create([
            'live_session_id' => $s->id,
            'captured_at' => now(),
            'current_viewers' => (int) $s->current_viewers,
            'engaged_viewers' => (int) $s->engaged_viewers,
            'entering_viewers' => 0,
            'views_total' => $this->views($s),
            'impressions' => (int) $s->live_impressions,
            'likes_count' => (int) $s->likes_count,
            'comments_count' => (int) $s->comments_count,
            'shares_count' => (int) $s->shares_count,
            'product_clicks' => (int) $s->product_clicks,
            'add_to_cart_count' => (int) $s->add_to_cart_count,
            'orders_count' => (int) $s->orders_count,
            'units_sold' => (int) $s->units_sold,
            'gmv' => (int) $s->gmv,
            'source' => $source,
        ]);
    }

    /**
     * @param  array{host_name: string, title?: string|null, live_url?: string|null, platform?: string|null, scheduled_at: Carbon, planned_minutes?: int|null}  $data
     */
    public function schedule(User $user, array $data): LiveSchedule
    {
        $schedule = LiveSchedule::query()->create([
            'created_by' => $user->id,
            'platform' => $data['platform'] ?? 'tiktok',
            'host_name' => trim($data['host_name']),
            'title' => $data['title'] ?? null,
            'live_url' => $data['live_url'] ?? null,
            'scheduled_at' => $data['scheduled_at']->copy()->utc(),
            'planned_minutes' => (int) ($data['planned_minutes'] ?? 60),
            'status' => 'scheduled',
        ]);

        $when = $schedule->scheduled_at->copy()->timezone(self::TZ)->locale('id');
        $day = $when->isToday() ? 'hari ini' : ($when->isTomorrow() ? 'besok' : $when->translatedFormat('l, j M'));
        $this->notifyTeam(
            $user,
            "LIVE dijadwalkan {$day} pukul {$when->format('H.i')} WIB: {$schedule->host_name}".($schedule->title ? " – {$schedule->title}" : '').'.',
            'live.scheduled',
        );

        return $schedule;
    }

    public function cancelSchedule(LiveSchedule $schedule, User $user): void
    {
        $schedule->update(['status' => 'cancelled']);
        $time = $schedule->scheduled_at->copy()->timezone(self::TZ)->format('H.i');
        $this->notifyTeam($user, "Jadwal LIVE {$schedule->host_name} pukul {$time} WIB dibatalkan.", 'live.schedule_cancelled');
    }

    /**
     * Pengingat 15 menit sebelum jadwal & tandai jadwal yang terlewat (30 menit
     * setelah jam mulai belum ada LIVE). Dijalankan tiap menit.
     */
    public function remindSchedules(): int
    {
        $count = 0;
        $soon = LiveSchedule::query()->where('status', 'scheduled')->whereNull('reminded_at')
            ->whereBetween('scheduled_at', [now()->subMinutes(5), now()->addMinutes(15)])->get();
        foreach ($soon as $s) {
            $s->update(['reminded_at' => now()]);
            $minutes = max(0, (int) ceil(now()->diffInMinutes($s->scheduled_at, false)));
            $this->notifyTeam(null, ($minutes > 0 ? "{$minutes} menit lagi" : 'Sekarang').": LIVE {$s->host_name} pukul ".$s->scheduled_at->copy()->timezone(self::TZ)->format('H.i').' WIB'.($s->title ? " – {$s->title}" : '').'. Siapkan produk dan host.', 'live.reminder');
            $count++;
        }

        $missed = LiveSchedule::query()->where('status', 'scheduled')->where('scheduled_at', '<', now()->subMinutes(30))->get();
        foreach ($missed as $s) {
            $s->update(['status' => 'missed']);
            $this->notifyTeam(null, "Jadwal LIVE {$s->host_name} pukul ".$s->scheduled_at->copy()->timezone(self::TZ)->format('H.i').' WIB belum dimulai (lewat 30 menit).', 'live.missed');
            $count++;
        }

        return $count;
    }

    /** Jadwal hari ini untuk host yang sama, ±90 menit dari sekarang. */
    private function matchingSchedule(string $host): ?LiveSchedule
    {
        return LiveSchedule::query()->whereIn('status', ['scheduled', 'missed'])
            ->where('host_name', $host)
            ->whereBetween('scheduled_at', [now()->subMinutes(90), now()->addMinutes(90)])
            ->orderBy('scheduled_at')
            ->first();
    }

    /** Dipanggil sinkron TikTok setelah upsert sesi: umumkan perubahan status. */
    public function afterSync(LiveSession $session, bool $wasLive, bool $isNew): void
    {
        if ($session->is_live) {
            $session->update(['metrics_updated_at' => now(), 'peak_viewers' => max((int) $session->peak_viewers, (int) $session->current_viewers)]);
            $this->snapshot($session, 'api');
        }

        if ($session->is_live && ($isNew || ! $wasLive)) {
            if (($schedule = $this->matchingSchedule($session->host_name)) !== null) {
                $schedule->update(['status' => 'started', 'live_session_id' => $session->id]);
                if ($session->live_url === null && $schedule->live_url !== null) {
                    $session->update(['live_url' => $schedule->live_url]);
                }
            }
            $this->announceStart($session, null);
        } elseif (! $session->is_live && $wasLive) {
            $this->announceEnd($session, null);
        }
    }

    /**
     * Perlu tarik "story" per menit dari TikTok? Hanya LIVE TikTok yang sudah selesai
     * (≤ 3 hari), belum punya story, dan dicoba paling sering tiap 30 menit
     * (TikTok baru menyiapkan data per menit setelah LIVE selesai).
     */
    public function needsStory(LiveSession $s): bool
    {
        return $s->source === 'api'
            && ! $s->is_live
            && ! str_starts_with((string) $s->external_id, 'live_')
            && ($s->ended_at ?? $s->started_at)->gt(now()->subDays(7))
            && ($s->story_synced_at === null || $s->story_synced_at->lt(now()->subMinutes(30)))
            && ! $s->snapshots()->where('source', 'tiktok_minute')->exists();
    }

    /**
     * Simpan story per menit dari TikTok (menggantikan potret selama LIVE).
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public function storeStory(LiveSession $s, array $rows): void
    {
        if ($rows === []) {
            $s->update(['story_synced_at' => now()]);

            return;
        }

        DB::transaction(function () use ($s, $rows): void {
            $s->snapshots()->delete();
            foreach (array_chunk($rows, 200) as $chunk) {
                LiveSessionSnapshot::query()->insert(array_map(fn (array $r): array => [
                    'live_session_id' => $s->id,
                    'captured_at' => $r['captured_at']->copy()->utc(),
                    'current_viewers' => (int) ($r['current_viewers'] ?? 0),
                    'engaged_viewers' => (int) ($r['engaged_viewers'] ?? 0),
                    'entering_viewers' => (int) ($r['entering_viewers'] ?? 0),
                    'views_total' => (int) ($r['views_total'] ?? 0),
                    'impressions' => (int) ($r['impressions'] ?? 0),
                    'likes_count' => (int) ($r['likes_count'] ?? 0),
                    'comments_count' => (int) ($r['comments_count'] ?? 0),
                    'shares_count' => (int) ($r['shares_count'] ?? 0),
                    'product_clicks' => (int) ($r['product_clicks'] ?? 0),
                    'add_to_cart_count' => (int) ($r['add_to_cart_count'] ?? 0),
                    'orders_count' => (int) ($r['orders_count'] ?? 0),
                    'units_sold' => (int) ($r['units_sold'] ?? 0),
                    'gmv' => (int) ($r['gmv'] ?? 0),
                    'source' => 'tiktok_minute',
                    'created_at' => now(),
                    'updated_at' => now(),
                ], $chunk));
            }
            $maxViews = (int) max(array_column($rows, 'views_total'));
            $maxPeak = (int) max(array_column($rows, 'current_viewers'));
            // Like dari TikTok per menit (bukan kumulatif): total sesi = jumlah semua menit.
            $maxLikes = (int) array_sum(array_column($rows, 'likes_count'));
            $sumImpressions = (int) array_sum(array_map(static fn (array $r): int => (int) ($r['impressions'] ?? 0), $rows));
            $sumComments = (int) array_sum(array_map(static fn (array $r): int => (int) ($r['comments_count'] ?? 0), $rows));
            $sumShares = (int) array_sum(array_map(static fn (array $r): int => (int) ($r['shares_count'] ?? 0), $rows));
            $sumClicks = (int) array_sum(array_map(static fn (array $r): int => (int) ($r['product_clicks'] ?? 0), $rows));

            $s->update([
                'story_synced_at' => now(),
                'peak_viewers' => max((int) $s->peak_viewers, $maxPeak),
                'views_total' => max((int) $s->views_total, $maxViews),
                'viewers_total' => max((int) $s->viewers_total, $maxViews),
                'live_impressions' => max((int) $s->live_impressions, $sumImpressions),
                'likes_count' => max((int) $s->likes_count, $maxLikes),
                'comments_count' => max((int) $s->comments_count, $sumComments),
                'shares_count' => max((int) $s->shares_count, $sumShares),
                'product_clicks' => max((int) $s->product_clicks, $sumClicks),
            ]);
        });
    }

    /** Masih ada pesanan baru dari ruang LIVE ini (line_items[].room_id)? */
    public static function hasFreshOrderSignal(?LiveSession $s): bool
    {
        return $s?->order_signal_at !== null
            && $s->order_signal_at->gt(now()->subMinutes(self::ORDER_SIGNAL_MINUTES));
    }

    /** Tutup sesi yang tidak lagi terlihat (API) atau lupa diakhiri (manual). */
    public function closeStale(): int
    {
        $closed = 0;
        $stale = LiveSession::query()->where('is_live', true)->get()->filter(function (LiveSession $s): bool {
            if ($s->source !== 'api') {
                return $s->started_at->lt(now()->subHours(self::MANUAL_MAX_HOURS));
            }

            return ! self::hasFreshOrderSignal($s)
                && ($s->last_seen_at ?? $s->started_at)->lt(now()->subMinutes(self::API_STALE_MINUTES));
        });

        foreach ($stale as $s) {
            $end = $s->source === 'api'
                ? ($s->order_signal_at !== null && $s->order_signal_at->gte($s->last_seen_at ?? $s->started_at)
                    ? $s->order_signal_at
                    : ($s->last_seen_at ?? now()))
                : $s->started_at->copy()->addHours(self::MANUAL_MAX_HOURS);
            $s->update(['is_live' => false, 'ended_at' => $end]);
            $this->announceEnd($s, null);
            $closed++;
        }

        return $closed;
    }

    /**
     * @return array<string, mixed>
     */
    public function dashboard(bool $financial, int $days = 14): array
    {
        $today = now(self::TZ)->startOfDay();
        $first = $today->copy()->subDays($days - 1);

        $sessions = LiveSession::query()
            ->official()
            ->where(fn ($q) => $q->where('started_at', '>=', $first->copy()->utc())->orWhere('is_live', true))
            ->orderBy('started_at')
            ->get();

        $byDay = $sessions->groupBy(fn (LiveSession $s): string => $s->started_at->copy()->timezone(self::TZ)->toDateString());
        $newPosts = ContentPost::query()->official()->where('posted_at', '>=', $first->copy()->utc())->get(['id', 'posted_at'])
            ->groupBy(fn (ContentPost $p): string => $p->posted_at->copy()->timezone(self::TZ)->toDateString());
        $gains = $this->contentGains($first, $today);

        $daily = [];
        for ($d = $first->copy(); $d->lte($today); $d->addDay()) {
            $key = $d->toDateString();
            $daily[] = $this->dayRow($d, $byDay->get($key, collect()), (int) collect($gains['by_day'][$key] ?? [])->sum(), $newPosts->get($key, collect())->count(), $financial);
        }

        $todayRow = $daily[count($daily) - 1];
        $yesterdayRow = $daily[count($daily) - 2] ?? null;

        $liveNow = $sessions->where('is_live', true)->sortByDesc('started_at')->values();
        $timelines = LiveSessionSnapshot::query()
            ->whereIn('live_session_id', $liveNow->pluck('id'))
            ->orderBy('captured_at')
            ->get()
            ->groupBy('live_session_id');

        $schedules = LiveSchedule::query()
            ->with('creator:id,name')
            ->whereIn('status', ['scheduled', 'started', 'missed'])
            ->whereBetween('scheduled_at', [$today->copy()->utc(), $today->copy()->addDays(7)->endOfDay()->utc()])
            ->orderBy('scheduled_at')
            ->limit(12)
            ->get();

        return [
            'now' => $liveNow->map(fn (LiveSession $s): array => [
                'id' => $s->id,
                'host_name' => $s->host_name,
                'title' => $s->title,
                'platform' => $s->platform,
                'source' => $s->source,
                'live_url' => $s->live_url,
                'started_at' => $s->started_at->toIso8601String(),
                'minutes' => $s->durationMinutes(),
                'current_viewers' => (int) $s->current_viewers,
                'views' => $this->views($s),
                'peak' => (int) $s->peak_viewers,
                'likes' => (int) $s->likes_count,
                'orders' => (int) $s->orders_count,
                'units' => (int) $s->units_sold,
                'gmv' => $financial ? (int) $s->gmv : null,
                'updated_at' => ($s->metrics_updated_at ?? $s->started_at)->toIso8601String(),
                // Maksimal 120 titik terakhir untuk grafik penonton.
                'timeline' => $timelines->get($s->id, collect())->take(-120)->map(fn (LiveSessionSnapshot $p): array => [
                    't' => $p->captured_at->toIso8601String(),
                    'viewers' => $p->current_viewers,
                    'views' => $p->views_total,
                    'orders' => $p->orders_count,
                ])->values()->all(),
            ])->all(),
            'schedules' => $schedules->map(fn (LiveSchedule $s): array => [
                'id' => $s->id,
                'host_name' => $s->host_name,
                'title' => $s->title,
                'platform' => $s->platform,
                'live_url' => $s->live_url,
                'scheduled_at' => $s->scheduled_at->toIso8601String(),
                'planned_minutes' => $s->planned_minutes,
                'status' => $s->status,
                'live_session_id' => $s->live_session_id,
                'created_by_name' => $s->creator?->name,
                'created_at_label' => $s->created_at?->timezone(self::TZ)->format('d M H.i'),
            ])->all(),
            'today' => $todayRow,
            'yesterday' => $yesterdayRow,
            'daily' => $daily,
            'today_sessions' => $byDay->get($today->toDateString(), collect())->where('is_live', false)->sortByDesc('started_at')->values()
                ->take(6)->map(fn (LiveSession $s): array => [
                    'id' => $s->id,
                    'host_name' => $s->host_name,
                    'title' => $s->title,
                    'started_at' => $s->started_at->toIso8601String(),
                    'minutes' => $s->durationMinutes(),
                    'views' => $this->views($s),
                    'peak' => (int) $s->peak_viewers,
                    'orders' => (int) $s->orders_count,
                    'gmv' => $financial ? (int) $s->gmv : null,
                ])->all(),
            // Riwayat LIVE terbaru akun resmi JUNSO (sudah selesai, tanggal berapa pun).
            'recent_sessions' => LiveSession::query()->official()->where('is_live', false)->orderByDesc('started_at')->limit(5)->get()
                ->map(fn (LiveSession $s): array => [
                    'id' => $s->id,
                    'host_name' => $s->host_name,
                    'title' => $s->title,
                    'started_at' => $s->started_at->toIso8601String(),
                    'ended_at' => $s->ended_at?->toIso8601String(),
                    'minutes' => $s->durationMinutes(),
                    'views' => $this->views($s),
                    'peak' => (int) $s->peak_viewers,
                    'likes' => (int) $s->likes_count,
                    'comments' => (int) $s->comments_count,
                    'orders' => (int) $s->orders_count,
                    'gmv' => $financial ? (int) $s->gmv : null,
                ])->all(),
            'latest_live' => ($latestLive = LiveSession::query()->official()->orderByDesc('started_at')->first()) !== null ? [
                'id' => $latestLive->id,
                'host_name' => $latestLive->host_name,
                'title' => $latestLive->title,
                'live_url' => $latestLive->live_url,
                'is_live' => (bool) $latestLive->is_live,
                'started_at' => $latestLive->started_at->toIso8601String(),
                'ended_at' => $latestLive->ended_at?->toIso8601String(),
                'minutes' => $latestLive->durationMinutes(),
                'views' => $this->views($latestLive),
                'likes' => (int) $latestLive->likes_count,
                'comments' => (int) $latestLive->comments_count,
            ] : null,
            'latest_content' => ($latestPost = ContentPost::query()->official()->whereNotNull('posted_at')->orderByDesc('posted_at')->first()) !== null ? [
                'id' => $latestPost->id,
                'title' => Str::limit((string) $latestPost->title, 100),
                'url' => $latestPost->url,
                'posted_at' => $latestPost->posted_at?->toIso8601String(),
                'views' => (int) $latestPost->views,
                'likes' => (int) $latestPost->likes,
                'comments' => (int) $latestPost->comments,
                'shares' => (int) $latestPost->shares,
            ] : null,
            'top_content' => $this->topContent($gains['by_post'], $today),
            ...$this->syncStatus(),
            'financial' => $financial,
            'refreshed_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  Collection<int, LiveSession>  $sessions
     * @return array<string, mixed>
     */
    private function dayRow(Carbon $day, Collection $sessions, int $contentViews, int $newPosts, bool $financial): array
    {
        return [
            'date' => $day->toDateString(),
            'label' => $day->locale('id')->translatedFormat('D, j M'),
            'lives' => $sessions->count(),
            'minutes' => (int) $sessions->sum(fn (LiveSession $s): int => $s->durationMinutes()),
            'live_views' => (int) $sessions->sum(fn (LiveSession $s): int => $this->views($s)),
            'peak' => (int) $sessions->max('peak_viewers'),
            'orders' => (int) $sessions->sum('orders_count'),
            'units' => (int) $sessions->sum('units_sold'),
            'gmv' => $financial ? (int) $sessions->sum('gmv') : null,
            'content_views' => $contentViews,
            'new_posts' => $newPosts,
        ];
    }

    private function views(LiveSession $s): int
    {
        return (int) ($s->views_total > 0 ? $s->views_total : $s->viewers_total);
    }

    /**
     * Kenaikan view konten per hari dari potret harian. Hari pertama sebuah konten
     * hanya dihitung bila konten itu memang diunggah hari itu (agar konten lama yang
     * baru pertama kali tercatat tidak membuat lonjakan palsu).
     *
     * @return array{by_day: array<string, array<int, int>>, by_post: array<int, array<string, int>>}
     */
    private function contentGains(Carbon $first, Carbon $today): array
    {
        $stats = ContentDailyStat::query()
            ->with('post:id,posted_at')
            ->whereHas('post', fn ($q) => $q->official())
            ->whereDate('stat_date', '>=', $first->copy()->subDays(30)->toDateString())
            ->whereDate('stat_date', '<=', $today->toDateString())
            ->orderBy('content_post_id')
            ->orderBy('stat_date')
            ->get();

        $byDay = [];
        $byPost = [];
        foreach ($stats->groupBy('content_post_id') as $postId => $rows) {
            $prev = null;
            foreach ($rows as $row) {
                $date = $row->stat_date->toDateString();
                if ($prev !== null) {
                    $gain = max(0, $row->views - $prev);
                } else {
                    $postedOn = $row->post?->posted_at?->copy()->timezone(self::TZ)->toDateString();
                    $gain = $postedOn !== null && $postedOn >= $date ? $row->views : 0;
                }
                $prev = $row->views;

                if ($date >= $first->toDateString()) {
                    $byDay[$date][(int) $postId] = $gain;
                    $byPost[(int) $postId][$date] = $gain;
                }
            }
        }

        return ['by_day' => $byDay, 'by_post' => $byPost];
    }

    /**
     * @param  array<int, array<string, int>>  $byPost
     * @return list<array<string, mixed>>
     */
    private function topContent(array $byPost, Carbon $today): array
    {
        $since = $today->copy()->subDays(6)->toDateString();
        $gained = collect($byPost)
            ->map(fn (array $days): int => (int) collect($days)->filter(fn (int $v, string $d): bool => $d >= $since)->sum())
            ->filter(fn (int $v): bool => $v > 0)
            ->sortDesc()
            ->take(5);

        $posts = ContentPost::query()->official()->whereIn('id', $gained->keys())->get()->keyBy('id');

        return $gained->map(function (int $gain, int $id) use ($posts): ?array {
            $p = $posts->get($id);

            return $p === null ? null : [
                'id' => $p->id,
                'title' => Str::limit((string) $p->title, 80),
                'url' => $p->url,
                'platform' => $p->platform,
                'views' => (int) $p->views,
                'gained' => $gain,
                'posted_at' => $p->posted_at?->toIso8601String(),
            ];
        })->filter()->values()->all();
    }

    /**
     * Status sambungan otomatis TikTok untuk banner di dashboard & halaman LIVE:
     * tersambung?, sinkron otomatis aktif?, kapan terakhir sinkron, dan gagal/tidak.
     *
     * @return array{connected: bool, auto_sync: bool, last_sync: string|null, sync_failed: bool}
     */
    private function syncStatus(): array
    {
        try {
            $channel = Channel::query()->where('code', ChannelCode::TikTok->value)->first();
            $connected = $channel !== null && app(TikTokShopAdapter::class)->isConfigured($channel);
            $last = $channel === null ? null : SyncLog::query()
                ->where('channel_id', $channel->id)
                ->where('topic', 'analytics.sync')
                ->latest('id')
                ->first(['status', 'created_at']);

            return [
                'connected' => $connected,
                'auto_sync' => (bool) app(CrmSettingsService::class)->get('tiktok_auto_sync_analytics'),
                'last_sync' => $last?->created_at?->toIso8601String(),
                'sync_failed' => $connected && $last?->status === 'failed',
            ];
        } catch (\Throwable) {
            return ['connected' => false, 'auto_sync' => false, 'last_sync' => null, 'sync_failed' => false];
        }
    }

    /** Kabari Owner & seluruh karyawan; tautan membuka dashboard masing-masing. */
    private function notifyTeam(?User $actor, string $message, string $action, string $link = '/'): void
    {
        foreach ([UserRole::Owner, UserRole::Karyawan] as $role) {
            $this->activity->record(
                actor: $actor,
                module: 'LIVE',
                message: $message,
                link: $link,
                targetRole: $role,
                action: $action,
            );
        }
    }

    private function announceStart(LiveSession $s, ?User $actor): void
    {
        $title = $s->title ? " – {$s->title}" : '';
        $this->notifyTeam($actor, "Sedang LIVE: {$s->host_name}{$title} mulai ".$s->started_at->copy()->timezone(self::TZ)->format('H.i').' WIB. Pantau view-nya di dashboard.', 'live.started');
    }

    private function announceEnd(LiveSession $s, ?User $actor): void
    {
        $minutes = $s->durationMinutes();
        $duration = $minutes >= 60 ? intdiv($minutes, 60).' jam '.($minutes % 60).' menit' : "{$minutes} menit";
        $views = number_format($this->views($s), 0, ',', '.');
        $this->notifyTeam($actor, "LIVE {$s->host_name} selesai ({$duration}): {$views} view, puncak {$s->peak_viewers} penonton, {$s->orders_count} pesanan.", 'live.ended', '/sales-analytics');
    }
}
