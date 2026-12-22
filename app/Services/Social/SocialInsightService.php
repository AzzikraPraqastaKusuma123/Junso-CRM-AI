<?php

namespace App\Services\Social;

use App\Models\CrmSetting;
use App\Models\SocialBroadcast;
use App\Models\SocialInsight;
use App\Models\SocialPost;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Ambil angka performa konten Instagram, Facebook, dan Threads yang sudah tayang lewat CRM.
 *
 * - Instagram: /{media-id}/insights, butuh izin instagram_manage_insights.
 * - Facebook: likes, komentar, dan share dari kolom postingan dengan pages_read_engagement. Views dibaca dari
 *   insights bila Meta mengizinkan, butuh read_insights; bila ditolak, views dibiarkan kosong dan tidak ditebak.
 * - Threads: /{media-id}/insights, butuh threads_manage_insights.
 *
 * Hanya membaca data. Tidak ada yang diposting atau diubah di platform.
 */
class SocialInsightService
{
    public const STATUS_KEY = 'social_insights_status';

    public const PLATFORMS = [SocialPost::INSTAGRAM, SocialPost::FACEBOOK, SocialPost::THREADS];

    /** Konten yang lebih lama dari ini tidak diperbarui lagi. */
    private const DAYS = 90;

    private const PER_RUN = 60;

    public function __construct(
        private readonly MetaConnectionService $meta,
        private readonly ThreadsConnectionService $threads,
    ) {}

    /** @return array{synced: int, failed: int, blocked: list<string>} */
    public function sync(): array
    {
        $result = ['synced' => 0, 'failed' => 0, 'blocked' => []];
        $page = $this->meta->page();
        $threads = null;
        if ($this->threads->isConnected()) {
            try {
                $threads = $this->threads->account();
            } catch (Throwable) {
                $threads = null;
            }
        }
        $ready = [
            SocialPost::INSTAGRAM => ($page['ig_id'] ?? null) !== null,
            SocialPost::FACEBOOK => $page !== null,
            SocialPost::THREADS => $threads !== null,
        ];
        $blocked = [];

        foreach ($this->due() as $target) {
            $platform = $target['platform'];
            if (! $ready[$platform] || isset($blocked[$platform])) {
                continue;
            }
            try {
                $numbers = match ($platform) {
                    SocialPost::INSTAGRAM => $this->instagram($target['remote_id'], (string) $target['format'], (string) $page['token']),
                    SocialPost::FACEBOOK => $this->facebook($target['remote_id'], (string) $target['format'], (string) $page['token']),
                    SocialPost::THREADS => $this->threadsNumbers($target['remote_id'], (string) $threads['token']),
                };
                $this->store($target, $numbers + ['last_error' => null]);
                $this->setStatus($platform, true, null);
                $result['synced']++;
            } catch (RuntimeException $e) {
                if ($this->isPermission($e)) {
                    $blocked[$platform] = true;
                    $this->setStatus($platform, false, $this->permissionText($platform));
                    $result['blocked'][] = $platform;

                    continue;
                }
                $this->store($target, ['last_error' => mb_substr($e->getMessage(), 0, 300)], false);
                $result['failed']++;
            }
        }

        return $result;
    }

    /**
     * Status per platform untuk halaman Analitik.
     *
     * @return array<string, array{ok: bool|null, error: string|null, checked_at: string|null}>
     */
    public static function status(): array
    {
        $saved = json_decode((string) CrmSetting::get(self::STATUS_KEY, '{}'), true);
        $out = [];
        foreach (self::PLATFORMS as $p) {
            $row = is_array($saved[$p] ?? null) ? $saved[$p] : [];
            $out[$p] = ['ok' => $row['ok'] ?? null, 'error' => $row['error'] ?? null, 'checked_at' => $row['checked_at'] ?? null];
        }

        return $out;
    }

    /**
     * Konten tayang yang perlu diperbarui: yang baru tayang tiap jam, yang lebih lama tiap 12 jam.
     *
     * @return list<array{platform: string, remote_id: string, format: string|null, title: string|null, url: string|null, created_by: int|null, posted_at: mixed, social_post_id: int|null, social_broadcast_id: int|null}>
     */
    private function due(): array
    {
        $since = now()->subDays(self::DAYS);
        $targets = [];

        SocialPost::query()->with('item:id,title')->where('status', SocialPost::PUBLISHED)->whereIn('platform', self::PLATFORMS)
            ->whereNotNull('remote_post_id')->where('published_at', '>=', $since)->get()
            ->each(function (SocialPost $p) use (&$targets): void {
                $targets[] = [
                    'platform' => $p->platform, 'remote_id' => (string) $p->remote_post_id,
                    'format' => $p->platform === SocialPost::THREADS ? 'feed' : 'reels',
                    'title' => $p->item->title ?? null, 'url' => $p->post_url, 'created_by' => $p->created_by, 'posted_at' => $p->published_at,
                    'social_post_id' => $p->id, 'social_broadcast_id' => null,
                ];
            });
        SocialBroadcast::query()->where('status', SocialBroadcast::PUBLISHED)->whereIn('platform', self::PLATFORMS)
            ->whereNotNull('remote_post_id')->where('published_at', '>=', $since)->get()
            ->each(function (SocialBroadcast $b) use (&$targets): void {
                $targets[] = [
                    'platform' => $b->platform, 'remote_id' => (string) $b->remote_post_id, 'format' => $b->format,
                    'title' => $b->title, 'url' => $b->post_url, 'created_by' => $b->created_by, 'posted_at' => $b->published_at,
                    'social_post_id' => null, 'social_broadcast_id' => $b->id,
                ];
            });

        $known = SocialInsight::query()->get(['platform', 'remote_id', 'synced_at'])->keyBy(fn (SocialInsight $i): string => $i->platform.'|'.$i->remote_id);
        $due = array_filter($targets, function (array $t) use ($known): bool {
            $synced = $known[$t['platform'].'|'.$t['remote_id']]->synced_at ?? null;
            if ($synced === null) {
                return true;
            }
            $fresh = $t['posted_at'] !== null && $t['posted_at']->gt(now()->subDays(3));

            return $synced->lt(now()->subMinutes($fresh ? 55 : 60 * 12));
        });
        usort($due, fn (array $a, array $b): int => ($b['posted_at']?->getTimestamp() ?? 0) <=> ($a['posted_at']?->getTimestamp() ?? 0));

        return array_slice(array_values($due), 0, self::PER_RUN);
    }

    /** @return array<string, int|null> */
    private function instagram(string $mediaId, string $format, string $token): array
    {
        $metrics = $format === SocialBroadcast::STORY ? ['views', 'reach'] : ['views', 'reach', 'likes', 'comments', 'shares', 'saved'];
        $values = $this->metricValues($this->get($this->meta->graphUrl($mediaId.'/insights'), ['metric' => implode(',', $metrics), 'access_token' => $token]));

        return [
            'views' => $values['views'] ?? null, 'reach' => $values['reach'] ?? null, 'likes' => $values['likes'] ?? null,
            'comments' => $values['comments'] ?? null, 'shares' => $values['shares'] ?? null, 'saves' => $values['saved'] ?? null,
        ];
    }

    /** @return array<string, int|null> */
    private function facebook(string $id, string $format, string $token): array
    {
        $reel = $format === 'reels' || ! str_contains($id, '_');
        $fields = $reel ? 'likes.summary(true).limit(0),comments.summary(true).limit(0)' : 'likes.summary(true).limit(0),comments.summary(true).limit(0),shares';
        $info = $this->get($this->meta->graphUrl($id), ['fields' => $fields, 'access_token' => $token]);
        $out = [
            'likes' => isset($info['likes']['summary']['total_count']) ? (int) $info['likes']['summary']['total_count'] : null,
            'comments' => isset($info['comments']['summary']['total_count']) ? (int) $info['comments']['summary']['total_count'] : null,
            'shares' => $reel ? null : (int) ($info['shares']['count'] ?? 0),
            'views' => null,
            'reach' => null,
        ];

        // Views butuh read_insights. Nama metriknya sering diganti Meta; bila ditolak, angka dibiarkan kosong.
        try {
            $values = $reel
                ? $this->metricValues($this->get($this->meta->graphUrl($id.'/video_insights'), ['metric' => 'fb_reels_total_plays', 'access_token' => $token]))
                : $this->metricValues($this->get($this->meta->graphUrl($id.'/insights'), ['metric' => 'post_media_view,post_total_media_view_unique', 'access_token' => $token]));
            $out['views'] = $values['fb_reels_total_plays'] ?? $values['post_media_view'] ?? null;
            $out['reach'] = $values['post_total_media_view_unique'] ?? null;
        } catch (RuntimeException) {
            // Likes, komentar, dan share tetap disimpan.
        }

        return $out;
    }

    /** @return array<string, int|null> */
    private function threadsNumbers(string $mediaId, string $token): array
    {
        $values = $this->metricValues($this->get(ThreadsConnectionService::API.$mediaId.'/insights', ['metric' => 'views,likes,replies,reposts,quotes,shares', 'access_token' => $token]));
        $shares = isset($values['shares']) || isset($values['reposts']) ? (int) ($values['shares'] ?? 0) + (int) ($values['reposts'] ?? 0) : null;

        return ['views' => $values['views'] ?? null, 'reach' => null, 'likes' => $values['likes'] ?? null, 'comments' => $values['replies'] ?? null, 'shares' => $shares, 'saves' => null];
    }

    /**
     * Isi data[] insights menjadi nama metrik ke angka. Meta memakai values[0].value atau total_value.value.
     *
     * @param  array<string, mixed>  $json
     * @return array<string, int>
     */
    private function metricValues(array $json): array
    {
        $out = [];
        foreach ((array) ($json['data'] ?? []) as $row) {
            $name = (string) ($row['name'] ?? '');
            $value = $row['total_value']['value'] ?? $row['values'][0]['value'] ?? null;
            if ($name !== '' && is_numeric($value)) {
                $out[$name] = (int) $value;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function get(string $url, array $query): array
    {
        $res = Http::timeout(20)->get($url, $query);
        if ($res->failed() || isset($res->json()['error'])) {
            $error = (array) ($res->json('error') ?? []);
            throw new RuntimeException((string) ($error['message'] ?? 'Platform menolak permintaan ('.$res->status().').'), (int) ($error['code'] ?? $res->status()));
        }

        return (array) $res->json();
    }

    /** Kode Meta 10 dan 200 sampai 299 berarti izin belum diberikan. */
    private function isPermission(RuntimeException $e): bool
    {
        $code = $e->getCode();

        return $code === 10 || ($code >= 200 && $code <= 299) || str_contains(strtolower($e->getMessage()), 'permission');
    }

    private function permissionText(string $platform): string
    {
        return match ($platform) {
            SocialPost::INSTAGRAM => 'Izin instagram_manage_insights belum diberikan. Setelah App Review Meta disetujui, Administrator menyambungkan ulang Meta di Setelan API.',
            SocialPost::FACEBOOK => 'Izin membaca postingan Halaman belum diberikan. Administrator perlu menyambungkan ulang Meta di Setelan API.',
            default => 'Izin threads_manage_insights belum diberikan. Administrator perlu menyambungkan ulang Threads di menu Jadwal AI.',
        };
    }

    /**
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>  $numbers
     */
    private function store(array $target, array $numbers, bool $synced = true): void
    {
        /** @var SocialInsight $row */
        $row = SocialInsight::query()->firstOrNew(['platform' => $target['platform'], 'remote_id' => $target['remote_id']]);
        $row->fill([
            'social_post_id' => $target['social_post_id'],
            'social_broadcast_id' => $target['social_broadcast_id'],
            'format' => $target['format'],
            'title' => $target['title'] !== null ? mb_substr((string) $target['title'], 0, 200) : null,
            'url' => $target['url'],
            'created_by' => $target['created_by'],
            'posted_at' => $target['posted_at'],
        ] + $numbers);
        if ($synced) {
            $row->synced_at = now();
        } elseif (! $row->exists) {
            // Gagal pertama kali: dicoba lagi pada putaran berikutnya.
            $row->synced_at = null;
        }
        $row->save();
    }

    private function setStatus(string $platform, bool $ok, ?string $error): void
    {
        $saved = json_decode((string) CrmSetting::get(self::STATUS_KEY, '{}'), true);
        $saved = is_array($saved) ? $saved : [];
        $saved[$platform] = ['ok' => $ok, 'error' => $error, 'checked_at' => now()->toIso8601String()];
        CrmSetting::set(self::STATUS_KEY, json_encode($saved));
    }
}
