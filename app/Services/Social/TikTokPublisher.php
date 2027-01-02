<?php

namespace App\Services\Social;

use App\Models\ContentPlannerVideo;
use App\Models\CrmSetting;
use App\Models\SocialPost;
use App\Services\TikTokContentService;
use GuzzleHttp\Psr7\LimitStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Posting langsung ke TikTok lewat Content Posting API (Direct Post, FILE_UPLOAD).
 * Memakai sambungan akun TikTok konten yang sudah ada, dengan scope video.publish.
 * Pilihan privasi, interaksi, dan persetujuan diisi petugas saat menjadwalkan, sesuai aturan TikTok.
 */
class TikTokPublisher implements SocialPublisher
{
    private const API = 'https://open.tiktokapis.com/v2/post/publish';

    /**
     * Aturan potongan TikTok: tiap potongan 5 sampai 64 MB, video di bawah 5 MB satu potongan,
     * potongan terakhir boleh sampai 128 MB untuk menampung sisa.
     */
    private const SINGLE_CHUNK_MAX = 60_000_000;

    private const CHUNK = 10_000_000;

    /** Batas resmi TikTok Content Posting API v2: max ~15-25 video/hari per kreator & 6 request init/menit. */
    public const DAILY_LIMIT = 15;

    public const INIT_RATE_PER_MINUTE = 6;

    public function __construct(private readonly TikTokContentService $content) {}

    public function ready(): bool
    {
        return $this->content->canPublish();
    }

    /**
     * Info akun pembuat dari TikTok, wajib dibaca sebelum menampilkan pilihan privasi dan sebelum tiap posting.
     *
     * @return array{nickname: string, username: string, privacy_level_options: list<string>, comment_disabled: bool, duet_disabled: bool, stitch_disabled: bool, max_video_post_duration_sec: int}
     */
    public function creatorInfo(): array
    {
        $data = $this->call('/creator_info/query/', []);
        $info = [
            'nickname' => (string) ($data['creator_nickname'] ?? ''),
            'username' => (string) ($data['creator_username'] ?? ''),
            'privacy_level_options' => array_values(array_map('strval', (array) ($data['privacy_level_options'] ?? []))),
            'comment_disabled' => (bool) ($data['comment_disabled'] ?? false),
            'duet_disabled' => (bool) ($data['duet_disabled'] ?? false),
            'stitch_disabled' => (bool) ($data['stitch_disabled'] ?? false),
            'max_video_post_duration_sec' => (int) ($data['max_video_post_duration_sec'] ?? 0),
        ];
        if ($info['username'] !== '') {
            CrmSetting::set('tiktok_publish_username', $info['username']);
        }

        return $info;
    }

    public function start(SocialPost $post, ContentPlannerVideo $video): void
    {
        $settings = (array) ($post->tiktok_settings ?? []);
        $privacy = (string) ($settings['privacy_level'] ?? '');
        if ($privacy === '' || empty($settings['consent_at'])) {
            throw new RuntimeException('Pilihan privasi dan persetujuan TikTok belum diisi saat menjadwalkan.');
        }

        $creator = $this->creatorInfo();
        if (! in_array($privacy, $creator['privacy_level_options'], true)) {
            throw new RuntimeException('Pilihan privasi "'.$privacy.'" tidak tersedia untuk akun TikTok ini saat ini. Ubah jadwal lalu pilih ulang privasinya.');
        }
        if ($creator['max_video_post_duration_sec'] > 0 && (float) $video->duration_seconds > $creator['max_video_post_duration_sec']) {
            throw new RuntimeException('Durasi video melebihi batas akun TikTok ('.$creator['max_video_post_duration_sec'].' detik).');
        }

        $size = (int) $video->size;
        [$chunkSize, $count] = self::chunkPlan($size);

        $brandContent = (bool) ($settings['brand_content'] ?? false);
        $data = $this->call('/video/init/', [
            'post_info' => array_filter([
                'title' => $post->caption !== null && $post->caption !== '' ? mb_substr($post->caption, 0, 2200) : null,
                'privacy_level' => $privacy,
                'disable_comment' => $creator['comment_disabled'] || ! ($settings['allow_comment'] ?? false),
                'disable_duet' => $creator['duet_disabled'] || ! ($settings['allow_duet'] ?? false),
                'disable_stitch' => $creator['stitch_disabled'] || ! ($settings['allow_stitch'] ?? false),
                'brand_content_toggle' => $brandContent,
                'brand_organic_toggle' => (bool) ($settings['brand_organic'] ?? false),
            ], fn ($v) => $v !== null),
            'source_info' => [
                'source' => 'FILE_UPLOAD',
                'video_size' => $size,
                'chunk_size' => $chunkSize,
                'total_chunk_count' => $count,
            ],
        ]);

        $publishId = (string) ($data['publish_id'] ?? '');
        $uploadUrl = (string) ($data['upload_url'] ?? '');
        if ($publishId === '' || $uploadUrl === '') {
            throw new RuntimeException('TikTok tidak mengirim alamat unggah.');
        }
        $post->forceFill(['external_id' => $publishId])->save();

        $handle = fopen($video->fullPath(), 'rb');
        if ($handle === false) {
            throw new RuntimeException('File video tidak bisa dibuka di server.');
        }
        $stream = Utils::streamFor($handle);
        $mime = in_array($video->mime, ['video/mp4', 'video/quicktime', 'video/webm'], true) ? $video->mime : 'video/mp4';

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
                    throw new RuntimeException('Unggah video ke TikTok gagal di potongan '.($i + 1)." dari {$count} (HTTP {$res->status()}).");
                }
            }
        } finally {
            $stream->close();
        }
    }

    public function check(SocialPost $post): bool
    {
        $data = $this->call('/status/fetch/', ['publish_id' => (string) $post->external_id]);
        $status = strtoupper((string) ($data['status'] ?? ''));

        if ($status === 'FAILED') {
            throw new RuntimeException('TikTok menolak video: '.self::failReason((string) ($data['fail_reason'] ?? '')));
        }
        if ($status !== 'PUBLISH_COMPLETE') {
            return false;
        }

        $ids = (array) ($data['publicaly_available_post_id'] ?? $data['publicly_available_post_id'] ?? []);
        $postId = isset($ids[0]) ? (string) $ids[0] : '';
        $username = (string) (CrmSetting::get('tiktok_publish_username') ?? '');

        $post->forceFill([
            'remote_post_id' => $postId !== '' ? $postId : null,
            'post_url' => $postId !== '' && $username !== '' ? "https://www.tiktok.com/@{$username}/video/{$postId}" : null,
        ])->save();

        return true;
    }

    /**
     * Pembagian potongan sesuai aturan TikTok: di bawah batas cukup satu potongan,
     * selebihnya potongan 10 MB dan potongan terakhir menampung sisanya.
     *
     * @return array{0: int, 1: int}
     */
    public static function chunkPlan(int $size): array
    {
        if ($size <= 0) {
            throw new RuntimeException('Ukuran file video TikTok tidak valid (0 byte). Unggah ulang video terlebih dahulu.');
        }
        if ($size <= self::SINGLE_CHUNK_MAX) {
            return [$size, 1];
        }

        return [self::CHUNK, max(1, intdiv($size, self::CHUNK))];
    }

    public static function failReason(string $reason): string
    {
        return match ($reason) {
            'auth_removed' => 'akses akun TikTok dicabut, sambungkan ulang akun TikTok.',
            'duration_check_failed' => 'durasi video tidak sesuai aturan TikTok.',
            'file_format_check_failed' => 'format video tidak didukung TikTok.',
            'frame_rate_check_failed' => 'frame rate video tidak didukung TikTok.',
            'spam_risk_too_many_posts' => 'akun sudah terlalu banyak posting hari ini, coba posting dari aplikasi TikTok.',
            'spam_risk_user_banned_from_posting' => 'akun sedang dilarang posting oleh TikTok.',
            'spam_risk', 'spam_risk_text' => 'TikTok menilai postingan berisiko spam.',
            'internal' => 'gangguan di server TikTok, silakan coba lagi.',
            default => $reason !== '' ? $reason : 'alasan tidak disebutkan.',
        };
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function call(string $path, array $body): array
    {
        $token = $this->content->accessToken();
        $req = Http::timeout(30)->withToken($token)->withHeaders(['Content-Type' => 'application/json; charset=UTF-8']);
        $res = $body === [] ? $req->withBody('', 'application/json; charset=UTF-8')->post(self::API.$path) : $req->post(self::API.$path, $body);

        $json = $res->json();
        if (! is_array($json)) {
            throw new RuntimeException("HTTP {$res->status()} dari TikTok.");
        }
        $code = (string) ($json['error']['code'] ?? ($res->successful() ? 'ok' : 'http_'.$res->status()));
        if ($code !== 'ok') {
            throw new RuntimeException(self::errorMessage($code, (string) ($json['error']['message'] ?? '')));
        }

        return (array) ($json['data'] ?? []);
    }

    private static function errorMessage(string $code, string $message): string
    {
        return match ($code) {
            'unaudited_client_can_only_post_to_private_accounts' => 'Aplikasi TikTok belum lolos audit, jadi hanya bisa posting ke akun privat dengan privasi "Hanya saya".',
            'scope_not_authorized' => 'Akun TikTok belum memberi izin posting. Aktifkan posting TikTok di Setelan API lalu sambungkan ulang akun.',
            'access_token_invalid' => 'Token TikTok tidak berlaku. Sambungkan ulang akun TikTok di Setelan API.',
            'privacy_level_option_mismatch' => 'Pilihan privasi tidak sesuai dengan akun TikTok.',
            'reached_active_user_cap' => 'Kuota harian aplikasi TikTok habis, coba lagi besok.',
            'spam_risk_too_many_posts' => 'Akun sudah terlalu banyak posting hari ini.',
            'spam_risk_user_banned_from_posting' => 'Akun sedang dilarang posting oleh TikTok.',
            'rate_limit_exceeded' => 'Terlalu banyak permintaan ke TikTok, dicoba lagi nanti.',
            default => "[{$code}] ".mb_substr($message, 0, 200),
        };
    }
}
