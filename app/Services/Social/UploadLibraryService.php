<?php

namespace App\Services\Social;

use App\Models\AiSchedulePlan;
use App\Models\ContentPlannerVideo;
use App\Models\ContentPost;
use App\Models\SocialBroadcast;
use App\Models\SocialInsight;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Media Library dan Analitik di tab Upload Konten. Isinya diambil dari file yang sudah pernah diunggah tim:
 * video Content Planner dan foto atau video carousel dari Upload Konten. File yang sudah dibersihkan tidak tampil.
 */
class UploadLibraryService
{
    private const TZ = 'Asia/Jakarta';

    private const LIMIT = 120;

    public function __construct(private readonly UploadPageService $page) {}

    /** @return list<array<string, mixed>> */
    public function items(?string $type = null): array
    {
        $names = User::query()->pluck('name', 'id');
        $disk = Storage::disk('local');
        $items = [];

        if ($type !== 'image') {
            ContentPlannerVideo::query()->with('item:id,title')->latest('id')->limit(self::LIMIT)->get()
                ->each(function (ContentPlannerVideo $v) use (&$items, $names, $disk): void {
                    if (! $disk->exists($v->path)) {
                        return;
                    }
                    $items[] = [
                        'ref' => 'v:'.$v->id,
                        'type' => 'video',
                        'name' => (string) ($v->original_name ?: basename($v->path)),
                        'url' => route('agents.upload.library.file', ['ref' => 'v:'.$v->id]),
                        'size' => (int) $v->size,
                        'duration' => $v->duration_seconds !== null ? (float) $v->duration_seconds : null,
                        'width' => $v->width,
                        'height' => $v->height,
                        'uploader' => (string) ($names[$v->uploaded_by] ?? ''),
                        'used_in' => (string) ($v->item->title ?? ''),
                        'at' => $v->created_at?->timezone(self::TZ)->toIso8601String(),
                    ];
                });
        }

        AiSchedulePlan::query()->whereNotNull('images')->latest('id')->limit(self::LIMIT)->get()
            ->each(function (AiSchedulePlan $plan) use (&$items, $names, $disk, $type): void {
                $meta = array_values((array) ($plan->media_meta ?? []));
                foreach (array_values((array) $plan->images) as $i => $path) {
                    $isVideo = SocialBroadcast::isVideoPath((string) $path);
                    if (($type === 'image' && $isVideo) || ($type === 'video' && ! $isVideo) || ! $disk->exists((string) $path)) {
                        continue;
                    }
                    $m = (array) ($meta[$i] ?? []);
                    $ref = 'p:'.$plan->id.':'.$i;
                    $items[] = [
                        'ref' => $ref,
                        'type' => $isVideo ? 'video' : 'image',
                        'name' => (string) ($m['name'] ?? basename((string) $path)),
                        'url' => route('agents.upload.library.file', ['ref' => $ref]),
                        'size' => (int) $disk->size((string) $path),
                        'duration' => isset($m['duration']) ? (float) $m['duration'] : null,
                        'width' => isset($m['width']) ? (int) $m['width'] : null,
                        'height' => isset($m['height']) ? (int) $m['height'] : null,
                        'uploader' => (string) ($names[$plan->created_by] ?? ''),
                        'used_in' => (string) ($plan->title ?? ''),
                        'at' => $plan->created_at?->timezone(self::TZ)->toIso8601String(),
                    ];
                }
            });

        usort($items, fn (array $a, array $b): int => strcmp((string) $b['at'], (string) $a['at']));

        return array_slice($items, 0, self::LIMIT);
    }

    /**
     * File asli sebuah media library, atau null bila sudah tidak ada.
     *
     * @return array{path: string, type: string, name: string, duration: float|null, width: int|null, height: int|null}|null
     */
    public function resolve(string $ref): ?array
    {
        $disk = Storage::disk('local');
        if (preg_match('/^v:(\d+)$/', $ref, $m) === 1) {
            $v = ContentPlannerVideo::query()->find((int) $m[1]);
            if ($v === null || ! $disk->exists($v->path)) {
                return null;
            }

            return ['path' => $v->path, 'type' => 'video', 'name' => (string) ($v->original_name ?: basename($v->path)),
                'duration' => $v->duration_seconds !== null ? (float) $v->duration_seconds : null, 'width' => $v->width, 'height' => $v->height];
        }
        if (preg_match('/^p:(\d+):(\d+)$/', $ref, $m) === 1) {
            $plan = AiSchedulePlan::query()->find((int) $m[1]);
            $path = $plan !== null ? (array_values((array) $plan->images)[(int) $m[2]] ?? null) : null;
            if (! is_string($path) || ! $disk->exists($path)) {
                return null;
            }
            $meta = (array) (array_values((array) ($plan->media_meta ?? []))[(int) $m[2]] ?? []);

            return ['path' => $path, 'type' => SocialBroadcast::isVideoPath($path) ? 'video' : 'image', 'name' => (string) ($meta['name'] ?? basename($path)),
                'duration' => isset($meta['duration']) ? (float) $meta['duration'] : null,
                'width' => isset($meta['width']) ? (int) $meta['width'] : null, 'height' => isset($meta['height']) ? (int) $meta['height'] : null];
        }

        return null;
    }

    /**
     * Salin media library ke folder unggahan sementara pengguna, supaya bisa dipakai di Buat konten tanpa mengunggah ulang.
     * File asli tidak berubah.
     *
     * @return array<string, mixed>|null
     */
    public function copyForUser(string $ref, User $user): ?array
    {
        $src = $this->resolve($ref);
        if ($src === null) {
            return null;
        }
        $ext = strtolower(pathinfo($src['path'], PATHINFO_EXTENSION));
        $target = "social-uploads/{$user->id}/".now()->format('Ym').'/'.Str::random(32).'.'.($ext === 'jpeg' ? 'jpg' : $ext);
        Storage::disk('local')->copy($src['path'], $target);

        return [...$src, 'path' => $target, 'size' => (int) Storage::disk('local')->size($target)];
    }

    /**
     * Analitik Upload Konten untuk sekian hari terakhir: status per platform, per pengunggah, alasan gagal,
     * dan performa video TikTok dari data views yang sudah tersimpan.
     *
     * @return array<string, mixed>
     */
    public function analytics(int $days, ?User $user): array
    {
        $today = CarbonImmutable::now(self::TZ);
        $from = $today->subDays($days - 1)->startOfDay();
        $events = $this->page->calendar($from, $today->endOfDay(), $user);
        $upcoming = $this->page->calendar($today, $today->addDays(7)->endOfDay(), $user);

        $statuses = ['tayang', 'gagal', 'terjadwal', 'proses', 'menunggu'];
        $zero = array_fill_keys($statuses, 0);
        $byPlatform = [];
        $byPic = [];
        $errors = [];
        $totals = $zero;
        foreach ($events as $e) {
            $totals[$e['status']]++;
            $byPlatform[$e['platform']] ??= $zero;
            $byPlatform[$e['platform']][$e['status']]++;
            $pic = $e['pic'] !== '' ? $e['pic'] : 'Tidak tercatat';
            $byPic[$pic] ??= $zero;
            $byPic[$pic][$e['status']]++;
            if ($e['status'] === 'gagal' && $e['error']) {
                $key = Str::limit((string) $e['error'], 140);
                $errors[$key] = ($errors[$key] ?? 0) + 1;
            }
        }
        arsort($errors);
        uasort($byPic, fn (array $a, array $b): int => array_sum($b) <=> array_sum($a));

        $posts = ContentPost::query()->where('platform', 'tiktok')
            ->whereBetween('posted_at', [$from->utc(), $today->endOfDay()->utc()])
            ->get(['id', 'title', 'url', 'posted_at', 'views', 'likes', 'comments', 'shares']);
        $hours = array_fill(0, 24, ['posts' => 0, 'views' => 0]);
        foreach ($posts as $p) {
            $h = (int) $p->posted_at->timezone(self::TZ)->format('G');
            $hours[$h]['posts']++;
            $hours[$h]['views'] += (int) $p->views;
        }

        return [
            'days' => $days,
            'from' => $from->toDateString(),
            'to' => $today->toDateString(),
            'totals' => $totals,
            'upcoming' => count(array_filter($upcoming, fn (array $e): bool => in_array($e['status'], ['terjadwal', 'menunggu'], true) && $e['at'] >= $today->toIso8601String())),
            'platforms' => $byPlatform,
            'people' => array_map(fn (string $name, array $c): array => ['name' => $name] + $c, array_keys($byPic), array_values($byPic)),
            'errors' => array_map(fn (string $text, int $count): array => ['text' => $text, 'count' => $count], array_slice(array_keys($errors), 0, 5), array_slice(array_values($errors), 0, 5)),
            'tiktok' => [
                'posts' => $posts->count(),
                'views' => (int) $posts->sum('views'),
                'likes' => (int) $posts->sum('likes'),
                'comments' => (int) $posts->sum('comments'),
                'shares' => (int) $posts->sum('shares'),
                'hours' => array_map(fn (array $h, int $i): array => ['hour' => $i, 'posts' => $h['posts'], 'avg' => $h['posts'] > 0 ? (int) round($h['views'] / $h['posts']) : null], $hours, array_keys($hours)),
                'top' => $posts->sortByDesc('views')->take(5)->values()->map(fn (ContentPost $p): array => [
                    'title' => (string) ($p->title ?: 'Tanpa judul'),
                    'url' => $p->url,
                    'views' => (int) $p->views,
                    'likes' => (int) $p->likes,
                    'at' => $p->posted_at->timezone(self::TZ)->toIso8601String(),
                ])->all(),
            ],
            'meta' => $this->metaPerformance($from, $today),
            'insights' => SocialInsightService::status(),
        ];
    }

    /**
     * Performa Instagram, Facebook, dan Threads dari social_insights. Angka yang belum tersedia dibiarkan null.
     *
     * @return array<string, array<string, mixed>>
     */
    private function metaPerformance(CarbonImmutable $from, CarbonImmutable $today): array
    {
        $rows = SocialInsight::query()->whereIn('platform', SocialInsightService::PLATFORMS)
            ->whereBetween('posted_at', [$from->utc(), $today->endOfDay()->utc()])->get();
        $out = [];
        foreach (SocialInsightService::PLATFORMS as $platform) {
            $list = $rows->where('platform', $platform)->values();
            $sum = fn (string $k): ?int => $list->whereNotNull($k)->isEmpty() ? null : (int) $list->sum($k);
            $hours = array_fill(0, 24, ['posts' => 0, 'views' => 0]);
            foreach ($list->whereNotNull('views') as $r) {
                $h = (int) $r->posted_at->timezone(self::TZ)->format('G');
                $hours[$h]['posts']++;
                $hours[$h]['views'] += (int) $r->views;
            }
            $out[$platform] = [
                'posts' => $list->count(),
                'views' => $sum('views'),
                'reach' => $sum('reach'),
                'likes' => $sum('likes'),
                'comments' => $sum('comments'),
                'shares' => $sum('shares'),
                'saves' => $sum('saves'),
                'synced_at' => $list->max('synced_at')?->timezone(self::TZ)->toIso8601String(),
                'hours' => array_map(fn (array $h, int $i): array => ['hour' => $i, 'posts' => $h['posts'], 'avg' => $h['posts'] > 0 ? (int) round($h['views'] / $h['posts']) : null], $hours, array_keys($hours)),
                'top' => $list->sortByDesc(fn (SocialInsight $r): int => (int) ($r->views ?? $r->likes ?? 0))->take(5)->values()->map(fn (SocialInsight $r): array => [
                    'title' => (string) ($r->title ?: 'Tanpa judul'),
                    'url' => $r->url,
                    'views' => $r->views,
                    'likes' => $r->likes,
                    'at' => $r->posted_at?->timezone(self::TZ)->toIso8601String(),
                ])->all(),
            ];
        }

        return $out;
    }
}
