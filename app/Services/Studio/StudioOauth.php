<?php

namespace App\Services\Studio;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Server login OAuth 2.1 kecil untuk connector Claude ke Studio Editor AI.
 *
 * Alurnya mengikuti cara Claude menyambung ke connector: Claude mendaftar sebagai aplikasi
 * (pendaftaran dinamis), pengguna masuk ke CRM dan klik Izinkan, lalu Claude menukar kode
 * dengan token memakai PKCE S256. Token akses berumur 1 jam dan diperbarui otomatis dengan
 * token pembaruan yang selalu diganti setiap dipakai. Token pembaruan lama yang dipakai ulang
 * dianggap bocor, jadi sambungannya langsung diputus.
 */
class StudioOauth
{
    public const SCOPE = 'studio';

    public const ACCESS_TTL = 3600;

    public const REFRESH_DAYS = 90;

    private const CODE_TTL = 300;

    /** Alamat kembali yang dipakai Claude web, Desktop, dan aplikasi HP. */
    private const CLAUDE_CALLBACKS = [
        'https://claude.ai/api/mcp/auth_callback',
        'https://claude.com/api/mcp/auth_callback',
    ];

    /**
     * Alamat kembali boleh: callback resmi Claude, atau alamat loopback komputer sendiri untuk Claude Code.
     * Alamat lain ditolak supaya kode login tidak bisa dikirim ke situs orang lain.
     */
    public function redirectAllowed(string $uri): bool
    {
        if (in_array($uri, [...self::CLAUDE_CALLBACKS, ...$this->extraCallbacks()], true)) {
            return true;
        }
        $parts = parse_url($uri);

        return is_array($parts)
            && ($parts['scheme'] ?? '') === 'http'
            && in_array($parts['host'] ?? '', ['localhost', '127.0.0.1'], true)
            && ! isset($parts['user']) && ! isset($parts['pass'])
            && ! isset($parts['fragment']);
    }

    /** Cocokkan alamat kembali dengan yang didaftarkan. Port loopback boleh berbeda, sesuai RFC 8252. */
    public function redirectMatches(string $uri, array $registered): bool
    {
        if (in_array($uri, $registered, true)) {
            return true;
        }
        $strip = fn (string $u): ?string => ($p = parse_url($u)) && in_array($p['host'] ?? '', ['localhost', '127.0.0.1'], true) && ($p['scheme'] ?? '') === 'http'
            ? 'http://'.$p['host'].($p['path'] ?? '').(isset($p['query']) ? '?'.$p['query'] : '')
            : null;
        $mine = $strip($uri);

        return $mine !== null && in_array($mine, array_filter(array_map($strip, $registered)), true);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function register(array $input): array
    {
        $uris = array_values(array_filter((array) ($input['redirect_uris'] ?? []), 'is_string'));
        if ($uris === [] || count($uris) > 10) {
            throw new OauthError('invalid_redirect_uri', 'redirect_uris wajib diisi.');
        }
        foreach ($uris as $uri) {
            if (strlen($uri) > 500 || ! $this->redirectAllowed($uri)) {
                throw new OauthError('invalid_redirect_uri', 'Alamat kembali ini tidak diizinkan: '.Str::limit($uri, 120));
            }
        }

        // Aplikasi lama yang tidak pernah dipakai dibersihkan supaya tabel tidak menumpuk.
        DB::table('studio_oauth_clients')->where('created_at', '<', now()->subDays(7))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('studio_oauth_tokens')->whereColumn('studio_oauth_tokens.client_id', 'studio_oauth_clients.id'))
            ->limit(200)->delete();

        $id = 'jsc_'.Str::random(32);
        $name = Str::limit(trim(strip_tags((string) ($input['client_name'] ?? 'Claude'))) ?: 'Claude', 100, '');
        DB::table('studio_oauth_clients')->insert([
            'id' => $id,
            'name' => $name,
            'redirect_uris' => json_encode($uris),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            'client_id' => $id,
            'client_id_issued_at' => now()->getTimestamp(),
            'client_name' => $name,
            'redirect_uris' => $uris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => self::SCOPE,
        ];
    }

    /** @return array{id: string, name: string, redirect_uris: list<string>}|null */
    public function client(string $id): ?array
    {
        $row = $id === '' ? null : DB::table('studio_oauth_clients')->where('id', $id)->first();

        return $row === null ? null : [
            'id' => (string) $row->id,
            'name' => (string) $row->name,
            'redirect_uris' => array_values((array) json_decode((string) $row->redirect_uris, true)),
        ];
    }

    public function issueCode(User $user, string $clientId, string $redirectUri, string $challenge): string
    {
        DB::table('studio_oauth_codes')->where('expires_at', '<', now())->delete();
        $code = 'jsa_'.Str::random(48);
        DB::table('studio_oauth_codes')->insert([
            'code_hash' => hash('sha256', $code),
            'client_id' => $clientId,
            'user_id' => $user->id,
            'redirect_uri' => $redirectUri,
            'code_challenge' => $challenge,
            'expires_at' => now()->addSeconds(self::CODE_TTL),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $code;
    }

    /** @return array<string, mixed> */
    public function exchangeCode(string $code, string $clientId, string $redirectUri, string $verifier): array
    {
        if (! preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $verifier)) {
            throw new OauthError('invalid_grant', 'code_verifier tidak sah.');
        }

        // Ambil dan hapus kode sekali pakai di transaksi terpisah agar tetap hangus walau verifikasi PKCE gagal.
        $row = DB::transaction(function () use ($code): ?object {
            $found = DB::table('studio_oauth_codes')->where('code_hash', hash('sha256', $code))->lockForUpdate()->first();
            if ($found !== null) {
                DB::table('studio_oauth_codes')->where('id', $found->id)->delete();
            }

            return $found;
        });

        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        if ($row === null
            || Carbon::parse($row->expires_at)->isPast()
            || $row->client_id !== $clientId
            || $row->redirect_uri !== $redirectUri
            || ! hash_equals((string) $row->code_challenge, $challenge)) {
            throw new OauthError('invalid_grant', 'Kode login salah, sudah dipakai, atau kedaluwarsa.');
        }

        $user = User::query()->find($row->user_id);
        if ($user === null || ! $user->is_active) {
            throw new OauthError('invalid_grant', 'Akun CRM tidak aktif.');
        }

        return DB::transaction(fn (): array => $this->issueTokens($user, $clientId));
    }

    /** @return array<string, mixed> */
    public function refresh(string $refreshToken, string $clientId): array
    {
        $hash = hash('sha256', $refreshToken);

        $result = DB::transaction(function () use ($hash, $clientId): ?array {
            $row = DB::table('studio_oauth_tokens')->where('refresh_hash', $hash)->lockForUpdate()->first();
            if ($row === null) {
                return null;
            }
            $user = User::query()->find($row->user_id);
            if ($row->client_id !== $clientId || Carbon::parse($row->refresh_expires_at)->isPast() || $user === null || ! $user->is_active) {
                throw new OauthError('invalid_grant', 'Token pembaruan tidak berlaku. Sambungkan ulang connector di Claude.');
            }
            [$access, $refresh] = [$this->token('jso_'), $this->token('jsr_')];
            DB::table('studio_oauth_tokens')->where('id', $row->id)->update([
                'access_hash' => hash('sha256', $access),
                'access_expires_at' => now()->addSeconds(self::ACCESS_TTL),
                'previous_refresh_hash' => $row->refresh_hash,
                'refresh_hash' => hash('sha256', $refresh),
                'refresh_expires_at' => now()->addDays(self::REFRESH_DAYS),
                'updated_at' => now(),
            ]);

            return $this->tokenResponse($access, $refresh);
        });

        if ($result === null) {
            // Token pembaruan lama dipakai lagi: kemungkinan bocor, sambungan itu diputus.
            // Dihapus di luar transaksi agar tidak ikut dibatalkan oleh error di bawah.
            DB::table('studio_oauth_tokens')->where('previous_refresh_hash', $hash)->delete();
            throw new OauthError('invalid_grant', 'Token pembaruan tidak berlaku. Sambungkan ulang connector di Claude.');
        }

        return $result;
    }

    /** Akun pemilik token akses yang masih berlaku, atau null. */
    public function findUser(string $accessToken): ?User
    {
        if (! str_starts_with($accessToken, 'jso_') || strlen($accessToken) > 100) {
            return null;
        }
        $row = DB::table('studio_oauth_tokens')->where('access_hash', hash('sha256', $accessToken))->first();
        if ($row === null || Carbon::parse($row->access_expires_at)->isPast()) {
            return null;
        }
        $user = User::query()->find($row->user_id);
        if ($user === null || ! $user->is_active) {
            return null;
        }
        if ($row->used_at === null || Carbon::parse($row->used_at)->lt(now()->subMinutes(5))) {
            DB::table('studio_oauth_tokens')->where('id', $row->id)->update(['used_at' => now()]);
        }

        return $user;
    }

    /** Sambungan login yang masih berlaku untuk akun ini, terbaru lebih dulu. */
    public function activeGrant(User $user): ?object
    {
        return DB::table('studio_oauth_tokens')->where('user_id', $user->id)
            ->where('refresh_expires_at', '>', now())->orderByDesc('updated_at')->first();
    }

    public function revokeAll(User $user): void
    {
        DB::table('studio_oauth_tokens')->where('user_id', $user->id)->delete();
        DB::table('studio_oauth_codes')->where('user_id', $user->id)->delete();
    }

    /** @return array<string, mixed> */
    private function issueTokens(User $user, string $clientId): array
    {
        [$access, $refresh] = [$this->token('jso_'), $this->token('jsr_')];
        DB::table('studio_oauth_tokens')->insert([
            'user_id' => $user->id,
            'client_id' => $clientId,
            'access_hash' => hash('sha256', $access),
            'access_expires_at' => now()->addSeconds(self::ACCESS_TTL),
            'refresh_hash' => hash('sha256', $refresh),
            'refresh_expires_at' => now()->addDays(self::REFRESH_DAYS),
            'used_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->tokenResponse($access, $refresh);
    }

    /** @return array<string, mixed> */
    private function tokenResponse(string $access, string $refresh): array
    {
        return [
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => self::ACCESS_TTL,
            'refresh_token' => $refresh,
            'scope' => self::SCOPE,
        ];
    }

    private function token(string $prefix): string
    {
        return $prefix.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /** @return list<string> */
    private function extraCallbacks(): array
    {
        return array_values(array_filter((array) config('services.studio.oauth_callbacks', [])));
    }
}
