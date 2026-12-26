<?php

namespace App\Http\Controllers;

use App\Models\OmnichannelOrder;
use App\Services\OmnichannelCsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OmnichannelCsController extends Controller
{
    public function tiktokConversations(Request $request, OmnichannelCsService $cs): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));
        $filter = (string) $request->query('filter', 'all');
        $pageToken = trim((string) $request->query('page_token', ''));
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;

        return response()->json($cs->listTikTokConversations(
            search: $search !== '' ? $search : null,
            filter: $filter,
            pageToken: $pageToken !== '' ? $pageToken : null,
            canViewFinancials: $canViewFinancials,
        ));
    }

    public function tiktokMessages(Request $request, string $conversationId, OmnichannelCsService $cs): JsonResponse
    {
        if (! preg_match('/^[0-9A-Za-z_\-]{1,120}$/', $conversationId)) {
            return response()->json(['ok' => false, 'message' => 'ID percakapan tidak valid.', 'messages' => []], 422);
        }

        $pageToken = trim((string) $request->query('page_token', ''));
        $buyerName = trim((string) $request->query('buyer_name', ''));
        $buyerId = trim((string) $request->query('buyer_id', ''));
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;

        return response()->json($cs->listTikTokMessages(
            conversationId: $conversationId,
            pageToken: $pageToken !== '' ? $pageToken : null,
            buyerName: $buyerName !== '' ? $buyerName : null,
            buyerId: $buyerId !== '' ? $buyerId : null,
            canViewFinancials: $canViewFinancials,
        ));
    }

    public function tiktokReply(Request $request, string $conversationId, OmnichannelCsService $cs): JsonResponse
    {
        if (! preg_match('/^[0-9A-Za-z_\-]{1,120}$/', $conversationId)) {
            return response()->json(['ok' => false, 'message' => 'ID percakapan tidak valid.'], 422);
        }

        $validated = $request->validate([
            'type' => ['nullable', 'in:TEXT,PRODUCT_CARD,ORDER_CARD,LOGISTICS_CARD,RETURN_REFUND_CARD,COUPON_CARD'],
            'content' => ['nullable', 'string', 'max:1000'],
            'product_id' => ['nullable', 'string', 'max:100'],
            'order_id' => ['nullable', 'string', 'max:100'],
            'tracking_number' => ['nullable', 'string', 'max:100'],
            'return_id' => ['nullable', 'string', 'max:100'],
            'coupon_id' => ['nullable', 'string', 'max:100'],
        ]);

        $type = strtoupper((string) ($validated['type'] ?? 'TEXT'));
        $content = trim((string) ($validated['content'] ?? ''));

        if ($type === 'TEXT' && $content === '') {
            return response()->json(['ok' => false, 'message' => 'Isi pesan balasan tidak boleh kosong.'], 422);
        }
        if ($type === 'PRODUCT_CARD' && empty($validated['product_id'])) {
            return response()->json(['ok' => false, 'message' => 'Pilih produk TikTok terlebih dahulu.'], 422);
        }
        if (in_array($type, ['ORDER_CARD', 'LOGISTICS_CARD'], true) && empty($validated['order_id'])) {
            return response()->json(['ok' => false, 'message' => 'Pilih nomor pesanan TikTok terlebih dahulu.'], 422);
        }

        $res = $cs->sendTikTokReply(
            conversationId: $conversationId,
            content: $content,
            actor: $request->user(),
            type: $type,
            cardData: [
                'product_id' => $validated['product_id'] ?? null,
                'order_id' => $validated['order_id'] ?? null,
                'tracking_number' => $validated['tracking_number'] ?? null,
                'return_id' => $validated['return_id'] ?? null,
                'coupon_id' => $validated['coupon_id'] ?? null,
            ],
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function tiktokUploadImage(Request $request, string $conversationId, OmnichannelCsService $cs): JsonResponse
    {
        if (! preg_match('/^[0-9A-Za-z_\-]{1,120}$/', $conversationId)) {
            return response()->json(['ok' => false, 'message' => 'ID percakapan tidak valid.'], 422);
        }

        $validated = $request->validate([
            'image' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,gif', 'max:8192'],
        ], [
            'image.required' => 'Pilih berkas foto untuk dikirim ke pembeli.',
            'image.mimes' => 'Format foto harus JPG, PNG, WEBP, atau GIF.',
            'image.max' => 'Ukuran foto maksimal 8 MB.',
        ]);

        $res = $cs->uploadAndSendTikTokImage($conversationId, $validated['image'], $request->user());

        return response()->json($res, ($res['ok'] ?? false) ? 200 : 422);
    }

    public function tiktokStartConversation(Request $request, OmnichannelCsService $cs): JsonResponse
    {
        $validated = $request->validate([
            'order_id' => ['nullable', 'integer', 'min:1'],
            'buyer_user_id' => ['nullable', 'string', 'max:120'],
        ]);

        $res = $cs->startTikTokConversation(
            orderId: isset($validated['order_id']) ? (int) $validated['order_id'] : null,
            buyerUserId: isset($validated['buyer_user_id']) ? (string) $validated['buyer_user_id'] : null,
            actor: $request->user(),
        );

        return response()->json($res, ($res['ok'] ?? false) ? 200 : 422);
    }

    public function tiktokMarkRead(string $conversationId, OmnichannelCsService $cs): JsonResponse
    {
        if (! preg_match('/^[0-9A-Za-z_\-]{1,120}$/', $conversationId)) {
            return response()->json(['ok' => false, 'message' => 'ID percakapan tidak valid.'], 422);
        }

        return response()->json($cs->markTikTokConversationRead($conversationId));
    }

    public function tiktokPerformance(Request $request, OmnichannelCsService $cs): JsonResponse
    {
        $days = max(7, min(30, $request->integer('days', 30)));

        return response()->json($cs->tiktokCsPerformance($days));
    }

    public function tiktokOrderTracking(OmnichannelOrder $order, OmnichannelCsService $cs): JsonResponse
    {
        return response()->json($cs->tiktokOrderTracking($order));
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
            'order_number' => ['nullable', 'string', 'max:80'],
            'status_label' => ['nullable', 'string', 'max:80'],
            'shipping_provider' => ['nullable', 'string', 'max:80'],
            'airwaybill_number' => ['nullable', 'string', 'max:80'],
            'items_summary' => ['nullable', 'string', 'max:250'],
        ]);

        return response()->json($cs->draftAiCsReply(
            channelLabel: (string) ($validated['channel'] ?? 'Marketplace'),
            buyerName: (string) ($validated['buyer_name'] ?? 'Kak'),
            lastMessage: (string) ($validated['last_message'] ?? ''),
            orderContext: [
                'order_number' => $validated['order_number'] ?? null,
                'status_label' => $validated['status_label'] ?? null,
                'shipping_provider' => $validated['shipping_provider'] ?? null,
                'airwaybill_number' => $validated['airwaybill_number'] ?? null,
                'items_summary' => $validated['items_summary'] ?? null,
            ],
        ));
    }
}
