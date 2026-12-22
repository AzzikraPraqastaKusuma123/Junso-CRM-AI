<?php

namespace App\Services\Social\Broadcast;

use App\Models\CrmSetting;
use App\Models\SocialBroadcast;
use App\Services\Social\TikTokPublisher;
use App\Services\TikTokContentService;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Postingan foto TikTok lewat Content Posting API. TikTok mengambil foto dari URL,
 * jadi domain hosting harus sudah diverifikasi di TikTok. TikTok tidak menerima postingan teks saja.
 */
class TikTokPhotoBroadcast implements BroadcastPublisher
{
    private const API = 'https://open.tiktokapis.com/v2/post/publish';

    public function __construct(
        private readonly TikTokContentService $content,
        private readonly BroadcastMedia $media,
    ) {}

    public function ready(): bool
    {
        return $this->content->canPublish();
    }

    public function formats(): array
    {
        return [SocialBroadcast::FOTO, SocialBroadcast::CAROUSEL];
    }

    public function start(SocialBroadcast $broadcast): void
    {
        $t = (array) ($broadcast->tiktok_settings ?? []);
        if (($t['privacy_level'] ?? '') === '') {
            throw new RuntimeException('Pilihan privasi TikTok belum diisi.');
        }

        $data = $this->call('/content/init/', [
            'post_info' => [
                'title' => mb_substr((string) ($broadcast->title ?? ''), 0, 90),
                'description' => mb_substr((string) ($broadcast->caption ?? ''), 0, 4000),
                'privacy_level' => $t['privacy_level'],
                'disable_comment' => ! ($t['allow_comment'] ?? true),
                'auto_add_music' => true,
                'brand_content_toggle' => (bool) ($t['brand_content'] ?? false),
                'brand_organic_toggle' => (bool) ($t['brand_organic'] ?? false),
            ],
            'source_info' => [
                'source' => 'PULL_FROM_URL',
                'photo_cover_index' => 0,
                'photo_images' => array_slice($this->media->publicUrls($broadcast), 0, 35),
            ],
            'post_mode' => 'DIRECT_POST',
            'media_type' => 'PHOTO',
        ]);

        $id = (string) ($data['publish_id'] ?? '');
        if ($id === '') {
            throw new RuntimeException('TikTok tidak mengirim publish_id.');
        }
        $broadcast->forceFill(['external_id' => $id])->save();
    }

    public function check(SocialBroadcast $broadcast): bool
    {
        $data = $this->call('/status/fetch/', ['publish_id' => (string) $broadcast->external_id]);
        $status = strtoupper((string) ($data['status'] ?? ''));
        if ($status === 'FAILED') {
            throw new RuntimeException('TikTok menolak foto: '.TikTokPublisher::failReason((string) ($data['fail_reason'] ?? '')));
        }
        if ($status !== 'PUBLISH_COMPLETE') {
            return false;
        }

        $ids = (array) ($data['publicaly_available_post_id'] ?? $data['publicly_available_post_id'] ?? []);
        $postId = isset($ids[0]) ? (string) $ids[0] : '';
        $username = (string) (CrmSetting::get('tiktok_publish_username') ?? '');
        $broadcast->forceFill([
            'remote_post_id' => $postId !== '' ? $postId : null,
            'post_url' => $postId !== '' && $username !== '' ? "https://www.tiktok.com/@{$username}/photo/{$postId}" : null,
        ])->save();

        return true;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function call(string $path, array $body): array
    {
        $res = Http::timeout(30)
            ->withToken($this->content->accessToken())
            ->withHeaders(['Content-Type' => 'application/json; charset=UTF-8'])
            ->post(self::API.$path, $body);

        $json = $res->json();
        if (! is_array($json)) {
            throw new RuntimeException("HTTP {$res->status()} dari TikTok.");
        }
        $code = (string) ($json['error']['code'] ?? ($res->successful() ? 'ok' : 'http_'.$res->status()));
        if ($code !== 'ok') {
            throw new RuntimeException('TikTok: ['.$code.'] '.mb_substr((string) ($json['error']['message'] ?? ''), 0, 200));
        }

        return (array) ($json['data'] ?? []);
    }
}
