<?php

namespace App\Models;

use App\Models\Concerns\RecordsHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MasterSku extends Model
{
    use RecordsHistory;

    protected $fillable = [
        'sku',
        'accurate_code',
        'barcode',
        'name',
        'product_name',
        'variant_name',
        'category_name',
        'item_type',
        'unit',
        'image_url',
        'price',
        'cost_price',
        'packaging_cost',
        'weight_grams',
        'stock_on_hand',
        'safety_buffer',
        'is_bundle',
        'is_sellable',
        'is_active',
        'junso_variant_id',
        'accounting_codes',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'cost_price' => 'integer',
            'packaging_cost' => 'integer',
            'weight_grams' => 'integer',
            'stock_on_hand' => 'integer',
            'safety_buffer' => 'integer',
            'is_bundle' => 'boolean',
            'is_sellable' => 'boolean',
            'is_active' => 'boolean',
            'junso_variant_id' => 'integer',
            'accounting_codes' => 'array',
        ];
    }

    public function resolvedAccurateCode(): string
    {
        return $this->accurate_code !== null && $this->accurate_code !== ''
            ? $this->accurate_code
            : $this->sku;
    }

    /**
     * @return array<string, string>
     */
    public function resolvedAccountingCodes(): array
    {
        $saved = is_array($this->accounting_codes) ? $this->accounting_codes : [];

        return [
            'barang_terkirim' => (string) ($saved['barang_terkirim'] ?? '110402'),
            'pembelian_belum_tertagih' => (string) ($saved['pembelian_belum_tertagih'] ?? '210203'),
            'penjualan' => (string) ($saved['penjualan'] ?? '400001'),
            'diskon_penjualan' => (string) ($saved['diskon_penjualan'] ?? '400004'),
            'retur_penjualan' => (string) ($saved['retur_penjualan'] ?? '400003'),
            'retur_pembelian' => (string) ($saved['retur_pembelian'] ?? '110401'),
        ];
    }

    /** @return HasMany<SkuBundleItem, $this> */
    public function bundleItems(): HasMany
    {
        return $this->hasMany(SkuBundleItem::class, 'bundle_sku_id');
    }

    /** @return HasMany<SkuBundleItem, $this> */
    public function usedInBundles(): HasMany
    {
        return $this->hasMany(SkuBundleItem::class, 'component_sku_id');
    }

    /** @return HasMany<ChannelListing, $this> */
    public function listings(): HasMany
    {
        return $this->hasMany(ChannelListing::class);
    }

    /** @return HasMany<InventoryMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class)->latest('id');
    }

    /** @return HasMany<StockBatch, $this> */
    public function batches(): HasMany
    {
        return $this->hasMany(StockBatch::class)->orderBy('expired_at');
    }

    public function effectiveStock(): int
    {
        if (! $this->is_bundle) {
            return $this->stock_on_hand;
        }

        $this->loadMissing('bundleItems.component');

        if ($this->bundleItems->isEmpty()) {
            return 0;
        }

        return (int) $this->bundleItems->min(
            fn (SkuBundleItem $item): int => $item->qty > 0 && $item->component !== null
                ? intdiv(max(0, $item->component->stock_on_hand), $item->qty)
                : 0
        );
    }

    public function isLowStock(): bool
    {
        return $this->is_active && $this->safety_buffer > 0 && $this->effectiveStock() <= $this->safety_buffer;
    }

    public function effectiveCostPrice(): int
    {
        if (! $this->is_bundle) {
            return $this->cost_price;
        }

        $this->loadMissing('bundleItems.component');

        if ($this->bundleItems->isEmpty()) {
            return $this->cost_price;
        }

        return (int) $this->bundleItems->sum(
            fn (SkuBundleItem $item): int => $item->component !== null
                ? $item->component->cost_price * max(1, $item->qty)
                : 0
        );
    }

    public function effectivePackagingCost(): int
    {
        if ($this->packaging_cost > 0 || ! $this->is_bundle) {
            return $this->packaging_cost;
        }

        $this->loadMissing('bundleItems.component');

        return (int) $this->bundleItems->sum(
            fn (SkuBundleItem $item): int => $item->component !== null
                ? $item->component->packaging_cost * max(1, $item->qty)
                : 0
        );
    }
}
