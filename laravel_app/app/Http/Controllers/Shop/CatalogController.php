<?php

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductCardResource;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CatalogController extends Controller
{
    /** Opsi pengurutan yang diizinkan (key => arah/kolom diatur di applySort). */
    private const SORTS = ['terbaru', 'nama', 'termurah', 'termahal'];

    private const PER_PAGE = 12;

    public function __invoke(Request $request): Response
    {
        $activeCategory = $request->string('category')->toString() ?: null;
        $search = trim($request->string('q')->toString());
        $sort = $request->string('sort')->toString();
        $sort = in_array($sort, self::SORTS, true) ? $sort : 'terbaru';

        $products = Product::query()
            ->active()
            ->with(['defaultVariant', 'category', 'images'])
            ->when($activeCategory, fn (Builder $query, string $slug) => $query
                ->whereHas('category', fn (Builder $q) => $q->where('slug', $slug)))
            ->when($search !== '', fn (Builder $query) => $query
                ->where(fn (Builder $q) => $q
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('tagline', 'like', "%{$search}%")))
            ->tap(fn (Builder $query) => $this->applySort($query, $sort))
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $products->through(fn (Product $product): array => (new ProductCardResource($product))->resolve());

        $categories = Category::query()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'slug']);

        return Inertia::render('shop/catalog', [
            'products' => $products,
            'categories' => $categories,
            'activeCategory' => $activeCategory,
            'filters' => ['q' => $search, 'sort' => $sort],
        ]);
    }

    /**
     * Terapkan pengurutan. Harga diambil dari varian default lewat subquery
     * agar tetap satu produk per baris (tanpa join yang menggandakan).
     *
     * @param  Builder<Product>  $query
     */
    private function applySort(Builder $query, string $sort): void
    {
        $defaultVariantPrice = ProductVariant::query()
            ->select('price')
            ->whereColumn('product_id', 'products.id')
            ->where('is_default', true)
            ->limit(1);

        match ($sort) {
            'nama' => $query->orderBy('name'),
            'termurah' => $query->orderBy($defaultVariantPrice, 'asc'),
            'termahal' => $query->orderBy($defaultVariantPrice, 'desc'),
            default => $query->latest(), // 'terbaru'
        };
    }
}
