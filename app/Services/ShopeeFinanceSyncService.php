<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\OmnichannelOrder;
use App\Models\SyncLog;
use App\Models\SystemAlert;
use App\Services\Channels\ShopeeAdapter;

/**
 * Mengisi potongan resmi Shopee (komisi, biaya layanan, biaya transaksi, komisi AMS)
 * dan dana cair bersih (escrow_amount) langsung dari Shopee Payment Escrow API
 * (`v2.payment.get_escrow_detail` / `get_escrow_detail_batch`), bukan tebakan persen.
 */
class ShopeeFinanceSyncService
{
    public function __construct(
        private readonly ShopeeAdapter $shopee,
        private readonly ?SystemAlertService $alerts = null,
    ) {}

    private function alerts(): SystemAlertService
    {
        return $this->alerts ?? app(SystemAlertService::class);
    }

    /**
     * @return array{ok: bool, message: string, settled: int, pending: int, errors: int}
     */
    public function sync(int $days = 90, int $limit = 100): array
    {
        $result = ['ok' => false, 'message' => '', 'settled' => 0, 'pending' => 0, 'errors' => 0];

        $channel = Channel::query()->where('code', ChannelCode::Shopee->value)->first();
        if ($channel === null || ! $this->shopee->isConfigured($channel)) {
            $result['message'] = 'Shopee belum terhubung ke Production API.';

            return $result;
        }

        $since = now()->subDays(max(1, $days));
        $orders = OmnichannelOrder::query()
            ->where('channel_id', $channel->id)
            ->where('ordered_at', '>=', $since)
            ->where(fn ($q) => $q->whereNull('fee_source')->orWhereNotIn('fee_source', ['shopee_escrow', 'manual', 'none']))
            ->orderBy('fee_synced_at')
            ->latest('ordered_at')
            ->limit($limit)
            ->get();

        if ($orders->isEmpty()) {
            $result['ok'] = true;
            $result['message'] = 'Semua pesanan Shopee sudah memakai angka escrow resmi.';
            $this->alerts()->resolveByCode('shopee.finance_sync_failed', $channel, 'Semua pesanan Shopee sudah memakai escrow resmi.');

            return $result;
        }

        $paidOrders = [];
        foreach ($orders as $order) {
            // Lewati pesanan manual/CSV/Accurate/checkout agar tidak menyumbat sinkron escrow API resmi.
            $rawSource = is_array($order->raw_payload) ? (string) ($order->raw_payload['source'] ?? '') : '';
            if (in_array($rawSource, ['manual_entry', 'accurate_faktur', 'csv_import', 'stock_checkout'], true)) {
                $order->update(['fee_source' => 'manual', 'fee_synced_at' => now()]);

                continue;
            }

            if ($order->status_unified === UnifiedOrderStatus::Cancelled) {
                $order->update([
                    'platform_fee' => 0,
                    'net_payout' => 0,
                    'fee_source' => 'none',
                    'fee_synced_at' => now(),
                ]);

                continue;
            }

            if (! in_array($order->status_unified->value, ErpReportService::PAID_STATUSES, true)) {
                $result['pending']++;

                continue;
            }

            $paidOrders[(string) $order->external_order_id] = $order;
        }

        $firstError = null;

        if ($paidOrders !== []) {
            $batch = $this->shopee->fetchEscrowDetailBatch($channel, array_keys($paidOrders));
            $batchItems = $batch['ok'] ? $batch['items'] : [];

            foreach ($paidOrders as $orderSn => $order) {
                $detail = $batchItems[$orderSn] ?? null;

                if ($detail === null) {
                    $detail = $this->shopee->fetchEscrowDetail($channel, $orderSn);
                }

                if (! ($detail['ok'] ?? false)) {
                    $result['errors']++;
                    $firstError ??= (string) ($detail['message'] ?? 'Gagal menarik escrow Shopee.');

                    continue;
                }

                if (! ($detail['settled'] ?? false)) {
                    $order->update(['fee_synced_at' => now()]);
                    $result['pending']++;

                    continue;
                }

                $order->update([
                    'platform_fee' => max(0, (int) ($detail['platform_fee'] ?? 0)),
                    'net_payout' => (int) ($detail['escrow_amount'] ?? 0),
                    'fee_source' => 'shopee_escrow',
                    'fee_synced_at' => now(),
                ]);
                $result['settled']++;
            }
        }

        $result['ok'] = $result['settled'] > 0 || $result['errors'] === 0;
        $result['message'] = "Escrow resmi Shopee: {$result['settled']} pesanan terekonsiliasi, {$result['pending']} menunggu escrow"
            .($result['errors'] > 0 ? ", {$result['errors']} gagal ({$firstError})." : '.');

        SyncLog::query()->create([
            'channel_id' => $channel->id,
            'direction' => 'inbound',
            'topic' => 'finance.shopee_escrow',
            'status' => $result['ok'] ? 'success' : 'failed',
            'message' => $result['message'],
            'created_at' => now(),
        ]);

        if ($result['ok']) {
            $this->alerts()->resolveByCode('shopee.finance_sync_failed', $channel, 'Sinkron Shopee Finance Escrow kembali normal.');
        } else {
            $this->alerts()->report(
                code: 'shopee.finance_sync_failed',
                title: 'Sinkron Escrow Keuangan Shopee gagal',
                message: $result['message'],
                channel: $channel,
                severity: SystemAlert::SEVERITY_WARNING,
                actionHint: 'Pastikan token Shopee aktif dan App memiliki izin Payment/Escrow di Shopee Open Platform.',
                actionUrl: '/channels',
            );
        }

        return $result;
    }
}
