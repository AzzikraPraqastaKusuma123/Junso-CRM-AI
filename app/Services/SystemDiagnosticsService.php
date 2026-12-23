<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\CrmSetting;
use App\Models\SyncLog;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\Channels\WebsiteJunsoAdapter;
use App\Services\Social\MetaConnectionService;
use App\Services\Social\MetaConversionsService;
use App\Services\Social\ThreadsConnectionService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Uji kesehatan seluruh jalur koneksi sistem secara langsung dalam 1 klik
 * (Database, Scheduler, Website Bridge, TikTok Shop, Shopee, AI, & Alert Admin).
 */
class SystemDiagnosticsService
{
    public const CACHE_KEY = 'admin.diagnostics.last_run';

    public function __construct(
        private readonly CrmSettingsService $settings,
        private readonly WebsiteJunsoAdapter $web,
        private readonly TikTokShopAdapter $tiktok,
        private readonly ShopeeAdapter $shopee,
        private readonly TokenMonitorService $tokens,
        private readonly ?TikTokContentService $tiktokContent = null,
        private readonly ?ShopeeContentLiveService $shopeeMedia = null,
        private readonly ?MetaConnectionService $meta = null,
        private readonly ?MetaConversionsService $metaCapi = null,
        private readonly ?ThreadsConnectionService $threads = null,
        private readonly ?AccurateApiService $accurate = null,
    ) {}

    /**
     * @return array<string, mixed>|null
     */
    public function lastRun(): ?array
    {
        $cached = Cache::get(self::CACHE_KEY);

        return is_array($cached) ? $cached : null;
    }

    /**
     * @return array{checked_at: string, summary: array{ok: int, warn: int, error: int, total: int}, checks: list<array<string, mixed>>}
     */
    public function runAll(?int $userId = null): array
    {
        $checks = [];

        // 1. Database
        $checks[] = $this->measure('database', 'Database Utama', function (): array {
            DB::select('SELECT 1');

            return ['status' => 'ok', 'message' => 'Koneksi database '.config('database.default').' aktif dan responsif.'];
        });

        // 2. Scheduler Otomatis
        $checks[] = $this->measure('scheduler', 'Scheduler Sinkron Otomatis', function (): array {
            $hbRaw = CrmSetting::get('scheduler_last_heartbeat_at');
            $hbAt = is_string($hbRaw) && $hbRaw !== '' ? \Illuminate\Support\Carbon::parse($hbRaw) : null;
            if ($hbAt !== null && $hbAt->diffInMinutes(now()) <= 5) {
                $min = (int) $hbAt->diffInMinutes(now());

                return ['status' => 'ok', 'message' => "Aktif · scheduler latar belakang berjalan ({$min} menit lalu)."];
            }

            $lastLog = SyncLog::query()->latest('id')->first(['created_at', 'topic', 'status']);
            if ($lastLog === null || $lastLog->created_at === null) {
                return ['status' => 'warn', 'message' => 'Belum ada log sinkron otomatis tercatat.'];
            }
            $ageMin = (int) $lastLog->created_at->diffInMinutes(now());
            if ($ageMin <= 15) {
                return ['status' => 'ok', 'message' => "Aktif · sinkron terakhir {$ageMin} menit lalu ({$lastLog->topic})."];
            }

            return ['status' => 'warn', 'message' => "Sinkron terakhir {$ageMin} menit lalu. Pastikan cron / schedule:work berjalan di server."];
        });

        // 3. Website junso.id Bridge
        $checks[] = $this->measure('web_junso', 'Website junso.id (Bridge API)', function (): array {
            $ch = Channel::query()->where('code', ChannelCode::WebJunso->value)->first();
            if ($ch === null || trim((string) $this->settings->get('junso_bridge_secret')) === '') {
                return ['status' => 'warn', 'message' => 'Bridge Secret Website belum diisi di Setelan API.'];
            }
            $res = $this->web->testConnection($ch);
            $url = rtrim((string) $this->settings->get('junso_web_base_url'), '/');
            $isLocal = str_contains($url, '127.0.0.1') || str_contains($url, 'localhost');

            if (! $res['ok']) {
                return ['status' => 'error', 'message' => (string) $res['message']];
            }

            return [
                'status' => $isLocal ? 'warn' : 'ok',
                'message' => $res['message'].($isLocal ? " (masih mengarah ke mirror lokal {$url})" : " ({$url})"),
            ];
        });

        // 4. TikTok Shop Production API
        $checks[] = $this->measure('tiktok', 'TikTok Shop (Production API)', function (): array {
            $ch = Channel::query()->where('code', ChannelCode::TikTok->value)->first();
            if ($ch === null || ! $this->tiktok->isConfigured($ch)) {
                return ['status' => 'warn', 'message' => 'Belum terhubung. Lengkapi App Key/Secret lalu klik Sambungkan Akun.'];
            }
            $res = $this->tiktok->testConnection($ch);
            if (! $res['ok']) {
                return ['status' => 'error', 'message' => (string) $res['message']];
            }
            $exp = $ch->token_expires_at ? ' · Token aktif s/d '.$ch->token_expires_at->copy()->timezone('Asia/Jakarta')->format('d M Y H.i').' WIB' : '';

            return ['status' => 'ok', 'message' => $res['message'].$exp];
        });

        // 5. TikTok Konten (Display API)
        $checks[] = $this->measure('tiktok_content', 'TikTok Konten (Display API)', function (): array {
            $svc = $this->tiktokContent ?? app(TikTokContentService::class);
            if (! $svc->isConfigured()) {
                return ['status' => 'warn', 'message' => 'Client Key/Secret TikTok Konten belum diisi di Setelan API.'];
            }
            if (! $svc->isConnected()) {
                return ['status' => 'warn', 'message' => 'Kunci sudah terpasang, tetapi akun TikTok Konten belum disambungkan (OAuth).'];
            }
            $lastErr = trim((string) CrmSetting::get('tiktok_content_last_error'));
            if ($lastErr !== '') {
                return ['status' => 'warn', 'message' => 'Terhubung, namun sinkron terakhir sempat terkendala: '.mb_substr($lastErr, 0, 120)];
            }

            return ['status' => 'ok', 'message' => 'Terhubung aktif · sinkron video akun resmi berjalan normal.'];
        });

        // 6. Shopee Production API
        $checks[] = $this->measure('shopee', 'Shopee Toko (Production API)', function (): array {
            $ch = Channel::query()->where('code', ChannelCode::Shopee->value)->first();
            if ($ch === null || ! $this->shopee->isConfigured($ch)) {
                return ['status' => 'warn', 'message' => 'Belum terhubung. Isi Partner ID/Key di Setelan API untuk menyambungkan Shopee.'];
            }
            $res = $this->shopee->testConnection($ch);

            return [
                'status' => $res['ok'] ? 'ok' : 'error',
                'message' => (string) $res['message'],
            ];
        });

        // 7. Shopee Video dan Live API
        $checks[] = $this->measure('shopee_media', 'Shopee Video dan Live API', function (): array {
            $svc = $this->shopeeMedia ?? app(ShopeeContentLiveService::class);
            $vidOk = $svc->isVideoConfigured() && $svc->isVideoConnected();
            $liveOk = $svc->isLiveConfigured() && $svc->isLiveConnected();
            if ($vidOk && $liveOk) {
                return ['status' => 'ok', 'message' => 'Shopee Video dan Shopee Live keduanya terhubung aktif.'];
            }
            if ($vidOk || $liveOk) {
                $active = $vidOk ? 'Shopee Video' : 'Shopee Live';
                $missing = $vidOk ? 'Shopee Live' : 'Shopee Video';

                return ['status' => 'warn', 'message' => "{$active} aktif; {$missing} belum disambungkan di Setelan API."];
            }

            return ['status' => 'warn', 'message' => 'Belum terhubung. Isi Partner ID/Key Shopee Video dan Shopee Live di Setelan API.'];
        });

        // 8. Meta (Instagram, Facebook, Ads, dan CAPI)
        $checks[] = $this->measure('meta', 'Meta (IG, Facebook, dan CAPI)', function (): array {
            $svc = $this->meta ?? app(MetaConnectionService::class);
            $capi = $this->metaCapi ?? app(MetaConversionsService::class);
            $capiStatus = $capi->status();
            $capiActive = (bool) ($capiStatus['enabled'] ?? false) && (bool) ($capiStatus['token_set'] ?? false);

            if (! $svc->isConfigured()) {
                return ['status' => 'warn', 'message' => 'App ID dan App Secret Meta belum diisi di Setelan API.'];
            }
            if (! $svc->isConnected()) {
                return ['status' => 'warn', 'message' => 'Kunci Meta terpasang, tetapi Halaman Facebook dan Instagram belum di-authorize.'];
            }

            return [
                'status' => 'ok',
                'message' => 'Instagram dan Facebook terhubung aktif'.($capiActive ? ' · Meta CAPI aktif.' : ' · Meta CAPI belum diaktifkan.'),
            ];
        });

        // 9. Threads API
        $checks[] = $this->measure('threads', 'Threads API', function (): array {
            $svc = $this->threads ?? app(ThreadsConnectionService::class);
            if (! $svc->isConfigured()) {
                return ['status' => 'warn', 'message' => 'Opsional · Threads App ID/Secret belum diisi.'];
            }
            if (! $svc->isConnected()) {
                return ['status' => 'warn', 'message' => 'Kunci Threads terpasang, tetapi akun Threads belum disambungkan.'];
            }

            return ['status' => 'ok', 'message' => 'Akun Threads terhubung aktif untuk publikasi terjadwal.'];
        });

        // 10. Accurate Online API
        $checks[] = $this->measure('accurate', 'Accurate Online API', function (): array {
            $svc = $this->accurate ?? app(AccurateApiService::class);
            $st = $svc->status();
            if (! ($st['connected'] ?? false)) {
                return ['status' => 'warn', 'message' => 'Opsional · Accurate API belum tersambung (impor Excel manual tetap tersedia).'];
            }
            $dbName = trim((string) ($st['db_name'] ?? ''));

            return ['status' => 'ok', 'message' => 'Terhubung ke Accurate Online'.($dbName !== '' ? " ({$dbName})" : '').'.'];
        });

        // 11. Mesin AI (Gemini / OpenAI / Lokal)
        $checks[] = $this->measure('ai', 'Mesin AI (Gemini / OpenAI)', function () use ($userId): array {
            $provider = (string) $this->settings->get('ai_provider');
            $key = trim((string) $this->settings->get('ai_api_key'));
            if ($provider === 'local' || $provider === '' || $key === '') {
                return ['status' => 'warn', 'message' => 'Mode Lokal aktif (0 token API). Pilih Gemini/OpenAI di Setelan API untuk AI generatif.'];
            }
            $res = $this->tokens->checkAiLive($userId);

            return [
                'status' => $res['ok'] ? 'ok' : 'error',
                'message' => (string) $res['message'],
            ];
        });

        // 7. Notifikasi Alert Admin (Telegram / Email)
        $checks[] = $this->measure('alerts', 'Notifikasi Alert Admin (Telegram / Email)', function (): array {
            $tgOk = trim((string) $this->settings->get('alert_telegram_bot_token')) !== ''
                && trim((string) $this->settings->get('alert_telegram_chat_id')) !== '';
            $mailOk = (bool) $this->settings->get('alert_email_enabled')
                && trim((string) $this->settings->get('alert_email_recipients')) !== '';

            if ($tgOk || $mailOk) {
                $via = array_values(array_filter([$tgOk ? 'Telegram' : null, $mailOk ? 'Email' : null]));

                return ['status' => 'ok', 'message' => 'Aktif melalui '.implode(' dan ', $via).'.'];
            }

            return ['status' => 'warn', 'message' => 'Telegram dan Email belum diaktifkan (alert hanya tampil di layar browser).'];
        });

        $summary = [
            'ok' => count(array_filter($checks, fn ($c) => $c['status'] === 'ok')),
            'warn' => count(array_filter($checks, fn ($c) => $c['status'] === 'warn')),
            'error' => count(array_filter($checks, fn ($c) => $c['status'] === 'error')),
            'total' => count($checks),
        ];

        $result = [
            'checked_at' => now()->toIso8601String(),
            'summary' => $summary,
            'checks' => $checks,
        ];

        Cache::put(self::CACHE_KEY, $result, now()->addDays(7));

        return $result;
    }

    /**
     * @param  callable(): array{status: string, message: string}  $fn
     * @return array{key: string, label: string, status: string, latency_ms: int, message: string}
     */
    private function measure(string $key, string $label, callable $fn): array
    {
        $t0 = hrtime(true);
        try {
            $res = $fn();
            $ms = (int) round((hrtime(true) - $t0) / 1_000_000);

            return [
                'key' => $key,
                'label' => $label,
                'status' => $res['status'],
                'latency_ms' => max(0, $ms),
                'message' => $res['message'],
            ];
        } catch (Throwable $e) {
            $ms = (int) round((hrtime(true) - $t0) / 1_000_000);

            return [
                'key' => $key,
                'label' => $label,
                'status' => 'error',
                'latency_ms' => max(0, $ms),
                'message' => mb_substr($e->getMessage(), 0, 220),
            ];
        }
    }
}
