<?php

namespace App\Http\Controllers;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\InventoryMovement;
use App\Models\MasterSku;
use App\Models\SkuBundleItem;
use App\Services\AccurateInventoryService;
use App\Services\Channels\WebsiteJunsoAdapter;
use App\Services\CrmSettingsService;
use App\Services\InventoryService;
use App\Services\OmnichannelSyncService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InventoryController extends Controller
{
    public function index(Request $request, OmnichannelSyncService $sync): Response
    {
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;
        $search = trim((string) $request->query('search', ''));
        $filter = (string) $request->query('filter', 'all');

        $skus = MasterSku::query()
            ->with(['listings.channel:id,code,name', 'bundleItems.component:id,sku,name,stock_on_hand'])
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
            ->map(function (MasterSku $sku) use ($canViewFinancials): array {
                $effective = $sku->effectiveStock();
                $available = max(0, $effective - $sku->safety_buffer);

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
                    'price' => $canViewFinancials ? $sku->price : null,
                    'cost_price' => $canViewFinancials ? $sku->effectiveCostPrice() : null,
                    'packaging_cost' => $canViewFinancials ? $sku->effectivePackagingCost() : null,
                    'weight_grams' => $sku->weight_grams,
                    'stock_on_hand' => $sku->stock_on_hand,
                    'effective_stock' => $effective,
                    'available_stock' => $available,
                    'safety_buffer' => $sku->safety_buffer,
                    'is_bundle' => $sku->is_bundle,
                    'is_sellable' => $sku->is_sellable,
                    'is_active' => $sku->is_active,
                    'is_low' => $sku->isLowStock(),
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
                        'external_sku' => $listing->external_sku,
                        'sync_stock' => $listing->sync_stock,
                        'last_synced_stock' => $listing->last_synced_stock,
                        'last_synced_at' => $listing->last_synced_at?->toIso8601String(),
                    ])->values()->all(),
                ];
            })
            ->when($filter === 'low_stock', fn ($col) => $col->filter(fn (array $row): bool => $row['is_low']))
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

        return Inertia::render('inventory/index', [
            'skus' => $skus,
            'summaryCounts' => $summaryCounts,
            'webOverview' => $webOverview,
            'componentOptions' => $componentOptions,
            'channelOptions' => Channel::query()->orderBy('id')->get(['id', 'code', 'name'])
                ->map(fn (Channel $c): array => [
                    'id' => $c->id,
                    'code' => $c->code->value,
                    'name' => $c->name,
                ])->all(),
            'movements' => $movements,
            'filters' => ['search' => $search, 'filter' => $filter],
        ]);
    }

    public function storeSku(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'sku' => ['required', 'string', 'max:64', 'unique:master_skus,sku'],
            'accurate_code' => ['nullable', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:150'],
            'category_name' => ['nullable', 'string', 'max:100'],
            'unit' => ['nullable', 'string', 'max:24'],
            'price' => ['required', 'integer', 'min:0'],
            'cost_price' => ['nullable', 'integer', 'min:0'],
            'packaging_cost' => ['nullable', 'integer', 'min:0'],
            'weight_grams' => ['nullable', 'integer', 'min:0'],
            'stock_on_hand' => ['required', 'integer', 'min:0'],
            'safety_buffer' => ['required', 'integer', 'min:0'],
            'is_bundle' => ['required', 'boolean'],
            'is_sellable' => ['nullable', 'boolean'],
            'bundle_items' => ['array'],
            'bundle_items.*.component_sku_id' => ['required_with:bundle_items', 'integer', 'exists:master_skus,id'],
            'bundle_items.*.qty' => ['required_with:bundle_items', 'integer', 'min:1'],
        ]);

        DB::transaction(function () use ($validated): void {
            $skuCode = strtoupper(trim($validated['sku']));
            $accurateCode = isset($validated['accurate_code']) && trim($validated['accurate_code']) !== ''
                ? trim($validated['accurate_code'])
                : $skuCode;

            $sku = MasterSku::query()->create([
                'sku' => $skuCode,
                'accurate_code' => $accurateCode,
                'name' => $validated['name'],
                'product_name' => $validated['name'],
                'category_name' => $validated['category_name'] ?? null,
                'item_type' => 'INV',
                'unit' => $validated['unit'] ?? ($validated['is_bundle'] ? 'Paket' : 'PCS'),
                'price' => (int) $validated['price'],
                'cost_price' => (int) ($validated['cost_price'] ?? 0),
                'packaging_cost' => (int) ($validated['packaging_cost'] ?? 0),
                'weight_grams' => (int) ($validated['weight_grams'] ?? 100),
                'stock_on_hand' => $validated['is_bundle'] ? 0 : (int) $validated['stock_on_hand'],
                'safety_buffer' => (int) $validated['safety_buffer'],
                'is_bundle' => (bool) $validated['is_bundle'],
                'is_sellable' => array_key_exists('is_sellable', $validated)
                    ? (bool) $validated['is_sellable']
                    : strcasecmp((string) ($validated['category_name'] ?? ''), 'Umum') !== 0,
                'is_active' => true,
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
        });

        return back()->with('success', 'Master SKU baru berhasil ditambahkan.');
    }

    public function updateSku(
        Request $request,
        MasterSku $masterSku,
        CrmSettingsService $settings,
        InventoryService $inventory,
    ): RedirectResponse {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'accurate_code' => ['nullable', 'string', 'max:64'],
            'category_name' => ['nullable', 'string', 'max:100'],
            'unit' => ['nullable', 'string', 'max:24'],
            'price' => ['required', 'integer', 'min:0'],
            'cost_price' => ['nullable', 'integer', 'min:0'],
            'packaging_cost' => ['nullable', 'integer', 'min:0'],
            'safety_buffer' => ['required', 'integer', 'min:0'],
            'is_active' => ['required', 'boolean'],
            'is_sellable' => ['nullable', 'boolean'],
            'is_bundle' => ['nullable', 'boolean'],
            'bundle_items' => ['nullable', 'array'],
            'bundle_items.*.component_sku_id' => ['required_with:bundle_items', 'integer', 'exists:master_skus,id'],
            'bundle_items.*.qty' => ['required_with:bundle_items', 'integer', 'min:1'],
        ]);

        $originalBuffer = $masterSku->safety_buffer;
        $isBundle = array_key_exists('is_bundle', $validated)
            ? (bool) $validated['is_bundle']
            : $masterSku->is_bundle;

        DB::transaction(function () use ($masterSku, $validated, $isBundle): void {
            $payload = [
                'name' => $validated['name'],
                'product_name' => $validated['name'],
                'price' => (int) $validated['price'],
                'safety_buffer' => (int) $validated['safety_buffer'],
                'is_active' => (bool) $validated['is_active'],
                'is_bundle' => $isBundle,
            ];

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

        if (($originalBuffer !== $masterSku->safety_buffer || $isBundle) && $settings->get('auto_sync_stock')) {
            $inventory->pushSkuAndParentBundles($masterSku);
        }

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

    public function exportAccurateCsv(AccurateInventoryService $accurate): StreamedResponse
    {
        return $accurate->exportCsvResponse();
    }

    public function importAccurateCsv(
        Request $request,
        AccurateInventoryService $accurate,
        InventoryService $inventory,
        CrmSettingsService $settings,
    ): RedirectResponse {
        $request->validate([
            'csv_file' => ['required', 'file', 'mimes:csv,txt', 'max:5120'],
        ], [
            'csv_file.required' => 'Pilih file CSV format Accurate terlebih dahulu.',
            'csv_file.mimes' => 'File harus berformat .csv atau .txt.',
            'csv_file.max' => 'Ukuran file CSV maksimal 5 MB.',
        ]);

        $res = $accurate->importCsv($request->file('csv_file'), $inventory, $settings);

        return back()->with(
            'success',
            "Impor Accurate selesai: {$res['updated']} diperbarui, {$res['created']} item baru, {$res['skipped_duplicates']} baris duplikat dilewati."
        );
    }
}
