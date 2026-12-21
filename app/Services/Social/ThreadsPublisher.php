<?php

namespace App\Services\Social;

use App\Models\ContentPlannerVideo;
use App\Models\SocialPost;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use RuntimeException;

/**
 * Video ke Threads lewat Threads API. Threads mengambil video dari URL publik, jadi CRM
 * memberi tautan bertanda tangan yang berlaku 3 jam. Seperti Instagram, container dibuat
 * 30 menit sebelumnya lalu threads_publish dipanggil tepat pada menit jadwal.
 * Hanya berjalan di hosting karena server Threads tidak bisa membuka alamat laptop.
 */
class ThreadsPublisher implements PreparablePublisher
{
    /** Batas resmi Threads untuk posting lewat API dalam 24 jam. */
    public const DAILY_LIMIT = 250;

    /** Batas panjang teks satu posting Threads. */
    public const CAPTION_MAX = 500;

    public function __construct(private readonly ThreadsConnectionService $threads) {}

    public function ready(): bool
    {
        return $this->threads->isConnected();
    }

    public function prepareWindowMinutes(): int
    {
        return 30;
    }

    public function prepareMinLeadMinutes(): int
    {
        return 3;
    }

    public function prepare(SocialPost $post, ContentPlannerVideo $video): void
    {
        $this->start($post, $video);
    }

    /** Container yang tidak diterbitkan kedaluwarsa sendiri, jadi cukup dilepas. */
    public function release(SocialPost $post): void {}

    public function start(SocialPost $post, ContentPlannerVideo $video): void
    {
        $account = $this->threads->account();
        $videoUrl = URL::temporarySignedRoute('threads.video', now()->addHours(3), ['socialPost' => $post->id]);

        $container = $this->threads->json(Http::timeout(30)->asForm()->post(ThreadsConnectionService::API.$account['user_id'].'/threads', array_filter([
            'media_type' => 'VIDEO',
            'video_url' => $videoUrl,
            'text' => $post->caption !== null && $post->caption !== '' ? mb_substr($post->caption, 0, self::CAPTION_MAX) : null,
            'access_token' => $account['token'],
        ], fn ($v) => $v !== null)));

        $id = (string) ($container['id'] ?? '');
        if ($id === '') {
            throw new RuntimeException('Threads tidak mengirim ID container.');
        }

        $post->forceFill(['external_id' => $id])->save();
    }

    public function check(SocialPost $post): bool
    {
        $account = $this->threads->account();
        $containerId = (string) $post->external_id;

        $info = $this->threads->json(Http::timeout(20)->get(ThreadsConnectionService::API.$containerId, [
            'fields' => 'status,error_message',
            'access_token' => $account['token'],
        ]));
        $status = strtoupper((string) ($info['status'] ?? ''));

        if ($status === 'IN_PROGRESS' || $status === '') {
            return false;
        }
        if ($status === 'ERROR' || $status === 'EXPIRED') {
            throw new RuntimeException('Threads menolak video ('.$status.')'.(isset($info['error_message']) ? ': '.mb_substr((string) $info['error_message'], 0, 200) : '.'));
        }

        $mediaId = (string) ($post->remote_post_id ?? '');
        if ($status === 'FINISHED') {
            $published = $this->threads->json(Http::timeout(30)->asForm()->post(ThreadsConnectionService::API.$account['user_id'].'/threads_publish', [
                'creation_id' => $containerId,
                'access_token' => $account['token'],
            ]));
            $mediaId = (string) ($published['id'] ?? '');
        }

        $url = null;
        if ($mediaId !== '') {
            try {
                $media = $this->threads->json(Http::timeout(20)->get(ThreadsConnectionService::API.$mediaId, [
                    'fields' => 'permalink',
                    'access_token' => $account['token'],
                ]));
                $url = isset($media['permalink']) ? (string) $media['permalink'] : null;
            } catch (RuntimeException) {
                // Link tidak wajib; postingan tetap tayang.
            }
        }

        $post->forceFill([
            'remote_post_id' => $mediaId !== '' ? $mediaId : $post->remote_post_id,
            'post_url' => $url ?? $post->post_url ?? ($account['username'] ? 'https://www.threads.net/@'.$account['username'] : null),
        ])->save();

        return true;
    }
}
