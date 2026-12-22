<?php

namespace App\Services\Social\Broadcast;

use App\Models\SocialBroadcast;
use App\Services\Social\MetaConnectionService;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Postingan Halaman Facebook: teks, satu foto, atau beberapa foto. Langsung tayang saat dikirim. */
class FacebookBroadcast implements BroadcastPublisher
{
    public function __construct(
        private readonly MetaConnectionService $meta,
        private readonly BroadcastMedia $media,
    ) {}

    public function ready(): bool
    {
        return $this->meta->canPublishFacebook();
    }

    public function formats(): array
    {
        return [SocialBroadcast::TEKS, SocialBroadcast::FOTO, SocialBroadcast::CAROUSEL, SocialBroadcast::STORY];
    }

    public function start(SocialBroadcast $broadcast): void
    {
        $page = $this->meta->page();
        if ($page === null) {
            throw new RuntimeException('Halaman Facebook belum tersambung. Administrator perlu menyambungkan Meta di Setelan API.');
        }
        $message = (string) ($broadcast->caption ?? '');

        if ($broadcast->format === SocialBroadcast::STORY) {
            $postId = $broadcast->hasVideo() ? $this->videoStory($page, $broadcast) : $this->photoStory($page, $broadcast);
        } elseif ($broadcast->format === SocialBroadcast::TEKS) {
            if (trim($message) === '') {
                throw new RuntimeException('Postingan teks Facebook tidak boleh kosong.');
            }
            $res = $this->meta->json(Http::timeout(30)->asForm()->post($this->meta->graphUrl($page['id'].'/feed'), [
                'message' => $message,
                'access_token' => $page['token'],
            ]));
            $postId = (string) ($res['id'] ?? '');
        } else {
            $urls = $this->media->publicUrls($broadcast);
            if (count($urls) === 1) {
                $res = $this->meta->json(Http::timeout(60)->asForm()->post($this->meta->graphUrl($page['id'].'/photos'), [
                    'url' => $urls[0],
                    'message' => $message,
                    'access_token' => $page['token'],
                ]));
                $postId = (string) ($res['post_id'] ?? $res['id'] ?? '');
            } else {
                $form = ['message' => $message, 'access_token' => $page['token']];
                foreach (array_slice($urls, 0, 10) as $i => $url) {
                    $photo = $this->meta->json(Http::timeout(60)->asForm()->post($this->meta->graphUrl($page['id'].'/photos'), [
                        'url' => $url,
                        'published' => 'false',
                        'access_token' => $page['token'],
                    ]));
                    $form["attached_media[{$i}]"] = (string) json_encode(['media_fbid' => (string) ($photo['id'] ?? '')]);
                }
                $res = $this->meta->json(Http::timeout(30)->asForm()->post($this->meta->graphUrl($page['id'].'/feed'), $form));
                $postId = (string) ($res['id'] ?? '');
            }
        }

        if ($postId === '') {
            throw new RuntimeException('Facebook tidak mengirim ID postingan.');
        }
        $broadcast->forceFill(['external_id' => $postId, 'remote_post_id' => $postId])->save();
    }

    public function check(SocialBroadcast $broadcast): bool
    {
        $page = $this->meta->page();
        if ($broadcast->format === SocialBroadcast::STORY) {
            // Story tidak punya tautan tetap; arahkan ke Halaman.
            $broadcast->forceFill(['post_url' => $page !== null ? 'https://www.facebook.com/'.$page['id'] : null])->save();

            return true;
        }
        $url = null;
        if ($page !== null) {
            try {
                $info = $this->meta->json(Http::timeout(20)->get($this->meta->graphUrl((string) $broadcast->remote_post_id), [
                    'fields' => 'permalink_url',
                    'access_token' => $page['token'],
                ]));
                $url = isset($info['permalink_url']) ? (string) $info['permalink_url'] : null;
            } catch (RuntimeException) {
                // Link tidak wajib; postingan sudah tayang.
            }
        }
        $broadcast->forceFill(['post_url' => $url ?? 'https://www.facebook.com/'.$broadcast->remote_post_id])->save();

        return true;
    }

    /**
     * Story foto: foto diunggah tanpa tayang, lalu dijadikan Story Halaman.
     *
     * @param  array{id: string, token: string}  $page
     */
    private function photoStory(array $page, SocialBroadcast $broadcast): string
    {
        $photo = $this->meta->json(Http::timeout(60)->asForm()->post($this->meta->graphUrl($page['id'].'/photos'), [
            'url' => $this->media->publicUrls($broadcast)[0],
            'published' => 'false',
            'access_token' => $page['token'],
        ]));
        $res = $this->meta->json(Http::timeout(30)->asForm()->post($this->meta->graphUrl($page['id'].'/photo_stories'), [
            'photo_id' => (string) ($photo['id'] ?? ''),
            'access_token' => $page['token'],
        ]));

        return (string) ($res['post_id'] ?? '');
    }

    /**
     * Story video: mulai sesi unggah, kirim file langsung dari server, lalu terbitkan.
     *
     * @param  array{id: string, token: string}  $page
     */
    private function videoStory(array $page, SocialBroadcast $broadcast): string
    {
        $path = $broadcast->imagePaths()[0] ?? '';
        if ($path === '' || ! Storage::disk('local')->exists($path)) {
            throw new RuntimeException('File video Story tidak ditemukan.');
        }
        $full = Storage::disk('local')->path($path);

        $start = $this->meta->json(Http::timeout(30)->asForm()->post($this->meta->graphUrl($page['id'].'/video_stories'), [
            'upload_phase' => 'start',
            'access_token' => $page['token'],
        ]));
        $videoId = (string) ($start['video_id'] ?? '');
        $uploadUrl = (string) ($start['upload_url'] ?? '');
        if ($videoId === '' || $uploadUrl === '') {
            throw new RuntimeException('Facebook tidak mengirim alamat unggah Story.');
        }

        $handle = fopen($full, 'rb');
        if ($handle === false) {
            throw new RuntimeException('File video tidak bisa dibuka di server.');
        }
        $res = Http::timeout(900)
            ->withHeaders(['Authorization' => 'OAuth '.$page['token'], 'offset' => '0', 'file_size' => (string) filesize($full)])
            ->withBody(Utils::streamFor($handle), 'application/octet-stream')
            ->post($uploadUrl);
        if (! $res->successful() || ($res->json('success') ?? false) !== true) {
            throw new RuntimeException('Unggah video Story ke Facebook gagal (HTTP '.$res->status().').');
        }

        $done = $this->meta->json(Http::timeout(60)->asForm()->post($this->meta->graphUrl($page['id'].'/video_stories'), [
            'video_id' => $videoId,
            'upload_phase' => 'finish',
            'access_token' => $page['token'],
        ]));

        return (string) ($done['post_id'] ?? $videoId);
    }
}
