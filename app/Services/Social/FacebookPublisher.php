<?php

namespace App\Services\Social;

use App\Models\ContentPlannerVideo;
use App\Models\SocialPost;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Reels Halaman Facebook: start, unggah ke rupload.facebook.com, finish dengan video_state=PUBLISHED,
 * lalu cek status sampai tayang. Reels Facebook hanya untuk video 3 sampai 90 detik.
 */
class FacebookPublisher implements SocialPublisher
{
    public const MIN_SECONDS = 3;

    public const MAX_SECONDS = 90;

    public function __construct(private readonly MetaConnectionService $meta) {}

    public function ready(): bool
    {
        return $this->meta->canPublishFacebook();
    }

    public function start(SocialPost $post, ContentPlannerVideo $video): void
    {
        $page = $this->page();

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

        $this->meta->json(Http::timeout(30)->asForm()->post($this->meta->graphUrl($page['id'].'/video_reels'), array_filter([
            'upload_phase' => 'finish',
            'video_id' => $videoId,
            'video_state' => 'PUBLISHED',
            'description' => $post->caption !== null && $post->caption !== '' ? $post->caption : null,
            'access_token' => $page['token'],
        ], fn ($v) => $v !== null)));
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
