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
        'pages_manage_metadata',
        'pages_manage_posts',
        'business_management',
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

    /** Izin minimum agar CRM bisa memposting ke Halaman Facebook dan Instagram Bisnis. */
    public const PUBLISH_SCOPES = [
        'pages_show_list',
        'pages_read_engagement',
        'pages_manage_metadata',
        'pages_manage_posts',
        'business_management',
        'instagram_basic',
        'instagram_content_publish',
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
            $query['auth_type'] = 'rerequest';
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
            // Membaca Halaman itu sendiri, bukan hanya /me, supaya izin Halaman yang hilang ikut ketahuan.
            $this->json(Http::timeout(20)->get($this->graphUrl($page['id']), [
                'fields' => 'id,name',
                'access_token' => $page['token'],
            ]));
            $ok = true;
            $error = null;
        } catch (ConnectionException) {
            return null;
        } catch (Throwable $e) {
            $ok = false;
            $error = mb_substr($e->getMessage(), 0, 800);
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
        $this->checkHealth();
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

        return 'act_'.preg_replace('/^act_/i', '', $raw);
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
            'local_server' => app()->environment('local'),
            'granted_scopes' => $this->grantedScopes(),
            'ad_account_id' => $adAccountId !== '' ? $adAccountId : null,
            'ads_ready' => $adAccountId !== '' && $this->userToken() !== null,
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
    public function json(Response $res, bool $affectsPageHealth = true): array
    {
        $json = $res->json();
        if (! is_array($json)) {
            throw new RuntimeException("HTTP {$res->status()} dari Meta.");
        }
        if (isset($json['error'])) {
            $err = (array) $json['error'];
            $msg = trim((string) ($err['error_user_msg'] ?? $err['message'] ?? 'Permintaan ditolak Meta.'));

            $code = (string) ($err['code'] ?? $res->status()).(isset($err['error_subcode']) ? '/'.$err['error_subcode'] : '');
            $message = '[Meta '.$code.'] '.mb_substr($msg, 0, 300);
            if ($affectsPageHealth && SocialErrorHint::isConnectionProblem($message)) {
                $this->markProblem($message);
            }

            throw new RuntimeException(SocialErrorHint::withHint($message));
        }
        if ($res->failed()) {
            throw new RuntimeException("HTTP {$res->status()} dari Meta.");
        }

        return $json;
    }

    /**
     * Tandai sambungan bermasalah setelah Meta menolak dengan alasan yang butuh tindakan Administrator.
     * Tanda ini tampil di Upload Konten dan Setelan API, lalu hilang sendiri saat cek berikutnya berhasil.
     */
    public function markProblem(string $error): void
    {
        $data = $this->tokens();
        if (($data['pages'] ?? []) === []) {
            return;
        }
        $data['health'] = ['ok' => false, 'checked_at' => now()->toIso8601String(), 'error' => mb_substr(SocialErrorHint::withHint($error), 0, 900)];
        $this->save($data);

        $this->alerts->report(
            code: self::ALERT_INVALID,
            title: SocialErrorHint::isAppBlocked($error) ? 'Aplikasi Meta diblokir Meta' : 'Sambungan Meta perlu disambungkan ulang',
            message: mb_substr('Meta menolak permintaan CRM: '.SocialErrorHint::withHint($error), 0, 900),
            severity: SystemAlert::SEVERITY_CRITICAL,
            actionHint: SocialErrorHint::isAppBlocked($error) ? 'Buka developers.facebook.com, selesaikan peringatan aplikasi, lalu sambungkan ulang dari Setelan API.' : 'Buka Setelan API, bagian Meta, klik Cek izin lalu Sambungkan Ulang.',
            actionUrl: '/settings',
        );
    }

    /** Pesan masalah sambungan terakhir, atau null bila sehat atau belum pernah dicek. */
    public function problem(): ?string
    {
        $health = $this->tokens()['health'] ?? null;

        return is_array($health) && ($health['ok'] ?? null) === false ? (string) ($health['error'] ?? 'Meta menolak sambungan ini.') : null;
    }

    /**
     * Tanyakan langsung ke Meta izin apa yang benar-benar diberikan dan apakah Halaman serta
     * Instagram terpilih masih bisa dipakai. Hanya membaca, tidak memposting apa pun.
     *
     * @return array{ok: bool, checked_at: string, items: list<array{label: string, ok: bool, detail: string}>, hint: string|null}
     */
    public function permissionReport(): array
    {
        $items = [];
        $hint = null;
        $page = $this->page();
        $userToken = $this->userToken();

        if ($page === null || $userToken === null) {
            return ['ok' => false, 'checked_at' => now()->toIso8601String(), 'items' => [['label' => 'Sambungan Meta', 'ok' => false, 'detail' => 'Meta belum tersambung di server ini.']], 'hint' => 'Klik Sambungkan Meta lalu centang Halaman dan akun Instagram Junso.'];
        }

        // 1. Status aplikasi dan izin per Halaman dari debug_token, memakai kunci aplikasi.
        try {
            $dbg = (array) ($this->json(Http::timeout(15)->get($this->graphUrl('debug_token'), [
                'input_token' => $userToken,
                'access_token' => $this->appId().'|'.$this->appSecret(),
            ]))['data'] ?? []);
            if (isset($dbg['error'])) {
                throw new RuntimeException('[Meta '.($dbg['error']['code'] ?? '?').'] '.(string) ($dbg['error']['message'] ?? 'token tidak valid'));
            }
            $valid = (bool) ($dbg['is_valid'] ?? false);
            $items[] = ['label' => 'Aplikasi Meta dan login', 'ok' => $valid, 'detail' => $valid ? 'Aplikasi Meta aktif dan login masih berlaku.' : 'Login Meta sudah tidak berlaku.'];
            if (! $valid) {
                $hint = 'Sambungkan ulang Meta dari Setelan API di server hosting.';
            }
            $targets = [];
            foreach ((array) ($dbg['granular_scopes'] ?? []) as $g) {
                if (is_array($g) && isset($g['scope'], $g['target_ids']) && is_array($g['target_ids'])) {
                    $targets[(string) $g['scope']] = array_map('strval', $g['target_ids']);
                }
            }
            $notForPage = [];
            foreach (self::PUBLISH_SCOPES as $scope) {
                $target = str_starts_with($scope, 'instagram_') ? $page['ig_id'] : $page['id'];
                if ($target !== null && isset($targets[$scope]) && ! in_array($target, $targets[$scope], true)) {
                    $notForPage[] = $scope;
                }
            }
            if ($targets !== []) {
                $items[] = [
                    'label' => 'Izin untuk Halaman '.$page['name'],
                    'ok' => $notForPage === [],
                    'detail' => $notForPage === [] ? 'Izin posting diberikan untuk Halaman ini dan akun Instagram-nya.' : 'Izin ini diberikan untuk Halaman lain, bukan Halaman ini: '.implode(', ', $notForPage).'.',
                ];
                if ($notForPage !== []) {
                    $hint = 'Sambungkan ulang Meta, klik Edit akses, lalu centang Halaman '.$page['name'].' dan akun Instagram-nya di daftar aset.';
                }
            }
        } catch (Throwable $e) {
            $items[] = ['label' => 'Aplikasi Meta', 'ok' => false, 'detail' => $e->getMessage()];
            if (SocialErrorHint::isAppBlocked($e->getMessage())) {
                // Semua cek lain pasti ikut ditolak, jadi cukup tunjukkan penyebab utamanya.
                return ['ok' => false, 'checked_at' => now()->toIso8601String(), 'items' => $items, 'hint' => SocialErrorHint::APP_BLOCKED_HINT];
            }
        }

        $granted = [];
        $declined = [];
        try {
            $perms = $this->json(Http::timeout(15)->get($this->graphUrl('me/permissions'), ['access_token' => $userToken]));
            foreach ((array) ($perms['data'] ?? []) as $row) {
                if (! is_array($row) || empty($row['permission'])) {
                    continue;
                }
                if (($row['status'] ?? '') === 'granted') {
                    $granted[] = (string) $row['permission'];
                } else {
                    $declined[] = (string) $row['permission'];
                }
            }
            $missing = array_values(array_diff(self::PUBLISH_SCOPES, $granted));
            $items[] = [
                'label' => 'Izin posting dari login Meta',
                'ok' => $missing === [],
                'detail' => $missing === [] ? 'Semua izin posting sudah diberikan.' : 'Belum diberikan: '.implode(', ', $missing).'.',
            ];
            if ($missing !== []) {
                $hint = 'Sambungkan ulang Meta, klik Edit akses, lalu nyalakan semua izin yang diminta.';
            }
            $data = $this->tokens();
            $data['granted_scopes'] = array_values(array_unique($granted));
            $this->save($data);
        } catch (Throwable $e) {
            $items[] = ['label' => 'Login Meta', 'ok' => false, 'detail' => $e->getMessage()];
            $hint ??= SocialErrorHint::for($e->getMessage()) ?? 'Sambungkan ulang Meta dari Setelan API.';
        }

        try {
            $accounts = $this->json(Http::timeout(20)->get($this->graphUrl('me/accounts'), ['fields' => 'id,name', 'limit' => 100, 'access_token' => $userToken]));
            $ids = collect((array) ($accounts['data'] ?? []))->pluck('id')->map(fn ($id): string => (string) $id)->all();
            $inList = in_array($page['id'], $ids, true);
            $items[] = [
                'label' => 'Halaman '.$page['name'].' dicentang saat login',
                'ok' => $inList,
                'detail' => $inList ? 'Halaman ini ikut diberikan pada login Meta terakhir.' : 'Halaman ini tidak ada di login Meta terakhir. Biasanya karena ada login ulang yang hanya mencentang Halaman lain, misalnya dari CRM lokal.',
            ];
            if (! $inList) {
                $hint = SocialErrorHint::for("impersonating a user's page");
            }
        } catch (Throwable $e) {
            $items[] = ['label' => 'Daftar Halaman', 'ok' => false, 'detail' => $e->getMessage()];
        }

        try {
            $this->json(Http::timeout(20)->get($this->graphUrl($page['id']), ['fields' => 'id,name', 'access_token' => $page['token']]));
            $items[] = ['label' => 'Token Halaman Facebook', 'ok' => true, 'detail' => 'Meta menerima token Halaman '.$page['name'].'.'];
        } catch (Throwable $e) {
            $items[] = ['label' => 'Token Halaman Facebook', 'ok' => false, 'detail' => $e->getMessage()];
            $hint = SocialErrorHint::for($e->getMessage()) ?? $hint ?? 'Sambungkan ulang Meta dari Setelan API.';
        }

        if ($page['ig_id'] !== null) {
            try {
                $this->json(Http::timeout(20)->get($this->graphUrl($page['ig_id']), ['fields' => 'id,username', 'access_token' => $page['token']]));
                $items[] = ['label' => 'Instagram @'.($page['ig_username'] ?? 'bisnis'), 'ok' => true, 'detail' => 'Akun Instagram bisa dibaca lewat Halaman ini.'];
            } catch (Throwable $e) {
                $items[] = ['label' => 'Instagram @'.($page['ig_username'] ?? 'bisnis'), 'ok' => false, 'detail' => $e->getMessage()];
                $hint ??= SocialErrorHint::for($e->getMessage());
            }
        } else {
            $items[] = ['label' => 'Instagram', 'ok' => false, 'detail' => 'Halaman '.$page['name'].' belum terhubung ke akun Instagram Bisnis.'];
        }

        $ok = collect($items)->every(fn (array $i): bool => $i['ok']);
        if ($ok) {
            $data = $this->tokens();
            $data['health'] = ['ok' => true, 'checked_at' => now()->toIso8601String(), 'error' => null];
            $this->save($data);
            $this->alerts->resolveByCode(self::ALERT_INVALID, null, 'Cek izin Meta berhasil.');
        }

        return ['ok' => $ok, 'checked_at' => now()->toIso8601String(), 'items' => $items, 'hint' => $ok ? null : $hint];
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
