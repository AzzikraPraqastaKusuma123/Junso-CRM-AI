<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\ContentPlannerItem;
use App\Models\ContentPlannerLog;
use App\Models\ContentPlannerVideo;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\Social\FacebookPublisher;
use App\Services\Social\InstagramPublisher;
use App\Services\Social\MetaConnectionService;
use App\Services\Social\PostingTimeAdvisor;
use App\Services\Social\SocialErrorHint;
use App\Services\Social\SocialPublishService;
use App\Services\Social\ThreadsConnectionService;
use App\Services\Social\ThreadsPublisher;
use App\Services\Social\TikTokPublisher;
use App\Services\TikTokContentService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Jadwal posting otomatis per konten di Content Planner: satu video, jam berbeda per platform.
 * Melihat: semua staf NOT. Mengubah: Owner atau Karyawan berizin "Buat jadwal konten".
 */
class SocialScheduleController extends Controller
{
    private const TZ = 'Asia/Jakarta';

    private const VIDEO_MAX_BYTES = 200 * 1024 * 1024;

    private const VIDEO_EXTENSIONS = ['mp4', 'mov', 'webm'];

    /** Instagram dan Facebook menerima MP4 atau MOV. */
    private const META_EXTENSIONS = ['mp4', 'mov'];

    private const INSTAGRAM_MAX_SECONDS = 900;

    /** Jarak minimal antar slot waktu untuk konten & platform yang sama sesuai aturan API. */
    private const MIN_SAME_PLATFORM_GAP_MINUTES = 15;

    private const CAPTION_MAX = [
        SocialPost::INSTAGRAM => 2200,
        SocialPost::FACEBOOK => 5000,
        SocialPost::TIKTOK => 2200,
        SocialPost::THREADS => ThreadsPublisher::CAPTION_MAX,
    ];

    public const STATUS_LABELS = [
        SocialPost::SCHEDULED => 'Terjadwal',
        SocialPost::PUBLISHING => 'Sedang diunggah',
        SocialPost::PREPARED => 'Disiapkan, tayang tepat jam',
        SocialPost::PROCESSING => 'Diproses platform',
        SocialPost::PUBLISHED => 'Tayang',
        SocialPost::FAILED => 'Gagal',
        SocialPost::CANCELLED => 'Dibatalkan',
    ];

    /**
     * Jadwal posting per konten, ringkas, untuk tanda di kalender dan daftar Content Planner.
     * Jadwal yang dibatalkan tidak ikut ditampilkan.
     */
    public function summary(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'string', 'max:6000'],
        ]);

        $ids = collect(explode(',', (string) $validated['ids']))
            ->map(fn (string $id): int => (int) trim($id))
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->take(500)
            ->values();

        $posts = SocialPost::query()
            ->whereIn('content_planner_item_id', $ids)
            ->where('status', '!=', SocialPost::CANCELLED)
            ->orderBy('scheduled_at')
            ->get(['content_planner_item_id', 'platform', 'scheduled_at', 'status']);

        $items = [];
        foreach ($posts as $post) {
            $at = $post->scheduled_at?->timezone(self::TZ);
            $items[$post->content_planner_item_id][] = [
                'platform' => $post->platform,
                'label' => $post->label(),
                'date' => $at?->format('Y-m-d'),
                'time' => $at?->format('H.i'),
                'status' => $post->status,
                'status_label' => self::STATUS_LABELS[$post->status] ?? $post->status,
            ];
        }

        return response()->json(['items' => (object) $items]);
    }

    public function show(
        Request $request,
        ContentPlannerItem $contentPlannerItem,
        MetaConnectionService $meta,
        TikTokContentService $tiktokContent,
    ): JsonResponse {
        $item = $contentPlannerItem;
        $video = ContentPlannerVideo::query()->where('content_planner_item_id', $item->id)->first();
        $page = $meta->page();
        $tiktokStatus = $tiktokContent->status();

        return response()->json([
            'item' => [
                'id' => $item->id,
                'title' => $item->title,
                'approved' => $item->approval_status === 'APPROVED',
                'caption' => $item->caption,
                'post_date' => $item->post_date?->format('Y-m-d'),
                'post_time' => $item->post_time,
                'platforms' => collect(SocialPost::PLANNER_NAMES)
                    ->filter(fn (string $name): bool => in_array($name, (array) $item->platforms, true))
                    ->keys()
                    ->values()
                    ->all(),
            ],
            'can_edit' => $this->canEdit($request->user()),
            'today' => now(self::TZ)->toDateString(),
            'video' => $video !== null ? $this->presentVideo($video) : null,
            'posts' => SocialPost::query()
                ->where('content_planner_item_id', $item->id)
                ->orderBy('scheduled_at')
                ->get()
                ->map(fn (SocialPost $p): array => $this->presentPost($p))
                ->values()
                ->all(),
            'connections' => [
                SocialPost::INSTAGRAM => [
                    'ready' => $meta->canPublishInstagram(),
                    'account' => $page['ig_username'] ?? null,
                ],
                SocialPost::FACEBOOK => [
                    'ready' => $meta->canPublishFacebook(),
                    'account' => $page['name'] ?? null,
                ],
                SocialPost::TIKTOK => [
                    'ready' => $tiktokContent->canPublish(),
                    'account' => $tiktokStatus['display_name'] ?? null,
                ],
                SocialPost::THREADS => [
                    'ready' => app(ThreadsConnectionService::class)->isConnected(),
                    'account' => app(ThreadsConnectionService::class)->status()['username'] ?? null,
                ],
            ],
            'publish_enabled_here' => SocialPublishService::enabledHere(),
            'limits' => [
                'video_max_mb' => (int) (self::VIDEO_MAX_BYTES / 1024 / 1024),
                'facebook_min_seconds' => FacebookPublisher::MIN_SECONDS,
                'facebook_max_seconds' => FacebookPublisher::MAX_SECONDS,
                'instagram_max_seconds' => self::INSTAGRAM_MAX_SECONDS,
                'instagram_max_width' => InstagramPublisher::MAX_WIDTH,
                'facebook_min_short_side' => FacebookPublisher::MIN_SHORT_SIDE,
                'facebook_min_long_side' => FacebookPublisher::MIN_LONG_SIDE,
                'facebook_native_max_days' => FacebookPublisher::NATIVE_SCHEDULE_MAX_DAYS,
                'facebook_schedule_min_minutes' => (int) (FacebookPublisher::SCHEDULE_MIN_SECONDS / 60),
                'facebook_prepare_minutes' => 60,
                'instagram_prepare_minutes' => 30,
                'instagram_container_ttl_hours' => 24,
                'tiktok_init_per_minute' => TikTokPublisher::INIT_RATE_PER_MINUTE,
                'min_same_platform_gap_minutes' => self::MIN_SAME_PLATFORM_GAP_MINUTES,
                'daily_limit' => [
                    SocialPost::INSTAGRAM => InstagramPublisher::DAILY_LIMIT,
                    SocialPost::FACEBOOK => FacebookPublisher::DAILY_LIMIT,
                    SocialPost::TIKTOK => TikTokPublisher::DAILY_LIMIT,
                    SocialPost::THREADS => ThreadsPublisher::DAILY_LIMIT,
                ],
                'caption_max' => self::CAPTION_MAX,
            ],
        ]);
    }

    public function suggest(Request $request, ContentPlannerItem $contentPlannerItem, PostingTimeAdvisor $advisor): JsonResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'platforms' => ['required', 'array', 'min:1'],
            'platforms.*' => [Rule::in(SocialPost::PLATFORMS)],
        ]);

        return response()->json([
            'suggestions' => $advisor->suggest($data['date'], array_values(array_unique($data['platforms'])), $contentPlannerItem->id),
        ]);
    }

    public function tiktokCreator(TikTokPublisher $tiktok): JsonResponse
    {
        if (! $tiktok->ready()) {
            return response()->json(['message' => 'Akun TikTok belum tersambung dengan izin posting. Administrator perlu mengaktifkan posting TikTok di Setelan API lalu menyambungkan ulang akun.'], 422);
        }

        try {
            return response()->json(['creator' => $tiktok->creatorInfo()]);
        } catch (Throwable $e) {
            return response()->json(['message' => 'TikTok: '.$e->getMessage()], 422);
        }
    }

    public function video(ContentPlannerItem $contentPlannerItem): BinaryFileResponse
    {
        $video = ContentPlannerVideo::query()->where('content_planner_item_id', $contentPlannerItem->id)->firstOrFail();
        abort_unless(is_file($video->fullPath()), 404);

        return response()->file($video->fullPath(), [
            'Content-Type' => $video->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /** Unggah video bertahap agar video sampai 200 MB lolos walau batas upload PHP kecil. */
    public function uploadChunk(Request $request, ContentPlannerItem $contentPlannerItem): JsonResponse
    {
        $validated = $request->validate([
            'upload_id' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{8,64}$/'],
            'chunk_index' => ['required', 'integer', 'min:0', 'max:400'],
            'total_chunks' => ['required', 'integer', 'min:1', 'max:400'],
            'file_name' => ['required', 'string', 'max:191'],
            'file_mime' => ['nullable', 'string', 'max:80'],
            'duration' => ['nullable', 'numeric', 'min:0', 'max:86400'],
            'width' => ['nullable', 'integer', 'min:0', 'max:20000'],
            'height' => ['nullable', 'integer', 'min:0', 'max:20000'],
            'chunk' => ['required', 'file'],
        ]);

        $item = $contentPlannerItem;
        $ext = strtolower(pathinfo((string) $validated['file_name'], PATHINFO_EXTENSION));
        if (! in_array($ext, self::VIDEO_EXTENSIONS, true)) {
            return response()->json(['message' => 'Format video harus MP4, MOV, atau WebM.'], 422);
        }
        if (SocialPost::query()->where('content_planner_item_id', $item->id)->whereIn('status', [SocialPost::PUBLISHING, SocialPost::PROCESSING])->exists()) {
            return response()->json(['message' => 'Video sedang diunggah ke platform. Tunggu sampai selesai sebelum mengganti video.'], 422);
        }

        $idx = (int) $validated['chunk_index'];
        $total = (int) $validated['total_chunks'];
        if ($idx >= $total) {
            return response()->json(['message' => 'Urutan potongan file tidak valid.'], 422);
        }

        $userId = (int) $request->user()->id;
        $chunkDir = "social-videos/chunks/{$userId}/{$validated['upload_id']}";
        $disk = Storage::disk('local');
        $disk->makeDirectory($chunkDir);
        /** @var UploadedFile $chunk */
        $chunk = $validated['chunk'];
        $disk->putFileAs($chunkDir, $chunk, "{$idx}.part");

        $totalSize = 0;
        for ($i = 0; $i < $total; $i++) {
            if (! $disk->exists("{$chunkDir}/{$i}.part")) {
                return response()->json(['complete' => false, 'chunk_index' => $idx]);
            }
            $totalSize += $disk->size("{$chunkDir}/{$i}.part");
        }
        if ($totalSize > self::VIDEO_MAX_BYTES) {
            $disk->deleteDirectory($chunkDir);

            return response()->json(['message' => 'Ukuran video maksimal 200 MB.'], 422);
        }

        $duration = isset($validated['duration']) ? (float) $validated['duration'] : null;
        $fbProblem = $this->facebookDurationProblem($duration);
        if ($fbProblem !== null && SocialPost::query()->where('content_planner_item_id', $item->id)->where('platform', SocialPost::FACEBOOK)->where('status', SocialPost::SCHEDULED)->exists()) {
            $disk->deleteDirectory($chunkDir);

            return response()->json(['message' => $fbProblem.' Batalkan dulu jadwal Facebook konten ini atau pakai video yang lebih pendek.'], 422);
        }

        $relative = "social-videos/{$item->id}/".Str::random(32).'.'.$ext;
        $disk->makeDirectory("social-videos/{$item->id}");
        $out = fopen($disk->path($relative), 'wb');
        if ($out === false) {
            return response()->json(['message' => 'Gagal menyusun file video di server.'], 500);
        }
        try {
            for ($i = 0; $i < $total; $i++) {
                $in = fopen($disk->path("{$chunkDir}/{$i}.part"), 'rb');
                if ($in !== false) {
                    stream_copy_to_stream($in, $out);
                    fclose($in);
                }
            }
        } finally {
            fclose($out);
            $disk->deleteDirectory($chunkDir);
        }

        $mime = @mime_content_type($disk->path($relative)) ?: '';
        if (! str_starts_with($mime, 'video/')) {
            $mime = match ($ext) {
                'mov' => 'video/quicktime',
                'webm' => 'video/webm',
                default => 'video/mp4',
            };
        }

        $old = ContentPlannerVideo::query()->where('content_planner_item_id', $item->id)->first();
        $name = preg_replace('/[^\pL\pN._ -]+/u', '-', basename((string) $validated['file_name'])) ?: 'video.'.$ext;
        $video = ContentPlannerVideo::query()->updateOrCreate(
            ['content_planner_item_id' => $item->id],
            [
                'path' => $relative,
                'original_name' => Str::limit($name, 180, ''),
                'mime' => $mime,
                'size' => (int) filesize($disk->path($relative)),
                'duration_seconds' => $duration,
                'width' => $validated['width'] ?? null,
                'height' => $validated['height'] ?? null,
                'uploaded_by' => $userId,
            ],
        );
        if ($old !== null && $old->path !== $relative) {
            $disk->delete($old->path);
        }

        $this->log($request->user(), $item, 'video_upload', 'Video posting diunggah: '.$video->original_name);

        return response()->json(['complete' => true, 'video' => $this->presentVideo($video)]);
    }

    public function destroyVideo(Request $request, ContentPlannerItem $contentPlannerItem): JsonResponse
    {
        $item = $contentPlannerItem;
        if (SocialPost::query()->where('content_planner_item_id', $item->id)->whereIn('status', SocialPost::PENDING)->exists()) {
            return response()->json(['message' => 'Masih ada jadwal posting yang berjalan. Batalkan jadwalnya dulu sebelum menghapus video.'], 422);
        }

        $video = ContentPlannerVideo::query()->where('content_planner_item_id', $item->id)->first();
        if ($video !== null) {
            Storage::disk('local')->delete($video->path);
            $video->delete();
            $this->log($request->user(), $item, 'video_delete', 'Video posting dihapus.');
        }

        return response()->json(['ok' => true]);
    }

    public function store(Request $request, ContentPlannerItem $contentPlannerItem, TikTokPublisher $tiktok): JsonResponse
    {
        $item = $contentPlannerItem;
        $data = $this->validatePost($request, $item, $tiktok, null);

        if ($problem = $this->slotConflictProblem($item, $data['platform'], $data['scheduled_at'], null)) {
            throw ValidationException::withMessages(['time' => $problem]);
        }

        $post = SocialPost::query()->create($data + [
            'content_planner_item_id' => $item->id,
            'status' => SocialPost::SCHEDULED,
            'created_by' => $request->user()->id,
            'updated_by' => $request->user()->id,
        ]);

        if ($item->status !== 'POSTED') {
            $item->forceFill(['status' => 'SCHEDULE POST', 'updated_by' => $request->user()->id])->save();
        }
        $this->log($request->user(), $item, 'post_schedule', 'Jadwal posting '.$post->label().' '.$post->scheduled_at->timezone(self::TZ)->format('d/m/Y H:i').' WIB');

        return response()->json(['post' => $this->presentPost($post)], 201);
    }

    public function update(Request $request, ContentPlannerItem $contentPlannerItem, SocialPost $socialPost, TikTokPublisher $tiktok, SocialPublishService $publisher): JsonResponse
    {
        $this->assertBelongs($contentPlannerItem, $socialPost);
        if (! $socialPost->isEditable()) {
            return response()->json(['message' => 'Jadwal yang sedang diunggah atau sudah tayang tidak bisa diubah.'], 422);
        }

        $data = $this->validatePost($request, $contentPlannerItem, $tiktok, $socialPost);
        unset($data['platform']);

        if ($problem = $this->slotConflictProblem($contentPlannerItem, $socialPost->platform, $data['scheduled_at'], $socialPost->id)) {
            return response()->json(['message' => $problem, 'errors' => ['time' => [$problem]]], 422);
        }

        // Video yang sudah disiapkan di Meta dilepas dulu, lalu disiapkan ulang sesuai jam baru.
        // Selama dilepas statusnya tetap terkunci agar mesin posting tidak menyiapkannya lagi.
        if ($socialPost->status === SocialPost::PREPARED && ($error = $publisher->releasePrepared($socialPost, SocialPost::PUBLISHING)) !== null) {
            return response()->json(['message' => $error], 422);
        }

        $socialPost->refresh()->forceFill($data + [
            'status' => SocialPost::SCHEDULED,
            'last_error' => null,
            'external_id' => null,
            'started_at' => null,
            'updated_by' => $request->user()->id,
        ])->save();

        $this->log($request->user(), $contentPlannerItem, 'post_reschedule', 'Jadwal posting '.$socialPost->label().' diubah ke '.$socialPost->scheduled_at->timezone(self::TZ)->format('d/m/Y H:i').' WIB');

        return response()->json(['post' => $this->presentPost($socialPost)]);
    }

    public function cancel(Request $request, ContentPlannerItem $contentPlannerItem, SocialPost $socialPost, SocialPublishService $publisher): JsonResponse
    {
        $this->assertBelongs($contentPlannerItem, $socialPost);

        // Video yang sudah disiapkan di Meta dibatalkan juga di Meta agar tidak ikut tayang.
        if ($socialPost->status === SocialPost::PREPARED) {
            if (($error = $publisher->releasePrepared($socialPost, SocialPost::CANCELLED)) !== null) {
                return response()->json(['message' => $error], 422);
            }
            $socialPost->forceFill(['updated_by' => $request->user()->id])->save();
            $cancelled = 1;
        } else {
            $cancelled = SocialPost::query()
                ->whereKey($socialPost->id)
                ->whereIn('status', [SocialPost::SCHEDULED, SocialPost::FAILED])
                ->update(['status' => SocialPost::CANCELLED, 'updated_by' => $request->user()->id]);
        }
        if ($cancelled !== 1) {
            return response()->json(['message' => 'Jadwal ini sudah mulai diunggah atau sudah tayang, jadi tidak bisa dibatalkan dari CRM.'], 422);
        }

        $this->log($request->user(), $contentPlannerItem, 'post_cancel', 'Jadwal posting '.$socialPost->label().' dibatalkan.');

        return response()->json(['post' => $this->presentPost($socialPost->refresh())]);
    }

    public function retry(Request $request, ContentPlannerItem $contentPlannerItem, SocialPost $socialPost): JsonResponse
    {
        $this->assertBelongs($contentPlannerItem, $socialPost);
        if ($socialPost->status !== SocialPost::FAILED) {
            return response()->json(['message' => 'Hanya jadwal yang gagal yang bisa dicoba lagi.'], 422);
        }

        $targetAt = CarbonImmutable::instance(($socialPost->scheduled_at->isPast() ? now()->addMinute() : $socialPost->scheduled_at)->toDateTimeImmutable())->utc();
        if ($problem = $this->slotConflictProblem($contentPlannerItem, $socialPost->platform, $targetAt, $socialPost->id)) {
            return response()->json(['message' => $problem], 422);
        }

        $socialPost->forceFill([
            'status' => SocialPost::SCHEDULED,
            'scheduled_at' => $targetAt,
            'last_error' => null,
            'external_id' => null,
            'updated_by' => $request->user()->id,
        ])->save();

        $this->log($request->user(), $contentPlannerItem, 'post_retry', 'Posting '.$socialPost->label().' dicoba lagi.');

        return response()->json(['post' => $this->presentPost($socialPost)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePost(Request $request, ContentPlannerItem $item, TikTokPublisher $tiktok, ?SocialPost $existing): array
    {
        $platform = $existing?->platform ?? (string) $request->input('platform');

        $rules = [
            'platform' => [$existing ? 'nullable' : 'required', Rule::in(SocialPost::PLATFORMS)],
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
            'caption' => ['nullable', 'string', 'max:'.(self::CAPTION_MAX[$platform] ?? 2200)],
        ];
        if ($platform === SocialPost::TIKTOK) {
            $rules += [
                'tiktok.privacy_level' => ['required', 'string', 'max:40'],
                'tiktok.allow_comment' => ['boolean'],
                'tiktok.allow_duet' => ['boolean'],
                'tiktok.allow_stitch' => ['boolean'],
                'tiktok.brand_organic' => ['boolean'],
                'tiktok.brand_content' => ['boolean'],
                'tiktok.consent' => ['accepted'],
            ];
        }

        $data = $request->validate($rules, [
            'tiktok.privacy_level.required' => 'Pilih siapa yang boleh menonton video di TikTok.',
            'tiktok.consent.accepted' => 'Centang persetujuan Music Usage Confirmation TikTok.',
            'caption.max' => 'Caption terlalu panjang untuk '.(SocialPost::PLATFORM_LABELS[$platform] ?? 'platform ini').'.',
        ]);

        if ($item->approval_status !== 'APPROVED') {
            throw ValidationException::withMessages(['platform' => 'Konten harus disetujui (APPROVED) dulu sebelum dijadwalkan posting otomatis.']);
        }

        $video = ContentPlannerVideo::query()->where('content_planner_item_id', $item->id)->first();
        if ($video === null) {
            throw ValidationException::withMessages(['platform' => 'Unggah video konten ini dulu.']);
        }
        if (in_array($platform, [SocialPost::INSTAGRAM, SocialPost::FACEBOOK, SocialPost::THREADS], true) && ! in_array($video->extension(), self::META_EXTENSIONS, true)) {
            throw ValidationException::withMessages(['platform' => SocialPost::PLATFORM_LABELS[$platform].' hanya menerima video MP4 atau MOV.']);
        }
        if ($platform === SocialPost::FACEBOOK && ($problem = $this->facebookDurationProblem($video->duration_seconds)) !== null) {
            throw ValidationException::withMessages(['platform' => $problem]);
        }
        if ($platform === SocialPost::INSTAGRAM && $video->duration_seconds !== null && ($video->duration_seconds < 3 || $video->duration_seconds > self::INSTAGRAM_MAX_SECONDS)) {
            throw ValidationException::withMessages(['platform' => 'Reels Instagram hanya untuk video 3 detik sampai 15 menit.']);
        }
        if ($platform === SocialPost::FACEBOOK && ($problem = $this->facebookSizeProblem($video->width, $video->height)) !== null) {
            throw ValidationException::withMessages(['platform' => $problem]);
        }
        if ($platform === SocialPost::INSTAGRAM && $video->width !== null && $video->width > InstagramPublisher::MAX_WIDTH) {
            throw ValidationException::withMessages(['platform' => 'Lebar video Reels Instagram maksimal '.InstagramPublisher::MAX_WIDTH.' piksel. Video ini '.$video->width.' piksel.']);
        }

        $at = CarbonImmutable::createFromFormat('Y-m-d H:i', $data['date'].' '.$data['time'], self::TZ);
        if ($at === false || $at->lt(now(self::TZ)->addMinutes(5))) {
            throw ValidationException::withMessages(['time' => 'Jam posting minimal 5 menit dari sekarang.']);
        }
        if (($problem = $this->dailyLimitProblem($platform, $at->utc(), $existing?->id)) !== null) {
            throw ValidationException::withMessages(['time' => $problem]);
        }

        $out = [
            'platform' => $platform,
            'scheduled_at' => $at->utc(),
            'caption' => isset($data['caption']) ? trim((string) $data['caption']) : null,
        ];

        if ($platform === SocialPost::TIKTOK) {
            $t = (array) $data['tiktok'];
            if (! $tiktok->ready()) {
                throw ValidationException::withMessages(['platform' => 'Akun TikTok belum tersambung dengan izin posting.']);
            }
            try {
                $creator = $tiktok->creatorInfo();
            } catch (Throwable $e) {
                throw ValidationException::withMessages(['platform' => 'TikTok: '.$e->getMessage()]);
            }
            if (! in_array($t['privacy_level'], $creator['privacy_level_options'], true)) {
                throw ValidationException::withMessages(['tiktok.privacy_level' => 'Pilihan privasi ini tidak tersedia untuk akun TikTok tersebut.']);
            }
            if (! empty($t['brand_content']) && $t['privacy_level'] === 'SELF_ONLY') {
                throw ValidationException::withMessages(['tiktok.privacy_level' => 'Konten berbayar tidak boleh diposting dengan privasi Hanya saya.']);
            }
            if ($creator['max_video_post_duration_sec'] > 0 && $video->duration_seconds !== null && $video->duration_seconds > $creator['max_video_post_duration_sec']) {
                throw ValidationException::withMessages(['platform' => 'Durasi video melebihi batas akun TikTok ('.$creator['max_video_post_duration_sec'].' detik).']);
            }

            $out['tiktok_settings'] = [
                'privacy_level' => $t['privacy_level'],
                'allow_comment' => (bool) ($t['allow_comment'] ?? false),
                'allow_duet' => (bool) ($t['allow_duet'] ?? false),
                'allow_stitch' => (bool) ($t['allow_stitch'] ?? false),
                'brand_organic' => (bool) ($t['brand_organic'] ?? false),
                'brand_content' => (bool) ($t['brand_content'] ?? false),
                'creator_nickname' => $creator['nickname'],
                'consent_at' => now()->toIso8601String(),
                'consent_by' => $request->user()->id,
            ];
        }

        return $out;
    }

    private function facebookDurationProblem(?float $duration): ?string
    {
        if ($duration === null) {
            return null;
        }
        if ($duration < FacebookPublisher::MIN_SECONDS || $duration > FacebookPublisher::MAX_SECONDS) {
            return 'Reels Facebook hanya untuk video '.FacebookPublisher::MIN_SECONDS.' sampai '.FacebookPublisher::MAX_SECONDS.' detik. Video ini '.(int) round($duration).' detik.';
        }

        return null;
    }

    /** Syarat Reels Facebook: resolusi minimal 540x960 dan rasio antara 16:9 dan 9:16. */
    private function facebookSizeProblem(?int $width, ?int $height): ?string
    {
        if ($width === null || $height === null || $width <= 0 || $height <= 0) {
            return null;
        }
        $short = min($width, $height);
        $long = max($width, $height);
        if ($short < FacebookPublisher::MIN_SHORT_SIDE || $long < FacebookPublisher::MIN_LONG_SIDE) {
            return "Resolusi video terlalu kecil untuk Reels Facebook: {$width}x{$height}. Minimal 540x960, disarankan 1080x1920.";
        }
        if ($long / $short > 16 / 9 + 0.01) {
            return "Rasio video {$width}x{$height} tidak diterima Reels Facebook. Rasio harus antara 16:9 dan 9:16, disarankan tegak 9:16.";
        }

        return null;
    }

    /**
     * Batas resmi posting lewat API dalam 24 jam: Facebook 30 Reels, Instagram 50 Reels,
     * dan TikTok Content Posting API v2 (dibatasi aman 15 video per 24 jam).
     */
    private function dailyLimitProblem(string $platform, CarbonImmutable $atUtc, ?int $exceptId): ?string
    {
        $limit = match ($platform) {
            SocialPost::FACEBOOK => FacebookPublisher::DAILY_LIMIT,
            SocialPost::INSTAGRAM => InstagramPublisher::DAILY_LIMIT,
            SocialPost::TIKTOK => TikTokPublisher::DAILY_LIMIT,
            SocialPost::THREADS => ThreadsPublisher::DAILY_LIMIT,
            default => null,
        };
        if ($limit === null) {
            return null;
        }

        $count = fn (CarbonImmutable $from, CarbonImmutable $to): int => SocialPost::query()
            ->where('platform', $platform)
            ->whereIn('status', SocialPost::ACTIVE)
            ->when($exceptId !== null, fn ($q) => $q->where('id', '!=', $exceptId))
            ->where('scheduled_at', '>', $from)
            ->where('scheduled_at', '<', $to)
            ->count();

        $before = $count($atUtc->subDay(), $atUtc->addSecond());
        $after = $count($atUtc->subSecond(), $atUtc->addDay());
        if (max($before, $after) + 1 > $limit) {
            return 'Batas '.SocialPost::PLATFORM_LABELS[$platform]." lewat API adalah {$limit} posting dalam 24 jam, dan sudah ada ".max($before, $after).' jadwal di sekitar jam ini. Pilih tanggal atau jam lain.';
        }

        return null;
    }

    /**
     * Pastikan tambahan slot waktu untuk platform yang sama memiliki jeda minimal 15 menit,
     * dan TikTok tidak melebihi batas 6 init upload per menit.
     */
    private function slotConflictProblem(ContentPlannerItem $item, string $platform, CarbonImmutable $atUtc, ?int $exceptId): ?string
    {
        $gapMinutes = self::MIN_SAME_PLATFORM_GAP_MINUTES;
        $nearSameItem = SocialPost::query()
            ->where('content_planner_item_id', $item->id)
            ->where('platform', $platform)
            ->whereIn('status', SocialPost::ACTIVE)
            ->when($exceptId !== null, fn ($q) => $q->where('id', '!=', $exceptId))
            ->where('scheduled_at', '>', $atUtc->subMinutes($gapMinutes))
            ->where('scheduled_at', '<', $atUtc->addMinutes($gapMinutes))
            ->first();

        if ($nearSameItem !== null) {
            $existingWib = $nearSameItem->scheduled_at->timezone(self::TZ)->format('d/m H:i');

            return SocialPost::PLATFORM_LABELS[$platform]." sudah punya jadwal pada {$existingWib} WIB. Tambahkan jam lain dengan selisih minimal {$gapMinutes} menit sesuai aturan API.";
        }

        if ($platform === SocialPost::TIKTOK) {
            $minuteStart = $atUtc->startOfMinute();
            $inSameMinute = SocialPost::query()
                ->where('platform', SocialPost::TIKTOK)
                ->whereIn('status', SocialPost::ACTIVE)
                ->when($exceptId !== null, fn ($q) => $q->where('id', '!=', $exceptId))
                ->where('scheduled_at', '>=', $minuteStart)
                ->where('scheduled_at', '<', $minuteStart->addMinute())
                ->count();
            if ($inSameMinute >= TikTokPublisher::INIT_RATE_PER_MINUTE) {
                return 'Batas TikTok API maksimal '.TikTokPublisher::INIT_RATE_PER_MINUTE.' upload per menit. Pilih menit lain agar tidak terkena rate limit.';
            }
        }

        return null;
    }

    private function canEdit(?User $user): bool
    {
        return $user !== null && ($user->userRole() === UserRole::Owner || $user->hasPermission(Permission::ContentPlannerManage));
    }

    private function assertBelongs(ContentPlannerItem $item, SocialPost $post): void
    {
        abort_unless($post->content_planner_item_id === $item->id, 404);
    }

    /** @return array<string, mixed> */
    private function presentVideo(ContentPlannerVideo $video): array
    {
        return [
            'name' => $video->original_name,
            'size' => $video->size,
            'mime' => $video->mime,
            'extension' => $video->extension(),
            'duration' => $video->duration_seconds,
            'width' => $video->width,
            'height' => $video->height,
            'url' => route('tasks.content-planner.social.video', ['contentPlannerItem' => $video->content_planner_item_id, 'v' => $video->updated_at?->timestamp]),
            'uploaded_at' => $video->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function presentPost(SocialPost $post): array
    {
        $local = $post->scheduled_at->copy()->timezone(self::TZ);
        $t = (array) ($post->tiktok_settings ?? []);

        return [
            'id' => $post->id,
            'platform' => $post->platform,
            'label' => $post->label(),
            'scheduled_at' => $post->scheduled_at->toIso8601String(),
            'date' => $local->format('Y-m-d'),
            'time' => $local->format('H:i'),
            'caption' => $post->caption,
            'status' => $post->status,
            'status_label' => self::STATUS_LABELS[$post->status] ?? $post->status,
            'post_url' => $post->post_url,
            'last_error' => SocialErrorHint::display($post->last_error),
            'published_at' => $post->published_at?->toIso8601String(),
            'editable' => $post->isEditable(),
            'tiktok' => $t === [] ? null : [
                'privacy_level' => $t['privacy_level'] ?? null,
                'allow_comment' => (bool) ($t['allow_comment'] ?? false),
                'allow_duet' => (bool) ($t['allow_duet'] ?? false),
                'allow_stitch' => (bool) ($t['allow_stitch'] ?? false),
                'brand_organic' => (bool) ($t['brand_organic'] ?? false),
                'brand_content' => (bool) ($t['brand_content'] ?? false),
                'creator_nickname' => $t['creator_nickname'] ?? null,
            ],
        ];
    }

    private function log(User $user, ContentPlannerItem $item, string $action, string $summary): void
    {
        ContentPlannerLog::query()->create([
            'user_id' => $user->id,
            'content_planner_item_id' => $item->id,
            'action' => $action,
            'summary' => mb_substr($summary, 0, 255),
            'affected_date' => $item->post_date,
        ]);
    }
}
