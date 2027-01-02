<?php

namespace App\Services;

use App\Enums\RfmSegment;
use App\Models\CrmCustomer;
use App\Models\MasterSku;
use App\Services\Assistant\JunsoMarketingBrain;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Mesin AI CRM untuk merangkum profil pelanggan lintas kanal, rekomendasi produk
 * skincare Junso berikutnya (next-best-offer), serta draf pesan follow-up WhatsApp.
 * Mendukung mode 'local' (heuristik tanpa API key), 'gemini', dan 'openai'.
 */
class AiInsightService
{
    public function __construct(
        private readonly CrmSettingsService $settings,
        private readonly TokenMonitorService $tokens,
    ) {}

    /**
     * @return array{
     *   provider: string,
     *   model: string,
     *   summary: string,
     *   next_best_action: string,
     *   product_recommendations: list<string>,
     *   whatsapp_script: string
     * }
     */
    public function generateCustomerInsight(CrmCustomer $customer, bool $includeFinancials = true): array
    {
        $customer->loadMissing(['orders.items']);

        $provider = (string) $this->settings->get('ai_provider');
        $apiKey = (string) $this->settings->get('ai_api_key');
        $model = (string) $this->settings->get('ai_model') ?: 'gemini-2.5-flash-lite';

        $context = $this->buildCustomerContext($customer, $includeFinancials);
        $result = null;

        if ($provider === 'gemini' && $apiKey !== '') {
            $result = $this->callGeminiJson($apiKey, $model, $context);
        } elseif ($provider === 'openai' && $apiKey !== '') {
            $result = $this->callOpenAiJson($apiKey, $model, $context);
        }

        if ($result === null) {
            $result = $this->localCustomerInsight($customer, $includeFinancials);
            $usedProvider = 'local';
            $usedModel = 'junso-crm-heuristic-v1';
        } else {
            $usedProvider = $provider;
            $usedModel = $model;
        }

        $customer->update([
            'ai_notes' => $result['summary']."\n\nAksi Disarankan: ".$result['next_best_action'],
        ]);

        return [
            'provider' => $usedProvider,
            'model' => $usedModel,
            'summary' => $result['summary'],
            'next_best_action' => $result['next_best_action'],
            'product_recommendations' => $result['product_recommendations'],
            'whatsapp_script' => $result['whatsapp_script'],
        ];
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @return array{provider: string, headline: string, highlights: list<string>, action_items: list<string>}
     */
    public function generateExecutiveSummary(array $metrics, bool $fresh = false, bool $allowLive = true): array
    {
        // Kunci cache distabilkan per slot 30 menit + provider/model agar 1 pesanan baru
        // tidak memicu pemanggilan Gemini berulang kali. Saat membuka GET /owner ($allowLive=false),
        // jangan pernah memblokir render halaman 10-20 detik menunggu API Gemini eksternal.
        $bucket = (int) floor(now()->timestamp / 1800);
        $key = 'ai:exec_summary:'.md5((string) json_encode([
            $bucket,
            $this->settings->get('ai_provider'),
            $this->settings->get('ai_model'),
            $metrics['top_channel'] ?? '',
            (int) ($metrics['total_orders'] ?? 0) > 0 ? 1 : 0,
        ]));
        if (! $fresh && is_array($cached = Cache::get($key))) {
            return $cached;
        }

        if (! $allowLive) {
            return $this->localExecutiveSummary($metrics);
        }

        $result = $this->buildExecutiveSummary($metrics);
        Cache::put($key, $result, now()->addMinutes($result['provider'] === 'local' ? 10 : 60));

        return $result;
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @return array{provider: string, headline: string, highlights: list<string>, action_items: list<string>}
     */
    private function buildExecutiveSummary(array $metrics): array
    {
        $provider = (string) $this->settings->get('ai_provider');
        $apiKey = (string) $this->settings->get('ai_api_key');
        $model = (string) $this->settings->get('ai_model') ?: 'gemini-2.5-flash-lite';

        if ($provider === 'gemini' && $apiKey !== '' && ! ($this->tokens->budgetStatus()['exceeded'] ?? false)) {
            $core = JunsoMarketingBrain::platformCore('dashboard', true);
            $prompt = $core."\n\nSusun ringkasan eksekutif bisnis skincare pria JUNSO berdasarkan metrik JSON di bawah ini. Balas JSON murni dengan kunci headline (string 1 kalimat keputusan utama), highlights (array 3 string bukti kunci), action_items (array 3 string prioritas tindakan lengkap PIC peran dan tenggat).\n\n".json_encode($metrics, JSON_UNESCAPED_UNICODE);
            $raw = $this->callGeminiRaw($apiKey, $model, $prompt, 'dashboard.summary');
            if ($raw !== null && is_string($raw['headline'] ?? null)) {
                return [
                    'provider' => 'gemini',
                    'headline' => $raw['headline'],
                    'highlights' => array_values(array_map('strval', (array) ($raw['highlights'] ?? []))),
                    'action_items' => array_values(array_map('strval', (array) ($raw['action_items'] ?? []))),
                ];
            }
        }

        return $this->localExecutiveSummary($metrics);
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @return array{provider: string, headline: string, highlights: list<string>, action_items: list<string>}
     */
    private function localExecutiveSummary(array $metrics): array
    {
        $readyToShip = (int) ($metrics['ready_to_ship'] ?? 0);
        $lowStock = (int) ($metrics['low_stock_count'] ?? 0);
        $atRisk = (int) ($metrics['at_risk_count'] ?? 0);
        $netPayout = number_format((int) ($metrics['net_payout_total'] ?? 0), 0, ',', '.');
        $topChannel = (string) ($metrics['top_channel'] ?? 'Website junso.id');

        $highlights = [
            "Total net payout tercatat Rp {$netPayout} dengan kanal terkuat saat ini di {$topChannel}.",
            $readyToShip > 0
                ? "Terdapat {$readyToShip} pesanan berstatus Perlu Dikirim yang menunggu proses pickup/resi."
                : 'Seluruh pesanan masuk sudah diproses dan tidak ada antrean Perlu Dikirim.',
            $lowStock > 0
                ? "{$lowStock} SKU berada di ambang atau di bawah safety buffer dan berisiko kehabisan stok lintas marketplace."
                : 'Seluruh stok SKU master berada pada level aman di atas safety buffer.',
        ];

        $actions = [
            $lowStock > 0
                ? 'Lakukan restock SKU dengan buffer rendah lalu jalankan Push Stok ke seluruh kanal.'
                : 'Pertahankan auto-sync stok aktif untuk mencegah overselling saat jam promo.',
            $atRisk > 0
                ? "Follow-up {$atRisk} pelanggan segmen At Risk menggunakan skrip win-back di tab Pelanggan CRM."
                : 'Fokuskan upsell bundling rutin harian ke segmen Potential Loyalist dan New Customer.',
            'Pastikan webhook junso.id dan kredensial API Shopee/TikTok selalu terpantau di menu Kanal.',
        ];

        return [
            'provider' => 'local',
            'headline' => "Ringkasan Operasional Omnichannel: Rp {$netPayout} Net Payout",
            'highlights' => $highlights,
            'action_items' => $actions,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildCustomerContext(CrmCustomer $customer, bool $includeFinancials = true): array
    {
        $purchasedSkus = [];
        foreach ($customer->orders as $order) {
            foreach ($order->items as $item) {
                $purchasedSkus[] = $item->sku.' ('.$item->product_name.') x'.$item->qty;
            }
        }

        $context = [
            'name' => $customer->name,
            'rfm_segment' => $customer->rfm_segment->label(),
            'orders_count' => $customer->orders_count,
            'days_since_last_order' => $customer->last_order_at?->diffInDays(now()),
            'skin_type' => $customer->skin_type,
            'goals' => $customer->goals ?? [],
            'interest' => $customer->interest,
            'membership_status' => $customer->membership_status,
            'points_balance' => $customer->points_balance,
            'purchased_items' => array_slice(array_values(array_unique($purchasedSkus)), 0, 10),
            'catalog_skus' => MasterSku::query()->where('is_active', true)->pluck('name', 'sku')->all(),
        ];

        if ($includeFinancials) {
            $context['total_spent_idr'] = $customer->total_spent;
        }

        return $context;
    }

    /**
     * @return array{summary: string, next_best_action: string, product_recommendations: list<string>, whatsapp_script: string}
     */
    private function localCustomerInsight(CrmCustomer $customer, bool $includeFinancials = true): array
    {
        $purchasedSkus = $customer->orders->flatMap(fn ($o) => $o->items->pluck('sku'))->unique()->all();
        $daysSince = $customer->last_order_at?->diffInDays(now());
        $skin = strtolower((string) $customer->skin_type);
        $goals = array_map('strtolower', (array) ($customer->goals ?? []));

        $recs = [];
        if (str_contains($skin, 'oil') || str_contains($skin, 'minyak') || in_array('jerawat', $goals, true) || in_array('acne', $goals, true)) {
            $recs[] = 'Acne Calming Toner Serum (JUNSOTS)';
            $recs[] = 'Acne Spot Treatment (JUNSOAS)';
        }
        if (! in_array('JUNSOSS', $purchasedSkus, true)) {
            $recs[] = 'Sun Shield Spray SPF (JUNSOSS)';
        }
        if (! in_array('JUNSOFW', $purchasedSkus, true)) {
            $recs[] = 'Daily Face Cleanser (JUNSOFW)';
        }
        if (! in_array('JUNSOHC', $purchasedSkus, true) && count($recs) < 3) {
            $recs[] = 'Styling Hair Cream (JUNSOHC)';
        }
        $recs = array_values(array_slice(array_unique($recs), 0, 3));
        $primaryRec = $recs[0] ?? 'Daily Face Cleanser (JUNSOFW)';

        $skinLabel = $customer->skin_type ? "Tipe kulit: {$customer->skin_type}." : 'Belum memiliki data profil kulit Skin Club.';
        $spentNote = $includeFinancials
            ? ' (total Rp '.number_format($customer->total_spent, 0, ',', '.').')'
            : '';

        $summary = "{$customer->name} berada di segmen {$customer->rfm_segment->label()} dengan {$customer->orders_count} pesanan{$spentNote}. {$skinLabel}";

        $nextAction = match ($customer->rfm_segment) {
            RfmSegment::Champions, RfmSegment::LoyalVip => 'Berikan akses prioritas restock / bundling VIP dan tawarkan penukaran '.$customer->points_balance.' poin.',
            RfmSegment::PotentialLoyalist => 'Tawarkan paket rutin lengkap (Cleanser + Sunscreen + Serum) agar naik menjadi Loyal VIP atau ajak gabung Junso Skin Club.',
            RfmSegment::AtRisk, RfmSegment::Hibernating => 'Kirim pengingat habis pakai + voucher win-back untuk pembelian ulang '.$primaryRec.'.',
            RfmSegment::NewCustomer => 'Lakukan follow-up pemakaian hari ke-7 dan edukasi cara pakai agar melakukan repeat order.',
        };

        $greetingTime = $daysSince !== null && $daysSince > 35
            ? "Sudah sekitar {$daysSince} hari sejak pesanan terakhir Kak {$customer->name} di Junso — produk hariannya kemungkinan mulai habis nih."
            : "Terima kasih sudah mempercayakan perawatan harian Kak {$customer->name} bersama Junso.";

        $whatsappScript = "Halo Kak {$customer->name}, salam dari Junso Skin Care!\n\n{$greetingTime}\n\nBerdasarkan riwayat belanja dan kebutuhan kulit kakak, kami merekomendasikan *{$primaryRec}* untuk melengkapi rutinitas harian. Kunjungi https://junso.id atau balas chat ini kalau ingin kami bantu siapkan ordernya ya, Kak!";

        return [
            'summary' => $summary,
            'next_best_action' => $nextAction,
            'product_recommendations' => $recs,
            'whatsapp_script' => $whatsappScript,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{summary: string, next_best_action: string, product_recommendations: list<string>, whatsapp_script: string}|null
     */
    private function callGeminiJson(string $apiKey, string $model, array $context): ?array
    {
        $core = JunsoMarketingBrain::platformCore('customer_crm', isset($context['total_spent_idr']));
        $prompt = $core."\n\nAnalisis data pelanggan berikut dan balas HANYA JSON valid dengan keys: summary (string, maksimal 2 kalimat natural), next_best_action (string), product_recommendations (array 2-3 nama produk JUNSO + SKU dari katalog nyata), whatsapp_script (string pesan WhatsApp sopan dan manusiawi dalam Bahasa Indonesia).\n\nData pelanggan:\n".json_encode($context, JSON_UNESCAPED_UNICODE);
        $decoded = $this->callGeminiRaw($apiKey, $model, $prompt, 'customer.insight');

        if ($decoded === null || ! is_string($decoded['summary'] ?? null) || ! is_string($decoded['whatsapp_script'] ?? null)) {
            return null;
        }

        return [
            'summary' => (string) $decoded['summary'],
            'next_best_action' => (string) ($decoded['next_best_action'] ?? ''),
            'product_recommendations' => array_values(array_map('strval', (array) ($decoded['product_recommendations'] ?? []))),
            'whatsapp_script' => (string) $decoded['whatsapp_script'],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    /**
     * Perintah JSON bebas untuk agen kerja tim. Null bila Gemini belum diatur atau gagal,
     * supaya pemanggil memakai hasil cadangan tanpa AI.
     *
     * @return array<string, mixed>|null
     */
    public function promptJson(string $prompt, string $feature): ?array
    {
        $provider = strtolower(trim((string) $this->settings->get('ai_provider')));
        $apiKey = trim((string) $this->settings->get('ai_api_key'));
        if ($apiKey === '' || ($this->tokens->budgetStatus()['exceeded'] ?? false)) {
            return null;
        }

        if ($provider === 'gemini') {
            return $this->callGeminiRaw($apiKey, (string) $this->settings->get('ai_model') ?: 'gemini-2.5-flash-lite', $prompt, $feature);
        }

        if ($provider === 'openai') {
            $model = (string) $this->settings->get('ai_model') ?: 'gpt-4o-mini';
            $t0 = hrtime(true);
            try {
                $res = Http::timeout(25)->withToken($apiKey)->acceptJson()->post('https://api.openai.com/v1/chat/completions', [
                    'model' => $model,
                    'response_format' => ['type' => 'json_object'],
                    'messages' => [
                        ['role' => 'system', 'content' => 'Balas HANYA dengan satu objek JSON valid.'],
                        ['role' => 'user', 'content' => $prompt],
                    ],
                ]);
                $ms = (int) round((hrtime(true) - $t0) / 1_000_000);
                if ($res->failed()) {
                    $this->tokens->recordAiUsage('openai', $model, $feature, 'failed', 0, 0, 0, 0, $ms, $res->status(), (string) ($res->json('error.message') ?? 'HTTP '.$res->status()));

                    return null;
                }
                $usage = $this->tokens->extractOpenAiTokens((array) $res->json());
                $this->tokens->recordAiUsage('openai', $model, $feature, 'success', $usage['prompt'], $usage['output'], 0, $usage['total'], $ms, $res->status());
                $decoded = json_decode(trim((string) $res->json('choices.0.message.content', '')), true);

                return is_array($decoded) ? $decoded : null;
            } catch (Throwable $e) {
                $ms = (int) round((hrtime(true) - $t0) / 1_000_000);
                $this->tokens->recordAiUsage('openai', $model, $feature, 'failed', 0, 0, 0, 0, $ms, null, $e->getMessage());

                return null;
            }
        }

        return null;
    }

    private function callGeminiRaw(string $apiKey, string $model, string $prompt, string $feature = 'customer.insight'): ?array
    {
        $genConfig = ['responseMimeType' => 'application/json'];
        $modelLower = strtolower($model);
        if (str_contains($modelLower, '2.5')) {
            $genConfig['thinkingConfig'] = ['thinkingBudget' => 0];
        } elseif (preg_match('/gemini-(3(\.\d+)?|4|flash-latest|flash-lite-latest|pro-latest)/', $modelLower) === 1) {
            $genConfig['thinkingConfig'] = ['thinkingLevel' => 'minimal'];
        }

        $t0 = hrtime(true);
        try {
            $url = 'https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($model).':generateContent';
            $res = Http::timeout(20)
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->acceptJson()
                ->post($url, [
                    'contents' => [['parts' => [['text' => $prompt]]]],
                    'generationConfig' => $genConfig,
                ]);
            $ms = (int) round((hrtime(true) - $t0) / 1_000_000);

            if ($res->failed()) {
                $err = (string) ($res->json('error.message') ?? 'HTTP '.$res->status());
                $this->tokens->recordAiUsage('gemini', $model, $feature, 'failed', 0, 0, 0, 0, $ms, $res->status(), $err);

                return null;
            }

            $json = (array) $res->json();
            $usage = $this->tokens->extractGeminiTokens($json);
            $this->tokens->recordAiUsage(
                'gemini',
                $model,
                $feature,
                'success',
                $usage['prompt'],
                $usage['output'],
                $usage['thought'],
                $usage['total'],
                $ms,
                $res->status(),
            );

            $text = collect($res->json('candidates.0.content.parts') ?? [])
                ->filter(fn ($p): bool => isset($p['text']) && empty($p['thought']))
                ->pluck('text')
                ->implode('');
            $decoded = json_decode(trim($text), true);

            return is_array($decoded) ? $decoded : null;
        } catch (Throwable $e) {
            $ms = (int) round((hrtime(true) - $t0) / 1_000_000);
            $this->tokens->recordAiUsage('gemini', $model, $feature, 'failed', 0, 0, 0, 0, $ms, null, $e->getMessage());

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{summary: string, next_best_action: string, product_recommendations: list<string>, whatsapp_script: string}|null
     */
    private function callOpenAiJson(string $apiKey, string $model, array $context): ?array
    {
        $t0 = hrtime(true);
        try {
            $res = Http::timeout(20)
                ->withToken($apiKey)
                ->post('https://api.openai.com/v1/chat/completions', [
                    'model' => $model,
                    'response_format' => ['type' => 'json_object'],
                    'messages' => [
                        ['role' => 'system', 'content' => 'Kamu adalah CRM Strategist Junso Skincare. Balas JSON dengan kunci: summary, next_best_action, product_recommendations (array), whatsapp_script.'],
                        ['role' => 'user', 'content' => json_encode($context, JSON_UNESCAPED_UNICODE) ?: '{}'],
                    ],
                ]);
            $ms = (int) round((hrtime(true) - $t0) / 1_000_000);

            if ($res->failed()) {
                $err = (string) ($res->json('error.message') ?? 'HTTP '.$res->status());
                $this->tokens->recordAiUsage('openai', $model, 'customer.insight', 'failed', 0, 0, 0, 0, $ms, $res->status(), $err);

                return null;
            }

            $json = (array) $res->json();
            $usage = $this->tokens->extractOpenAiTokens($json);
            $this->tokens->recordAiUsage(
                'openai',
                $model,
                'customer.insight',
                'success',
                $usage['prompt'],
                $usage['output'],
                $usage['thought'],
                $usage['total'],
                $ms,
                $res->status(),
            );

            $text = (string) ($res->json('choices.0.message.content') ?? '');
            $decoded = json_decode($text, true);

            if (! is_array($decoded) || ! is_string($decoded['summary'] ?? null)) {
                return null;
            }

            return [
                'summary' => (string) $decoded['summary'],
                'next_best_action' => (string) ($decoded['next_best_action'] ?? ''),
                'product_recommendations' => array_values(array_map('strval', (array) ($decoded['product_recommendations'] ?? []))),
                'whatsapp_script' => (string) ($decoded['whatsapp_script'] ?? ''),
            ];
        } catch (Throwable $e) {
            $ms = (int) round((hrtime(true) - $t0) / 1_000_000);
            $this->tokens->recordAiUsage('openai', $model, 'customer.insight', 'failed', 0, 0, 0, 0, $ms, null, $e->getMessage());

            return null;
        }
    }
}
