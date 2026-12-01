<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Cart & order selalu mereferensikan varian, bukan produk (reusability).
 *
 * @property int $id
 * @property int $product_id
 * @property string|null $name
 * @property string $sku
 * @property string|null $barcode
 * @property int $price harga integer rupiah
 * @property int $weight_grams
 * @property string|null $length_cm
 * @property string|null $width_cm
 * @property string|null $height_cm
 * @property int $stock
 * @property bool $is_default
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'product_id', 'name', 'sku', 'barcode', 'price', 'weight_grams',
    'length_cm', 'width_cm', 'height_cm', 'stock', 'is_default', 'is_active',
])]
class ProductVariant extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'weight_grams' => 'integer',
            'stock' => 'integer',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
