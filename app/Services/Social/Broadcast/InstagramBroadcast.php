<?php

namespace App\Services\Social\Broadcast;

use App\Models\SocialBroadcast;
use App\Services\Social\MetaConnectionService;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Foto, carousel, dan Story Instagram lewat Instagram API. Instagram tidak menerima postingan teks saja. */
class InstagramBroadcast implements BroadcastPublisher
{
    /** Penanda di external_id selama video carousel masih diproses Instagram. */
    private const CHILDREN = 'children:';

    public function __construct(
        private readonly MetaConnectionService $meta,
        private readonly BroadcastMedia $media,
    ) {}

    public function ready(): bool
    {
        return $this->meta->canPublishInstagram();
    }

    public function formats(): array
    {
        return [SocialBroadcast::FOTO, SocialBroadcast::CAROUSEL, SocialBroadcast::STORY];
    }

    public function start(SocialBroadcast $broadcast): void
    {
        $page = $this->page();
        $urls = $this->media->publicUrls($broadcast);
        $caption = $broadcast->caption !== null && $broadcast->caption !== '' ? $broadcast->caption : null;

        if ($broadcast->format === SocialBroadcast::CAROUSEL) {
            $paths = $broadcast->imagePaths();
            $children = [];
            foreach (array_slice($urls, 0, 10) as $i => $url) {
                $children[] = SocialBroadcast::isVideoPath($paths[$i] ?? '')
                    ? $this->container($page, ['media_type' => 'VIDEO', 'video_url' => $url, 'is_carousel_item' => 'true'])
                    : $this->container($page, ['image_url' => $url, 'is_carousel_item' => 'true']);
            }
            if ($broadcast->hasVideo()) {
                // Video di carousel diproses dulu oleh Instagram; carousel dibuat setelah semuanya siap.
                $broadcast->forceFill(['external_id' => self::CHILDREN.implode(',', $children)])->save();

                return;
            }
            $broadcast->forceFill(['external_id' => $this->container($page, ['media_type' => 'CAROUSEL', 'caption' => $caption, 'children' => implode(',', $children)])])->save();

            return;
        }

        $params = match ($broadcast->format) {
            SocialBroadcast::FOTO => ['image_url' => $urls[0], 'caption' => $caption],
            SocialBroadcast::STORY => $broadcast->hasVideo()
                ? ['video_url' => $urls[0], 'media_type' => 'STORIES']
                : ['image_url' => $urls[0], 'media_type' => 'STORIES'],
            default => throw new RuntimeException('Instagram tidak menerima postingan teks saja.'),
        };

        $broadcast->forceFill(['external_id' => $this->container($page, $params)])->save();
    }

    public function check(SocialBroadcast $broadcast): bool
    {
        $page = $this->page();
        if (str_starts_with((string) $broadcast->external_id, self::CHILDREN)) {
            $ids = explode(',', substr((string) $broadcast->external_id, strlen(self::CHILDREN)));
            foreach ($ids as $id) {
                $child = $this->meta->json(Http::timeout(20)->get($this->meta->graphUrl($id), ['fields' => 'status_code', 'access_token' => $page['token']]));
                $code = strtoupper((string) ($child['status_code'] ?? ''));
                if ($code === 'ERROR' || $code === 'EXPIRED') {
                    throw new RuntimeException('Instagram menolak salah satu media carousel ('.$code.'). Cek format videonya.');
                }
                if ($code !== 'FINISHED') {
                    return false;
                }
            }
            $caption = $broadcast->caption !== null && $broadcast->caption !== '' ? $broadcast->caption : null;
            $broadcast->forceFill(['external_id' => $this->container($page, ['media_type' => 'CAROUSEL', 'caption' => $caption, 'children' => implode(',', $ids)])])->save();

            return false;
        }
        $info = $this->meta->json(Http::timeout(20)->get($this->meta->graphUrl((string) $broadcast->external_id), [
            'fields' => 'status_code',
            'access_token' => $page['token'],
        ]));
        $code = strtoupper((string) ($info['status_code'] ?? ''));
        if ($code === 'IN_PROGRESS' || $code === '') {
            return false;
        }
        if ($code === 'ERROR' || $code === 'EXPIRED') {
            throw new RuntimeException('Instagram menolak media ('.$code.').');
        }

        $mediaId = (string) ($broadcast->remote_post_id ?? '');
        if ($code === 'FINISHED') {
            $published = $this->meta->json(Http::timeout(30)->asForm()->post($this->meta->graphUrl($page['ig_id'].'/media_publish'), [
                'creation_id' => $broadcast->external_id,
                'access_token' => $page['token'],
            ]));
            $mediaId = (string) ($published['id'] ?? '');
        }

        $url = null;
        if ($mediaId !== '' && $broadcast->format !== SocialBroadcast::STORY) {
            try {
                $media = $this->meta->json(Http::timeout(20)->get($this->meta->graphUrl($mediaId), ['fields' => 'permalink', 'access_token' => $page['token']]));
                $url = isset($media['permalink']) ? (string) $media['permalink'] : null;
            } catch (RuntimeException) {
                // Link tidak wajib.
            }
        }

        $broadcast->forceFill([
            'remote_post_id' => $mediaId !== '' ? $mediaId : null,
            'post_url' => $url ?? ($page['ig_username'] ? 'https://www.instagram.com/'.$page['ig_username'].'/' : null),
        ])->save();

        return true;
    }

    /**
     * @param  array{ig_id: string, token: string}  $page
     * @param  array<string, string|null>  $params
     */
    private function container(array $page, array $params): string
    {
        $res = $this->meta->json(Http::timeout(30)->asForm()->post(
            $this->meta->graphUrl($page['ig_id'].'/media'),
            array_filter($params + ['access_token' => $page['token']], fn ($v) => $v !== null),
        ));
        $id = (string) ($res['id'] ?? '');
        if ($id === '') {
            throw new RuntimeException('Instagram tidak mengirim ID container.');
        }

        return $id;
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
