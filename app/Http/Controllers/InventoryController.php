<?php

namespace App\Http\Controllers;

use App\Enums\ChannelCode;
use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\InventoryMovement;
use App\Models\MasterSku;
use App\Models\OmnichannelOrderItem;
use App\Models\SkuBundleItem;
use App\Models\Warehouse;
use App\Services\AccurateInventoryService;
use App\Services\AccurateReportImportService;
use App\Services\Channels\WebsiteJunsoAdapter;
use App\Services\CrmSettingsService;
use App\Services\InventoryService;
use App\Services\OmnichannelSyncService;
use App\Services\RestockForecastService;
use App\Services\StockAlertService;
use App\Services\StockOutflowService;
use App\Services\StorefrontControlService;
use App\Services\WarehouseService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class InventoryController extends Controller
{
    public function index(
        Request $request,
        OmnichannelSyncService $sync,
        RestockForecastService $forecast,
        StockOutflowService $outflow,
        WarehouseService $warehouseService,
        StorefrontControlService $storefrontControl,
    ): Response {
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;
        $search = trim((string) $request->query('search', ''));
        $filter = (string) $request->query('filter', 'all');
        $forecastMap = $forecast->forecastMap($canViewFinancials);
        $eventWarehouse = Warehouse::query()->where('code', Warehouse::EVENT)->first();
        $eventMap = $eventWarehouse?->qtyMap() ?? [];

        $skus = MasterSku::query()
            ->with(['listings.channel:id,code,name', 'bundleItems.component:id,sku,name,stock_on_hand,cost_price,packaging_cost'])
            ->when($search !== '', function ($q) use ($search): void {
                $q->where(function ($sub) use ($search): void {
                    $sub->where('sku', 'like', "%{$search}%")
                        ->orWhere('accurate_code', 'like', "%{$search}%")
                        ->orWhere('name', 'like', "%{$search}%")
                        ->orWhere('product_name', 'like', "%{$search}%");
                });
            })
            ->when($filter === 'bundle', fn ($q) => $q->where('is_bundle', true))
            ->when($filter === 'sellable', fn ($q) => $q->where('is_sellable', true))
            ->when($filter === 'material', fn ($q) => $q->where('is_sellable', false))
            ->orderByRaw('CASE WHEN is_sellable = 1 THEN 0 ELSE 1 END')
            ->orderBy('id')
            ->get()
            ->map(function (MasterSku $sku) use ($canViewFinancials, $forecastMap, $eventWarehouse, $eventMap): array {
                $effective = $sku->effectiveStock();
                $available = max(0, $effective - $sku->safety_buffer);
                $fc = $forecastMap[$sku->id] ?? null;

                return [
                    'id' => $sku->id,
                    'sku' => $sku->sku,
                    'accurate_code' => $sku->accurate_code,
                    'name' => $sku->name,
                    'product_name' => $sku->product_name,
                    'variant_name' => $sku->variant_name,
                    'category_name' => $sku->category_name,
                    'item_type' => $sku->item_type ?: 'INV',
                    'unit' => $sku->unit ?: ($sku->is_bundle ? 'Paket' : 'PCS'),
                    'accounting_codes' => $sku->resolvedAccountingCodes(),
                    // Harga jual boleh dilihat semua peran; modal & kemasan khusus Owner.
                    'price' => $sku->price,
                    'cost_price' => $canViewFinancials ? $sku->effectiveCostPrice() : null,
                    'packaging_cost' => $canViewFinancials ? $sku->effectivePackagingCost() : null,
                    'weight_grams' => $sku->weight_grams,
                    'stock_on_hand' => $sku->stock_on_hand,
                    'effective_stock' => $effective,
                    // Stok Gudang Event terpisah dan tidak dikirim ke marketplace.
                    'event_stock' => $eventWarehouse?->availableFor($sku, $eventMap) ?? 0,
                    'available_stock' => $available,
                    'safety_buffer' => $sku->safety_buffer,
                    'is_bundle' => $sku->is_bundle,
                    'is_sellable' => $sku->is_sellable,
                    'is_active' => $sku->is_active,
                    'is_low' => $sku->isLowStock(),
                    'forecast' => $fc ? [
                        'sold_30d' => $fc['sold_30d'],
                        'avg_daily_sales' => $fc['avg_daily_sales'],
                        'days_of_inventory' => $fc['days_of_inventory'],
                        'estimated_stockout_date' => $fc['estimated_stockout_date'],
                        'suggested_po_qty' => $fc['suggested_po_qty'],
                        'urgency' => $fc['urgency'],
                    ] : null,
                    'bundle_items' => $sku->bundleItems->map(fn (SkuBundleItem $item): array => [
                        'component_sku_id' => $item->component_sku_id,
                        'component_sku' => $item->component?->sku,
                        'component_name' => $item->component?->name,
                        'qty' => $item->qty,
                    ])->values()->all(),
                    'listings' => $sku->listings->map(fn (ChannelListing $listing): array => [
                        'id' => $listing->id,
                        'channel_code' => $listing->channel?->code->value,
                        'channel_name' => $listing->channel?->name,
                        'external_product_id' => $listing->external_product_id,
                        'external_variant_id' => $listing->external_variant_id,
                        'external_sku' => $listing->external_sku,
                        'external_name' => $listing->external_name,
                        'sync_stock' => $listing->sync_stock,
                        'last_synced_stock' => $listing->last_synced_stock,
                        'last_synced_at' => $listing->last_synced_at?->toIso8601String(),
                    ])->values()->all(),
                ];
            })
            ->when($filter === 'low_stock', fn ($col) => $col->filter(
                fn (array $row): bool => $row['is_low']
                    || ($row['is_active'] && $row['is_sellable'] && $row['effective_stock'] <= StockAlertService::DEFAULT_LOW_THRESHOLD)
            ))
            ->values()
            ->all();

        $componentOptions = MasterSku::query()
            ->where('is_bundle', false)
            ->orderBy('sku')
            ->get(['id', 'sku', 'name', 'stock_on_hand'])
            ->map(fn (MasterSku $s): array => [
                'id' => $s->id,
                'sku' => $s->sku,
                'name' => $s->name,
                'stock_on_hand' => $s->stock_on_hand,
            ])
            ->all();

        $movements = InventoryMovement::query()
            ->with('masterSku:id,sku,name')
            ->latest('id')
            ->limit(15)
            ->get()
            ->map(fn (InventoryMovement $mov): array => [
                'id' => $mov->id,
                'sku' => $mov->masterSku?->sku,
                'sku_name' => $mov->masterSku?->name,
                'delta' => $mov->delta,
                'stock_after' => $mov->stock_after,
                'source' => $mov->source,
                'reference_id' => $mov->reference_id,
                'note' => $mov->note,
                'created_at' => $mov->created_at?->toIso8601String(),
            ]);

        $allActiveSkus = MasterSku::query()
            ->with('bundleItems.component')
            ->get(['id', 'stock_on_hand', 'safety_buffer', 'is_bundle', 'is_sellable', 'is_active']);

        $webOverview = $sync->getWebBridgeOverview();
        $summaryCounts = [
            'all' => $allActiveSkus->count(),
            'sellable' => $allActiveSkus->where('is_sellable', true)->count(),
            'material' => $allActiveSkus->where('is_sellable', false)->count(),
            'low_stock' => $allActiveSkus->filter(fn (MasterSku $s): bool => $s->isLowStock())->count(),
            'bundle' => $allActiveSkus->where('is_bundle', true)->count(),
            'warehouse_sellable_stock' => $webOverview['warehouse_sellable_stock'],
            'web_stock_total' => $webOverview['web_stock_total'],
            'web_listings_count' => $webOverview['listings_count'],
        ];

        $allSkuOptions = MasterSku::query()
            ->where('is_active', true)
            ->orderBy('sku')
            ->get(['id', 'sku', 'name', 'is_bundle', 'stock_on_hand'])
            ->map(fn (MasterSku $s): array => [
                'id' => $s->id,
                'sku' => $s->sku,
                'name' => $s->name,
                'is_bundle' => $s->is_bundle,
                'stock_on_hand' => $s->stock_on_hand,
            ])
            ->all();

        $categoryOptions = MasterSku::query()
            ->whereNotNull('category_name')
            ->where('category_name', '!=', '')
            ->distinct()
            ->orderBy('category_name')
            ->pluck('category_name')
            ->merge(['Skincare', 'Bundling Package', 'Umum'])
            ->unique()
            ->values()
            ->all();

        return Inertia::render('inventory/index', [
            'skus' => $skus,
            'summaryCounts' => $summaryCounts,
            'webOverview' => $webOverview,
            'componentOptions' => $componentOptions,
            'allSkuOptions' => $allSkuOptions,
            'categoryOptions' => $categoryOptions,
            'channelOptions' => Channel::query()->orderBy('id')->get(['id', 'code', 'name'])
                ->map(fn (Channel $c): array => [
                    'id' => $c->id,
                    'code' => $c->code->value,
                    'name' => $c->name,
                ])->all(),
            'movements' => $movements,
            'filters' => ['search' => $search, 'filter' => $filter],
            'warehouseStock' => fn (): array => $warehouseService->overview($canViewFinancials),
            'valuationReport' => fn (): array => $warehouseService->valuationReport(
                ((int) $request->query('val_wh', 0)) ?: null,
                (string) $request->query('val_from', now('Asia/Jakarta')->startOfYear()->toDateString()),
                (string) $request->query('val_to', now('Asia/Jakarta')->toDateString()),
                $canViewFinancials,
            ),
            'canManageStock' => $request->user()?->hasPermission(Permission::StockManage) ?? false,
            'canInputStock' => $request->user() !== null
                && ($request->user()->userRole() === UserRole::Owner || $request->user()->hasPermission(Permission::StockManage)),
            'canEditProducts' => $request->user()?->hasPermission(Permission::ProductsEdit) ?? false,
            'storefront' => fn (): array => $storefrontControl->buildOverview(),
            // Pesanan menunggu dikemas dan stok keluar per kanal (hanya baca).
            'outflow' => fn (): array => $outflow->summary(),
            'eventSkus' => fn (): array => (function (): array {
                $event = Warehouse::query()->where('code', Warehouse::EVENT)->first();
                $eventMap = $event?->qtyMap() ?? [];

                return MasterSku::query()
                    ->where('is_active', true)
                    ->where('is_sellable', true)
                    ->orderBy('name')
                    ->get(['id', 'sku', 'accurate_code', 'name', 'unit', 'price', 'stock_on_hand', 'is_bundle', 'is_sellable'])
                    ->map(fn (MasterSku $s): array => [
                        'id' => $s->id,
                        'sku' => $s->sku,
                        'accurate_code' => $s->accurate_code,
                        'name' => $s->name,
                        'unit' => $s->unit ?: ($s->is_bundle ? 'Paket' : 'PCS'),
                        'price' => $s->price,
                        'stock_on_hand' => $s->stock_on_hand,
                        'event_stock' => $event?->availableFor($s, $eventMap) ?? 0,
                        'is_sellable' => $s->is_sellable,
                    ])->all();
            })(),
        ]);
    }

    public function storeSku(Request $request, WarehouseService $warehouseService): RedirectResponse
    {
        $validated = $request->validate([
            'sku' => ['required', 'string', 'max:64', 'unique:master_skus,sku'],
            'accurate_code' => ['nullable', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:150'],
            'category_name' => ['nullable', 'string', 'max:100'],
            'item_type' => ['nullable', 'string', 'in:INV,NON,SVC,GRP'],
            'unit' => ['nullable', 'string', 'max:24'],
            'price' => ['required', 'integer', 'min:0'],
            'cost_price' => ['nullable', 'integer', 'min:0'],
            'packaging_cost' => ['nullable', 'integer', 'min:0'],
            'weight_grams' => ['nullable', 'integer', 'min:0'],
            'stock_on_hand' => ['required', 'integer', 'min:0'],
            'safety_buffer' => ['required', 'integer', 'min:0'],
            'is_bundle' => ['required', 'boolean'],
            'is_sellable' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'accounting_codes' => ['nullable', 'array'],
            'accounting_codes.*' => ['nullable', 'string', 'max:32'],
            'bundle_items' => ['array'],
            'bundle_items.*.component_sku_id' => ['required_with:bundle_items', 'integer', 'distinct', \Illuminate\Validation\Rule::exists('master_skus', 'id')->where('is_bundle', false)],
            'bundle_items.*.qty' => ['required_with:bundle_items', 'integer', 'min:1'],
            'warehouse_stocks' => ['nullable', 'array'],
            'warehouse_stocks.*' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ]);

        // Modal & biaya kemasan hanya boleh diisi Owner.
        $canCost = $request->user()?->canViewFinancialReports() ?? false;
        /** @var MasterSku|null $createdSku */
        $createdSku = null;

        DB::transaction(function () use ($validated, $canCost, &$createdSku): void {
            $skuCode = strtoupper(trim($validated['sku']));
            $accurateCode = isset($validated['accurate_code']) && trim($validated['accurate_code']) !== ''
                ? trim($validated['accurate_code'])
                : $skuCode;

            $accounts = $this->sanitizeAccountingCodes($validated['accounting_codes'] ?? null);

            $sku = MasterSku::query()->create([
                'sku' => $skuCode,
                'accurate_code' => $accurateCode,
                'name' => $validated['name'],
                'product_name' => $validated['name'],
                'category_name' => trim((string) ($validated['category_name'] ?? '')) !== ''
                    ? trim((string) $validated['category_name'])
                    : null,
                'item_type' => strtoupper(trim((string) ($validated['item_type'] ?? 'INV'))) ?: 'INV',
                'unit' => trim((string) ($validated['unit'] ?? '')) !== ''
                    ? trim((string) $validated['unit'])
                    : ($validated['is_bundle'] ? 'Paket' : 'PCS'),
                'price' => (int) $validated['price'],
                'cost_price' => $canCost ? (int) ($validated['cost_price'] ?? 0) : 0,
                'packaging_cost' => $canCost ? (int) ($validated['packaging_cost'] ?? 0) : 0,
                'weight_grams' => (int) ($validated['weight_grams'] ?? 0),
                'stock_on_hand' => $validated['is_bundle'] ? 0 : (int) $validated['stock_on_hand'],
                'safety_buffer' => (int) $validated['safety_buffer'],
                'is_bundle' => (bool) $validated['is_bundle'],
                'is_sellable' => array_key_exists('is_sellable', $validated) && $validated['is_sellable'] !== null
                    ? (bool) $validated['is_sellable']
                    : strcasecmp((string) ($validated['category_name'] ?? ''), 'Umum') !== 0,
                'is_active' => array_key_exists('is_active', $validated) && $validated['is_active'] !== null
                    ? (bool) $validated['is_active']
                    : true,
                'accounting_codes' => $accounts,
            ]);

            if ($validated['is_bundle']) {
                foreach ((array) ($validated['bundle_items'] ?? []) as $item) {
                    SkuBundleItem::query()->create([
                        'bundle_sku_id' => $sku->id,
                        'component_sku_id' => (int) $item['component_sku_id'],
                        'qty' => (int) $item['qty'],
                    ]);
                }
            } else {
                InventoryMovement::query()->create([
                    'master_sku_id' => $sku->id,
                    'delta' => (int) $validated['stock_on_hand'],
                    'stock_after' => (int) $validated['stock_on_hand'],
                    'source' => 'manual_create',
                    'reference_id' => $sku->sku,
                    'note' => 'Pembuatan Master SKU baru',
                    'created_at' => now(),
                ]);
            }
            $createdSku = $sku;
        });

        if ($createdSku !== null && ! $createdSku->is_bundle && is_array($validated['warehouse_stocks'] ?? null)) {
            $this->syncPhysicalWarehouseStocks(
                $createdSku,
                $validated['warehouse_stocks'],
                $warehouseService,
                $request->user(),
                onlyPositive: true,
            );
        }

        return back()->with('success', 'Master SKU baru berhasil ditambahkan.');
    }

    public function updateSku(
        Request $request,
        MasterSku $masterSku,
        CrmSettingsService $settings,
        InventoryService $inventory,
        WarehouseService $warehouseService,
    ): RedirectResponse {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'accurate_code' => ['nullable', 'string', 'max:64'],
            'category_name' => ['nullable', 'string', 'max:100'],
            'item_type' => ['nullable', 'string', 'in:INV,NON,SVC,GRP'],
            'unit' => ['nullable', 'string', 'max:24'],
            'price' => ['required', 'integer', 'min:0'],
            'cost_price' => ['nullable', 'integer', 'min:0'],
            'packaging_cost' => ['nullable', 'integer', 'min:0'],
            'safety_buffer' => ['required', 'integer', 'min:0'],
            'is_active' => ['required', 'boolean'],
            'is_sellable' => ['nullable', 'boolean'],
            'is_bundle' => ['nullable', 'boolean'],
            'accounting_codes' => ['nullable', 'array'],
            'accounting_codes.*' => ['nullable', 'string', 'max:32'],
            'bundle_items' => ['nullable', 'array'],
            'bundle_items.*.component_sku_id' => ['required_with:bundle_items', 'integer', 'distinct', \Illuminate\Validation\Rule::exists('master_skus', 'id')->where('is_bundle', false)],
            'bundle_items.*.qty' => ['required_with:bundle_items', 'integer', 'min:1'],
            'warehouse_stocks' => ['nullable', 'array'],
            'warehouse_stocks.*' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ]);

        $originalBuffer = $masterSku->safety_buffer;
        $before = $masterSku->only(['name', 'price', 'safety_buffer', 'is_active', 'cost_price', 'packaging_cost']);
        $canCost = $request->user()?->canViewFinancialReports() ?? false;
        if (! $canCost) {
            unset($validated['cost_price'], $validated['packaging_cost']);
        }
        $isBundle = array_key_exists('is_bundle', $validated)
            ? (bool) $validated['is_bundle']
            : $masterSku->is_bundle;

        if ($isBundle && $masterSku->usedInBundles()->exists()) {
            return back()->with('error', 'SKU ini sedang dipakai sebagai komponen di dalam paket bundle lain sehingga tidak bisa diubah menjadi bundle.');
        }

        DB::transaction(function () use ($masterSku, $validated, $isBundle): void {
            $payload = [
                'name' => $validated['name'],
                'product_name' => $validated['name'],
                'price' => (int) $validated['price'],
                'safety_buffer' => (int) $validated['safety_buffer'],
                'is_active' => (bool) $validated['is_active'],
                'is_bundle' => $isBundle,
            ];
            if ($isBundle && ! $masterSku->is_bundle) {
                $payload['stock_on_hand'] = 0;
            }

            if (array_key_exists('accurate_code', $validated)) {
                $payload['accurate_code'] = trim((string) $validated['accurate_code']) !== ''
                    ? trim((string) $validated['accurate_code'])
                    : null;
            }
            if (array_key_exists('category_name', $validated)) {
                $payload['category_name'] = trim((string) $validated['category_name']) !== ''
                    ? trim((string) $validated['category_name'])
                    : null;
            }
            if (array_key_exists('unit', $validated) && trim((string) $validated['unit']) !== '') {
                $payload['unit'] = trim((string) $validated['unit']);
            }
            if (array_key_exists('item_type', $validated) && trim((string) $validated['item_type']) !== '') {
                $payload['item_type'] = strtoupper(trim((string) $validated['item_type']));
            }
            if (array_key_exists('accounting_codes', $validated) && is_array($validated['accounting_codes'])) {
                $payload['accounting_codes'] = $this->sanitizeAccountingCodes($validated['accounting_codes'], $masterSku->resolvedAccountingCodes());
            }
            if (array_key_exists('is_sellable', $validated) && $validated['is_sellable'] !== null) {
                $payload['is_sellable'] = (bool) $validated['is_sellable'];
            }

            if (array_key_exists('cost_price', $validated) && $validated['cost_price'] !== null) {
                $payload['cost_price'] = (int) $validated['cost_price'];
            }
            if (array_key_exists('packaging_cost', $validated) && $validated['packaging_cost'] !== null) {
                $payload['packaging_cost'] = (int) $validated['packaging_cost'];
            }

            $masterSku->update($payload);

            if ($isBundle && is_array($validated['bundle_items'] ?? null)) {
                $masterSku->bundleItems()->delete();
                foreach ($validated['bundle_items'] as $item) {
                    if ((int) $item['component_sku_id'] === $masterSku->id) {
                        continue;
                    }
                    SkuBundleItem::query()->updateOrCreate(
                        [
                            'bundle_sku_id' => $masterSku->id,
                            'component_sku_id' => (int) $item['component_sku_id'],
                        ],
                        ['qty' => (int) $item['qty']]
                    );
                }
            } elseif (! $isBundle) {
                $masterSku->bundleItems()->delete();
            }
        });

        $masterSku->refresh();

        if (! $isBundle && is_array($validated['warehouse_stocks'] ?? null) && $request->user() !== null) {
            $this->syncPhysicalWarehouseStocks(
                $masterSku,
                $validated['warehouse_stocks'],
                $warehouseService,
                $request->user(),
                onlyPositive: false,
            );
        }

        if (($originalBuffer !== $masterSku->safety_buffer || $isBundle) && $settings->get('auto_sync_stock')) {
            $inventory->pushSkuAndParentBundles($masterSku);
        }

        try {
            app(StockAlertService::class)->evaluateSku($masterSku->refresh());
        } catch (\Throwable) {
            // Evaluasi peringatan stok tidak boleh menggagalkan penyimpanan SKU.
        }

        // Rincian untuk notifikasi: harga jual boleh dilihat semua, modal hanya Owner.
        $rp = fn ($v): string => 'Rp '.number_format((int) $v, 0, ',', '.');
        $changes = [];
        if ((int) $before['price'] !== (int) $masterSku->price) {
            $changes[] = "harga jual {$rp($before['price'])} → {$rp($masterSku->price)}";
        }
        if ($before['name'] !== $masterSku->name) {
            $changes[] = "nama \"{$before['name']}\" → \"{$masterSku->name}\"";
        }
        if ((int) $before['safety_buffer'] !== (int) $masterSku->safety_buffer) {
            $changes[] = "stok minimum {$before['safety_buffer']} → {$masterSku->safety_buffer}";
        }
        if ((bool) $before['is_active'] !== (bool) $masterSku->is_active) {
            $changes[] = $masterSku->is_active ? 'diaktifkan' : 'dinonaktifkan';
        }
        $costChanges = [];
        if ((int) $before['cost_price'] !== (int) $masterSku->cost_price) {
            $costChanges[] = "modal {$rp($before['cost_price'])} → {$rp($masterSku->cost_price)}";
        }
        if ((int) $before['packaging_cost'] !== (int) $masterSku->packaging_cost) {
            $costChanges[] = "biaya kemasan {$rp($before['packaging_cost'])} → {$rp($masterSku->packaging_cost)}";
        }

        $label = "Produk {$masterSku->sku} ({$masterSku->name})";
        $public = $changes !== [] ? "{$label}: ".implode(', ', $changes).'.' : "{$label} diperbarui.";
        $request->attributes->set('activity_public', $costChanges !== [] && $changes === [] ? "{$label}: data modal diperbarui." : $public);
        $request->attributes->set('activity_message', $changes === [] && $costChanges === []
            ? "{$label} diperbarui."
            : "{$label}: ".implode(', ', [...$changes, ...$costChanges]).'.');

        return back()->with('success', "SKU {$masterSku->sku} berhasil diperbarui.");
    }

    public function linkListing(Request $request, MasterSku $masterSku, InventoryService $inventory): RedirectResponse
    {
        $validated = $request->validate([
            'channel_id' => ['required', 'integer', 'exists:channels,id'],
            'external_product_id' => ['required', 'string', 'max:100'],
            'external_variant_id' => ['nullable', 'string', 'max:100'],
            'external_sku' => ['nullable', 'string', 'max:100'],
            'channel_price' => ['nullable', 'integer', 'min:0'],
            'sync_stock' => ['nullable', 'boolean'],
        ]);

        ChannelListing::query()->updateOrCreate(
            [
                'channel_id' => (int) $validated['channel_id'],
                'external_product_id' => trim($validated['external_product_id']),
                'external_variant_id' => trim((string) ($validated['external_variant_id'] ?? '')),
            ],
            [
                'master_sku_id' => $masterSku->id,
                'external_sku' => trim((string) ($validated['external_sku'] ?? '')) ?: $masterSku->sku,
                'external_name' => $masterSku->name,
                'channel_price' => isset($validated['channel_price']) ? (int) $validated['channel_price'] : $masterSku->price,
                'sync_stock' => (bool) ($validated['sync_stock'] ?? true),
            ]
        );

        $channel = Channel::query()->find((int) $validated['channel_id']);
        if ($channel !== null) {
            $inventory->pushSkuToChannels($masterSku, onlyChannel: $channel);
        }

        return back()->with('success', "Listing kanal untuk {$masterSku->sku} berhasil ditautkan.");
    }

    public function adjustStock(Request $request, MasterSku $masterSku, InventoryService $inventory): RedirectResponse
    {
        $validated = $request->validate([
            'delta' => ['required', 'integer', 'not_in:0'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);

        $inventory->adjustStock(
            sku: $masterSku,
            delta: (int) $validated['delta'],
            source: 'manual_adjustment',
            referenceId: null,
            note: $validated['note'] ?: 'Penyesuaian stok manual dari Inventori Hub',
        );

        $delta = (int) $validated['delta'];
        $request->attributes->set('activity_message', sprintf(
            'Koreksi stok %s (%s): %s%d pcs, sekarang %d pcs%s.',
            $masterSku->sku,
            $masterSku->name,
            $delta > 0 ? '+' : '',
            $delta,
            (int) $masterSku->fresh()?->stock_on_hand,
            ! empty($validated['note']) ? ". Catatan: {$validated['note']}" : '',
        ));

        return back()->with('success', "Stok {$masterSku->sku} berhasil disesuaikan.");
    }

    public function pushStock(MasterSku $masterSku, InventoryService $inventory): RedirectResponse
    {
        $res = $inventory->pushSkuAndParentBundles($masterSku);

        return back()->with(
            $res['failed'] === 0 ? 'success' : 'error',
            "Push stok {$masterSku->sku}: {$res['pushed']} berhasil, {$res['failed']} gagal."
        );
    }

    public function pushAllWeb(OmnichannelSyncService $sync, WebsiteJunsoAdapter $webAdapter): RedirectResponse
    {
        $sync->ensureDefaultChannels();
        $webChannel = Channel::query()->where('code', ChannelCode::WebJunso->value)->firstOrFail();
        $res = $sync->pushAllStockToChannel($webChannel);
        $webAdapter->fetchAndCacheHealth($webChannel);

        $msg = "Sinkron stok Gudang ke Website junso.id: {$res['pushed']} SKU diperbarui, {$res['failed']} gagal.";

        return back()->with($res['failed'] === 0 ? 'success' : 'error', $msg);
    }

    public function toggleListing(Request $request, ChannelListing $listing): RedirectResponse
    {
        $validated = $request->validate([
            'sync_stock' => ['required', 'boolean'],
        ]);

        $listing->update(['sync_stock' => (bool) $validated['sync_stock']]);

        return back()->with('success', 'Status sinkronisasi listing diperbarui.');
    }

    /**
     * Pindahkan / petakan ulang listing marketplace ke Master SKU lain secara visual dari CRM.
     */
    public function remapListing(
        Request $request,
        ChannelListing $listing,
        InventoryService $inventory,
        CrmSettingsService $settings,
    ): RedirectResponse {
        $validated = $request->validate([
            'master_sku_id' => ['required', 'integer', 'exists:master_skus,id'],
            'relink_orders' => ['nullable', 'boolean'],
        ]);

        $targetSku = MasterSku::query()->findOrFail((int) $validated['master_sku_id']);
        $oldSkuCode = $listing->masterSku?->sku ?? '-';

        $listing->update([
            'master_sku_id' => $targetSku->id,
        ]);

        $relinkedCount = 0;
        if (($validated['relink_orders'] ?? true) && trim((string) $listing->external_sku) !== '') {
            $relinkedCount = OmnichannelOrderItem::query()
                ->where('sku', $listing->external_sku)
                ->whereHas('order', fn ($q) => $q->where('channel_id', $listing->channel_id))
                ->where(function ($q) use ($targetSku): void {
                    $q->whereNull('master_sku_id')->orWhere('master_sku_id', '!=', $targetSku->id);
                })
                ->update(['master_sku_id' => $targetSku->id]);
        }

        if ($listing->sync_stock && $settings->get('auto_sync_stock') && $listing->channel !== null) {
            $inventory->pushSkuToChannels($targetSku, onlyChannel: $listing->channel);
        }

        $channelName = $listing->channel?->name ?? 'Toko';
        $msg = "Listing {$channelName} ({$listing->external_sku}) dipindahkan dari {$oldSkuCode} ke {$targetSku->sku}".($relinkedCount > 0 ? " ({$relinkedCount} item pesanan ikut ditautkan)." : '.');

        return back()->with('success', $msg);
    }

    public function exportAccurateCsv(AccurateInventoryService $accurate): BinaryFileResponse
    {
        return $accurate->exportCsvResponse();
    }

    public function importAccurateCsv(
        Request $request,
        AccurateInventoryService $accurate,
        InventoryService $inventory,
        CrmSettingsService $settings,
        AccurateReportImportService $reports,
        OmnichannelSyncService $sync,
    ): RedirectResponse {
        $request->validate([
            'csv_file' => ['required', 'file', 'mimes:xlsx,csv,txt', 'max:10240'],
        ], [
            'csv_file.required' => 'Pilih file Excel format Accurate terlebih dahulu.',
            'csv_file.mimes' => 'File harus berformat Excel .xlsx atau .csv.',
            'csv_file.max' => 'Ukuran file maksimal 10 MB.',
        ]);

        $res = $accurate->importCsv(
            file: $request->file('csv_file'),
            inventory: $inventory,
            settings: $settings,
            reports: $reports,
            sync: $sync,
            userId: $request->user()?->id,
        );

        return back()->with(
            'success',
            (string) ($res['summary_message'] ?? "Impor Accurate selesai: {$res['updated']} diperbarui, {$res['created']} item baru, {$res['skipped_duplicates']} baris duplikat dilewati.")
        );
    }

    /**
     * Simpan stok fisik 6 gudang tanpa pernah mengubah stock_on_hand e-commerce.
     *
     * @param  array<int|string, mixed>  $stocksByWarehouseId
     */
    private function syncPhysicalWarehouseStocks(
        MasterSku $sku,
        array $stocksByWarehouseId,
        WarehouseService $warehouseService,
        \App\Models\User $actor,
        bool $onlyPositive,
    ): void {
        if (! ($actor->userRole() === UserRole::Owner || $actor->hasPermission(Permission::StockManage))) {
            return;
        }

        $warehouses = Warehouse::query()->orderBy('sort_order')->orderBy('id')->get()->keyBy('id');
        foreach ($stocksByWarehouseId as $whId => $qtyRaw) {
            $wh = $warehouses->get((int) $whId);
            if ($wh === null || $qtyRaw === null || $qtyRaw === '') {
                continue;
            }
            $qty = max(0, (int) $qtyRaw);
            if ($onlyPositive && $qty === 0) {
                continue;
            }
            $warehouseService->setCounts(
                warehouse: $wh,
                items: [['master_sku_id' => $sku->id, 'qty' => $qty]],
                user: $actor,
                note: 'Input dari form Barang & Jasa',
                allowCostUpdate: false,
            );
        }
    }

    /**
     * @param  array<string, mixed>|null  $input
     * @param  array<string, string>|null  $base
     * @return array<string, string>
     */
    private function sanitizeAccountingCodes(?array $input, ?array $base = null): array
    {
        $defaults = $base ?? [
            'barang_terkirim' => '110402',
            'pembelian_belum_tertagih' => '210203',
            'penjualan' => '400001',
            'diskon_penjualan' => '400004',
            'retur_penjualan' => '400003',
            'retur_pembelian' => '110401',
        ];

        if (! is_array($input)) {
            return $defaults;
        }

        foreach ($defaults as $key => $fallback) {
            $val = trim((string) ($input[$key] ?? ''));
            if ($val !== '') {
                $defaults[$key] = $val;
            }
        }

        return $defaults;
    }
}
