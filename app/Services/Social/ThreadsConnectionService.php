<?php

namespace App\Services\Social;

use App\Models\CrmSetting;
use App\Services\CrmSettingsService;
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
        ]);
    }

    public function disconnect(): void
    {
        CrmSetting::set(self::TOKEN_KEY, null);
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
     * @return array{configured: bool, connected: bool, username: string|null, expires_at: string|null, redirect_uri: string}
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
        ];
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

            throw new RuntimeException('[Threads '.($err['code'] ?? $res->status()).'] '.mb_substr($msg, 0, 300));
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
