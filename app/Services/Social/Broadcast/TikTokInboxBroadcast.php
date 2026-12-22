<?php

namespace App\Services\Social\Broadcast;

use App\Models\SocialBroadcast;
use App\Services\Social\TikTokPublisher;
use App\Services\TikTokContentService;
use GuzzleHttp\Psr7\LimitStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Kirim ke draf TikTok lewat Content Posting API, Upload to Inbox. Butuh izin video.upload.
 * Video diunggah langsung dari server; foto ditarik TikTok lewat tautan bertanda tangan.
 * Host lalu membuka notifikasi di aplikasi TikTok, menambah musik, dan memposting sendiri.
 */
class TikTokInboxBroadcast implements BroadcastPublisher
{
    private const API = 'https://open.tiktokapis.com/v2/post/publish';

    public function __construct(
        private readonly TikTokContentService $content,
        private readonly BroadcastMedia $media,
    ) {}

    public function ready(): bool
    {
        return $this->content->canUploadDraft();
    }

    public function formats(): array
    {
        return [SocialBroadcast::DRAF];
    }

    public function start(SocialBroadcast $broadcast): void
    {
        $data = $broadcast->hasVideo() ? $this->startVideo($broadcast) : $this->call('/content/init/', [
            'post_info' => [
                'title' => mb_substr((string) ($broadcast->title ?? ''), 0, 90),
                'description' => mb_substr((string) ($broadcast->caption ?? ''), 0, 4000),
            ],
            'source_info' => [
                'source' => 'PULL_FROM_URL',
                'photo_cover_index' => 0,
                'photo_images' => array_slice($this->media->publicUrls($broadcast), 0, 35),
            ],
            'post_mode' => 'MEDIA_UPLOAD',
            'media_type' => 'PHOTO',
        ]);

        $id = (string) ($data['publish_id'] ?? '');
        if ($id === '') {
            throw new RuntimeException('TikTok tidak mengirim publish_id.');
        }
        $broadcast->forceFill(['external_id' => $id])->save();
    }

    /** @return array<string, mixed> */
    private function startVideo(SocialBroadcast $broadcast): array
    {
        $path = $broadcast->imagePaths()[0] ?? '';
        if ($path === '' || ! Storage::disk('local')->exists($path)) {
            throw new RuntimeException('File video untuk draf TikTok tidak ditemukan.');
        }
        $full = Storage::disk('local')->path($path);
        $size = (int) filesize($full);
        [$chunkSize, $count] = TikTokPublisher::chunkPlan($size);

        $data = $this->call('/inbox/video/init/', ['source_info' => [
            'source' => 'FILE_UPLOAD',
            'video_size' => $size,
            'chunk_size' => $chunkSize,
            'total_chunk_count' => $count,
        ]]);
        $uploadUrl = (string) ($data['upload_url'] ?? '');
        if ($uploadUrl === '') {
            throw new RuntimeException('TikTok tidak mengirim alamat unggah.');
        }

        $mime = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'mov' => 'video/quicktime',
            'webm' => 'video/webm',
            default => 'video/mp4',
        };
        $handle = fopen($full, 'rb');
        if ($handle === false) {
            throw new RuntimeException('File video tidak bisa dibuka di server.');
        }
        $stream = Utils::streamFor($handle);
        try {
            for ($i = 0; $i < $count; $i++) {
                $first = $i * $chunkSize;
                $length = $i === $count - 1 ? $size - $first : $chunkSize;
                $last = $first + $length - 1;
                $res = Http::timeout(900)
                    ->withHeaders(['Content-Range' => "bytes {$first}-{$last}/{$size}"])
                    ->withBody(new LimitStream($stream, $length, $first), $mime)
                    ->put($uploadUrl);
                if (! in_array($res->status(), [200, 201, 206], true)) {
                    throw new RuntimeException('Unggah video ke draf TikTok gagal di potongan '.($i + 1)." dari {$count} (HTTP {$res->status()}).");
                }
            }
        } finally {
            $stream->close();
        }

        return $data;
    }

    /** Selesai begitu TikTok mengirim notifikasi draf ke aplikasi host. */
    public function check(SocialBroadcast $broadcast): bool
    {
        $data = $this->call('/status/fetch/', ['publish_id' => (string) $broadcast->external_id]);
        $status = strtoupper((string) ($data['status'] ?? ''));
        if ($status === 'FAILED') {
            throw new RuntimeException('TikTok menolak draf: '.TikTokPublisher::failReason((string) ($data['fail_reason'] ?? '')));
        }

        return in_array($status, ['SEND_TO_USER_INBOX', 'PUBLISH_COMPLETE'], true);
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
        if ($code === 'scope_not_authorized') {
            throw new RuntimeException('Akun TikTok belum memberi izin kirim ke draf. Aktifkan draf TikTok di Upload Konten lalu sambungkan ulang akun TikTok.');
        }
        if ($code !== 'ok') {
            throw new RuntimeException('TikTok: ['.$code.'] '.mb_substr((string) ($json['error']['message'] ?? ''), 0, 200));
        }

        return (array) ($json['data'] ?? []);
    }
}
