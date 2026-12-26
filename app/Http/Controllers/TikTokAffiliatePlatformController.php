<?php

namespace App\Http\Controllers;

use App\Services\AffiliateFormService;
use App\Services\TikTokAffiliatePlatformService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Endpoint JSON untuk pusat kendali resmi TikTok Shop Affiliate Seller Platform di `/affiliates`:
 * - Open Collaboration (daftar, tambah/ubah komisi, hapus produk) — ubah/hapus khusus Owner dan Administrator
 * - Target Collaboration (daftar, buat kampanye undangan kreator) — buat khusus Owner dan Administrator
 * - Sample Applications (daftar, setujui/tolak pengajuan sampel) — Owner, Administrator, Karyawan
 * - Creator Marketplace Discovery (cari kreator dan simpan ke CRM) — Owner, Administrator, Karyawan
 * - Affiliate Inbox Chat (daftar percakapan, baca pesan, mulai chat, kirim balasan) — Owner, Administrator, Karyawan
 *
 * Isolasi keuangan ketat: GMV dan nominal Rupiah HANYA ditampilkan bila `$user->canViewFinancialReports()` (khusus Owner).
 */
class TikTokAffiliatePlatformController extends Controller
{
    public function bootstrap(TikTokAffiliatePlatformService $platform): JsonResponse
    {
        return response()->json($platform->platformBootstrap());
    }

    public function liveCounts(Request $request, TikTokAffiliatePlatformService $platform): JsonResponse
    {
        return response()->json($platform->livePlatformCounts($request->boolean('fresh')));
    }

    public function openCollaborations(Request $request, TikTokAffiliatePlatformService $platform): JsonResponse
    {
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;
        $search = trim((string) $request->query('search', ''));

        return response()->json($platform->listOpenCollaborations($search !== '' ? $search : null, $canViewFinancials));
    }

    public function saveOpenCollaboration(Request $request, TikTokAffiliatePlatformService $platform): JsonResponse
    {
        $validated = $request->validate([
            'product_id' => ['required', 'string', 'max:64', 'regex:/^[0-9A-Za-z_\-]+$/'],
            'commission_percent' => ['required', 'numeric', 'min:1', 'max:80'],
            'require_approval' => ['nullable', 'boolean'],
        ], [
            'product_id.required' => 'Pilih produk TikTok Shop JUNSO terlebih dahulu.',
            'commission_percent.min' => 'Komisi Open Collaboration minimal 1%.',
            'commission_percent.max' => 'Komisi Open Collaboration maksimal 80%.',
        ]);

        $res = $platform->saveOpenCollaboration(
            productId: (string) $validated['product_id'],
            commissionPercent: (float) $validated['commission_percent'],
            requireApproval: (bool) ($validated['require_approval'] ?? false),
            actor: $request->user(),
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function deleteOpenCollaboration(
        Request $request,
        string $productId,
        TikTokAffiliatePlatformService $platform,
    ): JsonResponse {
        if (! preg_match('/^[0-9A-Za-z_\-]{1,64}$/', $productId)) {
            return response()->json(['ok' => false, 'message' => 'ID produk tidak valid.'], 422);
        }

        $res = $platform->removeOpenCollaboration($productId, $request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function openSampleRules(Request $request, TikTokAffiliatePlatformService $platform): JsonResponse
    {
        $rawIds = trim((string) $request->query('product_ids', ''));
        $ids = $rawIds !== '' ? array_values(array_filter(array_map('trim', explode(',', $rawIds)))) : [];

        return response()->json($platform->openSampleRules($ids));
    }

    public function saveOpenSampleRule(Request $request, TikTokAffiliatePlatformService $platform): JsonResponse
    {
        $validated = $request->validate([
            'product_id' => ['required', 'string', 'max:64', 'regex:/^[0-9A-Za-z_\-]+$/'],
            'sample_quota' => ['required', 'integer', 'min:0', 'max:9999'],
            'is_sample_time_unlimited' => ['nullable', 'boolean'],
            'min_follower_count' => ['nullable', 'integer', 'min:0'],
            'min_avg_video_views' => ['nullable', 'integer', 'min:0'],
            'predicted_fulfillment_rank' => ['nullable', 'string', 'max:40'],
            'refundable_enabled' => ['nullable', 'boolean'],
            'refundable_min_sales' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);

        $res = $platform->saveOpenSampleRule($validated, $request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function openCreatorContent(Request $request, TikTokAffiliatePlatformService $platform): JsonResponse
    {
        $productId = trim((string) $request->query('product_id', ''));
        if (! preg_match('/^[0-9A-Za-z_\-]{1,64}$/', $productId)) {
            return response()->json(['ok' => false, 'message' => 'ID produk tidak valid.', 'creators' => [], 'total_count' => 0], 422);
        }

        return response()->json($platform->openCreatorContent($productId));
    }

    public function removeOpenCreator(
        Request $request,
        string $openCollaborationId,
        TikTokAffiliatePlatformService $platform,
    ): JsonResponse {
        if (! preg_match('/^[0-9A-Za-z_\-]{1,80}$/', $openCollaborationId)) {
            return response()->json(['ok' => false, 'message' => 'ID Open Collaboration tidak valid.'], 422);
        }

        $validated = $request->validate([
            'creator_open_id' => ['required', 'string', 'max:128'],
            'product_id' => ['nullable', 'string', 'max:64'],
        ]);

        $res = $platform->removeOpenCreator(
            openCollaborationId: $openCollaborationId,
            creatorOpenId: (string) $validated['creator_open_id'],
            productId: (string) ($validated['product_id'] ?? ''),
            actor: $request->user(),
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function targetCollaborations(Request $request, TikTokAffiliatePlatformService $platform): JsonResponse
    {
        $status = strtoupper(trim((string) $request->query('status', 'ONGOING')));
        $keyword = trim((string) $request->query('keyword', ''));
        $freeSample = strtoupper(trim((string) $request->query('free_sample', 'ALL')));

        return response()->json($platform->listTargetCollaborations(
            status: $status,
            keyword: $keyword !== '' ? $keyword : null,
            freeSampleSetting: $freeSample,
        ));
    }

    public function targetCollaborationDetail(
        string $collaborationId,
        TikTokAffiliatePlatformService $platform,
    ): JsonResponse {
        if (! preg_match('/^[0-9A-Za-z_\-]{1,80}$/', $collaborationId)) {
            return response()->json(['ok' => false, 'message' => 'ID Target Collaboration tidak valid.', 'detail' => null], 422);
        }

        return response()->json($platform->targetCollaborationDetail($collaborationId));
    }

    public function updateTargetCollaboration(
        Request $request,
        string $collaborationId,
        TikTokAffiliatePlatformService $platform,
    ): JsonResponse {
        if (! preg_match('/^[0-9A-Za-z_\-]{1,80}$/', $collaborationId)) {
            return response()->json(['ok' => false, 'message' => 'ID Target Collaboration tidak valid.'], 422);
        }

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'min:3', 'max:120'],
            'end_date' => ['nullable', 'date'],
            'message' => ['nullable', 'string', 'max:500'],
            'has_free_sample' => ['nullable', 'boolean'],
            'is_sample_approval_exempt' => ['nullable', 'boolean'],
            'products' => ['nullable', 'array', 'max:30'],
            'products.*.product_id' => ['required_with:products', 'string', 'max:64'],
            'products.*.commission_percent' => ['required_with:products', 'numeric', 'min:1', 'max:80'],
            'creators' => ['nullable', 'array', 'max:50'],
            'creators.*' => ['string', 'max:100'],
        ]);

        $res = $platform->updateTargetCollaboration($collaborationId, $validated, $request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function deleteTargetCollaboration(
        Request $request,
        string $collaborationId,
        TikTokAffiliatePlatformService $platform,
    ): JsonResponse {
        if (! preg_match('/^[0-9A-Za-z_\-]{1,80}$/', $collaborationId)) {
            return response()->json(['ok' => false, 'message' => 'ID Target Collaboration tidak valid.'], 422);
        }

        $res = $platform->deleteTargetCollaboration($collaborationId, $request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function generateTargetLink(
        string $collaborationId,
        TikTokAffiliatePlatformService $platform,
    ): JsonResponse {
        if (! preg_match('/^[0-9A-Za-z_\-]{1,80}$/', $collaborationId)) {
            return response()->json(['ok' => false, 'link' => null, 'message' => 'ID Target Collaboration tidak valid.'], 422);
        }

        $res = $platform->generateTargetCollaborationLink($collaborationId);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function createTargetCollaboration(Request $request, TikTokAffiliatePlatformService $platform): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'message' => ['nullable', 'string', 'max:500'],
            'has_free_sample' => ['nullable', 'boolean'],
            'is_sample_approval_exempt' => ['nullable', 'boolean'],
            'products' => ['required', 'array', 'min:1', 'max:30'],
            'products.*.product_id' => ['required', 'string', 'max:64'],
            'products.*.commission_percent' => ['required', 'numeric', 'min:1', 'max:80'],
            'creators' => ['nullable', 'array', 'max:50'],
            'creators.*' => ['string', 'max:100'],
        ], [
            'name.required' => 'Nama kampanye Target Collaboration wajib diisi.',
            'products.required' => 'Pilih minimal 1 produk JUNSO untuk kampanye ini.',
            'end_date.after_or_equal' => 'Tanggal berakhir harus sama atau setelah tanggal mulai.',
        ]);

        $res = $platform->createTargetCollaboration($validated, $request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function sampleApplications(Request $request, TikTokAffiliatePlatformService $platform): JsonResponse
    {
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;
        $status = trim((string) $request->query('status', 'ALL'));

        return response()->json($platform->listSampleApplications($status, $canViewFinancials));
    }

    public function reviewSampleApplication(
        Request $request,
        string $applicationId,
        TikTokAffiliatePlatformService $platform,
    ): JsonResponse {
        if (! preg_match('/^[0-9A-Za-z_\-]{1,80}$/', $applicationId)) {
            return response()->json(['ok' => false, 'message' => 'ID pengajuan sampel tidak valid.'], 422);
        }

        $validated = $request->validate([
            'decision' => ['required', 'in:APPROVE,REJECT'],
            'reject_reason' => ['nullable', 'string', 'max:200'],
        ]);

        $res = $platform->reviewSampleApplication(
            applicationId: $applicationId,
            decision: (string) $validated['decision'],
            rejectReason: isset($validated['reject_reason']) ? (string) $validated['reject_reason'] : null,
            actor: $request->user(),
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function sampleFulfillments(
        string $applicationId,
        TikTokAffiliatePlatformService $platform,
    ): JsonResponse {
        if (! preg_match('/^[0-9A-Za-z_\-]{1,80}$/', $applicationId)) {
            return response()->json(['ok' => false, 'message' => 'ID pengajuan sampel tidak valid.', 'fulfillments' => []], 422);
        }

        return response()->json($platform->sampleApplicationFulfillments($applicationId));
    }

    public function discoverCreators(Request $request, TikTokAffiliatePlatformService $platform): JsonResponse
    {
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;
        $keyword = trim((string) $request->query('keyword', ''));
        $minFollowers = $request->filled('min_followers') ? max(0, $request->integer('min_followers')) : null;
        $filters = [
            'gender' => trim((string) $request->query('gender', '')) ?: null,
            'age_segment' => trim((string) $request->query('age_segment', '')) ?: null,
            'sort_by' => trim((string) $request->query('sort_by', '')) ?: null,
            'page_token' => trim((string) $request->query('page_token', '')) ?: null,
            'search_key' => trim((string) $request->query('search_key', '')) ?: null,
        ];

        return response()->json($platform->discoverCreators($keyword, $minFollowers, $canViewFinancials, $filters));
    }

    public function creatorPerformance(
        Request $request,
        string $creatorUserId,
        TikTokAffiliatePlatformService $platform,
    ): JsonResponse {
        if (! preg_match('/^[0-9A-Za-z_\-]{1,128}$/', $creatorUserId)) {
            return response()->json(['ok' => false, 'message' => 'ID kreator tidak valid.', 'creator' => null], 422);
        }

        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;

        return response()->json($platform->creatorPerformance($creatorUserId, $canViewFinancials));
    }

    public function importDiscoveredCreator(
        Request $request,
        TikTokAffiliatePlatformService $platform,
        AffiliateFormService $formService,
    ): JsonResponse {
        $validated = $request->validate([
            'username' => ['required', 'string', 'max:80'],
            'nickname' => ['nullable', 'string', 'max:120'],
            'creator_open_id' => ['nullable', 'string', 'max:120'],
            'creator_user_id' => ['nullable', 'string', 'max:120'],
            'avatar_url' => ['nullable', 'string', 'max:500'],
            'creator_level' => ['nullable', 'integer', 'min:0', 'max:100'],
            'followers' => ['nullable', 'integer', 'min:0'],
            'avg_video_views' => ['nullable', 'integer', 'min:0'],
            'avg_live_views' => ['nullable', 'integer', 'min:0'],
            'gmv' => ['nullable', 'integer', 'min:0'],
        ]);

        $res = $platform->importDiscoveredCreator($validated, $formService, $request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function conversations(Request $request, TikTokAffiliatePlatformService $platform): JsonResponse
    {
        $status = strtoupper(trim((string) $request->query('status', 'ALL')));
        if (! in_array($status, ['ALL', 'UNREAD', 'UNREPLIED'], true)) {
            $status = 'ALL';
        }
        $search = trim((string) $request->query('search', ''));
        $fresh = $request->boolean('fresh');

        return response()->json($platform->listConversations(
            status: $status,
            search: $search !== '' ? $search : null,
            fresh: $fresh,
        ));
    }

    public function hydrateConversationPreviews(Request $request, TikTokAffiliatePlatformService $platform): JsonResponse
    {
        $validated = $request->validate([
            'conversation_ids' => ['required', 'array', 'min:1', 'max:20'],
            'conversation_ids.*' => ['string', 'max:120'],
            'force' => ['nullable', 'boolean'],
        ]);

        return response()->json($platform->hydrateConversationPreviews(
            conversationIds: array_values(array_map('strval', $validated['conversation_ids'])),
            force: (bool) ($validated['force'] ?? false),
        ));
    }

    public function startConversation(Request $request, TikTokAffiliatePlatformService $platform): JsonResponse
    {
        $validated = $request->validate([
            'creator' => ['required', 'string', 'max:120'],
        ], [
            'creator.required' => 'Pilih atau ketik @username kreator terlebih dahulu.',
        ]);

        $res = $platform->startConversation((string) $validated['creator']);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function conversationMessages(
        Request $request,
        string $conversationId,
        TikTokAffiliatePlatformService $platform,
    ): JsonResponse {
        if (! preg_match('/^[0-9A-Za-z_\-]{1,120}$/', $conversationId)) {
            return response()->json(['ok' => false, 'message' => 'ID percakapan tidak valid.', 'messages' => []], 422);
        }

        $pageToken = trim((string) $request->query('page_token', ''));
        $creatorImId = trim((string) $request->query('creator_im_id', ''));

        return response()->json($platform->listConversationMessages(
            conversationId: $conversationId,
            pageToken: $pageToken !== '' ? $pageToken : null,
            creatorImId: $creatorImId !== '' ? $creatorImId : null,
        ));
    }

    public function sendMessage(
        Request $request,
        string $conversationId,
        TikTokAffiliatePlatformService $platform,
    ): JsonResponse {
        if (! preg_match('/^[0-9A-Za-z_\-]{1,120}$/', $conversationId)) {
            return response()->json(['ok' => false, 'message' => 'ID percakapan tidak valid.'], 422);
        }

        $validated = $request->validate([
            'type' => ['nullable', 'in:TEXT,PRODUCT_CARD,TARGET_COLLABORATION,TARGET_COLLABORATION_CARD'],
            'content' => ['required_without_all:product_id,target_collaboration_id', 'nullable', 'string', 'max:1000'],
            'product_id' => ['nullable', 'string', 'max:64'],
            'target_collaboration_id' => ['nullable', 'string', 'max:80'],
        ], [
            'content.required_without_all' => 'Tulis isi pesan atau pilih kartu produk/kolaborasi terlebih dahulu.',
        ]);

        $type = strtoupper((string) ($validated['type'] ?? 'TEXT'));
        $res = $platform->sendMessage(
            conversationId: $conversationId,
            content: (string) ($validated['content'] ?? ''),
            actor: $request->user(),
            type: $type,
            cardData: [
                'product_id' => $validated['product_id'] ?? null,
                'target_collaboration_id' => $validated['target_collaboration_id'] ?? null,
            ],
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function markConversationRead(
        string $conversationId,
        TikTokAffiliatePlatformService $platform,
    ): JsonResponse {
        if (! preg_match('/^[0-9A-Za-z_\-]{1,120}$/', $conversationId)) {
            return response()->json(['ok' => false, 'message' => 'ID percakapan tidak valid.'], 422);
        }

        return response()->json($platform->markConversationRead($conversationId));
    }

    public function draftAiInboxReply(Request $request, TikTokAffiliatePlatformService $platform): JsonResponse
    {
        $validated = $request->validate([
            'creator_name' => ['nullable', 'string', 'max:120'],
            'last_message' => ['nullable', 'string', 'max:1000'],
            'goal' => ['nullable', 'in:reply,outreach'],
        ]);

        return response()->json($platform->draftAiInboxReply(
            creatorName: (string) ($validated['creator_name'] ?? 'Kak'),
            lastMessage: (string) ($validated['last_message'] ?? ''),
            goal: (string) ($validated['goal'] ?? 'reply'),
        ));
    }

    public function affiliateOrders(Request $request, TikTokAffiliatePlatformService $platform): JsonResponse
    {
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;
        $status = strtoupper(trim((string) $request->query('status', 'ALL')));
        $search = trim((string) $request->query('search', ''));

        return response()->json($platform->listAffiliateOrders($status, $search, $canViewFinancials));
    }

    public function syncAffiliateOrders(Request $request, TikTokAffiliatePlatformService $platform): JsonResponse
    {
        $res = $platform->syncAffiliateOrders($request->user());

        return response()->json($res, ($res['ok'] ?? false) ? 200 : 422);
    }
}
