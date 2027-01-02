<?php

namespace App\Services\Social;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\OmnichannelOrder;
use App\Models\SyncLog;
use App\Models\User;
use App\Services\ActivityService;
use App\Services\CrmSettingsService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Meta Conversions API (CAPI) untuk website junso.id:
 * Mengirim event server-side `Purchase` terenkripsi SHA-256 ke Meta Pixel/Dataset
 * setiap kali pesanan website lunas, agar algoritma iklan Meta lebih akurat.
 */
class MetaConversionsService
{
    public const SYNC_TOPIC = 'meta.capi_purchase';

    private const PAID_STATUSES = [
        UnifiedOrderStatus::ReadyToShip->value,
        UnifiedOrderStatus::Processing->value,
        UnifiedOrderStatus::Shipped->value,
        UnifiedOrderStatus::Completed->value,
    ];

    public function __construct(
        private readonly MetaConnectionService $meta,
        private readonly CrmSettingsService $settings,
        private readonly ActivityService $activity,
    ) {}

    /**
     * Status kesiapan dan statistik pengiriman event CAPI 30 hari terakhir.
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $pixelId = $this->meta->pixelId();
        $tokenSet = $this->meta->capiAccessToken() !== '';
        $enabled = $this->meta->capiEnabled();

        $sent30d = 0;
        $failed30d = 0;
        $lastSentAt = null;
        $recentLogs = [];

        if (Schema::hasTable('sync_logs')) {
            $since = now()->subDays(30);
            $sent30d = SyncLog::query()
                ->where('topic', self::SYNC_TOPIC)
                ->where('status', 'success')
                ->where('created_at', '>=', $since)
                ->count();
            $failed30d = SyncLog::query()
                ->where('topic', self::SYNC_TOPIC)
                ->where('status', 'failed')
                ->where('created_at', '>=', $since)
                ->count();
            $last = SyncLog::query()
                ->where('topic', self::SYNC_TOPIC)
                ->where('status', 'success')
                ->latest('id')
                ->first();
            $lastSentAt = $last?->created_at?->toIso8601String();

            $recentLogs = SyncLog::query()
                ->where('topic', self::SYNC_TOPIC)
                ->latest('id')
                ->limit(6)
                ->get(['id', 'external_id', 'status', 'message', 'created_at'])
                ->map(static fn (SyncLog $log): array => [
                    'id' => $log->id,
                    'external_id' => $log->external_id,
                    'status' => $log->status,
                    'message' => $log->message,
                    'created_at' => $log->created_at?->toIso8601String(),
                ])
                ->all();
        }

        return [
            'pixel_id' => $pixelId !== '' ? $pixelId : null,
            'token_set' => $tokenSet,
            'enabled' => $enabled,
            'test_event_code' => $this->meta->capiTestEventCode() !== '' ? $this->meta->capiTestEventCode() : null,
            'sent_30d' => $sent30d,
            'failed_30d' => $failed30d,
            'last_sent_at' => $lastSentAt,
            'recent_logs' => $recentLogs,
        ];
    }

    /**
     * Kirim 1 event Purchase untuk pesanan lunas website junso.id (deduplikasi otomatis via event_id).
     *
     * @return array{ok: bool, skipped?: bool, message: string}
     */
    public function sendOrderPurchase(OmnichannelOrder $order): array
    {
        if (! $this->meta->capiEnabled()) {
            return ['ok' => false, 'skipped' => true, 'message' => 'Meta CAPI belum diaktifkan di Setelan API.'];
        }

        $order->loadMissing(['channel', 'customer', 'items']);
        if ($order->channel?->code !== ChannelCode::WebJunso) {
            return ['ok' => false, 'skipped' => true, 'message' => 'Hanya pesanan website junso.id yang dikirim ke Meta CAPI.'];
        }
        if (! in_array($order->status_unified->value, self::PAID_STATUSES, true)) {
            return ['ok' => false, 'skipped' => true, 'message' => 'Pesanan belum berstatus lunas.'];
        }

        $eventId = 'junso_order_'.$order->id;
        if (Schema::hasTable('sync_logs') && SyncLog::query()->where('topic', self::SYNC_TOPIC)->where('external_id', $eventId)->where('status', 'success')->exists()) {
            return ['ok' => true, 'skipped' => true, 'message' => "Event {$eventId} sudah pernah dikirim ke Meta CAPI."];
        }

        $userData = ['country' => [hash('sha256', 'id')]];
        $email = strtolower(trim((string) ($order->customer?->email ?? '')));
        if ($email !== '') {
            $userData['em'] = [hash('sha256', $email)];
        }
        $phoneDigits = preg_replace('/\D+/', '', (string) ($order->buyer_phone ?: $order->customer?->phone_normalized ?: '')) ?? '';
        if ($phoneDigits !== '') {
            if (str_starts_with($phoneDigits, '0')) {
                $phoneDigits = '62'.substr($phoneDigits, 1);
            }
            $userData['ph'] = [hash('sha256', $phoneDigits)];
        }
        $city = strtolower(preg_replace('/[^a-z]/i', '', (string) ($order->shipping_city ?? '')) ?? '');
        if ($city !== '') {
            $userData['ct'] = [hash('sha256', $city)];
        }

        $skus = $order->items->pluck('sku')->filter()->values()->all();
        $numItems = max(1, (int) $order->items->sum('qty'));
        $sourceUrl = rtrim((string) $this->settings->get('junso_web_base_url') ?: 'https://junso.id', '/');

        $event = [
            'event_name' => 'Purchase',
            'event_time' => $order->ordered_at?->timestamp ?? time(),
            'event_id' => $eventId,
            'action_source' => 'website',
            'event_source_url' => $sourceUrl,
            'user_data' => $userData,
            'custom_data' => [
                'currency' => 'IDR',
                'value' => (float) max(0, (int) $order->gross_amount),
                'order_id' => (string) $order->order_number,
                'content_ids' => $skus !== [] ? $skus : ['JUNSO'],
                'content_type' => 'product',
                'num_items' => $numItems,
            ],
        ];

        return $this->dispatchEvents([$event], $eventId, $order->channel_id, "Event Purchase order {$order->order_number} terkirim ke Meta CAPI.");
    }

    /**
     * Sinkronkan seluruh pesanan lunas website junso.id yang belum terkirim ke Meta CAPI.
     *
     * @return array{ok: bool, sent: int, skipped: int, failed: int, message: string}
     */
    public function syncRecentPaidOrders(int $days = 7, ?User $actor = null): array
    {
        if (! $this->meta->capiEnabled()) {
            return ['ok' => false, 'sent' => 0, 'skipped' => 0, 'failed' => 0, 'message' => 'Aktifkan Meta CAPI dan lengkapi Pixel ID serta CAPI Access Token di Setelan API terlebih dahulu.'];
        }

        $webChannel = Channel::query()->where('code', ChannelCode::WebJunso->value)->first();
        if ($webChannel === null) {
            return ['ok' => false, 'sent' => 0, 'skipped' => 0, 'failed' => 0, 'message' => 'Kanal Website junso.id belum ditemukan.'];
        }

        $orders = OmnichannelOrder::query()
            ->with(['channel', 'customer', 'items'])
            ->where('channel_id', $webChannel->id)
            ->whereIn('status_unified', self::PAID_STATUSES)
            ->where('ordered_at', '>=', now()->subDays(max(1, min(30, $days))))
            ->latest('ordered_at')
            ->limit(50)
            ->get();

        $sent = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($orders as $order) {
            $res = $this->sendOrderPurchase($order);
            if (! empty($res['skipped'])) {
                $skipped++;
            } elseif ($res['ok']) {
                $sent++;
            } else {
                $failed++;
            }
        }

        if ($sent > 0 && $actor !== null) {
            $this->activity->record(
                actor: $actor,
                module: 'Meta CAPI',
                message: "Mengirim {$sent} event Purchase website junso.id ke Meta Pixel CAPI",
                publicMessage: "Mengirim {$sent} event konversi website junso.id ke Meta Pixel CAPI",
                link: '/settings',
                action: 'meta.capi.sync',
            );
        }

        return [
            'ok' => $failed === 0 || $sent > 0,
            'sent' => $sent,
            'skipped' => $skipped,
            'failed' => $failed,
            'message' => $sent > 0
                ? "{$sent} event Purchase berhasil dikirim ke Meta CAPI ({$skipped} sudah terkirim sebelumnya, {$failed} gagal)."
                : ($failed > 0
                    ? "{$failed} event gagal dikirim ke Meta CAPI. Cek Token dan Pixel ID di Setelan API."
                    : "Seluruh pesanan lunas website ({$skipped} order) sudah tercatat di Meta CAPI."),
        ];
    }

    /**
     * Kirim 1 event uji (PageView/Purchase test) untuk verifikasi langsung di Meta Events Manager.
     *
     * @return array{ok: bool, message: string}
     */
    public function sendTestEvent(?User $actor = null): array
    {
        if ($this->meta->pixelId() === '' || $this->meta->capiAccessToken() === '') {
            return ['ok' => false, 'message' => 'Isi Meta Pixel ID dan Meta CAPI Access Token di Setelan API terlebih dahulu.'];
        }

        $eventId = 'junso_test_'.time();
        $sourceUrl = rtrim((string) $this->settings->get('junso_web_base_url') ?: 'https://junso.id', '/');
        $event = [
            'event_name' => 'PageView',
            'event_time' => time(),
            'event_id' => $eventId,
            'action_source' => 'website',
            'event_source_url' => $sourceUrl,
            'user_data' => [
                'country' => [hash('sha256', 'id')],
                'client_user_agent' => 'JUNSO-CRM-CAPI-Verifier/1.0',
            ],
        ];

        $res = $this->dispatchEvents([$event], $eventId, null, 'Event uji Meta CAPI berhasil diterima Meta Events Manager.');
        if ($res['ok'] && $actor !== null) {
            $this->activity->record(
                actor: $actor,
                module: 'Meta CAPI',
                message: 'Mengirim event uji koneksi Meta Pixel CAPI',
                publicMessage: 'Menguji koneksi Meta Pixel CAPI',
                link: '/settings',
                action: 'meta.capi.test',
            );
        }

        return ['ok' => $res['ok'], 'message' => $res['message']];
    }

    /**
     * @param  list<array<string, mixed>>  $events
     * @return array{ok: bool, message: string}
     */
    private function dispatchEvents(array $events, string $externalId, ?int $channelId, string $successMsg): array
    {
        $pixelId = $this->meta->pixelId();
        $token = $this->meta->capiAccessToken();
        $testCode = $this->meta->capiTestEventCode();

        $payload = ['data' => $events];
        if ($testCode !== '') {
            $payload['test_event_code'] = $testCode;
        }

        try {
            $url = $this->meta->graphUrl($pixelId.'/events').'?'.http_build_query(['access_token' => $token]);
            $json = $this->meta->json(Http::timeout(15)->acceptJson()->post($url, $payload), false);
            $received = (int) ($json['events_received'] ?? count($events));

            $this->logCapi($channelId, $externalId, 'success', "{$successMsg} (diterima: {$received}).");

            return ['ok' => true, 'message' => "{$successMsg} (diterima Meta: {$received})."];
        } catch (Throwable $e) {
            $msg = mb_substr($e->getMessage(), 0, 300);
            $this->logCapi($channelId, $externalId, 'failed', $msg);

            return ['ok' => false, 'message' => 'Meta CAPI menolak pengiriman: '.$msg];
        }
    }

    private function logCapi(?int $channelId, string $externalId, string $status, string $message): void
    {
        if (! Schema::hasTable('sync_logs')) {
            return;
        }
        try {
            SyncLog::query()->create([
                'channel_id' => $channelId,
                'direction' => 'outbound',
                'topic' => self::SYNC_TOPIC,
                'external_id' => $externalId,
                'status' => $status,
                'message' => mb_substr($message, 0, 500),
                'created_at' => now(),
            ]);
        } catch (Throwable) {
            // Log tidak boleh menggagalkan aliran utama.
        }
    }
}
