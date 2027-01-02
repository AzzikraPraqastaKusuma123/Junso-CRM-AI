<?php

namespace App\Services;

use App\Models\InventoryMovement;
use App\Models\MasterSku;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stok per gudang: Toko Online dan Acara Event.
 * Semua perubahan lewat InventoryService supaya tercatat di riwayat mutasi.
 */
class WarehouseService
{
    public const SOURCE_TRANSFER = 'warehouse_transfer';

    public const SOURCE_INPUT = 'warehouse_input';

    public const SOURCE_OPENING = 'warehouse_opening';

    public const SOURCE_IMPORT = 'warehouse_import';

    public function __construct(private readonly InventoryService $inventory) {}

    /** @return Collection<int, Warehouse> */
    public function warehouses(): Collection
    {
        return Warehouse::query()->orderBy('sort_order')->orderBy('id')->get();
    }

    /**
     * Tabel stok seperti laporan Accurate "Kuantitas Barang per Gudang".
     *
     * @return array{
     *     warehouses: list<array{id: int, code: string, name: string, description: ?string, is_primary: bool, total_qty: int, total_value: ?int}>,
     *     rows: list<array{id: int, sku: string, accurate_code: ?string, name: string, unit: string, cost_price: ?int, qty: array<string, int>, total_qty: int}>,
     *     total_qty: int,
     *     total_value: ?int,
     *     movements: list<array<string, mixed>>
     * }
     */
    public function overview(bool $withCost): array
    {
        $warehouses = $this->warehouses();
        $maps = $warehouses->mapWithKeys(fn (Warehouse $w): array => [$w->id => $w->qtyMap()]);

        $skus = MasterSku::query()
            ->where('is_bundle', false)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'sku', 'accurate_code', 'name', 'category_name', 'unit', 'cost_price', 'stock_on_hand', 'is_sellable']);

        $totals = $warehouses->mapWithKeys(fn (Warehouse $w): array => [$w->code => ['qty' => 0, 'value' => 0]])->all();

        $rows = $skus->map(function (MasterSku $s) use ($warehouses, $maps, &$totals): array {
            $qty = [];
            foreach ($warehouses as $w) {
                $q = $w->is_primary ? (int) $s->stock_on_hand : (int) ($maps[$w->id][$s->id] ?? 0);
                $qty[$w->code] = $q;
                $totals[$w->code]['qty'] += $q;
                $totals[$w->code]['value'] += $q * (int) $s->cost_price;
            }

            return [
                'id' => $s->id,
                'sku' => $s->sku,
                'accurate_code' => $s->accurate_code,
                'name' => $s->name,
                'category_name' => $s->category_name,
                'is_sellable' => (bool) $s->is_sellable,
                'unit' => $s->unit ?: 'PCS',
                'cost_price' => (int) $s->cost_price,
                'qty' => $qty,
                'total_qty' => array_sum($qty),
            ];
        })->values()->all();

        if (! $withCost) {
            $rows = array_map(fn (array $r): array => [...$r, 'cost_price' => null], $rows);
        }

        $movements = InventoryMovement::query()
            ->with(['masterSku:id,sku,name', 'warehouse:id,code,name'])
            ->whereIn('source', [self::SOURCE_TRANSFER, self::SOURCE_INPUT, self::SOURCE_OPENING, self::SOURCE_IMPORT])
            ->latest('id')
            ->limit(25)
            ->get()
            ->map(fn (InventoryMovement $m): array => [
                'id' => $m->id,
                'sku' => $m->masterSku?->sku,
                'name' => $m->masterSku?->name ?? 'SKU',
                'warehouse' => $m->warehouse?->name ?? 'Gudang',
                'source' => $m->source,
                'delta' => $m->delta,
                'stock_after' => $m->stock_after,
                'note' => $m->note,
                'created_at' => $m->created_at?->toIso8601String(),
            ])
            ->all();

        return [
            'warehouses' => $warehouses->map(fn (Warehouse $w): array => [
                'id' => $w->id,
                'code' => $w->code,
                'name' => $w->name,
                'description' => $w->description,
                'is_primary' => $w->is_primary,
                'total_qty' => $totals[$w->code]['qty'],
                'total_value' => $withCost ? $totals[$w->code]['value'] : null,
            ])->values()->all(),
            'rows' => $rows,
            'total_qty' => array_sum(array_column($totals, 'qty')),
            'total_value' => $withCost ? array_sum(array_column($totals, 'value')) : null,
            'movements' => $movements,
        ];
    }

    /**
     * Pindahkan barang dari satu gudang ke gudang lain.
     *
     * @param  list<array{master_sku_id: int, qty: int}>  $items
     *
     * @throws ValidationException
     */
    public function transfer(Warehouse $from, Warehouse $to, array $items, User $user, ?string $note = null): int
    {
        if ($from->is($to)) {
            throw ValidationException::withMessages(['to_warehouse_id' => 'Gudang asal dan tujuan harus berbeda.']);
        }

        $reference = 'TRF-'.now('Asia/Jakarta')->format('YmdHis').'-'.random_int(100, 999);
        $label = "Pindah {$from->name} ke {$to->name} oleh {$user->name}".($note ? ': '.$note : '');
        $moved = [];

        DB::transaction(function () use ($from, $to, $items, $reference, $label, &$moved): void {
            // Kunci semua SKU secara terurut menaik agar bebas deadlock, baru hitung reservasi acara.
            $indexed = [];
            foreach ($items as $i => $item) {
                $indexed[] = ['idx' => $i, 'master_sku_id' => (int) $item['master_sku_id'], 'qty' => (int) $item['qty']];
            }
            usort($indexed, static fn (array $a, array $b): int => $a['master_sku_id'] <=> $b['master_sku_id']);
            $lockedSkus = MasterSku::query()
                ->whereIn('id', array_unique(array_column($indexed, 'master_sku_id')))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $reserved = $this->eventReserved($from);
            foreach ($indexed as $item) {
                $i = $item['idx'];
                /** @var MasterSku $sku */
                $sku = $lockedSkus->get($item['master_sku_id']) ?? MasterSku::query()->whereKey($item['master_sku_id'])->lockForUpdate()->firstOrFail();
                $qty = $item['qty'];
                $held = $reserved[$sku->id] ?? 0;
                $available = max(0, $from->qtyFor($sku) - $held);

                if ($qty > $available) {
                    throw ValidationException::withMessages([
                        "items.{$i}.qty" => "Stok {$sku->name} di {$from->name} tinggal {$available}".($held > 0 ? ", {$held} lagi sedang dipakai acara." : '.'),
                    ]);
                }

                $ref = $reference.':'.$sku->sku;
                $this->inventory->adjustStock($sku, -$qty, self::SOURCE_TRANSFER, $ref, $label, warehouse: $from, pushToChannels: false);
                $this->inventory->adjustStock($sku, $qty, self::SOURCE_TRANSFER, $ref, $label, warehouse: $to, pushToChannels: false);
                $moved[] = $sku;
            }
        });

        $this->pushIfOnlineChanged([$from, $to], $moved);

        return count($moved);
    }

    /**
     * Isi stok gudang sama persis dengan hitungan fisik atau laporan Accurate.
     * Kalau Total Biaya diisi, HPP barang dihitung dari Total Biaya dibagi Kuantitas,
     * sama seperti laporan Accurate. Hanya baris yang berubah yang dicatat.
     *
     * @param  list<array{master_sku_id: int, qty: int, total_cost?: float|int|string|null}>  $items
     * @return int jumlah barang yang berubah
     */
    public function setCounts(
        Warehouse $warehouse,
        array $items,
        User $user,
        ?string $note = null,
        bool $allowCostUpdate = true,
        string $source = self::SOURCE_INPUT,
        ?Carbon $occurredAt = null,
    ): int {
        $prefix = match ($source) {
            self::SOURCE_IMPORT => 'IMP-',
            self::SOURCE_OPENING => 'OPN-',
            default => 'INP-',
        };
        $reference = $prefix.now('Asia/Jakarta')->format('YmdHis').'-'.random_int(100, 999);
        $actionLabel = match ($source) {
            self::SOURCE_IMPORT => "Impor Excel {$warehouse->name} oleh {$user->name}",
            self::SOURCE_OPENING => "Persediaan Gudang Awal {$warehouse->name} oleh {$user->name}",
            default => "Input stok {$warehouse->name} oleh {$user->name}",
        };
        $label = $actionLabel.($note ? ': '.$note : '');
        $changed = [];

        DB::transaction(function () use ($warehouse, $items, $reference, $label, $allowCostUpdate, $source, $occurredAt, &$changed): void {
            foreach ($items as $item) {
                /** @var MasterSku $sku */
                $sku = MasterSku::query()->whereKey($item['master_sku_id'])->lockForUpdate()->firstOrFail();
                $qty = (int) $item['qty'];
                $delta = $qty - $warehouse->qtyFor($sku);
                $costChanged = false;

                $totalCost = $allowCostUpdate ? ($item['total_cost'] ?? null) : null;
                $unitCost = $allowCostUpdate ? ($item['unit_cost'] ?? null) : null;
                if ($unitCost !== null && $unitCost !== '' && (float) $unitCost >= 0) {
                    $hpp = (int) round((float) $unitCost);
                    if ($hpp !== (int) $sku->cost_price) {
                        $sku->update(['cost_price' => $hpp]);
                        $costChanged = true;
                    }
                } elseif ($totalCost !== null && $totalCost !== '' && $qty > 0) {
                    $hpp = (int) round(((float) $totalCost) / $qty);
                    if ($hpp !== (int) $sku->cost_price) {
                        $sku->update(['cost_price' => $hpp]);
                        $costChanged = true;
                    }
                }

                if ($delta === 0 && ! $costChanged) {
                    continue;
                }

                if ($delta !== 0) {
                    $this->inventory->adjustStock($sku, $delta, $source, $reference.':'.$sku->sku, $label, warehouse: $warehouse, pushToChannels: false, occurredAt: $occurredAt);
                }
                $changed[] = $sku;
            }
        });

        $this->pushIfOnlineChanged([$warehouse], $changed);

        return count($changed);
    }

    /**
     * Laporan Nilai Persediaan format Accurate (Saldo Awal, Masuk, Keluar, Saldo Akhir)
     * dihitung strictly dari mutasi gudang fisik (warehouse_id tidak null), terpisah total dari e-commerce.
     *
     * @return array<string, mixed>
     */
    public function valuationReport(?int $warehouseId, string $fromDate, string $toDate, bool $withCost): array
    {
        $start = Carbon::parse($fromDate, 'Asia/Jakarta')->startOfDay();
        $end = Carbon::parse($toDate, 'Asia/Jakarta')->endOfDay();
        if ($end->lt($start)) {
            [$start, $end] = [$end->copy()->startOfDay(), $start->copy()->endOfDay()];
        }

        $skus = MasterSku::query()
            ->where('is_bundle', false)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'sku', 'accurate_code', 'name', 'category_name', 'unit', 'cost_price', 'is_sellable']);

        $movements = InventoryMovement::query()
            ->whereNotNull('warehouse_id')
            ->when($warehouseId !== null && $warehouseId > 0, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->where('created_at', '<=', $end->copy()->utc())
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['master_sku_id', 'delta', 'source', 'created_at']);

        $agg = [];
        foreach ($movements as $m) {
            $id = (int) $m->master_sku_id;
            $agg[$id] ??= ['awal' => 0, 'masuk' => 0, 'keluar' => 0];
            $delta = (int) $m->delta;
            $created = $m->created_at?->copy()->setTimezone('Asia/Jakarta');

            if ($created !== null && $created->lt($start)) {
                $agg[$id]['awal'] += $delta;
            } elseif ($m->source === self::SOURCE_OPENING) {
                $agg[$id]['awal'] += $delta;
            } elseif ($delta > 0) {
                $agg[$id]['masuk'] += $delta;
            } elseif ($delta < 0) {
                $agg[$id]['keluar'] += abs($delta);
            }
        }

        $totals = [
            'opening_qty' => 0,
            'opening_value' => 0,
            'in_qty' => 0,
            'in_value' => 0,
            'out_qty' => 0,
            'out_value' => 0,
            'closing_qty' => 0,
            'closing_value' => 0,
        ];

        $rows = $skus->map(function (MasterSku $s) use ($agg, $withCost, &$totals): array {
            $a = $agg[$s->id] ?? ['awal' => 0, 'masuk' => 0, 'keluar' => 0];
            $awal = $a['awal'];
            $masuk = $a['masuk'];
            $keluar = $a['keluar'];
            $akhir = $awal + $masuk - $keluar;
            $hpp = (int) $s->cost_price;

            $totals['opening_qty'] += $awal;
            $totals['in_qty'] += $masuk;
            $totals['out_qty'] += $keluar;
            $totals['closing_qty'] += $akhir;
            $totals['opening_value'] += $awal * $hpp;
            $totals['in_value'] += $masuk * $hpp;
            $totals['out_value'] += $keluar * $hpp;
            $totals['closing_value'] += $akhir * $hpp;

            return [
                'id' => $s->id,
                'sku' => $s->sku,
                'accurate_code' => $s->resolvedAccurateCode(),
                'name' => $s->name,
                'category_name' => $s->category_name,
                'is_sellable' => (bool) $s->is_sellable,
                'unit' => $s->unit ?: 'PCS',
                'cost_price' => $withCost ? $hpp : null,
                'opening_qty' => $awal,
                'opening_value' => $withCost ? ($awal * $hpp) : null,
                'in_qty' => $masuk,
                'in_value' => $withCost ? ($masuk * $hpp) : null,
                'out_qty' => $keluar,
                'out_value' => $withCost ? ($keluar * $hpp) : null,
                'closing_qty' => $akhir,
                'closing_value' => $withCost ? ($akhir * $hpp) : null,
            ];
        })->values()->all();

        if (! $withCost) {
            $totals['opening_value'] = null;
            $totals['in_value'] = null;
            $totals['out_value'] = null;
            $totals['closing_value'] = null;
        }

        return [
            'warehouse_id' => $warehouseId ?: null,
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'rows' => $rows,
            'totals' => $totals,
        ];
    }

    /**
     * Pecah barang yang diminta jadi barang fisik. Paket bundle dihitung dari komponennya.
     *
     * @param  list<array{master_sku_id: int, qty: int}>  $items
     * @return array<int, array{sku: MasterSku, qty: int}>
     */
    public function physicalNeeds(array $items): array
    {
        $skus = MasterSku::query()
            ->with('bundleItems.component')
            ->whereIn('id', array_map(fn (array $i): int => (int) $i['master_sku_id'], $items))
            ->get()
            ->keyBy('id');

        $need = [];
        foreach ($items as $item) {
            $sku = $skus->get((int) $item['master_sku_id']);
            if ($sku === null) {
                continue;
            }

            $parts = $sku->is_bundle
                ? $sku->bundleItems
                    ->filter(fn ($p): bool => $p->component !== null && $p->qty > 0)
                    ->map(fn ($p): array => ['sku' => $p->component, 'qty' => $p->qty * (int) $item['qty']])
                    ->all()
                : [['sku' => $sku, 'qty' => (int) $item['qty']]];

            foreach ($parts as $part) {
                $id = $part['sku']->id;
                $need[$id] = ['sku' => $part['sku'], 'qty' => ($need[$id]['qty'] ?? 0) + $part['qty']];
            }
        }

        return $need;
    }

    /**
     * Pesan kekurangan stok di gudang, atau null kalau cukup.
     *
     * @param  list<array{master_sku_id: int, qty: int}>  $items
     */
    public function shortage(Warehouse $warehouse, array $items, bool $excludeEventReserved = false): ?string
    {
        $map = $warehouse->qtyMap();
        $reserved = $excludeEventReserved ? $this->eventReserved($warehouse) : [];
        $short = [];

        foreach ($this->physicalNeeds($items) as $id => $row) {
            $have = $warehouse->is_primary ? (int) $row['sku']->stock_on_hand : (int) ($map[$id] ?? 0);
            $have = max(0, $have - ($reserved[$id] ?? 0));
            if ($row['qty'] > $have) {
                $short[] = "{$row['sku']->name} butuh {$row['qty']}, ada {$have}";
            }
        }

        return $short === [] ? null : "Stok {$warehouse->name} kurang: ".implode('; ', $short).'.';
    }

    /**
     * Stok gudang Acara Event yang sedang ditahan acara berjalan atau persiapan.
     * Stok ini tidak boleh dipindah atau dijual di luar acaranya.
     *
     * @return array<int, int>
     */
    public function eventReserved(Warehouse $warehouse): array
    {
        return $warehouse->code === Warehouse::EVENT ? app(BoothEventService::class)->reserved() : [];
    }

    /**
     * @param  list<Warehouse>  $warehouses
     * @param  list<MasterSku>  $skus
     */
    public function pushIfOnlineChanged(array $warehouses, array $skus): void
    {
        $touchesOnline = collect($warehouses)->contains(fn (Warehouse $w): bool => $w->is_primary);

        if (! $touchesOnline || $skus === [] || ! app(CrmSettingsService::class)->get('auto_sync_stock')) {
            return;
        }

        foreach ($skus as $sku) {
            $this->inventory->pushSkuAndParentBundles($sku->refresh());
        }
    }
}
