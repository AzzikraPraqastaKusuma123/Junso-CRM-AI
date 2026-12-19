<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\CrmSetting;
use App\Models\SyncLog;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\Channels\WebsiteJunsoAdapter;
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

        // 5. Shopee Production API
        $checks[] = $this->measure('shopee', 'Shopee (Production API)', function (): array {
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

        // 6. Mesin AI (Gemini / OpenAI / Lokal)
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
