<?php

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class ProductController extends Controller
{
    public function __invoke(Product $product): Response
    {
        // Produk nonaktif tersembunyi dari storefront (business-rules §1)
        abort_unless($product->is_active, 404);

        $product->load([
            'category',
            'images',
            'variants' => fn (Builder $query) => $query->where('is_active', true),
        ]);

        abort_if($product->variants->isEmpty(), 404);

        $paragraphs = preg_split("/\n{2,}/", trim((string) $product->description), flags: PREG_SPLIT_NO_EMPTY);

        return Inertia::render('shop/product-detail', [
            'product' => [
                'id' => $product->id,
                'name' => $product->name,
                'slug' => $product->slug,
                'tagline' => $product->tagline,
                'short_description' => $product->short_description,
                'description_paragraphs' => $paragraphs === false ? [] : $paragraphs,
                'how_to_use' => $product->how_to_use,
                'category' => $product->category === null ? null : [
                    'id' => $product->category->id,
                    'name' => $product->category->name,
                    'slug' => $product->category->slug,
                ],
                'images' => $product->images->map(fn (ProductImage $image) => [
                    'id' => $image->id,
                    'url' => Storage::disk('public')->url($image->path),
                    'alt' => $image->alt,
                ])->values(),
                'variants' => $product->variants->map(fn (ProductVariant $variant) => [
                    'id' => $variant->id,
                    'name' => $variant->name,
                    'price' => $variant->price,
                    'stock' => $variant->stock,
                    'is_default' => $variant->is_default,
                ])->values(),
            ],
        ]);
    }
}
