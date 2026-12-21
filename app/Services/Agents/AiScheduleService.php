<?php

namespace App\Services\Agents;

use App\Http\Controllers\SocialScheduleController;
use App\Models\AiSchedulePlan;
use App\Models\AiScheduleSlot;
use App\Models\ContentBrief;
use App\Models\ContentPlannerItem;
use App\Models\ContentPlannerVideo;
use App\Models\ContentPost;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\AiInsightService;
use App\Services\Social\MetaConnectionService;
use App\Services\Social\PostingTimeAdvisor;
use App\Services\Social\SocialPublishService;
use App\Services\Social\ThreadsConnectionService;
use App\Services\Social\ThreadsPublisher;
use App\Services\Social\TikTokPublisher;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Jadwal AI: satu video, AI membuat draf caption dan tanggal serta jam tayang WIB per platform.
 * Tim menyunting dan menyetujui. Setelah disetujui, jadwal masuk ke mesin posting yang sudah ada
 * dengan aturan yang sama persis seperti jadwal manual di Content Planner.
 * AI hanya membuat draf: tidak memposting sendiri dan tidak menerima data pembeli atau HPP.
 */
class AiScheduleService
{
    public const TZ = 'Asia/Jakarta';

    /** Urutan tampil: TikTok dulu karena kanal utama Junso. */
    public const ORDER = [SocialPost::TIKTOK, SocialPost::INSTAGRAM, SocialPost::FACEBOOK, SocialPost::THREADS];

    public const CAPTION_MAX = [
        SocialPost::TIKTOK => 2200,
        SocialPost::INSTAGRAM => 2200,
        SocialPost::FACEBOOK => 5000,
        SocialPost::THREADS => ThreadsPublisher::CAPTION_MAX,
    ];

    /** Gaya caption per platform yang diminta ke AI. */
    private const STYLE = [
        SocialPost::TIKTOK => 'TikTok: hook kuat di kalimat pertama, santai, maksimal 300 karakter, 3 sampai 5 hashtag relevan.',
        SocialPost::INSTAGRAM => 'Instagram Reels: pembuka menarik, 2 sampai 4 kalimat, ajakan jelas, 5 sampai 8 hashtag di akhir.',
        SocialPost::FACEBOOK => 'Facebook Reels: gaya ngobrol, jelas untuk usia 25 tahun ke atas, maksimal 2 hashtag.',
        SocialPost::THREADS => 'Threads: seperti obrolan singkat yang mengundang balasan, maksimal 400 karakter, paling banyak 1 tag topik.',
    ];

    private const HASHTAGS = [
        SocialPost::TIKTOK => '#junso #skincarepria #fyp',
        SocialPost::INSTAGRAM => '#junso #skincarepria #perawatanwajah #reels #skincareindonesia',
        SocialPost::FACEBOOK => '#junso',
        SocialPost::THREADS => '',
    ];

    public function __construct(
        private readonly AiInsightService $ai,
        private readonly PostingTimeAdvisor $advisor,
        private readonly MetaConnectionService $meta,
        private readonly ThreadsConnectionService $threads,
        private readonly TikTokPublisher $tiktok,
    ) {}

    /**
     * Buat draf baru. Draf lama konten yang sama yang belum dijadwalkan dibatalkan agar tidak dobel.
     *
     * @param  list<string>  $platforms
     */
    public function draft(ContentPlannerItem $item, array $platforms, string $startDate, ?User $user, ?int $briefId = null, string $notes = ''): AiSchedulePlan
    {
        $platforms = array_values(array_intersect(SocialPost::PLATFORMS, $platforms));
        if ($platforms === []) {
            throw new RuntimeException('Pilih minimal satu platform.');
        }

        $times = $this->proposeTimes($item, $platforms, $startDate);
        [$captions, $picked, $engine, $summary] = $this->writeCaptions($item, $platforms, $times, $notes);

        return DB::transaction(function () use ($item, $platforms, $times, $captions, $picked, $engine, $summary, $startDate, $user, $briefId, $notes): AiSchedulePlan {
            AiSchedulePlan::query()
                ->where('content_planner_item_id', $item->id)
                ->where('status', AiSchedulePlan::DRAFT)
                ->whereDoesntHave('slots', fn ($q) => $q->where('status', AiScheduleSlot::SCHEDULED))
                ->update(['status' => AiSchedulePlan::CANCELLED]);

            $plan = AiSchedulePlan::query()->create([
                'content_planner_item_id' => $item->id,
                'content_brief_id' => $briefId,
                'status' => AiSchedulePlan::DRAFT,
                'start_date' => $startDate,
                'ai_engine' => $engine,
                'notes' => trim($notes.($summary !== '' ? "\n\nCatatan AI: ".$summary : '')) ?: null,
                'created_by' => $user?->id,
            ]);

            foreach ($platforms as $platform) {
                $slot = $picked[$platform] ?? $times[$platform];
                $plan->slots()->create([
                    'platform' => $platform,
                    'caption' => mb_substr($captions[$platform] ?? '', 0, self::CAPTION_MAX[$platform]),
                    'scheduled_at' => $slot['at']?->utc(),
                    'reason' => $slot['reason'],
                    'status' => AiScheduleSlot::DRAFT,
                ]);
            }

            return $plan->load('slots');
        });
    }

    /**
     * Saran tanggal dan jam per platform dari data views Junso. Bila tanggal awal penuh, dicoba hari berikutnya sampai 7 hari.
     *
     * @param  list<string>  $platforms
     * @return array<string, array{at: CarbonImmutable|null, alternatives: list<string>, reason: string}>
     */
    public function proposeTimes(ContentPlannerItem $item, array $platforms, string $startDate): array
    {
        $out = [];
        $left = $platforms;
        $day = CarbonImmutable::parse($startDate, self::TZ)->startOfDay();
        $today = now(self::TZ)->startOfDay();
        if ($day->lt($today)) {
            $day = $today;
        }

        for ($i = 0; $i < 7 && $left !== []; $i++) {
            $date = $day->addDays($i)->toDateString();
            foreach ($this->advisor->suggest($date, $left, $item->id) as $platform => $s) {
                if ($s['time'] === null) {
                    continue;
                }
                $out[$platform] = [
                    'at' => CarbonImmutable::createFromFormat('Y-m-d H:i', $date.' '.$s['time'], self::TZ),
                    'alternatives' => $s['alternatives'],
                    'reason' => $s['reason'],
                ];
            }
            $left = array_values(array_diff($left, array_keys($out)));
        }

        foreach ($left as $platform) {
            $out[$platform] = ['at' => null, 'alternatives' => [], 'reason' => 'Tidak ada jam kosong dalam 7 hari. Isi tanggal dan jam sendiri.'];
        }

        return $out;
    }

    /**
     * Caption per platform dari AI, plus pilihan jam bila AI memilih jam alternatif. Tanpa AI dipakai templat.
     *
     * @param  list<string>  $platforms
     * @param  array<string, array{at: CarbonImmutable|null, alternatives: list<string>, reason: string}>  $times
     * @return array{0: array<string, string>, 1: array<string, array{at: CarbonImmutable|null, reason: string}>, 2: string, 3: string}
     */
    private function writeCaptions(ContentPlannerItem $item, array $platforms, array $times, string $notes): array
    {
        $context = array_filter([
            'judul' => $item->title,
            'produk' => implode(', ', array_map('strval', (array) $item->products)),
            'hook' => $item->hook,
            'pesan_utama' => $item->key_message,
            'cta' => $item->cta,
            'caption_awal' => $item->caption,
            'naskah' => $item->script_text ? mb_substr((string) $item->script_text, 0, 1500) : null,
            'catatan_tim' => $notes !== '' ? mb_substr($notes, 0, 500) : null,
        ], fn ($v) => $v !== null && $v !== '');

        $options = [];
        foreach ($platforms as $p) {
            $at = $times[$p]['at'];
            $options[$p] = [
                'tanggal' => $at?->toDateString(),
                'jam_utama' => $at?->format('H:i'),
                'jam_alternatif' => $times[$p]['alternatives'],
                'gaya' => self::STYLE[$p],
                'batas_karakter' => self::CAPTION_MAX[$p],
            ];
        }

        $prompt = "Kamu asisten konten Junso, brand perawatan pria Indonesia. Tulis caption terpisah untuk tiap platform dari konten berikut.\n"
            ."Aturan wajib: bahasa Indonesia santai dan sopan; jangan menjanjikan hasil medis, menyembuhkan, permanen, atau hasil instan; jangan menyebut harga modal; jangan mengarang testimoni atau angka.\n"
            ."Jam tayang: pilih jam_utama atau salah satu jam_alternatif untuk tiap platform, jangan membuat jam baru. Jelaskan singkat alasannya.\n"
            .'Konten: '.json_encode($context, JSON_UNESCAPED_UNICODE)."\n"
            .'Platform: '.json_encode($options, JSON_UNESCAPED_UNICODE)."\n"
            .'Balas JSON: {"platform": {"<nama platform>": {"caption": "...", "jam": "HH:MM", "alasan": "..."}}, "catatan": "satu kalimat saran untuk tim"}';

        $raw = null;
        try {
            $raw = $this->ai->promptJson($prompt, 'agent.schedule');
        } catch (Throwable) {
            $raw = null;
        }

        $captions = [];
        $picked = [];
        $fromAi = false;
        foreach ($platforms as $p) {
            $row = is_array($raw['platform'][$p] ?? null) ? $raw['platform'][$p] : [];
            $caption = trim((string) ($row['caption'] ?? ''));
            if ($caption !== '') {
                $fromAi = true;
                $captions[$p] = $caption;
            } else {
                $captions[$p] = $this->templateCaption($item, $p);
            }

            $at = $times[$p]['at'];
            $jam = (string) ($row['jam'] ?? '');
            if ($at !== null && $jam !== '' && $jam !== $at->format('H:i') && in_array($jam, $times[$p]['alternatives'], true)) {
                $picked[$p] = [
                    'at' => CarbonImmutable::createFromFormat('Y-m-d H:i', $at->toDateString().' '.$jam, self::TZ),
                    'reason' => trim('AI memilih jam alternatif: '.mb_substr((string) ($row['alasan'] ?? ''), 0, 300)).' '.$times[$p]['reason'],
                ];
            } elseif (($row['alasan'] ?? '') !== '' && $at !== null) {
                $picked[$p] = ['at' => $at, 'reason' => $times[$p]['reason'].' AI: '.mb_substr((string) $row['alasan'], 0, 300)];
            }
        }

        $summary = $fromAi ? mb_substr(trim((string) ($raw['catatan'] ?? '')), 0, 400) : '';

        return [$captions, $picked, $fromAi ? 'gemini' : 'template', $summary];
    }

    private function templateCaption(ContentPlannerItem $item, string $platform): string
    {
        $base = trim((string) ($item->caption ?: $item->hook ?: $item->title));
        $message = trim((string) $item->key_message);
        $cta = trim((string) ($item->cta ?: 'Cek keranjang kuning atau link di bio.'));

        $text = $platform === SocialPost::THREADS
            ? trim($base.' '.$cta)
            : trim(implode("\n\n", array_filter([$base, $message, $cta]))."\n\n".self::HASHTAGS[$platform]);

        return mb_substr($text, 0, self::CAPTION_MAX[$platform]);
    }

    /** Sunting draf sebelum disetujui. */
    public function updateSlot(AiScheduleSlot $slot, string $caption, string $date, string $time): void
    {
        if ($slot->status !== AiScheduleSlot::DRAFT) {
            throw new RuntimeException('Draf yang sudah dijadwalkan diubah lewat Content Planner.');
        }
        $at = CarbonImmutable::createFromFormat('Y-m-d H:i', $date.' '.$time, self::TZ);
        if ($at === false) {
            throw new RuntimeException('Tanggal atau jam tidak valid.');
        }
        if (mb_strlen($caption) > self::CAPTION_MAX[$slot->platform]) {
            throw new RuntimeException('Caption '.SocialPost::PLATFORM_LABELS[$slot->platform].' maksimal '.self::CAPTION_MAX[$slot->platform].' karakter.');
        }

        $slot->forceFill(['caption' => $caption, 'scheduled_at' => $at->utc()])->save();
    }

    /**
     * Setujui satu draf: dijadwalkan lewat aturan jadwal Content Planner yang sama persis
     * (konten APPROVED, video ada, format, batas harian, jarak antar jadwal, aturan TikTok).
     *
     * @param  array<string, mixed>  $tiktok
     */
    public function approve(AiScheduleSlot $slot, User $user, array $tiktok = []): SocialPost
    {
        if ($slot->status !== AiScheduleSlot::DRAFT) {
            throw new RuntimeException('Draf ini sudah diproses.');
        }
        if ($slot->scheduled_at === null) {
            throw new RuntimeException('Isi tanggal dan jam tayang dulu.');
        }

        $plan = $slot->plan()->with('item')->firstOrFail();
        $local = $slot->scheduled_at->copy()->timezone(self::TZ);
        $payload = [
            'platform' => $slot->platform,
            'date' => $local->format('Y-m-d'),
            'time' => $local->format('H:i'),
            'caption' => (string) $slot->caption,
        ];
        if ($slot->platform === SocialPost::TIKTOK) {
            $payload['tiktok'] = $tiktok;
        }

        $request = Request::create('/', 'POST', $payload);
        $request->setUserResolver(fn () => $user);

        $response = app(SocialScheduleController::class)->store($request, $plan->item, $this->tiktok);
        $postId = (int) ($response->getData(true)['post']['id'] ?? 0);
        $post = SocialPost::query()->findOrFail($postId);

        $slot->forceFill([
            'status' => AiScheduleSlot::SCHEDULED,
            'social_post_id' => $post->id,
            'approved_by' => $user->id,
            'approved_at' => now(),
        ])->save();

        $this->sync($plan->refresh());

        return $post;
    }

    public function reject(AiScheduleSlot $slot): void
    {
        if ($slot->status !== AiScheduleSlot::DRAFT) {
            throw new RuntimeException('Draf yang sudah dijadwalkan dibatalkan lewat Content Planner.');
        }
        $slot->forceFill(['status' => AiScheduleSlot::REJECTED])->save();
        $this->sync($slot->plan()->firstOrFail());
    }

    /**
     * Samakan status rencana dengan mesin posting. Bila tersambung ke brief Asisten Konten,
     * brief ikut naik ke terjadwal lalu tayang begitu platform mengonfirmasi.
     */
    public function sync(AiSchedulePlan $plan): void
    {
        $slots = $plan->slots()->with('post')->get();
        $active = $slots->where('status', '!=', AiScheduleSlot::REJECTED);
        if ($plan->status === AiSchedulePlan::CANCELLED) {
            return;
        }

        $scheduled = $active->where('status', AiScheduleSlot::SCHEDULED);
        $published = $scheduled->filter(fn (AiScheduleSlot $s): bool => $s->post?->status === SocialPost::PUBLISHED);
        $finished = $scheduled->filter(fn (AiScheduleSlot $s): bool => in_array($s->post?->status, [SocialPost::PUBLISHED, SocialPost::CANCELLED, SocialPost::FAILED], true) || $s->post === null);

        $status = AiSchedulePlan::DRAFT;
        if ($active->isNotEmpty() && $scheduled->count() === $active->count()) {
            $status = $finished->count() === $scheduled->count() && $published->isNotEmpty() ? AiSchedulePlan::DONE : AiSchedulePlan::SCHEDULED;
        }
        if ($plan->status !== $status) {
            $plan->forceFill(['status' => $status])->save();
        }

        $brief = $plan->content_brief_id ? ContentBrief::query()->find($plan->content_brief_id) : null;
        if ($brief === null) {
            return;
        }
        if ($brief->status === 'disetujui' && $scheduled->isNotEmpty()) {
            $first = $scheduled->min('scheduled_at');
            $brief->forceFill(['status' => 'terjadwal', 'scheduled_at' => $first])->save();
        }
        if ($brief->status === 'terjadwal' && $published->isNotEmpty()) {
            $firstPost = $published->sortBy(fn (AiScheduleSlot $s) => $s->post?->published_at)->first();
            $brief->forceFill([
                'status' => 'tayang',
                'posted_url' => $firstPost?->post?->post_url ?? $brief->posted_url,
                'posted_at' => $firstPost?->post?->published_at ?? now(),
            ])->save();
        }
    }

    /** Sinkronkan semua rencana yang masih berjalan. Dipanggil scheduler dan tombol Perbarui. */
    public function syncOpen(): int
    {
        $plans = AiSchedulePlan::query()->whereIn('status', [AiSchedulePlan::DRAFT, AiSchedulePlan::SCHEDULED])->get();
        $plans->each(fn (AiSchedulePlan $p) => $this->sync($p));

        return $plans->count();
    }

    /**
     * Tarik views, suka, dan komentar dari platform untuk posting yang sudah tayang.
     * Bila platform menolak, alasannya disimpan dan angka lama tetap dipakai.
     */
    public function refreshStats(AiSchedulePlan $plan): int
    {
        $count = 0;
        foreach ($plan->slots()->with('post')->get() as $slot) {
            $post = $slot->post;
            if ($post === null || $post->status !== SocialPost::PUBLISHED || ($post->remote_post_id ?? '') === '') {
                continue;
            }
            try {
                $stats = $this->fetchStats($post);
                $slot->forceFill($stats + ['stats_checked_at' => now(), 'stats_error' => null])->save();
                $count++;
            } catch (Throwable $e) {
                $slot->forceFill(['stats_checked_at' => now(), 'stats_error' => mb_substr($e->getMessage(), 0, 300)])->save();
            }
        }

        return $count;
    }

    /** @return array{views: int|null, likes: int|null, comments: int|null} */
    private function fetchStats(SocialPost $post): array
    {
        $id = (string) $post->remote_post_id;

        if ($post->platform === SocialPost::TIKTOK) {
            $row = ContentPost::query()->where('platform', 'tiktok')->where('external_id', $id)->first();
            if ($row === null) {
                throw new RuntimeException('Views TikTok muncul setelah sinkron Konten TikTok berikutnya.');
            }

            return ['views' => (int) $row->views, 'likes' => (int) $row->likes, 'comments' => (int) $row->comments];
        }

        if ($post->platform === SocialPost::THREADS) {
            $account = $this->threads->account();
            $json = $this->threads->json(Http::timeout(20)->get(ThreadsConnectionService::API.$id.'/insights', [
                'metric' => 'views,likes,replies',
                'access_token' => $account['token'],
            ]));

            return $this->metrics($json, ['views' => 'views', 'likes' => 'likes', 'comments' => 'replies']);
        }

        $page = $this->meta->page();
        if ($page === null) {
            throw new RuntimeException('Meta belum tersambung.');
        }

        if ($post->platform === SocialPost::INSTAGRAM) {
            $json = $this->meta->json(Http::timeout(20)->get($this->meta->graphUrl($id.'/insights'), [
                'metric' => 'views,likes,comments',
                'access_token' => $page['token'],
            ]));

            return $this->metrics($json, ['views' => 'views', 'likes' => 'likes', 'comments' => 'comments']);
        }

        $json = $this->meta->json(Http::timeout(20)->get($this->meta->graphUrl($id.'/video_insights'), [
            'metric' => 'blue_reels_play_count,post_video_likes_by_reaction_type',
            'access_token' => $page['token'],
        ]));
        $m = $this->metrics($json, ['views' => 'blue_reels_play_count', 'likes' => 'post_video_likes_by_reaction_type', 'comments' => '-']);

        return $m;
    }

    /**
     * @param  array<string, mixed>  $json
     * @param  array<string, string>  $map
     * @return array{views: int|null, likes: int|null, comments: int|null}
     */
    private function metrics(array $json, array $map): array
    {
        $values = [];
        foreach ((array) ($json['data'] ?? []) as $row) {
            $name = (string) ($row['name'] ?? '');
            $value = $row['values'][0]['value'] ?? $row['total_value']['value'] ?? null;
            if (is_array($value)) {
                $value = array_sum(array_map('intval', $value));
            }
            $values[$name] = $value !== null ? (int) $value : null;
        }

        return [
            'views' => $values[$map['views']] ?? null,
            'likes' => $values[$map['likes']] ?? null,
            'comments' => $values[$map['comments']] ?? null,
        ];
    }

    /**
     * Kesiapan tiap platform untuk halaman Jadwal AI.
     *
     * @return array<string, array{ready: bool, account: string|null, note: string|null}>
     */
    public function connections(): array
    {
        $page = $this->meta->page();
        $threads = $this->threads->status();
        $hosting = SocialPublishService::enabledHere();

        return [
            SocialPost::TIKTOK => ['ready' => $this->tiktok->ready(), 'account' => null, 'note' => 'Sebelum audit TikTok selesai, video hanya bisa tayang sebagai Hanya saya.'],
            SocialPost::INSTAGRAM => ['ready' => $this->meta->canPublishInstagram(), 'account' => $page['ig_username'] ?? null, 'note' => null],
            SocialPost::FACEBOOK => ['ready' => $this->meta->canPublishFacebook(), 'account' => $page['name'] ?? null, 'note' => null],
            SocialPost::THREADS => [
                'ready' => $threads['connected'],
                'account' => $threads['username'],
                'note' => $hosting ? null : 'Threads mengambil video dari alamat publik, jadi hanya bisa tayang dari hosting.',
            ],
        ];
    }

    /** Video konten untuk Threads: dibuka lewat tautan bertanda tangan, tanpa login. */
    public function videoFor(SocialPost $post): ContentPlannerVideo
    {
        $video = ContentPlannerVideo::query()->where('content_planner_item_id', $post->content_planner_item_id)->first();
        if ($video === null || ! is_file($video->fullPath()) || ! in_array($post->status, SocialPost::PENDING, true)) {
            abort(404);
        }

        return $video;
    }

    /** Pesan error validasi jadwal dalam satu kalimat. */
    public static function firstError(ValidationException $e): string
    {
        return (string) (collect($e->errors())->flatten()->first() ?? $e->getMessage());
    }
}
