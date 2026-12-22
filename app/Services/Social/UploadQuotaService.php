<?php

namespace App\Services\Social;

use App\Models\SocialBroadcast;
use App\Models\SocialPost;
use App\Services\TikTokContentService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Sisa jatah posting 24 jam per platform. Instagram dan Threads dibaca langsung dari API,
 * karena angka di dokumentasi Meta berbeda-beda. Facebook Reels dan TikTok dihitung dari catatan CRM.
 */
class UploadQuotaService
{
    private const CACHE_KEY = 'upload_quota_v1';

    private const CACHE_MINUTES = 10;

    /** Perkiraan batas TikTok per akun per hari menurut panduan TikTok, dibagi untuk semua aplikasi. */
    private const TIKTOK_DAILY = 15;

    private const THREADS_DAILY = 250;

    public function __construct(
        private readonly MetaConnectionService $meta,
        private readonly ThreadsConnectionService $threads,
        private readonly TikTokContentService $tiktok,
    ) {}

    /**
     * @return array<string, array{ready: bool, used: int, limit: int, upcoming: int, source: 'api'|'catatan', note: string}>
     */
    public function all(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget(self::CACHE_KEY);
        }

        return Cache::remember(self::CACHE_KEY, now()->addMinutes(self::CACHE_MINUTES), fn (): array => [
            SocialPost::FACEBOOK => $this->facebook(),
            SocialPost::INSTAGRAM => $this->instagram(),
            SocialPost::THREADS => $this->threadsQuota(),
            SocialPost::TIKTOK => $this->tiktokQuota(),
        ]);
    }

    /** @return array{ready: bool, used: int, limit: int, upcoming: int, source: 'api'|'catatan', note: string} */
    private function facebook(): array
    {
        return $this->row(
            $this->meta->canPublishFacebook(),
            $this->usedLocally(SocialPost::FACEBOOK, true),
            FacebookPublisher::DAILY_LIMIT,
            SocialPost::FACEBOOK,
            'catatan',
            'Batas Meta untuk Reels Halaman. Foto, teks, dan Story tidak memakai jatah ini.',
        );
    }

    /** @return array{ready: bool, used: int, limit: int, upcoming: int, source: 'api'|'catatan', note: string} */
    private function instagram(): array
    {
        $ready = $this->meta->canPublishInstagram();
        $page = $ready ? $this->meta->page() : null;
        if ($page !== null) {
            try {
                $res = $this->meta->json(Http::timeout(15)->get($this->meta->graphUrl($page['ig_id'].'/content_publishing_limit'), [
                    'fields' => 'quota_usage,config',
                    'access_token' => $page['token'],
                ]));
                $row = (array) (($res['data'] ?? [])[0] ?? []);
                $limit = (int) ($row['config']['quota_total'] ?? 0);
                if ($limit > 0) {
                    return $this->row(true, (int) ($row['quota_usage'] ?? 0), $limit, SocialPost::INSTAGRAM, 'api', 'Dibaca langsung dari Instagram.');
                }
            } catch (Throwable) {
                // Pakai catatan CRM di bawah.
            }
        }

        return $this->row($ready, $this->usedLocally(SocialPost::INSTAGRAM), InstagramPublisher::DAILY_LIMIT, SocialPost::INSTAGRAM, 'catatan', 'Perkiraan dari catatan CRM.');
    }

    /** @return array{ready: bool, used: int, limit: int, upcoming: int, source: 'api'|'catatan', note: string} */
    private function threadsQuota(): array
    {
        $ready = $this->threads->isConnected();
        if ($ready) {
            try {
                $account = $this->threads->account();
                $res = $this->threads->json(Http::timeout(15)->get(ThreadsConnectionService::API.$account['user_id'].'/threads_publishing_limit', [
                    'fields' => 'quota_usage,config',
                    'access_token' => $account['token'],
                ]));
                $row = (array) (($res['data'] ?? [])[0] ?? []);
                $limit = (int) ($row['config']['quota_total'] ?? 0);
                if ($limit > 0) {
                    return $this->row(true, (int) ($row['quota_usage'] ?? 0), $limit, SocialPost::THREADS, 'api', 'Dibaca langsung dari Threads.');
                }
            } catch (Throwable) {
                // Pakai catatan CRM di bawah.
            }
        }

        return $this->row($ready, $this->usedLocally(SocialPost::THREADS), self::THREADS_DAILY, SocialPost::THREADS, 'catatan', 'Perkiraan dari catatan CRM.');
    }

    /** @return array{ready: bool, used: int, limit: int, upcoming: int, source: 'api'|'catatan', note: string} */
    private function tiktokQuota(): array
    {
        return $this->row(
            $this->tiktok->canPublish() || $this->tiktok->canUploadDraft(),
            $this->usedLocally(SocialPost::TIKTOK),
            self::TIKTOK_DAILY,
            SocialPost::TIKTOK,
            'catatan',
            'TikTok tidak memberi angka sisa jatah. Sekitar 15 posting per hari per akun, termasuk dari aplikasi lain.',
        );
    }

    /** Posting yang mulai dikirim dalam 24 jam terakhir. */
    private function usedLocally(string $platform, bool $videoOnly = false): int
    {
        $since = now()->subDay();
        $posts = SocialPost::query()->where('platform', $platform)
            ->whereIn('status', [SocialPost::PUBLISHING, SocialPost::PROCESSING, SocialPost::PUBLISHED])
            ->where(fn ($q) => $q->where('started_at', '>=', $since)->orWhere('published_at', '>=', $since))
            ->count();
        if ($videoOnly) {
            return $posts;
        }

        return $posts + SocialBroadcast::query()->where('platform', $platform)
            ->where('format', '!=', SocialBroadcast::DRAF)
            ->whereIn('status', [SocialBroadcast::PUBLISHING, SocialBroadcast::PROCESSING, SocialBroadcast::PUBLISHED])
            ->where(fn ($q) => $q->where('started_at', '>=', $since)->orWhere('published_at', '>=', $since))
            ->count();
    }

    /** Jadwal yang akan tayang dalam 24 jam ke depan. */
    private function upcoming(string $platform): int
    {
        $until = now()->addDay();

        return SocialPost::query()->where('platform', $platform)->whereIn('status', SocialPost::PENDING)->where('scheduled_at', '<=', $until)->count()
            + SocialBroadcast::query()->where('platform', $platform)->where('status', SocialBroadcast::SCHEDULED)->where('scheduled_at', '<=', $until)->count();
    }

    /** @return array{ready: bool, used: int, limit: int, upcoming: int, source: 'api'|'catatan', note: string} */
    private function row(bool $ready, int $used, int $limit, string $platform, string $source, string $note): array
    {
        return ['ready' => $ready, 'used' => $used, 'limit' => $limit, 'upcoming' => $this->upcoming($platform), 'source' => $source, 'note' => $note];
    }
}
