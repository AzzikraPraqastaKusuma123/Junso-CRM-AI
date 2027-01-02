<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\ErpExpense;
use App\Models\InventoryMovement;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\QcComplaint;
use App\Models\ReturnInspection;
use App\Models\User;
use App\Services\Channels\ShopeeAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Alur Retur Fisik Gudang (Restock Inspection) dan Sinkronisasi Retur Shopee ke QC dan Komplain.
 */
class ReturnInspectionService
{
    public function __construct(
        private readonly ShopeeAdapter $shopee,
        private readonly ActivityService $activity,
    ) {}

    /**
     * Tarik retur Shopee (`GET /api/v2/returns/get_return_list`) ke `qc_complaints` dan antrean `return_inspections`.
     *
     * @return array{ok: bool, synced: int, message: string}
     */
    public function syncShopeeReturns(int $days = 30, ?User $actor = null): array
    {
        $channel = Channel::query()->where('code', ChannelCode::Shopee->value)->where('is_active', true)->first();
        if ($channel === null || ! $this->shopee->isConfigured($channel)) {
            return ['ok' => false, 'synced' => 0, 'message' => 'Akun Shopee belum aktif untuk sinkron retur.'];
        }

        $res = $this->shopee->fetchReturns($channel, $days);
        if (! $res['ok']) {
            return ['ok' => false, 'synced' => 0, 'message' => $res['message']];
        }

        $synced = 0;
        foreach ($res['returns'] as $row) {
            $extId = 'shopee:'.$row['return_id'];
            if (ReturnInspection::query()->where('external_return_id', $extId)->exists()) {
                continue;
            }

            $order = OmnichannelOrder::query()->where('order_number', $row['order_number'])->first();
            $masterSku = $row['sku'] !== ''
                ? MasterSku::query()->where('sku', $row['sku'])->first()
                : null;

            $complaint = QcComplaint::query()->create([
                'sku' => $masterSku?->sku ?? ($row['sku'] ?: 'SHOPEE-RET'),
                'product_name' => mb_substr((string) $row['product_name'], 0, 160),
                'channel' => 'shopee',
                'category' => 'lainnya',
                'description' => "Retur Shopee #{$row['return_id']} (Order {$row['order_number']}): {$row['reason']} [Status: {$row['status']}]",
                'reported_on' => now()->toDateString(),
                'status' => 'baru',
                'is_dummy' => false,
                'created_by' => $actor?->id,
            ]);

            ReturnInspection::query()->create([
                'qc_complaint_id' => $complaint->id,
                'omnichannel_order_id' => $order?->id,
                'channel_code' => ChannelCode::Shopee->value,
                'external_return_id' => $extId,
                'order_number' => (string) $row['order_number'],
                'master_sku_id' => $masterSku?->id,
                'sku' => $masterSku?->sku ?? ($row['sku'] ?: null),
                'product_name' => mb_substr((string) $row['product_name'], 0, 200),
                'qty' => max(1, (int) $row['qty']),
                'condition' => 'pending',
                'disposition' => 'pending',
                'unit_cost_hpp' => (int) ($masterSku?->cost_price ?? 0),
                'loss_amount' => 0,
            ]);
            $synced++;
        }

        if ($synced > 0 && $actor !== null) {
            $this->activity->record(
                actor: $actor,
                module: 'QC dan Retur',
                message: "Menarik {$synced} retur Shopee ke antrean QC dan Inspeksi Gudang",
                publicMessage: "Menarik {$synced} retur Shopee ke antrean QC",
                link: '/agen/qc',
                action: 'qc.returns.sync_shopee',
            );
        }

        return [
            'ok' => true,
            'synced' => $synced,
            'message' => $synced > 0
                ? "{$synced} retur Shopee baru masuk ke antrean QC dan Inspeksi Gudang."
                : 'Tidak ada retur Shopee baru pada periode ini.',
        ];
    }

    /**
     * Daftar antrean inspeksi retur fisik gudang (isolasi nominal HPP dan kerugian khusus Owner).
     *
     * @return array<string, mixed>
     */
    public function listInspections(string $disposition, bool $canViewFinancials): array
    {
        if (! Schema::hasTable('return_inspections')) {
            return ['ok' => true, 'summary' => ['pending' => 0, 'restocked' => 0, 'write_off' => 0, 'total_loss' => $canViewFinancials ? 0 : null], 'items' => []];
        }

        $all = ReturnInspection::query()->get(['disposition', 'qty', 'loss_amount']);
        $summary = [
            'pending' => $all->where('disposition', 'pending')->count(),
            'restocked' => $all->where('disposition', 'restocked')->count(),
            'write_off' => $all->where('disposition', 'write_off')->count(),
            'total_loss' => $canViewFinancials ? (int) $all->where('disposition', 'write_off')->sum('loss_amount') : null,
        ];

        $q = ReturnInspection::query()->with(['inspector:id,name', 'masterSku:id,sku,name,stock_on_hand'])->latest('id');
        if (in_array($disposition, ['pending', 'restocked', 'write_off'], true)) {
            $q->where('disposition', $disposition);
        }

        $items = $q->limit(80)->get()->map(static fn (ReturnInspection $r): array => [
            'id' => $r->id,
            'channel_code' => $r->channel_code,
            'order_number' => $r->order_number,
            'sku' => $r->sku,
            'product_name' => $r->product_name,
            'qty' => (int) $r->qty,
            'condition' => $r->condition,
            'disposition' => $r->disposition,
            'unit_cost_hpp' => $canViewFinancials ? (int) $r->unit_cost_hpp : null,
            'loss_amount' => $canViewFinancials ? (int) $r->loss_amount : null,
            'notes' => $r->notes,
            'inspector_name' => $r->inspector?->name,
            'inspected_at' => $r->inspected_at?->toIso8601String(),
            'created_at' => $r->created_at?->toIso8601String(),
        ])->all();

        return ['ok' => true, 'summary' => $summary, 'items' => $items];
    }

    /**
     * Buat catatan retur fisik manual (untuk retur TikTok/Web/Event yang baru tiba di gudang).
     *
     * @param  array<string, mixed>  $data
     */
    public function createManualReturn(array $data, User $actor): ReturnInspection
    {
        $sku = ! empty($data['master_sku_id'])
            ? MasterSku::query()->find((int) $data['master_sku_id'])
            : (! empty($data['sku']) ? MasterSku::query()->where('sku', trim((string) $data['sku']))->first() : null);

        $order = ! empty($data['order_number'])
            ? OmnichannelOrder::query()->where('order_number', trim((string) $data['order_number']))->first()
            : null;

        return ReturnInspection::query()->create([
            'omnichannel_order_id' => $order?->id,
            'channel_code' => (string) ($data['channel_code'] ?? 'tiktok'),
            'order_number' => trim((string) ($data['order_number'] ?? 'RET-'.now()->format('YmdHis'))),
            'master_sku_id' => $sku?->id,
            'sku' => $sku?->sku ?? (trim((string) ($data['sku'] ?? '')) ?: null),
            'product_name' => trim((string) ($data['product_name'] ?? $sku?->name ?? 'Produk Retur')),
            'qty' => max(1, (int) ($data['qty'] ?? 1)),
            'condition' => 'pending',
            'disposition' => 'pending',
            'unit_cost_hpp' => (int) ($sku?->cost_price ?? 0),
            'loss_amount' => 0,
            'notes' => isset($data['notes']) ? trim((string) $data['notes']) : null,
        ]);
    }

    /**
     * Putuskan hasil inspeksi barang retur fisik:
     * - `restocked` (kondisi `good`): otomatis menambah stok Master SKU + mencatat InventoryMovement.
     * - `write_off` (kondisi `damaged` atau `expired`): otomatis menghitung kerugian HPP dan mencatat ErpExpense.
     *
     * @return array{ok: bool, message: string, inspection: ReturnInspection}
     */
    public function decide(ReturnInspection $inspection, string $condition, string $disposition, ?string $notes, User $actor): array
    {
        $touchedSkus = [];

        $result = DB::transaction(function () use ($inspection, $condition, $disposition, $notes, $actor, &$touchedSkus): array {
            /** @var ReturnInspection $locked */
            $locked = ReturnInspection::query()->lockForUpdate()->findOrFail($inspection->id);
            if ($locked->disposition !== 'pending') {
                return ['ok' => false, 'message' => 'Retur ini sudah selesai diinspeksi sebelumnya.', 'inspection' => $locked];
            }
            $inspection = $locked;

            $sku = $inspection->master_sku_id
                ? MasterSku::query()->with('bundleItems.component')->lockForUpdate()->find($inspection->master_sku_id)
                : ($inspection->sku ? MasterSku::query()->with('bundleItems.component')->lockForUpdate()->where('sku', $inspection->sku)->first() : null);

            $hpp = $sku ? max(0, (int) $sku->effectiveCostPrice()) : max(0, (int) $inspection->unit_cost_hpp);
            $loss = 0;

            if ($disposition === 'restocked' && $sku !== null) {
                // Cegah restock ganda bila pembatalan pesanan sudah pernah mengembalikan stok untuk nomor pesanan ini.
                $alreadyRestoredByCancel = $inspection->order_number !== '' && InventoryMovement::query()
                    ->where('source', 'like', 'order_cancel_%')
                    ->where('reference_id', $inspection->order_number)
                    ->exists();

                if (! $alreadyRestoredByCancel) {
                    $inventory = app(InventoryService::class);
                    $qty = max(1, (int) $inspection->qty);
                    $components = $sku->is_bundle
                        ? $sku->bundleItems->filter(fn ($part) => $part->component !== null)
                            ->map(fn ($part): array => ['sku' => $part->component, 'qty' => $qty * max(1, (int) $part->qty)])
                            ->all()
                        : [['sku' => $sku, 'qty' => $qty]];

                    foreach ($components as $entry) {
                        /** @var MasterSku $target */
                        $target = $entry['sku'];
                        $updated = $inventory->adjustStock(
                            sku: $target,
                            delta: (int) $entry['qty'],
                            source: 'return_restock',
                            referenceId: 'RET-'.$inspection->id.':'.$target->sku,
                            note: "Retur layak jual kembali (Order {$inspection->order_number})".($notes ? " — {$notes}" : ''),
                            idempotent: true,
                            pushToChannels: false,
                        );
                        if ($updated !== null) {
                            $touchedSkus[$updated->id] = $updated;
                        }
                    }
                }
            } elseif ($disposition === 'write_off') {
                $loss = $hpp * (int) $inspection->qty;
                if ($loss > 0 && Schema::hasTable('erp_expenses')) {
                    ErpExpense::query()->create([
                        'expense_date' => now('Asia/Jakarta')->toDateString(),
                        'category' => 'return_write_off',
                        'title' => "Kerugian Retur Rusak/Expired · {$inspection->product_name} ({$inspection->qty} pcs)",
                        'amount' => $loss,
                        'note' => "Order {$inspection->order_number} · Kondisi: {$condition}".($notes ? " · {$notes}" : ''),
                        'created_by' => $actor->id,
                    ]);
                }
            }

            $inspection->update([
                'master_sku_id' => $sku?->id ?? $inspection->master_sku_id,
                'condition' => $condition,
                'disposition' => $disposition,
                'unit_cost_hpp' => $hpp,
                'loss_amount' => $loss,
                'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : $inspection->notes,
                'inspected_by' => $actor->id,
                'inspected_at' => now(),
            ]);

            if ($inspection->qc_complaint_id) {
                QcComplaint::query()->whereKey($inspection->qc_complaint_id)->update([
                    'status' => 'selesai',
                    'follow_up' => $disposition === 'restocked'
                        ? "Barang retur layak jual kembali (+{$inspection->qty} pcs ke stok gudang)."
                        : "Barang retur {$condition}, dicatat sebagai write-off.",
                ]);
            }

            $msg = $disposition === 'restocked'
                ? "Retur #{$inspection->order_number} dinyatakan layak jual (+{$inspection->qty} pcs dikembalikan ke stok gudang)."
                : "Retur #{$inspection->order_number} dicatat rusak/write-off dan kerugian HPP sudah dibukukan.";

            $this->activity->record(
                actor: $actor,
                module: 'QC dan Retur',
                message: $msg,
                publicMessage: $disposition === 'restocked'
                    ? "Retur #{$inspection->order_number} dikembalikan ke stok gudang (+{$inspection->qty} pcs)"
                    : "Retur #{$inspection->order_number} ditandai rusak/write-off",
                link: '/agen/qc',
                action: 'qc.returns.inspect',
            );

            return ['ok' => true, 'message' => $msg, 'inspection' => $inspection->fresh()];
        });

        if (($result['ok'] ?? false) && $touchedSkus !== [] && app(CrmSettingsService::class)->get('auto_sync_stock')) {
            $inventory = app(InventoryService::class);
            foreach ($touchedSkus as $sku) {
                try {
                    $inventory->pushSkuAndParentBundles($sku);
                } catch (Throwable) {
                    // Push stok kanal tidak membatalkan hasil inspeksi yang sudah tersimpan.
                }
            }
        }

        return $result;
    }
}
