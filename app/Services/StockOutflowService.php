<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\InventoryMovement;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Ringkasan "Pesanan dan Stok Keluar" untuk halaman Stok Gudang.
 *
 * Hanya membaca riwayat gerak stok dan pesanan. Tidak pernah memotong
 * stok, sehingga pesanan lama tidak terpotong ulang. Pemotongan tetap
 * dilakukan InventoryService::deductForOrder yang idempoten per
 * nomor pesanan dan kode barang.
 */
class StockOutflowService
{
    /**
     * @return array{
     *     channels: list<array{code: string, name: string, pcs_today: int, pcs_7d: int, pcs_30d: int, orders_30d: int}>,
     *     waiting: list<array{id: int, order_number: string, channel: string, channel_code: string, buyer_name: string|null, ordered_at: string|null, status: string, pcs: int, items: string, stock_deducted: bool}>,
     *     products: list<array{id: int, sku: string, name: string, on_hand: int, waiting: int, physical: int, sellable: int, out_30d: int}>,
     *     totals: array{waiting_orders: int, waiting_pcs: int, out_7d: int, out_30d: int}
     * }
     */
    public function summary(?Carbon $now = null): array
    {
        $now ??= now();
        $since30 = $now->copy()->subDays(30)->startOfDay();
        $since7 = $now->copy()->subDays(7)->startOfDay();
        $today = $now->copy()->startOfDay();

        // Ambil sedikit lebih lama: faktur yang diimpor belakangan tetap
        // dihitung menurut tanggal pesanannya.
        $movements = InventoryMovement::query()
            ->where('created_at', '>=', $since30->copy()->subDays(30))
            ->where(function ($q): void {
                $q->where('source', 'like', 'order_%')
                    ->orWhereIn('source', ['accurate_faktur', 'manual_order_update']);
            })
            ->get(['master_sku_id', 'delta', 'source', 'reference_id', 'created_at']);

        $orderNumbers = $movements
            ->map(fn (InventoryMovement $m): string => $this->orderNumberOf($m->reference_id))
            ->filter()
            ->unique()
            ->values();

        $orderInfo = $orderNumbers->isEmpty()
            ? collect()
            : OmnichannelOrder::query()
                ->with('channel:id,code')
                ->whereIn('order_number', $orderNumbers)
                ->get(['id', 'order_number', 'channel_id', 'ordered_at'])
                ->keyBy('order_number');
        $orderChannel = $orderInfo->map(fn (OmnichannelOrder $o): ?string => $o->channel?->code->value);

        $channels = Channel::query()->orderBy('id')->get(['id', 'code', 'name']);
        $byChannel = [];
        foreach ($channels as $channel) {
            $byChannel[$channel->code->value] = [
                'code' => $channel->code->value,
                'name' => $channel->code->label(),
                'pcs_today' => 0,
                'pcs_7d' => 0,
                'pcs_30d' => 0,
                'orders' => [],
            ];
        }

        $outPerSku = [];

        foreach ($movements as $m) {
            $orderNumber = $this->orderNumberOf($m->reference_id);
            $code = $this->channelOf($m->source, $orderNumber, $orderChannel);

            if ($code === null || ! isset($byChannel[$code])) {
                continue;
            }

            // Tanggal jual mengikuti tanggal pesanan atau faktur, bukan tanggal impor.
            $soldAt = $orderInfo->get($orderNumber)?->ordered_at ?? $m->created_at;
            if ($m->delta < 0 && $soldAt < $since30) {
                continue;
            }
            if ($m->delta > 0) {
                $soldAt = $m->created_at;
            }

            // Stok keluar dihitung bersih: potongan pesanan dikurangi stok
            // yang kembali karena pesanan batal.
            $out = -$m->delta;
            $byChannel[$code]['pcs_30d'] += $out;
            if ($soldAt >= $since7) {
                $byChannel[$code]['pcs_7d'] += $out;
            }
            if ($soldAt >= $today) {
                $byChannel[$code]['pcs_today'] += $out;
            }
            if ($m->delta < 0 && $orderNumber !== '') {
                $byChannel[$code]['orders'][$orderNumber] = true;
            }

            $outPerSku[$m->master_sku_id] = ($outPerSku[$m->master_sku_id] ?? 0) + $out;
        }

        $channelRows = array_values(array_map(fn (array $row): array => [
            'code' => $row['code'],
            'name' => $row['name'],
            'pcs_today' => max(0, $row['pcs_today']),
            'pcs_7d' => max(0, $row['pcs_7d']),
            'pcs_30d' => max(0, $row['pcs_30d']),
            'orders_30d' => count($row['orders']),
        ], $byChannel));

        [$waitingRows, $waitingPerSku] = $this->waitingOrders();

        $skuIds = array_unique(array_merge(
            array_keys($waitingPerSku),
            array_keys(array_filter($outPerSku, fn (int $q): bool => $q > 0)),
        ));

        $products = $skuIds === []
            ? []
            : MasterSku::query()
                ->whereIn('id', $skuIds)
                ->where('is_bundle', false)
                ->orderBy('name')
                ->get(['id', 'sku', 'name', 'stock_on_hand'])
                ->map(function (MasterSku $sku) use ($waitingPerSku, $outPerSku): array {
                    $deducted = $waitingPerSku[$sku->id]['deducted'] ?? 0;
                    $notDeducted = $waitingPerSku[$sku->id]['not_deducted'] ?? 0;
                    $onHand = (int) $sku->stock_on_hand;

                    return [
                        'id' => $sku->id,
                        'sku' => $sku->sku,
                        'name' => $sku->name,
                        'on_hand' => $onHand,
                        'waiting' => $deducted + $notDeducted,
                        // Pesanan yang stoknya sudah terpotong masih ada fisiknya
                        // di rak sampai dikemas dan dikirim.
                        'physical' => $onHand + $deducted,
                        'sellable' => $onHand - $notDeducted,
                        'out_30d' => max(0, $outPerSku[$sku->id] ?? 0),
                    ];
                })
                ->sortByDesc(fn (array $p): int => $p['waiting'] * 100000 + $p['out_30d'])
                ->values()
                ->all();

        return [
            'channels' => $channelRows,
            'waiting' => $waitingRows,
            'products' => $products,
            'totals' => [
                'waiting_orders' => count($waitingRows),
                'waiting_pcs' => array_sum(array_column($waitingRows, 'pcs')),
                'out_7d' => array_sum(array_column($channelRows, 'pcs_7d')),
                'out_30d' => array_sum(array_column($channelRows, 'pcs_30d')),
            ],
        ];
    }

    /**
     * Pesanan yang sudah dibayar dan menunggu dikemas.
     *
     * @return array{0: list<array<string, mixed>>, 1: array<int, array{deducted: int, not_deducted: int}>}
     */
    private function waitingOrders(): array
    {
        $orders = OmnichannelOrder::query()
            ->with(['channel:id,code', 'items.masterSku.bundleItems.component'])
            ->whereIn('status_unified', [
                UnifiedOrderStatus::ReadyToShip->value,
                UnifiedOrderStatus::Processing->value,
            ])
            ->orderBy('ordered_at')
            ->limit(200)
            ->get();

        $references = InventoryMovement::query()
            ->whereIn('reference_id', $orders->flatMap(fn (OmnichannelOrder $o): Collection => $o->items
                ->flatMap(fn ($item): array => $this->componentsOf($item->masterSku, (int) $item->qty))
                ->map(fn (array $c): string => $o->order_number.':sku:'.$c['sku']->sku))
                ->unique()
                ->values())
            ->where('delta', '<', 0)
            ->pluck('reference_id')
            ->flip();

        $rows = [];
        $perSku = [];

        foreach ($orders as $order) {
            $pcs = 0;
            $labels = [];
            $deductedAny = false;

            foreach ($order->items as $item) {
                $pcs += (int) $item->qty;
                $labels[] = $item->qty.'x '.($item->masterSku?->name ?? $item->product_name ?? 'Produk');

                foreach ($this->componentsOf($item->masterSku, (int) $item->qty) as $c) {
                    $deducted = $references->has($order->order_number.':sku:'.$c['sku']->sku);
                    $deductedAny = $deductedAny || $deducted;
                    $key = $deducted ? 'deducted' : 'not_deducted';
                    $perSku[$c['sku']->id] ??= ['deducted' => 0, 'not_deducted' => 0];
                    $perSku[$c['sku']->id][$key] += $c['qty'];
                }
            }

            $rows[] = [
                'id' => $order->id,
                'order_number' => (string) $order->order_number,
                'channel' => $order->channel?->code->label() ?? '-',
                'channel_code' => $order->channel?->code->value ?? '',
                'buyer_name' => $order->buyer_name,
                'ordered_at' => $order->ordered_at?->toIso8601String(),
                'status' => $order->status_unified->value,
                'pcs' => $pcs,
                'items' => implode(', ', $labels),
                'stock_deducted' => $deductedAny,
            ];
        }

        return [$rows, $perSku];
    }

    /**
     * Pecah produk paket menjadi barang fisik penyusunnya.
     *
     * @return list<array{sku: MasterSku, qty: int}>
     */
    private function componentsOf(?MasterSku $sku, int $qty): array
    {
        if ($sku === null || $qty <= 0) {
            return [];
        }

        if (! $sku->is_bundle) {
            return [['sku' => $sku, 'qty' => $qty]];
        }

        $parts = [];
        foreach ($sku->bundleItems as $bundleItem) {
            if ($bundleItem->component !== null && $bundleItem->qty > 0) {
                $parts[] = ['sku' => $bundleItem->component, 'qty' => $bundleItem->qty * $qty];
            }
        }

        return $parts;
    }

    private function orderNumberOf(?string $referenceId): string
    {
        if ($referenceId === null || ! str_contains($referenceId, ':sku:')) {
            return '';
        }

        return (string) strstr($referenceId, ':sku:', true);
    }

    /**
     * @param  Collection<string, string|null>  $orderChannel
     */
    private function channelOf(string $source, string $orderNumber, Collection $orderChannel): ?string
    {
        if (str_starts_with($source, 'order_cancel_')) {
            return substr($source, strlen('order_cancel_'));
        }

        if (str_starts_with($source, 'order_')) {
            return substr($source, strlen('order_'));
        }

        $code = $orderChannel->get($orderNumber);

        if ($code !== null) {
            return $code;
        }

        // Faktur Accurate tanpa pesanan tercatat dianggap penjualan langsung.
        return $source === 'accurate_faktur' ? ChannelCode::OfflineEvent->value : null;
    }
}
