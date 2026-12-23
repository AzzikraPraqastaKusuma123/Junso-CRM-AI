<?php

namespace App\Services\Social;

use App\Models\CrmSetting;
use App\Models\SystemAlert;
use App\Services\CrmSettingsService;
use App\Services\SystemAlertService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Sambungan ke Meta lewat Facebook Login: satu kali login memberi akses posting
 * ke Halaman Facebook Junso dan akun Instagram Bisnis yang terhubung ke Halaman itu.
 * Token disimpan terenkripsi dan tidak pernah dikirim ke browser.
 */
class MetaConnectionService
{
    public const SCOPES = [
        'pages_show_list',
        'pages_read_engagement',
        'pages_manage_posts',
        'instagram_basic',
        'instagram_content_publish',
        // Komentar dan moderasi Instagram dan Facebook.
        'instagram_manage_comments',
        'pages_manage_engagement',
        // Analitik akun dan konten Instagram dan Facebook.
        'instagram_manage_insights',
        'read_insights',
        // Inbox DM Instagram dan Facebook Messenger.
        'instagram_manage_messages',
        'pages_messaging',
        // Meta Marketing API (Meta Ads: Spend, ROAS, Kampanye, Pause/Aktifkan).
        'ads_read',
        'ads_management',
    ];

    private const TOKEN_KEY = 'meta_connection';

    public const ALERT_INVALID = 'meta.token_invalid';

    public const ALERT_EXPIRING = 'meta.token_expiring';

    public function __construct(
        private readonly CrmSettingsService $settings,
        private readonly SystemAlertService $alerts,
    ) {}

    public function version(): string
    {
        return (string) (config('services.meta.graph_version') ?: 'v27.0');
    }

    public function graphUrl(string $path): string
    {
        return 'https://graph.facebook.com/'.$this->version().'/'.ltrim($path, '/');
    }

    public function isConfigured(): bool
    {
        return $this->appId() !== '' && $this->appSecret() !== '';
    }

    public function isConnected(): bool
    {
        return $this->page() !== null;
    }

    public function redirectUri(): string
    {
        return route('meta.callback');
    }

    /**
     * Aplikasi Meta bertipe Business memakai Facebook Login for Business: izinnya diatur
     * di Configuration pada dashboard Meta lalu dikirim lewat config_id. Bila ID itu
     * belum diisi, CRM memakai login biasa dengan daftar izin di SCOPES.
     */
    public function authorizeUrl(string $state): string
    {
        $query = [
            'client_id' => $this->appId(),
            'redirect_uri' => $this->redirectUri(),
            'state' => $state,
            'response_type' => 'code',
        ];

        if ($this->usesBusinessLogin()) {
            $query['config_id'] = $this->loginConfigId();
        } else {
            $query['scope'] = implode(',', self::SCOPES);
        }

        return 'https://www.facebook.com/'.$this->version().'/dialog/oauth?'.http_build_query($query);
    }

    public function usesBusinessLogin(): bool
    {
        return $this->loginConfigId() !== '';
    }

    /**
     * Tukar code login menjadi token jangka panjang, lalu ambil Halaman dan akun Instagram-nya.
     */
    public function exchangeCode(string $code): void
    {
        $short = $this->json(Http::timeout(20)->get($this->graphUrl('oauth/access_token'), [
            'client_id' => $this->appId(),
            'client_secret' => $this->appSecret(),
            'redirect_uri' => $this->redirectUri(),
            'code' => $code,
        ]));
        $shortToken = (string) ($short['access_token'] ?? '');
        if ($shortToken === '') {
            throw new RuntimeException('Meta tidak mengirim token akses.');
        }

        // Token jangka panjang membuat token Halaman tidak kedaluwarsa. Bila Meta menolak
        // pertukaran ini, sambungan tetap dibuat dengan token biasa dan Token Monitor
        // akan mengingatkan saat perlu login ulang.
        $long = [];
        try {
            $long = $this->json(Http::timeout(20)->get($this->graphUrl('oauth/access_token'), [
                'grant_type' => 'fb_exchange_token',
                'client_id' => $this->appId(),
                'client_secret' => $this->appSecret(),
                'fb_exchange_token' => $shortToken,
            ]));
        } catch (Throwable) {
            $long = ['expires_in' => $short['expires_in'] ?? null];
        }
        $userToken = (string) ($long['access_token'] ?? $shortToken);

        $accounts = $this->json(Http::timeout(20)->get($this->graphUrl('me/accounts'), [
            'fields' => 'id,name,access_token,tasks',
            'limit' => 100,
            'access_token' => $userToken,
        ]));

        $pages = [];
        foreach ((array) ($accounts['data'] ?? []) as $row) {
            $pageId = (string) ($row['id'] ?? '');
            $pageToken = (string) ($row['access_token'] ?? '');
            if ($pageId === '' || $pageToken === '') {
                continue;
            }

            $ig = [];
            try {
                $info = $this->json(Http::timeout(20)->get($this->graphUrl($pageId), [
                    'fields' => 'instagram_business_account{id,username}',
                    'access_token' => $pageToken,
                ]));
                $ig = (array) ($info['instagram_business_account'] ?? []);
            } catch (Throwable) {
                // Halaman tanpa Instagram Bisnis tetap bisa dipakai untuk Facebook.
            }

            $pages[] = [
                'id' => $pageId,
                'name' => mb_substr((string) ($row['name'] ?? 'Halaman Facebook'), 0, 120),
                'token' => $pageToken,
                'ig_id' => isset($ig['id']) ? (string) $ig['id'] : null,
                'ig_username' => isset($ig['username']) ? (string) $ig['username'] : null,
            ];
        }

        if ($pages === []) {
            throw new RuntimeException('Akun Facebook ini tidak punya akses ke Halaman mana pun. Pastikan Anda admin Halaman Junso dan mencentang Halaman tersebut saat login.');
        }

        $grantedScopes = [];
        try {
            $perms = $this->json(Http::timeout(15)->get($this->graphUrl('me/permissions'), [
                'access_token' => $userToken,
            ]));
            foreach ((array) ($perms['data'] ?? []) as $row) {
                if (is_array($row) && ($row['status'] ?? '') === 'granted' && ! empty($row['permission'])) {
                    $grantedScopes[] = (string) $row['permission'];
                }
            }
        } catch (Throwable) {
            // Tidak memblokir login bila endpoint permissions dibatasi.
        }

        $selected = collect($pages)->first(fn (array $p): bool => $p['ig_id'] !== null) ?? $pages[0];

        $this->save([
            'user_token' => $userToken,
            'user_token_expires_at' => isset($long['expires_in']) ? now()->addSeconds((int) $long['expires_in'])->toIso8601String() : null,
            'pages' => $pages,
            'selected_page_id' => $selected['id'],
            'granted_scopes' => array_values(array_unique($grantedScopes)),
            'connected_at' => now()->toIso8601String(),
            'health' => ['ok' => true, 'checked_at' => now()->toIso8601String(), 'error' => null],
        ]);

        $this->alerts->resolveByCode(self::ALERT_INVALID, null, 'Meta sudah disambungkan ulang.');
        $this->alerts->resolveByCode(self::ALERT_EXPIRING, null, 'Meta sudah disambungkan ulang.');
    }

    /**
     * Cek apakah token Halaman masih diterima Meta. Hasilnya tampil di Token Monitor dan
     * alarm dikirim bila Administrator perlu menyambungkan ulang, supaya masalah ketahuan
     * sebelum jam posting tiba. Gangguan jaringan tidak dianggap token rusak.
     */
    public function checkHealth(): ?bool
    {
        $page = $this->page();
        if ($page === null) {
            return null;
        }

        try {
            $this->json(Http::timeout(20)->get($this->graphUrl('me'), [
                'fields' => 'id',
                'access_token' => $page['token'],
            ]));
            $ok = true;
            $error = null;
        } catch (ConnectionException) {
            return null;
        } catch (Throwable $e) {
            $ok = false;
            $error = mb_substr($e->getMessage(), 0, 300);
        }

        $data = $this->tokens();
        $data['health'] = ['ok' => $ok, 'checked_at' => now()->toIso8601String(), 'error' => $error];
        $this->save($data);

        if (! $ok) {
            $this->alerts->report(
                code: self::ALERT_INVALID,
                title: 'Sambungan Meta perlu disambungkan ulang',
                message: 'Token Halaman '.$page['name'].' ditolak Meta: '.$error.'. Posting otomatis ke Facebook dan Instagram akan gagal sampai disambungkan ulang.',
                severity: SystemAlert::SEVERITY_CRITICAL,
                actionHint: 'Buka Setelan API, bagian Meta, lalu klik Sambungkan Ulang.',
                actionUrl: '/settings',
            );

            return false;
        }

        $this->alerts->resolveByCode(self::ALERT_INVALID, null, 'Token Meta kembali diterima.');

        $expiresAt = isset($data['user_token_expires_at']) ? now()->parse((string) $data['user_token_expires_at']) : null;
        if ($expiresAt !== null && $expiresAt->lt(now()->addDays(7))) {
            $this->alerts->report(
                code: self::ALERT_EXPIRING,
                title: 'Sambungan Meta segera berakhir',
                message: 'Login Meta berlaku sampai '.$expiresAt->timezone('Asia/Jakarta')->format('d M Y H:i').' WIB. Sambungkan ulang sebelum itu agar posting otomatis tidak gagal.',
                severity: SystemAlert::SEVERITY_WARNING,
                actionHint: 'Buka Setelan API, bagian Meta, lalu klik Sambungkan Ulang.',
                actionUrl: '/settings',
            );
        }

        return true;
    }

    public function selectPage(string $pageId): void
    {
        $data = $this->tokens();
        $exists = collect($data['pages'] ?? [])->contains(fn (array $p): bool => $p['id'] === $pageId);
        if (! $exists) {
            throw new RuntimeException('Halaman tidak ditemukan pada sambungan Meta ini.');
        }
        $data['selected_page_id'] = $pageId;
        $this->save($data);
    }

    public function disconnect(): void
    {
        CrmSetting::set(self::TOKEN_KEY, null);
        $this->alerts->resolveByCode(self::ALERT_INVALID, null, 'Sambungan Meta diputus Administrator.');
        $this->alerts->resolveByCode(self::ALERT_EXPIRING, null, 'Sambungan Meta diputus Administrator.');
    }

    /** @return array{id: string, name: string, token: string, ig_id: string|null, ig_username: string|null}|null */
    public function page(): ?array
    {
        $data = $this->tokens();
        $selected = (string) ($data['selected_page_id'] ?? '');

        return collect($data['pages'] ?? [])->first(fn (array $p): bool => $p['id'] === $selected);
    }

    public function canPublishFacebook(): bool
    {
        return $this->page() !== null;
    }

    public function canPublishInstagram(): bool
    {
        return ($this->page()['ig_id'] ?? null) !== null;
    }

    public function userToken(): ?string
    {
        $tok = trim((string) ($this->tokens()['user_token'] ?? ''));

        return $tok !== '' ? $tok : null;
    }

    public function adAccountId(): string
    {
        $raw = trim((string) $this->settings->get('meta_ad_account_id'));
        if ($raw === '') {
            return '';
        }

        return str_starts_with($raw, 'act_') ? $raw : 'act_'.ltrim($raw, 'act_');
    }

    public function pixelId(): string
    {
        return trim((string) $this->settings->get('meta_pixel_id'));
    }

    public function capiAccessToken(): string
    {
        return trim((string) $this->settings->get('meta_capi_access_token'));
    }

    public function capiTestEventCode(): string
    {
        return trim((string) $this->settings->get('meta_capi_test_event_code'));
    }

    public function capiEnabled(): bool
    {
        return (bool) $this->settings->get('meta_capi_enabled')
            && $this->pixelId() !== ''
            && $this->capiAccessToken() !== '';
    }

    /** @return list<string> */
    public function grantedScopes(): array
    {
        $scopes = $this->tokens()['granted_scopes'] ?? [];

        return is_array($scopes) ? array_values(array_map('strval', $scopes)) : [];
    }

    /**
     * Status untuk Setelan API, tanpa token.
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $data = $this->tokens();
        $page = $this->page();
        $adAccountId = $this->adAccountId();

        return [
            'configured' => $this->isConfigured(),
            'connected' => $page !== null,
            'page_name' => $page['name'] ?? null,
            'ig_username' => $page['ig_username'] ?? null,
            'selected_page_id' => $page['id'] ?? null,
            'pages' => collect($data['pages'] ?? [])->map(fn (array $p): array => [
                'id' => $p['id'],
                'name' => $p['name'],
                'ig_username' => $p['ig_username'],
            ])->values()->all(),
            'connected_at' => $data['connected_at'] ?? null,
            'redirect_uri' => $this->redirectUri(),
            'business_login' => $this->usesBusinessLogin(),
            'user_token_expires_at' => $data['user_token_expires_at'] ?? null,
            'health' => $data['health'] ?? null,
            'publish_enabled_here' => (bool) config('services.social_publish.enabled'),
            'granted_scopes' => $this->grantedScopes(),
            'ad_account_id' => $adAccountId !== '' ? $adAccountId : null,
            'ads_ready' => $adAccountId !== '' && ($this->userToken() !== null || $page !== null),
            'pixel_id' => $this->pixelId() !== '' ? $this->pixelId() : null,
            'capi_ready' => $this->pixelId() !== '' && $this->capiAccessToken() !== '',
            'capi_enabled' => $this->capiEnabled(),
        ];
    }

    /**
     * Ambil isi JSON Graph API atau lempar pesan error dari Meta.
     *
     * @return array<string, mixed>
     */
    public function json(Response $res): array
    {
        $json = $res->json();
        if (! is_array($json)) {
            throw new RuntimeException("HTTP {$res->status()} dari Meta.");
        }
        if (isset($json['error'])) {
            $err = (array) $json['error'];
            $msg = trim((string) ($err['error_user_msg'] ?? $err['message'] ?? 'Permintaan ditolak Meta.'));

            throw new RuntimeException('[Meta '.($err['code'] ?? $res->status()).'] '.mb_substr($msg, 0, 300));
        }
        if ($res->failed()) {
            throw new RuntimeException("HTTP {$res->status()} dari Meta.");
        }

        return $json;
    }

    /** @param  array<string, mixed>  $data */
    private function save(array $data): void
    {
        CrmSetting::set(self::TOKEN_KEY, Crypt::encryptString((string) json_encode($data)));
    }

    /** @return array<string, mixed> */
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

    private function appId(): string
    {
        return trim((string) $this->settings->get('meta_app_id'));
    }

    private function loginConfigId(): string
    {
        return trim((string) $this->settings->get('meta_login_config_id'));
    }

    private function appSecret(): string
    {
        return trim((string) $this->settings->get('meta_app_secret'));
    }
}
