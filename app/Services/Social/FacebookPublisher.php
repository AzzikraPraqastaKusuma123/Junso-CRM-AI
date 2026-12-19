<?php

namespace App\Services\Social;

use App\Models\ContentPlannerVideo;
use App\Models\SocialPost;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Reels Halaman Facebook: start, unggah ke rupload.facebook.com, lalu finish.
 * Agar tayang tepat jamnya, video diunggah lebih awal dengan jadwal bawaan Facebook
 * (video_state=SCHEDULED dan scheduled_publish_time), sehingga Facebook sendiri yang
 * menayangkannya walau server CRM sedang sibuk. Facebook mensyaratkan jadwal lebih dari
 * 10 menit dari sekarang; bila kurang, video diposting biasa saat jamnya tiba.
 * Reels Facebook: 3 sampai 90 detik, resolusi minimal 540x960, rasio antara 16:9 dan 9:16.
 */
class FacebookPublisher implements PreparablePublisher
{
    public const MIN_SECONDS = 3;

    public const MAX_SECONDS = 90;

    /** Sisi pendek dan sisi panjang minimal video, setara 540x960. */
    public const MIN_SHORT_SIDE = 540;

    public const MIN_LONG_SIDE = 960;

    /** Batas resmi Reels lewat API per Halaman dalam 24 jam. */
    public const DAILY_LIMIT = 30;

    /** Meta Graph API membatasi jadwal native video_reels maksimal 29 hari ke depan (min 10 menit). */
    public const NATIVE_SCHEDULE_MAX_DAYS = 29;

    /** Facebook menolak jadwal yang kurang dari 10 menit dari sekarang; diberi cadangan 1 menit. */
    public const SCHEDULE_MIN_SECONDS = 11 * 60;

    public function __construct(private readonly MetaConnectionService $meta) {}

    public function ready(): bool
    {
        return $this->meta->canPublishFacebook();
    }

    public function prepareWindowMinutes(): int
    {
        return 60;
    }

    /** Sisa waktu untuk mengunggah sebelum batas 10 menit Facebook. */
    public function prepareMinLeadMinutes(): int
    {
        return 20;
    }

    public function prepare(SocialPost $post, ContentPlannerVideo $video): void
    {
        $page = $this->page();
        $videoId = $this->upload($post, $video, $page);

        $publishAt = $post->scheduled_at->getTimestamp();
        if ($publishAt - now()->getTimestamp() < self::SCHEDULE_MIN_SECONDS) {
            $this->deleteQuietly($videoId, $page);
            $post->forceFill(['external_id' => null])->save();

            throw new RuntimeException('Unggahan ke Facebook terlalu lama sehingga jadwal bawaan Facebook tidak sempat dipasang. Ubah jam tayang minimal 20 menit dari sekarang lalu simpan lagi.');
        }

        $this->meta->json(Http::timeout(30)->asForm()->post($this->meta->graphUrl($page['id'].'/video_reels'), array_filter([
            'upload_phase' => 'finish',
            'video_id' => $videoId,
            'video_state' => 'SCHEDULED',
            'scheduled_publish_time' => $publishAt,
            'description' => $post->caption !== null && $post->caption !== '' ? $post->caption : null,
            'access_token' => $page['token'],
        ], fn ($v) => $v !== null)));
    }

    /** Hapus video terjadwal di Facebook agar tidak ikut tayang. */
    public function release(SocialPost $post): void
    {
        $videoId = (string) ($post->external_id ?? '');
        if ($videoId === '') {
            return;
        }
        $page = $this->page();

        $this->meta->json(Http::timeout(20)->delete($this->meta->graphUrl($videoId).'?'.http_build_query([
            'access_token' => $page['token'],
        ])));
    }

    public function start(SocialPost $post, ContentPlannerVideo $video): void
    {
        $page = $this->page();
        $videoId = $this->upload($post, $video, $page);

        $this->meta->json(Http::timeout(30)->asForm()->post($this->meta->graphUrl($page['id'].'/video_reels'), array_filter([
            'upload_phase' => 'finish',
            'video_id' => $videoId,
            'video_state' => 'PUBLISHED',
            'description' => $post->caption !== null && $post->caption !== '' ? $post->caption : null,
            'access_token' => $page['token'],
        ], fn ($v) => $v !== null)));
    }

    /**
     * Langkah start dan unggah file. Mengisi external_id.
     *
     * @param  array{id: string, token: string}  $page
     */
    private function upload(SocialPost $post, ContentPlannerVideo $video, array $page): string
    {

        $started = $this->meta->json(Http::timeout(30)->asJson()->post($this->meta->graphUrl($page['id'].'/video_reels'), [
            'upload_phase' => 'start',
            'access_token' => $page['token'],
        ]));
        $videoId = (string) ($started['video_id'] ?? '');
        if ($videoId === '') {
            throw new RuntimeException('Facebook tidak mengirim ID video.');
        }

        $handle = fopen($video->fullPath(), 'rb');
        if ($handle === false) {
            throw new RuntimeException('File video tidak bisa dibuka di server.');
        }

        try {
            $upload = Http::timeout(900)
                ->withHeaders([
                    'Authorization' => 'OAuth '.$page['token'],
                    'offset' => '0',
                    'file_size' => (string) $video->size,
                ])
                ->withBody(Utils::streamFor($handle), 'application/octet-stream')
                ->post('https://rupload.facebook.com/video-upload/'.$this->meta->version().'/'.$videoId);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        $json = $upload->json();
        if ($upload->failed() || ! is_array($json) || ($json['success'] ?? false) !== true) {
            $msg = is_array($json) ? (string) ($json['debug_info']['message'] ?? $json['error']['message'] ?? '') : '';

            throw new RuntimeException('Unggah video ke Facebook gagal'.($msg !== '' ? ": {$msg}" : " (HTTP {$upload->status()})."));
        }

        $post->forceFill(['external_id' => $videoId])->save();

        return $videoId;
    }

    /** @param  array{token: string}  $page */
    private function deleteQuietly(string $videoId, array $page): void
    {
        try {
            Http::timeout(20)->delete($this->meta->graphUrl($videoId).'?'.http_build_query(['access_token' => $page['token']]));
        } catch (Throwable) {
            // Video yang tidak pernah di-finish tidak tayang; cukup dicoba dihapus.
        }
    }

    public function check(SocialPost $post): bool
    {
        $page = $this->page();

        $info = $this->meta->json(Http::timeout(20)->get($this->meta->graphUrl((string) $post->external_id), [
            'fields' => 'status,permalink_url',
            'access_token' => $page['token'],
        ]));
        $status = (array) ($info['status'] ?? []);
        $videoStatus = strtolower((string) ($status['video_status'] ?? ''));

        if (in_array($videoStatus, ['error', 'expired', 'upload_failed'], true)) {
            $err = $status['processing_phase']['error']['message'] ?? $status['publishing_phase']['error']['message'] ?? null;

            throw new RuntimeException('Facebook menolak video ('.$videoStatus.')'.($err ? ': '.mb_substr((string) $err, 0, 200) : '.'));
        }

        $publishing = (array) ($status['publishing_phase'] ?? []);
        $done = strtolower((string) ($publishing['publish_status'] ?? '')) === 'published'
            || strtolower((string) ($publishing['status'] ?? '')) === 'complete'
            || strtolower((string) ($publishing['status'] ?? '')) === 'completed';
        if (! $done) {
            return false;
        }

        $url = isset($info['permalink_url']) ? (string) $info['permalink_url'] : null;
        if ($url !== null && str_starts_with($url, '/')) {
            $url = 'https://www.facebook.com'.$url;
        }

        $post->forceFill([
            'remote_post_id' => (string) $post->external_id,
            'post_url' => $url ?? 'https://www.facebook.com/'.$page['id'],
        ])->save();

        return true;
    }

    /** @return array{id: string, name: string, token: string, ig_id: string|null, ig_username: string|null} */
    private function page(): array
    {
        $page = $this->meta->page();
        if ($page === null) {
            throw new RuntimeException('Halaman Facebook belum tersambung. Administrator perlu menyambungkan Meta di Setelan API.');
        }

        return $page;
    }
}
