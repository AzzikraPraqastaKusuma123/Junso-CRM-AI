<?php

namespace App\Services\Social;

use App\Models\ContentPlannerVideo;
use App\Models\SocialPost;
use Illuminate\Support\Facades\Storage;

/**
 * Menjaga ruang penyimpanan hosting: file video dihapus setelah tidak dibutuhkan lagi.
 *
 * - Video yang semua jadwalnya sudah selesai, tayang, gagal, atau dibatalkan, dihapus
 *   RETENTION_DAYS hari setelah perubahan terakhir. Selama masa itu video masih bisa
 *   dipakai untuk platform lain atau tombol Coba lagi.
 * - File yang kontennya sudah dihapus dari Content Planner ikut dibersihkan.
 * - Potongan unggahan yang tidak pernah selesai dibersihkan setelah satu hari.
 */
class SocialVideoCleanup
{
    public const RETENTION_DAYS = 7;

    private const ROOT = 'social-videos';

    /** @return array{finished: int, orphans: int, chunks: int} */
    public function run(): array
    {
        return [
            'finished' => $this->finishedVideos(),
            'orphans' => $this->orphanFiles(),
            'chunks' => $this->abandonedChunks(),
        ];
    }

    private function finishedVideos(): int
    {
        $pending = [SocialPost::SCHEDULED, SocialPost::PUBLISHING, SocialPost::PROCESSING];
        $cutoff = now()->subDays(self::RETENTION_DAYS);

        $videos = ContentPlannerVideo::query()
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('social_posts')
                ->whereColumn('social_posts.content_planner_item_id', 'content_planner_videos.content_planner_item_id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('social_posts')
                ->whereColumn('social_posts.content_planner_item_id', 'content_planner_videos.content_planner_item_id')
                ->where(fn ($w) => $w->whereIn('social_posts.status', $pending)->orWhere('social_posts.updated_at', '>', $cutoff)))
            ->where('updated_at', '<', $cutoff)
            ->get();

        $disk = Storage::disk('local');
        foreach ($videos as $video) {
            $disk->delete($video->path);
            $video->delete();
        }

        return $videos->count();
    }

    private function orphanFiles(): int
    {
        $disk = Storage::disk('local');
        if (! $disk->exists(self::ROOT)) {
            return 0;
        }

        $known = ContentPlannerVideo::query()->pluck('path')->flip();
        $deleted = 0;

        foreach ($disk->directories(self::ROOT) as $dir) {
            if ($dir === self::ROOT.'/chunks') {
                continue;
            }
            foreach ($disk->files($dir) as $file) {
                if (! $known->has($file) && $disk->lastModified($file) < now()->subDay()->getTimestamp()) {
                    $disk->delete($file);
                    $deleted++;
                }
            }
            if ($disk->files($dir) === [] && $disk->directories($dir) === []) {
                $disk->deleteDirectory($dir);
            }
        }

        return $deleted;
    }

    private function abandonedChunks(): int
    {
        $disk = Storage::disk('local');
        $root = self::ROOT.'/chunks';
        if (! $disk->exists($root)) {
            return 0;
        }

        $deleted = 0;
        foreach ($disk->directories($root) as $userDir) {
            foreach ($disk->directories($userDir) as $uploadDir) {
                $files = $disk->files($uploadDir);
                $newest = collect($files)->map(fn (string $f): int => $disk->lastModified($f))->max() ?? 0;
                if ($newest < now()->subDay()->getTimestamp()) {
                    $disk->deleteDirectory($uploadDir);
                    $deleted++;
                }
            }
            if ($disk->directories($userDir) === []) {
                $disk->deleteDirectory($userDir);
            }
        }

        return $deleted;
    }
}
