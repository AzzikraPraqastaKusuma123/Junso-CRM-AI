<?php

namespace App\Http\Controllers;

use App\Services\OmnichannelCsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OmnichannelCsController extends Controller
{
    public function tiktokConversations(OmnichannelCsService $cs): JsonResponse
    {
        return response()->json($cs->listTikTokConversations());
    }

    public function tiktokMessages(string $conversationId, OmnichannelCsService $cs): JsonResponse
    {
        return response()->json($cs->listTikTokMessages($conversationId));
    }

    public function tiktokReply(Request $request, string $conversationId, OmnichannelCsService $cs): JsonResponse
    {
        $validated = $request->validate(['content' => ['required', 'string', 'min:1', 'max:1000']]);
        $res = $cs->sendTikTokReply($conversationId, (string) $validated['content'], $request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function shopeeConversations(OmnichannelCsService $cs): JsonResponse
    {
        return response()->json($cs->listShopeeConversations());
    }

    public function shopeeMessages(string $conversationId, OmnichannelCsService $cs): JsonResponse
    {
        return response()->json($cs->listShopeeMessages($conversationId));
    }

    public function shopeeReply(Request $request, OmnichannelCsService $cs): JsonResponse
    {
        $validated = $request->validate([
            'to_id' => ['required', 'string', 'max:100'],
            'content' => ['required', 'string', 'min:1', 'max:1000'],
        ]);
        $res = $cs->sendShopeeReply((string) $validated['to_id'], (string) $validated['content'], $request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function waQueue(Request $request, OmnichannelCsService $cs): JsonResponse
    {
        $type = (string) $request->query('type', 'unpaid');
        if (! in_array($type, ['unpaid', 'shipped', 'completed', 'all'], true)) {
            $type = 'unpaid';
        }

        return response()->json($cs->listWaFollowupQueue($type));
    }

    public function waSend(Request $request, OmnichannelCsService $cs): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'min:8', 'max:32'],
            'message' => ['required', 'string', 'min:2', 'max:1500'],
        ]);
        $res = $cs->sendWaPrivateFollowup((string) $validated['phone'], (string) $validated['message'], $request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function aiReply(Request $request, OmnichannelCsService $cs): JsonResponse
    {
        $validated = $request->validate([
            'channel' => ['nullable', 'string', 'max:50'],
            'buyer_name' => ['nullable', 'string', 'max:120'],
            'last_message' => ['nullable', 'string', 'max:1000'],
        ]);

        return response()->json($cs->draftAiCsReply(
            channelLabel: (string) ($validated['channel'] ?? 'Marketplace'),
            buyerName: (string) ($validated['buyer_name'] ?? 'Kak'),
            lastMessage: (string) ($validated['last_message'] ?? ''),
        ));
    }
}
