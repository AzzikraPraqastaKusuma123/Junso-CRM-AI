<?php

namespace App\Services\Social\Broadcast;

use App\Models\SocialBroadcast;
use App\Services\Social\ThreadsConnectionService;
use App\Services\Social\ThreadsPublisher;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Postingan Threads: teks, satu foto, atau carousel foto. */
class ThreadsBroadcast implements BroadcastPublisher
{
    /** Penanda di external_id selama video carousel masih diproses Threads. */
    private const CHILDREN = 'children:';

    public function __construct(
        private readonly ThreadsConnectionService $threads,
        private readonly BroadcastMedia $media,
    ) {}

    public function ready(): bool
    {
        return $this->threads->isConnected();
    }

    public function formats(): array
    {
        return [SocialBroadcast::TEKS, SocialBroadcast::FOTO, SocialBroadcast::CAROUSEL];
    }

    public function start(SocialBroadcast $broadcast): void
    {
        $account = $this->threads->account();
        $text = $broadcast->caption !== null && $broadcast->caption !== '' ? mb_substr($broadcast->caption, 0, ThreadsPublisher::CAPTION_MAX) : null;

        if ($broadcast->format === SocialBroadcast::CAROUSEL) {
            $paths = $broadcast->imagePaths();
            $children = [];
            foreach (array_slice($this->media->publicUrls($broadcast), 0, 10) as $i => $url) {
                $children[] = SocialBroadcast::isVideoPath($paths[$i] ?? '')
                    ? $this->container($account, ['media_type' => 'VIDEO', 'video_url' => $url, 'is_carousel_item' => 'true'])
                    : $this->container($account, ['media_type' => 'IMAGE', 'image_url' => $url, 'is_carousel_item' => 'true']);
            }
            if ($broadcast->hasVideo()) {
                $broadcast->forceFill(['external_id' => self::CHILDREN.implode(',', $children)])->save();

                return;
            }
            $broadcast->forceFill(['external_id' => $this->container($account, ['media_type' => 'CAROUSEL', 'text' => $text, 'children' => implode(',', $children)])])->save();

            return;
        }

        $params = match ($broadcast->format) {
            SocialBroadcast::TEKS => ['media_type' => 'TEXT', 'text' => $text ?? throw new RuntimeException('Postingan teks Threads tidak boleh kosong.')],
            SocialBroadcast::FOTO => ['media_type' => 'IMAGE', 'image_url' => $this->media->publicUrls($broadcast)[0], 'text' => $text],
            default => throw new RuntimeException('Threads tidak mendukung Story.'),
        };

        $broadcast->forceFill(['external_id' => $this->container($account, $params)])->save();
    }

    public function check(SocialBroadcast $broadcast): bool
    {
        $account = $this->threads->account();
        if (str_starts_with((string) $broadcast->external_id, self::CHILDREN)) {
            $ids = explode(',', substr((string) $broadcast->external_id, strlen(self::CHILDREN)));
            foreach ($ids as $id) {
                $child = $this->threads->json(Http::timeout(20)->get(ThreadsConnectionService::API.$id, ['fields' => 'status,error_message', 'access_token' => $account['token']]));
                $status = strtoupper((string) ($child['status'] ?? ''));
                if ($status === 'ERROR' || $status === 'EXPIRED') {
                    throw new RuntimeException('Threads menolak salah satu media carousel ('.$status.')'.(isset($child['error_message']) ? ': '.mb_substr((string) $child['error_message'], 0, 200) : '.'));
                }
                if ($status !== 'FINISHED') {
                    return false;
                }
            }
            $text = $broadcast->caption !== null && $broadcast->caption !== '' ? mb_substr($broadcast->caption, 0, ThreadsPublisher::CAPTION_MAX) : null;
            $broadcast->forceFill(['external_id' => $this->container($account, ['media_type' => 'CAROUSEL', 'text' => $text, 'children' => implode(',', $ids)])])->save();

            return false;
        }
        $info = $this->threads->json(Http::timeout(20)->get(ThreadsConnectionService::API.$broadcast->external_id, [
            'fields' => 'status,error_message',
            'access_token' => $account['token'],
        ]));
        $status = strtoupper((string) ($info['status'] ?? ''));
        if ($status === 'IN_PROGRESS' || $status === '') {
            return false;
        }
        if ($status === 'ERROR' || $status === 'EXPIRED') {
            throw new RuntimeException('Threads menolak postingan ('.$status.')'.(isset($info['error_message']) ? ': '.mb_substr((string) $info['error_message'], 0, 200) : '.'));
        }

        $mediaId = (string) ($broadcast->remote_post_id ?? '');
        if ($status === 'FINISHED') {
            $published = $this->threads->json(Http::timeout(30)->asForm()->post(ThreadsConnectionService::API.$account['user_id'].'/threads_publish', [
                'creation_id' => $broadcast->external_id,
                'access_token' => $account['token'],
            ]));
            $mediaId = (string) ($published['id'] ?? '');
        }

        $url = null;
        if ($mediaId !== '') {
            try {
                $media = $this->threads->json(Http::timeout(20)->get(ThreadsConnectionService::API.$mediaId, ['fields' => 'permalink', 'access_token' => $account['token']]));
                $url = isset($media['permalink']) ? (string) $media['permalink'] : null;
            } catch (RuntimeException) {
                // Link tidak wajib.
            }
        }

        $broadcast->forceFill([
            'remote_post_id' => $mediaId !== '' ? $mediaId : null,
            'post_url' => $url ?? ($account['username'] ? 'https://www.threads.net/@'.$account['username'] : null),
        ])->save();

        return true;
    }

    /**
     * @param  array{token: string, user_id: string}  $account
     * @param  array<string, string|null>  $params
     */
    private function container(array $account, array $params): string
    {
        $res = $this->threads->json(Http::timeout(30)->asForm()->post(
            ThreadsConnectionService::API.$account['user_id'].'/threads',
            array_filter($params + ['access_token' => $account['token']], fn ($v) => $v !== null),
        ));
        $id = (string) ($res['id'] ?? '');
        if ($id === '') {
            throw new RuntimeException('Threads tidak mengirim ID container.');
        }

        return $id;
    }
}
