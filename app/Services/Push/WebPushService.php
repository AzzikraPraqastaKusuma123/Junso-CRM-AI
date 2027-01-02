<?php

namespace App\Services\Push;

use App\Models\CrmSetting;
use App\Models\PushSubscription;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Notifikasi HP standar Web Push, tanpa paket tambahan dan tanpa biaya.
 * Isi notifikasi dienkripsi ujung ke ujung (RFC 8291) dan ditandatangani kunci VAPID (RFC 8292).
 * Kunci VAPID dibuat otomatis sekali, disimpan terenkripsi dengan APP_KEY, dan tidak pernah ditampilkan.
 */
class WebPushService
{
    private const SETTING_KEY = 'webpush_vapid';

    private const TTL_SECONDS = 86400;

    private const MAX_FAILURES = 10;

    private const STALE_DAYS = 3;

    private const CONCURRENCY = 10;

    private const RECORD_SIZE = 4096;

    /** Awalan DER SubjectPublicKeyInfo untuk kunci publik P-256 tanpa kompresi. */
    private const SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    /** Hanya layanan notifikasi resmi browser yang boleh dituju server. */
    public const ALLOWED_HOSTS = [
        'fcm.googleapis.com',
        'android.googleapis.com',
        'push.services.mozilla.com',
        'push.apple.com',
        'notify.windows.com',
    ];

    /** @var array{public: string, pem: string}|null */
    private ?array $keys = null;

    public function supported(): bool
    {
        return function_exists('openssl_pkey_derive')
            && function_exists('hash_hkdf')
            && in_array('prime256v1', openssl_get_curve_names() ?: [], true)
            && in_array('aes-128-gcm', openssl_get_cipher_methods(), true);
    }

    /** Kunci publik VAPID dalam base64url, dipakai browser saat berlangganan. */
    public function publicKey(): ?string
    {
        return $this->keys()['public'] ?? null;
    }

    public static function allowedEndpoint(string $endpoint): bool
    {
        $parts = parse_url($endpoint);
        if (($parts['scheme'] ?? '') !== 'https' || ! isset($parts['host'])) {
            return false;
        }
        $host = strtolower($parts['host']);
        foreach (self::ALLOWED_HOSTS as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.'.$allowed)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Kirim satu notifikasi ke setiap perangkat milik orang-orang ini.
     * Dikirim bersamaan per kelompok kecil agar layanan yang lambat tidak menahan server lama.
     *
     * @param  list<int>  $userIds
     * @param  array<string, mixed>  $payload
     * @return int jumlah perangkat yang berhasil dikirimi
     */
    public function sendToUsers(array $userIds, array $payload): int
    {
        if ($userIds === [] || $this->keys() === null) {
            return 0;
        }

        $subs = PushSubscription::query()
            ->whereIn('user_id', array_values(array_unique($userIds)))
            ->orderBy('id')
            ->get();

        $sent = 0;
        foreach ($subs->chunk(self::CONCURRENCY) as $chunk) {
            $prepared = [];
            foreach ($chunk as $sub) {
                $request = $this->prepare($sub, $payload);
                if ($request !== null) {
                    $prepared[(string) $sub->id] = [$sub, $request];
                }
            }
            if ($prepared === []) {
                continue;
            }

            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (string $key) => $this->pending($pool->as($key), $prepared[$key][1]),
                array_keys($prepared),
            ));

            foreach ($prepared as $key => [$sub]) {
                if ($this->handleResponse($sub, $responses[$key] ?? null)) {
                    $sent++;
                }
            }
        }

        return $sent;
    }

    /** @param  array<string, mixed>  $payload */
    public function send(PushSubscription $sub, array $payload): bool
    {
        $request = $this->prepare($sub, $payload);
        if ($request === null) {
            return false;
        }

        try {
            $response = $this->pending(Http::getFacadeRoot(), $request);
        } catch (Throwable $e) {
            $response = $e;
        }

        return $this->handleResponse($sub, $response);
    }

    /**
     * Siapkan isi terenkripsi dan tanda tangan untuk satu perangkat.
     *
     * @param  array<string, mixed>  $payload
     * @return array{endpoint: string, headers: array<string, string>, body: string}|null
     */
    private function prepare(PushSubscription $sub, array $payload): ?array
    {
        $keys = $this->keys();
        if ($keys === null || ! self::allowedEndpoint($sub->endpoint)) {
            return null;
        }

        try {
            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $body = $this->encrypt($json, self::b64uDecode($sub->public_key), self::b64uDecode($sub->auth_token));
            $headers = [
                'Authorization' => 'vapid t='.$this->vapidToken($sub->endpoint, $keys['pem']).', k='.$keys['public'],
                'TTL' => (string) self::TTL_SECONDS,
                'Urgency' => 'high',
                'Content-Encoding' => 'aes128gcm',
            ];
            $topic = is_string($payload['tag'] ?? null) ? preg_replace('/[^A-Za-z0-9_-]/', '', $payload['tag']) : '';
            if ($topic !== '' && strlen($topic) <= 32) {
                $headers['Topic'] = $topic;
            }
        } catch (Throwable $e) {
            // Data kunci perangkat rusak: perangkat ini memang tidak bisa dikirimi lagi.
            Log::warning('Notifikasi NOT gagal disiapkan: '.$e->getMessage());
            $this->recordFailure($sub, deviceProblem: true);

            return null;
        }

        return ['endpoint' => $sub->endpoint, 'headers' => $headers, 'body' => $body];
    }

    /**
     * @param  array{endpoint: string, headers: array<string, string>, body: string}  $request
     */
    private function pending(mixed $client, array $request): mixed
    {
        // Tanpa mengikuti pengalihan alamat: notifikasi hanya boleh sampai ke layanan resmi yang dituju.
        return $client->withHeaders($request['headers'])
            ->withoutRedirecting()
            ->connectTimeout(3)
            ->timeout(6)
            ->withBody($request['body'], 'application/octet-stream')
            ->post($request['endpoint']);
    }

    private function handleResponse(PushSubscription $sub, mixed $response): bool
    {
        // Gangguan koneksi dari server sendiri, bukan kesalahan HP: jangan hitung sebagai perangkat rusak.
        if (! $response instanceof Response) {
            Log::warning('Notifikasi NOT tidak terkirim karena koneksi server ke layanan push gagal.');

            return false;
        }

        if ($response->successful()) {
            $sub->forceFill(['failures' => 0, 'last_sent_at' => now()])->save();

            return true;
        }

        // Perangkat sudah mencabut izin atau langganan kedaluwarsa: hapus agar tidak dicoba lagi.
        if (in_array($response->status(), [404, 410], true)) {
            $sub->delete();

            return false;
        }

        Log::warning('Notifikasi NOT ditolak layanan push dengan status '.$response->status().'.');
        // 429 atau 5xx berarti layanan sedang sibuk; hanya penolakan lain yang menandakan masalah perangkat.
        $this->recordFailure($sub, deviceProblem: $response->status() < 500 && $response->status() !== 429);

        return false;
    }

    /**
     * Perangkat baru dihapus bila terus gagal dan sudah lama tidak pernah berhasil dikirimi,
     * agar gangguan sesaat tidak membuat orang kehilangan notifikasinya.
     */
    private function recordFailure(PushSubscription $sub, bool $deviceProblem): void
    {
        $failures = min(255, $sub->failures + 1);
        $lastOk = $sub->last_sent_at ?? $sub->created_at;
        $staleSince = now()->subDays(self::STALE_DAYS);

        if ($deviceProblem && $failures >= self::MAX_FAILURES && ($lastOk === null || $lastOk->lt($staleSince))) {
            $sub->delete();

            return;
        }
        $sub->forceFill(['failures' => $failures])->save();
    }

    /** @return array{public: string, pem: string}|null */
    private function keys(): ?array
    {
        if ($this->keys !== null) {
            return $this->keys;
        }
        if (! $this->supported()) {
            return null;
        }

        $stored = $this->readStoredKeys();
        if ($stored === null) {
            $generated = $this->generateKeys();
            if ($generated === null) {
                return null;
            }
            // Jika dua permintaan membuat kunci bersamaan, hanya satu yang tersimpan; keduanya lalu memakai yang tersimpan.
            CrmSetting::query()->insertOrIgnore([
                'key' => self::SETTING_KEY,
                'value' => Crypt::encryptString(json_encode($generated, JSON_THROW_ON_ERROR)),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $stored = $this->readStoredKeys();
        }

        return $this->keys = $stored;
    }

    /** @return array{public: string, pem: string}|null */
    private function readStoredKeys(): ?array
    {
        $raw = CrmSetting::query()->where('key', self::SETTING_KEY)->value('value');
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            $data = json_decode(Crypt::decryptString($raw), true, 4, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $data = null;
        }

        if (is_array($data) && is_string($data['public'] ?? null) && is_string($data['pem'] ?? null)
            && openssl_pkey_get_private($data['pem']) !== false) {
            return ['public' => $data['public'], 'pem' => $data['pem']];
        }

        // APP_KEY berubah atau data rusak: buat kunci baru. Langganan lama tidak berlaku lagi untuk kunci baru.
        Log::warning('Kunci notifikasi NOT tidak bisa dibaca, dibuat ulang. Setiap HP perlu mengaktifkan notifikasi lagi.');
        CrmSetting::query()->where('key', self::SETTING_KEY)->delete();
        PushSubscription::query()->delete();

        return null;
    }

    /** @return array{public: string, pem: string}|null */
    private function generateKeys(): ?array
    {
        $key = $this->newEcKey();
        if ($key === null || ! openssl_pkey_export($key, $pem, null, $this->opensslConfig())) {
            return null;
        }

        return ['public' => self::b64uEncode($this->rawPublicKey($key)), 'pem' => $pem];
    }

    private function newEcKey(): ?\OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            ...$this->opensslConfig(),
        ]);

        return $key === false ? null : $key;
    }

    /**
     * Di Windows openssl kadang butuh lokasi openssl.cnf. Di hosting Linux biasanya kosong.
     *
     * @return array<string, string>
     */
    private function opensslConfig(): array
    {
        $candidates = [getenv('OPENSSL_CONF') ?: '', dirname(PHP_BINARY).'/extras/ssl/openssl.cnf'];
        foreach ($candidates as $conf) {
            if ($conf !== '' && is_file($conf)) {
                return ['config' => $conf];
            }
        }

        return [];
    }

    /** Titik kunci publik tanpa kompresi: 0x04 || X || Y, 65 byte. */
    private function rawPublicKey(\OpenSSLAsymmetricKey $key): string
    {
        $details = openssl_pkey_get_details($key);
        if (! is_array($details) || ! isset($details['ec']['x'], $details['ec']['y'])) {
            throw new RuntimeException('Kunci EC tidak valid.');
        }

        return "\x04".str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT)
            .str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT);
    }

    /** Enkripsi isi notifikasi untuk satu perangkat (RFC 8291, aes128gcm). */
    public function encrypt(string $plaintext, string $uaPublic, string $authSecret): string
    {
        if (strlen($uaPublic) !== 65 || $uaPublic[0] !== "\x04" || strlen($authSecret) !== 16) {
            throw new RuntimeException('Kunci langganan perangkat tidak valid.');
        }
        if (strlen($plaintext) > self::RECORD_SIZE - 17 - 86) {
            throw new RuntimeException('Isi notifikasi terlalu panjang.');
        }

        $local = $this->newEcKey();
        if ($local === null) {
            throw new RuntimeException('Kunci enkripsi tidak bisa dibuat.');
        }

        return $this->encryptWith($plaintext, $uaPublic, $authSecret, random_bytes(16), $local);
    }

    /**
     * Langkah enkripsi dengan salt dan kunci sementara yang ditentukan.
     * Dipakai encrypt(), dan oleh tes untuk dicocokkan dengan contoh resmi RFC 8291.
     */
    public function encryptWith(string $plaintext, string $uaPublic, string $authSecret, string $salt, \OpenSSLAsymmetricKey $local): string
    {
        $uaKey = openssl_pkey_get_public(self::publicKeyPem($uaPublic));
        if ($uaKey === false || strlen($salt) !== 16) {
            throw new RuntimeException('Kunci langganan perangkat tidak valid.');
        }
        $asPublic = $this->rawPublicKey($local);
        $shared = openssl_pkey_derive($uaKey, $local, 32);
        if ($shared === false) {
            throw new RuntimeException('Kunci bersama tidak bisa dihitung.');
        }

        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\x00".$uaPublic.$asPublic, $authSecret);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\x00", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\x00", $salt);

        $tag = '';
        $cipher = openssl_encrypt($plaintext."\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($cipher === false) {
            throw new RuntimeException('Isi notifikasi gagal dienkripsi.');
        }

        return $salt.pack('N', self::RECORD_SIZE).chr(65).$asPublic.$cipher.$tag;
    }

    /** Token VAPID ES256 yang membuktikan notifikasi berasal dari server ini. */
    public function vapidToken(string $endpoint, string $pem): string
    {
        $parts = parse_url($endpoint);
        $audience = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');

        $header = self::b64uEncode(json_encode(['typ' => 'JWT', 'alg' => 'ES256'], JSON_THROW_ON_ERROR));
        $claims = self::b64uEncode(json_encode([
            'aud' => $audience,
            'exp' => time() + 12 * 3600,
            'sub' => $this->subject(),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $signature = '';
        if (! openssl_sign($header.'.'.$claims, $signature, $pem, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Token notifikasi gagal ditandatangani.');
        }

        return $header.'.'.$claims.'.'.self::b64uEncode(self::derToRaw($signature));
    }

    private function subject(): string
    {
        $url = (string) config('app.url');
        $host = parse_url($url, PHP_URL_HOST) ?: '';
        if (str_starts_with($url, 'https://') && $host !== '' && $host !== 'localhost' && ! filter_var($host, FILTER_VALIDATE_IP)) {
            return rtrim($url, '/');
        }
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.local') || filter_var($host, FILTER_VALIDATE_IP)) {
            return 'mailto:admin@junso.id';
        }

        return 'mailto:noreply@'.$host;
    }

    public static function publicKeyPem(string $rawPoint): string
    {
        $der = hex2bin(self::SPKI_PREFIX).$rawPoint;

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    /** Ubah tanda tangan ECDSA DER dari openssl menjadi format r || s 64 byte untuk JWT. */
    public static function derToRaw(string $der): string
    {
        $offset = 2;
        if ((ord($der[1]) & 0x80) !== 0) {
            $offset = 2 + (ord($der[1]) & 0x7F);
        }
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            if (($der[$offset] ?? '') !== "\x02") {
                throw new RuntimeException('Format tanda tangan tidak dikenal.');
            }
            $len = ord($der[$offset + 1]);
            $int = ltrim(substr($der, $offset + 2, $len), "\x00");
            $offset += 2 + $len;
            $out .= str_pad($int, 32, "\x00", STR_PAD_LEFT);
        }

        return $out;
    }

    public static function b64uEncode(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function b64uDecode(string $text): string
    {
        $decoded = base64_decode(strtr($text, '-_', '+/'), true);

        return $decoded === false ? '' : $decoded;
    }
}
