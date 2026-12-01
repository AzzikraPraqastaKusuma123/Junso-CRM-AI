<?php

namespace App\Http\Resources;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * Bentuk data produk untuk kartu di storefront (home & katalog).
 * Harga diambil dari varian default — integer rupiah.
 *
 * @mixin Product
 */
class ProductCardResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $firstImage = $this->images->first();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'tagline' => $this->tagline,
            'size_label' => $this->defaultVariant?->name,
            'variant_id' => $this->defaultVariant->id ?? null,
            'price' => $this->defaultVariant->price ?? 0,
            'in_stock' => ($this->defaultVariant->stock ?? 0) > 0,
            'category' => $this->category === null ? null : [
                'id' => $this->category->id,
                'name' => $this->category->name,
                'slug' => $this->category->slug,
            ],
            'image' => $firstImage === null ? null : [
                'url' => Storage::disk('public')->url($firstImage->path),
                'alt' => $firstImage->alt,
            ],
        ];
    }
}
