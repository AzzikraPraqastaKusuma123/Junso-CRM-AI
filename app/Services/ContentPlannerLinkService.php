<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\ContentLinkAnalysis;
use App\Models\ContentPlannerItem;
use App\Models\ContentPost;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\AiMarketing\ContentLinkAnalyzer;
use App\Support\PlatformCallGuard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Menyambungkan Jadwal Konten NOT dengan konten yang benar-benar tayang:
 * link postingan terisi sendiri dari Upload Konten atau dari konten Junso yang tersinkron,
 * lalu konten dianalisis AI otomatis 24 jam setelah tayang.
 */
class ContentPlannerLinkService
{
    /** Batas analisis otomatis per hari untuk seluruh jadwal, supaya biaya AI tetap terkendali. */
    public const AUTO_DAILY_LIMIT = 10;

    /** Analisis otomatis menunggu angka terkumpul dulu. */
    public const AUTO_AFTER_HOURS = 24;

    /** Jadwal lebih lama dari ini tidak dicocokkan atau dianalisis otomatis lagi. */
    public const LOOKBACK_DAYS = 14;

    /** Nama platform di Jadwal Konten ke nama platform konten tersinkron. */
    private const PLATFORM_MAP = [
        'TIKTOK' => 'tiktok',
        'INSTAGRAM' => 'instagram',
        'FACEBOOK' => 'facebook',
        'THREADS' => 'threads',
        'YT SHORT' => 'youtube',
        'YOUTUBE' => 'youtube',
    ];

    private const TZ = 'Asia/Jakarta';

    private static bool $ready = false;

    /**
     * Kolom sambungan Jadwal Konten dan analisis sudah ada di database.
     * Bernilai false bila migrasi 000102 belum dijalankan, supaya halaman tetap terbuka.
     * Hanya hasil true yang diingat, jadi fitur langsung aktif begitu migrasi selesai.
     */
    public static function ready(): bool
    {
        if (self::$ready) {
            return true;
        }
        try {
            return self::$ready = Schema::hasColumn('content_planner_items', 'content_post_id')
                && Schema::hasColumn('content_link_analyses', 'content_planner_item_id');
        } catch (Throwable) {
            return false;
        }
    }

    public function __construct(private readonly ContentLinkAnalyzer $analyzer) {}

    /**
     * Isi link postingan yang masih kosong dan sambungkan link ke konten tersinkron.
     *
     * @return array{upload: int, auto: int, linked: int}
     */
    public function syncLinks(): array
    {
        $done = ['upload' => 0, 'auto' => 0, 'linked' => 0];
        if (! self::ready()) {
            return $done;
        }
        $since = CarbonImmutable::now(self::TZ)->subDays(self::LOOKBACK_DAYS)->toDateString();
        $today = CarbonImmutable::now(self::TZ)->toDateString();

        // 1. Dari Upload Konten yang sudah tayang.
        $published = SocialPost::query()->where('status', SocialPost::PUBLISHED)
            ->whereNotNull('content_planner_item_id')->whereNotNull('post_url')->where('post_url', '!=', '')
            ->orderBy('published_at')->get(['content_planner_item_id', 'platform', 'post_url'])
            ->groupBy('content_planner_item_id');
        if ($published->isNotEmpty()) {
            ContentPlannerItem::query()->whereIn('id', $published->keys())->where(fn ($q) => $q->whereNull('post_link')->orWhere('post_link', ''))
                ->get()->each(function (ContentPlannerItem $item) use ($published, &$done): void {
                    /** @var Collection<int, SocialPost> $posts */
                    $posts = $published->get($item->id);
                    $best = $posts->firstWhere('platform', SocialPost::TIKTOK) ?? $posts->first();
                    $item->forceFill(['post_link' => mb_substr((string) $best->post_url, 0, 1000), 'link_source' => 'upload'])->saveQuietly();
                    $done['upload']++;
                });
        }

        $taken = ContentPlannerItem::query()->whereNotNull('content_post_id')->pluck('content_post_id')->all();

        // 2. Link yang diisi orang disambungkan ke konten tersinkron supaya angkanya resmi.
        ContentPlannerItem::query()->whereNull('content_post_id')->whereNotNull('post_link')->where('post_link', '!=', '')
            ->where('post_date', '>=', $since)->get()
            ->each(function (ContentPlannerItem $item) use (&$taken, &$done): void {
                $post = $this->analyzer->syncedPostFor((string) $item->post_link);
                if ($post !== null && ! in_array($post->id, $taken, true)) {
                    $item->forceFill(['content_post_id' => $post->id, 'link_source' => $item->link_source ?? 'manual'])->saveQuietly();
                    $taken[] = $post->id;
                    $done['linked']++;
                }
            });

        // 3. Jadwal tanpa link dicocokkan dengan konten yang tayang di hari dan platform yang sama.
        ContentPlannerItem::query()->where(fn ($q) => $q->whereNull('post_link')->orWhere('post_link', ''))
            ->whereNotNull('post_date')->where('post_date', '>=', $since)->where('post_date', '<=', $today)
            ->orderBy('post_date')->get()
            ->each(function (ContentPlannerItem $item) use (&$taken, &$done): void {
                $post = $this->bestMatch($item, $taken);
                if ($post !== null) {
                    $item->forceFill(['post_link' => mb_substr((string) $post->url, 0, 1000), 'content_post_id' => $post->id, 'link_source' => 'auto'])->saveQuietly();
                    $taken[] = $post->id;
                    $done['auto']++;
                }
            });

        return $done;
    }

    /**
     * Konten tersinkron yang paling cocok dengan satu jadwal: platform sama, tayang di tanggal rencana
     * atau sehari sesudahnya, dan isi caption paling mirip dengan judul, hook, dan caption rencana.
     *
     * @param  list<int>  $taken
     */
    public function bestMatch(ContentPlannerItem $item, array $taken = []): ?ContentPost
    {
        $platforms = $this->platformsOf($item);
        if ($platforms === [] || $item->post_date === null) {
            return null;
        }
        $day = CarbonImmutable::parse($item->post_date->toDateString(), self::TZ);
        $candidates = ContentPost::query()->whereIn('platform', $platforms)
            ->whereNotNull('url')->where('url', '!=', '')
            ->whereBetween('posted_at', [$day->startOfDay()->utc(), $day->addDay()->endOfDay()->utc()])
            ->when($taken !== [], fn ($q) => $q->whereNotIn('id', $taken))
            ->get();
        if ($candidates->isEmpty()) {
            return null;
        }

        $planText = implode(' ', array_filter([$item->title, $item->hook, $item->caption, implode(' ', (array) $item->products)]));
        $scored = $candidates->map(fn (ContentPost $p): array => [
            'post' => $p,
            'score' => $this->similarity($planText, (string) $p->title),
            'same_day' => $p->posted_at?->copy()->setTimezone(self::TZ)->toDateString() === $day->toDateString(),
        ])->sortByDesc(fn (array $r): float => $r['score'] + ($r['same_day'] ? 0.05 : 0))->values();

        $best = $scored->first();
        if ($best['score'] >= 0.2) {
            return $best['post'];
        }

        // Satu-satunya konten di hari itu dan hanya satu jadwal di hari itu: pasti pasangannya.
        $sameDay = $scored->where('same_day', true);
        $plansThatDay = ContentPlannerItem::query()->whereDate('post_date', $day->toDateString())->count();
        if ($sameDay->count() === 1 && $plansThatDay === 1) {
            return $sameDay->first()['post'];
        }

        return null;
    }

    /**
     * Buat analisis otomatis untuk konten yang sudah tayang minimal 24 jam dan belum pernah dianalisis.
     *
     * @return int jumlah analisis yang dibuat
     */
    public function queueAutoAnalyses(): int
    {
        // CRM salinan di laptop tidak memakai kuota AI perusahaan secara otomatis.
        if (PlatformCallGuard::active() || ! self::ready()) {
            return 0;
        }
        $startOfDay = CarbonImmutable::now(self::TZ)->startOfDay()->utc();
        $left = self::AUTO_DAILY_LIMIT - ContentLinkAnalysis::query()->where('auto', true)->where('created_at', '>=', $startOfDay)->count();
        if ($left <= 0) {
            return 0;
        }
        $owner = User::query()->where('role', UserRole::Owner->value)->where('is_active', true)->orderBy('id')->first();
        $since = CarbonImmutable::now(self::TZ)->subDays(self::LOOKBACK_DAYS)->toDateString();
        $cutoff = CarbonImmutable::now(self::TZ)->subHours(self::AUTO_AFTER_HOURS);

        $made = 0;
        $items = ContentPlannerItem::query()->with('contentPost:id,posted_at')
            ->whereNotNull('post_link')->where('post_link', '!=', '')
            ->where('post_date', '>=', $since)
            ->whereDoesntHave('analyses')
            ->orderBy('post_date')->limit(50)->get();
        foreach ($items as $item) {
            if ($made >= $left) {
                break;
            }
            if ($this->postedAt($item)->gt($cutoff)) {
                continue;
            }
            $user = $owner ?? $item->creator;
            if ($user === null) {
                continue;
            }
            try {
                $this->analyzer->createFromPlanner($user, $item, auto: true);
                $made++;
            } catch (Throwable) {
                // Link yang tidak dikenali dilewati; orang tetap bisa menempel link lain dan menganalisis manual.
            }
        }

        return $made;
    }

    /** Ringkasan analisis terakhir tiap jadwal, untuk lencana skor di kartu Jadwal Konten. */
    public function badges(Collection $itemIds): array
    {
        if ($itemIds->isEmpty() || ! self::ready()) {
            return [];
        }
        $latest = ContentLinkAnalysis::query()->whereIn('content_planner_item_id', $itemIds->all())
            ->orderBy('id')->get(['id', 'content_planner_item_id', 'status', 'result'])
            ->keyBy('content_planner_item_id');

        return $latest->map(fn (ContentLinkAnalysis $a): array => [
            'status' => $a->status,
            'skor' => $a->status === ContentLinkAnalysis::DONE ? (int) (($a->result ?? [])['skor'] ?? 0) : null,
            'rencana' => $a->status === ContentLinkAnalysis::DONE ? (($a->result ?? [])['rencana_vs_hasil']['nilai'] ?? null) : null,
        ])->all();
    }

    /** @return list<string> */
    public function platformsOf(ContentPlannerItem $item): array
    {
        $out = [];
        foreach ((array) $item->platforms as $name) {
            $key = self::PLATFORM_MAP[mb_strtoupper(trim((string) $name))] ?? null;
            if ($key !== null) {
                $out[] = $key;
            }
        }

        return array_values(array_unique($out));
    }

    private function postedAt(ContentPlannerItem $item): CarbonImmutable
    {
        if ($item->contentPost?->posted_at !== null) {
            return CarbonImmutable::parse($item->contentPost->posted_at)->setTimezone(self::TZ);
        }
        $time = preg_match('/^(\d{1,2})[.:](\d{2})/', (string) $item->post_time, $m) === 1 ? sprintf('%02d:%02d', min(23, (int) $m[1]), (int) $m[2]) : '23:59';

        return CarbonImmutable::parse($item->post_date->toDateString().' '.$time, self::TZ);
    }

    /** Kemiripan kata, 0 sampai 1, dari kata-kata bermakna minimal 3 huruf. */
    private function similarity(string $a, string $b): float
    {
        $words = fn (string $s): array => array_values(array_unique(array_filter(
            preg_split('/[^\p{L}\p{N}]+/u', Str::lower($s)) ?: [],
            fn (string $w): bool => mb_strlen($w) >= 3 && ! in_array($w, ['dan', 'yang', 'untuk', 'dengan', 'ini', 'itu', 'kamu', 'junso', 'the'], true),
        )));
        $x = $words($a);
        $y = $words($b);
        if ($x === [] || $y === []) {
            return 0.0;
        }
        $common = count(array_intersect($x, $y));

        return $common / min(count($x), count($y));
    }
}
