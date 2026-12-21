<?php

namespace App\Models;

use App\Models\Concerns\RecordsHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Gudang fisik. Gudang utama atau is_primary memakai master_skus.stock_on_hand,
 * gudang lain menyimpan stok di warehouse_stocks.
 */
class Warehouse extends Model
{
    use RecordsHistory;

    public const LT2 = 'junso_lt2';

    public const LT3 = 'junso_lt3';

    public const LT4 = 'junso_lt4';

    public const LT5 = 'junso_lt5';

    public const PUSAT = 'pusat';

    public const ONLINE = 'online';

    public const EVENT = 'event';

    protected $fillable = [
        'code',
        'name',
        'description',
        'is_primary',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public static function online(): self
    {
        return self::query()->where('code', self::ONLINE)->firstOrFail();
    }

    public static function event(): self
    {
        return self::query()->where('code', self::EVENT)->firstOrFail();
    }

    /** @return HasMany<WarehouseStock, $this> */
    public function stocks(): HasMany
    {
        return $this->hasMany(WarehouseStock::class);
    }

    /**
     * Stok satu SKU fisik di gudang ini.
     */
    public function qtyFor(MasterSku $sku): int
    {
        if ($this->is_primary) {
            return (int) $sku->stock_on_hand;
        }

        return (int) WarehouseStock::query()
            ->where('warehouse_id', $this->id)
            ->where('master_sku_id', $sku->id)
            ->value('qty');
    }

    /**
     * Stok tersedia, termasuk paket bundle yang dihitung dari komponennya.
     *
     * @param  array<int, int>|null  $qtyMap  stok per master_sku_id gudang ini, opsional supaya hemat query
     */
    public function availableFor(MasterSku $sku, ?array $qtyMap = null): int
    {
        $read = fn (MasterSku $s): int => $qtyMap !== null && ! $this->is_primary
            ? (int) ($qtyMap[$s->id] ?? 0)
            : $this->qtyFor($s);

        if (! $sku->is_bundle) {
            return $read($sku);
        }

        $sku->loadMissing('bundleItems.component');
        if ($sku->bundleItems->isEmpty()) {
            return 0;
        }

        return (int) $sku->bundleItems->min(
            fn (SkuBundleItem $item): int => $item->qty > 0 && $item->component !== null
                ? intdiv(max(0, $read($item->component)), $item->qty)
                : 0
        );
    }

    /**
     * @return array<int, int> stok per master_sku_id, kosong untuk gudang utama
     */
    public function qtyMap(): array
    {
        if ($this->is_primary) {
            return [];
        }

        return WarehouseStock::query()
            ->where('warehouse_id', $this->id)
            ->pluck('qty', 'master_sku_id')
            ->map(fn ($q): int => (int) $q)
            ->all();
    }
}
