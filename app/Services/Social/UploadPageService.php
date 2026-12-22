<?php

namespace App\Services\Social;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\AiSchedulePlan;
use App\Models\AiScheduleSlot;
use App\Models\ContentPlannerVideo;
use App\Models\CrmSetting;
use App\Models\SocialBroadcast;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\Agents\AiScheduleService;
use App\Services\TikTokContentService;
use Illuminate\Http\Request;

/**
 * Data tab Upload Konten di NOT: sambungan, kuota, aturan format, daftar upload, dan spreadsheet.
 */
class UploadPageService
{
    public const TZ = 'Asia/Jakarta';

    /** Hashtag Junso yang sering dipakai, untuk tombol hashtag di kotak caption. */
    public const HASHTAGS = ['#junso', '#skincarepria', '#perawatanwajah', '#skincareindonesia', '#facewashpria', '#fyp', '#reels'];

    public function __construct(
        private readonly AiScheduleService $schedule,
        private readonly UploadQuotaService $quota,
        private readonly GoogleSheetsSyncService $sheets,
        private readonly MetaConnectionService $meta,
        private readonly ThreadsConnectionService $threads,
        private readonly TikTokContentService $tiktok,
    ) {}

    public static function canEdit(?User $user): bool
    {
        return $user !== null && ($user->userRole() === UserRole::Owner || $user->hasPermission(Permission::ContentPlannerManage));
    }

    /** @return array<string, mixed> */
    public function data(Request $request): array
    {
        $this->schedule->syncOpen();
        $user = $request->user();
        $page = $this->meta->page();

        return [
            'canEdit' => self::canEdit($user),
            'canToggleTikTok' => in_array($user?->userRole(), [UserRole::Owner, UserRole::Administrator], true),
            'today' => now(self::TZ)->toDateString(),
            'rules' => UploadRules::forClient(),
            'platforms' => collect(AiScheduleService::ORDER)->map(fn (string $p): array => [
                'key' => $p,
                'label' => SocialPost::PLATFORM_LABELS[$p],
                'group' => $p === SocialPost::TIKTOK ? 'tiktok' : 'meta',
                'caption_max' => AiScheduleService::CAPTION_MAX[$p],
            ])->values()->all(),
            'connections' => [
                SocialPost::FACEBOOK => ['ready' => $this->meta->canPublishFacebook(), 'account' => $page['name'] ?? null],
                SocialPost::INSTAGRAM => ['ready' => $this->meta->canPublishInstagram(), 'account' => $page['ig_username'] ?? null],
                SocialPost::THREADS => ['ready' => $this->threads->isConnected(), 'account' => $this->threads->status()['username'] ?? null],
                SocialPost::TIKTOK => ['ready' => $this->tiktok->canPublish(), 'account' => CrmSetting::get('tiktok_publish_username')],
            ],
            'tiktokDraft' => [
                'enabled' => (bool) CrmSetting::get('tiktok_inbox_enabled'),
                'ready' => $this->tiktok->canUploadDraft(),
            ],
            // Halaman sambungan akun. Meta dan TikTok di Pengaturan, Threads di Jadwal AI. Hanya Owner atau Administrator.
            'connectLinks' => in_array($user?->userRole(), [UserRole::Owner, UserRole::Administrator], true) ? [
                SocialPost::FACEBOOK => '/settings',
                SocialPost::INSTAGRAM => '/settings',
                SocialPost::THREADS => '/agen/jadwal/threads/connect',
                SocialPost::TIKTOK => '/settings',
            ] : null,
            'hashtags' => self::HASHTAGS,
            'quotas' => $this->quota->all($request->boolean('fresh')),
            'sheet' => $this->sheets->status(),
            'publishHere' => SocialPublishService::enabledHere(),
            'plans' => AiSchedulePlan::query()
                ->with(['item:id,title,approval_status', 'creator:id,name', 'slots.post', 'slots.broadcast'])
                ->where('status', '!=', AiSchedulePlan::CANCELLED)
                ->latest('id')
                ->limit(30)
                ->get()
                ->map(fn (AiSchedulePlan $p): array => $this->present($p))
                ->all(),
        ];
    }

    /** Penanda perubahan untuk denyut NOT, agar tab ikut diperbarui saat draf AI siap atau postingan tayang. */
    public static function fingerprint(): string
    {
        return AiSchedulePlan::query()->max('updated_at').'-'.AiScheduleSlot::query()->max('updated_at')
            .'-'.SocialPost::query()->max('updated_at').'-'.SocialBroadcast::query()->max('updated_at');
    }

    /** @return array<string, mixed> */
    private function present(AiSchedulePlan $plan): array
    {
        $order = array_flip(AiScheduleService::ORDER);
        $kind = $plan->media_kind ?: 'video';
        $meta = array_values((array) ($plan->media_meta ?? []));
        $video = $kind === 'video' && $plan->content_planner_item_id !== null
            ? ContentPlannerVideo::query()->where('content_planner_item_id', $plan->content_planner_item_id)->first()
            : null;

        $media = [];
        if ($video !== null) {
            $media[] = [
                'url' => route('tasks.content-planner.social.video', $plan->content_planner_item_id),
                'type' => 'video',
                'duration' => $video->duration_seconds !== null ? (float) $video->duration_seconds : null,
                'width' => $video->width,
                'height' => $video->height,
            ];
        }
        foreach ((array) $plan->images as $i => $path) {
            $media[] = [
                'url' => route('agents.upload.media', [$plan, $i]),
                'type' => SocialBroadcast::isVideoPath((string) $path) ? 'video' : 'image',
                'duration' => $meta[$i]['duration'] ?? null,
                'width' => $meta[$i]['width'] ?? null,
                'height' => $meta[$i]['height'] ?? null,
            ];
        }

        return [
            'id' => $plan->id,
            'status' => $plan->status,
            'status_message' => $plan->status_message,
            'title' => $plan->title ?: $plan->item?->title,
            'kind' => $kind,
            'kind_label' => UploadRules::KIND_LABELS[$kind] ?? 'Video',
            'media' => $media,
            'item_approved' => $plan->item !== null ? $plan->item->approval_status === 'APPROVED' : null,
            'ai_engine' => $plan->ai_engine,
            'video_summary' => $plan->video_summary,
            'creator' => $plan->creator?->name,
            'created_at' => $plan->created_at?->toIso8601String(),
            'slots' => $plan->slots
                ->sortBy(fn (AiScheduleSlot $s): int => $order[$s->platform] ?? 9)
                ->map(function (AiScheduleSlot $s) use ($kind): array {
                    $local = $s->scheduled_at?->copy()->timezone(self::TZ);
                    $target = AiScheduleService::target($s);
                    $format = $s->format ?? UploadRules::defaultFormat($kind, $s->platform);

                    return [
                        'id' => $s->id,
                        'platform' => $s->platform,
                        'label' => SocialPost::PLATFORM_LABELS[$s->platform] ?? $s->platform,
                        'format' => $format,
                        'format_label' => UploadRules::formatLabel($format, $s->platform),
                        'formats' => array_map(fn (string $f): array => ['key' => $f, 'label' => UploadRules::formatLabel($f, $s->platform)], UploadRules::formatsFor($kind, $s->platform)),
                        'caption' => $s->caption,
                        'caption_max' => AiScheduleService::CAPTION_MAX[$s->platform] ?? 2200,
                        'first_comment' => $s->first_comment,
                        'can_comment' => UploadRules::canComment($s->platform, $format),
                        'first_comment_status' => $s->first_comment_status,
                        'first_comment_error' => $s->first_comment_error,
                        'date' => $local?->format('Y-m-d'),
                        'time' => $local?->format('H:i'),
                        'when' => $local?->translatedFormat('l, d F Y H.i'),
                        'reason' => $s->reason,
                        'status' => $s->status,
                        'post' => $target ? [
                            'status' => $target->status,
                            'url' => $target->post_url,
                            'error' => $target->last_error,
                            'broadcast_id' => $target instanceof SocialBroadcast ? $target->id : null,
                        ] : null,
                        'views' => $s->views,
                        'likes' => $s->likes,
                        'comments' => $s->comments,
                    ];
                })->values()->all(),
        ];
    }
}
