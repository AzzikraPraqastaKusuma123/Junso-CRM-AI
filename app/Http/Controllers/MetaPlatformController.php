<?php

namespace App\Http\Controllers;

use App\Services\Social\MetaConversionsService;
use App\Services\Social\MetaPlatformSuiteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Endpoint JSON untuk Pusat Kendali Lengkap Ekosistem Meta (Instagram, Facebook Page,
 * Threads, Moderasi Komentar, Inbox DM, Meta Ads, dan Meta Conversions API CAPI).
 *
 * Isolasi privasi keuangan ketat: angka Rupiah (Spend, ROAS, CPA, CPC, CPM, budget)
 * HANYA ditampilkan untuk Owner (`canViewFinancialReports() === true`).
 */
class MetaPlatformController extends Controller
{
    public function syncFeeds(Request $request, MetaPlatformSuiteService $meta): JsonResponse
    {
        $res = $meta->syncOrganicFeeds($request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function analytics(Request $request, MetaPlatformSuiteService $meta): JsonResponse
    {
        $days = max(7, min(30, $request->integer('days', 30)));

        return response()->json($meta->accountAnalytics($days));
    }

    public function diagnoseContent(Request $request, MetaPlatformSuiteService $meta): JsonResponse
    {
        $days = max(7, min(30, $request->integer('days', 30)));

        return response()->json($meta->diagnoseContent($days));
    }

    public function comments(Request $request, MetaPlatformSuiteService $meta): JsonResponse
    {
        $platform = strtolower(trim((string) $request->query('platform', 'all')));
        if (! in_array($platform, ['all', 'instagram', 'facebook'], true)) {
            $platform = 'all';
        }

        return response()->json($meta->listComments($platform));
    }

    public function replyComment(
        Request $request,
        string $commentId,
        MetaPlatformSuiteService $meta,
    ): JsonResponse {
        $validated = $request->validate([
            'platform' => ['required', 'in:instagram,facebook'],
            'message' => ['required', 'string', 'min:1', 'max:1000'],
        ]);

        $res = $meta->replyComment($validated['platform'], $commentId, $validated['message'], $request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function hideComment(
        Request $request,
        string $commentId,
        MetaPlatformSuiteService $meta,
    ): JsonResponse {
        $validated = $request->validate([
            'platform' => ['required', 'in:instagram,facebook'],
            'hide' => ['required', 'boolean'],
        ]);

        $res = $meta->hideComment($validated['platform'], $commentId, (bool) $validated['hide'], $request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function aiReplyComment(Request $request, MetaPlatformSuiteService $meta): JsonResponse
    {
        $validated = $request->validate([
            'text' => ['required', 'string', 'max:1500'],
            'post_caption' => ['nullable', 'string', 'max:500'],
        ]);

        return response()->json($meta->draftAiSocialReply($validated['text'], 'comment', $validated['post_caption'] ?? null));
    }

    public function inboxConversations(Request $request, MetaPlatformSuiteService $meta): JsonResponse
    {
        $platform = strtolower(trim((string) $request->query('platform', 'all')));
        if (! in_array($platform, ['all', 'instagram', 'messenger'], true)) {
            $platform = 'all';
        }

        return response()->json($meta->listInboxConversations($platform));
    }

    public function inboxMessages(string $conversationId, MetaPlatformSuiteService $meta): JsonResponse
    {
        return response()->json($meta->listInboxMessages($conversationId));
    }

    public function sendInboxMessage(Request $request, MetaPlatformSuiteService $meta): JsonResponse
    {
        $validated = $request->validate([
            'platform' => ['required', 'in:instagram,messenger'],
            'recipient_id' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9_.-]{1,120}$/'],
            'content' => ['required', 'string', 'min:1', 'max:1500'],
        ]);

        $res = $meta->sendInboxMessage($validated['platform'], $validated['recipient_id'], $validated['content'], $request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function aiReplyDm(Request $request, MetaPlatformSuiteService $meta): JsonResponse
    {
        $validated = $request->validate([
            'text' => ['required', 'string', 'max:1500'],
            'sender_name' => ['nullable', 'string', 'max:120'],
        ]);

        return response()->json($meta->draftAiSocialReply($validated['text'], 'dm', $validated['sender_name'] ?? null));
    }

    public function saveInboxCustomer(Request $request, MetaPlatformSuiteService $meta): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'platform' => ['required', 'in:instagram,messenger'],
            'username' => ['nullable', 'string', 'max:80'],
            'phone' => ['nullable', 'string', 'max:40'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        return response()->json($meta->saveInboxContactToCrm($validated, $request->user()));
    }

    public function adsOverview(Request $request, MetaPlatformSuiteService $meta): JsonResponse
    {
        $days = max(7, min(30, $request->integer('days', 30)));
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;

        return response()->json($meta->adsOverview($days, $canViewFinancials));
    }

    public function diagnoseAds(Request $request, MetaPlatformSuiteService $meta): JsonResponse
    {
        $days = max(7, min(30, $request->integer('days', 30)));
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;

        $res = $meta->diagnoseAds($days, $canViewFinancials);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function toggleCampaignStatus(
        Request $request,
        string $campaignId,
        MetaPlatformSuiteService $meta,
    ): JsonResponse {
        $validated = $request->validate([
            'status' => ['required', 'in:ACTIVE,PAUSED'],
        ]);

        $res = $meta->toggleCampaignStatus($campaignId, $validated['status'], $request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function capiStatus(MetaConversionsService $capi): JsonResponse
    {
        return response()->json($capi->status());
    }

    public function syncCapi(Request $request, MetaConversionsService $capi): JsonResponse
    {
        $days = max(1, min(30, $request->integer('days', 7)));
        $res = $capi->syncRecentPaidOrders($days, $request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function testCapi(Request $request, MetaConversionsService $capi): JsonResponse
    {
        $res = $capi->sendTestEvent($request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }
}
