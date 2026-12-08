<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\SyncLog;
use App\Models\SystemAlert;
use App\Services\Channels\ShopeeAdapter;

/**
 * Memantau kesehatan toko Shopee (v2.account_health.get_shop_performance)
 * dan daftar pengajuan retur/komplain aktif (v2.returns.get_return_list),
 * lalu menyimpan snapshot real di channel.credentials dan memicu/memulihkan alert.
 */
class ShopeeHealthMonitorService
{
    private const OPEN_RETURN_STATUSES = [
        'REQUESTED',
        'ACCEPTED',
        'JUDGING',
        'PROCESSING',
        'SELLER_DISPUTE',
    ];

    public function __construct(
        private readonly ShopeeAdapter $shopee,
        private readonly ?SystemAlertService $alerts = null,
    ) {}

    private function alerts(): SystemAlertService
    {
        return $this->alerts ?? app(SystemAlertService::class);
    }

    /**
     * @return array{ok: bool, rating: int|null, overall_label: string|null, open_returns_count: int, message: string}
     */
    public function sync(?Channel $channel = null): array
    {
        $channel ??= Channel::query()->where('code', ChannelCode::Shopee->value)->first();
        if ($channel === null || ! $this->shopee->isConfigured($channel)) {
            return [
                'ok' => false,
                'rating' => null,
                'overall_label' => null,
                'open_returns_count' => 0,
                'message' => 'Shopee belum terhubung ke Production API.',
            ];
        }

        $perf = $this->shopee->fetchShopPerformance($channel);
        $ret = $this->shopee->fetchReturns($channel, 14);

        $openReturns = array_values(array_filter(
            $ret['returns'],
            fn (array $row): bool => in_array(strtoupper((string) ($row['status'] ?? '')), self::OPEN_RETURN_STATUSES, true)
        ));
        $openCount = count($openReturns);

        $creds = is_array($channel->credentials) ? $channel->credentials : [];
        $creds['shopee_health'] = [
            'checked_at' => now()->toIso8601String(),
            'performance_ok' => $perf['ok'],
            'rating' => $perf['rating'],
            'overall_label' => $perf['overall_label'],
            'metrics' => array_slice($perf['metrics'], 0, 12),
            'returns_ok' => $ret['ok'],
            'open_returns_count' => $openCount,
            'open_returns' => array_slice($openReturns, 0, 10),
        ];
        $channel->update(['credentials' => $creds]);

        if ($ret['ok']) {
            if ($openCount > 0) {
                $sampleOrders = implode(', ', array_slice(array_column($openReturns, 'order_sn'), 0, 3));
                $this->alerts()->report(
                    code: 'shopee.returns_pending',
                    title: "Ada {$openCount} pengajuan retur/komplain Shopee aktif",
                    message: "Segera tinjau pengajuan retur Shopee ({$sampleOrders}".($openCount > 3 ? ', dst.' : '').') agar tidak berdampak pada performa toko.',
                    channel: $channel,
                    severity: SystemAlert::SEVERITY_WARNING,
                    actionHint: 'Buka Shopee Seller Center → Pengembalian/Pembatalan untuk memproses retur aktif.',
                    actionUrl: '/channels',
                    context: ['open_returns_count' => $openCount],
                );
            } else {
                $this->alerts()->resolveByCode('shopee.returns_pending', $channel, 'Tidak ada pengajuan retur Shopee aktif.');
            }
        }

        if ($perf['ok'] && $perf['rating'] !== null) {
            if ($perf['rating'] <= 2) {
                $this->alerts()->report(
                    code: 'shopee.account_health_warning',
                    title: 'Kesehatan Toko Shopee perlu perhatian ('.$perf['overall_label'].')',
                    message: 'Shopee Account Health melaporkan peringkat toko "'.$perf['overall_label'].'". Cek tingkat pembatalan, keterlambatan kirim, dan poin penalti.',
                    channel: $channel,
                    severity: SystemAlert::SEVERITY_WARNING,
                    actionHint: 'Periksa metrik kesehatan toko di Shopee Seller Center agar tidak terkena pembatasan.',
                    actionUrl: '/channels',
                    context: ['rating' => $perf['rating']],
                );
            } else {
                $this->alerts()->resolveByCode('shopee.account_health_warning', $channel, 'Kesehatan toko Shopee kembali '.$perf['overall_label'].'.');
            }
        }

        $ok = $perf['ok'] || $ret['ok'];
        $msg = $ok
            ? 'Kesehatan Shopee: '.($perf['overall_label'] ?? 'tersedia').", {$openCount} retur aktif."
            : 'Gagal membaca kesehatan/retur Shopee: '.trim($perf['message'].' '.$ret['message']);

        SyncLog::query()->create([
            'channel_id' => $channel->id,
            'direction' => 'inbound',
            'topic' => 'shopee.health_returns',
            'status' => $ok ? 'success' : 'failed',
            'message' => mb_substr($msg, 0, 500),
            'created_at' => now(),
        ]);

        return [
            'ok' => $ok,
            'rating' => $perf['rating'],
            'overall_label' => $perf['overall_label'],
            'open_returns_count' => $openCount,
            'message' => $msg,
        ];
    }
}
