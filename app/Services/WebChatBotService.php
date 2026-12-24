<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Enums\UserRole;
use App\Models\AiProductFact;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\ChannelPromotion;
use App\Models\CrmCustomer;
use App\Models\MasterSku;
use App\Models\User;
use App\Models\WebChatMessage;
use App\Models\WebChatSession;
use App\Services\Push\WebPushService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Mesin Bot Chat & Live Handover untuk Website Store junso.id yang terhubung
 * langsung dengan Dashboard CRM:
 * - Menjawab pertanyaan produk, harga, promo, stok riil, cara pakai, & info toko
 * - Otomatis mendeteksi pertanyaan di luar konteks / komplain / permintaan CS
 *   lalu menawarkan atau mengalihkan langsung ke Admin di Dashboard CRM.
 */
class WebChatBotService
{
    private const DEFAULT_GEMINI_MODEL = 'gemini-3.5-flash-lite';

    private const DEFAULT_OPENAI_MODEL = 'gpt-4o-mini';

    /** Kata kunci yang langsung membutuhkan bantuan Admin CRM (di luar konteks Bot). */
    private const ESCALATION_KEYWORDS = [
        'hubungi admin',
        'bicara dengan admin',
        'chat admin',
        'chat cs',
        'customer service',
        'hubungi cs',
        'orang asli',
        'manusia',
        'komplain',
        'keluhan',
        'retur',
        'refund',
        'pengembalian dana',
        'uang kembali',
        'barang rusak',
        'pecah',
        'bocor',
        'salah kirim',
        'kurang barang',
        'paket hilang',
        'pembayaran gagal',
        'saldo terpotong',
        'transfer ganda',
        'reseller',
        'grosir',
        'distributor',
        'maklon',
        'kerja sama',
        'kerjasama',
        'endorse',
        'batal pesanan',
        'batalkan pesanan',
        'ubah alamat',
    ];

    public function __construct(
        private readonly CrmSettingsService $settings,
        private readonly ActivityService $activity,
        private readonly WebPushService $webPush,
    ) {}

    /**
     * Mulai sesi baru atau lanjutkan sesi yang sudah ada dari website junso.id.
     *
     * @param  array<string, mixed>  $input
     */
    public function startOrResumeSession(array $input): WebChatSession
    {
        $token = trim((string) ($input['session_token'] ?? ''));
        $session = $token !== ''
            ? WebChatSession::query()->where('session_token', $token)->first()
            : null;

        $visitorName = $this->cleanText($input['visitor_name'] ?? null, 120);
        $visitorPhone = $this->cleanText($input['visitor_phone'] ?? null, 40);
        $visitorEmail = $this->cleanText($input['visitor_email'] ?? null, 160);
        $pageUrl = $this->cleanText($input['page_url'] ?? null, 500);
        $junsoUserId = isset($input['junso_user_id']) && is_numeric($input['junso_user_id'])
            ? (int) $input['junso_user_id']
            : null;

        if ($session === null) {
            $newToken = $token !== '' && strlen($token) >= 24 && strlen($token) <= 64 && preg_match('/^[a-zA-Z0-9_-]+$/', $token)
                ? $token
                : Str::random(48);

            $customerId = $this->matchCustomerId($visitorEmail, $visitorPhone, $junsoUserId);

            $session = WebChatSession::query()->create([
                'session_token' => $newToken,
                'visitor_name' => $visitorName,
                'visitor_phone' => $visitorPhone,
                'visitor_email' => $visitorEmail,
                'junso_user_id' => $junsoUserId,
                'crm_customer_id' => $customerId,
                'mode' => WebChatSession::MODE_BOT,
                'needs_admin' => false,
                'page_url' => $pageUrl,
                'last_message_at' => now(),
            ]);

            $greeting = 'Halo! Saya Asisten JUNSO. Silakan tanyakan produk skincare/grooming JUNSO, harga, promo hari ini, atau cara pakai. Jika butuh bantuan lebih lanjut, Anda bisa langsung klik Hubungi Admin.';
            $session->messages()->create([
                'sender_type' => WebChatMessage::SENDER_BOT,
                'sender_name' => 'Asisten JUNSO',
                'body' => $greeting,
                'meta' => ['welcome' => true],
            ]);
            $session->update([
                'last_message_preview' => mb_substr($greeting, 0, 200),
                'last_message_at' => now(),
            ]);

            return $session->fresh(['messages', 'customer', 'assignedUser']);
        }

        $updates = [];
        if ($visitorName !== null && $session->visitor_name === null) {
            $updates['visitor_name'] = $visitorName;
        }
        if ($visitorPhone !== null && $session->visitor_phone === null) {
            $updates['visitor_phone'] = $visitorPhone;
        }
        if ($visitorEmail !== null && $session->visitor_email === null) {
            $updates['visitor_email'] = $visitorEmail;
        }
        if ($junsoUserId !== null && $session->junso_user_id === null) {
            $updates['junso_user_id'] = $junsoUserId;
        }
        if ($pageUrl !== null) {
            $updates['page_url'] = $pageUrl;
        }
        if ($session->crm_customer_id === null) {
            $matched = $this->matchCustomerId(
                $updates['visitor_email'] ?? $session->visitor_email,
                $updates['visitor_phone'] ?? $session->visitor_phone,
                $updates['junso_user_id'] ?? $session->junso_user_id,
            );
            if ($matched !== null) {
                $updates['crm_customer_id'] = $matched;
            }
        }
        if ($updates !== []) {
            $session->update($updates);
        }

        return $session->fresh(['messages', 'customer', 'assignedUser']);
    }

    /**
     * Proses pesan masuk dari pengunjung website junso.id.
     *
     * @return array{
     *   session: array<string, mixed>,
     *   visitor_message: array<string, mixed>,
     *   bot_message: array<string, mixed>|null
     * }
     */
    public function handleVisitorMessage(WebChatSession $session, string $body, ?string $pageUrl = null): array
    {
        $cleanBody = trim($body);
        if ($pageUrl !== null && trim($pageUrl) !== '') {
            $session->page_url = mb_substr(trim($pageUrl), 0, 500);
        }

        if ($session->mode === WebChatSession::MODE_CLOSED) {
            $session->mode = WebChatSession::MODE_BOT;
            $session->needs_admin = false;
        }

        $visitorMsg = $session->messages()->create([
            'sender_type' => WebChatMessage::SENDER_VISITOR,
            'sender_name' => $session->displayVisitorName(),
            'body' => $cleanBody,
        ]);

        $session->last_message_preview = mb_substr($cleanBody, 0, 200);
        $session->last_message_at = now();

        // Jika sesi sedang ditangani Admin CRM, bot tidak menyela!
        if ($session->mode === WebChatSession::MODE_ADMIN) {
            $wasZeroUnread = $session->unread_for_admin === 0;
            $session->unread_for_admin = min(999, $session->unread_for_admin + 1);
            $session->needs_admin = true;
            $session->save();

            if ($wasZeroUnread) {
                $this->notifyCrmTeam(
                    $session,
                    "Pesan baru dari {$session->displayVisitorName()} di website junso.id: \"".mb_substr($cleanBody, 0, 120).'"',
                );
            }

            return [
                'session' => $this->serializeSession($session->fresh(['customer', 'assignedUser'])),
                'visitor_message' => $this->serializeMessage($visitorMsg),
                'bot_message' => null,
            ];
        }

        $session->save();

        // Mode Bot: hasilkan balasan berbasis katalog produk riil + deteksi luar konteks.
        $aiResult = $this->generateBotReply($session, $cleanBody);

        $botMsg = $session->messages()->create([
            'sender_type' => WebChatMessage::SENDER_BOT,
            'sender_name' => 'Asisten JUNSO',
            'body' => $aiResult['reply'],
            'meta' => [
                'in_scope' => $aiResult['in_scope'],
                'suggest_admin' => $aiResult['suggest_admin'],
                'handoff_reason' => $aiResult['handoff_reason'],
                'products' => $aiResult['products'],
                'engine' => $aiResult['engine'],
            ],
        ]);

        $session->update([
            'last_message_preview' => mb_substr($aiResult['reply'], 0, 200),
            'last_message_at' => now(),
        ]);

        return [
            'session' => $this->serializeSession($session->fresh(['customer', 'assignedUser'])),
            'visitor_message' => $this->serializeMessage($visitorMsg),
            'bot_message' => $this->serializeMessage($botMsg),
        ];
    }

    /**
     * Alihkan sesi chat dari Bot ke Admin di Dashboard CRM.
     *
     * @return array{session: array<string, mixed>, system_message: array<string, mixed>}
     */
    public function handoffToAdmin(
        WebChatSession $session,
        ?string $name = null,
        ?string $phone = null,
        ?string $email = null,
        ?string $reason = null,
    ): array {
        $cleanName = $this->cleanText($name, 120);
        $cleanPhone = $this->cleanText($phone, 40);
        $cleanEmail = $this->cleanText($email, 160);
        $cleanReason = $this->cleanText($reason, 255);

        $updates = [
            'mode' => WebChatSession::MODE_ADMIN,
            'needs_admin' => true,
            'unread_for_admin' => max(1, $session->unread_for_admin + 1),
            'last_message_at' => now(),
        ];

        if ($cleanName !== null) {
            $updates['visitor_name'] = $cleanName;
        }
        if ($cleanPhone !== null) {
            $updates['visitor_phone'] = $cleanPhone;
        }
        if ($cleanEmail !== null) {
            $updates['visitor_email'] = $cleanEmail;
        }
        if ($cleanReason !== null) {
            $updates['handoff_reason'] = $cleanReason;
        }
        if ($session->crm_customer_id === null) {
            $matched = $this->matchCustomerId(
                $cleanEmail ?? $session->visitor_email,
                $cleanPhone ?? $session->visitor_phone,
                $session->junso_user_id,
            );
            if ($matched !== null) {
                $updates['crm_customer_id'] = $matched;
            }
        }

        $session->update($updates);
        $session->refresh();

        $sysBody = 'Chat Anda sudah terhubung ke Admin JUNSO di Dashboard CRM. Mohon tunggu sebentar, tim kami akan segera membalas langsung di sini.';
        $sysMsg = $session->messages()->create([
            'sender_type' => WebChatMessage::SENDER_SYSTEM,
            'sender_name' => 'Sistem JUNSO',
            'body' => $sysBody,
            'meta' => ['handoff' => true, 'reason' => $cleanReason],
        ]);

        $session->update([
            'last_message_preview' => mb_substr($cleanReason ?: 'Meminta bantuan Admin JUNSO', 0, 200),
            'last_message_at' => now(),
        ]);

        $who = $session->displayVisitorName();
        $contact = $session->visitor_phone ? " ({$session->visitor_phone})" : '';
        $reasonSuffix = $cleanReason ? " — {$cleanReason}" : '';
        $this->notifyCrmTeam(
            $session,
            "Chat Website: {$who}{$contact} meminta bantuan Admin{$reasonSuffix}.",
        );

        return [
            'session' => $this->serializeSession($session->fresh(['customer', 'assignedUser'])),
            'system_message' => $this->serializeMessage($sysMsg),
        ];
    }

    /**
     * Balasan langsung dari Admin / Owner / Karyawan di Dashboard CRM ke pembeli junso.id.
     */
    public function sendAdminReply(WebChatSession $session, User $admin, string $body): WebChatMessage
    {
        $cleanBody = trim($body);
        $msg = $session->messages()->create([
            'sender_type' => WebChatMessage::SENDER_ADMIN,
            'sender_user_id' => $admin->id,
            'sender_name' => $admin->name,
            'body' => $cleanBody,
        ]);

        $session->update([
            'mode' => WebChatSession::MODE_ADMIN,
            'needs_admin' => false,
            'assigned_user_id' => $admin->id,
            'unread_for_admin' => 0,
            'last_message_preview' => mb_substr($cleanBody, 0, 200),
            'last_message_at' => now(),
        ]);

        return $msg;
    }

    public function resumeBot(WebChatSession $session, User $actor): WebChatSession
    {
        $session->update([
            'mode' => WebChatSession::MODE_BOT,
            'needs_admin' => false,
            'unread_for_admin' => 0,
            'last_message_at' => now(),
        ]);

        $session->messages()->create([
            'sender_type' => WebChatMessage::SENDER_SYSTEM,
            'sender_user_id' => $actor->id,
            'sender_name' => 'Sistem JUNSO',
            'body' => 'Sesi kembali dibantu oleh Asisten Bot JUNSO. Anda tetap dapat menekan Hubungi Admin kapan saja.',
        ]);

        return $session->fresh(['messages', 'customer', 'assignedUser']);
    }

    public function closeSession(WebChatSession $session, User $actor): WebChatSession
    {
        $session->update([
            'mode' => WebChatSession::MODE_CLOSED,
            'needs_admin' => false,
            'unread_for_admin' => 0,
            'last_message_at' => now(),
        ]);

        $session->messages()->create([
            'sender_type' => WebChatMessage::SENDER_SYSTEM,
            'sender_user_id' => $actor->id,
            'sender_name' => 'Sistem JUNSO',
            'body' => 'Percakapan ini ditandai selesai oleh Admin JUNSO. Kirim pesan kapan saja untuk memulai pertanyaan baru.',
        ]);

        return $session->fresh(['messages', 'customer', 'assignedUser']);
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeSession(WebChatSession $session): array
    {
        $session->loadMissing(['customer:id,name,phone,email,rfm_segment,orders_count,membership_status', 'assignedUser:id,name']);

        return [
            'id' => $session->id,
            'session_token' => $session->session_token,
            'visitor_name' => $session->displayVisitorName(),
            'raw_visitor_name' => $session->visitor_name,
            'visitor_phone' => $session->visitor_phone,
            'visitor_email' => $session->visitor_email,
            'mode' => $session->mode,
            'needs_admin' => (bool) $session->needs_admin,
            'handoff_reason' => $session->handoff_reason,
            'page_url' => $session->page_url,
            'assigned_user_name' => $session->assignedUser?->name,
            'unread_for_admin' => (int) $session->unread_for_admin,
            'last_message_preview' => $session->last_message_preview,
            'last_message_at' => $session->last_message_at?->toIso8601String(),
            'created_at' => $session->created_at?->toIso8601String(),
            'customer' => $session->customer ? [
                'id' => $session->customer->id,
                'name' => $session->customer->name,
                'phone' => $session->customer->phone,
                'email' => $session->customer->email,
                'rfm_segment' => $session->customer->rfm_segment,
                'orders_count' => (int) $session->customer->orders_count,
                'membership_status' => $session->customer->membership_status,
            ] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeMessage(WebChatMessage $msg): array
    {
        return [
            'id' => $msg->id,
            'sender_type' => $msg->sender_type,
            'sender_name' => $msg->sender_name ?: match ($msg->sender_type) {
                WebChatMessage::SENDER_BOT => 'Asisten JUNSO',
                WebChatMessage::SENDER_ADMIN => 'Admin JUNSO',
                WebChatMessage::SENDER_SYSTEM => 'Sistem',
                default => 'Pengunjung',
            },
            'body' => $msg->body,
            'meta' => is_array($msg->meta) ? $msg->meta : [],
            'created_at' => $msg->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{
     *   reply: string,
     *   in_scope: bool,
     *   suggest_admin: bool,
     *   handoff_reason: string|null,
     *   products: list<array<string, mixed>>,
     *   engine: string
     * }
     */
    private function generateBotReply(WebChatSession $session, string $userMessage): array
    {
        $lower = mb_strtolower($userMessage);

        // 1. Deteksi langsung permintaan Admin / komplain / retur / grosir / luar cakupan Bot.
        foreach (self::ESCALATION_KEYWORDS as $kw) {
            if (str_contains($lower, $kw)) {
                return [
                    'reply' => 'Untuk hal tersebut akan lebih cepat dan tepat jika dibantu langsung oleh tim Admin JUNSO. Silakan klik tombol "Hubungi Admin" di bawah ini agar chat Anda langsung masuk ke tim kami.',
                    'in_scope' => false,
                    'suggest_admin' => true,
                    'handoff_reason' => 'Membutuhkan bantuan Admin ('.$kw.')',
                    'products' => [],
                    'engine' => 'escalation_rule',
                ];
            }
        }

        $catalog = $this->loadLiveCatalog();

        // 2. Coba jawab dengan AI (Gemini / OpenAI) bila terkonfigurasi.
        $provider = strtolower(trim((string) $this->settings->get('ai_provider')));
        $apiKey = trim((string) $this->settings->get('ai_api_key'));
        if (in_array($provider, ['gemini', 'openai'], true) && $apiKey !== '' && ! app()->runningUnitTests()) {
            try {
                $ai = $this->callAiForStorefront($provider, $apiKey, $session, $userMessage, $catalog);
                if ($ai !== null) {
                    return $ai;
                }
            } catch (Throwable) {
                // Fallback mulus ke mesin aturan katalog jika AI timeout atau kuota penuh.
            }
        }

        // 3. Fallback cerdas berbasis katalog riil (berjalan 100% lokal, cepat, tanpa gagal).
        return $this->ruleBasedReply($userMessage, $catalog);
    }

    /**
     * @return array{
     *   products: list<array{sku: string, name: string, category: string|null, price: int, promo_price: int|null, stock: int, in_stock: bool, facts: string}>,
     *   promos: list<array{title: string, type: string, discount_percent: int|null, ends_at: string|null}>
     * }
     */
    public function loadLiveCatalog(): array
    {
        $webChannel = Channel::query()->where('code', ChannelCode::WebJunso->value)->first();
        $listingsBySku = $webChannel !== null
            ? ChannelListing::query()
                ->where('channel_id', $webChannel->id)
                ->get()
                ->keyBy('master_sku_id')
            : collect();

        $factsBySku = Schema::hasTable('ai_product_facts')
            ? AiProductFact::query()->get()->keyBy('master_sku_id')
            : collect();

        $skus = MasterSku::query()
            ->with('bundleItems.component')
            ->where('is_active', true)
            ->where('is_sellable', true)
            ->orderBy('id')
            ->limit(40)
            ->get();

        $products = [];
        foreach ($skus as $sku) {
            /** @var ChannelListing|null $listing */
            $listing = $listingsBySku->get($sku->id);
            /** @var AiProductFact|null $fact */
            $fact = $factsBySku->get($sku->id);
            $effectiveStock = $sku->effectiveStock();
            $available = max(0, $effectiveStock - $sku->safety_buffer);
            $normalPrice = (int) ($listing?->channel_price ?: $sku->price ?: 0);
            $promoPrice = $listing?->promo_price !== null && $listing->promo_price > 0 && $listing->promo_price < $normalPrice
                ? (int) $listing->promo_price
                : null;

            $factParts = [];
            if ($fact !== null) {
                foreach (['summary', 'benefits', 'ingredients', 'how_to_use'] as $field) {
                    $val = $fact->{$field} ?? null;
                    if (is_string($val) && trim($val) !== '') {
                        $factParts[] = trim($val);
                    } elseif (is_array($val) && $val !== []) {
                        $factParts[] = implode(', ', array_map('strval', $val));
                    }
                }
            }

            $products[] = [
                'sku' => $sku->sku,
                'name' => $sku->name,
                'category' => $sku->category_name,
                'price' => $normalPrice,
                'promo_price' => $promoPrice,
                'stock' => $available,
                'in_stock' => $available > 0,
                'facts' => mb_substr(implode(' | ', $factParts), 0, 260),
            ];
        }

        $promos = [];
        if ($webChannel !== null && Schema::hasTable('channel_promotions')) {
            $promos = ChannelPromotion::query()
                ->where('channel_id', $webChannel->id)
                ->whereIn('status', [ChannelPromotion::STATUS_ACTIVE, ChannelPromotion::STATUS_SCHEDULED])
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
                ->latest('id')
                ->limit(5)
                ->get()
                ->map(fn (ChannelPromotion $p): array => [
                    'title' => $p->title,
                    'type' => $p->promo_type,
                    'discount_percent' => $p->discount_percent,
                    'ends_at' => $p->ends_at?->setTimezone('Asia/Jakarta')->format('d M Y H:i').' WIB',
                ])
                ->values()
                ->all();
        }

        // Pusat pengetahuan toko: tanya jawab dan info toko yang ditulis tim di CRM.
        $knowledge = app(KnowledgeService::class)->publicForBots();

        return ['products' => $products, 'promos' => $promos, 'pengetahuan_toko' => $knowledge];
    }

    /**
     * @param  array{products: list<array<string, mixed>>, promos: list<array<string, mixed>>}  $catalog
     * @return array{reply: string, in_scope: bool, suggest_admin: bool, handoff_reason: string|null, products: list<array<string, mixed>>, engine: string}|null
     */
    private function callAiForStorefront(
        string $provider,
        string $apiKey,
        WebChatSession $session,
        string $userMessage,
        array $catalog,
    ): ?array {
        $recent = $session->messages()
            ->latest('id')
            ->limit(6)
            ->get()
            ->reverse()
            ->map(fn (WebChatMessage $m): string => strtoupper($m->sender_type).': '.mb_substr($m->body, 0, 300))
            ->implode("\n");

        $catalogJson = json_encode($catalog, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        $systemPrompt = <<<PROMPT
Anda adalah Asisten Customer Service resmi toko skincare/grooming JUNSO di website junso.id.
Jawab dalam bahasa Indonesia yang ramah, ringkas (maksimal 3-4 kalimat), jelas, dan profesional.

ATURAN KETAT:
1. HANYA jawab pertanyaan seputar produk JUNSO, rekomendasi perawatan kulit/rambut memakai produk JUNSO, harga, promo, stok, cara pakai, pengiriman, pembayaran, atau keanggotaan Skin Club menggunakan data katalog JSON berikut.
2. JANGAN mengarang produk, harga, atau promo yang tidak ada di katalog. Jangan membuat klaim medis berlebihan (seperti "sembuh total dalam 1 hari").
3. Jika stok suatu produk `in_stock: false`, sebutkan bahwa stoknya sedang habis dan sarankan alternatif lain bila ada.
PENGETAHUAN: Bagian pengetahuan_toko berisi info resmi toko seperti jam operasional, pengiriman, retur, dan tanya jawab. Utamakan isi bagian itu bila pertanyaannya cocok.
4. Jika pertanyaan pengunjung DI LUAR KONTEKS (misalnya topik umum di luar JUNSO, komplain, retur, refund, cek masalah pembayaran pribadi, pesanan grosir/reseller, atau data tidak ada di katalog), set `"in_scope": false` dan `"suggest_admin": true`, lalu arahkan dengan sopan untuk menekan tombol "Hubungi Admin" agar langsung dibantu tim Admin JUNSO di Dashboard CRM.

DATA KATALOG & PROMO RIIL JUNSO:
{$catalogJson}

BALAS HANYA DALAM FORMAT JSON VALID (tanpa markdown fence):
{"reply":"string","in_scope":true,"suggest_admin":false,"recommended_skus":["SKU1"],"handoff_reason":null}
PROMPT;

        $userPrompt = "RIWAYAT SINGKAT:\n{$recent}\n\nPESAN BARU PENGUNJUNG:\n{$userMessage}";

        $rawText = $this->requestAiJson($provider, $apiKey, $systemPrompt, $userPrompt);
        if ($rawText === null) {
            return null;
        }

        return $this->parseAiReply($rawText, $catalog, $provider);
    }

    /**
     * Jawab satu pertanyaan tanpa perlu sesi chat website. Dipakai ulang oleh
     * bot grup WhatsApp: gabungan konsultasi skincare dan info produk JUNSO.
     * Selalu berhasil karena ada mesin aturan katalog sebagai cadangan.
     *
     * @param  string  $historyText  Riwayat singkat percakapan (boleh kosong).
     * @return array{reply: string, in_scope: bool, suggest_admin: bool, handoff_reason: string|null, products: list<array<string, mixed>>, engine: string}
     */
    public function answerQuestion(string $userMessage, string $historyText = ''): array
    {
        $lower = mb_strtolower($userMessage);
        foreach (self::ESCALATION_KEYWORDS as $kw) {
            if (str_contains($lower, $kw)) {
                return [
                    'reply' => 'Untuk hal ini tim Admin JUNSO akan bantu langsung ya. Mohon tunggu, Admin kami segera membalas di grup ini.',
                    'in_scope' => false,
                    'suggest_admin' => true,
                    'handoff_reason' => 'Membutuhkan bantuan Admin ('.$kw.')',
                    'products' => [],
                    'engine' => 'escalation_rule',
                ];
            }
        }

        $catalog = $this->loadLiveCatalog();
        $provider = strtolower(trim((string) $this->settings->get('ai_provider')));
        $apiKey = trim((string) $this->settings->get('ai_api_key'));

        if (in_array($provider, ['gemini', 'openai'], true) && $apiKey !== '' && ! app()->runningUnitTests()) {
            try {
                $catalogJson = json_encode($catalog, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
                $systemPrompt = <<<PROMPT
Anda adalah Asisten Konsultasi resmi JUNSO yang menjawab di dalam grup komunitas WhatsApp.
Jawab dalam bahasa Indonesia yang ramah, hangat, ringkas (maksimal 3-4 kalimat), dan tanpa kata kasar.

TUGAS ANDA:
1. Jawab konsultasi perawatan kulit/rambut secara umum dengan saran yang aman, lalu bila relevan arahkan ke produk JUNSO yang cocok dari katalog JSON di bawah.
2. Boleh menjawab pertanyaan harga, promo, stok, cara pakai, pengiriman, dan pembayaran produk JUNSO memakai data katalog.

ATURAN KETAT:
1. JANGAN mengarang produk, harga, atau promo yang tidak ada di katalog. Jangan membuat klaim medis berlebihan seperti "sembuh total dalam 1 hari".
2. Untuk keluhan kulit yang berat atau butuh diagnosis, sarankan dengan sopan untuk konsultasi ke dokter kulit.
3. Jika stok produk `in_stock: false`, sebutkan sedang habis dan sarankan alternatif bila ada.
PENGETAHUAN: Bagian pengetahuan_toko berisi info resmi toko seperti jam operasional, pengiriman, retur, dan tanya jawab. Utamakan isi bagian itu bila pertanyaannya cocok.
4. Jika pertanyaan di luar topik skincare/grooming/produk JUNSO, atau berupa komplain, retur, refund, atau pesanan grosir, set `"in_scope": false` dan `"suggest_admin": true`, lalu sampaikan dengan sopan bahwa Admin JUNSO akan membantu di grup.

DATA KATALOG & PROMO RIIL JUNSO:
{$catalogJson}

BALAS HANYA DALAM FORMAT JSON VALID (tanpa markdown fence):
{"reply":"string","in_scope":true,"suggest_admin":false,"recommended_skus":["SKU1"],"handoff_reason":null}
PROMPT;

                $userPrompt = "RIWAYAT SINGKAT:\n{$historyText}\n\nPESAN BARU ANGGOTA GRUP:\n{$userMessage}";
                $rawText = $this->requestAiJson($provider, $apiKey, $systemPrompt, $userPrompt);
                if ($rawText !== null) {
                    $parsed = $this->parseAiReply($rawText, $catalog, $provider);
                    if ($parsed !== null) {
                        return $parsed;
                    }
                }
            } catch (Throwable) {
                // Jatuh mulus ke mesin aturan katalog bila AI gagal / timeout.
            }
        }

        return $this->ruleBasedReply($userMessage, $catalog);
    }

    /**
     * Panggil AI (Gemini / OpenAI) dan kembalikan teks JSON mentahnya, atau null bila gagal.
     */
    private function requestAiJson(string $provider, string $apiKey, string $systemPrompt, string $userPrompt): ?string
    {
        $rawText = null;

        if ($provider === 'gemini') {
            $model = trim((string) $this->settings->get('ai_model')) ?: self::DEFAULT_GEMINI_MODEL;
            $res = Http::timeout(12)->post(
                "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=".urlencode($apiKey),
                [
                    'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
                    'contents' => [['role' => 'user', 'parts' => [['text' => $userPrompt]]]],
                    'generationConfig' => [
                        'temperature' => 0.3,
                        'maxOutputTokens' => 450,
                        'responseMimeType' => 'application/json',
                    ],
                ],
            );
            if ($res->successful()) {
                $rawText = (string) ($res->json('candidates.0.content.parts.0.text') ?? '');
            }
        } elseif ($provider === 'openai') {
            $model = trim((string) $this->settings->get('ai_model')) ?: self::DEFAULT_OPENAI_MODEL;
            $res = Http::timeout(12)
                ->withToken($apiKey)
                ->post('https://api.openai.com/v1/chat/completions', [
                    'model' => $model,
                    'temperature' => 0.3,
                    'max_tokens' => 450,
                    'response_format' => ['type' => 'json_object'],
                    'messages' => [
                        ['role' => 'system', 'content' => $systemPrompt],
                        ['role' => 'user', 'content' => $userPrompt],
                    ],
                ]);
            if ($res->successful()) {
                $rawText = (string) ($res->json('choices.0.message.content') ?? '');
            }
        }

        return is_string($rawText) && trim($rawText) !== '' ? $rawText : null;
    }

    /**
     * Ubah teks JSON mentah dari AI jadi struktur balasan baku, atau null bila tidak valid.
     *
     * @param  array{products: list<array<string, mixed>>, promos: list<array<string, mixed>>}  $catalog
     * @return array{reply: string, in_scope: bool, suggest_admin: bool, handoff_reason: string|null, products: list<array<string, mixed>>, engine: string}|null
     */
    private function parseAiReply(string $rawText, array $catalog, string $engine): ?array
    {
        $cleaned = preg_replace('/^```(?:json)?\s*|\s*```$/m', '', trim($rawText)) ?? trim($rawText);
        $decoded = json_decode($cleaned, true);
        if (! is_array($decoded) || empty($decoded['reply'])) {
            return null;
        }

        $skuIndex = collect($catalog['products'])->keyBy(fn (array $p): string => strtoupper((string) $p['sku']));
        $recommended = [];
        foreach ((array) ($decoded['recommended_skus'] ?? []) as $skuCode) {
            $found = $skuIndex->get(strtoupper(trim((string) $skuCode)));
            if ($found !== null) {
                $recommended[] = [
                    'sku' => $found['sku'],
                    'name' => $found['name'],
                    'price' => $found['price'],
                    'promo_price' => $found['promo_price'],
                    'in_stock' => $found['in_stock'],
                    'stock' => $found['stock'],
                ];
            }
        }

        $inScope = (bool) ($decoded['in_scope'] ?? true);
        $suggestAdmin = (bool) ($decoded['suggest_admin'] ?? ! $inScope);

        return [
            'reply' => trim((string) $decoded['reply']),
            'in_scope' => $inScope,
            'suggest_admin' => $suggestAdmin,
            'handoff_reason' => isset($decoded['handoff_reason']) ? $this->cleanText($decoded['handoff_reason'], 200) : null,
            'products' => array_slice($recommended, 0, 3),
            'engine' => $engine,
        ];
    }

    /**
     * Mesin jawaban berbasis aturan & katalog riil ketika AI tidak tersedia.
     *
     * @param  array{products: list<array<string, mixed>>, promos: list<array<string, mixed>>}  $catalog
     * @return array{reply: string, in_scope: bool, suggest_admin: bool, handoff_reason: string|null, products: list<array<string, mixed>>, engine: string}
     */
    private function ruleBasedReply(string $userMessage, array $catalog): array
    {
        $lower = mb_strtolower($userMessage);
        $products = $catalog['products'];
        $promos = $catalog['promos'];

        // Jawaban dari pusat pengetahuan toko bila judulnya cocok dengan pertanyaan.
        $known = app(KnowledgeService::class)->search($userMessage, publicOnly: true, limit: 1);
        if ($known !== []) {
            return [
                'reply' => Str::limit($known[0]['isi'], 900),
                'in_scope' => true,
                'suggest_admin' => false,
                'handoff_reason' => null,
                'products' => [],
                'engine' => 'knowledge',
            ];
        }

        // Sapaan singkat
        if (preg_match('/^(halo|hai|hi|hello|pagi|siang|sore|malam|permisi|assalamualaikum)\b/iu', trim($lower))) {
            return [
                'reply' => 'Halo Kak! Ada yang bisa saya bantu seputar produk JUNSO, harga, stok, atau promo hari ini? Silakan sebutkan kebutuhan kulit atau nama produknya ya.',
                'in_scope' => true,
                'suggest_admin' => false,
                'handoff_reason' => null,
                'products' => [],
                'engine' => 'catalog_rules',
            ];
        }

        // Tanya promo / diskon
        if (preg_match('/(promo|diskon|potongan|flash\s?sale|voucher|sale)/iu', $lower)) {
            $promoItems = array_values(array_filter($products, fn (array $p): bool => $p['promo_price'] !== null));
            if ($promos !== [] || $promoItems !== []) {
                $promoTitles = array_map(fn (array $pr): string => $pr['title'], $promos);
                $text = $promoTitles !== []
                    ? 'Promo aktif di website junso.id saat ini: '.implode(', ', $promoTitles).'.'
                    : 'Saat ini ada '.count($promoItems).' produk dengan harga promo khusus di website junso.id.';
                $text .= ' Anda bisa lihat detail harga promonya pada kartu produk di bawah ini.';

                return [
                    'reply' => $text,
                    'in_scope' => true,
                    'suggest_admin' => false,
                    'handoff_reason' => null,
                    'products' => array_slice($promoItems !== [] ? $promoItems : $products, 0, 3),
                    'engine' => 'catalog_rules',
                ];
            }

            return [
                'reply' => 'Saat ini belum ada promo khusus yang aktif di website, namun semua produk tersedia dengan harga resmi terbaik. Anda juga bisa bergabung di JUNSO Skin Club untuk mendapatkan poin belanja.',
                'in_scope' => true,
                'suggest_admin' => false,
                'handoff_reason' => null,
                'products' => array_slice($products, 0, 3),
                'engine' => 'catalog_rules',
            ];
        }

        // Info pengiriman / pembayaran / member
        if (preg_match('/(ongkir|kirim|pengiriman|kurir|ekspedisi|bayar|pembayaran|cod|transfer|qris|club|member|poin)/iu', $lower)) {
            return [
                'reply' => 'Belanja di junso.id mendukung pembayaran otomatis (Virtual Account, QRIS, e-Wallet, kartu) serta pengiriman kurir resmi dengan ongkir otomatis di halaman checkout. Member JUNSO Skin Club juga mendapat poin di setiap transaksi. Jika butuh bantuan pesanan tertentu, klik Hubungi Admin ya.',
                'in_scope' => true,
                'suggest_admin' => false,
                'handoff_reason' => null,
                'products' => [],
                'engine' => 'catalog_rules',
            ];
        }

        // Cari produk cocok berdasarkan kata kunci
        $tokens = array_values(array_filter(
            preg_split('/[^a-z0-9]+/i', $lower) ?: [],
            fn (string $w): bool => strlen($w) >= 3 && ! in_array($w, ['yang', 'untuk', 'buat', 'apa', 'ada', 'harga', 'produk', 'stok', 'ready', 'beli', 'junso', 'mau', 'tanya', 'dong', 'kak'], true),
        ));

        $scored = [];
        foreach ($products as $p) {
            $haystack = mb_strtolower($p['name'].' '.$p['sku'].' '.($p['category'] ?? '').' '.$p['facts']);
            $score = 0;
            foreach ($tokens as $tok) {
                if (str_contains($haystack, $tok)) {
                    $score += 2;
                }
            }
            if (str_contains($lower, 'jerawat') && str_contains($haystack, 'acne')) {
                $score += 3;
            }
            if ((str_contains($lower, 'sabun') || str_contains($lower, 'cuci muka')) && str_contains($haystack, 'cleanser')) {
                $score += 3;
            }
            if (str_contains($lower, 'rambut') && str_contains($haystack, 'hair')) {
                $score += 3;
            }
            if ($score > 0) {
                $scored[] = ['score' => $score, 'product' => $p];
            }
        }

        usort($scored, fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        if ($scored !== []) {
            $top = array_map(fn (array $row): array => $row['product'], array_slice($scored, 0, 3));
            $lines = array_map(function (array $p): string {
                $priceTxt = $p['promo_price'] !== null
                    ? 'Rp '.number_format((int) $p['promo_price'], 0, ',', '.').' (promo dari Rp '.number_format((int) $p['price'], 0, ',', '.').')'
                    : 'Rp '.number_format((int) $p['price'], 0, ',', '.');
                $stockTxt = $p['in_stock'] ? 'Stok tersedia' : 'Stok sedang habis';

                return "• {$p['name']} — {$priceTxt} ({$stockTxt})";
            }, $top);

            return [
                'reply' => "Berikut produk JUNSO yang sesuai untuk kebutuhan Kakak:\n".implode("\n", $lines)."\nAda pertanyaan lain soal cara pakai atau ingin langsung dibantu Admin?",
                'in_scope' => true,
                'suggest_admin' => false,
                'handoff_reason' => null,
                'products' => $top,
                'engine' => 'catalog_rules',
            ];
        }

        // Tanya daftar produk / harga / rekomendasi umum
        if (preg_match('/(produk|katalog|daftar|list|rekomendasi|skincare|harga|stok|ready|cara pakai)/iu', $lower) && $products !== []) {
            $top = array_slice(array_values(array_filter($products, fn (array $p): bool => $p['in_stock'])) ?: $products, 0, 3);

            return [
                'reply' => 'Berikut beberapa produk unggulan JUNSO yang tersedia di website junso.id. Sebutkan jenis kulit atau masalah kulit Kakak (misalnya berjerawat, berminyak, atau styling rambut) agar saya bantu pilih yang paling cocok.',
                'in_scope' => true,
                'suggest_admin' => false,
                'handoff_reason' => null,
                'products' => $top,
                'engine' => 'catalog_rules',
            ];
        }

        // Di luar konteks katalog produk -> arahkan ke Admin di Dashboard CRM!
        return [
            'reply' => 'Maaf Kak, pertanyaan tersebut berada di luar informasi produk otomatis saya. Silakan klik tombol "Hubungi Admin" di bawah agar langsung tersambung dengan tim Admin JUNSO di Dashboard CRM kami.',
            'in_scope' => false,
            'suggest_admin' => true,
            'handoff_reason' => 'Pertanyaan di luar konteks Bot: '.mb_substr($userMessage, 0, 120),
            'products' => [],
            'engine' => 'out_of_context_fallback',
        ];
    }

    private function notifyCrmTeam(WebChatSession $session, string $message): void
    {
        $link = '/web-chat?session='.$session->id;
        $actionKey = 'web_chat.handoff.'.$session->id;

        foreach ([UserRole::Administrator, UserRole::Owner, UserRole::Karyawan] as $role) {
            $this->activity->record(null, 'Chat Website', $message, $message, $link, null, $role, $actionKey);
        }

        if (! app()->runningUnitTests()) {
            try {
                $userIds = User::query()
                    ->where('is_active', true)
                    ->whereIn('role', [
                        UserRole::Administrator->value,
                        UserRole::Owner->value,
                        UserRole::Karyawan->value,
                    ])
                    ->pluck('id')
                    ->map(fn ($id): int => (int) $id)
                    ->all();

                if ($userIds !== []) {
                    $this->webPush->sendToUsers($userIds, [
                        'title' => 'Chat Website junso.id',
                        'body' => $message,
                        'url' => $link,
                        'tag' => $actionKey,
                    ]);
                }
            } catch (Throwable) {
                // Abaikan error layanan push.
            }
        }
    }

    private function matchCustomerId(?string $email, ?string $phone, ?int $junsoUserId): ?int
    {
        if (! Schema::hasTable('crm_customers')) {
            return null;
        }

        if ($junsoUserId !== null && $junsoUserId > 0) {
            $id = CrmCustomer::query()->where('junso_user_id', $junsoUserId)->value('id');
            if ($id !== null) {
                return (int) $id;
            }
        }

        if ($email !== null && $email !== '') {
            $id = CrmCustomer::query()->where('email', $email)->value('id');
            if ($id !== null) {
                return (int) $id;
            }
        }

        if ($phone !== null && $phone !== '') {
            $digits = preg_replace('/\D+/', '', $phone) ?? '';
            if (strlen($digits) >= 8) {
                $tail = substr($digits, -8);
                $id = CrmCustomer::query()->where('phone', 'like', "%{$tail}")->value('id');
                if ($id !== null) {
                    return (int) $id;
                }
            }
        }

        return null;
    }

    private function cleanText(mixed $val, int $max): ?string
    {
        if (! is_string($val)) {
            return null;
        }
        $t = trim($val);

        return $t !== '' ? mb_substr($t, 0, $max) : null;
    }
}
