<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\MasterSku;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\StockBatch;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Services\BoothEventService;
use App\Services\InventoryService;
use App\Services\OmnichannelSyncService;
use App\Services\RestockForecastService;
use App\Services\StockCheckoutService;
use App\Services\WarehouseService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class WarehouseErpController extends Controller
{
    public function index(
        Request $request,
        OmnichannelSyncService $sync,
        RestockForecastService $forecast,
        WarehouseService $warehouseService,
        StockCheckoutService $checkoutService,
        BoothEventService $eventService,
    ): Response {
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;

        $purchaseOrders = PurchaseOrder::query()
            ->with(['items.masterSku:id,sku,name', 'creator:id,name', 'receiver:id,name'])
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(fn (PurchaseOrder $po): array => [
                'id' => $po->id,
                'po_number' => $po->po_number,
                'supplier_name' => $po->supplier_name,
                'status' => $po->status,
                'expected_date' => $po->expected_date?->toDateString(),
                'received_at' => $po->received_at?->toIso8601String(),
                'total_cost' => $canViewFinancials ? $po->total_cost : null,
                'note' => $po->note,
                'creator_name' => $po->creator?->name ?? 'Owner',
                'receiver_name' => $po->receiver?->name,
                'items' => $po->items->map(fn (PurchaseOrderItem $item): array => [
                    'id' => $item->id,
                    'master_sku_id' => $item->master_sku_id,
                    'sku' => $item->masterSku?->sku ?? 'UNKNOWN',
                    'name' => $item->masterSku?->name ?? 'SKU',
                    'qty_ordered' => $item->qty_ordered,
                    'qty_received' => $item->qty_received,
                    'unit_cost' => $canViewFinancials ? $item->unit_cost : null,
                    'batch_code' => $item->batch_code,
                    'expired_at' => $item->expired_at?->toDateString(),
                ])->values()->all(),
            ])
            ->all();

        $today = now('Asia/Jakarta')->startOfDay();
        $stockBatches = StockBatch::query()
            ->with('masterSku:id,sku,name')
            ->where('qty_remaining', '>', 0)
            ->orderByRaw('CASE WHEN expired_at IS NULL THEN 1 ELSE 0 END')
            ->orderBy('expired_at')
            ->limit(30)
            ->get()
            ->map(function (StockBatch $batch) use ($today): array {
                $daysLeft = $batch->expired_at !== null
                    ? (int) $today->diffInDays($batch->expired_at, false)
                    : null;

                return [
                    'id' => $batch->id,
                    'sku' => $batch->masterSku?->sku ?? 'UNKNOWN',
                    'name' => $batch->masterSku?->name ?? 'SKU',
                    'batch_code' => $batch->batch_code,
                    'expired_at' => $batch->expired_at?->toDateString(),
                    'days_left' => $daysLeft,
                    'is_expired' => $daysLeft !== null && $daysLeft < 0,
                    'is_expiring_soon' => $daysLeft !== null && $daysLeft >= 0 && $daysLeft <= 90,
                    'qty_initial' => $batch->qty_initial,
                    'qty_remaining' => $batch->qty_remaining,
                    'received_at' => $batch->received_at?->toIso8601String(),
                ];
            })
            ->all();

        $stockOpnames = StockOpname::query()
            ->with(['items.masterSku:id,sku,name,cost_price', 'creator:id,name', 'submitter:id,name', 'approver:id,name'])
            ->latest('id')
            ->limit(15)
            ->get()
            ->map(fn (StockOpname $op): array => [
                'id' => $op->id,
                'opname_number' => $op->opname_number,
                'status' => $op->status,
                'note' => $op->note,
                'creator_name' => $op->creator?->name ?? 'Owner',
                'submitter_name' => $op->submitter?->name,
                'approver_name' => $op->approver?->name,
                'submitted_at' => $op->submitted_at?->toIso8601String(),
                'approved_at' => $op->approved_at?->toIso8601String(),
                'created_at' => $op->created_at?->toIso8601String(),
                'items' => $op->items->map(function (StockOpnameItem $item) use ($canViewFinancials): array {
                    $unitCost = $item->masterSku?->cost_price ?? 0;

                    return [
                        'id' => $item->id,
                        'master_sku_id' => $item->master_sku_id,
                        'sku' => $item->masterSku?->sku ?? 'UNKNOWN',
                        'name' => $item->masterSku?->name ?? 'SKU',
                        'system_qty' => $item->system_qty,
                        'physical_qty' => $item->physical_qty,
                        'variance' => $item->variance,
                        'variance_value' => $canViewFinancials ? ($item->variance * $unitCost) : null,
                        'reason' => $item->reason,
                    ];
                })->values()->all(),
            ])
            ->all();

        $skuOptions = MasterSku::query()
            ->where('is_bundle', false)
            ->where('is_active', true)
            ->orderBy('sku')
            ->get()
            ->map(fn (MasterSku $s): array => [
                'id' => $s->id,
                'sku' => $s->sku,
                'name' => $s->name,
                'stock_on_hand' => $s->stock_on_hand,
                'cost_price' => $canViewFinancials ? $s->cost_price : null,
            ])
            ->all();

        $webOverview = $sync->getWebBridgeOverview();

        return Inertia::render('warehouse/index', [
            'canManageErp' => $canViewFinancials,
            'webOverview' => [
                'source_url' => $webOverview['source_url'],
                'connection_label' => $webOverview['connection_label'],
                'connection_ok' => $webOverview['connection_ok'],
                'failed_logs_24h' => $webOverview['failed_logs_24h'],
                'last_synced_at' => $webOverview['last_synced_at'],
                'web_stock_total' => $webOverview['web_stock_total'],
                'warehouse_sellable_stock' => $webOverview['warehouse_sellable_stock'],
                'listings_count' => $webOverview['listings_count'],
            ],
            'purchaseOrders' => $purchaseOrders,
            'stockBatches' => $stockBatches,
            'stockOpnames' => $stockOpnames,
            'skuOptions' => $skuOptions,
            'restockRecommendations' => $forecast->restockRecommendations($canViewFinancials, 12),
            'warehouseStock' => $warehouseService->overview($canViewFinancials),
            'valuationReport' => $warehouseService->valuationReport(
                ((int) $request->query('val_wh', 0)) ?: null,
                (string) $request->query('val_from', now('Asia/Jakarta')->startOfYear()->toDateString()),
                (string) $request->query('val_to', now('Asia/Jakarta')->toDateString()),
                $canViewFinancials,
            ),
            'canManageStock' => $request->user()?->hasPermission(Permission::StockManage) ?? false,
            'canInputStock' => $request->user() !== null
                && ($request->user()->userRole() === UserRole::Owner || $request->user()->hasPermission(Permission::StockManage)),
            'checkoutData' => $checkoutService->pageData(),
            'eventData' => $eventService->pageData(),
            'canManageEvents' => $request->user()?->userRole() === UserRole::Owner,
            'canCheckout' => $request->user() !== null
                && ($request->user()->userRole() === UserRole::Owner || $request->user()->hasPermission(Permission::WarehouseManage)),
        ]);
    }

    public function storePo(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'supplier_name' => ['required', 'string', 'max:150'],
            'expected_date' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.master_sku_id' => ['required', 'integer', 'exists:master_skus,id'],
            'items.*.qty_ordered' => ['required', 'integer', 'min:1'],
            'items.*.unit_cost' => ['nullable', 'integer', 'min:0'],
        ]);

        $po = DB::transaction(function () use ($validated, $request): PurchaseOrder {
            $poNumber = 'PO-JNS-'.now('Asia/Jakarta')->format('YmdHis').'-'.random_int(10, 99);
            $totalCost = 0;

            $po = PurchaseOrder::query()->create([
                'po_number' => $poNumber,
                'supplier_name' => trim($validated['supplier_name']),
                'status' => 'ordered',
                'expected_date' => $validated['expected_date'] ?? null,
                'total_cost' => 0,
                'note' => isset($validated['note']) && trim($validated['note']) !== '' ? trim($validated['note']) : null,
                'created_by' => $request->user()?->id,
            ]);

            foreach ($validated['items'] as $row) {
                $sku = MasterSku::query()->findOrFail((int) $row['master_sku_id']);
                $qty = (int) $row['qty_ordered'];
                $unitCost = isset($row['unit_cost']) ? (int) $row['unit_cost'] : $sku->cost_price;

                PurchaseOrderItem::query()->create([
                    'purchase_order_id' => $po->id,
                    'master_sku_id' => $sku->id,
                    'qty_ordered' => $qty,
                    'qty_received' => 0,
                    'unit_cost' => $unitCost,
                ]);

                $totalCost += ($qty * $unitCost);
            }

            $po->update(['total_cost' => $totalCost]);

            return $po;
        });

        return back()->with('success', "Purchase Order {$po->po_number} berhasil dibuat.");
    }

    public function receivePo(
        Request $request,
        PurchaseOrder $purchaseOrder,
        InventoryService $inventory,
    ): RedirectResponse {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'integer', 'exists:purchase_order_items,id'],
            'items.*.qty_received' => ['required', 'integer', 'min:0'],
            'items.*.batch_code' => ['nullable', 'string', 'max:80'],
            'items.*.expired_at' => ['nullable', 'date'],
        ]);

        $inputById = collect($validated['items'])->keyBy('id');
        $actorId = $request->user()?->id;

        $result = DB::transaction(function () use ($purchaseOrder, $inputById, $inventory, $actorId): array {
            $lockedPo = PurchaseOrder::query()->lockForUpdate()->with('items.masterSku')->findOrFail($purchaseOrder->id);
            if ($lockedPo->status !== 'ordered') {
                return ['ok' => false, 'message' => "PO {$lockedPo->po_number} sudah berstatus {$lockedPo->status}."];
            }

            $receivedAny = false;
            $actualTotalCost = 0;
            $touchedSkus = [];
            foreach ($lockedPo->items as $item) {
                $input = $inputById->get($item->id);
                $qty = (int) ($input['qty_received'] ?? $item->qty_ordered);
                $skuCode = $item->masterSku?->sku ?? ('SKU-'.$item->master_sku_id);
                $batchCode = trim((string) ($input['batch_code'] ?? ''));
                if ($batchCode === '') {
                    $batchCode = 'BATCH-'.now('Asia/Jakarta')->format('ymd').'-'.$skuCode;
                }
                $expiredAt = ! empty($input['expired_at']) ? (string) $input['expired_at'] : null;

                $item->update([
                    'qty_received' => $qty,
                    'batch_code' => $batchCode,
                    'expired_at' => $expiredAt,
                ]);
                $actualTotalCost += $qty * (int) $item->unit_cost;

                if ($qty > 0 && $item->masterSku !== null && ! $item->masterSku->is_bundle) {
                    $receivedAny = true;

                    StockBatch::query()->create([
                        'master_sku_id' => $item->master_sku_id,
                        'purchase_order_id' => $lockedPo->id,
                        'batch_code' => $batchCode,
                        'expired_at' => $expiredAt,
                        'qty_initial' => $qty,
                        'qty_remaining' => $qty,
                        'received_at' => now(),
                    ]);

                    $updated = $inventory->adjustStock(
                        sku: $item->masterSku,
                        delta: $qty,
                        source: 'purchase_receive',
                        referenceId: $lockedPo->po_number.':'.$skuCode,
                        note: "Penerimaan PO {$lockedPo->po_number} (Batch {$batchCode})",
                        idempotent: true,
                        pushToChannels: false,
                    );
                    if ($updated !== null) {
                        $touchedSkus[$updated->id] = $updated;
                    }
                }
            }

            if (! $receivedAny) {
                return ['ok' => false, 'message' => 'Masukkan minimal 1 item dengan jumlah diterima lebih dari 0.', 'skus' => []];
            }

            $lockedPo->update([
                'status' => 'received',
                'total_cost' => $actualTotalCost,
                'received_at' => now(),
                'received_by' => $actorId,
            ]);

            return ['ok' => true, 'message' => "PO {$lockedPo->po_number} diterima. Stok gudang, batch expired dan 3 kanal toko otomatis diperbarui.", 'skus' => array_values($touchedSkus)];
        });

        if (($result['ok'] ?? false) && ! empty($result['skus']) && app(\App\Services\CrmSettingsService::class)->get('auto_sync_stock')) {
            foreach ($result['skus'] as $sku) {
                $inventory->pushSkuAndParentBundles($sku);
            }
        }

        return back()->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    public function cancelPo(PurchaseOrder $purchaseOrder): RedirectResponse
    {
        if ($purchaseOrder->status === 'received') {
            return back()->with('error', 'PO yang sudah diterima tidak bisa dibatalkan.');
        }

        $purchaseOrder->update(['status' => 'cancelled']);

        return back()->with('success', "PO {$purchaseOrder->po_number} dibatalkan.");
    }

    public function storeOpname(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        $skus = MasterSku::query()
            ->where('is_bundle', false)
            ->where('is_active', true)
            ->orderBy('sku')
            ->get();

        if ($skus->isEmpty()) {
            return back()->with('error', 'Belum ada SKU fisik aktif untuk dilakukan Stock Opname.');
        }

        $opname = DB::transaction(function () use ($validated, $request, $skus): StockOpname {
            $opname = StockOpname::query()->create([
                'opname_number' => 'OPN-'.now('Asia/Jakarta')->format('YmdHis').'-'.random_int(10, 99),
                'status' => 'open',
                'note' => isset($validated['note']) && trim($validated['note']) !== '' ? trim($validated['note']) : null,
                'created_by' => $request->user()?->id,
            ]);

            foreach ($skus as $sku) {
                StockOpnameItem::query()->create([
                    'stock_opname_id' => $opname->id,
                    'master_sku_id' => $sku->id,
                    'system_qty' => $sku->stock_on_hand,
                    'physical_qty' => $sku->stock_on_hand,
                    'variance' => 0,
                ]);
            }

            return $opname;
        });

        return back()->with('success', "Sesi Stock Opname {$opname->opname_number} dibuat. Staf gudang dapat mengisi hasil hitung fisik.");
    }

    public function submitOpname(Request $request, StockOpname $stockOpname): RedirectResponse
    {
        if ($stockOpname->status === 'approved') {
            return back()->with('error', 'Stock Opname ini sudah disetujui Owner dan terkunci.');
        }

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'integer', 'exists:stock_opname_items,id'],
            'items.*.physical_qty' => ['required', 'integer', 'min:0'],
            'items.*.reason' => ['nullable', 'string', 'max:200'],
        ]);

        $inputById = collect($validated['items'])->keyBy('id');

        foreach ($stockOpname->items as $item) {
            $input = $inputById->get($item->id);
            if ($input === null) {
                continue;
            }
            $physical = (int) $input['physical_qty'];
            $item->update([
                'physical_qty' => $physical,
                'variance' => $physical - $item->system_qty,
                'reason' => isset($input['reason']) && trim((string) $input['reason']) !== '' ? trim((string) $input['reason']) : null,
            ]);
        }

        $stockOpname->update([
            'status' => 'submitted',
            'submitted_by' => $request->user()?->id,
            'submitted_at' => now(),
        ]);

        return back()->with('success', "Hasil hitung fisik {$stockOpname->opname_number} disimpan dan menunggu persetujuan Owner.");
    }

    public function approveOpname(
        Request $request,
        StockOpname $stockOpname,
        InventoryService $inventory,
    ): RedirectResponse {
        $actorId = $request->user()?->id;

        $result = DB::transaction(function () use ($stockOpname, $inventory, $actorId): array {
            $locked = StockOpname::query()->lockForUpdate()->with('items.masterSku')->findOrFail($stockOpname->id);
            if ($locked->status === 'approved') {
                return ['ok' => false, 'message' => 'Stock Opname sudah pernah disetujui.'];
            }

            $adjustedCount = 0;
            $touchedSkus = [];
            foreach ($locked->items as $item) {
                if ($item->physical_qty === null || $item->variance === 0 || $item->masterSku === null) {
                    continue;
                }

                $updated = $inventory->adjustStock(
                    sku: $item->masterSku,
                    delta: $item->variance,
                    source: 'stock_opname',
                    referenceId: $locked->opname_number.':'.$item->masterSku->sku,
                    note: $item->reason ?: "Penyesuaian Stock Opname {$locked->opname_number}",
                    idempotent: true,
                    pushToChannels: false,
                );
                if ($updated !== null) {
                    $touchedSkus[$updated->id] = $updated;
                }
                $adjustedCount++;
            }

            $locked->update([
                'status' => 'approved',
                'approved_by' => $actorId,
                'approved_at' => now(),
            ]);

            return ['ok' => true, 'message' => "Stock Opname {$locked->opname_number} disetujui ({$adjustedCount} SKU disesuaikan dan dipush ke 3 toko).", 'skus' => array_values($touchedSkus)];
        });

        if (($result['ok'] ?? false) && ! empty($result['skus']) && app(\App\Services\CrmSettingsService::class)->get('auto_sync_stock')) {
            foreach ($result['skus'] as $sku) {
                $inventory->pushSkuAndParentBundles($sku);
            }
        }

        return back()->with($result['ok'] ? 'success' : 'error', $result['message']);
    }
}
