<?php

namespace App\Http\Controllers;

use App\Models\AffiliateAutoChatJob;
use App\Models\AffiliateInboxAiState;
use App\Models\User;
use App\Services\AffiliateAutoChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Panel Input Data, Template, Simulasi, Antrean Auto-Chat, dan AI Auto-Reply Inbox Kreator TikTok.
 *
 * Kontrol Akses:
 * - Administrator dan Owner: akses penuh langsung.
 * - Karyawan: hanya baca status dan klik "Minta Akses" (`affiliate.auto_chat`); seluruh aksi ubah/kirim
 *   dilindungi middleware `permission:affiliate.auto_chat,owner,administrator`.
 */
class AffiliateAutoChatController extends Controller
{
    public function index(Request $request, AffiliateAutoChatService $service): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('affiliates/auto-chat', [
            'payload' => $service->dashboardPayload($user),
        ]);
    }

    public function data(Request $request, AffiliateAutoChatService $service): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'ok' => true,
            ...$service->dashboardPayload($user),
        ]);
    }

    public function inboxStates(AffiliateAutoChatService $service): JsonResponse
    {
        $setting = $service->getSetting();

        return response()->json([
            'ok' => true,
            'auto_reply_enabled' => (bool) $setting->auto_reply_enabled,
            'auto_reply_mode' => (string) $setting->auto_reply_mode,
            'outreach_enabled' => (bool) $setting->outreach_enabled,
            'states' => $service->inboxAiStateMap(),
        ]);
    }

    public function updateSettings(Request $request, AffiliateAutoChatService $service): JsonResponse
    {
        $validated = $request->validate([
            'brand_name' => ['required', 'string', 'min:2', 'max:120'],
            'form_url' => ['required', 'url:http,https', 'max:300'],
            'whatsapp_contact' => ['required', 'string', 'max:60'],
            'commission_summary' => ['required', 'string', 'max:255'],
            'sample_policy' => ['required', 'string', 'max:500'],
            'offer_highlights' => ['nullable', 'string', 'max:2000'],
            'default_product_id' => ['nullable', 'string', 'max:80'],
            'default_target_collaboration_id' => ['nullable', 'string', 'max:80'],
            'extra_instructions' => ['nullable', 'string', 'max:1500'],
            'template_outreach' => ['required', 'string', 'min:10', 'max:1000'],
            'template_followup' => ['required', 'string', 'min:10', 'max:1000'],
            'template_sample_reminder' => ['required', 'string', 'min:10', 'max:1000'],
            'attach_card_type' => ['nullable', 'in:none,product,target_collaboration'],
            'ai_personalize_outreach' => ['nullable', 'boolean'],
            'outreach_enabled' => ['nullable', 'boolean'],
            'auto_reply_enabled' => ['nullable', 'boolean'],
            'auto_reply_mode' => ['nullable', 'in:semi_auto,full_auto'],
            'daily_outreach_limit' => ['required', 'integer', 'min:1', 'max:150'],
            'max_initial_messages' => ['required', 'integer', 'min:1', 'max:5'],
            'followup_delay_days' => ['nullable', 'integer', 'min:1', 'max:14'],
            'human_pause_hours' => ['required', 'integer', 'min:1', 'max:168'],
            'active_hours_start' => ['required', 'regex:/^\d{2}:\d{2}$/'],
            'active_hours_end' => ['required', 'regex:/^\d{2}:\d{2}$/'],
            'allowed_topics_json' => ['nullable', 'array'],
            'allowed_topics_json.*' => ['string', 'max:40'],
            'escalation_keywords_json' => ['nullable', 'array'],
            'escalation_keywords_json.*' => ['string', 'max:60'],
        ], [
            'max_initial_messages.max' => 'Batas pesan awal TikTok maksimal 5 pesan sebelum kreator membalas.',
            'daily_outreach_limit.max' => 'Batas aman pengiriman maksimal 150 kreator per hari.',
        ]);

        /** @var User $user */
        $user = $request->user();
        $service->updateSetting($validated, $user);

        return response()->json([
            'ok' => true,
            'message' => 'Data penawaran, template, dan aturan AI Auto-Chat berhasil disimpan.',
            'payload' => $service->dashboardPayload($user),
        ]);
    }

    public function simulateOutreach(Request $request, AffiliateAutoChatService $service): JsonResponse
    {
        $validated = $request->validate([
            'creator_name' => ['nullable', 'string', 'max:80'],
            'scenario' => ['nullable', 'in:outreach,followup,sample_reminder'],
            'custom_template' => ['nullable', 'string', 'max:1000'],
        ]);

        return response()->json($service->simulateOutreach(
            creatorName: trim((string) ($validated['creator_name'] ?? '')) ?: '@contoh_kreator',
            scenario: (string) ($validated['scenario'] ?? 'outreach'),
            customTemplate: isset($validated['custom_template']) ? (string) $validated['custom_template'] : null,
        ));
    }

    public function simulateReply(Request $request, AffiliateAutoChatService $service): JsonResponse
    {
        $validated = $request->validate([
            'creator_name' => ['nullable', 'string', 'max:80'],
            'message' => ['required', 'string', 'min:2', 'max:1000'],
        ], [
            'message.required' => 'Ketik contoh pesan dari kreator untuk menguji simulasi AI.',
        ]);

        return response()->json($service->simulateAutoReply(
            creatorName: trim((string) ($validated['creator_name'] ?? '')) ?: '@contoh_kreator',
            sampleCreatorMessage: (string) $validated['message'],
        ));
    }

    public function enqueue(Request $request, AffiliateAutoChatService $service): JsonResponse
    {
        $validated = $request->validate([
            'creators' => ['required', 'array', 'min:1', 'max:100'],
            'creators.*' => ['string', 'max:100'],
            'scenario' => ['nullable', 'in:outreach,followup,sample_reminder'],
            'custom_template' => ['nullable', 'string', 'max:1000'],
            'card_type' => ['nullable', 'in:default,none,PRODUCT_CARD,TARGET_COLLABORATION_CARD'],
            'card_ref_id' => ['nullable', 'string', 'max:100'],
        ], [
            'creators.required' => 'Pilih atau ketik minimal 1 @username kreator TikTok.',
        ]);

        /** @var User $user */
        $user = $request->user();
        $res = $service->enqueueOutreachBatch(
            creators: array_values(array_map('strval', $validated['creators'])),
            scenario: (string) ($validated['scenario'] ?? 'outreach'),
            customTemplate: isset($validated['custom_template']) ? (string) $validated['custom_template'] : null,
            cardType: isset($validated['card_type']) ? (string) $validated['card_type'] : 'default',
            cardRefId: isset($validated['card_ref_id']) ? (string) $validated['card_ref_id'] : null,
            actor: $user,
        );

        return response()->json([
            ...$res,
            'payload' => $service->dashboardPayload($user),
        ], $res['ok'] ? 200 : 422);
    }

    public function processQueue(Request $request, AffiliateAutoChatService $service): JsonResponse
    {
        $validated = $request->validate([
            'max' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $res = $service->processQueue(
            maxPerRun: (int) ($validated['max'] ?? 5),
            manualTrigger: true,
            actor: $user,
        );

        return response()->json([
            ...$res,
            'payload' => $service->dashboardPayload($user),
        ]);
    }

    public function cancelJob(Request $request, AffiliateAutoChatJob $job, AffiliateAutoChatService $service): JsonResponse
    {
        if ($job->status !== AffiliateAutoChatJob::STATUS_QUEUED) {
            return response()->json(['ok' => false, 'message' => 'Hanya antrean berstatus Menunggu yang bisa dibatalkan.'], 422);
        }

        $job->update(['status' => AffiliateAutoChatJob::STATUS_CANCELLED]);

        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'ok' => true,
            'message' => "Antrean untuk {$job->creator_username} dibatalkan.",
            'payload' => $service->dashboardPayload($user),
        ]);
    }

    public function scanInbox(Request $request, AffiliateAutoChatService $service): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $res = $service->scanAndAutoReplyInbox(manualTrigger: true);

        return response()->json([
            ...$res,
            'payload' => $service->dashboardPayload($user),
        ]);
    }

    public function approveDraft(Request $request, AffiliateInboxAiState $state, AffiliateAutoChatService $service): JsonResponse
    {
        $validated = $request->validate([
            'reply' => ['nullable', 'string', 'max:1000'],
            'send_card' => ['nullable', 'boolean'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $res = $service->approveDraft(
            state: $state,
            editedReply: isset($validated['reply']) ? (string) $validated['reply'] : null,
            sendCard: (bool) ($validated['send_card'] ?? false),
            actor: $user,
        );

        return response()->json([
            ...$res,
            'payload' => $service->dashboardPayload($user),
        ], $res['ok'] ? 200 : 422);
    }

    public function dismissState(Request $request, AffiliateInboxAiState $state, AffiliateAutoChatService $service): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'in:resolve,dismiss,resume'],
        ]);

        if ($validated['action'] === 'resume') {
            $state->update([
                'ai_status' => AffiliateInboxAiState::STATUS_IDLE,
                'paused_until' => null,
                'escalation_reason' => null,
            ]);
            $msg = "Auto-Reply AI untuk {$state->creator_username} diaktifkan kembali.";
        } else {
            $state->update([
                'ai_status' => AffiliateInboxAiState::STATUS_IDLE,
                'draft_reply' => null,
                'escalation_reason' => null,
            ]);
            $msg = "Status AI untuk {$state->creator_username} ditandai selesai.";
        }

        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'ok' => true,
            'message' => $msg,
            'payload' => $service->dashboardPayload($user),
        ]);
    }
}
