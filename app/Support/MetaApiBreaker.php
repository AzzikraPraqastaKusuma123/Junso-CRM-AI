<?php

namespace App\Support;

use App\Services\CrmSettingsService;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Pemutus panggilan otomatis ke Meta dan Threads.
 *
 * Saat Meta memblokir aplikasi (kode 200 subkode 5258005) atau memberi tanda batas panggilan,
 * semua panggilan otomatis berhenti sementara. Developer lain yang terkena blokir yang sama
 * menyarankan agar aplikasi tidak terus memanggil Meta selama blokir berlangsung, dan dokumentasi
 * batas laju Meta meminta aplikasi berhenti sampai waktu pulih yang tertera di header.
 * Tombol Cek izin dan login ulang tetap lewat memakai bypass(), dan jawaban sukses dari Meta
 * langsung membuka jeda. Mengganti App ID juga membuka jeda.
 */
class MetaApiBreaker
{
    /** Lama jeda saat aplikasi diblokir Meta. Setelahnya satu panggilan uji dikirim. */
    public const BLOCK_PAUSE_MINUTES = 360;

    /** Lama jeda bawaan saat Meta menolak karena batas panggilan tanpa perkiraan waktu pulih. */
    public const RATE_PAUSE_MINUTES = 30;

    /** Lama jeda saat Meta menahan tindakan karena dianggap melanggar kebijakan, kode 368. */
    public const POLICY_PAUSE_MINUTES = 60;

    /** Persentase pemakaian header X-App-Usage atau X-Business-Use-Case-Usage yang memicu jeda dini. */
    public const USAGE_PAUSE_PERCENT = 95;

    /** Kode batas laju Graph API menurut dokumentasi Rate Limiting Meta. */
    private const RATE_CODES = [4, 17, 32, 613];

    private const FAMILIES = [
        'graph.facebook.com' => 'meta',
        'rupload.facebook.com' => 'meta',
        'graph.instagram.com' => 'meta',
        'graph.threads.net' => 'threads',
    ];

    private static int $bypassDepth = 0;

    public static function enabled(): bool
    {
        return (bool) config('services.meta_breaker.enabled', true);
    }

    /** Jalankan panggilan yang sengaja diminta Administrator, seperti Cek izin atau login ulang, walau sedang dijeda. */
    public static function bypass(callable $callback): mixed
    {
        self::$bypassDepth++;
        try {
            return $callback();
        } finally {
            self::$bypassDepth--;
        }
    }

    public static function familyFor(string $host): ?string
    {
        $host = strtolower($host);
        foreach (self::FAMILIES as $suffix => $family) {
            if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                return $family;
            }
        }

        return null;
    }

    /**
     * Jeda yang sedang berlaku untuk meta atau threads, atau null bila tidak ada.
     *
     * @return array{kind: string, until: string, reason: string, app: string}|null
     */
    public static function state(string $family): ?array
    {
        $row = Cache::get(self::key($family));
        if (! is_array($row) || ! isset($row['until'])) {
            return null;
        }
        if (now()->greaterThanOrEqualTo($row['until']) || ($row['app'] ?? '') !== self::appId($family)) {
            return null;
        }

        return $row;
    }

    public static function open(string $family, string $kind, int $minutes, string $reason): void
    {
        $minutes = max(1, min($minutes, 24 * 60));
        $until = now()->addMinutes($minutes);
        $current = self::state($family);
        if ($current !== null && now()->parse($current['until'])->greaterThan($until)) {
            return;
        }
        Cache::put(self::key($family), [
            'kind' => $kind,
            'until' => $until->toIso8601String(),
            'reason' => mb_substr($reason, 0, 300),
            'app' => self::appId($family),
        ], $until->copy()->addHour());
        Log::warning("[meta.breaker] panggilan {$family} dijeda {$minutes} menit: {$kind}");
    }

    public static function close(string $family): void
    {
        Cache::forget(self::key($family));
    }

    /** Kalimat untuk tampilan: sampai jam berapa panggilan otomatis dijeda, atau null. */
    public static function describe(string $family): ?string
    {
        $state = self::state($family);
        if ($state === null) {
            return null;
        }
        $label = $family === 'threads' ? 'Threads' : 'Meta';
        $until = now()->parse($state['until'])->timezone('Asia/Jakarta')->format('d M H.i');
        $why = match ($state['kind']) {
            'blocked' => 'karena aplikasi diblokir Meta',
            'policy' => 'karena Meta menahan tindakan sementara',
            default => 'karena batas panggilan Meta hampir habis',
        };

        return "Panggilan otomatis ke {$label} dijeda sampai {$until} WIB {$why}, supaya blokir tidak diperparah. Cek izin dan Sambungkan Ulang tetap bisa dipakai.";
    }

    public static function message(string $family): string
    {
        return self::describe($family) ?? 'Panggilan ke Meta sedang dijeda.';
    }

    public static function middleware(): callable
    {
        return static fn (callable $handler): callable => static function (RequestInterface $request, array $options) use ($handler) {
            $family = self::enabled() ? self::familyFor($request->getUri()->getHost()) : null;
            if ($family === null) {
                return $handler($request, $options);
            }

            if (self::$bypassDepth === 0 && self::state($family) !== null) {
                return Create::rejectionFor(new ConnectException(self::message($family), $request));
            }

            return $handler($request, $options)->then(static function (ResponseInterface $response) use ($family): ResponseInterface {
                try {
                    return self::inspect($family, $response);
                } catch (Throwable) {
                    return $response;
                }
            });
        };
    }

    private static function inspect(string $family, ResponseInterface $response): ResponseInterface
    {
        $status = $response->getStatusCode();

        if ($status < 400) {
            $state = self::state($family);
            if ($state !== null && $state['kind'] !== 'rate') {
                self::close($family);
            }
            self::inspectUsage($family, $response);

            return $response;
        }

        $body = (string) $response->getBody();
        $response = $response->withBody(Utils::streamFor($body));
        $json = json_decode($body, true);
        $error = is_array($json) && is_array($json['error'] ?? null) ? $json['error'] : null;
        if ($error === null) {
            return $response;
        }

        $code = (int) ($error['code'] ?? 0);
        $subcode = (int) ($error['error_subcode'] ?? 0);
        $text = strtolower((string) ($error['message'] ?? ''));
        $reason = "[{$code}".($subcode ? "/{$subcode}" : '').'] '.(string) ($error['message'] ?? '');

        if ($subcode === 5258005 || str_contains($text, 'api access blocked') || str_contains($text, 'cannot call api for app')) {
            self::open($family, 'blocked', self::BLOCK_PAUSE_MINUTES, $reason);
        } elseif (in_array($code, self::RATE_CODES, true) || ($code >= 80000 && $code <= 80014)) {
            self::open($family, 'rate', self::regainMinutes($response) ?? self::RATE_PAUSE_MINUTES, $reason);
        } elseif ($code === 368) {
            self::open($family, 'policy', self::POLICY_PAUSE_MINUTES, $reason);
        }

        return $response;
    }

    /** Berhenti lebih awal saat header pemakaian Meta mendekati 100 persen, sebelum benar-benar ditolak. */
    private static function inspectUsage(string $family, ResponseInterface $response): void
    {
        $peak = 0;
        foreach (['X-App-Usage', 'X-Ad-Account-Usage'] as $header) {
            $data = json_decode($response->getHeaderLine($header), true);
            if (is_array($data)) {
                foreach (['call_count', 'total_cputime', 'total_time', 'acc_id_util_pct'] as $field) {
                    $peak = max($peak, (int) ($data[$field] ?? 0));
                }
            }
        }
        $buc = self::bucRows($response);
        foreach ($buc as $row) {
            foreach (['call_count', 'total_cputime', 'total_time'] as $field) {
                $peak = max($peak, (int) ($row[$field] ?? 0));
            }
        }

        if ($peak >= self::USAGE_PAUSE_PERCENT) {
            self::open($family, 'rate', max(5, self::regainMinutes($response) ?? 5), "Pemakaian batas panggilan {$peak} persen");
        }
    }

    /** Perkiraan menit sampai akses pulih dari header X-Business-Use-Case-Usage, bila ada. */
    private static function regainMinutes(ResponseInterface $response): ?int
    {
        $minutes = null;
        foreach (self::bucRows($response) as $row) {
            if (isset($row['estimated_time_to_regain_access'])) {
                $minutes = max($minutes ?? 0, (int) $row['estimated_time_to_regain_access']);
            }
        }

        return $minutes !== null && $minutes > 0 ? $minutes : null;
    }

    /** @return list<array<string, mixed>> */
    private static function bucRows(ResponseInterface $response): array
    {
        $data = json_decode($response->getHeaderLine('X-Business-Use-Case-Usage'), true);
        $rows = [];
        if (is_array($data)) {
            foreach ($data as $list) {
                foreach ((array) $list as $row) {
                    if (is_array($row)) {
                        $rows[] = $row;
                    }
                }
            }
        }

        return $rows;
    }

    private static function key(string $family): string
    {
        return 'meta-api-breaker:'.$family;
    }

    private static function appId(string $family): string
    {
        $setting = $family === 'threads' ? 'threads_app_id' : 'meta_app_id';
        try {
            $value = trim((string) app(CrmSettingsService::class)->get($setting));
        } catch (Throwable) {
            $value = '';
        }

        return $value !== '' ? $value : trim((string) config("services.{$family}.app_id"));
    }
}
