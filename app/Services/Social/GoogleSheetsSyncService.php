<?php

namespace App\Services\Social;

use App\Models\CrmSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Mengisi Google Sheets jadwal konten otomatis dari CRM, satu arah. Tab Meta dan TikTok ditulis ulang
 * tiap 10 menit, jadi isi Sheets selalu mengikuti sistem. Perubahan di Sheets tidak masuk ke CRM.
 *
 * Kunci akun layanan Google dipasang sendiri oleh pemilik di server sebagai file
 * storage/app/private/google-sheets.json dan tidak pernah dikirim lewat halaman atau chat.
 */
class GoogleSheetsSyncService
{
    public const KEY_FILE = 'google-sheets.json';

    private const SETTING_ID = 'jadwal_sheet_id';

    private const SETTING_SYNCED = 'jadwal_sheet_synced_at';

    private const SETTING_ERROR = 'jadwal_sheet_error';

    private const API = 'https://sheets.googleapis.com/v4/spreadsheets/';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public function __construct(private readonly ScheduleSheetService $sheets) {}

    /** @return array{client_email: string, private_key: string}|null */
    private function credentials(): ?array
    {
        if (! Storage::disk('local')->exists(self::KEY_FILE)) {
            return null;
        }
        $json = json_decode((string) Storage::disk('local')->get(self::KEY_FILE), true);
        if (! is_array($json) || ($json['client_email'] ?? '') === '' || ($json['private_key'] ?? '') === '') {
            return null;
        }

        return ['client_email' => (string) $json['client_email'], 'private_key' => (string) $json['private_key']];
    }

    public function sheetId(): string
    {
        return trim((string) (CrmSetting::get(self::SETTING_ID) ?? ''));
    }

    public function ready(): bool
    {
        return $this->credentials() !== null && $this->sheetId() !== '';
    }

    /**
     * Status untuk halaman, tanpa kunci rahasia.
     *
     * @return array{has_key: bool, client_email: string|null, sheet_id: string, sheet_url: string|null, synced_at: string|null, error: string|null, ready: bool}
     */
    public function status(): array
    {
        $creds = $this->credentials();
        $id = $this->sheetId();
        $error = trim((string) (CrmSetting::get(self::SETTING_ERROR) ?? ''));

        return [
            'has_key' => $creds !== null,
            'client_email' => $creds['client_email'] ?? null,
            'sheet_id' => $id,
            'sheet_url' => $id !== '' ? 'https://docs.google.com/spreadsheets/d/'.$id.'/edit' : null,
            'synced_at' => CrmSetting::get(self::SETTING_SYNCED),
            'error' => $error !== '' ? $error : null,
            'ready' => $creds !== null && $id !== '',
        ];
    }

    /** Simpan ID dari tautan Google Sheets atau ID-nya langsung. */
    public function setSheet(string $input): void
    {
        $input = trim($input);
        if ($input !== '' && preg_match('~/spreadsheets/d/([a-zA-Z0-9_-]{20,})~', $input, $m)) {
            $input = $m[1];
        }
        if ($input !== '' && ! preg_match('/^[a-zA-Z0-9_-]{20,100}$/', $input)) {
            throw new RuntimeException('Tautan atau ID Google Sheets tidak dikenali. Salin tautan dari kolom alamat browser.');
        }
        CrmSetting::set(self::SETTING_ID, $input);
        CrmSetting::set(self::SETTING_ERROR, '');
    }

    /** Tulis ulang tab Meta dan TikTok. Mengembalikan false bila belum disambungkan. */
    public function push(): bool
    {
        $creds = $this->credentials();
        $id = $this->sheetId();
        if ($creds === null || $id === '') {
            return false;
        }

        try {
            $token = $this->token($creds);
            $client = fn () => Http::timeout(30)->withToken($token)->acceptJson();
            $tabs = $this->sheets->tabs();

            $meta = $client()->get(self::API.$id, ['fields' => 'sheets.properties.title']);
            $this->ensureOk($meta->status(), $meta->json());
            $existing = array_map(fn (array $s): string => (string) ($s['properties']['title'] ?? ''), (array) ($meta->json('sheets') ?? []));
            $missing = array_values(array_diff(array_keys($tabs), $existing));
            if ($missing !== []) {
                $res = $client()->post(self::API.$id.':batchUpdate', ['requests' => array_map(
                    fn (string $title): array => ['addSheet' => ['properties' => ['title' => $title]]],
                    $missing,
                )]);
                $this->ensureOk($res->status(), $res->json());
            }

            $res = $client()->post(self::API.$id.'/values:batchClear', ['ranges' => array_map(fn (string $t): string => "'{$t}'!A1:Z5000", array_keys($tabs))]);
            $this->ensureOk($res->status(), $res->json());

            $data = [];
            foreach ($tabs as $title => $rows) {
                $data[] = ['range' => "'{$title}'!A1", 'values' => array_map(
                    fn (array $r): array => array_map(fn ($v) => $v ?? '', $r),
                    $rows,
                )];
            }
            $res = $client()->post(self::API.$id.'/values:batchUpdate', ['valueInputOption' => 'RAW', 'data' => $data]);
            $this->ensureOk($res->status(), $res->json());
        } catch (Throwable $e) {
            CrmSetting::set(self::SETTING_ERROR, mb_substr($e->getMessage(), 0, 300));

            return false;
        }

        CrmSetting::set(self::SETTING_SYNCED, now()->toIso8601String());
        CrmSetting::set(self::SETTING_ERROR, '');

        return true;
    }

    /** @param  array{client_email: string, private_key: string}  $creds */
    private function token(array $creds): string
    {
        return Cache::remember('google_sheets_token_'.md5($creds['client_email']), now()->addMinutes(50), function () use ($creds): string {
            $b64 = fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
            $now = time();
            $unsigned = $b64((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.$b64((string) json_encode([
                'iss' => $creds['client_email'],
                'scope' => 'https://www.googleapis.com/auth/spreadsheets',
                'aud' => self::TOKEN_URL,
                'iat' => $now,
                'exp' => $now + 3600,
            ]));
            $signature = '';
            if (! openssl_sign($unsigned, $signature, $creds['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('File kunci Google tidak bisa dipakai. Unduh ulang kunci JSON akun layanan.');
            }
            $res = Http::timeout(20)->asForm()->post(self::TOKEN_URL, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $unsigned.'.'.$b64($signature),
            ]);
            $token = (string) ($res->json('access_token') ?? '');
            if ($token === '') {
                throw new RuntimeException('Google menolak kunci akun layanan: '.mb_substr((string) ($res->json('error_description') ?? $res->json('error') ?? 'HTTP '.$res->status()), 0, 150));
            }

            return $token;
        });
    }

    /** @param  mixed  $json */
    private function ensureOk(int $status, $json): void
    {
        if ($status >= 200 && $status < 300) {
            return;
        }
        $message = is_array($json) ? (string) ($json['error']['message'] ?? '') : '';
        if ($status === 403 || $status === 404) {
            throw new RuntimeException('Google Sheets belum dibagikan ke email akun layanan sebagai Editor, atau tautannya salah.');
        }

        throw new RuntimeException('Google Sheets: HTTP '.$status.($message !== '' ? ', '.mb_substr($message, 0, 200) : ''));
    }
}
