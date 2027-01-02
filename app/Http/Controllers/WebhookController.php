<?php

namespace App\Http\Controllers;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\SyncLog;
use App\Models\SystemAlert;
use App\Services\ActivityService;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\CrmSettingsService;
use App\Services\OmnichannelSyncService;
use App\Services\SystemAlertService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

use function Illuminate\Support\defer;

class WebhookController extends Controller
{
    private const MAX_DRIFT_SECONDS = 300;

    public function junso(
        Request $request,
        CrmSettingsService $settings,
        OmnichannelSyncService $sync,
        SystemAlertService $alerts,
    ): JsonResponse {
        $sync->ensureDefaultChannels();
        $webChannel = Channel::query()->where('code', ChannelCode::WebJunso->value)->first();

        $secret = (string) $settings->get('junso_bridge_secret');
        if ($secret === '') {
            return response()->json(['message' => 'Bridge secret belum diatur.'], 401);
        }

        $timestamp = $request->header('X-Bridge-Timestamp');
        $signature = $request->header('X-Bridge-Signature');

        if (! is_string($timestamp) || ! ctype_digit($timestamp) || ! is_string($signature) || $signature === '') {
            $this->recordWebhookFailure($alerts, $webChannel, 'web_junso.webhook_invalid_signature', 'Webhook Website junso.id ditolak (header tidak lengkap)', 'Request masuk ke /webhooks/junso tanpa header timestamp/signature valid.');

            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        if (abs(time() - (int) $timestamp) > self::MAX_DRIFT_SECONDS) {
            $this->recordWebhookFailure($alerts, $webChannel, 'web_junso.webhook_invalid_signature', 'Webhook Website junso.id kedaluwarsa', 'Selisih waktu server junso.id dan CRM melebihi 5 menit.');

            return response()->json(['message' => 'Request kedaluwarsa.'], 401);
        }

        $path = '/'.ltrim($request->path(), '/');
        $rawBody = $request->getContent();
        $expected = hash_hmac('sha256', $timestamp.'.POST.'.$path.'.'.$rawBody, $secret);

        if (! hash_equals($expected, $signature)) {
            $this->recordWebhookFailure($alerts, $webChannel, 'web_junso.webhook_invalid_signature', 'Signature Webhook Website junso.id tidak cocok', 'Periksa apakah JUNSO_BRIDGE_SECRET di website junso.id sama persis dengan di Setelan API CRM.', '/settings');

            return response()->json(['message' => 'Signature tidak valid.'], 401);
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            $payload = $request->all();
        }

        $event = (string) ($request->header('X-Bridge-Event') ?: ($payload['event'] ?? 'unknown'));

        try {
            $result = $sync->handleWebBridgeWebhook($event, $payload);
            $alerts->resolveByCode('web_junso.webhook_invalid_signature', $webChannel);
            $alerts->resolveByCode('web_junso.webhook_error', $webChannel);

            return response()->json([
                'ok' => $result['handled'],
                'message' => $result['message'],
            ]);
        } catch (Throwable $e) {
            $this->recordWebhookFailure($alerts, $webChannel, 'web_junso.webhook_error', 'Gagal memproses Webhook Website junso.id', $e->getMessage());

            return response()->json(['message' => 'Gagal memproses webhook.'], 500);
        }
    }

    public function shopee(
        Request $request,
        ShopeeAdapter $shopee,
        OmnichannelSyncService $sync,
        SystemAlertService $alerts,
        ActivityService $activity,
    ): JsonResponse {
        $sync->ensureDefaultChannels();
        $channel = Channel::query()->where('code', ChannelCode::Shopee->value)->firstOrFail();

        $signature = (string) ($request->header('Authorization') ?? $request->header('X-Shopee-Signature') ?? '');
        $rawBody = $request->getContent();
        $canonicalUrl = rtrim((string) config('app.url'), '/').'/webhooks/shopee';
        $sigOk = $signature !== '' && (
            $shopee->verifyWebhookSignature($request->fullUrl(), $rawBody, $signature)
            || ($canonicalUrl !== $request->fullUrl() && $shopee->verifyWebhookSignature($canonicalUrl, $rawBody, $signature))
        );

        if (! $sigOk) {
            $this->recordWebhookFailure($alerts, $channel, 'shopee.webhook_invalid_signature', 'Signature Webhook Shopee ditolak', 'Verifikasi signature /webhooks/shopee gagal. Periksa Partner Key Shopee di Setelan API.', '/settings');

            return response()->json(['message' => 'Invalid Shopee signature.'], 401);
        }

        $payload = json_decode($rawBody, true);
        $data = is_array($payload) ? $payload : [];

        // Abaikan push milik toko lain yang kebetulan memakai Partner App yang sama.
        $incomingShopId = isset($data['shop_id']) ? trim((string) $data['shop_id']) : '';
        if ($incomingShopId !== '' && (string) $channel->external_shop_id !== '' && $incomingShopId !== (string) $channel->external_shop_id) {
            return response()->json(['ok' => true, 'ignored' => 'foreign_shop']);
        }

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

        $orderSn = isset($data['data']['ordersn']) ? trim((string) $data['data']['ordersn']) : '';
        if ($orderSn !== '' && Cache::add('shopee:webhook:act:'.$orderSn.':'.($data['code'] ?? 'e'), true, now()->addHours(2))) {
            $activity->record(
                actor: null,
                module: 'Pesanan',
                message: "Update real-time pesanan Shopee #{$orderSn}.",
                publicMessage: "Update pesanan Shopee #{$orderSn} masuk.",
                link: '/orders',
                action: 'webhook.shopee.order',
            );
        }
        $alerts->resolveByCode('shopee.webhook_invalid_signature', $channel);
        $alerts->resolveByCode('shopee.webhook_error', $channel);

        // Jalankan sync pesanan secara asinkron setelah HTTP 200 (batas timeout Shopee Push adalah 5 detik).
        if ($shopee->isConfigured($channel) && Cache::add('shopee:webhook:sync-lock:'.$channel->id, true, now()->addSeconds(15))) {
            $channelId = $channel->id;
            defer(function () use ($channelId): void {
                try {
                    $ch = Channel::query()->find($channelId);
                    if ($ch !== null) {
                        app(OmnichannelSyncService::class)->syncOrders($ch, now()->subMinutes(15));
                    }
                } catch (Throwable $e) {
                    $ch = Channel::query()->find($channelId);
                    app(SystemAlertService::class)->report(
                        code: 'shopee.webhook_error',
                        title: 'Gagal memproses Webhook Shopee',
                        message: $e->getMessage(),
                        channel: $ch,
                        severity: SystemAlert::SEVERITY_WARNING,
                        actionUrl: '/sync-logs?status=failed',
                    );
                }
            });
        }

        return response()->json(['ok' => true]);
    }

    public function tiktok(
        Request $request,
        TikTokShopAdapter $tiktok,
        OmnichannelSyncService $sync,
        SystemAlertService $alerts,
        ActivityService $activity,
    ): JsonResponse {
        $sync->ensureDefaultChannels();
        $channel = Channel::query()->where('code', ChannelCode::TikTok->value)->firstOrFail();

        $signature = (string) ($request->header('X-TikTok-Signature') ?? $request->header('Authorization') ?? '');
        $rawBody = $request->getContent();

        if ($signature === '' || ! $tiktok->verifyWebhookSignature($rawBody, $signature)) {
            $this->recordWebhookFailure(
                $alerts,
                $channel,
                'tiktok.webhook_invalid_signature',
                'Signature Webhook TikTok Shop ditolak',
                'Verifikasi HMAC /webhooks/tiktok gagal. Pastikan App Key dan App Secret TikTok di Setelan API sama persis dengan TikTok Shop Partner Center.',
                '/settings'
            );

            return response()->json(['message' => 'Invalid TikTok Shop signature.'], 401);
        }

        $payload = json_decode($rawBody, true);
        $data = is_array($payload) ? $payload : [];
        $eventType = (string) ($data['type'] ?? $data['event'] ?? 'event');
        $eventLower = strtolower($eventType);
        $eventData = is_array($data['data'] ?? null) ? $data['data'] : [];
        $externalId = isset($eventData['order_id'])
            ? (string) $eventData['order_id']
            : (isset($eventData['product_id']) ? (string) $eventData['product_id'] : null);

        // Webhook milik toko lain (mis. aplikasi dipakai beberapa toko) tidak boleh mengubah data JUNSO.
        $shopId = (string) ($data['shop_id'] ?? $eventData['shop_id'] ?? '');
        $ownShopId = (string) ($channel->external_shop_id ?? '');
        if ($shopId !== '' && $ownShopId !== '' && $shopId !== $ownShopId) {
            SyncLog::query()->create([
                'channel_id' => $channel->id,
                'direction' => 'inbound',
                'topic' => 'webhook.tiktok.'.$eventType,
                'external_id' => $externalId,
                'status' => 'skipped',
                'message' => 'Webhook TikTok diabaikan: shop_id bukan toko yang terhubung.',
                'payload' => null,
                'created_at' => now(),
            ]);

            return response()->json(['ok' => true, 'ignored' => 'shop_mismatch']);
        }

        // Pesan lama yang direkam lalu dikirim ulang ditolak. Batasnya sama dengan masa ingat nomor notifikasi di bawah,
        // jadi pesan sah yang dikirim ulang TikTok saat server sempat gagal tetap diterima.
        $sentAt = is_numeric($data['timestamp'] ?? null) ? (int) $data['timestamp'] : null;
        if ($sentAt !== null && $sentAt > 0) {
            $sentAt = $sentAt > 100000000000 ? intdiv($sentAt, 1000) : $sentAt;
            if ($sentAt < now()->subDays(2)->getTimestamp() || $sentAt > now()->addMinutes(10)->getTimestamp()) {
                return response()->json(['ok' => true, 'ignored' => 'stale']);
            }
        }

        // TikTok mengirim ulang (at-least-once): notifikasi yang sama hanya diproses sekali.
        // Tanpa nomor notifikasi, isi pesan yang sama persis dianggap notifikasi yang sama.
        $notificationId = (string) ($data['tts_notification_id'] ?? '');
        $dedupKey = $notificationId !== '' ? $notificationId : 'body:'.hash('sha256', $rawBody);
        if (! Cache::add('tiktok:webhook:'.$dedupKey, true, now()->addDays(2))) {
            return response()->json(['ok' => true, 'duplicate' => true]);
        }

        SyncLog::query()->create([
            'channel_id' => $channel->id,
            'direction' => 'inbound',
            'topic' => 'webhook.tiktok.'.$eventType,
            'external_id' => $externalId,
            'status' => 'success',
            'message' => "Webhook TikTok Shop ({$eventType}) diterima.",
            'payload' => $data,
            'created_at' => now(),
        ]);

        $alerts->resolveByCode('tiktok.webhook_invalid_signature', $channel);

        // Event 6 = Seller Deauthorization, Event 7 = Upcoming Authorization Expiration (cukup alert, cepat).
        if (in_array($eventType, ['6', '7'], true) || str_contains($eventLower, 'auth') || str_contains($eventLower, 'revoke')) {
            $isRevoked = $eventType === '6' || str_contains($eventLower, 'revoke') || str_contains($eventLower, 'deauth');
            $alerts->report(
                code: 'tiktok.authorization_alert',
                title: $isRevoked
                    ? 'Otorisasi toko TikTok Shop dicabut'
                    : 'Otorisasi toko TikTok Shop segera berakhir',
                message: $isRevoked
                    ? 'TikTok Shop mengirim pemberitahuan bahwa akses API aplikasi telah dicabut oleh seller. Data real-time terhenti sampai disambungkan ulang.'
                    : 'TikTok Shop memberi tahu masa otorisasi aplikasi segera habis. Segera sambungkan ulang akun agar data tidak terputus.',
                channel: $channel,
                severity: SystemAlert::SEVERITY_CRITICAL,
                actionHint: 'Buka menu Toko Online lalu klik Sambungkan Ulang Akun TikTok Shop.',
                actionUrl: '/channels',
                context: $data,
            );

            return response()->json(['ok' => true, 'event' => $eventType]);
        }

        // Event 13 / 14 / NEW_MESSAGE = Pesan chat pembeli CS TikTok Shop masuk real-time.
        if (in_array($eventType, ['13', '14'], true) || str_contains($eventLower, 'new_message') || str_contains($eventLower, 'customer_service')) {
            $convId = trim((string) ($eventData['conversation_id'] ?? ''));
            $msgLink = $convId !== ''
                ? '/web-chat?channel=tiktok&conversation='.rawurlencode($convId)
                : '/web-chat?channel=tiktok';
            $activity->record(
                actor: null,
                module: 'Inbox CS Pembeli',
                message: 'Pesan chat baru dari pembeli TikTok Shop'.($convId !== '' ? " (#{$convId})" : ''),
                publicMessage: 'Pesan baru dari pembeli masuk di Inbox CS TikTok Shop.',
                link: $msgLink,
                action: 'webhook.tiktok.cs_message',
            );

            return response()->json(['ok' => true, 'event' => $eventType, 'handled' => 'cs_notification']);
        }

        $action = $this->tiktokWebhookAction($eventType, $eventLower);
        if ($action !== null && $tiktok->isConfigured($channel)) {
            if ($action === 'orders') {
                $dedupeKey = 'tiktok:webhook:act:'.($externalId ?: $notificationId ?: md5($rawBody));
                if (Cache::add($dedupeKey, true, now()->addHours(2))) {
                    $isReturn = in_array($eventType, ['2', '11', '12'], true)
                        || str_contains($eventLower, 'cancel')
                        || str_contains($eventLower, 'return');
                    $activity->record(
                        actor: null,
                        module: $isReturn ? 'QC dan Komplain' : 'Pesanan',
                        message: ($isReturn ? 'Retur/pembatalan TikTok Shop masuk' : 'Pesanan TikTok Shop diperbarui').($externalId ? " (#{$externalId})" : '').'.',
                        publicMessage: ($isReturn ? 'Ada retur/pembatalan baru dari TikTok Shop.' : 'Pesanan baru / update status dari TikTok Shop masuk.'),
                        link: $isReturn ? '/agen/qc' : '/orders',
                        action: $isReturn ? 'webhook.tiktok.return' : 'webhook.tiktok.order',
                    );
                }
            }

            // TikTok menuntut balasan 200 dalam 3 detik: tarik data dari API SETELAH respons terkirim.
            defer(function () use ($action, $channel, $sync, $alerts, $eventType): void {
                try {
                    $action === 'products'
                        ? $sync->syncProducts($channel)
                        : $sync->syncOrders($channel, now()->subHours(2));

                    $alerts->resolveByCode('tiktok.webhook_error', $channel);
                } catch (Throwable $e) {
                    $this->recordWebhookFailure($alerts, $channel, 'tiktok.webhook_error', "Gagal memproses Webhook TikTok Shop ({$eventType})", $e->getMessage());
                }
            });
        }

        return response()->json(['ok' => true, 'event' => $eventType]);
    }

    /**
     * Event TikTok Shop → data yang ditarik ulang. Null = cukup dicatat (mis. pesan chat 13/14).
     * 1 status pesanan, 2 reverse, 3 alamat, 4 paket, 11 pembatalan, 12 retur;
     * 5 status produk, 15 info produk, 16 produk baru, 27 status stok, 71 stok diubah toko.
     */
    private function tiktokWebhookAction(string $eventType, string $eventLower): ?string
    {
        if (in_array($eventType, ['5', '15', '16', '27', '71'], true)
            || str_contains($eventLower, 'product') || str_contains($eventLower, 'inventory') || str_contains($eventLower, 'sku')) {
            return 'products';
        }

        if (in_array($eventType, ['1', '2', '3', '4', '11', '12'], true)
            || str_contains($eventLower, 'order') || str_contains($eventLower, 'package')
            || str_contains($eventLower, 'cancel') || str_contains($eventLower, 'return')) {
            return 'orders';
        }

        return null;
    }

    private function recordWebhookFailure(
        SystemAlertService $alerts,
        ?Channel $channel,
        string $code,
        string $title,
        string $message,
        string $actionUrl = '/sync-logs?status=failed',
    ): void {
        // Batasi pencatatan gagal tidak terautentikasi per kode agar scanner bot tidak membanjiri sync_logs & Telegram.
        $cooldownKey = 'webhook:fail-throttle:'.$code.':'.($channel?->id ?? 0);
        if (! app()->runningUnitTests() && ! Cache::add($cooldownKey, 1, now()->addMinutes(10))) {
            return;
        }

        if ($channel !== null) {
            SyncLog::query()->create([
                'channel_id' => $channel->id,
                'direction' => 'inbound',
                'topic' => $code,
                'external_id' => null,
                'status' => 'failed',
                'message' => $message,
                'payload' => null,
                'created_at' => now(),
            ]);
        }

        $alerts->report(
            code: $code,
            title: $title,
            message: $message,
            channel: $channel,
            severity: SystemAlert::SEVERITY_CRITICAL,
            actionHint: 'Buka Log Sinkron atau Setelan API untuk memeriksa penyebab penolakan webhook.',
            actionUrl: $actionUrl,
        );
    }
}
