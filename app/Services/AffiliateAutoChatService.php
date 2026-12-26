<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\AffiliateAutoChatJob;
use App\Models\AffiliateAutoChatSetting;
use App\Models\AffiliateInboxAiState;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\KnowledgeEntry;
use App\Models\TikTokAffiliateOrder;
use App\Models\User;
use App\Services\Assistant\JunsoMarketingBrain;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Mesin Pusat Auto-Chat Outreach dan AI Auto-Reply untuk Inbox Kreator TikTok Affiliate.
 *
 * Prinsip Keamanan dan Kepatuhan:
 * - Hak akses: Administrator dan Owner punya akses penuh; Karyawan wajib disetujui izin `affiliate.auto_chat`.
 * - Patuh batas TikTok Affiliate IM: maksimal 5 pesan awal sebelum kreator membalas (`max_initial_messages <= 5`).
 * - Batas pengiriman harian (`daily_outreach_limit`) dan jam operasional WIB (`active_hours_start..end`).
 * - Pagar eskalasi wajib ke manusia (`needs_admin`): negosiasi ratecard/fee/endorse, komplain sampel rusak, atau topik di luar SOP.
 * - Jeda otomatis (`human_pause_hours`) saat admin/tim membalas manual agar AI tidak tumpang tindih dengan manusia.
 * - Patuh PerBPOM: tidak pernah mengarang klaim penyembuhan/instan atau komisi fiktif.
 */
class AffiliateAutoChatService
{
    public const TZ = 'Asia/Jakarta';

    public const DEFAULT_OUTREACH_TEMPLATE = "Halo {nama_kreator}, kami dari {brand}, brand skincare dan grooming khusus pria.\n\nKami mengajak Kakak bergabung di program affiliate {brand}: {komisi}. {syarat_sampel}\n\nJika berminat, silakan daftar singkat di tautan berikut ya Kak:\n{link_form}\n\nKalau ada pertanyaan tentang produk atau kolaborasi, langsung balas chat ini atau hubungi WA kami di {wa_admin}. Terima kasih!";

    public const DEFAULT_FOLLOWUP_TEMPLATE = "Halo {nama_kreator}, izin menyapa kembali dari tim {brand}. Apakah undangan kolaborasi affiliate kami sebelumnya sudah sempat Kakak lihat?\n\nSaat ini {komisi} dan kami siap bantu bahan konten mingguan. Jika Kakak tertarik mencoba produk {produk}, langsung balas chat ini ya Kak.";

    public const DEFAULT_SAMPLE_REMINDER_TEMPLATE = "Halo {nama_kreator}, semoga paket sampel produk {produk} dari {brand} sudah diterima dengan baik ya Kak.\n\nJika sudah siap membuat kontennya, boleh kabari kami ya Kak kalau butuh referensi poin produk atau arahan cara pakai yang aman BPOM. Terima kasih banyak atas kerja samanya!";

    public const DEFAULT_OFFER_HIGHLIGHTS = "- Produk resmi BPOM khusus skincare dan grooming pria Indonesia\n- Komisi menarik hingga 15% per produk melalui TikTok Shop\n- Bahan konten dan ide hook siap pakai setiap minggu\n- Dukungan sampel gratis bagi kreator aktif yang memenuhi syarat";

    public function __construct(
        private readonly TikTokAffiliatePlatformService $platform,
        private readonly ActivityService $activity,
        private readonly ?AiInsightService $ai = null,
    ) {}

    /** Cek apakah pengguna boleh mengatur data, template, simulasi, dan menjalankan Auto-Chat/Auto-Reply. */
    public function canManage(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        if ($user->hasAnyRole(UserRole::Administrator, UserRole::Owner)) {
            return true;
        }

        return $user->hasPermission(Permission::AffiliateAutoChat);
    }

    public function getSetting(): AffiliateAutoChatSetting
    {
        if (! Schema::hasTable('affiliate_auto_chat_settings')) {
            return new AffiliateAutoChatSetting($this->defaultSettingAttributes());
        }

        $setting = AffiliateAutoChatSetting::query()->where('channel_code', 'tiktok')->first();
        if ($setting !== null) {
            return $setting;
        }

        return AffiliateAutoChatSetting::query()->create($this->defaultSettingAttributes());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateSetting(array $data, User $actor): AffiliateAutoChatSetting
    {
        $setting = $this->getSetting();
        $attachCard = (string) ($data['attach_card_type'] ?? $setting->attach_card_type ?? 'none');
        $setting->fill([
            'brand_name' => trim((string) ($data['brand_name'] ?? $setting->brand_name ?: 'JUNSO STORE')),
            'form_url' => trim((string) ($data['form_url'] ?? $setting->form_url)),
            'whatsapp_contact' => trim((string) ($data['whatsapp_contact'] ?? $setting->whatsapp_contact)),
            'commission_summary' => trim((string) ($data['commission_summary'] ?? $setting->commission_summary)),
            'sample_policy' => trim((string) ($data['sample_policy'] ?? $setting->sample_policy)),
            'offer_highlights' => trim((string) ($data['offer_highlights'] ?? $setting->offer_highlights)),
            'default_product_id' => trim((string) ($data['default_product_id'] ?? '')) ?: null,
            'default_target_collaboration_id' => trim((string) ($data['default_target_collaboration_id'] ?? '')) ?: null,
            'extra_instructions' => trim((string) ($data['extra_instructions'] ?? '')) ?: null,
            'template_outreach' => trim((string) ($data['template_outreach'] ?? $setting->template_outreach)),
            'template_followup' => trim((string) ($data['template_followup'] ?? $setting->template_followup)),
            'template_sample_reminder' => trim((string) ($data['template_sample_reminder'] ?? $setting->template_sample_reminder)),
            'attach_card_type' => in_array($attachCard, ['none', 'product', 'target_collaboration'], true)
                ? $attachCard
                : 'none',
            'ai_personalize_outreach' => (bool) ($data['ai_personalize_outreach'] ?? true),
            'outreach_enabled' => (bool) ($data['outreach_enabled'] ?? false),
            'auto_reply_enabled' => (bool) ($data['auto_reply_enabled'] ?? false),
            'auto_reply_mode' => ($data['auto_reply_mode'] ?? AffiliateAutoChatSetting::MODE_SEMI_AUTO) === AffiliateAutoChatSetting::MODE_FULL_AUTO
                ? AffiliateAutoChatSetting::MODE_FULL_AUTO
                : AffiliateAutoChatSetting::MODE_SEMI_AUTO,
            'daily_outreach_limit' => max(1, min(150, (int) ($data['daily_outreach_limit'] ?? 30))),
            'max_initial_messages' => max(1, min(5, (int) ($data['max_initial_messages'] ?? 3))),
            'followup_delay_days' => max(1, min(14, (int) ($data['followup_delay_days'] ?? 3))),
            'human_pause_hours' => max(1, min(168, (int) ($data['human_pause_hours'] ?? 24))),
            'active_hours_start' => preg_match('/^\d{2}:\d{2}$/', (string) ($data['active_hours_start'] ?? ''))
                ? (string) $data['active_hours_start']
                : '09:00',
            'active_hours_end' => preg_match('/^\d{2}:\d{2}$/', (string) ($data['active_hours_end'] ?? ''))
                ? (string) $data['active_hours_end']
                : '20:00',
            'allowed_topics_json' => is_array($data['allowed_topics_json'] ?? null)
                ? array_values(array_unique(array_map('strval', $data['allowed_topics_json'])))
                : $setting->allowedTopics(),
            'escalation_keywords_json' => is_array($data['escalation_keywords_json'] ?? null)
                ? array_values(array_unique(array_filter(array_map(fn ($v): string => mb_strtolower(trim((string) $v)), $data['escalation_keywords_json']))))
                : $setting->escalationKeywords(),
            'updated_by' => $actor->id,
        ]);
        $setting->save();

        $modeLabel = $setting->auto_reply_mode === AffiliateAutoChatSetting::MODE_FULL_AUTO
            ? 'Otomatis Penuh'
            : 'Semi-Otomatis (Draf Dulu)';
        $this->activity->record(
            actor: $actor,
            module: 'Affiliate TikTok',
            message: 'Memperbarui data dan aturan Auto-Chat serta AI Inbox Kreator (Auto-Chat: '.($setting->outreach_enabled ? 'Aktif' : 'Nonaktif').', Auto-Reply: '.($setting->auto_reply_enabled ? $modeLabel : 'Nonaktif').')',
            publicMessage: 'Memperbarui pengaturan Auto-Chat dan AI Inbox Kreator',
            link: '/affiliates/auto-chat',
            action: 'affiliates.auto_chat.settings.update',
        );

        return $setting->fresh() ?? $setting;
    }

    /**
     * Payload lengkap untuk halaman `/affiliates/auto-chat` dan sinkronisasi kartu AI di Inbox Kreator.
     *
     * @return array<string, mixed>
     */
    public function dashboardPayload(User $user): array
    {
        $setting = $this->getSetting();
        $canManage = $this->canManage($user);
        $bootstrap = $this->platform->platformBootstrap();

        $todayStartUtc = CarbonImmutable::now(self::TZ)->startOfDay()->utc();
        $hasJobsTable = Schema::hasTable('affiliate_auto_chat_jobs');
        $hasStatesTable = Schema::hasTable('affiliate_inbox_ai_states');

        $sentToday = $hasJobsTable
            ? AffiliateAutoChatJob::query()
                ->whereIn('status', [AffiliateAutoChatJob::STATUS_SENT, AffiliateAutoChatJob::STATUS_REPLIED])
                ->where('sent_at', '>=', $todayStartUtc)
                ->count()
            : 0;

        $queuedCount = $hasJobsTable
            ? AffiliateAutoChatJob::query()->where('status', AffiliateAutoChatJob::STATUS_QUEUED)->count()
            : 0;

        $sentTotal = $hasJobsTable
            ? AffiliateAutoChatJob::query()
                ->whereIn('status', [AffiliateAutoChatJob::STATUS_SENT, AffiliateAutoChatJob::STATUS_REPLIED])
                ->count()
            : 0;

        $repliedTotal = $hasJobsTable
            ? AffiliateAutoChatJob::query()->where('status', AffiliateAutoChatJob::STATUS_REPLIED)->count()
            : 0;

        $failedCount = $hasJobsTable
            ? AffiliateAutoChatJob::query()->where('status', AffiliateAutoChatJob::STATUS_FAILED)->count()
            : 0;

        $draftReadyCount = $hasStatesTable
            ? AffiliateInboxAiState::query()->where('ai_status', AffiliateInboxAiState::STATUS_DRAFT_READY)->count()
            : 0;

        $needsAdminCount = $hasStatesTable
            ? AffiliateInboxAiState::query()->where('ai_status', AffiliateInboxAiState::STATUS_NEEDS_ADMIN)->count()
            : 0;

        $autoRepliedToday = $hasStatesTable
            ? AffiliateInboxAiState::query()
                ->where('ai_status', AffiliateInboxAiState::STATUS_AUTO_REPLIED)
                ->where('last_ai_replied_at', '>=', $todayStartUtc)
                ->count()
            : 0;

        $jobs = $hasJobsTable
            ? AffiliateAutoChatJob::query()
                ->with('creator:id,name')
                ->latest('id')
                ->limit(40)
                ->get()
                ->map(static fn (AffiliateAutoChatJob $j): array => [
                    'id' => $j->id,
                    'batch_code' => $j->batch_code,
                    'scenario' => $j->scenario,
                    'creator_username' => $j->creator_username,
                    'conversation_id' => $j->conversation_id,
                    'message_text' => $j->message_text,
                    'card_type' => $j->card_type,
                    'card_ref_id' => $j->card_ref_id,
                    'status' => $j->status,
                    'error_message' => $j->error_message,
                    'sent_at' => $j->sent_at?->toIso8601String(),
                    'created_at' => $j->created_at?->toIso8601String(),
                    'created_by_name' => $j->creator?->name,
                ])
                ->all()
            : [];

        $aiStates = $hasStatesTable
            ? AffiliateInboxAiState::query()
                ->whereIn('ai_status', [
                    AffiliateInboxAiState::STATUS_DRAFT_READY,
                    AffiliateInboxAiState::STATUS_NEEDS_ADMIN,
                    AffiliateInboxAiState::STATUS_AUTO_REPLIED,
                    AffiliateInboxAiState::STATUS_PAUSED_HUMAN,
                ])
                ->orderByRaw("CASE ai_status WHEN 'needs_admin' THEN 0 WHEN 'draft_ready' THEN 1 WHEN 'auto_replied' THEN 2 ELSE 3 END")
                ->latest('updated_at')
                ->limit(40)
                ->get()
                ->map(static fn (AffiliateInboxAiState $s): array => [
                    'id' => $s->id,
                    'conversation_id' => $s->conversation_id,
                    'creator_username' => $s->creator_username,
                    'last_creator_message_text' => $s->last_creator_message_text,
                    'last_creator_message_at' => $s->last_creator_message_at?->toIso8601String(),
                    'ai_status' => $s->ai_status,
                    'draft_reply' => $s->draft_reply,
                    'draft_card_type' => $s->draft_card_type,
                    'draft_card_ref_id' => $s->draft_card_ref_id,
                    'draft_reason' => $s->draft_reason,
                    'escalation_reason' => $s->escalation_reason,
                    'paused_until' => $s->paused_until?->toIso8601String(),
                    'last_ai_replied_at' => $s->last_ai_replied_at?->toIso8601String(),
                    'initial_messages_sent' => $s->initial_messages_sent,
                    'creator_has_replied' => $s->creator_has_replied,
                ])
                ->all()
            : [];

        return [
            'can_manage' => $canManage,
            'permission_code' => Permission::AffiliateAutoChat->value,
            'tiktok_connected' => (bool) ($bootstrap['connected'] ?? false),
            'messages_scope_ready' => (bool) ($bootstrap['scopes']['messages_write'] ?? false),
            'setting' => [
                'brand_name' => $setting->brand_name,
                'form_url' => $setting->form_url,
                'whatsapp_contact' => $setting->whatsapp_contact,
                'commission_summary' => $setting->commission_summary,
                'sample_policy' => $setting->sample_policy,
                'offer_highlights' => $setting->offer_highlights ?? self::DEFAULT_OFFER_HIGHLIGHTS,
                'default_product_id' => $setting->default_product_id ?? '',
                'default_target_collaboration_id' => $setting->default_target_collaboration_id ?? '',
                'extra_instructions' => $setting->extra_instructions ?? '',
                'template_outreach' => $setting->template_outreach ?: self::DEFAULT_OUTREACH_TEMPLATE,
                'template_followup' => $setting->template_followup ?: self::DEFAULT_FOLLOWUP_TEMPLATE,
                'template_sample_reminder' => $setting->template_sample_reminder ?: self::DEFAULT_SAMPLE_REMINDER_TEMPLATE,
                'attach_card_type' => $setting->attach_card_type ?: 'none',
                'ai_personalize_outreach' => (bool) $setting->ai_personalize_outreach,
                'outreach_enabled' => (bool) $setting->outreach_enabled,
                'auto_reply_enabled' => (bool) $setting->auto_reply_enabled,
                'auto_reply_mode' => $setting->auto_reply_mode ?: AffiliateAutoChatSetting::MODE_SEMI_AUTO,
                'daily_outreach_limit' => (int) $setting->daily_outreach_limit,
                'max_initial_messages' => (int) $setting->max_initial_messages,
                'followup_delay_days' => (int) $setting->followup_delay_days,
                'human_pause_hours' => (int) $setting->human_pause_hours,
                'active_hours_start' => $setting->active_hours_start ?: '09:00',
                'active_hours_end' => $setting->active_hours_end ?: '20:00',
                'allowed_topics_json' => $setting->allowedTopics(),
                'escalation_keywords_json' => $setting->escalationKeywords(),
                'updated_at' => $setting->updated_at?->toIso8601String(),
                'updated_by_name' => $setting->updater?->name,
            ],
            'stats' => [
                'queued' => $queuedCount,
                'sent_today' => $sentToday,
                'daily_limit' => (int) $setting->daily_outreach_limit,
                'sent_total' => $sentTotal,
                'replied_total' => $repliedTotal,
                'failed_total' => $failedCount,
                'draft_ready' => $draftReadyCount,
                'needs_admin' => $needsAdminCount,
                'auto_replied_today' => $autoRepliedToday,
                'within_active_hours' => $this->isWithinActiveHours($setting),
            ],
            'jobs' => $jobs,
            'ai_states' => $aiStates,
            'tiktok_products' => (array) ($bootstrap['tiktok_products'] ?? []),
            'crm_creators' => (array) ($bootstrap['crm_creators'] ?? []),
        ];
    }

    /**
     * Peta status AI aktif per `conversation_id` untuk ditampilkan langsung di Inbox Kreator TikTok.
     *
     * @return array<string, array<string, mixed>>
     */
    public function inboxAiStateMap(): array
    {
        if (! Schema::hasTable('affiliate_inbox_ai_states')) {
            return [];
        }

        return AffiliateInboxAiState::query()
            ->whereIn('ai_status', [
                AffiliateInboxAiState::STATUS_DRAFT_READY,
                AffiliateInboxAiState::STATUS_NEEDS_ADMIN,
                AffiliateInboxAiState::STATUS_PAUSED_HUMAN,
                AffiliateInboxAiState::STATUS_AUTO_REPLIED,
            ])
            ->get()
            ->keyBy('conversation_id')
            ->map(static fn (AffiliateInboxAiState $s): array => [
                'id' => $s->id,
                'ai_status' => $s->ai_status,
                'draft_reply' => $s->draft_reply,
                'draft_card_type' => $s->draft_card_type,
                'draft_card_ref_id' => $s->draft_card_ref_id,
                'draft_reason' => $s->draft_reason,
                'escalation_reason' => $s->escalation_reason,
                'paused_until' => $s->paused_until?->toIso8601String(),
                'last_ai_replied_at' => $s->last_ai_replied_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * Render template pesan dengan data penawaran resmi yang sudah diinput Admin/Owner.
     */
    public function renderTemplate(
        AffiliateAutoChatSetting $setting,
        string $scenario,
        string $creatorName,
        ?string $customTemplate = null,
        ?string $productTitle = null,
    ): string {
        $template = trim((string) ($customTemplate ?? ''));
        if ($template === '') {
            $template = match ($scenario) {
                AffiliateAutoChatJob::SCENARIO_FOLLOWUP => (string) ($setting->template_followup ?: self::DEFAULT_FOLLOWUP_TEMPLATE),
                AffiliateAutoChatJob::SCENARIO_SAMPLE_REMINDER => (string) ($setting->template_sample_reminder ?: self::DEFAULT_SAMPLE_REMINDER_TEMPLATE),
                default => (string) ($setting->template_outreach ?: self::DEFAULT_OUTREACH_TEMPLATE),
            };
        }

        $cleanCreator = trim($creatorName) !== '' ? trim($creatorName) : 'Kak';
        $resolvedProduct = trim((string) ($productTitle ?? '')) ?: $this->resolveProductTitle($setting->default_product_id);

        $replaced = strtr($template, [
            '{nama_kreator}' => $cleanCreator,
            '{brand}' => $setting->brand_name ?: 'JUNSO STORE',
            '{komisi}' => $setting->commission_summary ?: 'komisi menarik melalui TikTok Shop',
            '{syarat_sampel}' => $setting->sample_policy ?: 'Sampel gratis tersedia untuk kreator aktif.',
            '{link_form}' => $setting->form_url ?: 'https://crm.junso.id/f/affiliate-junso',
            '{wa_admin}' => $setting->whatsapp_contact ?: '+62 851-2805-7003',
            '{produk}' => $resolvedProduct,
        ]);

        return trim($replaced);
    }

    /**
     * Uji simulasi pesan outreach di Panel Admin/Owner (0 panggilan kirim ke TikTok).
     *
     * @return array<string, mixed>
     */
    public function simulateOutreach(string $creatorName, string $scenario = 'outreach', ?string $customTemplate = null): array
    {
        $setting = $this->getSetting();
        $base = $this->renderTemplate($setting, $scenario, $creatorName, $customTemplate);
        $provider = 'template';
        $finalMessage = $base;

        if ($setting->ai_personalize_outreach && ! app()->runningUnitTests()) {
            $varied = $this->personalizeOutreachWithAi($setting, $creatorName, $base, $scenario);
            if ($varied !== null) {
                $finalMessage = $varied;
                $provider = 'gemini';
            }
        }

        [$cardType, $cardRef] = $this->resolveDefaultAttachment($setting);

        return [
            'ok' => true,
            'provider' => $provider,
            'scenario' => $scenario,
            'creator_name' => $creatorName,
            'message' => $finalMessage,
            'card_type' => $cardType,
            'card_ref_id' => $cardRef,
            'char_count' => mb_strlen($finalMessage),
        ];
    }

    /**
     * Uji simulasi Auto-Reply AI dan pagar eskalasi di Panel Admin/Owner (0 panggilan kirim ke TikTok).
     *
     * @return array<string, mixed>
     */
    public function simulateAutoReply(string $creatorName, string $sampleCreatorMessage): array
    {
        $setting = $this->getSetting();

        return $this->evaluateCreatorReply($setting, $creatorName, $sampleCreatorMessage);
    }

    /**
     * Masukkan sekumpulan kreator ke antrean Auto-Chat secara aman (deduplikasi + patuh batas 5 pesan TikTok).
     *
     * @param  list<string>  $creators
     * @return array<string, mixed>
     */
    public function enqueueOutreachBatch(
        array $creators,
        string $scenario,
        ?string $customTemplate,
        ?string $cardType,
        ?string $cardRefId,
        User $actor,
    ): array {
        $setting = $this->getSetting();
        $scenarioNorm = in_array($scenario, [
            AffiliateAutoChatJob::SCENARIO_OUTREACH,
            AffiliateAutoChatJob::SCENARIO_FOLLOWUP,
            AffiliateAutoChatJob::SCENARIO_SAMPLE_REMINDER,
        ], true) ? $scenario : AffiliateAutoChatJob::SCENARIO_OUTREACH;

        $normalized = [];
        foreach ($creators as $raw) {
            $norm = TikTokAffiliateOrder::normalizeHandle((string) $raw);
            if ($norm !== null) {
                $normalized[$norm] = '@'.$norm;
            }
        }

        if ($normalized === []) {
            return [
                'ok' => false,
                'message' => 'Masukkan minimal 1 @username kreator TikTok yang valid.',
                'queued_count' => 0,
                'skipped_count' => 0,
                'batch_code' => null,
            ];
        }

        // Resolusi kartu lampiran (override atau default setting)
        $resolvedCardType = null;
        $resolvedCardRef = null;
        if ($cardType === 'PRODUCT_CARD' && trim((string) $cardRefId) !== '') {
            $resolvedCardType = 'PRODUCT_CARD';
            $resolvedCardRef = trim((string) $cardRefId);
        } elseif ($cardType === 'TARGET_COLLABORATION_CARD' && trim((string) $cardRefId) !== '') {
            $resolvedCardType = 'TARGET_COLLABORATION_CARD';
            $resolvedCardRef = trim((string) $cardRefId);
        } elseif ($cardType === null || $cardType === 'default') {
            [$resolvedCardType, $resolvedCardRef] = $this->resolveDefaultAttachment($setting);
        }

        $batchCode = 'AC-'.now(self::TZ)->format('Ymd-His').'-'.strtoupper(Str::random(4));
        $queued = 0;
        $skipped = 0;
        $maxInit = max(1, min(5, (int) $setting->max_initial_messages));

        foreach (array_slice(array_values($normalized), 0, 100) as $handle) {
            $alreadyQueued = AffiliateAutoChatJob::query()
                ->where('creator_username', $handle)
                ->where('status', AffiliateAutoChatJob::STATUS_QUEUED)
                ->exists();
            if ($alreadyQueued) {
                $skipped++;

                continue;
            }

            // Cek apakah kreator ini sudah mencapai batas pesan awal sebelum membalas.
            $existingState = AffiliateInboxAiState::query()->where('creator_username', $handle)->first();
            if ($existingState !== null && ! $existingState->creator_has_replied && $existingState->initial_messages_sent >= $maxInit) {
                $skipped++;

                continue;
            }

            $baseMsg = $this->renderTemplate($setting, $scenarioNorm, $handle, $customTemplate);
            $finalMsg = $baseMsg;
            if ($setting->ai_personalize_outreach && count($normalized) <= 15 && ! app()->runningUnitTests()) {
                $varied = $this->personalizeOutreachWithAi($setting, $handle, $baseMsg, $scenarioNorm);
                if ($varied !== null) {
                    $finalMsg = $varied;
                }
            }

            AffiliateAutoChatJob::query()->create([
                'batch_code' => $batchCode,
                'scenario' => $scenarioNorm,
                'creator_username' => $handle,
                'message_text' => mb_substr($finalMsg, 0, 1000),
                'card_type' => $resolvedCardType,
                'card_ref_id' => $resolvedCardRef,
                'status' => AffiliateAutoChatJob::STATUS_QUEUED,
                'scheduled_for' => now(),
                'created_by' => $actor->id,
            ]);
            $queued++;
        }

        if ($queued > 0) {
            $this->activity->record(
                actor: $actor,
                module: 'Affiliate TikTok',
                message: "Memasukkan {$queued} kreator ke antrean Auto-Chat ({$scenarioNorm}, batch {$batchCode})",
                publicMessage: "Menambahkan {$queued} kreator ke antrean Auto-Chat Affiliate",
                link: '/affiliates/auto-chat',
                action: 'affiliates.auto_chat.enqueue',
            );
        }

        return [
            'ok' => $queued > 0,
            'message' => $queued > 0
                ? "{$queued} kreator masuk antrean Auto-Chat".($skipped > 0 ? " ({$skipped} dilewati karena sudah antre atau mencapai batas pesan awal)." : '.')
                : "Tidak ada kreator baru yang ditambahkan ({$skipped} sudah antre atau mencapai batas pesan awal).",
            'queued_count' => $queued,
            'skipped_count' => $skipped,
            'batch_code' => $batchCode,
        ];
    }

    /**
     * Proses antrean Auto-Chat secara bertahap dengan menghormati kuota harian, jam aktif WIB, dan batas 5 pesan awal TikTok.
     *
     * @return array{ok: bool, processed: int, sent: int, skipped: int, failed: int, message: string}
     */
    public function processQueue(int $maxPerRun = 5, bool $manualTrigger = false, ?User $actor = null): array
    {
        if (! Schema::hasTable('affiliate_auto_chat_jobs')) {
            return ['ok' => false, 'processed' => 0, 'sent' => 0, 'skipped' => 0, 'failed' => 0, 'message' => 'Tabel antrean Auto-Chat belum tersedia.'];
        }

        $setting = $this->getSetting();
        if (! $manualTrigger && ! $setting->outreach_enabled) {
            return ['ok' => true, 'processed' => 0, 'sent' => 0, 'skipped' => 0, 'failed' => 0, 'message' => 'Auto-Chat Outreach dalam posisi Nonaktif.'];
        }

        if (! $manualTrigger && ! $this->isWithinActiveHours($setting)) {
            return ['ok' => true, 'processed' => 0, 'sent' => 0, 'skipped' => 0, 'failed' => 0, 'message' => "Di luar jam kirim aktif ({$setting->active_hours_start}–{$setting->active_hours_end} WIB)."];
        }

        $todayStartUtc = CarbonImmutable::now(self::TZ)->startOfDay()->utc();
        $sentToday = AffiliateAutoChatJob::query()
            ->whereIn('status', [AffiliateAutoChatJob::STATUS_SENT, AffiliateAutoChatJob::STATUS_REPLIED])
            ->where('sent_at', '>=', $todayStartUtc)
            ->count();

        $remainingQuota = max(0, (int) $setting->daily_outreach_limit - $sentToday);
        if ($remainingQuota <= 0) {
            return ['ok' => true, 'processed' => 0, 'sent' => 0, 'skipped' => 0, 'failed' => 0, 'message' => "Kuota harian Auto-Chat ({$setting->daily_outreach_limit} kreator/hari) sudah tercapai hari ini."];
        }

        $limit = min(max(1, $maxPerRun), $remainingQuota);
        $jobs = AffiliateAutoChatJob::query()
            ->where('status', AffiliateAutoChatJob::STATUS_QUEUED)
            ->where(function ($q): void {
                $q->whereNull('scheduled_for')->orWhere('scheduled_for', '<=', now());
            })
            ->orderBy('id')
            ->limit($limit)
            ->get();

        if ($jobs->isEmpty()) {
            return ['ok' => true, 'processed' => 0, 'sent' => 0, 'skipped' => 0, 'failed' => 0, 'message' => 'Tidak ada antrean Auto-Chat yang menunggu dikirim.'];
        }

        $maxInit = max(1, min(5, (int) $setting->max_initial_messages));
        $sent = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($jobs as $job) {
            $convId = trim((string) ($job->conversation_id ?? ''));
            if ($convId === '') {
                $start = $this->platform->startConversation($job->creator_username);
                if (! ($start['ok'] ?? false) || empty($start['conversation_id'])) {
                    $job->update([
                        'status' => AffiliateAutoChatJob::STATUS_FAILED,
                        'error_message' => mb_substr((string) ($start['message'] ?? 'Gagal membuka percakapan kreator.'), 0, 480),
                    ]);
                    $failed++;

                    continue;
                }
                $convId = (string) $start['conversation_id'];
                $job->conversation_id = $convId;
                $job->save();
            }

            $state = AffiliateInboxAiState::query()->firstOrCreate(
                ['conversation_id' => $convId],
                ['creator_username' => $job->creator_username, 'ai_status' => AffiliateInboxAiState::STATUS_IDLE],
            );

            // Patuh batas pesan awal TikTok sebelum kreator membalas.
            if (! $state->creator_has_replied && $state->initial_messages_sent >= $maxInit) {
                $job->update([
                    'status' => AffiliateAutoChatJob::STATUS_SKIPPED_LIMIT,
                    'error_message' => "Dilewati: sudah mencapai batas {$maxInit} pesan awal sebelum kreator membalas.",
                ]);
                $skipped++;

                continue;
            }

            // Kirim kartu lampiran bila diatur (produk atau Target Collaboration)
            $cardsSent = 0;
            if ($job->card_type === 'PRODUCT_CARD' && ! empty($job->card_ref_id)) {
                $cardRes = $this->platform->sendMessage($convId, '', $actor, 'PRODUCT_CARD', [
                    'product_id' => $job->card_ref_id,
                ]);
                if ($cardRes['ok'] ?? false) {
                    $cardsSent++;
                }
            } elseif ($job->card_type === 'TARGET_COLLABORATION_CARD' && ! empty($job->card_ref_id)) {
                $cardRes = $this->platform->sendMessage($convId, '', $actor, 'TARGET_COLLABORATION_CARD', [
                    'target_collaboration_id' => $job->card_ref_id,
                ]);
                if ($cardRes['ok'] ?? false) {
                    $cardsSent++;
                }
            }

            $sendRes = $this->platform->sendMessage($convId, $job->message_text, $actor, 'TEXT');
            if ($sendRes['ok'] ?? false) {
                $job->update([
                    'status' => AffiliateAutoChatJob::STATUS_SENT,
                    'sent_at' => now(),
                    'sent_message_id' => (string) ($sendRes['message_id'] ?? ''),
                    'error_message' => null,
                ]);
                $state->update([
                    'creator_username' => $job->creator_username,
                    'initial_messages_sent' => min(255, (int) $state->initial_messages_sent + 1 + $cardsSent),
                ]);
                $sent++;
            } else {
                $errMsg = (string) ($sendRes['message'] ?? 'Gagal mengirim pesan ke TikTok.');
                $isLimitErr = str_contains(mb_strtolower($errMsg), 'limit')
                    || str_contains(mb_strtolower($errMsg), 'threshold')
                    || str_contains(mb_strtolower($errMsg), '5');
                $job->update([
                    'status' => $isLimitErr ? AffiliateAutoChatJob::STATUS_SKIPPED_LIMIT : AffiliateAutoChatJob::STATUS_FAILED,
                    'error_message' => mb_substr($errMsg, 0, 480),
                ]);
                $isLimitErr ? $skipped++ : $failed++;
            }
        }

        return [
            'ok' => true,
            'processed' => $jobs->count(),
            'sent' => $sent,
            'skipped' => $skipped,
            'failed' => $failed,
            'message' => "Diproses {$jobs->count()} antrean: {$sent} terkirim, {$skipped} dilewati batas pesan, {$failed} gagal.",
        ];
    }

    /**
     * Pindai Inbox Kreator TikTok (`UNREPLIED` + `UNREAD`) untuk menyiapkan draf AI (Semi-Otomatis)
     * atau membalas otomatis (Otomatis Penuh) dengan pagar eskalasi ke manusia.
     *
     * @return array{ok: bool, scanned: int, drafted: int, auto_replied: int, escalated: int, message: string}
     */
    public function scanAndAutoReplyInbox(bool $manualTrigger = false): array
    {
        if (! Schema::hasTable('affiliate_inbox_ai_states')) {
            return ['ok' => false, 'scanned' => 0, 'drafted' => 0, 'auto_replied' => 0, 'escalated' => 0, 'message' => 'Tabel status AI Inbox belum tersedia.'];
        }

        $setting = $this->getSetting();
        if (! $manualTrigger && ! $setting->auto_reply_enabled) {
            return ['ok' => true, 'scanned' => 0, 'drafted' => 0, 'auto_replied' => 0, 'escalated' => 0, 'message' => 'Auto-Reply AI Inbox dalam posisi Nonaktif.'];
        }

        $convsRes = $this->platform->listConversations('UNREPLIED', null, true);
        $list = (array) ($convsRes['conversations'] ?? []);
        if ($list === []) {
            $unreadRes = $this->platform->listConversations('UNREAD', null, true);
            $list = (array) ($unreadRes['conversations'] ?? []);
        }

        $scanned = 0;
        $drafted = 0;
        $autoReplied = 0;
        $escalated = 0;

        foreach (array_slice($list, 0, 15) as $conv) {
            $cid = trim((string) ($conv['conversation_id'] ?? ''));
            if ($cid === '') {
                continue;
            }
            $scanned++;

            $uname = (string) ($conv['creator_username'] ?? '@kreator');
            $creatorImId = trim((string) ($conv['creator_im_id'] ?? '')) ?: null;

            $msgRes = $this->platform->listConversationMessages($cid, null, $creatorImId);
            if (! ($msgRes['ok'] ?? false)) {
                continue;
            }
            $msgs = array_values(array_filter(
                (array) ($msgRes['messages'] ?? []),
                static fn (array $m): bool => ($m['sender_role'] ?? '') !== 'SYSTEM',
            ));
            if ($msgs === []) {
                continue;
            }

            $latest = $msgs[count($msgs) - 1];
            if (($latest['sender_role'] ?? '') !== 'CREATOR') {
                continue;
            }

            $latestId = (string) ($latest['message_id'] ?? '');
            $latestText = trim((string) ($latest['content'] ?? ''));
            if ($latestText === '') {
                continue;
            }

            // Tandai job outreach kreator ini sebagai sudah dibalas!
            AffiliateAutoChatJob::query()
                ->where('creator_username', $uname)
                ->where('status', AffiliateAutoChatJob::STATUS_SENT)
                ->update(['status' => AffiliateAutoChatJob::STATUS_REPLIED]);

            $state = AffiliateInboxAiState::query()->firstOrCreate(
                ['conversation_id' => $cid],
                ['creator_username' => $uname, 'creator_im_id' => $creatorImId, 'ai_status' => AffiliateInboxAiState::STATUS_IDLE],
            );

            // Jangan proses pesan kreator yang sama dua kali.
            if ($latestId !== '' && $state->last_creator_message_id === $latestId && $state->ai_status !== AffiliateInboxAiState::STATUS_IDLE) {
                continue;
            }

            // Jeda otomatis jika admin manusia baru saja membalas manual.
            if ($state->isPausedForHuman()) {
                $state->update([
                    'creator_username' => $uname,
                    'creator_im_id' => $creatorImId ?? $state->creator_im_id,
                    'last_creator_message_id' => $latestId,
                    'last_creator_message_text' => $latestText,
                    'last_creator_message_at' => now(),
                    'creator_has_replied' => true,
                ]);

                continue;
            }

            $eval = $this->evaluateCreatorReply($setting, $uname, $latestText, array_slice($msgs, -6));

            if ($eval['decision'] === 'escalate') {
                $state->update([
                    'creator_username' => $uname,
                    'creator_im_id' => $creatorImId ?? $state->creator_im_id,
                    'last_creator_message_id' => $latestId,
                    'last_creator_message_text' => $latestText,
                    'last_creator_message_at' => now(),
                    'creator_has_replied' => true,
                    'ai_status' => AffiliateInboxAiState::STATUS_NEEDS_ADMIN,
                    'draft_reply' => $eval['reply'] ?: null,
                    'escalation_reason' => mb_substr((string) ($eval['escalation_reason'] ?: 'Memerlukan penanganan admin manusia.'), 0, 290),
                ]);

                $this->activity->record(
                    actor: null,
                    module: 'Affiliate TikTok',
                    message: "Chat kreator {$uname} perlu ditangani admin ({$state->escalation_reason}): \"".Str::limit($latestText, 90).'"',
                    publicMessage: "Chat kreator {$uname} di Inbox TikTok perlu ditangani admin.",
                    link: '/affiliates?platform=inbox',
                    action: 'affiliates.auto_chat.escalated',
                );
                $escalated++;

                continue;
            }

            $canSendFullAuto = $setting->auto_reply_enabled
                && $setting->auto_reply_mode === AffiliateAutoChatSetting::MODE_FULL_AUTO
                && $this->isWithinActiveHours($setting)
                && in_array($eval['topic'], $setting->allowedTopics(), true);

            if ($canSendFullAuto && $eval['reply'] !== '') {
                $sent = $this->platform->sendMessage($cid, $eval['reply'], null, 'TEXT');
                if ($sent['ok'] ?? false) {
                    if (! empty($eval['recommended_card_type']) && ! empty($eval['recommended_card_ref_id'])) {
                        $this->platform->sendMessage($cid, '', null, (string) $eval['recommended_card_type'], [
                            'product_id' => $eval['recommended_card_type'] === 'PRODUCT_CARD' ? $eval['recommended_card_ref_id'] : null,
                            'target_collaboration_id' => $eval['recommended_card_type'] === 'TARGET_COLLABORATION_CARD' ? $eval['recommended_card_ref_id'] : null,
                        ]);
                    }
                    $state->update([
                        'creator_username' => $uname,
                        'creator_im_id' => $creatorImId ?? $state->creator_im_id,
                        'last_creator_message_id' => $latestId,
                        'last_creator_message_text' => $latestText,
                        'last_creator_message_at' => now(),
                        'creator_has_replied' => true,
                        'ai_status' => AffiliateInboxAiState::STATUS_AUTO_REPLIED,
                        'draft_reply' => $eval['reply'],
                        'draft_card_type' => $eval['recommended_card_type'],
                        'draft_card_ref_id' => $eval['recommended_card_ref_id'],
                        'draft_reason' => $eval['reason'],
                        'escalation_reason' => null,
                        'last_ai_replied_at' => now(),
                        'last_ai_message_id' => (string) ($sent['message_id'] ?? ''),
                    ]);
                    $autoReplied++;

                    continue;
                }
            }

            // Default: simpan sebagai Draf Siap Kirim (Mode Semi-Otomatis atau di luar jam kirim penuh).
            $state->update([
                'creator_username' => $uname,
                'creator_im_id' => $creatorImId ?? $state->creator_im_id,
                'last_creator_message_id' => $latestId,
                'last_creator_message_text' => $latestText,
                'last_creator_message_at' => now(),
                'creator_has_replied' => true,
                'ai_status' => AffiliateInboxAiState::STATUS_DRAFT_READY,
                'draft_reply' => $eval['reply'],
                'draft_card_type' => $eval['recommended_card_type'],
                'draft_card_ref_id' => $eval['recommended_card_ref_id'],
                'draft_reason' => $eval['reason'],
                'escalation_reason' => null,
            ]);
            $drafted++;
        }

        return [
            'ok' => true,
            'scanned' => $scanned,
            'drafted' => $drafted,
            'auto_replied' => $autoReplied,
            'escalated' => $escalated,
            'message' => "Dipindai {$scanned} percakapan: {$autoReplied} dibalas otomatis, {$drafted} draf AI siap tinjau, {$escalated} perlu admin.",
        ];
    }

    /**
     * Setujui dan kirim draf balasan AI (Mode Semi-Otomatis).
     *
     * @return array<string, mixed>
     */
    public function approveDraft(
        AffiliateInboxAiState $state,
        ?string $editedReply,
        bool $sendCard,
        User $actor,
    ): array {
        $text = trim((string) ($editedReply !== null && trim($editedReply) !== '' ? $editedReply : $state->draft_reply));
        if ($text === '') {
            return ['ok' => false, 'message' => 'Isi balasan tidak boleh kosong.'];
        }

        $res = $this->platform->sendMessage($state->conversation_id, $text, $actor, 'TEXT');
        if (! ($res['ok'] ?? false)) {
            return ['ok' => false, 'message' => (string) ($res['message'] ?? 'Gagal mengirim balasan ke kreator TikTok.')];
        }

        if ($sendCard && ! empty($state->draft_card_type) && ! empty($state->draft_card_ref_id)) {
            $this->platform->sendMessage($state->conversation_id, '', $actor, (string) $state->draft_card_type, [
                'product_id' => $state->draft_card_type === 'PRODUCT_CARD' ? $state->draft_card_ref_id : null,
                'target_collaboration_id' => $state->draft_card_type === 'TARGET_COLLABORATION_CARD' ? $state->draft_card_ref_id : null,
            ]);
        }

        $state->update([
            'ai_status' => AffiliateInboxAiState::STATUS_AUTO_REPLIED,
            'draft_reply' => $text,
            'escalation_reason' => null,
            'last_ai_replied_at' => now(),
            'last_ai_message_id' => (string) ($res['message_id'] ?? ''),
        ]);

        return [
            'ok' => true,
            'message' => "Balasan ke {$state->creator_username} berhasil dikirim.",
        ];
    }

    /**
     * Jeda AI otomatis pada percakapan ketika admin/tim membalas secara manual.
     */
    public function recordHumanReplyPause(string $conversationId): void
    {
        if (! Schema::hasTable('affiliate_inbox_ai_states')) {
            return;
        }

        $setting = $this->getSetting();
        $hours = max(1, (int) $setting->human_pause_hours);

        $state = AffiliateInboxAiState::query()->where('conversation_id', $conversationId)->first();
        if ($state !== null) {
            $state->update([
                'ai_status' => AffiliateInboxAiState::STATUS_PAUSED_HUMAN,
                'paused_until' => now()->addHours($hours),
                'escalation_reason' => null,
            ]);
        }
    }

    /**
     * Evaluasi satu pesan kreator: periksa pagar eskalasi dulu, lalu siapkan balasan AI berbasis data resmi Admin + Pusat Pengetahuan.
     *
     * @param  list<array<string, mixed>>  $recentHistory
     * @return array{
     *   ok: bool,
     *   decision: 'reply'|'escalate',
     *   topic: string,
     *   reply: string,
     *   reason: string,
     *   escalation_reason: string|null,
     *   recommended_card_type: string|null,
     *   recommended_card_ref_id: string|null,
     *   provider: string
     * }
     */
    private function evaluateCreatorReply(
        AffiliateAutoChatSetting $setting,
        string $creatorName,
        string $creatorMessage,
        array $recentHistory = [],
    ): array {
        $lower = mb_strtolower($creatorMessage);

        // 1. Pagar Eskalasi Kata Kunci Wajib (ratecard, fee, endorse berbayar, komplain/rusak, retur, kontrak).
        foreach ($setting->escalationKeywords() as $kw) {
            if ($kw !== '' && str_contains($lower, $kw)) {
                return [
                    'ok' => true,
                    'decision' => 'escalate',
                    'topic' => 'eskalasi',
                    'reply' => "Halo {$creatorName}, terima kasih pesannya ya Kak. Untuk permintaan ini akan langsung ditindaklanjuti oleh tim affiliate admin kami agar informasinya akurat. Mohon ditunggu sebentar ya Kak, atau bisa juga hubungi WA tim kami di {$setting->whatsapp_contact}.",
                    'reason' => "Mengandung topik sensitif (\"{$kw}\") sehingga wajib ditangani manusia.",
                    'escalation_reason' => "Topik perlu keputusan admin manusia (terdeteksi kata kunci: \"{$kw}\").",
                    'recommended_card_type' => null,
                    'recommended_card_ref_id' => null,
                    'provider' => 'guardrail',
                ];
            }
        }

        // 2. Deteksi topik pesan kreator secara cepat dan terukur.
        $topic = match (true) {
            (bool) preg_match('/\b(daftar|form|formulir|gabung|join|link|tautan)\b/u', $lower) => 'pendaftaran',
            (bool) preg_match('/\b(komisi|persen|%|untung|cuan|fee affiliate)\b/u', $lower) => 'komisi',
            (bool) preg_match('/\b(sampel|sample|gratis|free|kirim barang|coba produk)\b/u', $lower) => 'sampel',
            (bool) preg_match('/\b(cara pakai|urutan|kulit|jerawat|berminyak|bpom|aman|kandungan)\b/u', $lower) => 'cara_pakai',
            (bool) preg_match('/\b(produk|varian|etalase|toner|cleanser|face wash|sun|hair|acne|stok)\b/u', $lower) => 'produk',
            default => 'umum',
        };

        $recommendedCardType = null;
        $recommendedCardRef = null;
        if (in_array($topic, ['sampel', 'produk', 'komisi'], true)) {
            [$recommendedCardType, $recommendedCardRef] = $this->resolveDefaultAttachment($setting);
        }

        // 3. Coba susun balasan natural via AI (Gemini/OpenAI) dengan konteks Admin + Pusat Pengetahuan (lewati di unit test).
        if (! app()->runningUnitTests()) {
            $aiRes = $this->generateReplyWithAi($setting, $creatorName, $creatorMessage, $topic, $recentHistory);
            if ($aiRes !== null) {
                if (($aiRes['escalate'] ?? false) === true) {
                    return [
                        'ok' => true,
                        'decision' => 'escalate',
                        'topic' => 'eskalasi',
                        'reply' => (string) ($aiRes['reply'] ?? ''),
                        'reason' => (string) ($aiRes['reason'] ?? 'AI mendeteksi pertanyaan di luar SOP otomatis.'),
                        'escalation_reason' => (string) ($aiRes['reason'] ?? 'Memerlukan penanganan admin manusia.'),
                        'recommended_card_type' => null,
                        'recommended_card_ref_id' => null,
                        'provider' => 'gemini',
                    ];
                }

                return [
                    'ok' => true,
                    'decision' => 'reply',
                    'topic' => $topic,
                    'reply' => (string) $aiRes['reply'],
                    'reason' => (string) ($aiRes['reason'] ?? "Topik aman ({$topic}) dijawab berdasarkan data resmi JUNSO."),
                    'escalation_reason' => null,
                    'recommended_card_type' => $recommendedCardType,
                    'recommended_card_ref_id' => $recommendedCardRef,
                    'provider' => 'gemini',
                ];
            }
        }

        // 4. Fallback deterministik berbahasa Indonesia natural (100% berbasis data input Admin/Owner, patuh BPOM).
        $cleanName = trim($creatorName) !== '' ? trim($creatorName) : 'Kak';
        $reply = match ($topic) {
            'pendaftaran' => "Halo {$cleanName}, senang sekali Kakak tertarik bergabung bersama {$setting->brand_name}! Kakak bisa langsung isi data singkat di formulir resmi kami: {$setting->form_url}. Setelah itu tim kami langsung bantu tautkan undangan kolaborasinya ya Kak.",
            'komisi' => "Halo {$cleanName}, untuk program affiliate {$setting->brand_name} saat ini berlaku {$setting->commission_summary}. Kalau Kakak sudah siap mulai, silakan isi data singkat di {$setting->form_url} atau kabari produk mana yang ingin Kakak tautkan dulu ya Kak.",
            'sampel' => "Halo {$cleanName}, terima kasih sudah menghubungi {$setting->brand_name}! {$setting->sample_policy} Boleh isi data singkat di {$setting->form_url} dan kabari produk JUNSO mana yang paling cocok dengan audiens Kakak ya.",
            'cara_pakai' => "Halo {$cleanName}, seluruh produk {$setting->brand_name} diformulasikan untuk kebutuhan perawatan kulit dan grooming pria sehari-hari serta sudah terdaftar resmi BPOM. Untuk panduan poin penjelasan produk dan bahan konten siap pakai, Kakak bisa daftar di {$setting->form_url} atau hubungi WA tim kami di {$setting->whatsapp_contact} ya Kak.",
            'produk' => "Halo {$cleanName}, produk unggulan {$setting->brand_name} mencakup perawatan wajah dan rambut khusus pria (seperti Daily Face Cleanser, Acne Toner Serum, Acne Spot Treatment, Sun Shield Spray, dan Styling Hair Cream) dengan {$setting->commission_summary}. Produk mana yang paling ingin Kakak ulas terlebih dahulu?",
            default => "Halo {$cleanName}, terima kasih sudah membalas pesan dari {$setting->brand_name}! {$setting->commission_summary}. {$setting->sample_policy} Jika ada hal spesifik yang ingin ditanyakan atau ingin langsung gabung, boleh isi tautan {$setting->form_url} atau balas di chat ini ya Kak.",
        };

        return [
            'ok' => true,
            'decision' => 'reply',
            'topic' => $topic,
            'reply' => $reply,
            'reason' => "Topik {$topic} sesuai data penawaran resmi yang diatur Admin.",
            'escalation_reason' => null,
            'recommended_card_type' => $recommendedCardType,
            'recommended_card_ref_id' => $recommendedCardRef,
            'provider' => 'rules',
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $recentHistory
     * @return array{escalate: bool, reply: string, reason: string}|null
     */
    private function generateReplyWithAi(
        AffiliateAutoChatSetting $setting,
        string $creatorName,
        string $creatorMessage,
        string $topic,
        array $recentHistory,
    ): ?array {
        try {
            $ai = $this->ai ?? app(AiInsightService::class);
            $kbContext = $this->knowledgeSnippets();
            $historyLines = [];
            foreach ($recentHistory as $h) {
                $who = ($h['sender_role'] ?? '') === 'SELLER' ? 'JUNSO' : 'Kreator';
                $historyLines[] = "{$who}: ".Str::limit((string) ($h['content'] ?? ''), 160);
            }

            $prompt = implode("\n", [
                JunsoMarketingBrain::platformCore('content_agent', false),
                '',
                "PERAN: Kamu adalah Affiliate Manager resmi {$setting->brand_name} yang membalas DM kreator di Inbox TikTok Shop Affiliate.",
                'DATA RESMI INPUT ADMIN (WAJIB DIPATUHI, JANGAN MENGARANG):',
                "- Brand: {$setting->brand_name}",
                "- Komisi: {$setting->commission_summary}",
                "- Kebijakan Sampel: {$setting->sample_policy}",
                "- Link Formulir Affiliate: {$setting->form_url}",
                "- WhatsApp Admin Affiliate: {$setting->whatsapp_contact}",
                '- Poin Program: '.($setting->offer_highlights ?: self::DEFAULT_OFFER_HIGHLIGHTS),
                $setting->extra_instructions ? "- Instruksi Khusus Admin: {$setting->extra_instructions}" : '',
                $kbContext !== '' ? "\nPUSAT PENGETAHUAN TOKO:\n{$kbContext}" : '',
                $historyLines !== [] ? "\nRIWAYAT SINGKAT:\n".implode("\n", $historyLines) : '',
                '',
                "Nama Kreator: {$creatorName}",
                "Topik terdeteksi: {$topic}",
                "Pesan terbaru kreator: \"{$creatorMessage}\"",
                '',
                'ATURAN:',
                '1. Jika kreator meminta negosiasi bayaran/ratecard khusus, endorse berbayar, komplain paket rusak/hilang, atau hal yang butuh keputusan manual di luar data resmi di atas, set "escalate": true.',
                '2. Jika aman dijawab, tulis balasan ramah, natural, singkat (maksimal 3 kalimat), Bahasa Indonesia santai namun sopan, tanpa simbol "&", patuh BPOM (dilarang klaim penyembuhan/hasil instan).',
                '3. Balas JSON murni saja: {"escalate": false, "reply": "isi balasan", "reason": "alasan singkat"}',
            ]);

            $res = $ai->promptJson($prompt, 'affiliate.auto_reply');
            if (is_array($res) && is_string($res['reply'] ?? null) && trim($res['reply']) !== '') {
                return [
                    'escalate' => (bool) ($res['escalate'] ?? false),
                    'reply' => trim((string) $res['reply']),
                    'reason' => trim((string) ($res['reason'] ?? 'Disusun AI berdasarkan data resmi JUNSO.')),
                ];
            }
        } catch (Throwable) {
        }

        return null;
    }

    private function personalizeOutreachWithAi(
        AffiliateAutoChatSetting $setting,
        string $creatorName,
        string $baseMessage,
        string $scenario,
    ): ?string {
        try {
            $ai = $this->ai ?? app(AiInsightService::class);
            $prompt = implode("\n", [
                "Kamu adalah Affiliate Manager {$setting->brand_name} di TikTok Shop Indonesia.",
                "Tulis ulang ringan pesan outreach ({$scenario}) untuk {$creatorName} agar terasa natural seperti diketik manusia dan tidak kaku seperti pesan massal.",
                'WAJIB mempertahankan semua fakta resmi berikut tanpa mengubah link, nomor WA, atau persentase komisi:',
                "Pesan dasar:\n{$baseMessage}",
                $setting->extra_instructions ? "Catatan gaya bahasa Admin: {$setting->extra_instructions}" : '',
                'Aturan: maksimal 4 kalimat, sopan, tanpa klaim medis/instan BPOM, tanpa emoji berlebihan, tanpa simbol "&".',
                'Balas JSON murni: {"message": "..."}',
            ]);
            $res = $ai->promptJson($prompt, 'affiliate.auto_chat_personalize');
            if (is_array($res) && is_string($res['message'] ?? null) && trim($res['message']) !== '') {
                return trim((string) $res['message']);
            }
        } catch (Throwable) {
        }

        return null;
    }

    private function isWithinActiveHours(AffiliateAutoChatSetting $setting): bool
    {
        $nowWib = CarbonImmutable::now(self::TZ)->format('H:i');
        $start = $setting->active_hours_start ?: '09:00';
        $end = $setting->active_hours_end ?: '20:00';

        return $nowWib >= $start && $nowWib <= $end;
    }

    /** @return array{0: string|null, 1: string|null} */
    private function resolveDefaultAttachment(AffiliateAutoChatSetting $setting): array
    {
        if ($setting->attach_card_type === 'product' && ! empty($setting->default_product_id)) {
            return ['PRODUCT_CARD', (string) $setting->default_product_id];
        }
        if ($setting->attach_card_type === 'target_collaboration' && ! empty($setting->default_target_collaboration_id)) {
            return ['TARGET_COLLABORATION_CARD', (string) $setting->default_target_collaboration_id];
        }

        return [null, null];
    }

    private function resolveProductTitle(?string $productId): string
    {
        $pid = trim((string) ($productId ?? ''));
        if ($pid !== '' && Schema::hasTable('channel_listings')) {
            $channel = Channel::query()->where('code', ChannelCode::TikTok->value)->where('is_active', true)->first();
            if ($channel !== null) {
                $listing = ChannelListing::query()
                    ->where('channel_id', $channel->id)
                    ->where('external_product_id', $pid)
                    ->first(['external_name']);
                if ($listing !== null && trim((string) $listing->external_name) !== '') {
                    return trim((string) $listing->external_name);
                }
            }
        }

        return 'produk unggulan JUNSO';
    }

    private function knowledgeSnippets(): string
    {
        if (! Schema::hasTable('knowledge_entries')) {
            return '';
        }

        return KnowledgeEntry::query()
            ->where('is_active', true)
            ->orderByDesc('updated_at')
            ->limit(6)
            ->get(['title', 'content'])
            ->map(static fn (KnowledgeEntry $k): string => '- '.$k->title.': '.Str::limit(preg_replace('/\s+/', ' ', (string) $k->content) ?? '', 180))
            ->implode("\n");
    }

    /** @return array<string, mixed> */
    private function defaultSettingAttributes(): array
    {
        return [
            'channel_code' => 'tiktok',
            'brand_name' => 'JUNSO STORE',
            'form_url' => 'https://crm.junso.id/f/affiliate-junso',
            'whatsapp_contact' => '+62 851-2805-7003',
            'commission_summary' => 'Komisi hingga 15% per produk melalui TikTok Shop',
            'sample_policy' => 'Sampel gratis tersedia untuk kreator aktif yang mengisi formulir dan mengajukan lewat TikTok Shop.',
            'offer_highlights' => self::DEFAULT_OFFER_HIGHLIGHTS,
            'template_outreach' => self::DEFAULT_OUTREACH_TEMPLATE,
            'template_followup' => self::DEFAULT_FOLLOWUP_TEMPLATE,
            'template_sample_reminder' => self::DEFAULT_SAMPLE_REMINDER_TEMPLATE,
            'attach_card_type' => 'none',
            'ai_personalize_outreach' => true,
            'outreach_enabled' => false,
            'auto_reply_enabled' => false,
            'auto_reply_mode' => AffiliateAutoChatSetting::MODE_SEMI_AUTO,
            'daily_outreach_limit' => 30,
            'max_initial_messages' => 3,
            'followup_delay_days' => 3,
            'human_pause_hours' => 24,
            'active_hours_start' => '09:00',
            'active_hours_end' => '20:00',
            'allowed_topics_json' => AffiliateAutoChatSetting::DEFAULT_TOPICS,
            'escalation_keywords_json' => AffiliateAutoChatSetting::DEFAULT_ESCALATION_KEYWORDS,
        ];
    }
}
