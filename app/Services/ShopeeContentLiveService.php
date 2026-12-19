<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\ContentPost;
use App\Models\CrmSetting;
use App\Models\LiveSession;
use App\Models\LiveSessionSnapshot;
use App\Models\SyncLog;
use App\Models\SystemAlert;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Integrasi resmi Shopee Open Platform v2 untuk 2 App Type terpisah:
 *
 * 1. Shopee Video Management (`v2.video.*`) — tarik daftar video & metriknya ke `content_posts` (platform = shopee).
 * 2. Shopee Livestream Management (`v2.livestream.*`) — User-type API (wajib `user_id` & signature
 *    `partner_id + path + timestamp + access_token + user_id`) untuk memantau sesi Shopee Live aktif
 *    (detail sesi, penonton real-time, likes, komentar 10 detik terakhir, produk di keranjang).
 */
class ShopeeContentLiveService
{
    private const VIDEO_TOKEN_KEY = 'shopee_video_tokens';

    private const LIVE_TOKEN_KEY = 'shopee_live_tokens';

    public function __construct(
        private readonly CrmSettingsService $settings,
        private readonly ?SystemAlertService $alerts = null,
    ) {}

    private function alerts(): SystemAlertService
    {
        return $this->alerts ?? app(SystemAlertService::class);
    }

    // -------------------------------------------------------------------------
    // Status & Konfigurasi
    // -------------------------------------------------------------------------

    public function isVideoConfigured(): bool
    {
        return $this->videoPartnerId() !== '' && $this->videoPartnerKey() !== '';
    }

    public function isVideoConnected(): bool
    {
        $tok = $this->tokens(self::VIDEO_TOKEN_KEY);

        return ($tok['refresh_token'] ?? '') !== '' && (($tok['shop_id'] ?? '') !== '' || ($tok['user_id'] ?? '') !== '');
    }

    public function isLiveConfigured(): bool
    {
        return $this->livePartnerId() !== '' && $this->livePartnerKey() !== '';
    }

    public function isLiveConnected(): bool
    {
        $tok = $this->tokens(self::LIVE_TOKEN_KEY);

        return ($tok['refresh_token'] ?? '') !== '' && ($tok['user_id'] ?? '') !== '';
    }

    /**
     * @return array<string, mixed>
     */
    public function videoStatus(): array
    {
        $tok = $this->tokens(self::VIDEO_TOKEN_KEY);

        return [
            'configured' => $this->isVideoConfigured(),
            'connected' => $this->isVideoConnected(),
            'account_id' => ($tok['shop_id'] ?? '') !== '' ? 'Shop #'.$tok['shop_id'] : (($tok['user_id'] ?? '') !== '' ? 'User #'.$tok['user_id'] : null),
            'last_synced_at' => CrmSetting::get('shopee_video_synced_at'),
            'last_error' => CrmSetting::get('shopee_video_last_error'),
            'redirect_uri' => route('shopee-video.callback'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function liveStatus(): array
    {
        $tok = $this->tokens(self::LIVE_TOKEN_KEY);

        return [
            'configured' => $this->isLiveConfigured(),
            'connected' => $this->isLiveConnected(),
            'user_id' => ($tok['user_id'] ?? '') !== '' ? (string) $tok['user_id'] : null,
            'active_session_id' => CrmSetting::get('shopee_live_active_session_id'),
            'last_synced_at' => CrmSetting::get('shopee_live_synced_at'),
            'last_error' => CrmSetting::get('shopee_live_last_error'),
            'redirect_uri' => route('shopee-live.callback'),
        ];
    }

    // -------------------------------------------------------------------------
    // OAuth Authorization URL & Token Exchange
    // -------------------------------------------------------------------------

    public function videoAuthorizeUrl(): ?string
    {
        if (! $this->isVideoConfigured()) {
            return null;
        }

        return $this->buildAuthUrl($this->videoPartnerId(), $this->videoPartnerKey(), route('shopee-video.callback'));
    }

    public function liveAuthorizeUrl(): ?string
    {
        if (! $this->isLiveConfigured()) {
            return null;
        }

        return $this->buildAuthUrl($this->livePartnerId(), $this->livePartnerKey(), route('shopee-live.callback'));
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function exchangeVideoCode(string $code, ?string $shopId = null, ?string $userId = null): array
    {
        if (! $this->isVideoConfigured()) {
            return ['ok' => false, 'message' => 'Partner ID / Partner Key Shopee Video belum diisi di Setelan API.'];
        }

        try {
            $payload = ['code' => $code, 'partner_id' => (int) $this->videoPartnerId()];
            if ($shopId !== null && $shopId !== '') {
                $payload['shop_id'] = (int) $shopId;
            } elseif ($userId !== null && $userId !== '') {
                $payload['main_account_id'] = (int) $userId;
            }

            $res = $this->tokenPost($this->videoPartnerId(), $this->videoPartnerKey(), '/api/v2/auth/token/get', $payload);
            $resolvedShopId = (string) ($shopId ?: ($res['shop_id_list'][0] ?? ''));
            $resolvedUserId = (string) ($userId ?: ($res['user_id_list'][0] ?? $res['user_id'] ?? ''));

            $this->saveTokens(self::VIDEO_TOKEN_KEY, [
                'access_token' => (string) $res['access_token'],
                'refresh_token' => (string) ($res['refresh_token'] ?? ''),
                'shop_id' => $resolvedShopId,
                'user_id' => $resolvedUserId,
                'expires_at' => now()->addSeconds(max(60, (int) ($res['expire_in'] ?? 14400)))->toIso8601String(),
                'refresh_expires_at' => now()->addDays(30)->toIso8601String(),
            ]);

            CrmSetting::set('shopee_video_last_error', null);
            $this->alerts()->resolveByCode('shopee_video.not_connected', null, 'Shopee Video API berhasil disambungkan.');
            $this->alerts()->resolveByCode('shopee_video.sync_failed', null, 'Otorisasi ulang Shopee Video API berhasil.');
            $this->alerts()->resolveByCode('shopee_video.token_expired', null, 'Token Shopee Video diperbarui.');

            return ['ok' => true, 'message' => 'Shopee Video API berhasil terhubung.'];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'OAuth Shopee Video gagal: '.$e->getMessage()];
        }
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function exchangeLiveCode(string $code, ?string $userId = null, ?string $shopId = null): array
    {
        if (! $this->isLiveConfigured()) {
            return ['ok' => false, 'message' => 'Partner ID / Partner Key Shopee Live belum diisi di Setelan API.'];
        }

        try {
            $payload = ['code' => $code, 'partner_id' => (int) $this->livePartnerId()];
            if ($shopId !== null && $shopId !== '') {
                $payload['shop_id'] = (int) $shopId;
            } elseif ($userId !== null && $userId !== '') {
                $payload['user_id'] = (int) $userId;
            }

            $res = $this->tokenPost($this->livePartnerId(), $this->livePartnerKey(), '/api/v2/auth/token/get', $payload);
            $resolvedUserId = (string) ($userId ?: ($res['user_id_list'][0] ?? $res['user_id'] ?? $shopId ?? ''));
            $resolvedShopId = (string) ($shopId ?: ($res['shop_id_list'][0] ?? ''));

            if ($resolvedUserId === '') {
                return ['ok' => false, 'message' => 'Shopee Live OAuth tidak mengembalikan user_id. Pastikan App bertipe Livestream Management.'];
            }

            $this->saveTokens(self::LIVE_TOKEN_KEY, [
                'access_token' => (string) $res['access_token'],
                'refresh_token' => (string) ($res['refresh_token'] ?? ''),
                'user_id' => $resolvedUserId,
                'shop_id' => $resolvedShopId,
                'expires_at' => now()->addSeconds(max(60, (int) ($res['expire_in'] ?? 14400)))->toIso8601String(),
                'refresh_expires_at' => now()->addDays(30)->toIso8601String(),
            ]);

            CrmSetting::set('shopee_live_last_error', null);
            $this->alerts()->resolveByCode('shopee_live.not_connected', null, 'Shopee Live API berhasil disambungkan.');
            $this->alerts()->resolveByCode('shopee_live.sync_failed', null, 'Otorisasi ulang Shopee Live API berhasil.');
            $this->alerts()->resolveByCode('shopee_live.token_expired', null, 'Token Shopee Live diperbarui.');

            return ['ok' => true, 'message' => "Shopee Live API (User ID {$resolvedUserId}) berhasil terhubung."];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'OAuth Shopee Live gagal: '.$e->getMessage()];
        }
    }

    public function disconnectVideo(): void
    {
        CrmSetting::set(self::VIDEO_TOKEN_KEY, null);
        CrmSetting::set('shopee_video_last_error', null);
    }

    public function disconnectLive(): void
    {
        CrmSetting::set(self::LIVE_TOKEN_KEY, null);
        CrmSetting::set('shopee_live_last_error', null);
        CrmSetting::set('shopee_live_active_session_id', null);
    }

    // -------------------------------------------------------------------------
    // Uji Koneksi & Kesehatan Token
    // -------------------------------------------------------------------------

    /**
     * @return array{ok: bool, message: string}
     */
    public function testVideoConnection(): array
    {
        if (! $this->isVideoConfigured()) {
            return ['ok' => false, 'message' => 'Partner ID/Key Shopee Video belum diisi.'];
        }
        if (! $this->isVideoConnected()) {
            return ['ok' => false, 'message' => 'Akun Shopee Video belum di-authorize.'];
        }

        try {
            $res = $this->callVideoApi('GET', '/api/v2/video/get_video_list', [
                'offset' => 0,
                'page_size' => 1,
                'list_type' => 1,
            ]);
            if (! empty($res['error'])) {
                $msg = (string) ($res['message'] ?? $res['error']);
                $this->reportVideoFailure($msg);

                return ['ok' => false, 'message' => 'Shopee Video error: '.$msg];
            }

            CrmSetting::set('shopee_video_last_error', null);
            $this->alerts()->resolveByCode('shopee_video.sync_failed', null, 'Koneksi Shopee Video API sehat.');

            return ['ok' => true, 'message' => 'Terhubung ke Shopee Video API.'];
        } catch (Throwable $e) {
            $this->reportVideoFailure($e->getMessage());

            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function testLiveConnection(): array
    {
        if (! $this->isLiveConfigured()) {
            return ['ok' => false, 'message' => 'Partner ID/Key Shopee Live belum diisi.'];
        }
        if (! $this->isLiveConnected()) {
            return ['ok' => false, 'message' => 'Akun Shopee Live (User OAuth) belum di-authorize.'];
        }

        try {
            // Pastikan access token segar (refresh otomatis bila < 10 menit lagi habis).
            $this->freshLiveTokens();

            $activeSessionId = (int) (CrmSetting::get('shopee_live_active_session_id') ?? 0);
            if ($activeSessionId > 0) {
                $res = $this->callLiveApi('GET', '/api/v2/livestream/get_session_detail', [
                    'session_id' => $activeSessionId,
                ]);
                if (! empty($res['error'])) {
                    $msg = (string) ($res['message'] ?? $res['error']);
                    $this->reportLiveFailure($msg);

                    return ['ok' => false, 'message' => 'Shopee Live error: '.$msg];
                }
            }

            CrmSetting::set('shopee_live_last_error', null);
            $this->alerts()->resolveByCode('shopee_live.sync_failed', null, 'Koneksi Shopee Live API sehat.');

            return ['ok' => true, 'message' => 'Token Shopee Live API aktif dan valid.'];
        } catch (Throwable $e) {
            $this->reportLiveFailure($e->getMessage());

            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Periksa status koneksi & masa berlaku refresh token Shopee Video + Shopee Live.
     *
     * @return array{video_ok: bool, live_ok: bool}
     */
    public function checkTokenHealth(): array
    {
        $videoOk = $this->checkOneHealth(
            configured: $this->isVideoConfigured(),
            connected: $this->isVideoConnected(),
            tokenKey: self::VIDEO_TOKEN_KEY,
            prefix: 'shopee_video',
            label: 'Shopee Video API',
            lastErrorKey: 'shopee_video_last_error',
        );

        $liveOk = $this->checkOneHealth(
            configured: $this->isLiveConfigured(),
            connected: $this->isLiveConnected(),
            tokenKey: self::LIVE_TOKEN_KEY,
            prefix: 'shopee_live',
            label: 'Shopee Live API',
            lastErrorKey: 'shopee_live_last_error',
        );

        return ['video_ok' => $videoOk, 'live_ok' => $liveOk];
    }

    private function checkOneHealth(
        bool $configured,
        bool $connected,
        string $tokenKey,
        string $prefix,
        string $label,
        string $lastErrorKey,
    ): bool {
        if (! $configured) {
            return true;
        }

        if (! $connected) {
            $this->alerts()->report(
                code: "{$prefix}.not_connected",
                title: "{$label} belum di-authorize",
                message: "Partner ID dan Partner Key {$label} sudah diisi, tetapi akun Shopee belum disambungkan.",
                severity: SystemAlert::SEVERITY_WARNING,
                actionHint: "Buka Setelan API (/settings) → kartu Shopee Video dan Live lalu klik Sambungkan {$label}.",
                actionUrl: '/settings',
            );

            return false;
        }

        $this->alerts()->resolveByCode("{$prefix}.not_connected", null, "{$label} tersambung.");

        $tokens = $this->tokens($tokenKey);
        $refreshExp = isset($tokens['refresh_expires_at']) ? Carbon::parse((string) $tokens['refresh_expires_at']) : null;

        if ($refreshExp !== null && $refreshExp->lte(now())) {
            $this->alerts()->report(
                code: "{$prefix}.token_expired",
                title: "Refresh token {$label} kedaluwarsa",
                message: "Token {$label} berakhir pada ".$refreshExp->timezone('Asia/Jakarta')->format('d M Y H:i').' WIB.',
                severity: SystemAlert::SEVERITY_CRITICAL,
                actionHint: "Buka Setelan API (/settings) lalu klik Sambungkan Ulang {$label}.",
                actionUrl: '/settings',
            );
            $this->alerts()->resolveByCode("{$prefix}.token_expiring", null, 'Digantikan oleh alert token kedaluwarsa.');

            return false;
        }

        if ($refreshExp !== null && $refreshExp->lte(now()->addDays(5))) {
            $this->alerts()->report(
                code: "{$prefix}.token_expiring",
                title: "Refresh token {$label} segera habis (< 5 hari)",
                message: "Token {$label} berakhir pada ".$refreshExp->timezone('Asia/Jakarta')->format('d M Y H:i').' WIB.',
                severity: SystemAlert::SEVERITY_WARNING,
                actionHint: "Buka Setelan API (/settings) lalu klik Sambungkan Ulang {$label}.",
                actionUrl: '/settings',
            );
            $this->alerts()->resolveByCode("{$prefix}.token_expired", null, 'Token kembali aktif.');

            return false;
        }

        $this->alerts()->resolveByCode("{$prefix}.token_expired", null, "Token {$label} aktif.");
        $this->alerts()->resolveByCode("{$prefix}.token_expiring", null, "Token {$label} aktif.");

        return trim((string) (CrmSetting::get($lastErrorKey) ?? '')) === '';
    }

    // -------------------------------------------------------------------------
    // Sinkronisasi Shopee Video (v2.video.get_video_list & get_video_detail)
    // -------------------------------------------------------------------------

    /**
     * @return array{ok: bool, synced: int, created: int, message: string}
     */
    public function syncVideos(int $maxPages = 15): array
    {
        if (! $this->isVideoConfigured() || ! $this->isVideoConnected()) {
            return ['ok' => false, 'synced' => 0, 'created' => 0, 'message' => 'Shopee Video API belum disambungkan.'];
        }

        $synced = 0;
        $created = 0;
        $offset = 0;

        try {
            for ($page = 0; $page < $maxPages; $page++) {
                $res = $this->callVideoApi('GET', '/api/v2/video/get_video_list', [
                    'offset' => $offset,
                    'page_size' => 20,
                    'list_type' => 1,
                ]);

                if (! empty($res['error'])) {
                    throw new RuntimeException((string) ($res['message'] ?? $res['error']));
                }

                $rows = (array) ($res['response']['video_list'] ?? $res['response']['list'] ?? []);
                foreach ($rows as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $videoId = trim((string) ($row['video_id'] ?? $row['id'] ?? ''));
                    if ($videoId === '') {
                        continue;
                    }

                    // Tarik metrik lengkap bila list belum menyertakan view/like.
                    $detailRow = $row;
                    if (! isset($row['views']) && ! isset($row['view_count'])) {
                        $detail = $this->callVideoApi('GET', '/api/v2/video/get_video_detail', ['video_id' => $videoId]);
                        if (empty($detail['error']) && is_array($detail['response'] ?? null)) {
                            $detailRow = array_merge($row, (array) $detail['response']);
                        }
                    }

                    $wasNew = $this->upsertShopeeVideo($videoId, $detailRow);
                    $synced++;
                    $created += $wasNew ? 1 : 0;
                }

                $hasMore = (bool) ($res['response']['has_more'] ?? $res['response']['more'] ?? false);
                if (! $hasMore || $rows === []) {
                    break;
                }
                $offset = (int) ($res['response']['next_offset'] ?? ($offset + count($rows)));
            }
        } catch (Throwable $e) {
            $msg = 'Sinkron Shopee Video gagal: '.$e->getMessage();
            $this->reportVideoFailure($msg);
            $this->log('shopee_video.sync', 'failed', $msg);

            return ['ok' => false, 'synced' => $synced, 'created' => $created, 'message' => $msg];
        }

        CrmSetting::set('shopee_video_synced_at', now()->toIso8601String());
        CrmSetting::set('shopee_video_last_error', null);
        $this->alerts()->resolveByCode('shopee_video.sync_failed', null, 'Sinkron Shopee Video kembali normal.');
        $this->alerts()->resolveByCode('shopee_video.not_connected', null, 'Shopee Video tersambung.');

        $msg = "Sinkron {$synced} konten dari Shopee Video API ({$created} baru).";
        $this->log('shopee_video.sync', 'success', $msg);

        return ['ok' => true, 'synced' => $synced, 'created' => $created, 'message' => $msg];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function upsertShopeeVideo(string $videoId, array $row): bool
    {
        $existing = ContentPost::query()->where('platform', 'shopee')->where('external_id', $videoId)->first();

        $title = trim((string) ($row['title'] ?? $row['caption'] ?? $row['description'] ?? ''));
        if ($title === '') {
            $title = $existing?->title ?: "Shopee Video #{$videoId}";
        }

        $postedAt = isset($row['post_time']) && is_numeric($row['post_time'])
            ? Carbon::createFromTimestamp((int) $row['post_time'])
            : (isset($row['create_time']) && is_numeric($row['create_time'])
                ? Carbon::createFromTimestamp((int) $row['create_time'])
                : ($existing?->posted_at ?? now()));

        $values = [
            'title' => mb_substr($title, 0, 180),
            'url' => ($u = trim((string) ($row['share_url'] ?? $row['video_url'] ?? ''))) !== '' ? mb_substr($u, 0, 500) : $existing?->url,
            'cover_url' => ($c = trim((string) ($row['cover_image_url'] ?? $row['cover_url'] ?? ''))) !== '' ? mb_substr($c, 0, 1000) : $existing?->cover_url,
            'posted_at' => $postedAt,
            'duration_seconds' => max((int) ($row['duration'] ?? 0), (int) ($existing?->duration_seconds ?? 0)),
            'views' => max((int) ($row['views'] ?? $row['view_count'] ?? 0), (int) ($existing?->views ?? 0)),
            'likes' => max((int) ($row['likes'] ?? $row['like_count'] ?? 0), (int) ($existing?->likes ?? 0)),
            'comments' => max((int) ($row['comments'] ?? $row['comment_count'] ?? 0), (int) ($existing?->comments ?? 0)),
            'shares' => max((int) ($row['shares'] ?? $row['share_count'] ?? 0), (int) ($existing?->shares ?? 0)),
            'orders_count' => max((int) ($row['orders'] ?? $row['order_count'] ?? 0), (int) ($existing?->orders_count ?? 0)),
            'gmv' => max((int) round((float) ($row['gmv'] ?? $row['sales'] ?? 0)), (int) ($existing?->gmv ?? 0)),
        ];

        if ($existing !== null) {
            $existing->update($values);

            return false;
        }

        ContentPost::query()->create($values + [
            'platform' => 'shopee',
            'external_id' => $videoId,
            'source' => 'shopee',
            'account_type' => 'official',
            'pillar' => 'lainnya',
        ]);

        return true;
    }

    // -------------------------------------------------------------------------
    // Sinkronisasi Shopee Live (v2.livestream.*) — User-type API (user_id)
    // -------------------------------------------------------------------------

    /**
     * Tarik detail & metrik real-time satu sesi Shopee Live berdasarkan session_id,
     * simpan ke `live_sessions` (platform = shopee) + snapshot per menit.
     *
     * @return array{ok: bool, session_id: int, is_live: bool, viewers: int, views: int, likes: int, comments: int, message: string}
     */
    public function syncLiveSession(int $sessionId, bool $trackAsActive = true): array
    {
        $empty = ['ok' => false, 'session_id' => $sessionId, 'is_live' => false, 'viewers' => 0, 'views' => 0, 'likes' => 0, 'comments' => 0, 'message' => ''];

        if (! $this->isLiveConfigured() || ! $this->isLiveConnected()) {
            $empty['message'] = 'Shopee Live API belum disambungkan.';

            return $empty;
        }

        if ($sessionId <= 0) {
            $empty['message'] = 'Session ID Shopee Live harus berupa angka positif.';

            return $empty;
        }

        try {
            $detail = $this->callLiveApi('GET', '/api/v2/livestream/get_session_detail', ['session_id' => $sessionId]);
            if (! empty($detail['error'])) {
                throw new RuntimeException((string) ($detail['message'] ?? $detail['error']));
            }

            $metric = $this->callLiveApi('GET', '/api/v2/livestream/get_session_metric', ['session_id' => $sessionId]);
            if (! empty($metric['error'])) {
                throw new RuntimeException((string) ($metric['message'] ?? $metric['error']));
            }

            $items = $this->callLiveApi('GET', '/api/v2/livestream/get_recent_item_list', ['session_id' => $sessionId, 'offset' => 0, 'page_size' => 50]);

            $d = (array) ($detail['response'] ?? []);
            $m = (array) ($metric['response'] ?? []);

            $statusRaw = (int) ($d['status'] ?? 0); // 1 = ongoing/live, 2 = ended (Shopee convention)
            $isLive = $statusRaw === 1 || strtolower((string) ($d['status'] ?? '')) === 'ongoing';
            $startedAt = isset($d['start_time']) && is_numeric($d['start_time']) && (int) $d['start_time'] > 0
                ? Carbon::createFromTimestamp((int) $d['start_time'])
                : now();
            $endedAt = ! $isLive && isset($d['end_time']) && is_numeric($d['end_time']) && (int) $d['end_time'] > 0
                ? Carbon::createFromTimestamp((int) $d['end_time'])
                : ($isLive ? null : now());

            $currentViewers = (int) ($m['ccu'] ?? $m['concurrent_users'] ?? $m['current_viewers'] ?? 0);
            $viewsTotal = (int) ($m['views'] ?? $m['total_views'] ?? $m['view_count'] ?? 0);
            $peakViewers = max($currentViewers, (int) ($m['pcu'] ?? $m['peak_viewers'] ?? 0));
            $likes = (int) ($m['likes'] ?? $m['like_count'] ?? 0);
            $comments = (int) ($m['comments'] ?? $m['comment_count'] ?? 0);
            $shares = (int) ($m['shares'] ?? $m['share_count'] ?? 0);
            $orders = (int) ($m['placed_order'] ?? $m['orders'] ?? 0);
            $gmv = (int) round((float) ($m['placed_gmv'] ?? $m['gmv'] ?? 0));
            $pinnedCount = count((array) ($items['response']['list'] ?? $items['response']['item_list'] ?? []));

            $extId = (string) $sessionId;
            $existing = LiveSession::query()->where('platform', 'shopee')->where('external_id', $extId)->first();

            $attrs = [
                'host_name' => mb_substr((string) ($d['host_name'] ?? $d['username'] ?? $existing?->host_name ?? 'Shopee Live Host'), 0, 120),
                'title' => mb_substr((string) ($d['title'] ?? $existing?->title ?? "Shopee Live #{$sessionId}"), 0, 180),
                'live_url' => ($u = trim((string) ($d['share_url'] ?? $d['play_url'] ?? ''))) !== '' ? mb_substr($u, 0, 500) : $existing?->live_url,
                'started_at' => $existing?->started_at ?? $startedAt,
                'ended_at' => $endedAt,
                'is_live' => $isLive,
                'current_viewers' => $isLive ? $currentViewers : 0,
                'views_total' => max($viewsTotal, (int) ($existing?->views_total ?? 0)),
                'viewers_total' => max($viewsTotal, (int) ($existing?->viewers_total ?? 0)),
                'peak_viewers' => max($peakViewers, (int) ($existing?->peak_viewers ?? 0)),
                'likes_count' => max($likes, (int) ($existing?->likes_count ?? 0)),
                'comments_count' => max($comments, (int) ($existing?->comments_count ?? 0)),
                'shares_count' => max($shares, (int) ($existing?->shares_count ?? 0)),
                'products_pinned' => max($pinnedCount, (int) ($existing?->products_pinned ?? 0)),
                'orders_count' => max($orders, (int) ($existing?->orders_count ?? 0)),
                'gmv' => max($gmv, (int) ($existing?->gmv ?? 0)),
                'last_seen_at' => now(),
                'metrics_updated_at' => now(),
            ];

            if ($existing !== null) {
                $existing->update($attrs);
                $session = $existing;
            } else {
                $session = LiveSession::query()->create($attrs + [
                    'platform' => 'shopee',
                    'external_id' => $extId,
                    'source' => 'shopee',
                    'account_type' => 'official',
                ]);
            }

            LiveSessionSnapshot::query()->create([
                'live_session_id' => $session->id,
                'captured_at' => now(),
                'current_viewers' => $currentViewers,
                'views_total' => $session->views_total,
                'likes_count' => $session->likes_count,
                'orders_count' => $session->orders_count,
                'gmv' => $session->gmv,
            ]);

            if ($trackAsActive) {
                CrmSetting::set('shopee_live_active_session_id', $isLive ? (string) $sessionId : null);
            }
            CrmSetting::set('shopee_live_synced_at', now()->toIso8601String());
            CrmSetting::set('shopee_live_last_error', null);
            $this->alerts()->resolveByCode('shopee_live.sync_failed', null, 'Sinkron Shopee Live kembali normal.');
            $this->alerts()->resolveByCode('shopee_live.not_connected', null, 'Shopee Live tersambung.');

            $msg = "Shopee Live #{$sessionId} tersinkron (".($isLive ? 'SEDANG LIVE' : 'Selesai').", {$viewsTotal} views, {$currentViewers} penonton saat ini).";
            $this->log('shopee_live.sync', 'success', $msg);

            return [
                'ok' => true,
                'session_id' => $sessionId,
                'is_live' => $isLive,
                'viewers' => $currentViewers,
                'views' => $session->views_total,
                'likes' => $session->likes_count,
                'comments' => $session->comments_count,
                'message' => $msg,
            ];
        } catch (Throwable $e) {
            $msg = "Sinkron Shopee Live #{$sessionId} gagal: ".$e->getMessage();
            $this->reportLiveFailure($msg);
            $this->log('shopee_live.sync', 'failed', $msg);

            return [...$empty, 'message' => $msg];
        }
    }

    // -------------------------------------------------------------------------
    // HTTP & Signing Helpers (Shop-type vs User-type HMAC-SHA256)
    // -------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>
     */
    private function callVideoApi(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $tok = $this->freshTokens(self::VIDEO_TOKEN_KEY, $this->videoPartnerId(), $this->videoPartnerKey());
        $partnerId = $this->videoPartnerId();
        $partnerKey = $this->videoPartnerKey();
        $accessToken = (string) $tok['access_token'];
        $timestamp = time();

        $hasShop = ($tok['shop_id'] ?? '') !== '';
        $entityId = $hasShop ? (string) $tok['shop_id'] : (string) ($tok['user_id'] ?? '');
        $sign = hash_hmac('sha256', $partnerId.$path.$timestamp.$accessToken.$entityId, $partnerKey);

        $params = array_merge($query, [
            'partner_id' => (int) $partnerId,
            'timestamp' => $timestamp,
            'access_token' => $accessToken,
            $hasShop ? 'shop_id' : 'user_id' => (int) $entityId,
            'sign' => $sign,
        ]);

        $url = $this->baseUrl().$path.'?'.http_build_query($params);
        $res = strtoupper($method) === 'POST'
            ? Http::timeout(15)->post($url, $body ?? [])
            : Http::timeout(15)->get($url);

        return (array) ($res->json() ?? []);
    }

    /**
     * Shopee Livestream API adalah User-type API: wajib `user_id` di query & signature!
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>
     */
    private function callLiveApi(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $tok = $this->freshLiveTokens();
        $partnerId = $this->livePartnerId();
        $partnerKey = $this->livePartnerKey();
        $accessToken = (string) $tok['access_token'];
        $userId = (string) $tok['user_id'];
        $timestamp = time();

        $sign = hash_hmac('sha256', $partnerId.$path.$timestamp.$accessToken.$userId, $partnerKey);

        $params = array_merge($query, [
            'partner_id' => (int) $partnerId,
            'timestamp' => $timestamp,
            'access_token' => $accessToken,
            'user_id' => (int) $userId,
            'sign' => $sign,
        ]);

        $url = $this->baseUrl().$path.'?'.http_build_query($params);
        $res = strtoupper($method) === 'POST'
            ? Http::timeout(15)->post($url, $body ?? [])
            : Http::timeout(15)->get($url);

        return (array) ($res->json() ?? []);
    }

    /**
     * @return array<string, mixed>
     */
    private function freshLiveTokens(): array
    {
        return $this->freshTokens(self::LIVE_TOKEN_KEY, $this->livePartnerId(), $this->livePartnerKey());
    }

    /**
     * @return array<string, mixed>
     */
    private function freshTokens(string $tokenKey, string $partnerId, string $partnerKey): array
    {
        $tok = $this->tokens($tokenKey);
        $exp = isset($tok['expires_at']) ? Carbon::parse((string) $tok['expires_at']) : null;

        if (($tok['access_token'] ?? '') === '' || $exp === null || $exp->lte(now()->addMinutes(10))) {
            $refreshToken = (string) ($tok['refresh_token'] ?? '');
            if ($refreshToken === '') {
                throw new RuntimeException('Token Shopee belum tersedia. Lakukan otorisasi ulang di Setelan API.');
            }

            $payload = [
                'refresh_token' => $refreshToken,
                'partner_id' => (int) $partnerId,
            ];
            if (($tok['shop_id'] ?? '') !== '') {
                $payload['shop_id'] = (int) $tok['shop_id'];
            } elseif (($tok['user_id'] ?? '') !== '') {
                $payload['user_id'] = (int) $tok['user_id'];
            }

            $res = $this->tokenPost($partnerId, $partnerKey, '/api/v2/auth/access_token/get', $payload);
            $tok = [
                ...$tok,
                'access_token' => (string) $res['access_token'],
                'refresh_token' => (string) ($res['refresh_token'] ?? $refreshToken),
                'expires_at' => now()->addSeconds(max(60, (int) ($res['expire_in'] ?? 14400)))->toIso8601String(),
                'refresh_expires_at' => now()->addDays(30)->toIso8601String(),
            ];
            $this->saveTokens($tokenKey, $tok);
        }

        return $tok;
    }

    private function buildAuthUrl(string $partnerId, string $partnerKey, string $redirectUri): string
    {
        $path = '/api/v2/shop/auth_partner';
        $timestamp = time();
        $sign = hash_hmac('sha256', $partnerId.$path.$timestamp, $partnerKey);

        return $this->baseUrl().$path.'?'.http_build_query([
            'partner_id' => (int) $partnerId,
            'timestamp' => $timestamp,
            'sign' => $sign,
            'redirect' => $redirectUri,
        ]);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function tokenPost(string $partnerId, string $partnerKey, string $path, array $body): array
    {
        $timestamp = time();
        $sign = hash_hmac('sha256', $partnerId.$path.$timestamp, $partnerKey);
        $url = $this->baseUrl().$path.'?'.http_build_query([
            'partner_id' => (int) $partnerId,
            'timestamp' => $timestamp,
            'sign' => $sign,
        ]);

        $res = Http::timeout(15)->post($url, $body)->json();
        if (! is_array($res) || empty($res['access_token'])) {
            throw new RuntimeException((string) ($res['message'] ?? $res['error'] ?? 'Shopee menolak permintaan token.'));
        }

        return $res;
    }

    /**
     * @param  array<string, mixed>  $tokens
     */
    private function saveTokens(string $key, array $tokens): void
    {
        CrmSetting::set($key, Crypt::encryptString((string) json_encode($tokens)));
    }

    /**
     * @return array<string, mixed>
     */
    private function tokens(string $key): array
    {
        $raw = (string) (CrmSetting::get($key) ?? '');
        if ($raw === '') {
            return [];
        }

        try {
            $decoded = json_decode(Crypt::decryptString($raw), true);
        } catch (Throwable) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    private function reportVideoFailure(string $message): void
    {
        CrmSetting::set('shopee_video_last_error', mb_substr($message, 0, 500));
        $this->alerts()->report(
            code: 'shopee_video.sync_failed',
            title: 'Koneksi / Sinkron Shopee Video API bermasalah',
            message: $message,
            severity: SystemAlert::SEVERITY_WARNING,
            actionHint: 'Buka Setelan API (/settings) → Shopee Video lalu klik Sambungkan Ulang.',
            actionUrl: '/settings',
        );
    }

    private function reportLiveFailure(string $message): void
    {
        CrmSetting::set('shopee_live_last_error', mb_substr($message, 0, 500));
        $this->alerts()->report(
            code: 'shopee_live.sync_failed',
            title: 'Koneksi / Sinkron Shopee Live API bermasalah',
            message: $message,
            severity: SystemAlert::SEVERITY_WARNING,
            actionHint: 'Buka Setelan API (/settings) → Shopee Live lalu klik Sambungkan Ulang.',
            actionUrl: '/settings',
        );
    }

    private function log(string $topic, string $status, string $message): void
    {
        SyncLog::query()->create([
            'channel_id' => Channel::query()->where('code', ChannelCode::Shopee->value)->value('id'),
            'direction' => 'inbound',
            'topic' => $topic,
            'status' => $status,
            'message' => mb_substr($message, 0, 500),
            'created_at' => now(),
        ]);
    }

    private function videoPartnerId(): string
    {
        return trim((string) $this->settings->get('shopee_video_partner_id'));
    }

    private function videoPartnerKey(): string
    {
        return trim((string) $this->settings->get('shopee_video_partner_key'));
    }

    private function livePartnerId(): string
    {
        return trim((string) $this->settings->get('shopee_live_partner_id'));
    }

    private function livePartnerKey(): string
    {
        return trim((string) $this->settings->get('shopee_live_partner_key'));
    }

    private function baseUrl(): string
    {
        return (string) config('services.shopee.production_url', 'https://partner.shopeemobile.com');
    }
}
