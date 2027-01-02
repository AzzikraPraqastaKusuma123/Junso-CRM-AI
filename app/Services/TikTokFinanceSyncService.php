<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\OmnichannelOrder;
use App\Models\SyncLog;
use App\Models\SystemAlert;
use App\Services\Channels\TikTokShopAdapter;

/**
 * Mengisi potongan marketplace (komisi, biaya layanan, ongkir, pajak) dan dana cair
 * dengan angka RESMI dari TikTok Shop Finance API, bukan tebakan persentase.
 *
 * - Pesanan yang sudah cair  → /finance/202501/orders/{id}/statement_transactions (fee_source = tiktok_settled)
 * - Pesanan yang belum cair  → /finance/202507/orders/unsettled (fee_source = tiktok_estimate)
 * - Pesanan batal            → potongan 0, dana cair 0 (fee_source = none)
 */
class TikTokFinanceSyncService
{
    /** Kode error TikTok yang berarti izin/scope Finance belum diberikan. */
    private const SCOPE_ERROR_CODES = [105005, 36009004, 403];

    public function __construct(
        private readonly TikTokShopAdapter $tiktok,
        private readonly ?SystemAlertService $alerts = null,
    ) {}

    private function alerts(): SystemAlertService
    {
        return $this->alerts ?? app(SystemAlertService::class);
    }

    /**
     * @return array{ok: bool, message: string, settled: int, estimated: int, pending: int, errors: int}
     */
    public function sync(int $days = 60, int $limit = 100): array
    {
        $result = ['ok' => false, 'message' => '', 'settled' => 0, 'estimated' => 0, 'pending' => 0, 'errors' => 0];

        $channel = Channel::query()->where('code', ChannelCode::TikTok->value)->first();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            $result['message'] = 'TikTok Shop belum terhubung ke Production API.';

            return $result;
        }

        $since = now()->subDays(max(1, $days));
        $orders = OmnichannelOrder::query()
            ->where('channel_id', $channel->id)
            ->where('ordered_at', '>=', $since)
            ->where(fn ($q) => $q->whereNull('fee_source')->orWhereNotIn('fee_source', ['tiktok_settled', 'manual', 'none']))
            ->orderBy('fee_synced_at')
            ->latest('ordered_at')
            ->limit($limit)
            ->get();

        if ($orders->isEmpty()) {
            $result['ok'] = true;
            $result['message'] = 'Semua pesanan TikTok sudah memakai angka potongan resmi.';

            return $result;
        }

        $this->tiktok->ensureFreshToken($channel);

        // Perkiraan resmi untuk pesanan yang belum cair (satu panggilan per halaman).
        $unsettled = $this->tiktok->fetchUnsettledOrderTransactions($channel, $since->copy()->subDay());
        if (! $unsettled['ok'] && $this->isScopeError($unsettled['code'] ?? 0, $unsettled['message'] ?? '')) {
            return $this->fail($result, $channel, $unsettled['message'] ?? '');
        }
        $estimates = $unsettled['orders'];

        $firstError = $unsettled['ok'] ? null : ($unsettled['message'] ?? null);

        foreach ($orders as $order) {
            // Lewati pesanan manual/CSV/Accurate/checkout agar tidak menyumbat antrean Finance API resmi.
            $rawSource = is_array($order->raw_payload) ? (string) ($order->raw_payload['source'] ?? '') : '';
            if (in_array($rawSource, ['manual_entry', 'accurate_faktur', 'csv_import', 'stock_checkout'], true)) {
                $order->update(['fee_source' => 'manual', 'fee_synced_at' => now()]);

                continue;
            }

            if ($order->status_unified === UnifiedOrderStatus::Cancelled) {
                $order->update(['platform_fee' => 0, 'net_payout' => 0, 'fee_source' => 'none', 'fee_synced_at' => now()]);

                continue;
            }

            $externalId = (string) $order->external_order_id;

            if (isset($estimates[$externalId])) {
                $this->applyEstimate($order, $estimates[$externalId]);
                $result['estimated']++;

                continue;
            }

            if (! in_array($order->status_unified->value, ErpReportService::PAID_STATUSES, true)) {
                $result['pending']++;

                continue;
            }

            $res = $this->tiktok->fetchOrderStatementTransactions($channel, $externalId);
            if (! $res['ok']) {
                if ($this->isScopeError($res['code'] ?? 0, $res['message'] ?? '')) {
                    return $this->fail($result, $channel, (string) ($res['message'] ?? ''));
                }
                $result['errors']++;
                $firstError ??= (string) ($res['message'] ?? 'Error tidak diketahui');

                continue;
            }

            if (! ($res['settled'] ?? false)) {
                $order->update(['fee_synced_at' => now()]);
                $result['pending']++;

                continue;
            }

            $this->applySettlement($order, $res);
            $result['settled']++;
        }

        $result['ok'] = $result['settled'] + $result['estimated'] > 0 || $result['errors'] === 0;
        $result['message'] = "Potongan resmi TikTok: {$result['settled']} pesanan cair, {$result['estimated']} perkiraan TikTok, {$result['pending']} belum ada angka"
            .($result['errors'] > 0 ? ", {$result['errors']} gagal ({$firstError})." : '.');

        SyncLog::query()->create([
            'channel_id' => $channel->id,
            'direction' => 'inbound',
            'topic' => 'finance.fees',
            'status' => $result['ok'] ? 'success' : 'failed',
            'message' => $result['message'],
            'created_at' => now(),
        ]);

        if ($result['ok']) {
            $this->alerts()->resolveByCode('tiktok.finance_sync_failed', $channel, 'Sinkron TikTok Finance API kembali normal.');
        } else {
            $this->alerts()->report(
                code: 'tiktok.finance_sync_failed',
                title: 'Sinkron TikTok Finance API gagal',
                message: $result['message'],
                channel: $channel,
                severity: SystemAlert::SEVERITY_WARNING,
                actionHint: 'Pastikan scope seller.finance.info aktif dan token TikTok Shop valid di menu Toko Online.',
                actionUrl: '/channels',
            );
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $res
     */
    public function applySettlement(OmnichannelOrder $order, array $res): void
    {
        $settlement = (int) ($res['settlement_amount'] ?? 0);
        $fee = (int) ($res['platform_fee'] ?? 0);

        $order->update([
            'platform_fee' => max(0, $fee),
            'net_payout' => $settlement,
            'fee_source' => 'tiktok_settled',
            'fee_synced_at' => now(),
        ]);
    }

    /**
     * @param  array{est_settlement_amount: int, est_fee_tax_amount: int, est_shipping_cost_amount: int}  $estimate
     */
    private function applyEstimate(OmnichannelOrder $order, array $estimate): void
    {
        $order->update([
            'platform_fee' => max(0, $estimate['est_fee_tax_amount'] + $estimate['est_shipping_cost_amount']),
            'net_payout' => $estimate['est_settlement_amount'],
            'fee_source' => 'tiktok_estimate',
            'fee_synced_at' => now(),
        ]);
    }

    private function isScopeError(int|string $code, string $message): bool
    {
        $lower = strtolower($message);
        $isExpired = str_contains($lower, 'expired credentials')
            || str_contains($lower, 'token has expired')
            || str_contains($lower, 'access token is invalid');

        if ($isExpired) {
            return false;
        }

        return in_array((int) $code, self::SCOPE_ERROR_CODES, true)
            || str_contains($lower, 'permission')
            || str_contains($lower, 'scope')
            || str_contains($lower, 'forbidden')
            || str_contains($lower, 'not authorized');
    }

    /**
     * @param  array{ok: bool, message: string, settled: int, estimated: int, pending: int, errors: int}  $result
     * @return array{ok: bool, message: string, settled: int, estimated: int, pending: int, errors: int}
     */
    private function fail(array $result, Channel $channel, string $detail): array
    {
        $result['message'] = 'TikTok Finance API membutuhkan izin scope "seller.finance.info" di TikTok Shop Partner Center. Detail: '.$detail;

        SyncLog::query()->create([
            'channel_id' => $channel->id,
            'direction' => 'inbound',
            'topic' => 'finance.fees',
            'status' => 'failed',
            'message' => $result['message'],
            'created_at' => now(),
        ]);

        $this->alerts()->report(
            code: 'tiktok.finance_sync_failed',
            title: 'Izin TikTok Finance API (seller.finance.info) bermasalah',
            message: $result['message'],
            channel: $channel,
            severity: SystemAlert::SEVERITY_WARNING,
            actionHint: 'Aktifkan scope seller.finance.info di TikTok Partner Center lalu Sambungkan Ulang di Toko Online.',
            actionUrl: '/channels',
        );

        return $result;
    }
}
