<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\InventoryMovement;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\SyncLog;
use App\Models\SystemAlert;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Services\Channels\ChannelRegistry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Manajemen stok master pusat, bundle BOM, buku besar mutasi stok (ledger),
 * dan push stok terhitung (effectiveStock - safety_buffer) ke seluruh kanal.
 */
class InventoryService
{
    public function __construct(
        private readonly ChannelRegistry $registry,
        private readonly CrmSettingsService $settings,
        private readonly SystemAlertService $alerts,
    ) {}

    /**
     * @throws ValidationException
     */
    public function adjustStock(
        MasterSku $sku,
        int $delta,
        string $source,
        ?string $referenceId = null,
        ?string $note = null,
        ?Channel $skipChannel = null,
        bool $idempotent = false,
        ?Warehouse $warehouse = null,
        bool $pushToChannels = true,
        ?Carbon $occurredAt = null,
    ): ?MasterSku {
        if ($sku->is_bundle) {
            throw ValidationException::withMessages([
                'delta' => 'Stok SKU bundle dihitung otomatis dari komponen penyusunnya.',
            ]);
        }

        // Gudang selain Online Shop punya stok sendiri dan tidak dikirim ke marketplace.
        if ($warehouse !== null && ! $warehouse->is_primary) {
            return $this->adjustSecondaryStock($sku, $warehouse, $delta, $source, $referenceId, $note, $idempotent, $occurredAt);
        }

        $primaryId = $warehouse?->id ?? Warehouse::query()->where('is_primary', true)->value('id');

        $updated = DB::transaction(function () use ($sku, $delta, $source, $referenceId, $note, $idempotent, $primaryId, $occurredAt): ?MasterSku {
            // Kunci baris SKU dulu, baru cek idempoten: dua proses yang memotong
            // stok untuk pesanan yang sama (webhook + sinkron terjadwal) antre di
            // sini, sehingga stok tidak terpotong dua kali.
            /** @var MasterSku $locked */
            $locked = MasterSku::query()->whereKey($sku->id)->lockForUpdate()->firstOrFail();

            if ($idempotent && $referenceId !== null) {
                $alreadyExists = InventoryMovement::query()
                    ->where('master_sku_id', $sku->id)
                    ->where('source', $source)
                    ->where('reference_id', $referenceId)
                    ->exists();

                if ($alreadyExists) {
                    return null;
                }
            }

            $before = $locked->stock_on_hand;
            $after = max(0, $before + $delta);
            $actualDelta = $after - $before;

            $locked->update(['stock_on_hand' => $after]);

            InventoryMovement::query()->create([
                'master_sku_id' => $locked->id,
                'warehouse_id' => $primaryId,
                'delta' => $actualDelta,
                'stock_after' => $after,
                'source' => $source,
                'reference_id' => $referenceId,
                'note' => $note,
                'created_at' => $occurredAt !== null ? $occurredAt->copy()->utc() : now(),
            ]);

            // Konsumsi batch FEFO (First-Expired First-Out) saat stok utama keluar.
            if ($actualDelta < 0) {
                $remainingToConsume = abs($actualDelta);
                $batches = \App\Models\StockBatch::query()
                    ->where('master_sku_id', $locked->id)
                    ->where('qty_remaining', '>', 0)
                    ->orderByRaw('CASE WHEN expired_at IS NULL THEN 1 ELSE 0 END')
                    ->orderBy('expired_at')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                foreach ($batches as $batch) {
                    if ($remainingToConsume <= 0) {
                        break;
                    }
                    $take = min($remainingToConsume, (int) $batch->qty_remaining);
                    if ($take > 0) {
                        $batch->decrement('qty_remaining', $take);
                        $remainingToConsume -= $take;
                    }
                }
            }

            return $locked->refresh();
        });

        if ($updated !== null && $pushToChannels && $this->settings->get('auto_sync_stock')) {
            $this->pushSkuAndParentBundles($updated, skipChannel: $skipChannel);
        }

        if ($updated !== null) {
            try {
                app(StockAlertService::class)->evaluateSku($updated);
            } catch (Throwable) {
                // Notifikasi stok menipis tidak boleh menggagalkan mutasi stok utama.
            }
        }

        return $updated;
    }

    /**
     * Ubah stok gudang selain Online Shop. Baris SKU tetap dikunci supaya
     * antrean sama dengan alur stok utama dan idempoten tetap aman.
     */
    public static function isEventSale(OmnichannelOrder $order): bool
    {
        $payload = is_array($order->raw_payload) ? $order->raw_payload : [];

        return trim((string) ($payload['event_name'] ?? '')) !== '';
    }

    private function adjustSecondaryStock(
        MasterSku $sku,
        Warehouse $warehouse,
        int $delta,
        string $source,
        ?string $referenceId,
        ?string $note,
        bool $idempotent,
        ?Carbon $occurredAt = null,
    ): ?MasterSku {
        return DB::transaction(function () use ($sku, $warehouse, $delta, $source, $referenceId, $note, $idempotent, $occurredAt): ?MasterSku {
            /** @var MasterSku $locked */
            $locked = MasterSku::query()->whereKey($sku->id)->lockForUpdate()->firstOrFail();

            if ($idempotent && $referenceId !== null) {
                $alreadyExists = InventoryMovement::query()
                    ->where('master_sku_id', $sku->id)
                    ->where('source', $source)
                    ->where('reference_id', $referenceId)
                    ->exists();

                if ($alreadyExists) {
                    return null;
                }
            }

            $row = WarehouseStock::query()->firstOrCreate(
                ['warehouse_id' => $warehouse->id, 'master_sku_id' => $locked->id],
                ['qty' => 0],
            );

            $before = (int) $row->qty;
            $after = max(0, $before + $delta);

            $row->update(['qty' => $after]);

            InventoryMovement::query()->create([
                'master_sku_id' => $locked->id,
                'warehouse_id' => $warehouse->id,
                'delta' => $after - $before,
                'stock_after' => $after,
                'source' => $source,
                'reference_id' => $referenceId,
                'note' => $note,
                // Simpan dalam UTC seperti stok utama, supaya saldo awal setelah pukul 17.00 WIB tidak tercatat 7 jam lebih maju.
                'created_at' => $occurredAt !== null ? $occurredAt->copy()->utc() : now(),
            ]);

            return $locked;
        });
    }

    /**
     * Gudang yang dipakai pesanan. Penjualan event, yaitu pesanan kanal Event
     * yang punya nama acara, memakai Gudang Event. Pesanan offline biasa dan
     * pesanan event lama yang dulu sudah memotong stok Online Shop tetap di Online Shop.
     */
    public function warehouseForOrder(OmnichannelOrder $order): ?Warehouse
    {
        $order->loadMissing('channel');

        if ($order->channel?->code !== ChannelCode::OfflineEvent || ! self::isEventSale($order)) {
            return null;
        }

        $event = Warehouse::query()->where('code', Warehouse::EVENT)->first();
        if ($event === null) {
            return null;
        }

        $first = InventoryMovement::query()
            ->where('source', 'order_'.ChannelCode::OfflineEvent->value)
            ->where('reference_id', 'like', $order->order_number.':sku:%')
            ->orderBy('id')
            ->first(['id', 'warehouse_id']);

        if ($first !== null && $first->warehouse_id !== $event->id) {
            return null;
        }

        return $event;
    }

    /**
     * Kurangi stok pusat (atau komponen jika order memuat SKU bundle) saat pesanan
     * berstatus aktif/dibayar secara idempoten dengan kunci reference SKU yang deterministik.
     */
    public function deductForOrder(OmnichannelOrder $order, ?Channel $originChannel = null): void
    {
        if (! in_array($order->status_unified, [
            UnifiedOrderStatus::ReadyToShip,
            UnifiedOrderStatus::Processing,
            UnifiedOrderStatus::Shipped,
            UnifiedOrderStatus::Completed,
        ], true)) {
            return;
        }

        $order->loadMissing('channel', 'items.masterSku.bundleItems.component');
        $channelCode = $order->channel?->code->value ?? 'unknown';
        $source = 'order_'.$channelCode;
        $warehouse = $this->warehouseForOrder($order);

        foreach ($this->aggregateSkuDeductions($order) as $entry) {
            /** @var MasterSku $sku */
            $sku = $entry['sku'];

            $this->adjustStock(
                sku: $sku,
                delta: -$entry['qty'],
                source: $source,
                referenceId: $entry['reference_id'],
                note: $entry['note'],
                skipChannel: $originChannel,
                idempotent: true,
                warehouse: $warehouse,
            );
        }
    }

    /**
     * Kembalikan stok yang sebelumnya terpotong apabila pesanan dibatalkan.
     */
    public function restoreForCancelledOrder(OmnichannelOrder $order, ?Channel $originChannel = null): void
    {
        if ($order->status_unified !== UnifiedOrderStatus::Cancelled) {
            return;
        }

        $order->loadMissing('channel', 'items.masterSku.bundleItems.component');
        $channelCode = $order->channel?->code->value ?? 'unknown';
        $deductSource = 'order_'.$channelCode;
        $restoreSource = 'order_cancel_'.$channelCode;

        foreach ($this->aggregateSkuDeductions($order) as $entry) {
            /** @var MasterSku $sku */
            $sku = $entry['sku'];

            $deduction = InventoryMovement::query()
                ->with('warehouse')
                ->where('master_sku_id', $sku->id)
                ->where('source', $deductSource)
                ->where('reference_id', $entry['reference_id'])
                ->first();

            if ($deduction !== null && (int) $deduction->delta < 0) {
                // Kembalikan tepat sebesar yang dulu terpotong agar tidak menciptakan stok hantu.
                $this->adjustStock(
                    sku: $sku,
                    delta: abs((int) $deduction->delta),
                    source: $restoreSource,
                    referenceId: $entry['reference_id'],
                    note: 'Batal '.$entry['note'],
                    skipChannel: $originChannel,
                    idempotent: true,
                    warehouse: $deduction->warehouse,
                );
            }
        }
    }

    public function countLowStockSkus(): int
    {
        return MasterSku::query()
            ->with('bundleItems.component')
            ->where('is_active', true)
            ->get()
            ->filter(fn (MasterSku $sku): bool => $sku->isLowStock())
            ->count();
    }

    /**
     * Dorong stok terhitung (effectiveStock - safety_buffer) SKU & semua bundle
     * yang memakai komponen tersebut ke seluruh kanal aktif.
     *
     * @return array{pushed: int, failed: int}
     */
    public function pushSkuAndParentBundles(MasterSku $sku, ?Channel $onlyChannel = null, ?Channel $skipChannel = null): array
    {
        $sku->loadMissing('usedInBundles.bundle');
        $targets = collect([$sku]);

        foreach ($sku->usedInBundles as $usage) {
            if ($usage->bundle !== null) {
                $targets->push($usage->bundle);
            }
        }

        $summary = ['pushed' => 0, 'failed' => 0];

        foreach ($targets->unique('id') as $targetSku) {
            $res = $this->pushSkuToChannels($targetSku, $onlyChannel, $skipChannel);
            $summary['pushed'] += $res['pushed'];
            $summary['failed'] += $res['failed'];
        }

        return $summary;
    }

    /**
     * @return array{pushed: int, failed: int}
     */
    public function pushSkuToChannels(MasterSku $sku, ?Channel $onlyChannel = null, ?Channel $skipChannel = null): array
    {
        $available = max(0, $sku->effectiveStock() - $sku->safety_buffer);
        $pushed = 0;
        $failed = 0;

        $listings = $sku->listings()
            ->with('channel')
            ->where('sync_stock', true)
            ->get();

        foreach ($listings as $listing) {
            $channel = $listing->channel;
            if ($channel === null || ! $channel->is_active) {
                continue;
            }

            if ($onlyChannel !== null && $channel->id !== $onlyChannel->id) {
                continue;
            }

            if ($skipChannel !== null && $channel->id === $skipChannel->id) {
                continue;
            }

            // Abaikan listing placeholder dummy lama (TIKTOK-1..8 / SHOPEE-1..8 tanpa ID varian asli)
            // agar tidak mendorong ID palsu ke API toko asli.
            if (
                trim((string) $listing->external_variant_id) === ''
                && preg_match('/^(TIKTOK|SHOPEE)-\d+$/i', (string) $listing->external_product_id) === 1
            ) {
                continue;
            }

            $adapter = $this->registry->resolve($channel->code);
            if (method_exists($adapter, 'isConfigured') && ! $adapter->isConfigured($channel)) {
                continue;
            }
            $ok = false;
            $message = null;

            try {
                $ok = $adapter->pushStock($channel, $listing, $available);
                $message = $ok
                    ? "Stok {$sku->sku} disinkronkan ke {$channel->code->label()} ({$available})."
                    : "Channel {$channel->code->label()} menolak pembaruan stok {$sku->sku}.";
            } catch (Throwable $e) {
                $ok = false;
                $message = "Gagal push stok {$sku->sku} ke {$channel->code->label()}: {$e->getMessage()}";
            }

            $alertCode = mb_substr($channel->code->value.'.stock_push_failed.'.strtolower($sku->sku), 0, 80);

            if ($ok) {
                $listing->update([
                    'last_synced_stock' => $available,
                    'last_synced_at' => now(),
                ]);
                $pushed++;
                $this->alerts->resolveByCode($alertCode, $channel, "Push stok {$sku->sku} kembali berhasil.");
            } else {
                $failed++;
                $this->alerts->report(
                    code: $alertCode,
                    title: "Gagal update stok {$sku->sku} ke {$channel->code->label()}",
                    message: (string) $message,
                    channel: $channel,
                    severity: SystemAlert::SEVERITY_CRITICAL,
                    actionHint: "Periksa koneksi {$channel->code->label()} dan pastikan SKU {$sku->sku} masih aktif di toko.",
                    actionUrl: '/channels',
                    context: ['sku' => $sku->sku, 'available_stock' => $available],
                );
            }

            SyncLog::query()->create([
                'channel_id' => $channel->id,
                'direction' => 'outbound',
                'topic' => 'stock.push',
                'external_id' => $sku->sku,
                'status' => $ok ? 'success' : 'failed',
                'message' => $message,
                'payload' => ['sku' => $sku->sku, 'available_stock' => $available],
                'created_at' => now(),
            ]);
        }

        return ['pushed' => $pushed, 'failed' => $failed];
    }

    /**
     * Ambil snapshot kebutuhan stok fisik per master_sku_id saat pesanan masih berstatus aktif.
     *
     * @return array<int, int>
     */
    public function snapshotActiveSkuCounts(OmnichannelOrder $order): array
    {
        if (! $this->isActiveStockStatus($order->status_unified)) {
            return [];
        }

        $order->loadMissing('items.masterSku.bundleItems.component');
        $map = [];
        foreach ($this->aggregateSkuDeductions($order) as $entry) {
            /** @var MasterSku $sku */
            $sku = $entry['sku'];
            $map[$sku->id] = ($map[$sku->id] ?? 0) + $entry['qty'];
        }

        return $map;
    }

    /**
     * Selaraskan selisih stok saat pesanan offline/manual diupdate (ubah qty atau status batal/aktif).
     *
     * @param  array<int, int>  $beforeCounts
     */
    public function reconcileEditedOrder(OmnichannelOrder $order, array $beforeCounts): void
    {
        $afterCounts = $this->snapshotActiveSkuCounts($order);
        $warehouse = $this->warehouseForOrder($order);
        $skuIds = array_unique([...array_keys($beforeCounts), ...array_keys($afterCounts)]);

        foreach ($skuIds as $skuId) {
            $diff = ($beforeCounts[$skuId] ?? 0) - ($afterCounts[$skuId] ?? 0);
            if ($diff === 0) {
                continue;
            }

            $sku = MasterSku::query()->find($skuId);
            if ($sku === null || $sku->is_bundle) {
                continue;
            }

            $this->adjustStock(
                sku: $sku,
                delta: $diff,
                source: 'manual_order_update',
                referenceId: $order->order_number.':edit:'.now()->format('YmdHis'),
                note: 'Update pesanan '.$order->order_number,
                skipChannel: null,
                idempotent: false,
                warehouse: $warehouse,
            );
        }
    }

    private function isActiveStockStatus(UnifiedOrderStatus $status): bool
    {
        return in_array($status, [
            UnifiedOrderStatus::ReadyToShip,
            UnifiedOrderStatus::Processing,
            UnifiedOrderStatus::Shipped,
            UnifiedOrderStatus::Completed,
        ], true);
    }

    /**
     * Gabungkan pemakaian stok per SKU fisik menggunakan reference_id deterministik
     * agar sync ulang order tidak pernah memotong stok dua kali meski baris order_items diganti.
     *
     * @return list<array{sku: MasterSku, qty: int, reference_id: string, note: string}>
     */
    private function aggregateSkuDeductions(OmnichannelOrder $order): array
    {
        $buckets = [];

        foreach ($order->items as $item) {
            $sku = $item->masterSku;
            if ($sku === null) {
                continue;
            }

            if ($sku->is_bundle) {
                foreach ($sku->bundleItems as $bundleItem) {
                    $comp = $bundleItem->component;
                    if ($comp === null || $bundleItem->qty <= 0) {
                        continue;
                    }

                    $key = $comp->id;
                    if (! isset($buckets[$key])) {
                        $buckets[$key] = [
                            'sku' => $comp,
                            'qty' => 0,
                            'reference_id' => $order->order_number.':sku:'.$comp->sku,
                            'note' => 'Order '.$order->order_number,
                        ];
                    }
                    $buckets[$key]['qty'] += $bundleItem->qty * $item->qty;
                }

                continue;
            }

            $key = $sku->id;
            if (! isset($buckets[$key])) {
                $buckets[$key] = [
                    'sku' => $sku,
                    'qty' => 0,
                    'reference_id' => $order->order_number.':sku:'.$sku->sku,
                    'note' => 'Order '.$order->order_number,
                ];
            }
            $buckets[$key]['qty'] += $item->qty;
        }

        return array_values($buckets);
    }
}
