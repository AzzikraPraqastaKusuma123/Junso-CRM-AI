<?php

namespace App\Services\Social;

use App\Models\CrmSetting;
use App\Models\SystemAlert;
use App\Services\CrmSettingsService;
use App\Services\SystemAlertService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Sambungan ke akun Threads Junso lewat Threads API (login terpisah dari Facebook Login).
 * App ID dan App Secret Threads diisi langsung di .env. Token disimpan terenkripsi,
 * berlaku 60 hari, dan diperpanjang otomatis saat dipakai bila tersisa kurang dari 7 hari.
 */
class ThreadsConnectionService
{
    public const SCOPES = ['threads_basic', 'threads_content_publish', 'threads_manage_insights'];

    public const API = 'https://graph.threads.net/v1.0/';

    private const TOKEN_KEY = 'threads_connection';

    public const ALERT_INVALID = 'threads.token_invalid';

    public function isConfigured(): bool
    {
        return $this->appId() !== '' && $this->appSecret() !== '';
    }

    public function isConnected(): bool
    {
        $data = $this->tokens();

        return ($data['token'] ?? '') !== '' && ($data['user_id'] ?? '') !== '';
    }

    public function redirectUri(): string
    {
        return route('threads.callback');
    }

    public function authorizeUrl(string $state): string
    {
        return 'https://threads.net/oauth/authorize?'.http_build_query([
            'client_id' => $this->appId(),
            'redirect_uri' => $this->redirectUri(),
            'scope' => implode(',', self::SCOPES),
            'response_type' => 'code',
            'state' => $state,
        ]);
    }

    /** Tukar code login menjadi token 60 hari lalu simpan akun Threads-nya. */
    public function exchangeCode(string $code): void
    {
        $short = $this->json(Http::timeout(20)->asForm()->post('https://graph.threads.net/oauth/access_token', [
            'client_id' => $this->appId(),
            'client_secret' => $this->appSecret(),
            'grant_type' => 'authorization_code',
            'redirect_uri' => $this->redirectUri(),
            'code' => $code,
        ]));

        $long = $this->json(Http::timeout(20)->get('https://graph.threads.net/access_token', [
            'grant_type' => 'th_exchange_token',
            'client_secret' => $this->appSecret(),
            'access_token' => (string) ($short['access_token'] ?? ''),
        ]));

        $token = (string) ($long['access_token'] ?? '');
        if ($token === '') {
            throw new RuntimeException('Threads tidak mengirim token akses.');
        }

        $me = $this->json(Http::timeout(20)->get(self::API.'me', ['fields' => 'id,username', 'access_token' => $token]));

        $this->save([
            'token' => $token,
            'user_id' => (string) ($me['id'] ?? $short['user_id'] ?? ''),
            'username' => isset($me['username']) ? (string) $me['username'] : null,
            'expires_at' => now()->addSeconds((int) ($long['expires_in'] ?? 5_184_000))->toIso8601String(),
            'refreshed_at' => now()->toIso8601String(),
            'connected_at' => now()->toIso8601String(),
            'health' => ['ok' => true, 'checked_at' => now()->toIso8601String(), 'error' => null],
        ]);
        app(SystemAlertService::class)->resolveByCode(self::ALERT_INVALID, null, 'Threads sudah disambungkan ulang.');
    }

    public function disconnect(): void
    {
        CrmSetting::set(self::TOKEN_KEY, null);
        app(SystemAlertService::class)->resolveByCode(self::ALERT_INVALID, null, 'Sambungan Threads diputus Administrator.');
    }

    /**
     * Token dan ID akun untuk posting. Diperpanjang bila hampir habis.
     *
     * @return array{token: string, user_id: string, username: string|null}
     */
    public function account(): array
    {
        $data = $this->tokens();
        if (($data['token'] ?? '') === '' || ($data['user_id'] ?? '') === '') {
            throw new RuntimeException('Threads belum tersambung. Administrator perlu menyambungkan Threads di halaman Jadwal AI.');
        }

        $expires = isset($data['expires_at']) ? Carbon::parse($data['expires_at']) : null;
        $refreshed = isset($data['refreshed_at']) ? Carbon::parse($data['refreshed_at']) : null;
        if ($expires !== null && $expires->lt(now()->addDays(7)) && ($refreshed === null || $refreshed->lt(now()->subDay()))) {
            try {
                $fresh = $this->json(Http::timeout(20)->get('https://graph.threads.net/refresh_access_token', [
                    'grant_type' => 'th_refresh_token',
                    'access_token' => $data['token'],
                ]));
                if (($fresh['access_token'] ?? '') !== '') {
                    $data['token'] = (string) $fresh['access_token'];
                    $data['expires_at'] = now()->addSeconds((int) ($fresh['expires_in'] ?? 5_184_000))->toIso8601String();
                    $data['refreshed_at'] = now()->toIso8601String();
                    $this->save($data);
                }
            } catch (Throwable) {
                // Token lama tetap dipakai sampai benar-benar habis.
            }
        }

        return ['token' => (string) $data['token'], 'user_id' => (string) $data['user_id'], 'username' => $data['username'] ?? null];
    }

    /**
     * Status untuk halaman Jadwal AI, tanpa token.
     *
     * @return array{configured: bool, connected: bool, username: string|null, expires_at: string|null, redirect_uri: string, local_server: bool, problem: string|null}
     */
    public function status(): array
    {
        $data = $this->tokens();

        return [
            'configured' => $this->isConfigured(),
            'connected' => $this->isConnected(),
            'username' => $data['username'] ?? null,
            'expires_at' => $data['expires_at'] ?? null,
            'redirect_uri' => $this->redirectUri(),
            'local_server' => app()->environment('local'),
            'problem' => $this->problem(),
        ];
    }

    /** Tandai sambungan bermasalah; tampil di Upload Konten dan Setelan API sampai cek berikutnya berhasil. */
    public function markProblem(string $error): void
    {
        $data = $this->tokens();
        if (($data['token'] ?? '') === '') {
            return;
        }
        $data['health'] = ['ok' => false, 'checked_at' => now()->toIso8601String(), 'error' => mb_substr(SocialErrorHint::withHint($error), 0, 900)];
        $this->save($data);

        app(SystemAlertService::class)->report(
            code: self::ALERT_INVALID,
            title: SocialErrorHint::isAppBlocked($error) ? 'Aplikasi Meta diblokir, Threads ikut ditolak' : 'Sambungan Threads perlu disambungkan ulang',
            message: mb_substr('Threads menolak permintaan CRM: '.SocialErrorHint::withHint($error), 0, 900),
            severity: SystemAlert::SEVERITY_CRITICAL,
            actionHint: 'Buka Setelan API, bagian Threads, klik Cek izin Threads.',
            actionUrl: '/settings',
        );
    }

    public function problem(): ?string
    {
        $health = $this->tokens()['health'] ?? null;

        return is_array($health) && ($health['ok'] ?? null) === false ? (string) ($health['error'] ?? 'Threads menolak sambungan ini.') : null;
    }

    /**
     * Cek tiap jam apakah Threads masih menerima token dan izin posting. Hasil gagal sudah
     * ditandai lewat json(); hasil berhasil menghapus tanda masalah dan menutup alarm.
     */
    public function checkHealth(): ?bool
    {
        if (! $this->isConnected()) {
            return null;
        }
        try {
            $account = $this->account();
            $this->json(Http::timeout(15)->get(self::API.$account['user_id'].'/threads_publishing_limit', ['fields' => 'quota_usage', 'access_token' => $account['token']]));
        } catch (ConnectionException) {
            return null;
        } catch (Throwable $e) {
            if ($this->problem() === null) {
                $this->markProblem($e->getMessage());
            }

            return false;
        }

        $data = $this->tokens();
        $data['health'] = ['ok' => true, 'checked_at' => now()->toIso8601String(), 'error' => null];
        $this->save($data);
        app(SystemAlertService::class)->resolveByCode(self::ALERT_INVALID, null, 'Threads kembali menerima sambungan.');

        return true;
    }

    /**
     * Tanyakan langsung ke Threads apakah token masih berlaku dan akun boleh memposting.
     * Hanya membaca, tidak memposting apa pun.
     *
     * @return array{ok: bool, checked_at: string, items: list<array{label: string, ok: bool, detail: string}>, hint: string|null}
     */
    public function permissionReport(): array
    {
        if (! $this->isConnected()) {
            return ['ok' => false, 'checked_at' => now()->toIso8601String(), 'items' => [['label' => 'Sambungan Threads', 'ok' => false, 'detail' => 'Threads belum tersambung di server ini.']], 'hint' => 'Klik Sambungkan Threads lalu izinkan semua akses.'];
        }

        $items = [];
        $hint = null;
        $account = $this->account();
        $blocked = false;

        try {
            $me = $this->json(Http::timeout(15)->get(self::API.'me', ['fields' => 'id,username', 'access_token' => $account['token']]));
            $items[] = ['label' => 'Token Threads', 'ok' => true, 'detail' => 'Threads menerima token akun @'.($me['username'] ?? $account['username'] ?? 'threads').'.'];
        } catch (Throwable $e) {
            $items[] = ['label' => 'Token Threads', 'ok' => false, 'detail' => $e->getMessage()];
            $hint = SocialErrorHint::for($e->getMessage()) ?? 'Sambungkan ulang Threads dari Setelan API.';
            $blocked = SocialErrorHint::isAppBlocked($e->getMessage());
        }
        if ($blocked) {
            return ['ok' => false, 'checked_at' => now()->toIso8601String(), 'items' => $items, 'hint' => SocialErrorHint::APP_BLOCKED_HINT];
        }

        try {
            $this->json(Http::timeout(15)->get(self::API.$account['user_id'].'/threads_publishing_limit', ['fields' => 'quota_usage,config', 'access_token' => $account['token']]));
            $items[] = ['label' => 'Izin posting Threads', 'ok' => true, 'detail' => 'Akun ini boleh memposting lewat aplikasi Meta.'];
        } catch (Throwable $e) {
            $items[] = ['label' => 'Izin posting Threads', 'ok' => false, 'detail' => $e->getMessage()];
            $hint = SocialErrorHint::for($e->getMessage()) ?? $hint ?? 'Sambungkan ulang Threads dan izinkan threads_content_publish.';
        }

        $ok = collect($items)->every(fn (array $i): bool => $i['ok']);
        if ($ok) {
            $data = $this->tokens();
            $data['health'] = ['ok' => true, 'checked_at' => now()->toIso8601String(), 'error' => null];
            $this->save($data);
            app(SystemAlertService::class)->resolveByCode(self::ALERT_INVALID, null, 'Cek izin Threads berhasil.');
        }

        return ['ok' => $ok, 'checked_at' => now()->toIso8601String(), 'items' => $items, 'hint' => $ok ? null : $hint];
    }

    /**
     * Ambil isi JSON Threads API atau lempar pesan error-nya.
     *
     * @return array<string, mixed>
     */
    public function json(Response $res): array
    {
        $json = $res->json();
        if (! is_array($json)) {
            throw new RuntimeException("HTTP {$res->status()} dari Threads.");
        }
        if (isset($json['error'])) {
            $err = (array) $json['error'];
            $msg = trim((string) ($err['error_user_msg'] ?? $err['message'] ?? 'Permintaan ditolak Threads.'));

            $code = (string) ($err['code'] ?? $res->status()).(isset($err['error_subcode']) ? '/'.$err['error_subcode'] : '');
            $message = '[Threads '.$code.'] '.mb_substr($msg, 0, 300);
            if (SocialErrorHint::isConnectionProblem($message)) {
                $this->markProblem($message);
            }

            throw new RuntimeException(SocialErrorHint::withHint($message));
        }
        if ($res->failed()) {
            throw new RuntimeException("HTTP {$res->status()} dari Threads.");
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
        $fromSettings = trim((string) app(CrmSettingsService::class)->get('threads_app_id'));

        return $fromSettings !== '' ? $fromSettings : trim((string) config('services.threads.app_id'));
    }

    private function appSecret(): string
    {
        $fromSettings = trim((string) app(CrmSettingsService::class)->get('threads_app_secret'));

        return $fromSettings !== '' ? $fromSettings : trim((string) config('services.threads.app_secret'));
    }
}
