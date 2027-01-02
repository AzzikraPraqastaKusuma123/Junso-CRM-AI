<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Models\AiTokenUsage;
use App\Models\Channel;
use App\Models\SystemAlert;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\Social\MetaConnectionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Monitor durasi token OAuth marketplace & pencatatan riil pemakaian token AI
 * (Gemini / OpenAI) dari metadata resmi respons API. Tidak ada data dummy/estimasi.
 */
class TokenMonitorService
{
    public const TZ = 'Asia/Jakarta';

    private const AI_CHECK_CACHE_KEY = 'admin.token_monitor.ai_last_check';

    public function __construct(
        private readonly CrmSettingsService $settings,
        private readonly ShopeeAdapter $shopee,
        private readonly TikTokShopAdapter $tiktok,
        private readonly SystemAlertService $alerts,
        private readonly MetaConnectionService $meta,
    ) {}

    /**
     * Catat pemakaian token riil dari respons resmi Gemini (`usageMetadata`) atau OpenAI (`usage`).
     */
    public function recordAiUsage(
        string $provider,
        string $model,
        string $feature,
        string $status,
        int $promptTokens = 0,
        int $outputTokens = 0,
        int $thoughtTokens = 0,
        int $totalTokens = 0,
        int $durationMs = 0,
        ?int $httpStatus = null,
        ?string $errorMessage = null,
        ?int $userId = null,
    ): void {
        try {
            $computedTotal = $totalTokens > 0
                ? $totalTokens
                : max(0, $promptTokens + $outputTokens + $thoughtTokens);

            AiTokenUsage::query()->create([
                'user_id' => $userId ?? (auth()->check() ? auth()->id() : null),
                'provider' => mb_substr(strtolower(trim($provider)), 0, 32),
                'model' => mb_substr(trim($model), 0, 100),
                'feature' => mb_substr(trim($feature), 0, 64),
                'status' => $status === 'failed' ? 'failed' : 'success',
                'prompt_tokens' => max(0, $promptTokens),
                'output_tokens' => max(0, $outputTokens),
                'thought_tokens' => max(0, $thoughtTokens),
                'total_tokens' => max(0, $computedTotal),
                'duration_ms' => max(0, $durationMs),
                'http_status' => $httpStatus,
                'error_message' => $errorMessage !== null ? mb_substr(trim($errorMessage), 0, 300) : null,
                'created_at' => now(),
            ]);

            if ($computedTotal > 0) {
                $this->checkTokenBudgets();
            }
        } catch (Throwable) {
            // Pencatatan metrik tidak boleh menggagalkan fitur utama.
        }
    }

    /**
     * Periksa batas kuota token AI harian & bulanan, lalu kirim SystemAlert
     * otomatis saat pemakaian mencapai >= 80% (warning) atau >= 100% (critical).
     */
    public function checkTokenBudgets(): void
    {
        $budget = $this->budgetStatus();

        $pairs = [
            [
                'code' => 'ai.token_budget_daily',
                'label' => 'harian',
                'limit' => $budget['daily_limit'],
                'used' => $budget['daily_used'],
                'pct' => $budget['daily_pct'],
                'status' => $budget['daily_status'],
            ],
            [
                'code' => 'ai.token_budget_monthly',
                'label' => 'bulanan',
                'limit' => $budget['monthly_limit'],
                'used' => $budget['monthly_used'],
                'pct' => $budget['monthly_pct'],
                'status' => $budget['monthly_status'],
            ],
        ];

        foreach ($pairs as $p) {
            if ($p['limit'] <= 0 || $p['status'] === 'ok' || $p['status'] === 'unlimited') {
                $this->alerts->resolveByCode($p['code']);

                continue;
            }

            $isExceeded = $p['status'] === 'exceeded';
            $usedFmt = number_format($p['used'], 0, ',', '.');
            $limitFmt = number_format($p['limit'], 0, ',', '.');

            $this->alerts->report(
                code: $p['code'],
                title: $isExceeded
                    ? "Batas token AI {$p['label']} telah tercapai ({$p['pct']}%)"
                    : "Pemakaian token AI {$p['label']} mendekati batas ({$p['pct']}%)",
                message: "Pemakaian token AI {$p['label']} tercatat {$usedFmt} dari batas {$limitFmt} token ({$p['pct']}%).",
                channel: null,
                severity: $isExceeded ? SystemAlert::SEVERITY_CRITICAL : SystemAlert::SEVERITY_WARNING,
                actionHint: 'Pantau rincian pemakaian di Monitor Token dan AI atau sesuaikan batas kuota di Setelan API.',
                actionUrl: '/admin/tokens',
            );
        }
    }

    /**
     * Status pemakaian terhadap batas kuota token AI harian & bulanan (0 = tanpa batas).
     *
     * @return array<string, mixed>
     */
    public function budgetStatus(): array
    {
        $dailyLimit = max(0, (int) $this->settings->get('ai_daily_token_limit'));
        $monthlyLimit = max(0, (int) $this->settings->get('ai_monthly_token_limit'));

        $dailyUsed = $this->aggregateUsage(now(self::TZ)->startOfDay()->utc())['total_tokens'];
        $monthlyUsed = $this->aggregateUsage(now(self::TZ)->startOfMonth()->utc())['total_tokens'];

        $calc = static function (int $used, int $limit): array {
            if ($limit <= 0) {
                return ['pct' => null, 'raw_pct' => null, 'status' => 'unlimited'];
            }
            $raw = round(($used / $limit) * 100, 1);
            $status = $used >= $limit ? 'exceeded' : ($raw >= 80.0 ? 'warning' : 'ok');

            return ['pct' => min(100.0, $raw), 'raw_pct' => $raw, 'status' => $status];
        };

        $d = $calc($dailyUsed, $dailyLimit);
        $m = $calc($monthlyUsed, $monthlyLimit);

        return [
            'daily_limit' => $dailyLimit,
            'daily_used' => $dailyUsed,
            'daily_pct' => $d['raw_pct'],
            'daily_bar_pct' => $d['pct'],
            'daily_status' => $d['status'],
            'monthly_limit' => $monthlyLimit,
            'monthly_used' => $monthlyUsed,
            'monthly_pct' => $m['raw_pct'],
            'monthly_bar_pct' => $m['pct'],
            'monthly_status' => $m['status'],
        ];
    }

    /**
     * Ekstrak token riil dari JSON respons Google Gemini (`usageMetadata`).
     *
     * @param  array<string, mixed>  $json
     * @return array{prompt: int, output: int, thought: int, total: int}
     */
    public function extractGeminiTokens(array $json): array
    {
        $meta = (array) ($json['usageMetadata'] ?? []);
        $prompt = max(0, (int) ($meta['promptTokenCount'] ?? 0));
        $output = max(0, (int) ($meta['candidatesTokenCount'] ?? 0));
        $thought = max(0, (int) ($meta['thoughtsTokenCount'] ?? 0));
        $total = max(0, (int) ($meta['totalTokenCount'] ?? ($prompt + $output + $thought)));

        return [
            'prompt' => $prompt,
            'output' => $output,
            'thought' => $thought,
            'total' => $total,
        ];
    }

    /**
     * Ekstrak token riil dari JSON respons OpenAI (`usage`).
     *
     * @param  array<string, mixed>  $json
     * @return array{prompt: int, output: int, thought: int, total: int}
     */
    public function extractOpenAiTokens(array $json): array
    {
        $usage = (array) ($json['usage'] ?? []);
        $prompt = max(0, (int) ($usage['prompt_tokens'] ?? 0));
        $output = max(0, (int) ($usage['completion_tokens'] ?? 0));
        $thought = max(0, (int) ($usage['completion_tokens_details']['reasoning_tokens'] ?? 0));
        $total = max(0, (int) ($usage['total_tokens'] ?? ($prompt + $output)));

        return [
            'prompt' => $prompt,
            'output' => $output,
            'thought' => $thought,
            'total' => $total,
        ];
    }

    /**
     * Uji langsung API AI yang dikonfigurasi (Gemini / OpenAI) untuk mengecek:
     * 1) validitas Kunci API & batas kapasitas token model asli dari penyedia,
     * 2) panggilan uji singkat yang mengembalikan angka token riil dan menyimpannya ke log.
     *
     * @return array<string, mixed>
     */
    public function checkAiLive(?int $userId = null): array
    {
        $provider = (string) $this->settings->get('ai_provider');
        $apiKey = trim((string) $this->settings->get('ai_api_key'));
        $model = trim((string) $this->settings->get('ai_model')) ?: 'gemini-3.5-flash-lite';

        if ($provider === 'local' || $provider === '') {
            $result = [
                'ok' => false,
                'provider' => 'local',
                'model' => 'junso-crm-heuristic-v1',
                'checked_at' => now()->toIso8601String(),
                'message' => 'Mode AI saat ini masih "Lokal (Tanpa Kunci API)". Pilih Google Gemini API atau OpenAI dan isi Kunci API di Setelan API agar token AI riil dapat dicek dan dipantau.',
            ];
            Cache::put(self::AI_CHECK_CACHE_KEY, $result, now()->addDays(7));

            return $result;
        }

        if ($apiKey === '') {
            $result = [
                'ok' => false,
                'provider' => $provider,
                'model' => $model,
                'checked_at' => now()->toIso8601String(),
                'message' => 'Kunci API AI belum diisi di menu Setelan API.',
            ];
            Cache::put(self::AI_CHECK_CACHE_KEY, $result, now()->addDays(7));

            return $result;
        }

        if ($provider === 'gemini') {
            return $this->checkGeminiLive($apiKey, $model, $userId);
        }

        if ($provider === 'openai') {
            return $this->checkOpenAiLive($apiKey, $model, $userId);
        }

        return [
            'ok' => false,
            'provider' => $provider,
            'model' => $model,
            'checked_at' => now()->toIso8601String(),
            'message' => "Penyedia AI '{$provider}' tidak dikenali.",
        ];
    }

    /**
     * Ringkasan penuh untuk halaman `/admin/tokens` (100% data riil database & API).
     *
     * @return array<string, mixed>
     */
    public function buildOverview(int $days = 30): array
    {
        $days = max(1, min(90, $days));
        $todayStart = now(self::TZ)->startOfDay()->utc();
        $periodStart = now(self::TZ)->subDays($days - 1)->startOfDay()->utc();

        $provider = (string) $this->settings->get('ai_provider') ?: 'local';
        $apiKeySet = trim((string) $this->settings->get('ai_api_key')) !== '';
        $model = trim((string) $this->settings->get('ai_model')) ?: ($provider === 'openai' ? 'gpt-4o-mini' : 'gemini-3.5-flash-lite');

        $lastCheck = Cache::get(self::AI_CHECK_CACHE_KEY);
        if (! is_array($lastCheck)) {
            $lastCheck = null;
        }

        return [
            'server_time' => now()->toIso8601String(),
            'period_days' => $days,
            'channel_tokens' => $this->channelTokens(),
            'ai_config' => [
                'provider' => $provider,
                'provider_label' => match ($provider) {
                    'gemini' => 'Google Gemini API',
                    'openai' => 'OpenAI API',
                    default => 'Lokal (Tanpa API AI)',
                },
                'model' => $provider === 'local' ? 'Mesin Aturan Lokal' : $model,
                'api_key_set' => $apiKeySet,
                'is_external_ai' => $provider !== 'local' && $apiKeySet,
                'last_check' => $lastCheck,
            ],
            'ai_usage' => [
                'today' => $this->aggregateUsage($todayStart),
                'period' => $this->aggregateUsage($periodStart),
                'all_time' => $this->aggregateUsage(null),
                'budget' => $this->budgetStatus(),
                'by_feature' => $this->usageByFeature($periodStart),
                'by_model' => $this->usageByModel($periodStart),
                'daily' => $this->dailyUsage(14),
                'recent_logs' => $this->recentLogs(30),
            ],
        ];
    }

    /**
     * Ringkasan ringkas untuk kartu di Beranda Administrator (`/admin`).
     *
     * @return array<string, mixed>
     */
    public function summaryForDashboard(): array
    {
        $todayStart = now(self::TZ)->startOfDay()->utc();
        $monthStart = now(self::TZ)->subDays(29)->startOfDay()->utc();
        $provider = (string) $this->settings->get('ai_provider') ?: 'local';
        $apiKeySet = trim((string) $this->settings->get('ai_api_key')) !== '';
        $model = trim((string) $this->settings->get('ai_model')) ?: 'gemini-3.5-flash-lite';

        return [
            'channel_tokens' => $this->channelTokens(),
            'ai_provider' => $provider,
            'ai_model' => $provider === 'local' ? 'Mesin Aturan Lokal' : $model,
            'ai_api_key_set' => $apiKeySet,
            'ai_today' => $this->aggregateUsage($todayStart),
            'ai_30d' => $this->aggregateUsage($monthStart),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function channelTokens(): array
    {
        $channels = Channel::query()->orderBy('id')->get();
        $out = [];

        foreach ($channels as $ch) {
            if (! $ch->code->isOnlineApi()) {
                continue;
            }

            if ($ch->code === ChannelCode::WebJunso) {
                $secretSet = trim((string) $this->settings->get('junso_bridge_secret')) !== '';
                $url = rtrim((string) $this->settings->get('junso_web_base_url'), '/');

                $out[] = [
                    'id' => $ch->id,
                    'code' => $ch->code->value,
                    'name' => $ch->name,
                    'shop_name' => $ch->shop_name ?: $ch->name,
                    'external_shop_id' => $url !== '' ? $url : null,
                    'token_type' => 'Kunci Bridge Website (Gratis · Permanen)',
                    'is_configured' => $ch->is_active && $secretSet,
                    'has_access_token' => $secretSet,
                    'has_refresh_token' => false,
                    'can_refresh' => false,
                    'expires_at' => null,
                    'remaining_seconds' => null,
                    'remaining_label' => $secretSet ? 'Permanen (tidak kedaluwarsa otomatis)' : 'Belum diisi',
                    'status' => $secretSet ? 'active' : 'unconfigured',
                    'last_synced_at' => $ch->last_synced_at?->toIso8601String(),
                ];

                continue;
            }

            $configured = $ch->code === ChannelCode::TikTok
                ? $this->tiktok->isConfigured($ch)
                : $this->shopee->isConfigured($ch);

            $expiresAt = $ch->token_expires_at;
            $remainingSec = $expiresAt !== null ? (int) now()->diffInSeconds($expiresAt, false) : null;

            $status = 'unconfigured';
            if ($configured) {
                if ($remainingSec === null) {
                    $status = 'active';
                } elseif ($remainingSec <= 0) {
                    $status = 'expired';
                } elseif ($remainingSec <= 86400) {
                    $status = 'expiring_soon';
                } else {
                    $status = 'active';
                }
            }

            $out[] = [
                'id' => $ch->id,
                'code' => $ch->code->value,
                'name' => $ch->name,
                'shop_name' => $ch->shop_name ?: $ch->name,
                'external_shop_id' => $ch->external_shop_id ?: null,
                'token_type' => 'Kunci Login API (Gratis · Auto-Perpanjang)',
                'is_configured' => $configured,
                'has_access_token' => (string) $ch->access_token !== '',
                'has_refresh_token' => (string) $ch->refresh_token !== '',
                'can_refresh' => (string) $ch->refresh_token !== '',
                'expires_at' => $expiresAt?->toIso8601String(),
                'remaining_seconds' => $remainingSec,
                'remaining_label' => $this->formatRemaining($configured, $remainingSec),
                'status' => $status,
                'last_synced_at' => $ch->last_synced_at?->toIso8601String(),
            ];
        }

        $meta = $this->metaToken();
        if ($meta !== null) {
            $out[] = $meta;
        }

        $tiktokContent = $this->tiktokContentToken();
        if ($tiktokContent !== null) {
            $out[] = $tiktokContent;
        }

        return $out;
    }

    /**
     * Sambungan TikTok Konten (Display API / Login Kit) untuk tarik video organik.
     *
     * @return array<string, mixed>|null
     */
    private function tiktokContentToken(): ?array
    {
        $svc = app(TikTokContentService::class);
        $s = $svc->status();
        if (! $s['configured'] && ! $s['connected']) {
            return null;
        }

        $expiresAt = $s['refresh_expires_at'] ? Carbon::parse((string) $s['refresh_expires_at']) : null;
        $remainingSec = $expiresAt !== null ? (int) now()->diffInSeconds($expiresAt, false) : null;
        $needsReconnect = (bool) ($s['needs_reconnect'] ?? false);

        $status = 'unconfigured';
        $label = 'Belum disambungkan';
        if ($s['connected']) {
            if ($needsReconnect) {
                $status = 'expired';
                $label = 'Perlu Sambungkan Ulang';
            } elseif ($remainingSec !== null && $remainingSec <= 0) {
                $status = 'expired';
                $label = $this->formatRemaining(true, $remainingSec);
            } elseif ($remainingSec !== null && $remainingSec <= 7 * 86400) {
                $status = 'expiring_soon';
                $label = $this->formatRemaining(true, $remainingSec);
            } else {
                $status = 'active';
                $label = $this->formatRemaining(true, $remainingSec);
            }
        }

        $modeLabel = match ($s['mode'] ?? '') {
            'sandbox' => 'Sandbox',
            'production' => 'Production',
            default => 'Display API',
        };

        return [
            'id' => -1,
            'code' => 'tiktok_content',
            'name' => "TikTok Konten ({$modeLabel})",
            'shop_name' => $s['display_name'] ?: 'Akun TikTok Organik',
            'external_shop_id' => null,
            'token_type' => "OAuth Login Kit ({$modeLabel} · Auto-Refresh)",
            'is_configured' => (bool) $s['connected'],
            'has_access_token' => (bool) $s['connected'] && ! $needsReconnect,
            'has_refresh_token' => (bool) $s['connected'] && ! $needsReconnect,
            'can_refresh' => false,
            'expires_at' => $needsReconnect ? null : $expiresAt?->toIso8601String(),
            'remaining_seconds' => $needsReconnect ? null : $remainingSec,
            'remaining_label' => $label,
            'status' => $status,
            'last_synced_at' => $s['last_synced_at'] ?? null,
        ];
    }

    /**
     * Sambungan Meta untuk posting otomatis ke Facebook dan Instagram. Tidak diperpanjang
     * otomatis: bila ditolak Meta, Administrator perlu klik Sambungkan Ulang di Setelan API.
     *
     * @return array<string, mixed>|null
     */
    private function metaToken(): ?array
    {
        $s = $this->meta->status();
        if (! $s['configured'] && ! $s['connected']) {
            return null;
        }

        $expiresAt = $s['user_token_expires_at'] ? Carbon::parse((string) $s['user_token_expires_at']) : null;
        $remainingSec = $expiresAt !== null ? (int) now()->diffInSeconds($expiresAt, false) : null;
        $health = is_array($s['health']) ? $s['health'] : null;
        $rejected = $health !== null && ($health['ok'] ?? true) === false;

        $status = 'unconfigured';
        $label = 'Belum terhubung';
        if ($s['connected']) {
            if ($rejected) {
                $status = 'expired';
                $label = 'Ditolak Meta, perlu Sambungkan Ulang';
            } elseif ($remainingSec !== null && $remainingSec <= 0) {
                $status = 'expired';
                $label = $this->formatRemaining(true, $remainingSec);
            } elseif ($remainingSec !== null && $remainingSec <= 7 * 86400) {
                $status = 'expiring_soon';
                $label = $this->formatRemaining(true, $remainingSec);
            } else {
                $status = 'active';
                $label = $remainingSec !== null ? $this->formatRemaining(true, $remainingSec) : 'Tidak kedaluwarsa selama sambungan valid';
            }
        }

        $shop = $s['page_name'] ? 'Halaman '.$s['page_name'] : 'Belum memilih Halaman';
        if ($s['ig_username']) {
            $shop .= ' · @'.$s['ig_username'];
        }

        return [
            'id' => 0,
            'code' => 'meta',
            'name' => 'Meta: Facebook dan Instagram',
            'shop_name' => $shop,
            'external_shop_id' => null,
            'token_type' => 'Token Halaman Meta (Gratis · Login ulang manual)',
            'is_configured' => (bool) $s['connected'],
            'has_access_token' => (bool) $s['connected'],
            'has_refresh_token' => false,
            'can_refresh' => false,
            'expires_at' => $expiresAt?->toIso8601String(),
            'remaining_seconds' => $remainingSec,
            'remaining_label' => $label,
            'status' => $status,
            'last_synced_at' => $health['checked_at'] ?? null,
        ];
    }

    private function formatRemaining(bool $configured, ?int $seconds): string
    {
        if (! $configured) {
            return 'Belum terhubung';
        }

        if ($seconds === null) {
            return 'Aktif (masa berlaku tidak dikirim server)';
        }

        $abs = abs($seconds);
        $days = intdiv($abs, 86400);
        $hours = intdiv($abs % 86400, 3600);
        $minutes = intdiv($abs % 3600, 60);

        $parts = [];
        if ($days > 0) {
            $parts[] = "{$days} hari";
        }
        if ($hours > 0 || $days > 0) {
            $parts[] = "{$hours} jam";
        }
        $parts[] = "{$minutes} menit";

        $text = implode(' ', $parts);

        return $seconds <= 0 ? "Kedaluwarsa {$text} lalu" : "Sisa {$text}";
    }

    /**
     * @return array<string, int>
     */
    private function aggregateUsage(?Carbon $sinceUtc): array
    {
        $row = AiTokenUsage::query()
            ->when($sinceUtc !== null, fn ($q) => $q->where('created_at', '>=', $sinceUtc))
            ->selectRaw("
                COUNT(*) as requests,
                SUM(CASE WHEN status = 'success' THEN 1 ELSE 0 END) as success,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed,
                COALESCE(SUM(prompt_tokens), 0) as prompt_tokens,
                COALESCE(SUM(output_tokens), 0) as output_tokens,
                COALESCE(SUM(thought_tokens), 0) as thought_tokens,
                COALESCE(SUM(total_tokens), 0) as total_tokens,
                COALESCE(AVG(NULLIF(duration_ms, 0)), 0) as avg_latency_ms
            ")
            ->first();

        return [
            'requests' => (int) ($row?->requests ?? 0),
            'success' => (int) ($row?->success ?? 0),
            'failed' => (int) ($row?->failed ?? 0),
            'prompt_tokens' => (int) ($row?->prompt_tokens ?? 0),
            'output_tokens' => (int) ($row?->output_tokens ?? 0),
            'thought_tokens' => (int) ($row?->thought_tokens ?? 0),
            'total_tokens' => (int) ($row?->total_tokens ?? 0),
            'avg_latency_ms' => (int) round((float) ($row?->avg_latency_ms ?? 0)),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function usageByFeature(Carbon $sinceUtc): array
    {
        return AiTokenUsage::query()
            ->where('created_at', '>=', $sinceUtc)
            ->selectRaw('
                feature,
                COUNT(*) as requests,
                COALESCE(SUM(prompt_tokens), 0) as prompt_tokens,
                COALESCE(SUM(output_tokens), 0) as output_tokens,
                COALESCE(SUM(thought_tokens), 0) as thought_tokens,
                COALESCE(SUM(total_tokens), 0) as total_tokens,
                COALESCE(AVG(NULLIF(duration_ms, 0)), 0) as avg_latency_ms
            ')
            ->groupBy('feature')
            ->orderByDesc('total_tokens')
            ->get()
            ->map(fn ($r): array => [
                'feature' => (string) $r->feature,
                'label' => AiTokenUsage::featureLabel((string) $r->feature),
                'requests' => (int) $r->requests,
                'prompt_tokens' => (int) $r->prompt_tokens,
                'output_tokens' => (int) $r->output_tokens,
                'thought_tokens' => (int) $r->thought_tokens,
                'total_tokens' => (int) $r->total_tokens,
                'avg_latency_ms' => (int) round((float) $r->avg_latency_ms),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function usageByModel(Carbon $sinceUtc): array
    {
        return AiTokenUsage::query()
            ->where('created_at', '>=', $sinceUtc)
            ->selectRaw('
                provider,
                model,
                COUNT(*) as requests,
                COALESCE(SUM(prompt_tokens), 0) as prompt_tokens,
                COALESCE(SUM(output_tokens), 0) as output_tokens,
                COALESCE(SUM(total_tokens), 0) as total_tokens,
                COALESCE(AVG(NULLIF(duration_ms, 0)), 0) as avg_latency_ms
            ')
            ->groupBy('provider', 'model')
            ->orderByDesc('total_tokens')
            ->get()
            ->map(fn ($r): array => [
                'provider' => (string) $r->provider,
                'model' => (string) $r->model,
                'requests' => (int) $r->requests,
                'prompt_tokens' => (int) $r->prompt_tokens,
                'output_tokens' => (int) $r->output_tokens,
                'total_tokens' => (int) $r->total_tokens,
                'avg_latency_ms' => (int) round((float) $r->avg_latency_ms),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function dailyUsage(int $days): array
    {
        $today = now(self::TZ)->startOfDay();
        $first = $today->copy()->subDays($days - 1);

        $rows = AiTokenUsage::query()
            ->where('created_at', '>=', $first->copy()->utc())
            ->get(['status', 'prompt_tokens', 'output_tokens', 'total_tokens', 'created_at'])
            ->groupBy(fn (AiTokenUsage $u): string => $u->created_at->copy()->timezone(self::TZ)->toDateString());

        $out = [];
        for ($d = $first->copy(); $d->lte($today); $d->addDay()) {
            $key = $d->toDateString();
            $group = $rows->get($key, collect());
            $out[] = [
                'date' => $key,
                'label' => $d->locale('id')->translatedFormat('j M'),
                'requests' => $group->count(),
                'failed' => $group->where('status', 'failed')->count(),
                'prompt_tokens' => (int) $group->sum('prompt_tokens'),
                'output_tokens' => (int) $group->sum('output_tokens'),
                'total_tokens' => (int) $group->sum('total_tokens'),
            ];
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recentLogs(int $limit): array
    {
        return AiTokenUsage::query()
            ->with('user:id,name')
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(fn (AiTokenUsage $u): array => [
                'id' => $u->id,
                'user_name' => $u->user?->name ?? 'Sistem',
                'provider' => $u->provider,
                'model' => $u->model,
                'feature' => $u->feature,
                'feature_label' => AiTokenUsage::featureLabel($u->feature),
                'status' => $u->status,
                'prompt_tokens' => $u->prompt_tokens,
                'output_tokens' => $u->output_tokens,
                'thought_tokens' => $u->thought_tokens,
                'total_tokens' => $u->total_tokens,
                'duration_ms' => $u->duration_ms,
                'http_status' => $u->http_status,
                'error_message' => $u->error_message,
                'created_at' => $u->created_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function checkGeminiLive(string $apiKey, string $model, ?int $userId): array
    {
        $modelInfo = null;
        $inputLimit = null;
        $outputLimit = null;
        $displayName = $model;

        try {
            $metaRes = Http::timeout(15)
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->acceptJson()
                ->get('https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($model));

            if ($metaRes->successful()) {
                $modelInfo = (array) $metaRes->json();
                $displayName = (string) ($modelInfo['displayName'] ?? $model);
                $inputLimit = isset($modelInfo['inputTokenLimit']) ? (int) $modelInfo['inputTokenLimit'] : null;
                $outputLimit = isset($modelInfo['outputTokenLimit']) ? (int) $modelInfo['outputTokenLimit'] : null;
            }
        } catch (Throwable) {
            // Lanjutkan ke uji generateContent agar error jaringan/kuota tetap tertangkap jelas.
        }

        $genConfig = ['maxOutputTokens' => 32, 'temperature' => 0];
        $modelLower = strtolower($model);
        if (str_contains($modelLower, '2.5')) {
            $genConfig['thinkingConfig'] = ['thinkingBudget' => 0];
        } elseif (preg_match('/gemini-(3(\.\d+)?|4|flash-latest|flash-lite-latest|pro-latest)/', $modelLower) === 1) {
            $genConfig['thinkingConfig'] = ['thinkingLevel' => 'minimal'];
        }

        $t0 = hrtime(true);
        try {
            $res = Http::timeout(25)
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->acceptJson()
                ->post('https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($model).':generateContent', [
                    'contents' => [['parts' => [['text' => 'Balas satu kata: ok']]]],
                    'generationConfig' => $genConfig,
                ]);
            $ms = (int) round((hrtime(true) - $t0) / 1_000_000);

            if ($res->failed()) {
                $err = (string) ($res->json('error.message') ?? 'HTTP '.$res->status());
                $this->recordAiUsage('gemini', $model, 'token.check', 'failed', 0, 0, 0, 0, $ms, $res->status(), $err, $userId);
                $result = [
                    'ok' => false,
                    'provider' => 'gemini',
                    'model' => $model,
                    'model_display_name' => $displayName,
                    'input_token_limit' => $inputLimit,
                    'output_token_limit' => $outputLimit,
                    'http_status' => $res->status(),
                    'latency_ms' => $ms,
                    'checked_at' => now()->toIso8601String(),
                    'message' => 'Gemini API menolak permintaan (HTTP '.$res->status().'): '.mb_substr($err, 0, 220),
                ];
                Cache::put(self::AI_CHECK_CACHE_KEY, $result, now()->addDays(7));

                return $result;
            }

            $json = (array) $res->json();
            $tokens = $this->extractGeminiTokens($json);
            $this->recordAiUsage(
                'gemini',
                $model,
                'token.check',
                'success',
                $tokens['prompt'],
                $tokens['output'],
                $tokens['thought'],
                $tokens['total'],
                $ms,
                $res->status(),
                null,
                $userId,
            );

            $result = [
                'ok' => true,
                'provider' => 'gemini',
                'model' => $model,
                'model_display_name' => $displayName,
                'input_token_limit' => $inputLimit,
                'output_token_limit' => $outputLimit,
                'http_status' => $res->status(),
                'latency_ms' => $ms,
                'last_test_tokens' => $tokens['total'],
                'checked_at' => now()->toIso8601String(),
                'message' => "Terhubung ke {$displayName} ({$ms} ms · uji memakai {$tokens['total']} token riil).",
            ];
            Cache::put(self::AI_CHECK_CACHE_KEY, $result, now()->addDays(7));

            return $result;
        } catch (Throwable $e) {
            $ms = (int) round((hrtime(true) - $t0) / 1_000_000);
            $this->recordAiUsage('gemini', $model, 'token.check', 'failed', 0, 0, 0, 0, $ms, null, $e->getMessage(), $userId);

            $result = [
                'ok' => false,
                'provider' => 'gemini',
                'model' => $model,
                'model_display_name' => $displayName,
                'input_token_limit' => $inputLimit,
                'output_token_limit' => $outputLimit,
                'http_status' => null,
                'latency_ms' => $ms,
                'checked_at' => now()->toIso8601String(),
                'message' => 'Gagal menghubungi Gemini API: '.mb_substr($e->getMessage(), 0, 220),
            ];
            Cache::put(self::AI_CHECK_CACHE_KEY, $result, now()->addDays(7));

            return $result;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function checkOpenAiLive(string $apiKey, string $model, ?int $userId): array
    {
        $t0 = hrtime(true);
        try {
            $res = Http::timeout(25)
                ->withToken($apiKey)
                ->acceptJson()
                ->post('https://api.openai.com/v1/chat/completions', [
                    'model' => $model,
                    'max_tokens' => 8,
                    'messages' => [
                        ['role' => 'user', 'content' => 'Balas satu kata: ok'],
                    ],
                ]);
            $ms = (int) round((hrtime(true) - $t0) / 1_000_000);

            if ($res->failed()) {
                $err = (string) ($res->json('error.message') ?? 'HTTP '.$res->status());
                $this->recordAiUsage('openai', $model, 'token.check', 'failed', 0, 0, 0, 0, $ms, $res->status(), $err, $userId);
                $result = [
                    'ok' => false,
                    'provider' => 'openai',
                    'model' => $model,
                    'model_display_name' => $model,
                    'input_token_limit' => null,
                    'output_token_limit' => null,
                    'http_status' => $res->status(),
                    'latency_ms' => $ms,
                    'checked_at' => now()->toIso8601String(),
                    'message' => 'OpenAI API menolak permintaan (HTTP '.$res->status().'): '.mb_substr($err, 0, 220),
                ];
                Cache::put(self::AI_CHECK_CACHE_KEY, $result, now()->addDays(7));

                return $result;
            }

            $json = (array) $res->json();
            $tokens = $this->extractOpenAiTokens($json);
            $this->recordAiUsage(
                'openai',
                $model,
                'token.check',
                'success',
                $tokens['prompt'],
                $tokens['output'],
                $tokens['thought'],
                $tokens['total'],
                $ms,
                $res->status(),
                null,
                $userId,
            );

            $result = [
                'ok' => true,
                'provider' => 'openai',
                'model' => $model,
                'model_display_name' => $model,
                'input_token_limit' => null,
                'output_token_limit' => null,
                'http_status' => $res->status(),
                'latency_ms' => $ms,
                'last_test_tokens' => $tokens['total'],
                'checked_at' => now()->toIso8601String(),
                'message' => "Terhubung ke OpenAI {$model} ({$ms} ms · uji memakai {$tokens['total']} token riil).",
            ];
            Cache::put(self::AI_CHECK_CACHE_KEY, $result, now()->addDays(7));

            return $result;
        } catch (Throwable $e) {
            $ms = (int) round((hrtime(true) - $t0) / 1_000_000);
            $this->recordAiUsage('openai', $model, 'token.check', 'failed', 0, 0, 0, 0, $ms, null, $e->getMessage(), $userId);

            $result = [
                'ok' => false,
                'provider' => 'openai',
                'model' => $model,
                'model_display_name' => $model,
                'input_token_limit' => null,
                'output_token_limit' => null,
                'http_status' => null,
                'latency_ms' => $ms,
                'checked_at' => now()->toIso8601String(),
                'message' => 'Gagal menghubungi OpenAI API: '.mb_substr($e->getMessage(), 0, 220),
            ];
            Cache::put(self::AI_CHECK_CACHE_KEY, $result, now()->addDays(7));

            return $result;
        }
    }
}
