<?php

namespace App\Services\Agents;

use App\Http\Controllers\SocialScheduleController;
use App\Models\AiSchedulePlan;
use App\Models\AiScheduleSlot;
use App\Models\ContentBrief;
use App\Models\ContentPlannerItem;
use App\Models\ContentPlannerVideo;
use App\Models\ContentPost;
use App\Models\SocialBroadcast;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\AiInsightService;
use App\Services\AiMarketing\VideoStillProcessing;
use App\Services\Assistant\GeminiAssistant;
use App\Services\Social\Broadcast\BroadcastPublishService;
use App\Services\Social\MetaConnectionService;
use App\Services\Social\PostingTimeAdvisor;
use App\Services\Social\SocialPublishService;
use App\Services\Social\ThreadsConnectionService;
use App\Services\Social\ThreadsPublisher;
use App\Services\Social\TikTokPublisher;
use App\Services\Social\UploadRules;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Jadwal AI: video, foto, carousel, atau teks. AI membuat draf caption dan tanggal serta jam tayang WIB
 * per platform. Untuk video, Gemini menonton videonya dulu. Tim menyunting dan menyetujui.
 * Video masuk mesin posting Content Planner dengan aturan yang sama persis seperti jadwal manual;
 * foto, carousel, dan teks masuk mesin postingan umum. AI tidak memposting sendiri dan tidak
 * menerima data pembeli atau HPP.
 */
class AiScheduleService
{
    public const TZ = 'Asia/Jakarta';

    /** Urutan tampil: TikTok dulu karena kanal utama Junso. */
    public const ORDER = [SocialPost::TIKTOK, SocialPost::INSTAGRAM, SocialPost::FACEBOOK, SocialPost::THREADS];

    public const KINDS = ['video', SocialBroadcast::FOTO, SocialBroadcast::CAROUSEL, UploadRules::CAMPURAN, SocialBroadcast::TEKS];

    public const KIND_LABELS = [
        'video' => 'Video',
        SocialBroadcast::FOTO => 'Foto',
        SocialBroadcast::CAROUSEL => 'Carousel',
        UploadRules::CAMPURAN => 'Carousel foto dan video',
        SocialBroadcast::TEKS => 'Teks saja',
    ];

    /** Platform yang menerima tiap jenis postingan. TikTok dan Instagram tidak menerima teks saja. */
    public const KIND_PLATFORMS = [
        'video' => self::ORDER,
        SocialBroadcast::FOTO => self::ORDER,
        SocialBroadcast::CAROUSEL => self::ORDER,
        UploadRules::CAMPURAN => [SocialPost::INSTAGRAM, SocialPost::THREADS],
        SocialBroadcast::TEKS => [SocialPost::FACEBOOK, SocialPost::THREADS],
    ];

    public const CAPTION_MAX = [
        SocialPost::TIKTOK => 2200,
        SocialPost::INSTAGRAM => 2200,
        SocialPost::FACEBOOK => 5000,
        SocialPost::THREADS => ThreadsPublisher::CAPTION_MAX,
    ];

    /** Gaya caption per platform yang diminta ke AI. */
    private const STYLE = [
        SocialPost::TIKTOK => 'TikTok: hook kuat di kalimat pertama, santai, maksimal 300 karakter, 3 sampai 5 hashtag relevan.',
        SocialPost::INSTAGRAM => 'Instagram: pembuka menarik, 2 sampai 4 kalimat, ajakan jelas, 5 sampai 8 hashtag di akhir.',
        SocialPost::FACEBOOK => 'Facebook: gaya ngobrol, jelas untuk usia 25 tahun ke atas, maksimal 2 hashtag.',
        SocialPost::THREADS => 'Threads: seperti obrolan singkat yang mengundang balasan, maksimal 400 karakter, paling banyak 1 tag topik.',
    ];

    private const HASHTAGS = [
        SocialPost::TIKTOK => '#junso #skincarepria #fyp',
        SocialPost::INSTAGRAM => '#junso #skincarepria #perawatanwajah #reels #skincareindonesia',
        SocialPost::FACEBOOK => '#junso',
        SocialPost::THREADS => '',
    ];

    /** Batas waktu Gemini menonton video sebelum caption memakai templat. */
    private const COMPOSE_TIMEOUT_MINUTES = 30;

    public function __construct(
        private readonly AiInsightService $ai,
        private readonly GeminiAssistant $gemini,
        private readonly PostingTimeAdvisor $advisor,
        private readonly MetaConnectionService $meta,
        private readonly ThreadsConnectionService $threads,
        private readonly TikTokPublisher $tiktok,
        private readonly BroadcastPublishService $broadcasts,
        private readonly PostingBellService $bells,
    ) {}

    /**
     * Buat draf baru. Draf lama konten yang sama yang belum dijadwalkan dibatalkan agar tidak dobel.
     *
     * @param  list<string>  $platforms
     * @param  list<string>  $images  path gambar JPEG, atau video untuk carousel campuran
     * @param  array<string, string>  $formats  format per platform: reels, feed, story, langsung, atau draf
     * @param  list<array<string, mixed>>  $mediaMeta  durasi dan ukuran tiap media untuk ditampilkan
     */
    public function draft(?ContentPlannerItem $item, array $platforms, string $startDate, ?User $user, ?int $briefId = null, string $notes = '', string $kind = 'video', array $images = [], string $title = '', array $formats = [], array $mediaMeta = []): AiSchedulePlan
    {
        [$platforms, $slotFormats, $title] = $this->validated($item, $kind, $platforms, $images, $title, $formats);

        $times = $this->proposeTimes($item?->id, $platforms, $startDate);
        $context = $this->context($item, $title, $notes);
        $video = $item !== null ? ContentPlannerVideo::query()->where('content_planner_item_id', $item->id)->first() : null;
        $watchVideo = $kind === 'video' && $video !== null && $this->canUseGeminiMedia();

        if ($watchVideo) {
            $captions = array_combine($platforms, array_map(fn (string $p): string => $this->templateCaption($context, $p), $platforms));
            [$picked, $engine, $summary] = [[], 'template', ''];
        } else {
            $media = in_array($kind, [SocialBroadcast::FOTO, SocialBroadcast::CAROUSEL, UploadRules::CAMPURAN], true) ? $this->imageParts($images) : null;
            [$captions, $picked, $engine, $summary] = $this->writeCaptions($context, $platforms, $times, $media, $kind);
        }

        return DB::transaction(function () use ($item, $platforms, $times, $captions, $picked, $engine, $summary, $startDate, $user, $briefId, $notes, $kind, $images, $title, $watchVideo, $slotFormats, $mediaMeta): AiSchedulePlan {
            if ($item !== null) {
                AiSchedulePlan::query()
                    ->where('content_planner_item_id', $item->id)
                    ->whereIn('status', [AiSchedulePlan::DRAFT, AiSchedulePlan::COMPOSING])
                    ->whereDoesntHave('slots', fn ($q) => $q->where('status', AiScheduleSlot::SCHEDULED))
                    ->update(['status' => AiSchedulePlan::CANCELLED]);
            }

            $plan = AiSchedulePlan::query()->create([
                'content_planner_item_id' => $item?->id,
                'content_brief_id' => $briefId,
                'title' => mb_substr($title, 0, 200),
                'media_kind' => $kind,
                'images' => $images !== [] ? array_values($images) : null,
                'media_meta' => $mediaMeta !== [] ? array_values($mediaMeta) : null,
                'status' => $watchVideo ? AiSchedulePlan::COMPOSING : AiSchedulePlan::DRAFT,
                'status_message' => $watchVideo ? 'Gemini sedang menonton video sebelum menulis caption. Biasanya 1 sampai 3 menit.' : null,
                'start_date' => $startDate,
                'ai_engine' => $engine,
                'notes' => trim($notes.($summary !== '' ? "\n\nCatatan AI: ".$summary : '')) ?: null,
                'created_by' => $user?->id,
            ]);

            foreach ($platforms as $platform) {
                $slot = $picked[$platform] ?? $times[$platform];
                $plan->slots()->create([
                    'platform' => $platform,
                    'format' => $slotFormats[$platform],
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
     * Cek jenis, media, judul, platform, dan format. Dipakai draf AI dan form Buat konten.
     *
     * @param  list<string>  $platforms
     * @param  list<string>  $images
     * @param  array<string, string>  $formats
     * @return array{0: list<string>, 1: array<string, string>, 2: string}
     */
    private function validated(?ContentPlannerItem $item, string $kind, array $platforms, array $images, string $title, array $formats): array
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new RuntimeException('Jenis postingan tidak dikenal.');
        }
        if ($kind === 'video' && $item === null) {
            throw new RuntimeException('Pilih konten Content Planner untuk postingan video.');
        }
        if ($kind === SocialBroadcast::FOTO && count($images) < 1) {
            throw new RuntimeException('Unggah satu foto.');
        }
        $videoCount = count(array_filter($images, fn (string $p): bool => SocialBroadcast::isVideoPath($p)));
        if ($kind === SocialBroadcast::CAROUSEL && (count($images) < 2 || count($images) > 10 || $videoCount > 0)) {
            throw new RuntimeException('Carousel butuh 2 sampai 10 foto.');
        }
        if ($kind === UploadRules::CAMPURAN && (count($images) < 2 || count($images) > 10 || $videoCount === 0)) {
            throw new RuntimeException('Carousel campuran butuh 2 sampai 10 media dengan minimal satu video.');
        }
        $title = trim($title) !== '' ? trim($title) : (string) ($item?->title ?? '');
        if ($title === '') {
            throw new RuntimeException('Isi judul postingan.');
        }

        $wanted = array_values(array_intersect(SocialPost::PLATFORMS, $platforms));
        $platforms = array_values(array_intersect(self::KIND_PLATFORMS[$kind], $wanted));
        if ($platforms === []) {
            throw new RuntimeException($kind === SocialBroadcast::TEKS
                ? 'Postingan teks saja hanya bisa ke Facebook dan Threads. TikTok dan Instagram wajib gambar atau video.'
                : 'Pilih minimal satu platform.');
        }
        $slotFormats = [];
        foreach ($platforms as $platform) {
            $format = (string) ($formats[$platform] ?? '') ?: UploadRules::defaultFormat($kind, $platform);
            if (! in_array($format, UploadRules::formatsFor($kind, $platform), true)) {
                throw new RuntimeException(SocialPost::PLATFORM_LABELS[$platform].' tidak menerima format '.UploadRules::formatLabel($format, $platform).' untuk '.strtolower(self::KIND_LABELS[$kind]).'.');
            }
            $slotFormats[$platform] = $format;
        }

        return [$platforms, $slotFormats, $title];
    }

    /**
     * Draf dari form Buat konten: caption dan jam diisi tim. Jam yang kosong memakai saran jam dari data views Junso.
     *
     * @param  list<string>  $platforms
     * @param  list<string>  $images
     * @param  array<string, string>  $formats
     * @param  list<array<string, mixed>>  $mediaMeta
     * @param  array<string, string>  $captions
     * @param  array<string, CarbonImmutable|null>  $times  jam WIB per platform
     * @param  array<string, string>  $comments  komentar pertama Instagram atau Facebook
     */
    public function draftManual(?ContentPlannerItem $item, string $kind, array $platforms, array $images, string $title, array $formats, array $mediaMeta, array $captions, array $times, array $comments, ?User $user, string $startDate): AiSchedulePlan
    {
        [$platforms, $slotFormats, $title] = $this->validated($item, $kind, $platforms, $images, $title, $formats);
        if ($kind === SocialBroadcast::TEKS) {
            foreach ($platforms as $p) {
                if (trim((string) ($captions[$p] ?? '')) === '') {
                    throw new RuntimeException('Postingan teks saja butuh caption untuk '.SocialPost::PLATFORM_LABELS[$p].'.');
                }
            }
        }
        foreach ($platforms as $p) {
            if (mb_strlen((string) ($captions[$p] ?? '')) > self::CAPTION_MAX[$p]) {
                throw new RuntimeException('Caption '.SocialPost::PLATFORM_LABELS[$p].' maksimal '.self::CAPTION_MAX[$p].' karakter.');
            }
            $comment = trim((string) ($comments[$p] ?? ''));
            if ($comment !== '' && ! UploadRules::canComment($p, $slotFormats[$p])) {
                throw new RuntimeException('Komentar pertama hanya untuk Reels dan Feed Instagram atau Facebook.');
            }
            if (mb_strlen($comment) > UploadRules::COMMENT_MAX) {
                throw new RuntimeException('Komentar pertama maksimal '.UploadRules::COMMENT_MAX.' karakter.');
            }
        }

        $missing = array_values(array_filter($platforms, fn (string $p): bool => ($times[$p] ?? null) === null));
        $proposed = $missing !== [] ? $this->proposeTimes($item?->id, $missing, $startDate) : [];

        return DB::transaction(function () use ($item, $kind, $platforms, $images, $title, $slotFormats, $mediaMeta, $captions, $times, $comments, $user, $startDate, $proposed): AiSchedulePlan {
            $plan = AiSchedulePlan::query()->create([
                'content_planner_item_id' => $item?->id,
                'title' => mb_substr($title, 0, 200),
                'media_kind' => $kind,
                'images' => $images !== [] ? array_values($images) : null,
                'media_meta' => $mediaMeta !== [] ? array_values($mediaMeta) : null,
                'status' => AiSchedulePlan::DRAFT,
                'start_date' => $startDate,
                'ai_engine' => 'manual',
                'created_by' => $user?->id,
            ]);
            foreach ($platforms as $p) {
                $at = $times[$p] ?? ($proposed[$p]['at'] ?? null);
                $comment = trim((string) ($comments[$p] ?? ''));
                $plan->slots()->create([
                    'platform' => $p,
                    'format' => $slotFormats[$p],
                    'caption' => trim((string) ($captions[$p] ?? '')),
                    'first_comment' => $comment !== '' ? $comment : null,
                    'scheduled_at' => $at?->utc(),
                    'reason' => ($times[$p] ?? null) !== null ? 'Jam dipilih tim.' : ($proposed[$p]['reason'] ?? null),
                    'status' => AiScheduleSlot::DRAFT,
                ]);
            }

            return $plan->load('slots');
        });
    }

    /**
     * Tombol Tulis dengan AI: caption per platform dari judul, catatan, dan foto. AI hanya memberi draf yang masih bisa diubah.
     *
     * @param  list<string>  $platforms
     * @param  list<string>  $images  path foto unggahan untuk dilihat AI
     * @return array{captions: array<string, string>, engine: string}
     */
    public function suggestCaptions(string $title, string $notes, string $kind, array $platforms, array $images): array
    {
        $platforms = array_values(array_intersect(self::ORDER, $platforms));
        if ($platforms === []) {
            throw new RuntimeException('Pilih minimal satu platform.');
        }
        $context = $this->context(null, $title, $notes);
        $times = array_fill_keys($platforms, ['at' => null, 'alternatives' => [], 'reason' => '']);
        $media = in_array($kind, [SocialBroadcast::FOTO, SocialBroadcast::CAROUSEL, UploadRules::CAMPURAN], true) ? $this->imageParts($images) : null;
        [$captions, , $engine] = $this->writeCaptions($context, $platforms, $times, $media, $kind);

        return ['captions' => $captions, 'engine' => $engine];
    }

    /**
     * Saran tanggal dan jam per platform dari data views Junso. Bila tanggal awal penuh, dicoba hari berikutnya sampai 7 hari.
     *
     * @param  list<string>  $platforms
     * @return array<string, array{at: CarbonImmutable|null, alternatives: list<string>, reason: string}>
     */
    public function proposeTimes(?int $itemId, array $platforms, string $startDate): array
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
            foreach ($this->advisor->suggest($date, $left, $itemId) as $platform => $s) {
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

    /** @return array<string, string> */
    private function context(?ContentPlannerItem $item, string $title, string $notes): array
    {
        return array_filter([
            'judul' => $title,
            'produk' => $item ? implode(', ', array_map('strval', (array) $item->products)) : null,
            'hook' => $item?->hook,
            'pesan_utama' => $item?->key_message,
            'cta' => $item?->cta,
            'caption_awal' => $item?->caption,
            'naskah' => $item?->script_text ? mb_substr((string) $item->script_text, 0, 1500) : null,
            'catatan_tim' => $notes !== '' ? mb_substr($notes, 0, 500) : null,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /**
     * Caption per platform dari AI, plus pilihan jam bila AI memilih jam alternatif. Tanpa AI dipakai templat.
     *
     * @param  array<string, string>  $context
     * @param  list<string>  $platforms
     * @param  array<string, array{at: CarbonImmutable|null, alternatives: list<string>, reason: string}>  $times
     * @param  list<array<string, mixed>>|null  $media  bagian gambar atau video untuk Gemini
     * @return array{0: array<string, string>, 1: array<string, array{at: CarbonImmutable|null, reason: string}>, 2: string, 3: string, 4: string}
     */
    private function writeCaptions(array $context, array $platforms, array $times, ?array $media, string $kind): array
    {
        $options = [];
        foreach ($platforms as $p) {
            $at = $times[$p]['at'] ?? null;
            $options[$p] = [
                'tanggal' => $at?->toDateString(),
                'jam_utama' => $at?->format('H:i'),
                'jam_alternatif' => $times[$p]['alternatives'] ?? [],
                'gaya' => self::STYLE[$p],
                'batas_karakter' => self::CAPTION_MAX[$p],
            ];
        }

        $mediaNote = match (true) {
            $kind === 'video' && $media !== null => "Tonton video terlampir dulu. Caption harus sesuai isi video yang benar-benar terlihat dan terdengar, bukan hanya naskah. Isi ringkasan_video dengan 2 kalimat isi video.\n",
            $media !== null => "Lihat foto terlampir. Caption harus sesuai isi foto.\n",
            default => '',
        };
        $prompt = "Kamu asisten konten Junso, brand perawatan pria Indonesia. Tulis caption terpisah untuk tiap platform dari konten berikut. Jenis postingan: {$kind}.\n"
            .$mediaNote
            ."Aturan wajib: bahasa Indonesia santai dan sopan; jangan menjanjikan hasil medis, menyembuhkan, permanen, atau hasil instan; jangan menyebut harga modal; jangan mengarang testimoni atau angka.\n"
            ."Jam tayang: pilih jam_utama atau salah satu jam_alternatif untuk tiap platform, jangan membuat jam baru. Jelaskan singkat alasannya.\n"
            .'Konten: '.json_encode($context, JSON_UNESCAPED_UNICODE)."\n"
            .'Platform: '.json_encode($options, JSON_UNESCAPED_UNICODE)."\n"
            .'Balas JSON: {"platform": {"<nama platform>": {"caption": "...", "jam": "HH:MM", "alasan": "..."}}, "catatan": "satu kalimat saran untuk tim", "ringkasan_video": "..."}';

        $raw = null;
        try {
            if ($media !== null) {
                $raw = $this->gemini->structured(
                    'Kamu asisten konten Junso. Balas hanya JSON sesuai skema.',
                    $prompt,
                    $this->captionSchema($platforms),
                    'agent.schedule',
                    2048,
                    null,
                    null,
                    $media,
                )['data'];
            } else {
                $raw = $this->ai->promptJson($prompt, 'agent.schedule');
            }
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
                $captions[$p] = $this->templateCaption($context, $p);
            }

            $at = $times[$p]['at'] ?? null;
            $jam = (string) ($row['jam'] ?? '');
            if ($at !== null && $jam !== '' && $jam !== $at->format('H:i') && in_array($jam, $times[$p]['alternatives'] ?? [], true)) {
                $picked[$p] = [
                    'at' => CarbonImmutable::createFromFormat('Y-m-d H:i', $at->toDateString().' '.$jam, self::TZ),
                    'reason' => trim('AI memilih jam alternatif: '.mb_substr((string) ($row['alasan'] ?? ''), 0, 300)).' '.$times[$p]['reason'],
                ];
            } elseif (($row['alasan'] ?? '') !== '' && $at !== null) {
                $picked[$p] = ['at' => $at, 'reason' => $times[$p]['reason'].' AI: '.mb_substr((string) $row['alasan'], 0, 300)];
            }
        }

        $summary = $fromAi ? mb_substr(trim((string) ($raw['catatan'] ?? '')), 0, 400) : '';
        $videoSummary = $fromAi ? mb_substr(trim((string) ($raw['ringkasan_video'] ?? '')), 0, 600) : '';

        return [$captions, $picked, $fromAi ? ($media !== null ? 'gemini-'.($kind === 'video' ? 'video' : 'foto') : 'gemini') : 'template', $summary, $videoSummary];
    }

    /**
     * @param  list<string>  $platforms
     * @return array<string, mixed>
     */
    private function captionSchema(array $platforms): array
    {
        $row = ['type' => 'OBJECT', 'properties' => [
            'caption' => ['type' => 'STRING'],
            'jam' => ['type' => 'STRING'],
            'alasan' => ['type' => 'STRING'],
        ], 'required' => ['caption']];

        return [
            'type' => 'OBJECT',
            'properties' => [
                'platform' => ['type' => 'OBJECT', 'properties' => array_fill_keys($platforms, $row), 'required' => $platforms],
                'catatan' => ['type' => 'STRING'],
                'ringkasan_video' => ['type' => 'STRING'],
            ],
            'required' => ['platform'],
        ];
    }

    /** @param  array<string, string>  $context */
    private function templateCaption(array $context, string $platform): string
    {
        $base = trim((string) ($context['caption_awal'] ?? $context['hook'] ?? $context['judul'] ?? ''));
        $message = trim((string) ($context['pesan_utama'] ?? ''));
        $cta = trim((string) ($context['cta'] ?? 'Cek keranjang kuning atau link di bio.'));

        $text = $platform === SocialPost::THREADS
            ? trim($base.' '.$cta)
            : trim(implode("\n\n", array_filter([$base, $message, $cta]))."\n\n".self::HASHTAGS[$platform]);

        return mb_substr($text, 0, self::CAPTION_MAX[$platform]);
    }

    private function canUseGeminiMedia(): bool
    {
        return $this->gemini->isConfigured() && $this->gemini->provider() === 'gemini';
    }

    /**
     * Foto dikirim langsung ke Gemini agar caption sesuai isi gambar. Paling banyak 4 foto.
     *
     * @param  list<string>  $images
     * @return list<array<string, mixed>>|null
     */
    private function imageParts(array $images): ?array
    {
        if (! $this->canUseGeminiMedia()) {
            return null;
        }
        $parts = [];
        $photos = array_values(array_filter($images, fn (string $p): bool => ! SocialBroadcast::isVideoPath($p)));
        foreach (array_slice($photos, 0, 4) as $path) {
            if (Storage::disk('local')->exists($path)) {
                $parts[] = ['inlineData' => ['mimeType' => match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
                    'png' => 'image/png',
                    'webp' => 'image/webp',
                    default => 'image/jpeg',
                }, 'data' => base64_encode((string) Storage::disk('local')->get($path))]];
            }
        }

        return $parts !== [] ? $parts : null;
    }

    /**
     * Lanjutkan draf video yang menunggu Gemini menonton videonya. Dipanggil tiap menit.
     * Video besar bisa masih diproses Gemini: dicek lagi menit berikutnya tanpa unggah ulang.
     */
    public function processPending(): int
    {
        $done = 0;
        $plans = AiSchedulePlan::query()->where('status', AiSchedulePlan::COMPOSING)->orderBy('id')->limit(3)->get();
        foreach ($plans as $plan) {
            if ($this->compose($plan)) {
                $done++;
            }
        }

        return $done;
    }

    /** True bila draf selesai disusun, false bila masih menunggu Gemini. */
    public function compose(AiSchedulePlan $plan): bool
    {
        $video = $plan->content_planner_item_id
            ? ContentPlannerVideo::query()->where('content_planner_item_id', $plan->content_planner_item_id)->first()
            : null;
        if ($video === null || ! Storage::disk('local')->exists($video->path)) {
            $this->finishComposing($plan, null, 'Video tidak ditemukan, caption memakai templat.');

            return true;
        }
        if ($plan->created_at !== null && $plan->created_at->lt(now()->subMinutes(self::COMPOSE_TIMEOUT_MINUTES))) {
            $this->finishComposing($plan, null, 'Gemini terlalu lama memproses video, caption memakai templat.');

            return true;
        }

        try {
            $part = $this->videoPart($plan, $video);
        } catch (VideoStillProcessing $e) {
            $plan->forceFill(['status_message' => $e->getMessage()])->save();

            return false;
        } catch (Throwable $e) {
            $this->finishComposing($plan, null, 'AI belum bisa menonton video: '.mb_substr($e->getMessage(), 0, 200).' Caption memakai templat.');

            return true;
        }

        $slots = $plan->slots()->where('status', AiScheduleSlot::DRAFT)->get();
        $platforms = $slots->pluck('platform')->all();
        $times = [];
        foreach ($slots as $slot) {
            $times[$slot->platform] = [
                'at' => $slot->scheduled_at ? CarbonImmutable::instance($slot->scheduled_at->toDateTimeImmutable())->timezone(self::TZ) : null,
                'alternatives' => [],
                'reason' => (string) $slot->reason,
            ];
        }
        $item = $plan->item;
        $result = $this->writeCaptions($this->context($item, (string) $plan->title, ''), $platforms, $times, $part, 'video');
        $this->finishComposing($plan, $result, null);

        return true;
    }

    /**
     * @param  array{0: array<string, string>, 1: array<string, mixed>, 2: string, 3: string, 4: string}|null  $result
     */
    private function finishComposing(AiSchedulePlan $plan, ?array $result, ?string $problem): void
    {
        $engine = 'template';
        $notes = (string) ($plan->notes ?? '');
        $videoSummary = null;
        if ($result !== null) {
            [$captions, , $engine, $summary, $videoSummary] = $result;
            if ($engine !== 'template') {
                foreach ($plan->slots()->where('status', AiScheduleSlot::DRAFT)->get() as $slot) {
                    if (isset($captions[$slot->platform])) {
                        $slot->forceFill(['caption' => mb_substr($captions[$slot->platform], 0, self::CAPTION_MAX[$slot->platform])])->save();
                    }
                }
                if ($summary !== '') {
                    $notes = trim($notes."\n\nCatatan AI: ".$summary);
                }
            } else {
                $problem = 'AI tidak mengirim caption, jadi caption memakai templat.';
            }
        }

        $plan->forceFill([
            'status' => AiSchedulePlan::DRAFT,
            'status_message' => $problem,
            'ai_engine' => $engine,
            'notes' => $notes !== '' ? $notes : null,
            'video_summary' => $videoSummary !== '' ? $videoSummary : null,
        ])->save();

        $this->bells->draftReady($plan->id, $plan->created_by, (string) ($plan->title ?? 'Konten'), $engine !== 'template');
    }

    /** @return list<array<string, mixed>> */
    private function videoPart(AiSchedulePlan $plan, ContentPlannerVideo $video): array
    {
        $expires = $plan->gemini_file_expires_at;
        $fresh = $expires !== null && $expires->gt(now()->addMinutes(5));
        $part = fn (string $mime, string $uri): array => [['fileData' => ['mimeType' => $mime, 'fileUri' => $uri]]];
        $mime = $video->mime ?: 'video/mp4';

        if ($fresh && $plan->gemini_file_uri) {
            return $part($mime, $plan->gemini_file_uri);
        }
        if ($fresh && $plan->gemini_file_name) {
            $state = $this->gemini->geminiFileState($plan->gemini_file_name);
            if ($state['state'] === 'ACTIVE' && $state['uri'] !== '') {
                $plan->forceFill(['gemini_file_uri' => $state['uri']])->save();

                return $part($state['mimeType'] ?: $mime, $state['uri']);
            }
            if ($state['state'] === 'PROCESSING') {
                throw new VideoStillProcessing('Gemini masih memproses video. Dilanjutkan otomatis dalam 1 menit.');
            }
            $plan->forceFill(['gemini_file_uri' => null, 'gemini_file_name' => null, 'gemini_file_expires_at' => null])->save();
            if ($state['state'] === 'FAILED') {
                throw new RuntimeException('Gemini gagal memproses video. Coba unggah ulang dengan format MP4 H.264.');
            }
        }

        $uploaded = $this->gemini->uploadGeminiFile($video->path, $mime, $video->original_name);
        $active = $uploaded['state'] === 'ACTIVE';
        $plan->forceFill([
            'gemini_file_uri' => $active ? $uploaded['uri'] : null,
            'gemini_file_name' => $uploaded['name'],
            'gemini_file_expires_at' => $uploaded['expiresAt'] ? Carbon::parse($uploaded['expiresAt']) : now()->addHours(47),
        ])->save();

        if (! $active) {
            throw new VideoStillProcessing('Video sudah terkirim, Gemini masih memprosesnya. Dilanjutkan otomatis dalam 1 menit.');
        }

        return $part($uploaded['mimeType'] ?: $mime, $uploaded['uri']);
    }

    /** Sunting draf sebelum disetujui. */
    public function updateSlot(AiScheduleSlot $slot, string $caption, string $date, string $time, ?string $firstComment = null, ?string $format = null): void
    {
        if ($slot->status !== AiScheduleSlot::DRAFT) {
            throw new RuntimeException('Draf yang sudah dijadwalkan tidak bisa diubah dari sini.');
        }
        $at = CarbonImmutable::createFromFormat('Y-m-d H:i', $date.' '.$time, self::TZ);
        if ($at === false) {
            throw new RuntimeException('Tanggal atau jam tidak valid.');
        }
        if (mb_strlen($caption) > self::CAPTION_MAX[$slot->platform]) {
            throw new RuntimeException('Caption '.SocialPost::PLATFORM_LABELS[$slot->platform].' maksimal '.self::CAPTION_MAX[$slot->platform].' karakter.');
        }

        $changes = ['caption' => $caption, 'scheduled_at' => $at->utc()];
        if ($format !== null && $format !== '') {
            $kind = (string) $slot->plan()->value('media_kind');
            if (! in_array($format, UploadRules::formatsFor($kind, $slot->platform), true)) {
                throw new RuntimeException('Format '.UploadRules::formatLabel($format, $slot->platform).' tidak tersedia untuk '.SocialPost::PLATFORM_LABELS[$slot->platform].'.');
            }
            $changes['format'] = $format;
        }
        if ($firstComment !== null) {
            $comment = trim($firstComment);
            $finalFormat = $changes['format'] ?? $slot->format;
            if ($comment !== '' && ! UploadRules::canComment($slot->platform, $finalFormat)) {
                throw new RuntimeException('Komentar pertama hanya untuk Reels dan Feed Instagram atau Facebook.');
            }
            if (mb_strlen($comment) > UploadRules::COMMENT_MAX) {
                throw new RuntimeException('Komentar pertama maksimal '.UploadRules::COMMENT_MAX.' karakter.');
            }
            $changes['first_comment'] = $comment !== '' ? $comment : null;
        }

        $slot->forceFill($changes)->save();
    }

    /**
     * Setujui satu draf. Video dijadwalkan lewat aturan jadwal Content Planner yang sama persis
     * (konten APPROVED, video ada, format, batas harian, jarak antar jadwal, aturan TikTok).
     * Foto, carousel, dan teks masuk mesin postingan umum.
     *
     * @param  array<string, mixed>  $tiktok
     */
    public function approve(AiScheduleSlot $slot, User $user, array $tiktok = []): SocialPost|SocialBroadcast
    {
        if ($slot->status !== AiScheduleSlot::DRAFT) {
            throw new RuntimeException('Draf ini sudah diproses.');
        }
        if ($slot->scheduled_at === null) {
            throw new RuntimeException('Isi tanggal dan jam tayang dulu.');
        }

        $plan = $slot->plan()->with('item')->firstOrFail();
        if ($plan->status === AiSchedulePlan::COMPOSING) {
            throw new RuntimeException('AI masih menonton video. Tunggu sampai draf caption selesai.');
        }
        if ($plan->media_kind !== 'video' || in_array($slot->format, ['story', SocialBroadcast::DRAF], true)) {
            return $this->approveBroadcast($slot, $plan, $user, $tiktok);
        }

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

    /** @param  array<string, mixed>  $tiktok */
    private function approveBroadcast(AiScheduleSlot $slot, AiSchedulePlan $plan, User $user, array $tiktok): SocialBroadcast
    {
        $label = SocialPost::PLATFORM_LABELS[$slot->platform];
        if ($slot->scheduled_at->lt(now()->addMinutes(5))) {
            throw new RuntimeException('Jam posting minimal 5 menit dari sekarang.');
        }
        $format = match (true) {
            $slot->format === 'story' => SocialBroadcast::STORY,
            $slot->format === SocialBroadcast::DRAF => SocialBroadcast::DRAF,
            $plan->media_kind === UploadRules::CAMPURAN => SocialBroadcast::CAROUSEL,
            default => $plan->media_kind,
        };
        if (! in_array($format, $this->broadcasts->formatsFor($slot->platform), true)) {
            throw new RuntimeException($label.' tidak menerima postingan '.strtolower(self::KIND_LABELS[$plan->media_kind] ?? $plan->media_kind).' sebagai '.UploadRules::formatLabel($slot->format, $slot->platform).'.');
        }
        $images = $plan->media_kind === 'video' ? [$this->copyVideoForBroadcast($plan)] : $plan->images;
        if ($plan->media_kind === SocialBroadcast::TEKS && trim((string) $slot->caption) === '') {
            throw new RuntimeException('Postingan teks tidak boleh kosong.');
        }

        $settings = null;
        if ($slot->platform === SocialPost::TIKTOK && $format !== SocialBroadcast::DRAF) {
            if (($tiktok['privacy_level'] ?? '') === '') {
                throw new RuntimeException('Pilih siapa yang boleh melihat postingan di TikTok.');
            }
            $settings = [
                'privacy_level' => (string) $tiktok['privacy_level'],
                'allow_comment' => (bool) ($tiktok['allow_comment'] ?? false),
                'brand_organic' => (bool) ($tiktok['brand_organic'] ?? false),
                'brand_content' => (bool) ($tiktok['brand_content'] ?? false),
                'consent_at' => now()->toIso8601String(),
                'consent_by' => $user->id,
            ];
        }

        return DB::transaction(function () use ($slot, $plan, $user, $settings, $format, $images): SocialBroadcast {
            $broadcast = SocialBroadcast::query()->create([
                'kind' => SocialBroadcast::KIND_CONTENT,
                'format' => $format,
                'platform' => $slot->platform,
                'title' => $plan->title,
                'caption' => $slot->caption,
                'images' => $images,
                'scheduled_at' => $slot->scheduled_at,
                'status' => SocialBroadcast::SCHEDULED,
                'tiktok_settings' => $settings,
                'ai_schedule_slot_id' => $slot->id,
                'created_by' => $user->id,
            ]);
            $slot->forceFill([
                'status' => AiScheduleSlot::SCHEDULED,
                'social_broadcast_id' => $broadcast->id,
                'approved_by' => $user->id,
                'approved_at' => now(),
            ])->save();
            $this->sync($plan->refresh());

            return $broadcast;
        });
    }

    /**
     * Story video dan draf TikTok dikirim lewat mesin postingan umum. Video disalin agar tidak ikut
     * terhapus saat video Content Planner dibersihkan setelah Reels tayang.
     */
    private function copyVideoForBroadcast(AiSchedulePlan $plan): string
    {
        $video = $plan->content_planner_item_id !== null
            ? ContentPlannerVideo::query()->where('content_planner_item_id', $plan->content_planner_item_id)->first()
            : null;
        if ($video === null || ! Storage::disk('local')->exists($video->path)) {
            throw new RuntimeException('File video tidak ditemukan. Unggah ulang videonya.');
        }
        $ext = strtolower(pathinfo($video->path, PATHINFO_EXTENSION)) ?: 'mp4';
        $path = 'social-broadcasts/videos/'.now()->format('Ym').'/'.Str::random(32).'.'.$ext;
        Storage::disk('local')->copy($video->path, $path);

        return $path;
    }

    public function reject(AiScheduleSlot $slot): void
    {
        if ($slot->status !== AiScheduleSlot::DRAFT) {
            throw new RuntimeException('Draf yang sudah dijadwalkan tidak bisa ditolak dari sini.');
        }
        $slot->forceFill(['status' => AiScheduleSlot::REJECTED])->save();
        $this->sync($slot->plan()->firstOrFail());
    }

    /** Jadwal posting di mesin posting untuk satu draf: video atau postingan umum. */
    public static function target(AiScheduleSlot $slot): SocialPost|SocialBroadcast|null
    {
        return $slot->post ?? $slot->broadcast;
    }

    /**
     * Samakan status rencana dengan mesin posting. Bila tersambung ke brief Asisten Konten,
     * brief ikut naik ke terjadwal lalu tayang begitu platform mengonfirmasi.
     */
    public function sync(AiSchedulePlan $plan): void
    {
        if (in_array($plan->status, [AiSchedulePlan::CANCELLED, AiSchedulePlan::COMPOSING], true)) {
            return;
        }
        $slots = $plan->slots()->with(['post', 'broadcast'])->get();
        $active = $slots->where('status', '!=', AiScheduleSlot::REJECTED);

        $scheduled = $active->where('status', AiScheduleSlot::SCHEDULED);
        $statusOf = fn (AiScheduleSlot $s): ?string => self::target($s)?->status;
        $published = $scheduled->filter(fn (AiScheduleSlot $s): bool => $statusOf($s) === 'published');
        $finished = $scheduled->filter(fn (AiScheduleSlot $s): bool => in_array($statusOf($s), ['published', 'cancelled', 'failed', null], true));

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
            $brief->forceFill(['status' => 'terjadwal', 'scheduled_at' => $scheduled->min('scheduled_at')])->save();
        }
        if ($brief->status === 'terjadwal' && $published->isNotEmpty()) {
            $first = self::target($published->sortBy(fn (AiScheduleSlot $s) => self::target($s)?->published_at)->first());
            $brief->forceFill([
                'status' => 'tayang',
                'posted_url' => $first?->post_url ?? $brief->posted_url,
                'posted_at' => $first?->published_at ?? now(),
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
        foreach ($plan->slots()->with(['post', 'broadcast'])->get() as $slot) {
            $target = self::target($slot);
            if ($target === null || $target->status !== 'published' || ($target->remote_post_id ?? '') === '') {
                continue;
            }
            try {
                $stats = $this->fetchStats($target);
                $slot->forceFill($stats + ['stats_checked_at' => now(), 'stats_error' => null])->save();
                $count++;
            } catch (Throwable $e) {
                $slot->forceFill(['stats_checked_at' => now(), 'stats_error' => mb_substr($e->getMessage(), 0, 300)])->save();
            }
        }

        return $count;
    }

    /** @return array{views: int|null, likes: int|null, comments: int|null} */
    private function fetchStats(Model $target): array
    {
        $id = (string) $target->getAttribute('remote_post_id');
        $platform = (string) $target->getAttribute('platform');
        $isVideo = $target instanceof SocialPost;

        if ($platform === SocialPost::TIKTOK) {
            $row = ContentPost::query()->where('platform', 'tiktok')->where('external_id', $id)->first();
            if ($row === null) {
                throw new RuntimeException('Views TikTok muncul setelah sinkron Konten TikTok berikutnya.');
            }

            return ['views' => (int) $row->views, 'likes' => (int) $row->likes, 'comments' => (int) $row->comments];
        }

        if ($platform === SocialPost::THREADS) {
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

        if ($platform === SocialPost::INSTAGRAM) {
            $json = $this->meta->json(Http::timeout(20)->get($this->meta->graphUrl($id.'/insights'), [
                'metric' => 'views,likes,comments',
                'access_token' => $page['token'],
            ]));

            return $this->metrics($json, ['views' => 'views', 'likes' => 'likes', 'comments' => 'comments']);
        }

        if (! $isVideo) {
            $json = $this->meta->json(Http::timeout(20)->get($this->meta->graphUrl($id), [
                'fields' => 'reactions.summary(true).limit(0),comments.summary(true).limit(0)',
                'access_token' => $page['token'],
            ]));

            return [
                'views' => null,
                'likes' => isset($json['reactions']['summary']['total_count']) ? (int) $json['reactions']['summary']['total_count'] : null,
                'comments' => isset($json['comments']['summary']['total_count']) ? (int) $json['comments']['summary']['total_count'] : null,
            ];
        }

        $json = $this->meta->json(Http::timeout(20)->get($this->meta->graphUrl($id.'/video_insights'), [
            'metric' => 'blue_reels_play_count,post_video_likes_by_reaction_type',
            'access_token' => $page['token'],
        ]));

        return $this->metrics($json, ['views' => 'blue_reels_play_count', 'likes' => 'post_video_likes_by_reaction_type', 'comments' => '-']);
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
            SocialPost::TIKTOK => ['ready' => $this->tiktok->ready(), 'account' => null, 'note' => 'TikTok: sebelum audit selesai, postingan hanya tampil Hanya saya. Foto TikTok butuh domain hosting yang sudah diverifikasi di TikTok.'],
            SocialPost::INSTAGRAM => ['ready' => $this->meta->canPublishInstagram(), 'account' => $page['ig_username'] ?? null, 'note' => null],
            SocialPost::FACEBOOK => ['ready' => $this->meta->canPublishFacebook(), 'account' => $page['name'] ?? null, 'note' => null],
            SocialPost::THREADS => [
                'ready' => $threads['connected'],
                'account' => $threads['username'],
                'note' => $hosting ? null : 'Threads dan semua foto diambil platform dari alamat publik, jadi hanya bisa tayang dari hosting.',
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
