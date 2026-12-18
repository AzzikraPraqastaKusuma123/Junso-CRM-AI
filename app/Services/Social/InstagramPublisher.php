<?php

namespace App\Services\Social;

use App\Models\ContentPlannerVideo;
use App\Models\SocialPost;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Reels Instagram lewat Instagram API dengan Facebook Login.
 * Instagram tidak punya jadwal bawaan di API, jadi CRM yang memanggil ini tepat pada jamnya:
 * buat container resumable, unggah file ke rupload.facebook.com, tunggu FINISHED, lalu media_publish.
 */
class InstagramPublisher implements SocialPublisher
{
    public function __construct(private readonly MetaConnectionService $meta) {}

    public function ready(): bool
    {
        return $this->meta->canPublishInstagram();
    }

    public function start(SocialPost $post, ContentPlannerVideo $video): void
    {
        $page = $this->page();

        $container = $this->meta->json(Http::timeout(30)->asForm()->post($this->meta->graphUrl($page['ig_id'].'/media'), array_filter([
            'media_type' => 'REELS',
            'upload_type' => 'resumable',
            'caption' => $post->caption !== null && $post->caption !== '' ? $post->caption : null,
            'access_token' => $page['token'],
        ], fn ($v) => $v !== null)));

        $containerId = (string) ($container['id'] ?? '');
        if ($containerId === '') {
            throw new RuntimeException('Instagram tidak mengirim ID container.');
        }
        $uploadUri = (string) ($container['uri'] ?? 'https://rupload.facebook.com/ig-api-upload/'.$this->meta->version().'/'.$containerId);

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
                ->post($uploadUri);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        $json = $upload->json();
        if ($upload->failed() || ! is_array($json) || ($json['success'] ?? false) !== true) {
            $msg = is_array($json) ? (string) ($json['debug_info']['message'] ?? $json['error']['message'] ?? '') : '';

            throw new RuntimeException('Unggah video ke Instagram gagal'.($msg !== '' ? ": {$msg}" : " (HTTP {$upload->status()})."));
        }

        $post->forceFill(['external_id' => $containerId])->save();
    }

    public function check(SocialPost $post): bool
    {
        $page = $this->page();
        $containerId = (string) $post->external_id;

        $info = $this->meta->json(Http::timeout(20)->get($this->meta->graphUrl($containerId), [
            'fields' => 'status_code,status',
            'access_token' => $page['token'],
        ]));
        $code = strtoupper((string) ($info['status_code'] ?? ''));

        if ($code === 'IN_PROGRESS' || $code === '') {
            return false;
        }
        if ($code === 'ERROR' || $code === 'EXPIRED') {
            throw new RuntimeException('Instagram menolak video ('.$code.')'.(isset($info['status']) ? ': '.mb_substr((string) $info['status'], 0, 200) : '.'));
        }

        $mediaId = (string) ($post->remote_post_id ?? '');
        if ($code === 'FINISHED') {
            $published = $this->meta->json(Http::timeout(30)->asForm()->post($this->meta->graphUrl($page['ig_id'].'/media_publish'), [
                'creation_id' => $containerId,
                'access_token' => $page['token'],
            ]));
            $mediaId = (string) ($published['id'] ?? '');
        }

        // FINISHED yang sudah dipublikasi, atau PUBLISHED: ambil link postingan bila ada.
        $url = null;
        if ($mediaId !== '') {
            try {
                $media = $this->meta->json(Http::timeout(20)->get($this->meta->graphUrl($mediaId), [
                    'fields' => 'permalink',
                    'access_token' => $page['token'],
                ]));
                $url = isset($media['permalink']) ? (string) $media['permalink'] : null;
            } catch (RuntimeException) {
                // Link tidak wajib; postingan tetap tayang.
            }
        }

        $post->forceFill([
            'remote_post_id' => $mediaId !== '' ? $mediaId : $post->remote_post_id,
            'post_url' => $url ?? $post->post_url ?? ($page['ig_username'] ? 'https://www.instagram.com/'.$page['ig_username'].'/' : null),
        ])->save();

        return true;
    }

    /** @return array{id: string, name: string, token: string, ig_id: string, ig_username: string|null} */
    private function page(): array
    {
        $page = $this->meta->page();
        if ($page === null || ($page['ig_id'] ?? null) === null) {
            throw new RuntimeException('Instagram Bisnis belum tersambung. Administrator perlu menyambungkan Meta di Setelan API.');
        }

        return $page;
    }
}
