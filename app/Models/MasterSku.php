<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MasterSku extends Model
{
    protected $fillable = [
        'sku',
        'barcode',
        'name',
        'product_name',
        'variant_name',
        'category_name',
        'image_url',
        'price',
        'weight_grams',
        'stock_on_hand',
        'safety_buffer',
        'is_bundle',
        'is_active',
        'junso_variant_id',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'weight_grams' => 'integer',
            'stock_on_hand' => 'integer',
            'safety_buffer' => 'integer',
            'is_bundle' => 'boolean',
            'is_active' => 'boolean',
            'junso_variant_id' => 'integer',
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
}
