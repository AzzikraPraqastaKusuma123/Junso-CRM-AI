<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\ContentPost;
use App\Models\CrmSetting;
use App\Models\SyncLog;
use App\Models\SystemAlert;
use App\Support\PlatformCallGuard;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

/**
 * Konten TikTok biasa (semua video akun, termasuk yang tanpa produk) lewat
 * TikTok for Developers: Login Kit (OAuth v2) + Display API `video.list`.
 *
 * ID video TikTok sama dengan ID video di TikTok Shop Analytics, jadi baris
 * konten digabung per ID: angka toko (klik produk, pesanan, GMV) tetap dari
 * TikTok Shop, angka umum (views, like, komentar, share) dari akun TikTok.
 */
class TikTokContentService
{
    public const AUTHORIZE_URL = 'https://www.tiktok.com/v2/auth/authorize/';

    public const TOKEN_URL = 'https://open.tiktokapis.com/v2/oauth/token/';

    public const API_BASE = 'https://open.tiktokapis.com/v2';

    public const SCOPES = 'user.info.basic,video.list';

    public const PUBLISH_SCOPE = 'video.publish';

    /** Izin kirim ke draf aplikasi TikTok, hanya bila draf TikTok diaktifkan di Upload Konten. */
    public const UPLOAD_SCOPE = 'video.upload';

    private const TOKEN_KEY = 'tiktok_content_tokens';

    private const VIDEO_FIELDS = 'id,title,video_description,create_time,cover_image_url,share_url,duration,view_count,like_count,comment_count,share_count';

    /** Kunci cache lock agar rotasi refresh_token TikTok tidak pernah tabrakan antar-proses. */
    private const REFRESH_LOCK_KEY = 'tiktok-content-token-refresh';

    public function __construct(
        private readonly CrmSettingsService $settings,
        private readonly ?SystemAlertService $alerts = null,
    ) {}

    private function alerts(): SystemAlertService
    {
        return $this->alerts ?? app(SystemAlertService::class);
    }

    /**
     * Deteksi format Client Key (Sandbox sbaw..., Production aw..., atau salah tempel Client Secret).
     *
     * @return array{mode: 'empty'|'sandbox'|'production'|'custom'|'invalid', valid: bool, warning: string|null}
     */
    public function keyDiagnostic(?string $keyOverride = null, ?string $secretOverride = null): array
    {
        $key = trim($keyOverride ?? $this->clientKey());
        $secret = trim($secretOverride ?? $this->clientSecret());

        if ($key === '') {
            return ['mode' => 'empty', 'valid' => false, 'warning' => 'Client Key TikTok belum diisi.'];
        }

        if ($secret !== '' && hash_equals($secret, $key)) {
            return [
                'mode' => 'invalid',
                'valid' => false,
                'warning' => 'Client Key sama persis dengan Client Secret. Isi Client Key (awalan sbaw... untuk Sandbox atau aw... untuk Production).',
            ];
        }

        if (preg_match('/\s/', $key) === 1) {
            return [
                'mode' => 'invalid',
                'valid' => false,
                'warning' => 'Client Key mengandung spasi. Salin ulang Client Key bersih tanpa spasi.',
            ];
        }

        // Client Secret TikTok selalu 32 karakter huruf besar-kecil campur; Client Key selalu huruf kecil + angka (~16-20 karakter).
        if (strlen($key) >= 28 && preg_match('/[A-Z]/', $key) === 1 && preg_match('/[a-z]/', $key) === 1) {
            return [
                'mode' => 'invalid',
                'valid' => false,
                'warning' => 'Isi Client Key terlihat seperti Client Secret (32 karakter huruf besar-kecil). Ambil Client Key berawalan sbaw... (Sandbox) atau aw... (Production).',
            ];
        }

        if (str_starts_with($key, 'sbaw')) {
            return ['mode' => 'sandbox', 'valid' => true, 'warning' => null];
        }

        if (str_starts_with($key, 'aw')) {
            return ['mode' => 'production', 'valid' => true, 'warning' => null];
        }

        return ['mode' => 'custom', 'valid' => true, 'warning' => null];
    }

    public function isConfigured(): bool
    {
        return $this->clientKey() !== '' && $this->clientSecret() !== '';
    }

    public function isConnected(): bool
    {
        return ($this->tokens()['refresh_token'] ?? '') !== '';
    }

    /** True bila refresh token ditolak permanen oleh TikTok sehingga wajib Sambungkan Ulang. */
    public function needsReconnect(): bool
    {
        $tokens = $this->tokens();
        if (($tokens['needs_reconnect'] ?? false) === true) {
            return true;
        }
        $refreshExpiresAt = isset($tokens['refresh_expires_at'])
            ? Carbon::parse((string) $tokens['refresh_expires_at'])
            : null;
        if ($refreshExpiresAt !== null && $refreshExpiresAt->lte(now())) {
            return true;
        }

        $lastError = strtolower((string) (CrmSetting::get('tiktok_content_last_error') ?? ''));

        return $lastError !== '' && (
            str_contains($lastError, 'refresh token is invalid')
            || str_contains($lastError, 'invalid_grant')
            || str_contains($lastError, 'invalid_client')
            || str_contains($lastError, 'client key or secret is incorrect')
        );
    }

    /** Reset penanda perlu sambung ulang saat Admin mengganti Client Key/Secret. */
    public function resetReconnectFlag(): void
    {
        $tokens = $this->tokens();
        if ($tokens !== []) {
            unset($tokens['needs_reconnect'], $tokens['needs_reconnect_reason']);
            $this->saveTokens($tokens);
        }
        CrmSetting::set('tiktok_content_last_error', null);
    }

    public function redirectUri(): string
    {
        return route('tiktok-content.callback');
    }

    public function authorizeUrl(string $state): string
    {
        return self::AUTHORIZE_URL.'?'.http_build_query([
            'client_key' => $this->clientKey(),
            'scope' => $this->scopes(),
            'response_type' => 'code',
            'redirect_uri' => $this->redirectUri(),
            'state' => $state,
        ]);
    }

    /**
     * Status untuk UI (tanpa token).
     *
     * @return array{configured: bool, connected: bool, display_name: string|null, last_synced_at: string|null, last_error: string|null, redirect_uri: string, can_publish: bool, mode: string, key_warning: string|null, needs_reconnect: bool, token_expires_at: string|null, refresh_expires_at: string|null, scopes: string}
     */
    public function status(): array
    {
        $tokens = $this->tokens();
        $diag = $this->keyDiagnostic();

        return [
            'configured' => $this->isConfigured(),
            'connected' => $this->isConnected(),
            'display_name' => $tokens['display_name'] ?? null,
            'last_synced_at' => CrmSetting::get('tiktok_content_synced_at'),
            'last_error' => CrmSetting::get('tiktok_content_last_error'),
            'redirect_uri' => $this->redirectUri(),
            'can_publish' => $this->canPublish(),
            'mode' => $diag['mode'],
            'key_warning' => $diag['warning'],
            'needs_reconnect' => $this->isConnected() && $this->needsReconnect(),
            'token_expires_at' => isset($tokens['expires_at']) ? (string) $tokens['expires_at'] : null,
            'refresh_expires_at' => isset($tokens['refresh_expires_at']) ? (string) $tokens['refresh_expires_at'] : null,
            'scopes' => $this->scopes(),
        ];
    }

    /** Tukar `code` dari callback Login Kit menjadi token pengguna. */
    public function exchangeCode(string $code): void
    {
        $this->storeTokens($this->tokenRequest([
            'code' => $code,
            'grant_type' => 'authorization_code',
            'redirect_uri' => $this->redirectUri(),
        ]));
        CrmSetting::set('tiktok_content_last_error', null);
        $this->alerts()->resolveByCode('tiktok_content.not_connected', null, 'Akun TikTok (Display API) berhasil disambungkan.');
        $this->alerts()->resolveByCode('tiktok_content.sync_failed', null, 'Otorisasi ulang TikTok Display API berhasil.');
        $this->alerts()->resolveByCode('tiktok_content.token_expired', null, 'Otorisasi ulang TikTok Display API berhasil.');
        $this->alerts()->resolveByCode('tiktok_content.token_expiring', null, 'Otorisasi ulang TikTok Display API berhasil.');

        try {
            $user = $this->get('/user/info/', ['fields' => 'open_id,display_name,avatar_url']);
            $tokens = $this->tokens();
            $tokens['display_name'] = (string) ($user['user']['display_name'] ?? '');
            $this->saveTokens($tokens);
        } catch (Throwable) {
            // Nama akun hanya pelengkap tampilan.
        }
    }

    public function disconnect(): void
    {
        CrmSetting::set(self::TOKEN_KEY, null);
        CrmSetting::set('tiktok_content_last_error', null);
        $this->alerts()->resolveByCode('tiktok_content.sync_failed', null, 'Akun TikTok Display API diputuskan Administrator.');
        $this->alerts()->resolveByCode('tiktok_content.token_expired', null, 'Akun TikTok Display API diputuskan Administrator.');
        $this->alerts()->resolveByCode('tiktok_content.token_expiring', null, 'Akun TikTok Display API diputuskan Administrator.');
    }

    /**
     * Periksa kesehatan koneksi & masa berlaku refresh token TikTok Display API (6 bulan),
     * lalu laporkan/pulihkan alert secara otomatis.
     *
     * @return bool true jika sehat (atau belum dikonfigurasi), false jika ada gangguan/peringatan.
     */
    public function checkTokenHealth(): bool
    {
        if (! $this->isConfigured()) {
            return true;
        }

        if (! $this->isConnected()) {
            $this->alerts()->report(
                code: 'tiktok_content.not_connected',
                title: 'TikTok Display API (Video Organik) belum di-authorize',
                message: 'Client Key dan Secret sudah diisi, tetapi akun TikTok resmi (@junsoofficial) belum disambungkan.',
                severity: SystemAlert::SEVERITY_WARNING,
                actionHint: 'Buka Setelan API (/settings) → kartu Konten TikTok lalu klik tombol Sambungkan Akun TikTok.',
                actionUrl: '/settings',
            );

            return false;
        }

        $this->alerts()->resolveByCode('tiktok_content.not_connected', null, 'TikTok Display API tersambung.');

        $tokens = $this->tokens();
        if (($tokens['needs_reconnect'] ?? false) === true) {
            $reason = (string) ($tokens['needs_reconnect_reason'] ?? 'Refresh token ditolak TikTok dan perlu disambungkan ulang.');
            $this->alerts()->report(
                code: 'tiktok_content.token_expired',
                title: 'Refresh token TikTok Display API (Video Organik) perlu login ulang',
                message: $reason.' Sinkronisasi otomatis dijeda sementara agar tidak kena batas percobaan TikTok.',
                severity: SystemAlert::SEVERITY_CRITICAL,
                actionHint: 'Buka Setelan API (/settings) → kartu Konten TikTok Organik → klik Sambungkan Ulang (pakai QR Code TikTok).',
                actionUrl: '/settings',
            );

            return false;
        }

        $refreshExpiresAt = isset($tokens['refresh_expires_at'])
            ? Carbon::parse((string) $tokens['refresh_expires_at'])
            : null;

        if ($refreshExpiresAt !== null && $refreshExpiresAt->lte(now())) {
            $this->alerts()->report(
                code: 'tiktok_content.token_expired',
                title: 'Refresh token TikTok Display API (Video Organik) kedaluwarsa',
                message: 'Token otorisasi akun TikTok organik berakhir pada '.$refreshExpiresAt->timezone('Asia/Jakarta')->format('d M Y H:i').' WIB. Sambungkan ulang agar video organik terus masuk.',
                severity: SystemAlert::SEVERITY_CRITICAL,
                actionHint: 'Buka Setelan API (/settings) → kartu Konten TikTok lalu klik Sambungkan Ulang Akun TikTok.',
                actionUrl: '/settings',
                context: ['refresh_expires_at' => $refreshExpiresAt->toIso8601String()],
            );
            $this->alerts()->resolveByCode('tiktok_content.token_expiring', null, 'Digantikan oleh alert token kedaluwarsa.');

            return false;
        }

        if ($refreshExpiresAt !== null && $refreshExpiresAt->lte(now()->addDays(7))) {
            $this->alerts()->report(
                code: 'tiktok_content.token_expiring',
                title: 'Refresh token TikTok Display API segera kedaluwarsa (< 7 hari)',
                message: 'Token otorisasi akun TikTok organik berakhir pada '.$refreshExpiresAt->timezone('Asia/Jakarta')->format('d M Y H:i').' WIB.',
                severity: SystemAlert::SEVERITY_WARNING,
                actionHint: 'Buka Setelan API (/settings) → kartu Konten TikTok lalu klik Sambungkan Ulang Akun TikTok sebelum kedaluwarsa.',
                actionUrl: '/settings',
                context: ['refresh_expires_at' => $refreshExpiresAt->toIso8601String()],
            );
            $this->alerts()->resolveByCode('tiktok_content.token_expired', null, 'Token kembali aktif.');

            return false;
        }

        $this->alerts()->resolveByCode('tiktok_content.token_expired', null, 'Refresh token TikTok Display API aktif.');
        $this->alerts()->resolveByCode('tiktok_content.token_expiring', null, 'Refresh token TikTok Display API aktif.');

        $lastError = trim((string) (CrmSetting::get('tiktok_content_last_error') ?? ''));

        return $lastError === '';
    }

    /**
     * Tarik semua video publik akun (terbaru dulu, 20 per halaman) dan gabungkan ke content_posts.
     *
     * @param  bool  $force  true bila dipicu manual oleh Admin (tetap coba sekali meski sebelumnya perlu login ulang).
     * @return array{ok: bool, synced: int, created: int, message: string}
     */
    public function sync(int $maxPages = 50, bool $force = false): array
    {
        if (! $this->isConfigured() || ! $this->isConnected()) {
            return ['ok' => false, 'synced' => 0, 'created' => 0, 'message' => 'Akun TikTok (konten) belum disambungkan.'];
        }

        // Hentikan panggilan cron otomatis bila refresh token sudah ditolak permanen oleh TikTok
        // agar tidak membanjiri endpoint OAuth dan memicu pembatasan rate limit.
        if (! $force && ($this->tokens()['needs_reconnect'] ?? false) === true) {
            $reason = (string) ($this->tokens()['needs_reconnect_reason'] ?? 'Refresh token TikTok kedaluwarsa atau dicabut.');

            return [
                'ok' => false,
                'synced' => 0,
                'created' => 0,
                'message' => 'Sinkron otomatis dijeda: '.$reason.' Klik Sambungkan Ulang di Setelan API.',
            ];
        }

        $synced = 0;
        $created = 0;
        $cursor = null;

        try {
            for ($page = 0; $page < $maxPages; $page++) {
                $body = ['max_count' => 20];
                if ($cursor !== null) {
                    $body['cursor'] = $cursor;
                }

                $data = $this->post('/video/list/', ['fields' => self::VIDEO_FIELDS], $body);
                foreach ((array) ($data['videos'] ?? []) as $video) {
                    if (! is_array($video) || trim((string) ($video['id'] ?? '')) === '') {
                        continue;
                    }
                    $wasNew = $this->upsertVideo($video);
                    $synced++;
                    $created += $wasNew ? 1 : 0;
                }

                if (! ($data['has_more'] ?? false) || ! isset($data['cursor'])) {
                    break;
                }
                $cursor = (int) $data['cursor'];
            }
        } catch (Throwable $e) {
            $message = 'Sinkron konten TikTok gagal: '.$e->getMessage();
            CrmSetting::set('tiktok_content_last_error', mb_substr($message, 0, 500));
            $this->log('failed', $message);
            $this->alerts()->report(
                code: 'tiktok_content.sync_failed',
                title: 'Sinkron TikTok Display API (Video Organik) gagal',
                message: $message,
                severity: SystemAlert::SEVERITY_WARNING,
                actionHint: 'Buka Setelan API → kartu Konten TikTok lalu klik Sambungkan Ulang Akun TikTok.',
                actionUrl: '/settings',
            );

            return ['ok' => false, 'synced' => $synced, 'created' => $created, 'message' => $message];
        }

        CrmSetting::set('tiktok_content_synced_at', now()->toIso8601String());
        CrmSetting::set('tiktok_content_last_error', null);
        $this->alerts()->resolveByCode('tiktok_content.sync_failed', null, 'Sinkron video organik TikTok Display API kembali normal.');
        $this->alerts()->resolveByCode('tiktok_content.not_connected', null, 'TikTok Display API aktif dan tersinkron.');
        $message = "Sinkron {$synced} video dari akun TikTok ({$created} video baru yang tidak ada di TikTok Shop).";
        $this->log('success', $message);

        return ['ok' => true, 'synced' => $synced, 'created' => $created, 'message' => $message];
    }

    /**
     * @param  array<string, mixed>  $video
     */
    private function upsertVideo(array $video): bool
    {
        $id = trim((string) $video['id']);
        $existing = ContentPost::query()->where('platform', 'tiktok')->where('external_id', $id)->first();

        $clean = fn (mixed $v): string => trim(preg_replace('/\s+/u', ' ', (string) $v) ?? '');
        $title = $clean($video['title'] ?? '');
        if ($title === '') {
            $title = $clean($video['video_description'] ?? '');
        }
        $existingTitle = (string) ($existing?->title ?? '');
        if ($title === '' || ($existingTitle !== '' && ! str_starts_with($existingTitle, 'Video TikTok #'))) {
            $title = $existingTitle !== '' ? $existingTitle : 'Video TikTok #'.$id;
        }

        $postedAt = isset($video['create_time']) && is_numeric($video['create_time'])
            ? Carbon::createFromTimestampUTC((int) $video['create_time'])
            : ($existing?->posted_at ?? now());

        $shareUrl = trim((string) ($video['share_url'] ?? ''));

        $values = [
            'title' => mb_substr($title, 0, 180),
            'url' => $existing?->url ?: ($shareUrl !== '' ? mb_substr($shareUrl, 0, 500) : null),
            'cover_url' => ($cover = trim((string) ($video['cover_image_url'] ?? ''))) !== '' ? mb_substr($cover, 0, 1000) : $existing?->cover_url,
            'posted_at' => $postedAt,
            'duration_seconds' => max((int) ($video['duration'] ?? 0), (int) ($existing?->duration_seconds ?? 0)),
            // Angka dari dua sumber TikTok bisa berbeda rentang: simpan yang terbesar (kumulatif).
            'views' => max((int) ($video['view_count'] ?? 0), (int) ($existing?->views ?? 0)),
            'likes' => max((int) ($video['like_count'] ?? 0), (int) ($existing?->likes ?? 0)),
            'comments' => max((int) ($video['comment_count'] ?? 0), (int) ($existing?->comments ?? 0)),
            'shares' => max((int) ($video['share_count'] ?? 0), (int) ($existing?->shares ?? 0)),
            'from_tiktok_content' => true,
        ];

        if ($existing !== null) {
            $existing->update($values);

            return false;
        }

        ContentPost::query()->create($values + [
            'platform' => 'tiktok',
            'external_id' => $id,
            'source' => 'tiktok',
            'account_type' => 'official',
            'pillar' => 'lainnya',
        ]);

        return true;
    }

    /**
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     */
    private function get(string $path, array $query): array
    {
        $res = Http::connectTimeout(10)
            ->timeout(25)
            ->retry(2, 1000, fn (Throwable $e): bool => PlatformCallGuard::shouldRetry($e), throw: false)
            ->withToken($this->accessToken())
            ->get(self::API_BASE.$path, $query);

        return $this->unwrap($res->json(), $res->status());
    }

    /**
     * @param  array<string, string>  $query
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function post(string $path, array $query, array $body): array
    {
        $isReadOnlyPost = str_starts_with($path, '/video/list') || str_starts_with($path, '/video/query');
        $maxAttempts = $isReadOnlyPost ? 2 : 1;

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            $req = Http::connectTimeout(10)->timeout(25)->withToken($this->accessToken())->asJson();
            if ($isReadOnlyPost) {
                $req = $req->retry(2, 1000, fn (Throwable $e): bool => PlatformCallGuard::shouldRetry($e), throw: false);
            }

            $res = $req->post(self::API_BASE.$path.'?'.http_build_query($query), $body);
            $json = $res->json();
            $code = is_array($json) ? (string) ($json['error']['code'] ?? '') : '';

            if ($isReadOnlyPost && $attempt + 1 < $maxAttempts && ($code === 'internal_error' || $res->status() >= 500)) {
                Sleep::for(1)->seconds();

                continue;
            }

            return $this->unwrap($json, $res->status());
        }

        throw new RuntimeException('Gagal menghubungi TikTok Display API.');
    }

    /**
     * Respons Display API: {"data": {...}, "error": {"code": "ok", "message": "", "log_id": "..."}}.
     *
     * @return array<string, mixed>
     */
    private function unwrap(mixed $json, int $status): array
    {
        if (! is_array($json)) {
            throw new RuntimeException("HTTP {$status} dari TikTok.");
        }
        $code = (string) ($json['error']['code'] ?? ($status === 200 ? 'ok' : 'http_'.$status));
        if ($code !== 'ok') {
            $msg = (string) ($json['error']['message'] ?? '');
            throw new RuntimeException("[{$code}] {$msg}");
        }

        return (array) ($json['data'] ?? []);
    }

    /** Scope yang diminta saat menyambungkan akun. video.publish hanya bila posting otomatis diaktifkan Administrator. */
    public function scopes(): string
    {
        $scopes = (bool) $this->settings->get('tiktok_publish_enabled')
            ? self::SCOPES.','.self::PUBLISH_SCOPE
            : self::SCOPES;

        return (bool) $this->settings->get('tiktok_inbox_enabled') ? $scopes.','.self::UPLOAD_SCOPE : $scopes;
    }

    /** Akun sudah tersambung dengan izin kirim ke draf TikTok. */
    /**
     * Sampul terbaru satu video akun sendiri. Tautan sampul dari TikTok kedaluwarsa setelah beberapa hari,
     * jadi Analisis Link meminta yang baru lewat endpoint baca /video/query/.
     *
     * @return array{cover: ?string, caption: ?string}|null
     */
    public function freshVideo(string $videoId): ?array
    {
        if (! $this->isConfigured() || ! $this->isConnected() || ! ctype_digit($videoId)) {
            return null;
        }

        $data = $this->post('/video/query/', ['fields' => 'id,cover_image_url,title,video_description'], [
            'filters' => ['video_ids' => [$videoId]],
        ]);
        $video = collect((array) ($data['videos'] ?? []))->first(fn ($v): bool => is_array($v) && (string) ($v['id'] ?? '') === $videoId);
        if (! is_array($video)) {
            return null;
        }
        $cover = trim((string) ($video['cover_image_url'] ?? ''));
        $caption = trim((string) (($video['video_description'] ?? '') ?: ($video['title'] ?? '')));

        return ['cover' => $cover !== '' ? $cover : null, 'caption' => $caption !== '' ? $caption : null];
    }

    public function canUploadDraft(): bool
    {
        return $this->isConnected()
            && in_array(self::UPLOAD_SCOPE, array_map('trim', explode(',', (string) ($this->tokens()['scope'] ?? ''))), true);
    }

    /** Akun sudah tersambung dengan izin posting video. */
    public function canPublish(): bool
    {
        return $this->isConnected()
            && in_array(self::PUBLISH_SCOPE, array_map('trim', explode(',', (string) ($this->tokens()['scope'] ?? ''))), true);
    }

    /**
     * Token akses yang masih berlaku, diperbarui otomatis bila hampir habis.
     * Dilindungi Cache::lock agar dua proses bersamaan tidak pernah mengirim
     * refresh_token lama yang sama (karena TikTok merotasi refresh_token tiap dipakai).
     */
    public function accessToken(): string
    {
        $tokens = $this->tokens();
        $expiresAt = isset($tokens['expires_at']) ? Carbon::parse($tokens['expires_at']) : null;

        if (($tokens['access_token'] ?? '') !== '' && $expiresAt !== null && $expiresAt->gte(now()->addMinutes(5))) {
            return (string) $tokens['access_token'];
        }

        if (($tokens['refresh_token'] ?? '') === '') {
            throw new RuntimeException('Akun TikTok (konten) belum disambungkan.');
        }

        try {
            return Cache::lock(self::REFRESH_LOCK_KEY, 30)->block(20, function (): string {
                // Baca ulang token terbaru di dalam lock: mungkin proses lain baru saja menyegarkannya.
                $fresh = $this->tokens();
                $freshExp = isset($fresh['expires_at']) ? Carbon::parse($fresh['expires_at']) : null;
                if (($fresh['access_token'] ?? '') !== '' && $freshExp !== null && $freshExp->gte(now()->addMinutes(5))) {
                    return (string) $fresh['access_token'];
                }

                if (($fresh['refresh_token'] ?? '') === '') {
                    throw new RuntimeException('Akun TikTok (konten) belum disambungkan.');
                }

                try {
                    // Refresh token TikTok berganti setiap dipakai: selalu simpan yang baru.
                    $this->storeTokens($this->tokenRequest([
                        'grant_type' => 'refresh_token',
                        'refresh_token' => (string) $fresh['refresh_token'],
                    ]));
                } catch (Throwable $e) {
                    $msg = $e->getMessage();
                    if ($this->isPermanentAuthFailure($msg)) {
                        $fresh['needs_reconnect'] = true;
                        $fresh['needs_reconnect_reason'] = mb_substr($msg, 0, 280);
                        $this->saveTokens($fresh);
                        $this->alerts()->report(
                            code: 'tiktok_content.token_expired',
                            title: 'Refresh token TikTok Display API (Video Organik) perlu login ulang',
                            message: $msg.' Sinkron otomatis dijeda sementara sampai disambungkan ulang.',
                            severity: SystemAlert::SEVERITY_CRITICAL,
                            actionHint: 'Buka Setelan API (/settings) → kartu Konten TikTok Organik → klik Sambungkan Ulang (pakai QR Code TikTok).',
                            actionUrl: '/settings',
                        );
                    }
                    throw $e;
                }

                return (string) ($this->tokens()['access_token'] ?? '');
            });
        } catch (LockTimeoutException) {
            $fallback = $this->tokens();
            if (($fallback['access_token'] ?? '') !== '') {
                return (string) $fallback['access_token'];
            }
            throw new RuntimeException('Pembaruan token TikTok (konten) sedang berjalan di proses lain. Coba lagi sebentar.');
        }
    }

    private function isPermanentAuthFailure(string $message): bool
    {
        $lower = strtolower($message);

        return str_contains($lower, 'refresh token is invalid')
            || str_contains($lower, 'invalid_grant')
            || str_contains($lower, 'invalid_client')
            || str_contains($lower, 'client key or secret is incorrect')
            || str_contains($lower, 'expired')
            || str_contains($lower, 'revoked');
    }

    /**
     * @param  array<string, string>  $params
     * @return array<string, mixed>
     */
    private function tokenRequest(array $params): array
    {
        $res = Http::timeout(20)->asForm()->post(self::TOKEN_URL, [
            'client_key' => $this->clientKey(),
            'client_secret' => $this->clientSecret(),
        ] + $params);

        $json = $res->json();
        if (! is_array($json) || ($json['access_token'] ?? '') === '') {
            $err = is_array($json) ? (string) ($json['error_description'] ?? $json['error'] ?? '') : '';
            throw new RuntimeException('TikTok menolak token'.($err !== '' ? ": {$err}" : " (HTTP {$res->status()})."));
        }

        return $json;
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function storeTokens(array $json): void
    {
        $tokens = $this->tokens();
        $this->saveTokens([
            'access_token' => (string) $json['access_token'],
            'refresh_token' => (string) ($json['refresh_token'] ?? $tokens['refresh_token'] ?? ''),
            'open_id' => (string) ($json['open_id'] ?? $tokens['open_id'] ?? ''),
            'scope' => (string) ($json['scope'] ?? $tokens['scope'] ?? ''),
            'expires_at' => now()->addSeconds(max(60, (int) ($json['expires_in'] ?? 7200)))->toIso8601String(),
            'refresh_expires_at' => now()->addSeconds(max(60, (int) ($json['refresh_expires_in'] ?? 15552000)))->toIso8601String(),
            'refreshed_at' => now()->toIso8601String(),
            'display_name' => $tokens['display_name'] ?? null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $tokens
     */
    private function saveTokens(array $tokens): void
    {
        CrmSetting::set(self::TOKEN_KEY, Crypt::encryptString((string) json_encode($tokens)));
    }

    /**
     * @return array<string, mixed>
     */
    private function tokens(): array
    {
        $raw = (string) (CrmSetting::get(self::TOKEN_KEY) ?? '');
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

    private function clientKey(): string
    {
        return trim((string) $this->settings->get('tiktok_content_client_key'));
    }

    private function clientSecret(): string
    {
        return trim((string) $this->settings->get('tiktok_content_client_secret'));
    }

    private function log(string $status, string $message): void
    {
        $cleanMessage = mb_substr($message, 0, 500);

        // Cegah banjir baris log gagal identik berulang saat token sedang perlu disambung ulang
        // (tetap catat minimal 1x per 30 menit agar monitor kesehatan sinkron tetap akurat).
        if ($status === 'failed') {
            $recentSame = SyncLog::query()
                ->where('topic', 'tiktok_content.sync')
                ->where('status', 'failed')
                ->where('message', $cleanMessage)
                ->where('created_at', '>=', now()->subMinutes(30))
                ->exists();
            if ($recentSame) {
                return;
            }
        }

        SyncLog::query()->create([
            'channel_id' => Channel::query()->where('code', ChannelCode::TikTok->value)->value('id'),
            'direction' => 'inbound',
            'topic' => 'tiktok_content.sync',
            'status' => $status,
            'message' => $cleanMessage,
            'created_at' => now(),
        ]);
    }
}
