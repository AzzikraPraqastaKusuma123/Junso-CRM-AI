<?php

namespace App\Http\Controllers;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\SyncLog;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\CrmSettingsService;
use App\Services\OmnichannelSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WebhookController extends Controller
{
    private const MAX_DRIFT_SECONDS = 300;

    public function junso(
        Request $request,
        CrmSettingsService $settings,
        OmnichannelSyncService $sync,
    ): JsonResponse {
        $secret = (string) $settings->get('junso_bridge_secret');
        if ($secret === '') {
            return response()->json(['message' => 'Bridge secret belum diatur.'], 401);
        }

        $timestamp = $request->header('X-Bridge-Timestamp');
        $signature = $request->header('X-Bridge-Signature');

        if (! is_string($timestamp) || ! ctype_digit($timestamp) || ! is_string($signature) || $signature === '') {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        if (abs(time() - (int) $timestamp) > self::MAX_DRIFT_SECONDS) {
            return response()->json(['message' => 'Request kedaluwarsa.'], 401);
        }

        $path = '/'.ltrim($request->path(), '/');
        $rawBody = $request->getContent();
        $expected = hash_hmac('sha256', $timestamp.'.POST.'.$path.'.'.$rawBody, $secret);

        if (! hash_equals($expected, $signature)) {
            return response()->json(['message' => 'Signature tidak valid.'], 401);
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            $payload = $request->all();
        }

        $event = (string) ($request->header('X-Bridge-Event') ?: ($payload['event'] ?? 'unknown'));
        $result = $sync->handleWebBridgeWebhook($event, $payload);

        return response()->json([
            'ok' => $result['handled'],
            'message' => $result['message'],
        ]);
    }

    public function shopee(
        Request $request,
        ShopeeAdapter $shopee,
        OmnichannelSyncService $sync,
    ): JsonResponse {
        $signature = (string) ($request->header('Authorization') ?? $request->header('X-Shopee-Signature') ?? '');
        $rawBody = $request->getContent();

        if ($signature === '' || ! $shopee->verifyWebhookSignature($request->fullUrl(), $rawBody, $signature)) {
            return response()->json(['message' => 'Invalid Shopee signature.'], 401);
        }

        $sync->ensureDefaultChannels();
        $channel = Channel::query()->where('code', ChannelCode::Shopee->value)->firstOrFail();
        $payload = json_decode($rawBody, true);
        $data = is_array($payload) ? $payload : [];

        SyncLog::query()->create([
            'channel_id' => $channel->id,
            'direction' => 'inbound',
            'topic' => 'webhook.shopee.'.($data['code'] ?? 'event'),
            'external_id' => isset($data['data']['ordersn']) ? (string) $data['data']['ordersn'] : null,
            'status' => 'success',
            'message' => 'Webhook Shopee diterima.',
            'payload' => $data,
            'created_at' => now(),
        ]);

        if ($shopee->isConfigured($channel)) {
            $sync->syncOrders($channel, now()->subMinutes(15));
        }

        return response()->json(['ok' => true]);
    }

    public function tiktok(
        Request $request,
        TikTokShopAdapter $tiktok,
        OmnichannelSyncService $sync,
    ): JsonResponse {
        $signature = (string) ($request->header('X-TikTok-Signature') ?? $request->header('Authorization') ?? '');
        $rawBody = $request->getContent();

        if ($signature === '' || ! $tiktok->verifyWebhookSignature($rawBody, $signature)) {
            return response()->json(['message' => 'Invalid TikTok Shop signature.'], 401);
        }

        $sync->ensureDefaultChannels();
        $channel = Channel::query()->where('code', ChannelCode::TikTok->value)->firstOrFail();
        $payload = json_decode($rawBody, true);
        $data = is_array($payload) ? $payload : [];

        SyncLog::query()->create([
            'channel_id' => $channel->id,
            'direction' => 'inbound',
            'topic' => 'webhook.tiktok.'.($data['type'] ?? 'event'),
            'external_id' => isset($data['data']['order_id']) ? (string) $data['data']['order_id'] : null,
            'status' => 'success',
            'message' => 'Webhook TikTok Shop diterima.',
            'payload' => $data,
            'created_at' => now(),
        ]);

        if ($tiktok->isConfigured($channel)) {
            $sync->syncOrders($channel, now()->subMinutes(15));
        }

        return response()->json(['ok' => true]);
    }
}
