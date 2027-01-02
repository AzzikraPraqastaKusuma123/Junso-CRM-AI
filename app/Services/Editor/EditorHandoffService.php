<?php

namespace App\Services\Editor;

use App\Models\AiMarketingJob;
use App\Models\AiSchedulePlan;
use App\Models\ContentPlannerItem;
use App\Models\ContentPlannerVideo;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\Agents\AiScheduleService;
use App\Services\Agents\PostingBellService;
use App\Services\ContentPlannerService;
use App\Services\Social\UploadPageService;
use App\Services\Social\UploadRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Video jadi dari Studio Editor AI masuk ke Upload Konten sebagai draf.
 * Tidak ada yang langsung tayang: setiap platform tetap disetujui Owner atau karyawan berizin,
 * lalu mesin posting yang menayangkan ke TikTok, Instagram, Facebook, dan Threads.
 */
class EditorHandoffService
{
    public const TZ = 'Asia/Jakarta';

    public function __construct(
        private readonly ContentPlannerService $planner,
        private readonly AiScheduleService $schedule,
        private readonly PostingBellService $bell,
    ) {}

    /**
     * @param  array{name: string, duration: float|null, width: int|null, height: int|null}  $video
     * @param  list<string>  $platforms
     */
    public function send(User $user, string $path, array $video, string $title, string $caption, array $platforms, ?AiMarketingJob $job, ?int $konten, array $times = []): AiSchedulePlan
    {
        if (! UploadPageService::canUpload($user)) {
            throw new RuntimeException('Akun ini belum bisa mengunggah konten.');
        }
        $disk = Storage::disk('local');
        if (! str_starts_with($path, "social-uploads/{$user->id}/") || str_contains($path, '..') || ! $disk->exists($path)) {
            throw new RuntimeException('File video tidak ditemukan. Kirim ulang dari editor.');
        }

        $platforms = array_values(array_intersect(AiScheduleService::ORDER, $platforms));
        if ($platforms === []) {
            throw new RuntimeException('Pilih minimal satu platform.');
        }

        $item = [
            'type' => 'video',
            'name' => mb_substr($video['name'], 0, 191),
            'duration' => $video['duration'] !== null ? round((float) $video['duration'], 2) : null,
            'width' => $video['width'],
            'height' => $video['height'],
            'size' => (int) $disk->size($path),
        ];
        $formats = [];
        $problems = [];
        foreach ($platforms as $p) {
            $formats[$p] = (string) UploadRules::defaultFormat(UploadRules::VIDEO, $p);
            foreach (UploadRules::problems(UploadRules::VIDEO, $p, $formats[$p], [$item]) as $problem) {
                if ($problem['level'] === 'error') {
                    $problems[] = SocialPost::PLATFORM_LABELS[$p].': '.$problem['text'];
                }
            }
        }
        if ($problems !== []) {
            throw new RuntimeException(implode(' ', array_slice(array_unique($problems), 0, 3)));
        }

        $title = trim($title) !== '' ? mb_substr(trim($title), 0, 180) : 'Video Studio Editor '.now(self::TZ)->translatedFormat('d F Y H.i');
        $caption = trim($caption);
        $captions = [];
        foreach ($platforms as $p) {
            $captions[$p] = mb_substr($caption, 0, AiScheduleService::CAPTION_MAX[$p]);
        }
        $today = now(self::TZ)->toDateString();

        // Jam tayang dari editor dalam WIB. Platform tanpa jam diusulkan CRM dari data views Junso.
        $slotTimes = [];
        $soonest = now(self::TZ)->addMinutes(5);
        foreach ($platforms as $p) {
            $raw = trim((string) ($times[$p] ?? ''));
            if ($raw === '') {
                $slotTimes[$p] = null;

                continue;
            }
            $at = CarbonImmutable::createFromFormat('Y-m-d H:i', $raw, self::TZ);
            if ($at === false) {
                throw new RuntimeException('Format jam tayang '.SocialPost::PLATFORM_LABELS[$p].' salah.');
            }
            if ($at->lt($soonest)) {
                throw new RuntimeException('Jam tayang '.SocialPost::PLATFORM_LABELS[$p].' minimal 5 menit dari sekarang.');
            }
            $slotTimes[$p] = $at;
        }
        $startDate = collect($slotTimes)->filter()->min()?->toDateString() ?? $today;

        $moved = null;
        $plannerItem = null;
        try {
            $plannerItem = DB::transaction(function () use ($user, $platforms, $item, $path, $title, $caption, $startDate, $disk, &$moved): ContentPlannerItem {
                $plannerItem = $this->planner->createItem([
                    'title' => $title,
                    'caption' => $caption !== '' ? mb_substr($caption, 0, 2000) : null,
                    'platforms' => array_values(array_map(fn (string $p): string => SocialPost::PLANNER_NAMES[$p], $platforms)),
                    'content_type' => 'REEL',
                    'status' => 'SCHEDULED',
                    'post_date' => $startDate,
                    'creator_name' => $user->name,
                ], $user);
                $moved = "social-videos/{$plannerItem->id}/".Str::random(32).'.mp4';
                $disk->move($path, $moved);
                ContentPlannerVideo::query()->create([
                    'content_planner_item_id' => $plannerItem->id,
                    'path' => $moved,
                    'original_name' => mb_substr($item['name'], 0, 180),
                    'mime' => 'video/mp4',
                    'size' => $item['size'],
                    'duration_seconds' => $item['duration'],
                    'width' => $item['width'],
                    'height' => $item['height'],
                    'uploaded_by' => $user->id,
                ]);

                return $plannerItem;
            });

            $meta = [array_diff_key($item, ['path' => true])];
            $plan = $this->schedule->draftManual($plannerItem, UploadRules::VIDEO, $platforms, [], $title, $formats, $meta, $captions, $slotTimes, [], $user, $startDate);
        } catch (Throwable $e) {
            if ($moved !== null) {
                $disk->delete($moved);
            }
            $plannerItem?->delete();

            throw $e instanceof RuntimeException ? $e : new RuntimeException('Video gagal masuk ke Upload Konten. Coba kirim ulang.', 0, $e);
        }

        if (! UploadPageService::canEdit($user)) {
            $this->bell->uploadSubmitted($plan->id, $user, $plan->title, $plan->slots->count());
        }
        if ($job !== null && $konten !== null) {
            self::markProduction($job, $konten, ['status' => 'dikirim', 'plan_id' => $plan->id], $user);
        }

        return $plan;
    }

    /**
     * Catat posisi produksi satu konten Tim AI Marketing: diedit di Studio Editor atau sudah dikirim ke Upload Konten.
     *
     * @param  array<string, mixed>  $values
     */
    public static function markProduction(AiMarketingJob $job, int $konten, array $values, User $user): void
    {
        DB::transaction(function () use ($job, $konten, $values, $user): void {
            $fresh = AiMarketingJob::query()->lockForUpdate()->find($job->id);
            if ($fresh === null) {
                return;
            }
            $flags = (array) ($fresh->flags ?? []);
            $production = (array) ($flags['produksi'] ?? []);
            $production[(string) $konten] = array_merge((array) ($production[(string) $konten] ?? []), $values, [
                'by' => $user->name,
                'at' => now()->toIso8601String(),
            ]);
            $flags['produksi'] = $production;
            $fresh->forceFill(['flags' => $flags])->save();
            $job->setRawAttributes($fresh->getAttributes(), true);
        });
    }
}
